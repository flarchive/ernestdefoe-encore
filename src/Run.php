<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\CarbonInterface;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One slot of a schedule: claimed (pending) before its discussion is started, then posted or failed.
 *
 * @property int $id
 * @property int $schedule_id
 * @property string $slot_key
 * @property CarbonInterface $slot_at
 * @property string $title
 * @property string $status
 * @property int|null $discussion_id
 * @property string|null $message
 * @property int $missed
 * @property CarbonInterface $created_at
 * @property-read Schedule|null $schedule
 * @property-read Discussion|null $discussion
 */
class Run extends AbstractModel
{
    public const PENDING = 'pending';
    public const POSTED = 'posted';
    public const FAILED = 'failed';

    protected $table = 'encore_runs';

    protected $casts = [
        'schedule_id' => 'integer',
        'slot_at' => 'datetime',
        'discussion_id' => 'integer',
        'missed' => 'integer',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<Schedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    /** @return BelongsTo<Discussion, $this> */
    public function discussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class);
    }
}
