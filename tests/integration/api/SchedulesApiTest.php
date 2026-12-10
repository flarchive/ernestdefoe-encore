<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Encore\Tests\integration\EncoreTestCase;
use PHPUnit\Framework\Attributes\Test;

class SchedulesApiTest extends EncoreTestCase
{
    #[Test]
    public function only_schedule_managers_see_or_change_schedules(): void
    {
        $this->assertSame(403, $this->send($this->request('GET', '/api/encore-schedules', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame(403, $this->createSchedule(2, [])->getStatusCode());
        $this->assertSame(401, $this->send($this->request('GET', '/api/encore-runs'))->getStatusCode());

        $created = $this->createSchedule(3, []);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $id = $this->json($created)['data']['id'];

        foreach (['GET' => "/api/encore-schedules/$id", 'PATCH' => "/api/encore-schedules/$id", 'DELETE' => "/api/encore-schedules/$id"] as $method => $path) {
            $response = $this->send($this->request($method, $path, ['authenticatedAs' => 2, 'json' => ['data' => ['type' => 'encore-schedules', 'id' => $id, 'attributes' => ['isPaused' => true]]]]));
            $this->assertContains($response->getStatusCode(), [403, 404], "$method $path");
        }
        $this->assertContains($this->send($this->request('POST', "/api/encore-schedules/$id/post", ['authenticatedAs' => 2]))->getStatusCode(), [403, 404]);
        $this->assertSame(0, $this->database()->table('discussions')->count());
        $this->assertSame(403, $this->send($this->request('POST', '/api/encore-schedules/preview', ['authenticatedAs' => 2, 'json' => ['data' => ['attributes' => []]]]))->getStatusCode());

        $forum = $this->json($this->send($this->request('GET', '/api', ['authenticatedAs' => 2])));
        $this->assertFalse($forum['data']['attributes']['encoreCanManage']);
        $this->assertArrayNotHasKey('encoreAuthors', $forum['data']['attributes']);

        $forum = $this->json($this->send($this->request('GET', '/api', ['authenticatedAs' => 3])));
        $this->assertTrue($forum['data']['attributes']['encoreCanManage']);
        $this->assertSame([['id' => 10, 'name' => 'forumbot']], $forum['data']['attributes']['encoreAuthors']);
    }

    #[Test]
    public function a_new_schedule_gets_its_next_slot_and_posts_as_the_moderator_by_default(): void
    {
        Carbon::setTestNow('2026-12-02 12:00:00');

        $response = $this->createSchedule(3, []);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $attributes = $this->json($response)['data']['attributes'];

        // The first Friday after now.
        $this->assertSame('2026-12-04T09:00:00+00:00', $attributes['nextRunAt']);
        $this->assertSame(3, $attributes['authorId']);
        $this->assertSame([5], $attributes['tagIds']);
        $this->assertSame([5], $attributes['weekdays']);
        $this->assertSame(0, $attributes['runCount']);
        $this->assertFalse($attributes['isPaused']);
    }

    #[Test]
    public function bad_rules_and_accounts_are_refused_in_words(): void
    {
        $this->loadStrings();

        $noDays = $this->createSchedule(3, ['weekdays' => []]);
        $this->assertSame(422, $noDays->getStatusCode());
        $this->assertStringContainsString('Choose at least one day', (string) $noDays->getBody());

        $this->assertSame(422, $this->createSchedule(3, ['timezone' => 'Mars/Olympus'])->getStatusCode());
        $this->assertSame(422, $this->createSchedule(3, ['timeOfDay' => '25:00'])->getStatusCode());
        $this->assertSame(422, $this->createSchedule(3, ['frequency' => 'hourly'])->getStatusCode());
        $this->assertSame(422, $this->createSchedule(3, ['frequency' => 'daily', 'startsOn' => '2026-12-10', 'endsOn' => '2026-12-01'])->getStatusCode());

        // Member 2 is not on the admin's list: a moderator cannot post as them.
        $other = $this->createSchedule(3, ['authorId' => 2]);
        $this->assertSame(422, $other->getStatusCode());
        $this->assertStringContainsString("normal isn't an account moderators can post as", $this->json($other)['errors'][0]['detail']);

        // The bot is.
        $this->assertSame(201, $this->createSchedule(3, ['authorId' => 10])->getStatusCode());
    }

    #[Test]
    public function the_accounts_setting_takes_mentions_and_refuses_names_that_match_no_account(): void
    {
        $this->loadStrings();
        $save = fn (string $value) => $this->send($this->request('POST', '/api/settings', ['authenticatedAs' => 1, 'json' => ['ernestdefoe-encore.authors' => $value]]));

        // "@forumbot", as typed in a mention, is the bot.
        $this->assertSame(204, $save('@forumbot')->getStatusCode());
        $forum = $this->json($this->send($this->request('GET', '/api', ['authenticatedAs' => 3])));
        $this->assertSame([['id' => 10, 'name' => 'forumbot']], $forum['data']['attributes']['encoreAuthors']);

        // A display name, a typo: refused in words, and the old list stays.
        $refused = $save('forumbot, Forum Bot');
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertStringContainsString('No account has the username: Forum, Bot', $this->json($refused)['errors'][0]['detail']);
        $this->assertSame('@forumbot', $this->database()->table('settings')->where('key', 'ernestdefoe-encore.authors')->value('value'));

        // Emptying the list is fine.
        $this->assertSame(204, $save('')->getStatusCode());
    }

    #[Test]
    public function the_preview_renders_the_next_slot_without_saving(): void
    {
        Carbon::setTestNow('2026-12-02 12:00:00');

        $response = $this->send($this->request('POST', '/api/encore-schedules/preview', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['attributes' => [
                'title' => '{weekday} thread #{count}',
                'body' => 'Week {week}',
                'frequency' => 'weekly',
                'weekdays' => [5],
                'timeOfDay' => '09:00',
                'timezone' => 'UTC',
                'startsOn' => '2026-12-01',
            ]]],
        ]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];

        $this->assertSame('Friday thread #1', $data['title']);
        $this->assertSame('Week 49', strip_tags($data['bodyHtml']));
        $this->assertSame('2026-12-04T09:00:00+00:00', $data['nextRunAt']);
        $this->assertSame('2026-12-11T09:00:00+00:00', $data['following'][0]);
        $this->assertSame(0, $this->database()->table('encore_schedules')->count());
    }

    #[Test]
    public function post_now_posts_as_the_author_once_a_minute_without_moving_the_schedule(): void
    {
        $this->loadStrings();
        Carbon::setTestNow('2026-12-02 12:00:00');
        $id = $this->json($this->createSchedule(3, ['authorId' => 10]))['data']['id'];

        $post = $this->send($this->request('POST', "/api/encore-schedules/$id/post", ['authenticatedAs' => 3]));
        $this->assertSame(200, $post->getStatusCode(), (string) $post->getBody());
        $discussionId = $this->json($post)['data']['discussionId'];

        $discussion = $this->database()->table('discussions')->where('id', $discussionId)->first();
        $this->assertNotNull($discussion);
        $this->assertSame('Weekly thread: December 2, 2026', $discussion->title);
        $this->assertSame(10, (int) $discussion->user_id);
        $this->assertSame([5], $this->database()->table('discussion_tag')->where('discussion_id', $discussionId)->pluck('tag_id')->map(fn ($id) => (int) $id)->all());

        // A double click: the same minute is refused, nothing more is posted.
        $again = $this->send($this->request('POST', "/api/encore-schedules/$id/post", ['authenticatedAs' => 3]));
        $this->assertSame(422, $again->getStatusCode());
        $this->assertSame(1, $this->database()->table('discussions')->count());

        $schedule = $this->json($this->send($this->request('GET', "/api/encore-schedules/$id", ['authenticatedAs' => 3])))['data']['attributes'];
        $this->assertSame(1, $schedule['runCount']);
        $this->assertSame('2026-12-04T09:00:00+00:00', $schedule['nextRunAt']);
        $this->assertSame('Weekly thread: December 2, 2026', $schedule['lastDiscussionTitle']);
        $this->assertSame($discussionId.'-weekly-thread-december-2-2026', $schedule['lastDiscussionSlug']);

        $runs = $this->json($this->send($this->request('GET', '/api/encore-runs', ['authenticatedAs' => 3])))['data'];
        $this->assertSame(['posted'], array_column(array_column($runs, 'attributes'), 'status'));
        $this->assertTrue($runs[0]['attributes']['manual']);
    }

    #[Test]
    public function pausing_and_resuming_never_trip_over_the_author(): void
    {
        Carbon::setTestNow('2026-12-02 12:00:00');
        $id = $this->json($this->createSchedule(3, ['authorId' => 10]))['data']['id'];

        // The admin takes the bot off the list; the moderator can still pause the schedule.
        $this->database()->table('settings')->where('key', 'ernestdefoe-encore.authors')->update(['value' => '']);

        $pause = $this->send($this->request('PATCH', "/api/encore-schedules/$id", [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'encore-schedules', 'id' => $id, 'attributes' => ['isPaused' => true]]],
        ]));
        $this->assertSame(200, $pause->getStatusCode(), (string) $pause->getBody());
        $this->assertTrue($this->json($pause)['data']['attributes']['isPaused']);
    }

    #[Test]
    public function a_moderator_cannot_put_words_in_another_moderators_mouth(): void
    {
        $this->loadStrings();
        $this->database()->table('users')->insert(['id' => 4, 'username' => 'mod2', 'email' => 'mod2@machine.local', 'is_email_confirmed' => 1, 'password' => 'x', 'joined_at' => Carbon::now()]);
        $this->database()->table('group_user')->insert(['user_id' => 4, 'group_id' => 4]);

        // Moderator 3's own schedule, posting as moderator 3.
        $id = $this->json($this->createSchedule(3, []))['data']['id'];
        $patch = fn (int $as, array $attributes) => $this->send($this->request('PATCH', "/api/encore-schedules/$id", [
            'authenticatedAs' => $as,
            'json' => ['data' => ['type' => 'encore-schedules', 'id' => $id, 'attributes' => $attributes]],
        ]));

        $reworded = $patch(4, ['body' => 'Something mod 3 never said']);
        $this->assertSame(422, $reworded->getStatusCode());
        $this->assertStringContainsString('only mod or an admin can change', $this->json($reworded)['errors'][0]['detail']);
        $this->assertSame(422, $patch(4, ['tagIds' => []])->getStatusCode());

        // Pausing is fine; so is the author's own edit, and an admin's.
        $this->assertSame(200, $patch(4, ['isPaused' => true])->getStatusCode());
        $this->assertSame(200, $patch(3, ['body' => 'My words'])->getStatusCode());
        $this->assertSame(200, $patch(1, ['body' => 'Fixed a typo'])->getStatusCode());

        // A schedule posting as the admin's bot is anyone's to edit.
        $bot = $this->json($this->createSchedule(3, ['authorId' => 10]))['data']['id'];
        $edit = $this->send($this->request('PATCH', "/api/encore-schedules/$bot", [
            'authenticatedAs' => 4,
            'json' => ['data' => ['type' => 'encore-schedules', 'id' => $bot, 'attributes' => ['body' => 'Team text']]],
        ]));
        $this->assertSame(200, $edit->getStatusCode(), (string) $edit->getBody());
    }

    #[Test]
    public function the_last_post_is_named_only_to_those_who_can_see_it(): void
    {
        Carbon::setTestNow('2026-12-02 12:00:00');
        $id = $this->json($this->createSchedule(3, ['authorId' => 10]))['data']['id'];
        $this->send($this->request('POST', "/api/encore-schedules/$id/post", ['authenticatedAs' => 3]));

        // The thread is moved afterwards (by an admin, say) to a staff-only tag the moderator can't see.
        $this->database()->table('tags')->insert(['id' => 6, 'name' => 'Staff', 'slug' => 'staff', 'is_restricted' => true]);
        $this->database()->table('discussion_tag')->update(['tag_id' => 6]);

        $seen = $this->send($this->request('GET', '/api/discussions/'.$this->database()->table('discussions')->value('id'), ['authenticatedAs' => 3]));
        $this->assertSame(404, $seen->getStatusCode());

        $schedule = $this->json($this->send($this->request('GET', "/api/encore-schedules/$id", ['authenticatedAs' => 3])))['data']['attributes'];
        $this->assertNull($schedule['lastDiscussionTitle']);
        $this->assertNull($schedule['lastDiscussionSlug']);
        $run = $this->json($this->send($this->request('GET', '/api/encore-runs', ['authenticatedAs' => 3])))['data'][0]['attributes'];
        $this->assertNull($run['discussionSlug']);

        // The admin still sees both.
        $schedule = $this->json($this->send($this->request('GET', "/api/encore-schedules/$id", ['authenticatedAs' => 1])))['data']['attributes'];
        $this->assertSame('Weekly thread: December 2, 2026', $schedule['lastDiscussionTitle']);
    }
}
