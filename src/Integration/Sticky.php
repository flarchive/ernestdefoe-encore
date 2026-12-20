<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Integration;

use ErnestDefoe\Encore\Event\Posted;

/** flarum/sticky, wired in only while it is enabled: sticky the new discussion, unsticky the last one. */
class Sticky extends Tidy
{
    protected function wanted(Posted $event): array
    {
        return [$event->schedule->sticky, $event->schedule->unsticky_previous];
    }

    protected function ability(): string
    {
        return 'sticky';
    }

    protected function column(): string
    {
        return 'is_sticky';
    }

    /** @return array{0: bool, 1: bool} */
    protected function values(): array
    {
        return [true, false];
    }

    protected function refusedKey(): string
    {
        return 'ernestdefoe-encore.api.cannot_sticky';
    }
}
