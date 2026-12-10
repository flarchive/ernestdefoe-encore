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
     * slots were passed over to reach it (the scheduler was down). Null when nothing is due.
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

        // A cap, so a schedule that slept for years cannot keep one run busy.
        for ($i = 0; $i < 5000; $i++) {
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
