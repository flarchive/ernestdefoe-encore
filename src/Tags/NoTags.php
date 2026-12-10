<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tags;

use Flarum\User\User;

/** flarum/tags is off: schedules have no tags, and nothing about tags can refuse a post. */
class NoTags implements TagRules
{
    public function relationship(array $tagIds): ?array
    {
        return null;
    }

    public function problem(User $author, array $tagIds): ?string
    {
        return null;
    }
}
