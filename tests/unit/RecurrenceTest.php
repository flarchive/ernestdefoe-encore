<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tests\unit;

use Carbon\CarbonImmutable;
use ErnestDefoe\Encore\Recurrence;
use ErnestDefoe\Encore\Schedule;
use ErnestDefoe\Encore\Template;
use Flarum\Settings\SettingsRepositoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RecurrenceTest extends TestCase
{
    /** @param array<string, mixed> $attributes */
    private function schedule(array $attributes): Schedule
    {
        // No database in a unit test: give the date casts a format of their own.
        $schedule = new class extends Schedule {
            public function getDateFormat(): string
            {
                return 'Y-m-d H:i:s';
            }
        };
        $schedule->forceFill($attributes + [
            'frequency' => 'daily',
            'time_of_day' => '09:00',
            'timezone' => 'UTC',
            'starts_on' => '2026-12-01',
            'run_count' => 0,
        ]);

        return $schedule;
    }

    private function settings(string $locale): SettingsRepositoryInterface
    {
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn($locale);

        return $settings;
    }

    private function next(Schedule $schedule, string $after): ?string
    {
        return (new Recurrence())->next($schedule, CarbonImmutable::parse($after, 'UTC'))?->format('Y-m-d H:i');
    }

    #[Test]
    public function daily_posts_at_its_time_and_never_at_the_same_slot_twice(): void
    {
        $daily = $this->schedule([]);
        $this->assertSame('2026-12-01 09:00', $this->next($daily, '2026-11-20 12:00'));
        $this->assertSame('2026-12-05 09:00', $this->next($daily, '2026-12-05 08:59'));
        $this->assertSame('2026-12-06 09:00', $this->next($daily, '2026-12-05 09:00'));
    }

    #[Test]
    public function weekly_posts_on_the_chosen_days_in_its_own_timezone(): void
    {
        // Mondays and Fridays at 09:00 New York = 14:00 UTC in December.
        $weekly = $this->schedule(['frequency' => 'weekly', 'weekdays' => '1,5', 'timezone' => 'America/New_York']);
        $this->assertSame('2026-12-04 14:00', $this->next($weekly, '2026-12-01 00:00'));
        $this->assertSame('2026-12-07 14:00', $this->next($weekly, '2026-12-04 14:00'));
    }

    #[Test]
    public function the_wall_clock_holds_across_daylight_saving(): void
    {
        $daily = $this->schedule(['timezone' => 'America/New_York', 'starts_on' => '2026-03-07']);
        $this->assertSame('2026-03-07 14:00', $this->next($daily, '2026-03-07 00:00'));
        // Clocks go forward on 8 March: 09:00 is now 13:00 UTC.
        $this->assertSame('2026-03-08 13:00', $this->next($daily, '2026-03-07 14:00'));
    }

    #[Test]
    public function monthly_on_the_31st_posts_on_the_last_day_of_shorter_months(): void
    {
        $monthly = $this->schedule(['frequency' => 'monthly', 'month_day' => 31, 'starts_on' => '2027-01-01']);
        $this->assertSame('2027-01-31 09:00', $this->next($monthly, '2027-01-01 00:00'));
        $this->assertSame('2027-02-28 09:00', $this->next($monthly, '2027-01-31 09:00'));
    }

    #[Test]
    public function every_n_days_counts_from_the_start_date(): void
    {
        $interval = $this->schedule(['frequency' => 'interval', 'interval_days' => 3]);
        $this->assertSame('2026-12-04 09:00', $this->next($interval, '2026-12-01 09:00'));
        $this->assertSame('2026-12-07 09:00', $this->next($interval, '2026-12-05 00:00'));
    }

    #[Test]
    public function once_posts_once_and_end_rules_stop_it(): void
    {
        $once = $this->schedule(['frequency' => 'once', 'starts_on' => '2026-12-11']);
        $this->assertSame('2026-12-11 09:00', $this->next($once, '2026-12-05 00:00'));
        $this->assertNull($this->next($once, '2026-12-11 09:00'));

        $ending = $this->schedule(['ends_on' => '2026-12-03']);
        $this->assertSame('2026-12-03 09:00', $this->next($ending, '2026-12-02 09:00'));
        $this->assertNull($this->next($ending, '2026-12-03 09:00'));

        $counted = $this->schedule(['max_runs' => 2, 'run_count' => 2]);
        $this->assertNull($this->next($counted, '2026-12-02 09:00'));
    }

    #[Test]
    public function after_downtime_only_the_latest_missed_slot_is_due(): void
    {
        $daily = $this->schedule(['next_run_at' => '2026-12-01 09:00:00']);
        $due = (new Recurrence())->latestDue($daily, CarbonImmutable::parse('2026-12-04 10:00', 'UTC'));
        $this->assertNotNull($due);
        $this->assertSame(['2026-12-04 09:00', 3], [$due[0]->format('Y-m-d H:i'), $due[1]]);

        $this->assertNull((new Recurrence())->latestDue($daily, CarbonImmutable::parse('2026-12-01 08:59', 'UTC')));
    }

    #[Test]
    public function a_schedule_asleep_for_years_catches_up_from_the_last_year_only(): void
    {
        $recurrence = new Recurrence();
        $now = CarbonImmutable::parse('2031-06-15 10:00', 'UTC');

        // Five years of daily slots missed: a year's walk at most, not five.
        $daily = $this->schedule(['starts_on' => '2026-01-01', 'next_run_at' => '2026-01-01 09:00:00']);
        $started = hrtime(true);
        $due = $recurrence->latestDue($daily, $now);
        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
        $this->assertNotNull($due);
        $this->assertSame('2031-06-15 09:00', $due[0]->format('Y-m-d H:i'));
        // The jump counts as one missed slot; then a year of daily ones.
        $this->assertSame(Recurrence::CATCH_UP_DAYS, $due[1]);

        // A yearly-ish interval still finds its slot inside the window.
        $interval = $this->schedule(['frequency' => 'interval', 'interval_days' => 365, 'starts_on' => '2026-01-01', 'next_run_at' => '2026-01-01 09:00:00']);
        $this->assertNotNull($recurrence->latestDue($interval, $now));

        // Nothing in the last year (it ended long ago): nothing to post.
        $ended = $this->schedule(['starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'next_run_at' => '2026-01-01 09:00:00']);
        $this->assertNull($recurrence->latestDue($ended, $now));
    }

    #[Test]
    public function placeholders_render_in_the_schedules_timezone_and_the_forums_language(): void
    {
        $schedule = $this->schedule(['timezone' => 'America/New_York']);
        // 02:00 UTC on Saturday is still Friday evening in New York.
        $slot = CarbonImmutable::parse('2026-12-05 02:00', 'UTC');

        $english = new Template($this->settings('en'), new Recurrence());
        $this->assertSame(
            'Friday Thread, December 4, 2026 (week 49, #7) Dec 4 at 9:00 PM {unknown}',
            $english->render('{weekday} Thread, {date} (week {week}, #{count}) {date:MMM D} at {time} {unknown}', $schedule, $slot, 7)
        );

        $german = new Template($this->settings('de'), new Recurrence());
        $this->assertSame('Freitag, 4. Dezember 2026', $german->render('{weekday}, {date}', $schedule, $slot, 1));
    }
}
