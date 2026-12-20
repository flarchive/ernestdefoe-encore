<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\CarbonInterface;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A discussion that posts itself on a schedule.
 *
 * Times: time_of_day and the dates are the schedule's own wall clock in `timezone`; next_run_at,
 * last_run_at and every run's slot_at are UTC.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $author_id
 * @property string $title
 * @property string $body
 * @property string $tag_ids
 * @property string $frequency
 * @property int|null $interval_days
 * @property string|null $weekdays
 * @property int|null $month_day
 * @property string $time_of_day
 * @property string $timezone
 * @property CarbonInterface $starts_on
 * @property CarbonInterface|null $ends_on
 * @property int|null $max_runs
 * @property int $run_count
 * @property bool $sticky
 * @property bool $locked
 * @property bool $unsticky_previous
 * @property bool $lock_previous
 * @property bool $is_paused
 * @property CarbonInterface|null $next_run_at
 * @property CarbonInterface|null $last_run_at
 * @property int|null $last_discussion_id
 * @property string|null $last_error
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 * @property-read User|null $author
 * @property-read Discussion|null $lastDiscussion
 */
class Schedule extends AbstractModel
{
    public const FREQUENCIES = ['once', 'daily', 'weekly', 'monthly', 'interval'];

    /** The limits the API checks and the preview clamps to. */
    public const TITLE_MAX = 200;
    public const BODY_MAX = 60000;
    public const INTERVAL_MAX = 365;
    public const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';

    protected $table = 'encore_schedules';

    public $timestamps = true;

    protected $casts = [
        'user_id' => 'integer',
        'author_id' => 'integer',
        'interval_days' => 'integer',
        'month_day' => 'integer',
        'starts_on' => 'date',
        'ends_on' => 'date',
        'max_runs' => 'integer',
        'run_count' => 'integer',
        'sticky' => 'boolean',
        'locked' => 'boolean',
        'unsticky_previous' => 'boolean',
        'lock_previous' => 'boolean',
        'is_paused' => 'boolean',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
        'last_discussion_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<Discussion, $this> */
    public function lastDiscussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class, 'last_discussion_id');
    }

    /** @return list<int> */
    public function tagIds(): array
    {
        $ids = json_decode($this->tag_ids, true);

        return is_array($ids) ? array_values(array_map('intval', array_filter($ids, 'is_numeric'))) : [];
    }

    /** @return list<int> ISO days, 1 = Monday */
    public function weekdayList(): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', (string) $this->weekdays)),
            fn (int $day): bool => $day >= 1 && $day <= 7
        )));
    }
}
