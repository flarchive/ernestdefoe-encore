<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Api;

use ErnestDefoe\Encore\Authors;
use ErnestDefoe\Encore\Recurrence;
use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

/**
 * What the forum payload carries for us. Everyone: one permission check on groups already loaded,
 * no query. Schedule managers only: the accounts they may post as (one query).
 */
class ForumFields
{
    public function __construct(
        private readonly Authors $authors,
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /** @return list<Schema\Attribute> */
    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('encoreCanManage')
                ->get(fn (object $forum, Context $context): bool => $context->getActor()->can(ScheduleResource::PERMISSION)),
            Schema\Arr::make('encoreAuthors')
                ->visible(fn (object $forum, Context $context): bool => $context->getActor()->can(ScheduleResource::PERMISSION))
                ->get(fn (): array => array_values($this->authors->accounts()->map(fn (User $user): array => [
                    'id' => (int) $user->id,
                    'name' => $user->display_name,
                ])->all())),
            Schema\Str::make('encoreTimezone')
                ->nullable()
                ->visible(fn (object $forum, Context $context): bool => $context->getActor()->can(ScheduleResource::PERMISSION))
                ->get(function (): ?string {
                    $zone = $this->settings->get('ernestdefoe-encore.timezone');

                    return is_string($zone) && Recurrence::validTimezone(trim($zone)) ? trim($zone) : null;
                }),
        ];
    }
}
