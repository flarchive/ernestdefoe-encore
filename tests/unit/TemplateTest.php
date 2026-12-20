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

class TemplateTest extends TestCase
{
    private function render(string $text, string $localSlot, string $timezone = 'America/New_York', string $locale = 'en'): string
    {
        // No database in a unit test: give the date casts a format of their own.
        $schedule = new class extends Schedule {
            public function getDateFormat(): string
            {
                return 'Y-m-d H:i:s';
            }
        };
        $schedule->forceFill(['timezone' => $timezone]);

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturn($locale);

        // The poster hands over slots in UTC, as the database holds them.
        $slot = CarbonImmutable::parse($localSlot, $timezone)->utc();

        return (new Template($settings, new Recurrence()))->render($text, $schedule, $slot, 1);
    }

    #[Test]
    public function a_weekly_title_names_the_weeks_last_day(): void
    {
        $this->assertSame('SOTD 6-12 December', $this->render('SOTD {day}-{date+6:D MMMM}', '2026-12-06 00:01'));
        $this->assertSame('SOTD 13-19 December', $this->render('SOTD {day}-{date+6:D MMMM}', '2026-12-13 00:01'));
        $this->assertSame('December 12, 2026', $this->render('{date+6}', '2026-12-06 00:01'));
    }

    #[Test]
    public function offsets_cross_the_month_and_the_year(): void
    {
        $this->assertSame(
            'SOTD 27 December-2 January',
            $this->render('SOTD {date:D MMMM}-{date+6:D MMMM}', '2026-12-27 00:01')
        );
        $this->assertSame('2027-01-02', $this->render('{date+6:YYYY-MM-DD}', '2026-12-27 00:01'));
        $this->assertSame('2027-03-01', $this->render('{date+1:YYYY-MM-DD}', '2027-02-28 12:00'));
        $this->assertSame('2028-02-29', $this->render('{date+1:YYYY-MM-DD}', '2028-02-28 12:00'));
    }

    #[Test]
    public function a_daylight_saving_change_inside_the_span_does_not_move_the_date(): void
    {
        // Clocks go back on Sunday, November 1, 2026 in New York: 8 × 24 hours from 00:30 on
        // October 25 lands at 23:30 on November 1. Eight calendar days land on November 2.
        $this->assertSame('2026-11-02 00:30', $this->render('{date+8:YYYY-MM-DD HH:mm}', '2026-10-25 00:30'));
        // Clocks go forward on Sunday, March 8, 2026: 7 × 24 hours from 23:30 on March 1 lands
        // at 00:30 on March 9. Seven calendar days land on March 8.
        $this->assertSame('2026-03-08 23:30', $this->render('{date+7:YYYY-MM-DD HH:mm}', '2026-03-01 23:30'));
        // The same in a timezone on the other side of UTC (Sydney's clocks go forward October 4, 2026).
        $this->assertSame('2026-10-04', $this->render('{date+1:YYYY-MM-DD}', '2026-10-03 23:30', 'Australia/Sydney'));
    }

    #[Test]
    public function a_negative_offset_counts_back(): void
    {
        $this->assertSame('27 December-2 January', $this->render('{date-6:D MMMM}-{date:D MMMM}', '2027-01-02 09:00'));
        $this->assertSame('December 31, 2026', $this->render('{date-1}', '2027-01-01 09:00'));
        $this->assertSame('January 1, 2027', $this->render('{date-0}', '2027-01-01 09:00'));
    }

    #[Test]
    public function offsets_speak_the_forums_language(): void
    {
        $this->assertSame('12. Dezember 2026', $this->render('{date+6}', '2026-12-06 00:01', 'Europe/Berlin', 'de'));
    }

    #[Test]
    public function a_malformed_token_stays_as_typed(): void
    {
        foreach (['{date+}', '{date-}', '{date+x}', '{date++6}', '{date +6}', '{date+6:}', '{date+6 }', '{date+1.5}', '{date+6:D{x}}', '{date+6'] as $token) {
            $this->assertSame("a $token b", $this->render("a $token b", '2026-12-06 00:01'), $token);
        }
    }

    #[Test]
    public function offsets_stop_at_366_days(): void
    {
        $this->assertSame('2027-12-07', $this->render('{date+366:YYYY-MM-DD}', '2026-12-06 00:01'));
        $this->assertSame('2025-12-05', $this->render('{date-366:YYYY-MM-DD}', '2026-12-06 00:01'));
        foreach (['{date+367}', '{date-367:D MMMM}', '{date+999}', '{date+1000}'] as $token) {
            $this->assertSame($token, $this->render($token, '2026-12-06 00:01'), $token);
        }
    }
}
