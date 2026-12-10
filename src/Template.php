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
 */
class Template
{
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
            '{date}' => $date->isoFormat('LL'),
            '{weekday}' => $date->isoFormat('dddd'),
            '{day}' => (string) $date->day,
            '{month}' => $date->isoFormat('MMMM'),
            '{year}' => (string) $date->year,
            '{week}' => (string) $date->isoWeek,
            '{time}' => $date->isoFormat('LT'),
            '{count}' => (string) $count,
        ];

        $text = (string) preg_replace_callback(
            '/\{date:([^{}\r\n]{1,40})\}/',
            fn (array $match): string => $date->isoFormat($match[1]),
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
