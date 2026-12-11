<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tests\integration;

use Carbon\Carbon;
use ErnestDefoe\Encore\Schedule;
use Flarum\Locale\LocaleManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Users: 1 admin, 2 member, 3 moderator (may manage schedules), 10 "forumbot" (a member).
 * Tag 5 "Weekly" is open to members.
 */
abstract class EncoreTestCase extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-sticky', 'flarum-lock', 'ernestdefoe-encore');
        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1, 'password' => 'x', 'joined_at' => Carbon::now()],
                ['id' => 10, 'username' => 'forumbot', 'email' => 'bot@machine.local', 'is_email_confirmed' => 1, 'password' => 'x', 'joined_at' => Carbon::now()],
            ],
            'group_user' => [['user_id' => 3, 'group_id' => 4]],
            'tags' => [['id' => 5, 'name' => 'Weekly', 'slug' => 'weekly', 'position' => 0]],
        ]);
        $this->setting('ernestdefoe-encore.authors', 'forumbot');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** flarum/testing resolves the translator before extensions add their strings. */
    protected function loadStrings(): void
    {
        $this->app()->getContainer()->make(LocaleManager::class)->addTranslations('en', __DIR__.'/../../locale/en.yml');
    }

    /** @param array<string, mixed> $attributes */
    protected function createSchedule(int $as, array $attributes): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/encore-schedules', [
            'authenticatedAs' => $as,
            'json' => ['data' => ['type' => 'encore-schedules', 'attributes' => $attributes + [
                'title' => 'Weekly thread: {date}',
                'body' => 'Week {week}. Post #{count}.',
                'frequency' => 'weekly',
                'weekdays' => [5],
                'timeOfDay' => '09:00',
                'timezone' => 'UTC',
                'startsOn' => '2026-12-01',
                'tagIds' => [5],
            ]]],
        ]));
    }

    /** @return array<string, mixed> */
    protected function json(ResponseInterface $response): array
    {
        $json = json_decode((string) $response->getBody(), true);

        return is_array($json) ? $json : [];
    }

    /** @param array<string, mixed> $attributes */
    protected function schedule(array $attributes = []): Schedule
    {
        $this->app();
        $schedule = new Schedule();
        $schedule->forceFill($attributes + [
            'user_id' => 3,
            'author_id' => 10,
            'title' => 'Daily check-in: {date}',
            'body' => 'How is {weekday} going?',
            'tag_ids' => '[5]',
            'frequency' => 'daily',
            'time_of_day' => '09:00',
            'timezone' => 'UTC',
            'starts_on' => '2026-12-01',
            'next_run_at' => '2026-12-05 09:00:00',
        ]);
        $schedule->save();

        return $schedule;
    }
}
