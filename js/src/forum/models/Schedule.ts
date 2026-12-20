import Model from 'flarum/common/Model';
import type User from 'flarum/common/models/User';

/** A schedule, as Api\ScheduleResource serializes it. */
export default class Schedule extends Model {
  title = Model.attribute<string>('title');
  body = Model.attribute<string>('body');
  tagIds = Model.attribute<number[]>('tagIds');
  frequency = Model.attribute<string>('frequency');
  intervalDays = Model.attribute<number | null>('intervalDays');
  weekdays = Model.attribute<number[]>('weekdays');
  monthDay = Model.attribute<number | null>('monthDay');
  timeOfDay = Model.attribute<string>('timeOfDay');
  timezone = Model.attribute<string>('timezone');
  startsOn = Model.attribute<string>('startsOn');
  endsOn = Model.attribute<string | null>('endsOn');
  maxRuns = Model.attribute<number | null>('maxRuns');
  sticky = Model.attribute<boolean>('sticky');
  locked = Model.attribute<boolean>('locked');
  unstickyPrevious = Model.attribute<boolean>('unstickyPrevious');
  lockPrevious = Model.attribute<boolean>('lockPrevious');
  isPaused = Model.attribute<boolean>('isPaused');
  authorId = Model.attribute<number | null>('authorId');
  runCount = Model.attribute<number>('runCount');
  nextRunAt = Model.attribute<Date | null, string | null>('nextRunAt', Model.transformDate);
  lastRunAt = Model.attribute<Date | null, string | null>('lastRunAt', Model.transformDate);
  lastError = Model.attribute<string | null>('lastError');
  lastDiscussionTitle = Model.attribute<string | null>('lastDiscussionTitle');
  lastDiscussionSlug = Model.attribute<string | null>('lastDiscussionSlug');
  author = Model.hasOne<User | null>('author');
}
