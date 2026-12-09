<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One scheduler tick: posts every slot that has come due.
 *
 * Catch-up: when the scheduler was down and a schedule passed several slots, only the newest one
 * is posted; the run log records how many were skipped.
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

            // Whoever posted the slot, the next one is after it and after now.
            $schedule->refresh();
            $schedule->next_run_at = $this->recurrence->next($schedule, $slot->greaterThan($now) ? $slot : $now);
            $schedule->save();
        }

        return $runs;
    }

    /**
     * Claims that never finished: the process died between claiming the slot and recording the
     * discussion. Match the discussion it may have started (same author, same title, just after
     * the claim); otherwise mark the slot failed. Either way it is never posted again.
     */
    private function settleInterrupted(CarbonInterface $now): void
    {
        $stale = Run::query()
            ->where('status', Run::PENDING)
            ->where('created_at', '<', $now->copy()->subMinutes(self::STALE_MINUTES))
            ->with('schedule')
            ->limit(50)
            ->get();

        foreach ($stale as $run) {
            $schedule = $run->schedule;
            $discussion = $schedule !== null && $schedule->author_id !== null ? Discussion::query()
                ->where('user_id', $schedule->author_id)
                ->where('title', $run->title)
                ->whereBetween('created_at', [$run->created_at, $run->created_at->copy()->addMinutes(self::STALE_MINUTES)])
                ->orderBy('id')
                ->first() : null;

            if ($discussion instanceof Discussion) {
                $run->status = Run::POSTED;
                $run->discussion_id = (int) $discussion->id;
                if ($schedule !== null && $schedule->last_discussion_id !== (int) $discussion->id) {
                    Schedule::query()->whereKey($schedule->id)->increment('run_count', 1, [
                        'last_run_at' => $discussion->created_at,
                        'last_discussion_id' => $discussion->id,
                    ]);
                }
            } else {
                $run->status = Run::FAILED;
                $run->message = $this->translator->trans('ernestdefoe-encore.api.interrupted');
            }
            $run->save();
        }
    }

    private function keepDays(): int
    {
        $value = $this->settings->get('ernestdefoe-encore.log_days');
        $days = is_numeric($value) ? (int) $value : 0;

        return $days > 0 ? max(self::KEEP_DAYS_MIN, min(self::KEEP_DAYS_MAX, $days)) : self::KEEP_DAYS_DEFAULT;
    }
}
