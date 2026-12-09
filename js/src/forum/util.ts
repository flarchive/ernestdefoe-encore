import app from 'flarum/forum/app';
import type Mithril from 'mithril';

/** A translated string (a full key, so the locale check can find it). */
export function t(key: string, params: Record<string, unknown> = {}): Mithril.Children {
  return app.translator.trans(key, params);
}

/** A translated string as plain text (attributes, titles, confirm dialogs). */
export function text(key: string, params: Record<string, unknown> = {}): string {
  return app.translator.trans(key, params, true) as string;
}

function locale(): string {
  return app.translator.getLocale() || 'en';
}

/** A slot in the schedule's own timezone and the forum's language: "Fri, Dec 5, 2026, 9:00 AM". */
export function when(date: Date | null | undefined, timeZone: string): string {
  if (!date) return '';
  try {
    return new Intl.DateTimeFormat(locale(), { dateStyle: 'medium', timeStyle: 'short', timeZone }).format(date);
  } catch {
    return date.toLocaleString();
  }
}

/** "2026-12-11" as the language's medium date: "Dec 11, 2026". */
export function day(date: string): string {
  const [y, mo, d] = date.split('-').map(Number);
  if (!y || !mo || !d) return date;
  return new Date(Date.UTC(y, mo - 1, d)).toLocaleDateString(locale(), { dateStyle: 'medium', timeZone: 'UTC' });
}

/** ISO day 1..7 (Monday first) as the language's short weekday name. */
export function weekdayName(day: number, style: 'short' | 'long' = 'short'): string {
  // 1 January 2024 was a Monday.
  return new Date(Date.UTC(2024, 0, day)).toLocaleDateString(locale(), { weekday: style, timeZone: 'UTC' });
}

/** Every timezone the browser knows, UTC first. */
export function timezones(): string[] {
  const intl = Intl as unknown as { supportedValuesOf?: (key: string) => string[] };
  const zones = intl.supportedValuesOf ? intl.supportedValuesOf('timeZone') : [];

  return ['UTC', ...zones.filter((zone) => zone !== 'UTC')];
}

/** The browser's timezone, or the admin's forum default when set. */
export function defaultTimezone(): string {
  const forum = app.forum.attribute<string | null>('encoreTimezone');
  if (forum) return forum;

  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
  } catch {
    return 'UTC';
  }
}

export interface Rule {
  frequency: string;
  intervalDays: number | null;
  weekdays: number[];
  monthDay: number | null;
  timeOfDay: string;
  startsOn: string;
}

/** "Every week on Mon, Fri at 09:00", in words. */
export function describe(rule: Rule): string {
  const time = rule.timeOfDay;

  switch (rule.frequency) {
    case 'daily':
      return text('ernestdefoe-encore.forum.repeat.summary_daily', { time });
    case 'weekly':
      return text('ernestdefoe-encore.forum.repeat.summary_weekly', { days: rule.weekdays.map((day) => weekdayName(day)).join(', '), time });
    case 'monthly':
      return text('ernestdefoe-encore.forum.repeat.summary_monthly', { day: rule.monthDay ?? 1, time });
    case 'interval':
      return text('ernestdefoe-encore.forum.repeat.summary_interval', { count: rule.intervalDays ?? 1, time });
    default:
      return text('ernestdefoe-encore.forum.repeat.summary_once', { date: day(rule.startsOn), time });
  }
}

/** A discussion's page, from the id-slug the API gives. */
export function discussionUrl(slug: string): string {
  return app.route('discussion', { id: slug });
}
