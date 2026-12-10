<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tags;

use Flarum\Foundation\AbstractServiceProvider;

/** Registered only while flarum/tags is enabled (extend.php, Extend\Conditional). */
class TagsServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(TagRules::class, FlarumTags::class);
    }
}
