<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\FlarumDevKit\AssertsQueryCount;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/** Each list costs the same number of queries for 1 row or 20, each with its own author and discussion. */
class QueryCountTest extends TestCase
{
    use AssertsQueryCount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-encore');
        $this->prepareDatabase([
            'users' => [['id' => 3, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1, 'password' => 'x', 'joined_at' => Carbon::now()]],
            'group_user' => [['user_id' => 3, 'group_id' => 4]],
        ]);
    }

    private function seed(int $from, int $to): void
    {
        for ($i = $from; $i <= $to; $i++) {
            $userId = 100 + $i;
            $this->database()->table('users')->insert(['id' => $userId, 'username' => "author$i", 'email' => "author$i@machine.local", 'is_email_confirmed' => 1, 'password' => 'x', 'joined_at' => Carbon::now()]);
            $this->database()->table('discussions')->insert(['id' => $i, 'title' => "Thread $i", 'slug' => "thread-$i", 'user_id' => $userId, 'created_at' => Carbon::now(), 'comment_count' => 1, 'participant_count' => 1]);
            $this->database()->table('encore_schedules')->insert([
                'id' => $i, 'user_id' => 3, 'author_id' => $userId, 'title' => "Schedule $i", 'body' => 'Body', 'tag_ids' => '[]',
                'frequency' => 'daily', 'time_of_day' => '09:00', 'timezone' => 'UTC', 'starts_on' => '2026-12-01',
                'next_run_at' => '2026-12-06 09:00:00', 'last_discussion_id' => $i, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
            $this->database()->table('encore_runs')->insert([
                'schedule_id' => $i, 'slot_key' => '2026-12-05 09:00', 'slot_at' => '2026-12-05 09:00:00', 'title' => "Thread $i",
                'status' => 'posted', 'discussion_id' => $i, 'created_at' => Carbon::now(),
            ]);
        }
    }

    #[Test]
    public function listing_schedules_does_not_query_per_schedule(): void
    {
        $this->assertQueryCountStable(
            seed: fn (int $count, int $existing) => $this->seed($existing + 1, $count),
            makeRequest: fn (?int $actor) => $this->request('GET', '/api/encore-schedules', ['authenticatedAs' => $actor]),
            actors: [1, 3],
        );
    }

    #[Test]
    public function listing_runs_does_not_query_per_run(): void
    {
        $this->assertQueryCountStable(
            seed: fn (int $count, int $existing) => $this->seed($existing + 1, $count),
            makeRequest: fn (?int $actor) => $this->request('GET', '/api/encore-runs', ['authenticatedAs' => $actor]),
            actors: [1, 3],
        );
    }

    #[Test]
    public function the_forum_payload_costs_members_nothing(): void
    {
        $this->assertQueryCountStable(
            seed: fn (int $count, int $existing) => $this->seed($existing + 1, $count),
            makeRequest: fn (?int $actor) => $this->request('GET', '/api', ['authenticatedAs' => $actor]),
        );
    }
}
