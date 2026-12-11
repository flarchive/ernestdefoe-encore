<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tags;

use Flarum\User\User;

/** What a schedule's tags mean: nothing without flarum/tags (NoTags), real tags with it (FlarumTags). */
interface TagRules
{
    /**
     * The discussion's `tags` relationship for these ids, or null to send none.
     *
     * @param list<int> $tagIds
     * @return array{data: list<array{type: string, id: string}>}|null
     */
    public function relationship(array $tagIds): ?array;

    /**
     * Why $author cannot start a discussion in these tags; null when it can.
     *
     * @param list<int> $tagIds
     */
    public function problem(User $author, array $tagIds): ?string;
}
