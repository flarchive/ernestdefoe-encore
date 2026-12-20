<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use ErnestDefoe\Encore\Event\Posted;
use ErnestDefoe\Encore\Tags\TagRules;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\ErrorHandling\Registry;
use Flarum\Foundation\ValidationException;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Laminas\Diactoros\ServerRequest;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tobyz\JsonApiServer\Exception\UnprocessableEntityException;

/**
 * Posts one slot of a schedule.
 *
 * The slot is CLAIMED first: its run row is inserted under a unique (schedule, slot) key and
 * committed before the discussion is started. A second run that reaches the same slot (two
 * overlapping scheduler runs, a retry after a deploy restarted PHP mid-run) fails that insert
 * and posts nothing. The discussion is started through core's own discussion endpoint as the
 * author, so approval, tag permissions, mentions, subscriptions, notifications and search
 * indexing behave exactly as for a discussion from the composer.
 */
class Poster
{
    public function __construct(
        // JsonApi lazily: it builds every API resource, ours (which uses this class) included.
        private readonly Container $container,
        private readonly Authors $authors,
        private readonly Template $template,
        private readonly TagRules $tags,
        private readonly Dispatcher $events,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $log,
        private readonly Registry $errors,
    ) {
    }

    /** Null when the slot was already claimed (posted, or being posted, by another run). */
    public function post(Schedule $schedule, CarbonInterface $slot, int $missed = 0, bool $manual = false): ?Run
    {
        $count = $schedule->run_count + 1;
        $run = $this->claim($schedule, $slot, $missed, $manual, $this->title($schedule, $slot, $count));
        if ($run === null) {
            return null;
        }

        try {
            $discussion = $this->start($schedule, $run->title, $this->template->render($schedule->body, $schedule, $slot, $count));
        } catch (\Throwable $e) {
            return $this->failed($schedule, $run, $this->describe($e));
        }

        return $this->posted($schedule, $run, $discussion);
    }

    public function title(Schedule $schedule, CarbonInterface $slot, int $count): string
    {
        return mb_substr(trim($this->template->render($schedule->title, $schedule, $slot, $count)), 0, Schedule::TITLE_MAX);
    }

    private function claim(Schedule $schedule, CarbonInterface $slot, int $missed, bool $manual, string $title): ?Run
    {
        $run = new Run();
        $run->schedule_id = $schedule->id;
        $run->slot_key = ($manual ? 'manual ' : '').$slot->copy()->utc()->format('Y-m-d H:i');
        $run->slot_at = $slot->copy()->utc();
        $run->title = $title;
        $run->status = Run::PENDING;
        $run->missed = $missed;
        $run->created_at = Carbon::now();

        try {
            // In its own (nested) transaction: on PostgreSQL a failed insert aborts the transaction
            // around it, so inside someone else's the claim must roll back to a savepoint alone.
            $run->getConnection()->transaction(fn () => $run->save());
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $run;
    }

    private function failed(Schedule $schedule, Run $run, string $message): Run
    {
        $run->status = Run::FAILED;
        $run->message = mb_substr($message, 0, 500);
        $run->save();

        $schedule->last_error = $run->message;
        $schedule->save();
        $this->log->warning('[encore] schedule '.$schedule->id.' slot '.$run->slot_key.' not posted: '.$message);

        return $run;
    }

    private function posted(Schedule $schedule, Run $run, Discussion $discussion): Run
    {
        // Sticky and lock, from the integrations listening while their extensions are enabled.
        $moderator = $schedule->user_id !== null ? User::query()->find($schedule->user_id) : null;
        $event = new Posted($schedule, $discussion, $schedule->last_discussion_id, $moderator ?? $discussion->user ?? new User());
        $this->events->dispatch($event);

        $run->status = Run::POSTED;
        $run->discussion_id = (int) $discussion->id;
        $run->message = $event->notes === [] ? null : mb_substr(implode(' ', $event->notes), 0, 500);
        $run->save();

        // Atomic: Post now and the scheduler may finish at once.
        Schedule::query()->whereKey($schedule->id)->increment('run_count', 1, [
            'last_run_at' => Carbon::now(),
            'last_discussion_id' => $discussion->id,
            'last_error' => null,
        ]);
        $schedule->refresh();

        return $run;
    }

    private function start(Schedule $schedule, string $title, string $content): Discussion
    {
        $author = $schedule->author_id !== null ? User::query()->find($schedule->author_id) : null;
        if (! $author instanceof User) {
            throw new ValidationException(['author' => $this->translator->trans('ernestdefoe-encore.api.author_gone')]);
        }

        if (! $this->authors->allows($schedule->user_id, (int) $author->id)) {
            throw new ValidationException(['author' => $this->translator->trans('ernestdefoe-encore.api.author_not_allowed', ['name' => $author->display_name])]);
        }

        $tagIds = $schedule->tagIds();
        if (($problem = $this->authors->problem($author, $tagIds)) !== null) {
            throw new ValidationException(['author' => $problem.' '.$this->translator->trans('ernestdefoe-encore.api.fix_in_edit')]);
        }

        $data = ['type' => 'discussions', 'attributes' => ['title' => $title, 'content' => $content]];
        if (($tags = $this->tags->relationship($tagIds)) !== null) {
            $data['relationships'] = ['tags' => $tags];
        }

        // A fresh request: process() merges the base request's body into ours, and the request
        // this runs in (Post now) carries the schedule's.
        $discussion = $this->container->make(JsonApi::class)->forResource(DiscussionResource::class)
            ->forEndpoint('create')
            ->withRequest(new ServerRequest())
            ->process(['data' => $data], [], ['actor' => $author]);

        if (! $discussion instanceof Discussion) {
            throw new \RuntimeException('The discussion endpoint returned no discussion.');
        }

        return $discussion;
    }

    private function describe(\Throwable $e): string
    {
        // Core's own tag rules (a count, say) come back as raw validator text: say what to do instead.
        if ($e instanceof ValidationException && array_key_exists('tags', $e->getRelationships())) {
            return $this->translator->trans('ernestdefoe-encore.api.post_tags_refused');
        }

        if ($e instanceof ValidationException) {
            return implode(' ', array_map('strval', array_merge(array_values($e->getAttributes()), array_values($e->getRelationships()))));
        }

        if ($e instanceof UnprocessableEntityException) {
            return implode(' ', array_map(fn (mixed $error): string => is_array($error) && is_string($error['detail'] ?? null) ? $error['detail'] : '', $e->errors));
        }

        // Anything else is shown to moderators, so never its raw message (a database error's has the
        // SQL in it): a refusal Flarum knows gets its own line, an unexpected error a generic one.
        // The full message goes to the forum's log either way.
        $handled = $this->errors->handle($e);
        if ($handled->shouldBeReported()) {
            $this->log->error('[encore] posting failed', ['exception' => $e]);

            return $this->translator->trans('ernestdefoe-encore.api.post_error');
        }

        return match ($handled->getType()) {
            'permission_denied' => $this->translator->trans('ernestdefoe-encore.api.post_permission_denied'),
            'too_many_requests' => $this->translator->trans('ernestdefoe-encore.api.post_too_fast'),
            default => $this->translator->trans('ernestdefoe-encore.api.post_refused', ['reason' => $handled->getType()]),
        };
    }
}
