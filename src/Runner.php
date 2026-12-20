<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One scheduler tick: posts every slot that has come due.
 *
 * Catch-up: when the scheduler was down and a schedule passed several slots, only the newest one
 * is posted; the run log records how many were skipped, counting at most the last year
 * (Recurrence::CATCH_UP_DAYS), with anything older as one.
 */
class Runner
{
    /** A pending claim older than this was cut off (a deploy, a crash) and is settled, never retried. */
    private const STALE_MINUTES = 10;

    /** Run log retention (setting `ernestdefoe-encore.log_days`), clamped; each schedule's last post stays on the schedule itself. */
    public const KEEP_DAYS_DEFAULT = 365;

    private const KEEP_DAYS_MIN = 7;

    private const KEEP_DAYS_MAX = 3650;

    /** How many schedules one tick posts; the rest wait a minute. */
    private const BATCH = 25;

    public function __construct(
        private readonly Recurrence $recurrence,
        private readonly Poster $poster,
        private readonly LoggerInterface $log,
        private readonly TranslatorInterface $translator,
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /** @return list<Run> the runs this tick made */
    public function tick(?CarbonInterface $now = null): array
    {
        $now ??= Carbon::now();
        $this->settleInterrupted($now);
        Run::query()->where('created_at', '<', $now->copy()->subDays($this->keepDays()))->delete();

        $due = Schedule::query()
            ->where('is_paused', false)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')
            ->limit(self::BATCH)
            ->get();

        $runs = [];
        foreach ($due as $schedule) {
            $latest = $this->recurrence->latestDue($schedule, $now);
            if ($latest === null) {
                // Nothing in the last year to catch up on: move on to the next slot after now.
                $this->log->info('[encore] schedule '.$schedule->id.' had no slot in the last '.Recurrence::CATCH_UP_DAYS.' days; moving on without posting');
                $schedule->next_run_at = $this->recurrence->next($schedule, $now);
                $schedule->save();

                continue;
            }
            [$slot, $missed] = $latest;

            if ($missed > 0) {
                $this->log->info('[encore] schedule '.$schedule->id.' missed '.$missed.' slot(s) while the scheduler was down; posting only '.$slot->toIso8601String());
            }

            $run = $this->poster->post($schedule, $slot, $missed);
            if ($run !== null) {
                $runs[] = $run;
            }

            // Whoever posted the slot (never later than now), the next one is after now.
            $schedule->refresh();
            $schedule->next_run_at = $this->recurrence->next($schedule, $now);
            $schedule->save();
        }

        return $runs;
    }

    /**
     * Claims that never finished: the process died between claiming the slot and recording the
     * discussion. Match the discussion it may have started (same author, same title, just after
     * the claim); otherwise mark the slot failed. Either way it is never posted again.
     *
     * The same few queries however many claims are stale: one for the candidate discussions,
     * then one write each for the failed claims, the matched claims and their schedules. The one
     * exception is claims sharing an author and title, written one by one (see recordStarted()).
     */
    private function settleInterrupted(CarbonInterface $now): void
    {
        $stale = Run::query()
            ->where('status', Run::PENDING)
            ->where('created_at', '<', $now->copy()->subMinutes(self::STALE_MINUTES))
            ->with('schedule')
            ->orderBy('id')
            ->limit(50)
            ->get();
        if ($stale->isEmpty()) {
            return;
        }

        $matched = $this->startedDiscussions($stale);
        $failed = $stale->reject(fn (Run $run): bool => isset($matched[$run->id]));

        Run::query()->getConnection()->transaction(function () use ($stale, $matched, $failed): void {
            if ($failed->isNotEmpty()) {
                Run::query()->whereKey($failed->modelKeys())->update([
                    'status' => Run::FAILED,
                    'message' => $this->translator->trans('ernestdefoe-encore.api.interrupted'),
                ]);
            }
            if ($matched !== []) {
                $this->recordStarted($stale->filter(fn (Run $run): bool => isset($matched[$run->id])), $matched);
            }
        });
    }

    /**
     * Claims that turned out to have posted. Every write is relative to the row as it is now, so
     * a Post now finishing at the same moment is never overwritten: a claim takes its own
     * discussion by subquery (or, when it shares its author and title with another claim, by id
     * one at a time), each schedule counts its claims by increment, and a schedule's last
     * post only moves forward (Post now may have made a newer one while the claim was stuck).
     *
     * @param Collection<int, Run> $runs
     * @param array<int, Discussion> $matched
     */
    private function recordStarted(Collection $runs, array $matched): void
    {
        $discussionIds = array_map(fn (Discussion $d): int => (int) $d->id, array_values($matched));

        // Most claims are the only one with their author and title: each takes its discussion by
        // subquery, in one write. Claims sharing both (a fixed title) keep their own pairing, one by one.
        $key = fn (Run $run): string => $run->schedule?->author_id.'|'.$run->title;
        $sizes = $runs->countBy($key);
        $shared = $runs->filter(fn (Run $run): bool => $sizes[$key($run)] > 1);
        $unique = $runs->diffKeys($shared);

        if ($unique->isNotEmpty()) {
            $own = Discussion::query()->select('id')
                ->whereIn('id', $unique->map(fn (Run $run): int => (int) $matched[$run->id]->id)->values()->all())
                ->whereColumn('discussions.title', 'encore_runs.title')
                ->where('user_id', Schedule::query()->select('author_id')->whereColumn('encore_schedules.id', 'encore_runs.schedule_id'))
                ->limit(1);
            Run::query()->whereKey($unique->modelKeys())->update(['status' => Run::POSTED, 'discussion_id' => $own]);
        }
        // Deliberately one write per claim: a subquery can't tell these apart, and they only happen
        // when a schedule with a fixed title was cut off more than once. Bounded by the 50 claims
        // settled per tick, and run by the scheduler, never in a request.
        foreach ($shared as $run) {
            Run::query()->whereKey($run->id)->update(['status' => Run::POSTED, 'discussion_id' => (int) $matched[$run->id]->id]);
        }

        // Schedules grouped by how many of their claims posted (almost always 1): one increment each.
        $perSchedule = $runs->countBy(fn (Run $run): int => $run->schedule_id);
        foreach ($perSchedule->groupBy(fn (int $count): int => $count, true) as $count => $group) {
            Schedule::query()->whereKey($group->keys()->all())->increment('run_count', (int) $count);
        }

        $scheduleIds = $perSchedule->keys()->all();
        $newest = Run::query()->select('discussion_id')
            ->whereIn('id', $runs->modelKeys())
            ->whereColumn('encore_runs.schedule_id', 'encore_schedules.id')
            ->orderByDesc('discussion_id')
            ->limit(1);
        Schedule::query()->whereKey($scheduleIds)
            ->where(fn ($q) => $q->whereNull('last_discussion_id')->orWhere('last_discussion_id', '<', $newest))
            ->update(['last_discussion_id' => $newest]);
        Schedule::query()->whereKey($scheduleIds)->whereIn('last_discussion_id', $discussionIds)->update([
            'last_run_at' => Discussion::query()->select('created_at')->whereColumn('discussions.id', 'encore_schedules.last_discussion_id'),
        ]);
    }

    /**
     * The discussion each stale claim may have started, keyed by the claim's id: one query for
     * every claim's author, title and time window, matched here.
     *
     * @param Collection<int, Run> $stale
     * @return array<int, Discussion>
     */
    private function startedDiscussions(Collection $stale): array
    {
        $claims = $stale->filter(fn (Run $run): bool => $run->schedule?->author_id !== null);
        if ($claims->isEmpty()) {
            return [];
        }

        $candidates = Discussion::query()
            ->whereIn('user_id', $claims->map(fn (Run $run): int => (int) $run->schedule?->author_id)->unique()->values()->all())
            ->whereIn('title', $claims->pluck('title')->unique()->values()->all())
            ->whereBetween('created_at', [
                $claims->min(fn (Run $run): CarbonInterface => $run->created_at),
                $claims->max(fn (Run $run): CarbonInterface => $run->created_at->copy()->addMinutes(self::STALE_MINUTES)),
            ])
            ->orderBy('id')
            ->get(['id', 'user_id', 'title', 'created_at']);

        $matched = [];
        $used = [];
        foreach ($claims as $run) {
            $end = $run->created_at->copy()->addMinutes(self::STALE_MINUTES);
            $discussion = $candidates->first(fn (Discussion $d): bool => ! isset($used[$d->id])
                && (int) $d->user_id === (int) $run->schedule?->author_id
                && $d->title === $run->title
                && $d->created_at?->between($run->created_at, $end) === true);
            if ($discussion instanceof Discussion) {
                $matched[(int) $run->id] = $discussion;
                $used[$discussion->id] = true;
            }
        }

        return $matched;
    }

    private function keepDays(): int
    {
        $value = $this->settings->get('ernestdefoe-encore.log_days');
        $days = is_numeric($value) ? (int) $value : 0;

        return $days > 0 ? max(self::KEEP_DAYS_MIN, min(self::KEEP_DAYS_MAX, $days)) : self::KEEP_DAYS_DEFAULT;
    }
}
