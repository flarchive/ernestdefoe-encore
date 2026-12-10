<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use ErnestDefoe\Encore\Tags\TagRules;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Support\Collection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Who a schedule may post as: the moderator who set it up, or one of the accounts the admin lists
 * under "Accounts moderators may post as" (a bot, say). And, in words a moderator can act on,
 * why an account cannot start a discussion in the schedule's tags.
 */
class Authors
{
    /** @var list<int>|null */
    private ?array $allowed = null;

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly TagRules $tags,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** @return Collection<int, User> the admin's accounts, in one query */
    public function accounts(?string $raw = null): Collection
    {
        $names = self::names($raw ?? $this->setting());
        if ($names === []) {
            return new Collection();
        }

        $ids = array_map('intval', array_filter($names, 'ctype_digit'));
        $usernames = array_values(array_filter($names, fn (string $name): bool => ! ctype_digit($name)));

        return User::query()
            ->where(fn ($query) => $query->whereIn('id', $ids)->orWhereIn('username', $usernames))
            ->orderBy('username')
            ->get();
    }

    /** May a schedule owned by $ownerId post as $authorId? */
    public function allows(?int $ownerId, int $authorId): bool
    {
        if ($ownerId !== null && $ownerId === $authorId) {
            return true;
        }

        $this->allowed ??= array_values(array_map(fn (User $user): int => (int) $user->id, $this->accounts()->all()));

        return in_array($authorId, $this->allowed, true);
    }

    /**
     * Why $author cannot start a discussion in these tags; null when it can.
     *
     * @param list<int> $tagIds
     */
    public function problem(User $author, array $tagIds): ?string
    {
        $account = ['name' => $author->display_name];

        if (! $author->can('startDiscussion')) {
            return $this->translator->trans('ernestdefoe-encore.api.author_cannot_start', $account);
        }

        return $this->tags->problem($author, $tagIds);
    }

    /**
     * The names in $raw that match no account, so the admin hears about a typo, a display name
     * or an email instead of the picker quietly offering only "myself".
     *
     * @return list<string>
     */
    public function unknown(string $raw): array
    {
        $found = $this->accounts($raw);
        $ids = array_map(fn (User $user): string => (string) $user->id, $found->all());
        $usernames = array_map(fn (User $user): string => mb_strtolower((string) $user->username), $found->all());

        return array_values(array_filter(
            self::names($raw),
            fn (string $name): bool => ! in_array($name, $ids, true) && ! in_array(mb_strtolower($name), $usernames, true)
        ));
    }

    private function setting(): string
    {
        $raw = $this->settings->get('ernestdefoe-encore.authors');

        return is_string($raw) ? $raw : '';
    }

    /**
     * Usernames or ids, split on commas and spaces; a leading @ (as in a mention) is dropped.
     *
     * @return list<string>
     */
    private static function names(string $raw): array
    {
        $parts = preg_split('/[\s,]+/', $raw);
        $names = array_map(fn (string $part): string => ltrim($part, '@'), is_array($parts) ? $parts : []);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $name !== '')));
    }
}
