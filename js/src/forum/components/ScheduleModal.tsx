import app from 'flarum/forum/app';
import FormModal, { type IFormModalAttrs } from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';
import Select from 'flarum/common/components/Select';
import Switch from 'flarum/common/components/Switch';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import classList from 'flarum/common/utils/classList';
import type Model from 'flarum/common/Model';
import type Mithril from 'mithril';
import type Schedule from '../models/Schedule';
import type Tag from 'ext:flarum/tags/common/models/Tag';
import { defaultTimezone, t, text, timezones, weekdayName, when } from '../util';

interface Attrs extends IFormModalAttrs {
  schedule?: Schedule;
  onsave: (schedule: Schedule) => void;
}

interface Form {
  title: string;
  body: string;
  tagIds: number[];
  authorId: number;
  frequency: string;
  intervalDays: string;
  weekdays: number[];
  monthDay: string;
  timeOfDay: string;
  timezone: string;
  startsOn: string;
  ends: string;
  endsOn: string;
  maxRuns: string;
  sticky: boolean;
  locked: boolean;
  unstickyPrevious: boolean;
  lockPrevious: boolean;
}

interface Preview {
  nextRunAt: string | null;
  following: string[];
  title: string;
  bodyHtml: string;
}

const today = () => {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
};

/** New or edit: the schedule's text, where and as whom it posts, when, and a live preview. */
export default class ScheduleModal extends FormModal<Attrs> {
  form!: Form;
  preview: Preview | null = null;
  previewing = false;
  timer: number | null = null;

  oninit(vnode: Mithril.Vnode<Attrs, this>) {
    super.oninit(vnode);

    const s = this.attrs.schedule;
    const me = Number(app.session.user!.id());
    this.form = {
      title: s?.title() ?? '',
      body: s?.body() ?? '',
      tagIds: s?.tagIds() ?? [],
      authorId: s?.authorId() ?? me,
      frequency: s?.frequency() ?? 'weekly',
      intervalDays: String(s?.intervalDays() ?? 7),
      weekdays: s?.weekdays() ?? [1],
      monthDay: String(s?.monthDay() ?? 1),
      timeOfDay: s?.timeOfDay() ?? '09:00',
      timezone: s?.timezone() ?? defaultTimezone(),
      startsOn: s?.startsOn() ?? today(),
      ends: s?.maxRuns() ? 'count' : s?.endsOn() ? 'date' : 'never',
      endsOn: s?.endsOn() ?? '',
      maxRuns: String(s?.maxRuns() ?? 10),
      sticky: s?.sticky() ?? false,
      locked: s?.locked() ?? false,
      unstickyPrevious: s?.unstickyPrevious() ?? false,
      lockPrevious: s?.lockPrevious() ?? false,
    };

    this.refresh(0);
  }

  className() {
    return 'EncoreModal Modal--large';
  }

  title() {
    return this.attrs.schedule ? t('ernestdefoe-encore.forum.modal.edit_title') : t('ernestdefoe-encore.forum.modal.new_title');
  }

  /** Change a field and refresh the preview a moment after typing stops. */
  set<K extends keyof Form>(key: K, value: Form[K]) {
    this.form[key] = value;
    this.refresh(500);
  }

  content() {
    return (
      <div className="Modal-body EncoreModal-body">
        <div className="Form EncoreModal-fields">
          {this.textFields()}
          {this.whenFields()}
          {this.options()}

          <div className="Form-group EncoreModal-actions">
            <Button type="submit" className="Button Button--primary" loading={this.loading}>
              {this.attrs.schedule ? t('ernestdefoe-encore.forum.modal.save') : t('ernestdefoe-encore.forum.modal.create')}
            </Button>
          </div>
        </div>

        <aside className="EncorePreview" aria-live="polite">
          <h4 className="EncorePreview-heading">{t('ernestdefoe-encore.forum.modal.preview_heading')}</h4>
          {this.previewView()}
        </aside>
      </div>
    );
  }

  /** The discussion's title and first post, its tags and who posts it. */
  textFields(): Mithril.Children {
    const f = this.form;

    return (
      <>
        <div className="Form-group">
          <label for="encore-title">{t('ernestdefoe-encore.forum.modal.title_label')}</label>
          <input
            id="encore-title"
            className="FormControl"
            maxlength={200}
            value={f.title}
            oninput={(e: InputEvent) => this.set('title', (e.target as HTMLInputElement).value)}
          />
        </div>
        <div className="Form-group">
          <label for="encore-body">{t('ernestdefoe-encore.forum.modal.body_label')}</label>
          <textarea
            id="encore-body"
            className="FormControl"
            rows={6}
            value={f.body}
            oninput={(e: InputEvent) => this.set('body', (e.target as HTMLTextAreaElement).value)}
          />
          <p className="helpText">
            {t('ernestdefoe-encore.forum.modal.placeholders_help', {
              list: '{date} {weekday} {day} {month} {year} {week} {time} {count} {date:MMM D}',
              offset: '{date+6:D MMMM}',
            })}
          </p>
        </div>

        {this.tagPicker()}

        <div className="Form-group">
          <label for="encore-author">{t('ernestdefoe-encore.forum.modal.author_label')}</label>
          <Select
            id="encore-author"
            value={`u${f.authorId}`}
            options={this.authorOptions()}
            onchange={(value: string) => this.set('authorId', Number(value.slice(1)))}
          />
        </div>
      </>
    );
  }

  /** The repeat rule, dates, time and timezone. */
  whenFields(): Mithril.Children {
    const f = this.form;
    const once = f.frequency === 'once';

    return (
      <fieldset className="EncoreModal-when">
        <legend>{t('ernestdefoe-encore.forum.modal.when_legend')}</legend>
        {this.repeatRow()}

        {this.ruleFields()}

        <div className="Form-group">
          <label for="encore-timezone">{t('ernestdefoe-encore.forum.modal.timezone_label')}</label>
          <Select
            id="encore-timezone"
            value={f.timezone}
            options={Object.fromEntries(timezones().map((zone) => [zone, zone.replace(/_/g, ' ')]))}
            onchange={(value: string) => this.set('timezone', value)}
          />
        </div>

        {once ? null : this.endsFields()}
      </fieldset>
    );
  }

  /** How often, from when, at what time. */
  repeatRow(): Mithril.Children {
    const f = this.form;
    const once = f.frequency === 'once';

    return (
      <div className="EncoreModal-row">
        <div className="Form-group">
          <label for="encore-frequency">{t('ernestdefoe-encore.forum.modal.repeat_label')}</label>
          <Select
            id="encore-frequency"
            value={f.frequency}
            options={{
              once: text('ernestdefoe-encore.forum.repeat.once'),
              daily: text('ernestdefoe-encore.forum.repeat.daily'),
              weekly: text('ernestdefoe-encore.forum.repeat.weekly'),
              monthly: text('ernestdefoe-encore.forum.repeat.monthly'),
              interval: text('ernestdefoe-encore.forum.repeat.interval'),
            }}
            onchange={(value: string) => this.set('frequency', value)}
          />
        </div>
        <div className="Form-group">
          <label for="encore-starts">
            {once ? t('ernestdefoe-encore.forum.modal.date_label') : t('ernestdefoe-encore.forum.modal.starts_label')}
          </label>
          <input
            id="encore-starts"
            type="date"
            className="FormControl"
            value={f.startsOn}
            oninput={(e: InputEvent) => this.set('startsOn', (e.target as HTMLInputElement).value)}
          />
        </div>
        <div className="Form-group">
          <label for="encore-time">{t('ernestdefoe-encore.forum.modal.time_label')}</label>
          <input
            id="encore-time"
            type="time"
            className="FormControl"
            value={f.timeOfDay}
            oninput={(e: InputEvent) => this.set('timeOfDay', (e.target as HTMLInputElement).value)}
          />
        </div>
      </div>
    );
  }

  /** The one field the repeat rule needs: days, day of the month or how many days apart. */
  ruleFields(): Mithril.Children {
    switch (this.form.frequency) {
      case 'weekly':
        return this.daysField();
      case 'monthly':
        return this.numberField(
          'monthDay',
          'encore-monthday',
          'ernestdefoe-encore.forum.modal.month_day_label',
          31,
          'ernestdefoe-encore.forum.modal.month_day_help'
        );
      case 'interval':
        return this.numberField('intervalDays', 'encore-interval', 'ernestdefoe-encore.forum.modal.interval_label', 365);
      default:
        return null;
    }
  }

  /** The weekdays, as toggle buttons. */
  daysField(): Mithril.Children {
    const days = this.form.weekdays;

    return (
      <div className="Form-group">
        <span className="EncoreModal-label" id="encore-days-label">
          {t('ernestdefoe-encore.forum.modal.days_label')}
        </span>
        <div className="EncoreModal-days" role="group" aria-labelledby="encore-days-label">
          {[1, 2, 3, 4, 5, 6, 7].map((day) => {
            const on = days.includes(day);
            return (
              <button
                type="button"
                className={classList('EncoreChip', on && 'is-on')}
                aria-pressed={on ? 'true' : 'false'}
                title={weekdayName(day, 'long')}
                onclick={() => this.toggleDay(day)}
              >
                {weekdayName(day)}
              </button>
            );
          })}
        </div>
      </div>
    );
  }

  /** Reads the days at click time: two quick taps can come before a redraw. */
  toggleDay(day: number) {
    const days = this.form.weekdays;
    this.set('weekdays', days.includes(day) ? days.filter((d) => d !== day) : [...days, day].sort());
  }

  /** A whole-number field: day of the month, days apart, number of posts. */
  numberField(key: 'monthDay' | 'intervalDays' | 'maxRuns', id: string, label: string, max?: number, help?: string): Mithril.Children {
    return (
      <div className="Form-group">
        <label for={id}>{t(label)}</label>
        <input
          id={id}
          type="number"
          min={1}
          max={max}
          className="FormControl EncoreModal-number"
          value={this.form[key]}
          oninput={(e: InputEvent) => this.set(key, (e.target as HTMLInputElement).value)}
        />
        {help ? <p className="helpText">{t(help)}</p> : null}
      </div>
    );
  }

  /** When a repeating schedule stops: never, on a date or after a number of posts. */
  endsFields(): Mithril.Children {
    const f = this.form;

    return (
      <div className="EncoreModal-row">
        <div className="Form-group">
          <label for="encore-ends">{t('ernestdefoe-encore.forum.modal.ends_label')}</label>
          <Select
            id="encore-ends"
            value={f.ends}
            options={{
              never: text('ernestdefoe-encore.forum.modal.ends_never'),
              date: text('ernestdefoe-encore.forum.modal.ends_date'),
              count: text('ernestdefoe-encore.forum.modal.ends_count'),
            }}
            onchange={(value: string) => this.set('ends', value)}
          />
        </div>
        {f.ends === 'date' ? (
          <div className="Form-group">
            <label for="encore-ends-on">{t('ernestdefoe-encore.forum.modal.ends_on_label')}</label>
            <input
              id="encore-ends-on"
              type="date"
              className="FormControl"
              value={f.endsOn}
              oninput={(e: InputEvent) => this.set('endsOn', (e.target as HTMLInputElement).value)}
            />
          </div>
        ) : null}
        {f.ends === 'count' ? this.numberField('maxRuns', 'encore-max-runs', 'ernestdefoe-encore.forum.modal.max_runs_label') : null}
      </div>
    );
  }

  tagPicker(): Mithril.Children {
    if (!('flarum-tags' in flarum.extensions)) return null;

    const rule = this.tagRule();
    const chosen = this.form.tagIds.map((id) => app.store.getById<Tag>('tags', String(id))).filter((tag): tag is Tag => !!tag);

    return (
      <div className="Form-group">
        <span className="EncoreModal-label" id="encore-tags-label">
          {t('ernestdefoe-encore.forum.modal.tags_label')}
        </span>
        <div className="EncoreModal-tags" role="group" aria-labelledby="encore-tags-label">
          {chosen.map((tag) => (
            <span className="EncoreChip is-on">{tag.name()}</span>
          ))}
          <Button className="Button Button--link EncoreModal-chooseTags" icon="fas fa-tag" onclick={() => this.chooseTags(chosen)}>
            {t(chosen.length ? 'ernestdefoe-encore.forum.modal.change_tags' : 'ernestdefoe-encore.forum.modal.choose_tags')}
          </Button>
        </div>
        {rule ? <p className="helpText">{rule}</p> : null}
      </div>
    );
  }

  /**
   * Core's tag picker with the composer's limits, stacked over this form. Bypassing the counts is offered
   * only when the schedule posts as you and you may bypass them: the server checks the posting account.
   */
  chooseTags(selected: Tag[]) {
    const bypass = !!app.forum.attribute('canBypassTagCounts') && this.form.authorId === Number(app.session.user!.id());

    app.modal.show(
      () => import('ext:flarum/tags/common/components/TagSelectionModal'),
      {
        title: text('ernestdefoe-encore.forum.modal.choose_tags'),
        selectedTags: selected,
        requireParentTag: true,
        allowResetting: bypass,
        limits: {
          allowBypassing: bypass,
          max: { primary: app.forum.attribute<number>('maxPrimaryTags'), secondary: app.forum.attribute<number>('maxSecondaryTags') },
          min: { primary: app.forum.attribute<number>('minPrimaryTags'), secondary: app.forum.attribute<number>('minSecondaryTags') },
        },
        canSelect: (tag: Tag) => tag.canStartDiscussion(),
        onsubmit: (tags: Tag[]) =>
          this.set(
            'tagIds',
            tags.map((tag) => Number(tag.id()))
          ),
      },
      true
    );
  }

  /** The forum's tag counts in words, so the rule is visible before saving. */
  tagRule(): string {
    const part = (kind: 'primary' | 'secondary'): string | null => {
      const min = app.forum.attribute<number>(`min${kind === 'primary' ? 'Primary' : 'Secondary'}Tags`) ?? 0;
      const max = app.forum.attribute<number>(`max${kind === 'primary' ? 'Primary' : 'Secondary'}Tags`) ?? 0;
      const words = {
        kind:
          kind === 'primary' ? text('ernestdefoe-encore.forum.modal.tag_kind_primary') : text('ernestdefoe-encore.forum.modal.tag_kind_secondary'),
        min,
        max,
      };
      if (max <= 0) return null;
      if (min === max) return text('ernestdefoe-encore.forum.modal.rule_exact', words);
      if (min <= 0) return text('ernestdefoe-encore.forum.modal.rule_up_to', words);
      return text('ernestdefoe-encore.forum.modal.rule_between', words);
    };

    const primary = part('primary');
    const secondary = part('secondary');
    if (primary && secondary) return text('ernestdefoe-encore.forum.modal.tags_rule_both', { primary, secondary });

    const rule = primary ?? secondary;

    return rule ? text('ernestdefoe-encore.forum.modal.tags_rule_one', { rule }) : '';
  }

  /** Myself, the admin's accounts, and whoever the schedule posts as now. Keys are strings so the order holds. */
  authorOptions(): Record<string, string> {
    const me = app.session.user!;
    const options: Record<string, string> = { [`u${me.id()}`]: text('ernestdefoe-encore.forum.modal.author_me', { name: me.displayName() }) };

    for (const account of app.forum.attribute<{ id: number; name: string }[]>('encoreAuthors') ?? []) {
      options[`u${account.id}`] ??= account.name;
    }

    const current = this.attrs.schedule?.author();
    if (current) options[`u${current.id()}`] ??= current.displayName();

    return options;
  }

  options(): Mithril.Children {
    const sticky = 'flarum-sticky' in flarum.extensions;
    const lock = 'flarum-lock' in flarum.extensions;
    if (!sticky && !lock) return null;

    const box = (key: 'sticky' | 'locked' | 'unstickyPrevious' | 'lockPrevious', label: string) => (
      <Switch state={this.form[key]} onchange={(value: boolean) => this.set(key, value)}>
        {t(label)}
      </Switch>
    );

    return (
      <fieldset className="EncoreModal-options">
        <legend>{t('ernestdefoe-encore.forum.modal.options_legend')}</legend>
        {sticky ? box('sticky', 'ernestdefoe-encore.forum.modal.sticky') : null}
        {lock ? box('locked', 'ernestdefoe-encore.forum.modal.locked') : null}
        {sticky && this.form.frequency !== 'once' ? box('unstickyPrevious', 'ernestdefoe-encore.forum.modal.unsticky_previous') : null}
        {lock && this.form.frequency !== 'once' ? box('lockPrevious', 'ernestdefoe-encore.forum.modal.lock_previous') : null}
      </fieldset>
    );
  }

  previewView(): Mithril.Children {
    const p = this.preview;
    if (!p) return this.previewing ? <LoadingIndicator size="small" display="inline" /> : null;

    return (
      <div className={classList('EncorePreview-content', this.previewing && 'is-stale')}>
        <p className="EncorePreview-when">
          {p.nextRunAt
            ? t('ernestdefoe-encore.forum.modal.preview_next', { when: when(new Date(p.nextRunAt), this.form.timezone) })
            : t('ernestdefoe-encore.forum.modal.preview_none')}
        </p>
        {p.following.length ? (
          <p className="EncorePreview-following">
            {t('ernestdefoe-encore.forum.modal.preview_then', { when: p.following.map((at) => when(new Date(at), this.form.timezone)).join(' · ') })}
          </p>
        ) : null}
        <h3 className="EncorePreview-title">
          {p.title || <span className="EncorePreview-empty">{t('ernestdefoe-encore.forum.modal.preview_no_title')}</span>}
        </h3>
        <div className="EncorePreview-body Post-body">{m.trust(p.bodyHtml)}</div>
      </div>
    );
  }

  attributes(): Record<string, unknown> {
    const f = this.form;
    const once = f.frequency === 'once';

    return {
      title: f.title,
      body: f.body,
      tagIds: f.tagIds,
      authorId: f.authorId,
      frequency: f.frequency,
      intervalDays: f.frequency === 'interval' ? Number(f.intervalDays) || null : null,
      weekdays: f.frequency === 'weekly' ? f.weekdays : [],
      monthDay: f.frequency === 'monthly' ? Number(f.monthDay) || null : null,
      timeOfDay: f.timeOfDay,
      timezone: f.timezone,
      startsOn: f.startsOn,
      endsOn: !once && f.ends === 'date' && f.endsOn ? f.endsOn : null,
      maxRuns: !once && f.ends === 'count' ? Number(f.maxRuns) || null : null,
      sticky: f.sticky,
      locked: f.locked,
      unstickyPrevious: !once && f.unstickyPrevious,
      lockPrevious: !once && f.lockPrevious,
    };
  }

  refresh(delay: number) {
    if (this.timer) clearTimeout(this.timer);
    this.timer = window.setTimeout(() => {
      this.previewing = true;
      m.redraw();
      app
        .request<{ data: Preview }>({
          method: 'POST',
          url: `${app.forum.attribute('apiUrl')}/encore-schedules/preview`,
          body: { data: { id: this.attrs.schedule?.id(), attributes: this.attributes() } },
          // A half-typed form is not an error worth an alert; the preview just stays as it was.
          errorHandler: () => {},
        })
        .then((response) => {
          this.preview = response.data;
        })
        .catch(() => {
          // A half-typed form: keep the last preview, no alert.
        })
        .finally(() => {
          this.previewing = false;
          m.redraw();
        });
    }, delay);
  }

  onremove(vnode: Mithril.VnodeDOM<Attrs, this>) {
    super.onremove(vnode);
    if (this.timer) clearTimeout(this.timer);
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();
    this.loading = true;

    const schedule = this.attrs.schedule ?? app.store.createRecord<Schedule>('encore-schedules');
    schedule
      .save(this.attributes())
      .then((saved) => {
        this.attrs.onsave(saved);
        this.hide();
      })
      .catch((error) => {
        this.loading = false;
        this.onerror(error);
        m.redraw();
      });
  }
}
