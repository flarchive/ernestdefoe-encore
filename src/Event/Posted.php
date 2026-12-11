<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Event;

use ErnestDefoe\Encore\Schedule;
use Flarum\Discussion\Discussion;
use Flarum\User\User;

/**
 * A schedule just started a discussion. The Sticky and Lock integrations (Integration\*, wired in
 * only while those extensions are enabled) listen for it; what they could not do goes in $notes,
 * which the run log shows.
 */
class Posted
{
    /** @var list<string> */
    public array $notes = [];

    public function __construct(
        public readonly Schedule $schedule,
        public readonly Discussion $discussion,
        public readonly ?int $previousId,
        // Who the sticky and lock permissions are checked for: the moderator who set it up.
        public readonly User $moderator,
    ) {
    }
}
