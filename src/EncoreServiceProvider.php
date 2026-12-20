<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use ErnestDefoe\Encore\Tags\NoTags;
use ErnestDefoe\Encore\Tags\TagRules;
use Flarum\Foundation\AbstractServiceProvider;

/** Defaults the integrations replace while their extensions are enabled. */
class EncoreServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        // bindIf: Tags\TagsServiceProvider may have bound the real one already.
        $this->container->bindIf(TagRules::class, NoTags::class);
    }
}
