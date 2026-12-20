<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Listener;

use ErnestDefoe\Encore\Authors;
use Flarum\Foundation\ValidationException;
use Flarum\Settings\Event\Saving;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Refuses an "Accounts moderators can post as" list naming an account that doesn't exist. Before
 * 1.0.1 such a name was dropped silently and moderators were only ever offered themselves.
 */
class CheckAuthorsSetting
{
    public function __construct(
        private readonly Authors $authors,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function handle(Saving $event): void
    {
        $raw = $event->settings['ernestdefoe-encore.authors'] ?? null;
        if (! is_string($raw)) {
            return;
        }

        $unknown = $this->authors->unknown($raw);
        if ($unknown !== []) {
            throw new ValidationException(['ernestdefoe-encore.authors' => $this->translator->trans(
                'ernestdefoe-encore.api.unknown_authors',
                ['names' => implode(', ', $unknown)]
            )]);
        }
    }
}
