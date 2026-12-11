<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Fills a schedule's title and body for one slot, in the schedule's timezone and the forum's
 * language:
 *
 *   {date} December 5, 2026   {weekday} Friday   {day} 5   {month} December   {year} 2026
 *   {week} 49 (ISO week)      {time} 9:00 AM     {count} 12 (this post's number)
 *   {date:FORMAT} any Carbon isoFormat, e.g. {date:MMM D} → Dec 5
 *   {date+N} / {date-N}, with or without :FORMAT: the date N days later or earlier (N up to
 *   366), e.g. {day}-{date+6:D MMMM} → 6-12 December. Days are added in the schedule's own
 *   timezone, so a daylight-saving change inside the span can't move the date.
 *
 * Anything that doesn't match (an unknown name, N over 366, a stray brace) stays as typed.
 */
class Template
{
    /** The most days {date+N} reaches either way: a year, leap day included. */
    public const MAX_OFFSET = 366;

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly Recurrence $recurrence,
    ) {
    }

    public function render(string $text, Schedule $schedule, CarbonInterface $slot, int $count): string
    {
        $tz = $this->recurrence->timezone($schedule);
        $date = CarbonImmutable::instance($slot)->setTimezone($tz);
        $date->locale($this->locale());

        $values = [
            '{weekday}' => $date->isoFormat('dddd'),
            '{day}' => (string) $date->day,
            '{month}' => $date->isoFormat('MMMM'),
            '{year}' => (string) $date->year,
            '{week}' => (string) $date->isoWeek,
            '{time}' => $date->isoFormat('LT'),
            '{count}' => (string) $count,
        ];

        $text = (string) preg_replace_callback(
            '/\{date(?:([+-])(\d{1,3}))?(?::([^{}\r\n]{1,40}))?\}/',
            function (array $match) use ($date): string {
                $days = (int) ($match[2] ?? 0);
                if ($days > self::MAX_OFFSET) {
                    return $match[0];
                }
                $day = ($match[1] ?? '') === '-' ? $date->subDays($days) : $date->addDays($days);

                return $day->isoFormat(($match[3] ?? '') !== '' ? $match[3] : 'LL');
            },
            $text
        );

        return strtr($text, $values);
    }

    private function locale(): string
    {
        $locale = $this->settings->get('default_locale');

        return str_replace('-', '_', is_string($locale) && $locale !== '' ? $locale : 'en');
    }
}
