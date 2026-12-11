<?php

declare(strict_types=1);

/*
 * Encore for Flarum 2: discussions that post themselves on a schedule.
 *
 * Moderators with "Manage scheduled discussions" keep schedules on the /encore page
 * (Api\ScheduleResource). The scheduler runs `encore:run` every minute (Console\RunSchedulesCommand),
 * which posts each due slot once through core's own discussion endpoint (Poster).
 *
 * String literals only below, never one of our class constants read at load time: it would
 * autoload during boot and fatal every request while a deploy swaps composer's autoload map.
 */

use ErnestDefoe\Encore\Api\ForumFields;
use ErnestDefoe\Encore\Api\RunResource;
use ErnestDefoe\Encore\Api\ScheduleResource;
use ErnestDefoe\Encore\Console\RunSchedulesCommand;
use ErnestDefoe\Encore\EncoreServiceProvider;
use ErnestDefoe\Encore\Event\Posted;
use ErnestDefoe\Encore\Integration\Lock;
use ErnestDefoe\Encore\Integration\Sticky;
use ErnestDefoe\Encore\Listener\CheckAuthorsSetting;
use ErnestDefoe\Encore\Tags\TagsServiceProvider;
use Flarum\Api\Resource\ForumResource;
use Flarum\Extend;
use Flarum\Settings\Event\Saving as SettingsSaving;
use Illuminate\Console\Scheduling\Event;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        // The schedules page is a lazy chunk, fetched when first opened.
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less')
        ->route('/encore', 'ernestdefoe-encore.schedules'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    new Extend\Locales(__DIR__.'/locale'),

    // String literal, not Runner::KEEP_DAYS_DEFAULT: extend.php must not autoload our classes at boot.
    (new Extend\Settings())
        ->default('ernestdefoe-encore.log_days', 365),

    (new Extend\Event())
        ->listen(SettingsSaving::class, CheckAuthorsSetting::class),

    new Extend\ApiResource(ScheduleResource::class),
    new Extend\ApiResource(RunResource::class),

    (new Extend\ApiResource(ForumResource::class))
        ->fields(ForumFields::class),

    (new Extend\ServiceProvider())
        ->register(EncoreServiceProvider::class),

    // Tags, sticky and lock, wired in only while those extensions are enabled.
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-tags', fn (): array => [
            (new Extend\ServiceProvider())->register(TagsServiceProvider::class),
        ])
        ->whenExtensionEnabled('flarum-sticky', fn (): array => [
            (new Extend\Event())->listen(Posted::class, Sticky::class),
        ])
        ->whenExtensionEnabled('flarum-lock', fn (): array => [
            (new Extend\Event())->listen(Posted::class, Lock::class),
        ]),

    // Every minute; the command posts only what is due. No arguments: a keyed `--flag` would be
    // rendered `--flag='1'`, which a value-less option refuses (silently, output goes nowhere).
    (new Extend\Console())
        ->command(RunSchedulesCommand::class)
        ->schedule(RunSchedulesCommand::class, function (Event $event): void {
            $event->everyMinute()->withoutOverlapping(10);
        }),
];
