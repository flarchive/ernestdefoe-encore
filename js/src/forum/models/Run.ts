import Model from 'flarum/common/Model';

/** One line of the run log, as Api\RunResource serializes it. */
export default class Run extends Model {
  scheduleId = Model.attribute<number>('scheduleId');
  title = Model.attribute<string>('title');
  status = Model.attribute<string>('status');
  message = Model.attribute<string | null>('message');
  missed = Model.attribute<number>('missed');
  manual = Model.attribute<boolean>('manual');
  slotAt = Model.attribute<Date, string>('slotAt', Model.transformDate);
  createdAt = Model.attribute<Date, string>('createdAt', Model.transformDate);
  discussionId = Model.attribute<number | null>('discussionId');
  discussionSlug = Model.attribute<string | null>('discussionSlug');
}
