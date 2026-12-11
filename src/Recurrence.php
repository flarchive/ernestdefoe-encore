<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When a schedule posts. Every slot is the schedule's own wall-clock time on a matching day in
 * its timezone (so 09:00 stays 09:00 across daylight saving), returned in UTC.
 */
class Recurrence
{
    /** Far enough ahead for the longest gap between slots: a 365-day interval, a 31st of the month. */
    private const SEARCH_DAYS = 800;

    /** How far back a schedule that slept catches up: more than the longest interval. */
    public const CATCH_UP_DAYS = Schedule::INTERVAL_MAX + 1;

    /** The first slot strictly after $after, or null when the schedule has nothing left to post. */
    public function next(Schedule $schedule, CarbonInterface $after): ?CarbonImmutable
    {
        if ($schedule->max_runs !== null && $schedule->run_count >= $schedule->max_runs) {
            return null;
        }

        $tz = $this->timezone($schedule);
        $start = CarbonImmutable::parse($schedule->starts_on->format('Y-m-d'), $tz)->startOfDay();
        $end = $schedule->ends_on !== null ? CarbonImmutable::parse($schedule->ends_on->format('Y-m-d'), $tz)->startOfDay() : null;

        if ($schedule->frequency === 'once') {
            $slot = $this->slot($start, $schedule->time_of_day, $tz);

            return $slot->greaterThan($after) ? $slot->utc() : null;
        }

        $day = CarbonImmutable::instance($after)->setTimezone($tz)->startOfDay();
        if ($day->lessThan($start)) {
            $day = $start;
        }

        for ($i = 0; $i < self::SEARCH_DAYS; $i++, $day = $day->addDay()) {
            if ($end !== null && $day->greaterThan($end)) {
                return null;
            }

            if (! $this->matches($schedule, $day, $start)) {
                continue;
            }

            $slot = $this->slot($day, $schedule->time_of_day, $tz);
            if ($slot->greaterThan($after)) {
                return $slot->utc();
            }
        }

        return null;
    }

    /**
     * The newest slot at or before $now, starting from the schedule's due slot, and how many older
     * slots were passed over to reach it (the scheduler was down): those of the last
     * CATCH_UP_DAYS, with everything before that counted as one. Null when no slot fell in the
     * last CATCH_UP_DAYS: a schedule that slept longer posts nothing for that time.
     *
     * @return array{0: CarbonImmutable, 1: int}|null
     */
    public function latestDue(Schedule $schedule, CarbonInterface $now): ?array
    {
        if ($schedule->next_run_at === null || $schedule->next_run_at->greaterThan($now)) {
            return null;
        }

        $slot = CarbonImmutable::instance($schedule->next_run_at)->utc();
        $missed = 0;

        // Long asleep: start from the first slot of the last year (longer than the longest
        // interval), so the walk below is at most a year of daily slots.
        $floor = CarbonImmutable::instance($now)->utc()->subDays(self::CATCH_UP_DAYS);
        if ($slot->lessThan($floor)) {
            $slot = $this->next($schedule, $floor);
            if ($slot === null || $slot->greaterThan($now)) {
                return null;
            }
            $missed = 1;
        }

        for ($i = 0; $i <= self::CATCH_UP_DAYS; $i++) {
            $following = $this->next($schedule, $slot);
            if ($following === null || $following->greaterThan($now)) {
                break;
            }
            $slot = $following;
            $missed++;
        }

        return [$slot, $missed];
    }

    public function matches(Schedule $schedule, CarbonImmutable $day, CarbonImmutable $start): bool
    {
        return match ($schedule->frequency) {
            'daily' => true,
            'weekly' => in_array($day->dayOfWeekIso, $schedule->weekdayList(), true),
            'monthly' => $day->day === min(max(1, (int) $schedule->month_day), $day->daysInMonth),
            'interval' => (int) $start->diffInDays($day, true) % max(1, (int) $schedule->interval_days) === 0,
            'once' => $day->isSameDay($start),
            default => false,
        };
    }

    private function slot(CarbonImmutable $day, string $time, string $tz): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time) + [1 => '0']);

        // A wall-clock time that does not exist (the hour skipped by daylight saving) moves forward.
        return CarbonImmutable::create($day->year, $day->month, $day->day, $hour, $minute, 0, $tz) ?? $day;
    }

    /** The schedule's timezone, or UTC when it is not one PHP knows. */
    public function timezone(Schedule $schedule): string
    {
        return self::validTimezone($schedule->timezone) ? $schedule->timezone : 'UTC';
    }

    public static function validTimezone(string $name): bool
    {
        /** @var array<string, int>|null $known */
        static $known = null;
        $known ??= array_flip(\DateTimeZone::listIdentifiers());

        return isset($known[$name]);
    }
}
