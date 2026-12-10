<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tags;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Symfony\Contracts\Translation\TranslatorInterface;

/** flarum/tags is on (bound by TagsServiceProvider through Extend\Conditional). */
class FlarumTags implements TagRules
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function relationship(array $tagIds): ?array
    {
        return $tagIds === [] ? null : ['data' => array_map(fn (int $id): array => ['type' => 'tags', 'id' => (string) $id], $tagIds)];
    }

    public function problem(User $author, array $tagIds): ?string
    {
        // A member's new discussion must carry a tag; an empty list is refused too.
        if ($tagIds === []) {
            return $author->hasPermission('bypassTagCounts') ? null : $this->translator->trans('ernestdefoe-encore.api.needs_tag');
        }

        $tags = Tag::query()->whereIn('id', $tagIds)->get();
        if ($tags->count() !== count(array_unique($tagIds))) {
            return $this->translator->trans('ernestdefoe-encore.api.tag_missing');
        }

        // A restricted tag must be visible to the account as well, or core answers 404.
        $refused = $tags->reject(fn (Tag $tag): bool => $author->can('viewForum', $tag) && $author->can('startDiscussion', $tag));

        return $refused->isEmpty() ? null : $this->translator->trans(
            'ernestdefoe-encore.api.author_cannot_start_in_tags',
            ['name' => $author->display_name, 'tags' => $refused->pluck('name')->implode(', ')]
        );
    }
}
