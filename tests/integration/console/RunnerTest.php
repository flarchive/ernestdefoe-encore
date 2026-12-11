<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tests\integration\console;

use Carbon\Carbon;
use ErnestDefoe\Encore\Run;
use ErnestDefoe\Encore\Runner;
use ErnestDefoe\Encore\Schedule;
use ErnestDefoe\Encore\Tests\integration\EncoreTestCase;
use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;
use PHPUnit\Framework\Attributes\Test;

class RunnerTest extends EncoreTestCase
{
    private function tick(string $now): void
    {
        Carbon::setTestNow($now);
        $this->app()->getContainer()->make(Runner::class)->tick();
    }

    #[Test]
    public function the_scheduler_runs_encore_run_every_minute_with_no_arguments(): void
    {
        $events = $this->app()->getContainer()->make(LaravelSchedule::class)->events();
        $ours = array_values(array_filter($events, fn ($event) => str_contains((string) $event->command, 'encore:run')));

        $this->assertCount(1, $ours);
        $this->assertSame('* * * * *', $ours[0]->expression);
        // A keyed ['--flag' => true] would render as --flag='1' and fail silently every minute.
        $this->assertMatchesRegularExpression("/ '?encore:run'?$/", rtrim((string) $ours[0]->command));
    }

    #[Test]
    public function a_due_slot_is_posted_once_however_often_the_scheduler_runs(): void
    {
        $schedule = $this->schedule();

        $this->tick('2026-12-05 08:59:00');
        $this->assertSame(0, $this->database()->table('discussions')->count());

        $this->tick('2026-12-05 09:00:00');
        $this->tick('2026-12-05 09:00:30');
        $this->tick('2026-12-05 09:01:00');

        $this->assertSame(1, $this->database()->table('discussions')->count());
        $discussion = $this->database()->table('discussions')->first();
        $this->assertNotNull($discussion);
        $this->assertSame('Daily check-in: December 5, 2026', $discussion->title);
        $this->assertSame(10, (int) $discussion->user_id);
        $content = $this->database()->table('posts')->where('discussion_id', $discussion->id)->value('content');
        $this->assertSame('How is Saturday going?', strip_tags(is_string($content) ? $content : ''));

        $schedule->refresh();
        $this->assertSame(1, $schedule->run_count);
        $this->assertSame('2026-12-06 09:00', $schedule->next_run_at?->format('Y-m-d H:i'));

        // Everyone sees it through the normal discussion list.
        $list = $this->json($this->send($this->request('GET', '/api/discussions')));
        $this->assertSame([(string) $discussion->id], array_column($list['data'], 'id'));
    }

    #[Test]
    public function a_slot_another_run_already_claimed_is_not_posted_again(): void
    {
        $schedule = $this->schedule();
        // An overlapping run (or one cut off by a deploy) holds the 09:00 claim.
        $this->database()->table('encore_runs')->insert([
            'schedule_id' => $schedule->id, 'slot_key' => '2026-12-05 09:00', 'slot_at' => '2026-12-05 09:00:00',
            'title' => 'x', 'status' => Run::PENDING, 'created_at' => '2026-12-05 09:00:01',
        ]);

        $this->tick('2026-12-05 09:00:20');

        $this->assertSame(0, $this->database()->table('discussions')->count());
        $this->assertSame('2026-12-06 09:00', $schedule->fresh()?->next_run_at?->format('Y-m-d H:i'));
    }

    #[Test]
    public function after_downtime_only_the_latest_missed_slot_is_posted_and_logged(): void
    {
        $this->schedule(['next_run_at' => '2026-12-01 09:00:00']);

        $this->tick('2026-12-04 15:00:00');

        $this->assertSame(1, $this->database()->table('discussions')->count());
        $this->assertSame('Daily check-in: December 4, 2026', $this->database()->table('discussions')->value('title'));
        $run = $this->database()->table('encore_runs')->first();
        $this->assertNotNull($run);
        $this->assertSame(3, (int) $run->missed);
        $this->assertSame('2026-12-04 09:00', $run->slot_key);
    }

    #[Test]
    public function sticky_and_lock_apply_to_the_new_post_and_the_previous_one_is_tidied(): void
    {
        $this->schedule(['sticky' => true, 'unsticky_previous' => true, 'lock_previous' => true]);

        $this->tick('2026-12-05 09:00:00');
        $this->tick('2026-12-06 09:00:00');

        $rows = $this->database()->table('discussions')->orderBy('id')->get(['is_sticky', 'is_locked']);
        $this->assertSame([[0, 1], [1, 0]], $rows->map(fn ($row) => [(int) $row->is_sticky, (int) $row->is_locked])->all());

        // Only discussion-created event posts: no "stickied" or "locked" posts under them.
        $this->assertSame(['comment', 'comment'], $this->database()->table('posts')->orderBy('id')->pluck('type')->all());
    }

    #[Test]
    public function sticky_needs_the_moderator_who_set_it_up_to_have_that_permission(): void
    {
        $this->loadStrings();
        // Set up by member 2, who may not sticky: the thread is posted, plainly, and the log says why.
        $this->schedule(['user_id' => 2, 'sticky' => true]);

        $this->tick('2026-12-05 09:00:00');

        $this->assertSame(0, (int) $this->database()->table('discussions')->value('is_sticky'));
        $run = Run::query()->firstOrFail();
        $this->assertSame(Run::POSTED, $run->status);
        $this->assertStringContainsString("not made sticky: normal doesn't have permission", (string) $run->message);
    }

    #[Test]
    public function an_author_who_cannot_post_fails_the_slot_with_a_reason_and_the_schedule_moves_on(): void
    {
        $this->setting('ernestdefoe-encore.authors', '');
        $this->loadStrings();
        $schedule = $this->schedule();

        $this->tick('2026-12-05 09:00:00');

        $this->assertSame(0, $this->database()->table('discussions')->count());
        $run = Run::query()->firstOrFail();
        $this->assertSame(Run::FAILED, $run->status);
        $this->assertStringContainsString("forumbot isn't an account moderators can post as", (string) $run->message);
        $schedule->refresh();
        $this->assertSame($run->message, $schedule->last_error);
        $this->assertSame('2026-12-06 09:00', $schedule->next_run_at?->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_claim_cut_off_mid_run_is_settled_and_never_posted_twice(): void
    {
        $this->loadStrings();
        $schedule = $this->schedule(['next_run_at' => '2026-12-06 09:00:00']);
        $this->database()->table('encore_runs')->insert([
            'schedule_id' => $schedule->id, 'slot_key' => '2026-12-05 09:00', 'slot_at' => '2026-12-05 09:00:00',
            'title' => 'Lost', 'status' => Run::PENDING, 'created_at' => '2026-12-05 09:00:00',
        ]);

        $this->tick('2026-12-05 09:30:00');

        $run = Run::query()->firstOrFail();
        $this->assertSame(Run::FAILED, $run->status);
        $this->assertSame(0, $this->database()->table('discussions')->count());
    }

    #[Test]
    public function paused_and_finished_schedules_post_nothing(): void
    {
        $this->schedule(['is_paused' => true]);
        $this->schedule(['next_run_at' => null]);

        $this->tick('2026-12-05 09:00:00');

        $this->assertSame(0, $this->database()->table('discussions')->count());
        $this->assertSame(0, Schedule::query()->where('run_count', '>', 0)->count());
    }

    #[Test]
    public function the_command_reports_what_it_posted(): void
    {
        $this->schedule();
        Carbon::setTestNow('2026-12-05 09:00:00');

        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $command = $this->app()->getContainer()->make(\ErnestDefoe\Encore\Console\RunSchedulesCommand::class);
        $command->run(new \Symfony\Component\Console\Input\ArrayInput([]), $output);

        $this->assertStringContainsString('slot 2026-12-05 09:00 posted', $output->fetch());
    }

    #[Test]
    public function the_run_log_keeps_as_many_days_as_the_setting_says(): void
    {
        $this->setting('ernestdefoe-encore.log_days', '30');
        $schedule = $this->schedule(['is_paused' => true]);
        foreach (['old' => '2026-10-01 09:00:00', 'recent' => '2026-11-20 09:00:00'] as $key => $at) {
            $this->database()->table('encore_runs')->insert([
                'schedule_id' => $schedule->id, 'slot_key' => $key, 'slot_at' => $at,
                'title' => $key, 'status' => Run::POSTED, 'created_at' => $at,
            ]);
        }

        $this->tick('2026-12-05 09:00:00');

        $this->assertSame(['recent'], Run::query()->pluck('slot_key')->all());
    }

    #[Test]
    public function an_unexpected_error_is_logged_but_its_message_never_reaches_the_run_log(): void
    {
        $this->extend((new \Flarum\Extend\Event())->listen(\Flarum\Discussion\Event\Saving::class, function (): void {
            throw new \RuntimeException('SQLSTATE[42S02]: select * from secret_table');
        }));
        $this->loadStrings();
        $this->schedule();

        $this->tick('2026-12-05 09:00:00');

        $run = Run::query()->firstOrFail();
        $this->assertSame(Run::FAILED, $run->status);
        $this->assertStringNotContainsString('secret_table', (string) $run->message);
        $this->assertStringContainsString("The details are in the forum's log", (string) $run->message);
    }
}
