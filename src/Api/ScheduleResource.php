<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Api;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use ErnestDefoe\Encore\Authors;
use ErnestDefoe\Encore\Poster;
use ErnestDefoe\Encore\Recurrence;
use ErnestDefoe\Encore\Run;
use ErnestDefoe\Encore\Schedule;
use ErnestDefoe\Encore\Template;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Discussion\Discussion;
use Flarum\Formatter\Formatter;
use Flarum\Foundation\ValidationException;
use Flarum\Http\SlugManager;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * The `encore-schedules` type, for members with "Manage scheduled discussions".
 *
 * GET/POST          /api/encore-schedules
 * GET/PATCH/DELETE  /api/encore-schedules/{id}
 * POST              /api/encore-schedules/preview    {data.attributes} → the next slot, rendered
 * POST              /api/encore-schedules/{id}/post  post now (its own slot, never a scheduled one)
 *
 * @extends AbstractDatabaseResource<Schedule>
 */
class ScheduleResource extends AbstractDatabaseResource
{
    public const PERMISSION = 'ernestdefoe-encore.manage';

    public function __construct(
        private readonly Recurrence $recurrence,
        private readonly Template $template,
        private readonly Authors $authors,
        private readonly Poster $poster,
        private readonly Formatter $formatter,
        private readonly SlugManager $slugs,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function type(): string
    {
        return 'encore-schedules';
    }

    public function model(): string
    {
        return Schedule::class;
    }

    /** @param Builder<Schedule> $query */
    public function scope(Builder $query, BaseContext $context): void
    {
        if (! $context->getActor()->can(self::PERMISSION)) {
            // Nothing for anyone else (Laravel compiles an empty whereIn to a false condition).
            $query->whereIn('id', []);
        }
    }

    public function endpoints(): array
    {
        // Only a discussion the viewer may see lends the card its title and link.
        $visible = fn (BelongsTo $query, Context $context) => $query->whereVisibleTo($context->getActor());

        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can(self::PERMISSION)
                ->defaultInclude(['author'])
                ->eagerLoad(['author.groups'])
                ->eagerLoadWhere('lastDiscussion', $visible)
                ->defaultSort('-createdAt')
                ->paginate(50, 100),
            Endpoint\Show::make()
                ->authenticated()
                ->can(self::PERMISSION)
                ->defaultInclude(['author'])
                ->eagerLoadWhere('lastDiscussion', $visible),
            Endpoint\Create::make()
                ->authenticated()
                ->can(self::PERMISSION)
                ->defaultInclude(['author']),
            Endpoint\Update::make()
                ->authenticated()
                ->can(self::PERMISSION)
                ->defaultInclude(['author'])
                ->eagerLoadWhere('lastDiscussion', $visible),
            Endpoint\Delete::make()
                ->authenticated()
                ->can(self::PERMISSION),
            Endpoint\Endpoint::make('preview')
                ->route('POST', '/preview')
                ->authenticated()
                ->can(self::PERMISSION)
                ->action(fn (Context $context): array => $this->preview($context))
                ->response(fn (BaseContext $context, array $data): JsonResponse => new JsonResponse(['data' => $data])),
            Endpoint\Endpoint::make('post')
                ->route('POST', '/{id}/post')
                ->authenticated()
                ->can(self::PERMISSION)
                ->action(fn (Context $context): array => $this->postNow($context))
                ->response(fn (BaseContext $context, array $data): JsonResponse => new JsonResponse(['data' => $data])),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('title')->requiredOnCreate()->writable()->minLength(1)->maxLength(Schedule::TITLE_MAX),
            Schema\Str::make('body')->requiredOnCreate()->writable()->minLength(1)->maxLength(Schedule::BODY_MAX),
            Schema\Arr::make('tagIds')
                ->writable()
                ->rule(fn () => fn (string $attribute, mixed $value, \Closure $fail) => $this->intList($value, 1, PHP_INT_MAX, 20) ?? $fail($this->translator->trans('ernestdefoe-encore.api.invalid_tags')))
                ->get(fn (Schedule $schedule): array => $schedule->tagIds())
                ->set(function (Schedule $schedule, mixed $value): void {
                    $schedule->tag_ids = (string) json_encode($this->intList($value, 1, PHP_INT_MAX, 20) ?? []);
                }),
            Schema\Str::make('frequency')->requiredOnCreate()->writable()->in(Schedule::FREQUENCIES),
            Schema\Integer::make('intervalDays')->writable()->nullable()->min(1)->max(Schedule::INTERVAL_MAX),
            Schema\Arr::make('weekdays')
                ->writable()
                ->rule(fn () => fn (string $attribute, mixed $value, \Closure $fail) => $this->intList($value, 1, 7, 7) ?? $fail($this->translator->trans('ernestdefoe-encore.api.invalid_weekdays')))
                ->get(fn (Schedule $schedule): array => $schedule->weekdayList())
                ->set(function (Schedule $schedule, mixed $value): void {
                    $days = $this->intList($value, 1, 7, 7) ?? [];
                    sort($days);
                    $schedule->weekdays = $days === [] ? null : implode(',', $days);
                }),
            Schema\Integer::make('monthDay')->writable()->nullable()->min(1)->max(31),
            Schema\Str::make('timeOfDay')->requiredOnCreate()->writable()->regex(Schedule::TIME_PATTERN),
            Schema\Str::make('timezone')
                ->requiredOnCreate()
                ->writable()
                ->maxLength(64)
                ->rule(fn () => fn (string $attribute, mixed $value, \Closure $fail) => is_string($value) && Recurrence::validTimezone($value) ? null : $fail($this->translator->trans('ernestdefoe-encore.api.invalid_timezone'))),
            Schema\Date::make('startsOn')->requiredOnCreate()->writable(),
            Schema\Date::make('endsOn')->writable()->nullable(),
            Schema\Integer::make('maxRuns')->writable()->nullable()->min(1)->max(100000),
            Schema\Boolean::make('sticky')->writable(),
            Schema\Boolean::make('locked')->writable(),
            Schema\Boolean::make('unstickyPrevious')->writable(),
            Schema\Boolean::make('lockPrevious')->writable(),
            Schema\Boolean::make('isPaused')->writable(),
            Schema\Integer::make('authorId')->writable()->nullable(),

            ...$this->derivedFields(),

            Schema\Relationship\ToOne::make('author')->type('users')->includable(),
        ];
    }

    /**
     * What the schedule has done so far: read-only.
     *
     * @return list<Schema\Attribute>
     */
    private function derivedFields(): array
    {
        return [
            Schema\Integer::make('runCount'),
            Schema\DateTime::make('nextRunAt'),
            Schema\DateTime::make('lastRunAt'),
            Schema\Str::make('lastError')->nullable(),
            Schema\DateTime::make('createdAt'),
            Schema\Str::make('lastDiscussionTitle')
                ->nullable()
                ->get(fn (Schedule $schedule): ?string => $schedule->lastDiscussion?->title),
            Schema\Str::make('lastDiscussionSlug')
                ->nullable()
                ->get(fn (Schedule $schedule): ?string => $schedule->lastDiscussion instanceof Discussion
                    ? $this->slugs->forResource(Discussion::class)->toSlug($schedule->lastDiscussion)
                    : null),
        ];
    }

    /** @return list<SortColumn> */
    public function sorts(): array
    {
        return [
            SortColumn::make('createdAt'),
            SortColumn::make('nextRunAt'),
        ];
    }

    /** @param Context $context */
    public function creating(object $model, BaseContext $context): ?object
    {
        $model->user_id = (int) $context->getActor()->id;
        $model->author_id ??= (int) $context->getActor()->id;
        // The columns' defaults, on the model too: the response is built from it, not re-read.
        $model->run_count ??= 0;
        foreach (['sticky', 'locked', 'unsticky_previous', 'lock_previous', 'is_paused'] as $flag) {
            $model->setAttribute($flag, (bool) $model->getAttribute($flag));
        }

        return $model;
    }

    /** @param Context $context */
    public function saving(object $model, BaseContext $context): ?object
    {
        $actor = $context->getActor();
        $this->validate($model, $actor);

        // A moderator who picks themself becomes the one the schedule posts for.
        if ($model->author_id === (int) $actor->id) {
            $model->user_id = (int) $actor->id;
        }

        // From now: slots that passed while it was paused or being edited are not posted late.
        $model->next_run_at = $this->recurrence->next($model, Carbon::now());

        return $model;
    }

    private function validate(Schedule $schedule, User $actor): void
    {
        $errors = [];

        if ($schedule->frequency === 'weekly' && $schedule->weekdayList() === []) {
            $errors['weekdays'] = $this->translator->trans('ernestdefoe-encore.api.weekdays_required');
        }
        if ($schedule->frequency === 'monthly' && $schedule->month_day === null) {
            $errors['monthDay'] = $this->translator->trans('ernestdefoe-encore.api.month_day_required');
        }
        if ($schedule->frequency === 'interval' && $schedule->interval_days === null) {
            $errors['intervalDays'] = $this->translator->trans('ernestdefoe-encore.api.interval_required');
        }

        if ($schedule->ends_on !== null && $schedule->ends_on->lessThan($schedule->starts_on)) {
            $errors['endsOn'] = $this->translator->trans('ernestdefoe-encore.api.ends_before_start');
        }

        // A schedule that posts as another moderator (not one of the admin's accounts) says what
        // that person posts: only they, or an admin, may change its words or tags.
        if ($schedule->exists && $schedule->isDirty(['title', 'body', 'tag_ids']) && ! $actor->isAdmin()
            && $schedule->author_id !== null && $schedule->author_id !== (int) $actor->id
            && ! $this->authors->allows(null, $schedule->author_id)) {
            $errors['authorId'] = $this->translator->trans('ernestdefoe-encore.api.author_only', ['name' => (string) User::query()->find($schedule->author_id)?->display_name]);
        }

        // Choosing the author or the tags checks the author can post there; pausing never does.
        if ((! $schedule->exists || $schedule->isDirty(['author_id', 'tag_ids'])) && ($error = $this->authorError($schedule, $actor)) !== null) {
            $errors['authorId'] = $error;
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    private function authorError(Schedule $schedule, User $actor): ?string
    {
        $author = $schedule->author_id !== null ? User::query()->find($schedule->author_id) : null;
        if (! $author instanceof User) {
            return $this->translator->trans('ernestdefoe-encore.api.author_gone');
        }

        if ((int) $author->id !== (int) $actor->id && ! $this->authors->allows($schedule->user_id, (int) $author->id)) {
            return $this->translator->trans('ernestdefoe-encore.api.author_not_allowed', ['name' => $author->display_name]);
        }

        return $this->authors->problem($author, $schedule->tagIds());
    }

    /**
     * The schedule as the form has it now, unsaved: its next slots and what it would post.
     *
     * @return array<string, mixed>
     */
    private function preview(Context $context): array
    {
        $body = $context->body() ?? [];
        $attributes = Arr::get($body, 'data.attributes', []);
        $id = Arr::get($body, 'data.id');
        $schedule = $this->draft(is_array($attributes) ? $attributes : [], is_numeric($id) ? Schedule::query()->find((int) $id) : null);

        $slot = $this->recurrence->next($schedule, Carbon::now());
        $at = $slot ?? Carbon::now();
        $count = $schedule->run_count + 1;

        $following = [];
        for ($from = $slot; $from !== null && count($following) < 4;) {
            $from = $this->recurrence->next($schedule, $from);
            if ($from !== null) {
                $following[] = $from->toIso8601String();
            }
        }

        $text = $this->template->render($schedule->body, $schedule, $at, $count);

        return [
            'nextRunAt' => $slot?->toIso8601String(),
            'following' => $following,
            'title' => $this->poster->title($schedule, $at, $count),
            // Parsed and rendered by the forum's own formatter, as the post will be.
            'bodyHtml' => $text === '' ? '' : $this->formatter->render($this->formatter->parse($text, null, $context->getActor())),
        ];
    }

    /**
     * A schedule from half-typed form values, each clamped to what the API would accept. Never saved.
     *
     * @param array<mixed> $attributes
     */
    private function draft(array $attributes, ?Schedule $existing): Schedule
    {
        $number = fn (string $key, int $max): ?int => is_numeric($attributes[$key] ?? null) ? max(1, min($max, (int) $attributes[$key])) : null;
        $frequency = $this->str($attributes, 'frequency');
        $time = $this->str($attributes, 'timeOfDay');
        $tz = $this->str($attributes, 'timezone');

        $schedule = $existing ?? new Schedule();
        $schedule->title = mb_substr($this->str($attributes, 'title'), 0, Schedule::TITLE_MAX);
        $schedule->body = mb_substr($this->str($attributes, 'body'), 0, Schedule::BODY_MAX);
        $schedule->frequency = in_array($frequency, Schedule::FREQUENCIES, true) ? $frequency : 'once';
        $schedule->interval_days = $number('intervalDays', Schedule::INTERVAL_MAX);
        $schedule->weekdays = implode(',', $this->intList($attributes['weekdays'] ?? [], 1, 7, 7) ?? []);
        $schedule->month_day = $number('monthDay', 31);
        $schedule->time_of_day = preg_match(Schedule::TIME_PATTERN, $time) === 1 ? $time : '09:00';
        $schedule->timezone = Recurrence::validTimezone($tz) ? $tz : 'UTC';
        $schedule->starts_on = $this->date($this->str($attributes, 'startsOn')) ?? CarbonImmutable::now();
        $schedule->ends_on = $this->date($this->str($attributes, 'endsOn'));
        $schedule->max_runs = $number('maxRuns', 100000);
        $schedule->run_count ??= 0;

        return $schedule;
    }

    /** @return array<string, mixed> */
    private function postNow(Context $context): array
    {
        $schedule = $context->model;
        if (! $schedule instanceof Schedule) {
            throw new \Tobyz\JsonApiServer\Exception\NotFoundException();
        }

        $run = $this->poster->post($schedule, Carbon::now(), 0, true);
        if ($run === null) {
            throw new ValidationException(['schedule' => $this->translator->trans('ernestdefoe-encore.api.already_posted')]);
        }

        if ($run->status === Run::FAILED) {
            throw new ValidationException(['schedule' => (string) $run->message]);
        }

        // It counts toward "end after N posts".
        if ($schedule->next_run_at !== null) {
            $schedule->next_run_at = $this->recurrence->next($schedule, $schedule->next_run_at->copy()->subSecond());
            $schedule->save();
        }

        return ['status' => $run->status, 'discussionId' => $run->discussion_id];
    }

    /** @return list<int>|null null when $value is not a list of whole numbers in range */
    private function intList(mixed $value, int $min, int $max, int $most): ?array
    {
        if (! is_array($value) || count($value) > $most) {
            return null;
        }

        $out = [];
        foreach ($value as $item) {
            if (! (is_int($item) || (is_string($item) && ctype_digit($item))) || (int) $item < $min || (int) $item > $max) {
                return null;
            }
            $out[] = (int) $item;
        }

        return array_values(array_unique($out));
    }

    /** @param array<mixed> $attributes */
    private function str(array $attributes, string $key): string
    {
        return is_string($attributes[$key] ?? null) ? trim($attributes[$key]) : '';
    }

    private function date(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('Y-m-d', $value);

        return $date instanceof CarbonImmutable ? $date->startOfDay() : null;
    }
}
