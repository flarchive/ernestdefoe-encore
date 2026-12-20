<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Integration;

use ErnestDefoe\Encore\Event\Posted;
use Flarum\Discussion\Discussion;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sets one flag on the new discussion and/or the previous one, if the moderator who set up the
 * schedule may. Quietly, on the column: no "stickied/locked the discussion" event post under a
 * thread that just started. What it could not do goes in the run log.
 */
abstract class Tidy
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /** @return array{0: bool, 1: bool} whether to change the new discussion, and the previous one */
    abstract protected function wanted(Posted $event): array;

    abstract protected function ability(): string;

    abstract protected function column(): string;

    /** @return array{0: bool, 1: bool} the value for the new discussion, and the previous one */
    abstract protected function values(): array;

    abstract protected function refusedKey(): string;

    public function handle(Posted $event): void
    {
        [$new, $previous] = $this->wanted($event);
        [$newValue, $previousValue] = $this->values();

        if ($new && $this->allowed($event, $event->discussion)) {
            $event->discussion->setAttribute($this->column(), $newValue);
            $event->discussion->save();
        }

        $last = $previous && $event->previousId !== null ? Discussion::query()->find($event->previousId) : null;
        if ($last instanceof Discussion && $this->allowed($event, $last)) {
            $last->setAttribute($this->column(), $previousValue);
            $last->save();
        }
    }

    private function allowed(Posted $event, Discussion $discussion): bool
    {
        if ($event->moderator->can($this->ability(), $discussion)) {
            return true;
        }

        $note = $this->translator->trans($this->refusedKey(), ['name' => $event->moderator->display_name]);
        if (! in_array($note, $event->notes, true)) {
            $event->notes[] = $note;
        }

        return false;
    }
}
