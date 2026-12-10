import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import humanTime from 'flarum/common/helpers/humanTime';
import classList from 'flarum/common/utils/classList';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import PageStructure from 'flarum/forum/components/PageStructure';
import type Mithril from 'mithril';
import type Schedule from '../models/Schedule';
import type Run from '../models/Run';
import ScheduleModal from './ScheduleModal';
import { describe, discussionUrl, t, text, when } from '../util';

const STATUS: Record<string, string> = {
  posted: 'ernestdefoe-encore.forum.log.status_posted',
  failed: 'ernestdefoe-encore.forum.log.status_failed',
  pending: 'ernestdefoe-encore.forum.log.status_pending',
};

/** `/encore`: the schedules, what each posts next and posted last, and the run log. */
export default class SchedulesPage extends Page {
  private schedules: Schedule[] = [];
  private runs: Run[] = [];
  private loading = true;
  private moreRuns = false;
  private moreSchedules = false;
  private loadingRuns = false;
  private busy: Record<string, boolean> = {};

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);
    app.setTitle(text('ernestdefoe-encore.forum.page.title'));

    if (!app.forum.attribute<boolean>('encoreCanManage')) {
      m.route.set(app.route('index'));
      return;
    }

    Promise.all([this.loadSchedules(), this.loadRuns(0)]).finally(() => {
      this.loading = false;
      m.redraw();
    });
  }

  loadSchedules(offset = 0): Promise<void> {
    return app.store
      .find<Schedule[]>('encore-schedules', { page: { offset, limit: 50 } })
      .then((schedules) => {
        this.schedules = offset ? [...this.schedules, ...schedules] : schedules;
        this.moreSchedules = !!schedules.payload?.links?.next;
      })
      .catch(() => {
        // app.request already showed the error alert.
      });
  }

  loadRuns(offset: number): Promise<void> {
    this.loadingRuns = true;
    return app.store
      .find<Run[]>('encore-runs', { page: { offset } })
      .then((runs) => {
        this.runs = offset ? [...this.runs, ...runs] : runs;
        this.moreRuns = !!runs.payload?.links?.next;
      })
      .catch(() => {
        // app.request already showed the error alert.
      })
      .finally(() => {
        this.loadingRuns = false;
        m.redraw();
      });
  }

  view() {
    return (
      <PageStructure className="EncorePage" sidebar={() => <IndexSidebar />}>
        <div className="EncorePage-header">
          <h1 className="EncorePage-heading">{t('ernestdefoe-encore.forum.page.title')}</h1>
          <Button className="Button Button--primary" icon="fas fa-plus" onclick={() => this.edit()}>
            {t('ernestdefoe-encore.forum.page.new_button')}
          </Button>
        </div>
        <p className="EncorePage-intro">{t('ernestdefoe-encore.forum.page.intro')}</p>

        {this.loading ? <LoadingIndicator /> : this.list()}

        <h2 className="EncorePage-subheading">{t('ernestdefoe-encore.forum.log.heading')}</h2>
        {this.log()}
      </PageStructure>
    );
  }

  list(): Mithril.Children {
    if (!this.schedules.length) return <p className="EncorePage-empty">{t('ernestdefoe-encore.forum.page.empty')}</p>;

    return [
      <ul className="EncoreList">{this.schedules.map((schedule) => this.card(schedule))}</ul>,
      this.moreSchedules ? (
        <Button className="Button" onclick={() => this.loadSchedules(this.schedules.length).finally(() => m.redraw())}>
          {t('ernestdefoe-encore.forum.log.load_more')}
        </Button>
      ) : null,
    ];
  }

  card(schedule: Schedule): Mithril.Children {
    const id = schedule.id()!;
    const tz = schedule.timezone();
    const paused = schedule.isPaused();

    return (
      <li className={classList('EncoreCard', paused && 'is-paused')} key={id}>
        <div className="EncoreCard-main">
          <h3 className="EncoreCard-title">
            {schedule.title()}
            {paused ? <span className="EncoreBadge">{t('ernestdefoe-encore.forum.card.paused')}</span> : null}
          </h3>
          <p className="EncoreCard-rule">
            {describe({
              frequency: schedule.frequency(),
              intervalDays: schedule.intervalDays(),
              weekdays: schedule.weekdays(),
              monthDay: schedule.monthDay(),
              timeOfDay: schedule.timeOfDay(),
              startsOn: schedule.startsOn(),
            })}{' '}
            <span className="EncoreCard-tz">({tz.replace(/_/g, ' ')})</span>
          </p>
          {this.facts(schedule)}
          {schedule.lastError() ? (
            <p className="EncoreCard-error" role="alert">
              {schedule.lastError()}
            </p>
          ) : null}
        </div>
        {this.actions(schedule)}
      </li>
    );
  }

  /** Post now, pause or resume, edit, delete. */
  actions(schedule: Schedule): Mithril.Children {
    const id = schedule.id()!;
    const paused = schedule.isPaused();

    return (
      <div className="EncoreCard-actions">
        <Button className="Button" icon="fas fa-paper-plane" loading={this.busy[`post${id}`]} onclick={() => this.postNow(schedule)}>
          {t('ernestdefoe-encore.forum.card.post_now')}
        </Button>
        <Button
          className="Button"
          icon={paused ? 'fas fa-play' : 'fas fa-pause'}
          loading={this.busy[`pause${id}`]}
          onclick={() => this.togglePause(schedule)}
        >
          {paused ? t('ernestdefoe-encore.forum.card.resume') : t('ernestdefoe-encore.forum.card.pause')}
        </Button>
        <Button className="Button" icon="fas fa-pencil-alt" onclick={() => this.edit(schedule)}>
          {t('ernestdefoe-encore.forum.card.edit')}
        </Button>
        <Button className="Button Button--danger" icon="fas fa-trash-alt" onclick={() => this.remove(schedule)}>
          {t('ernestdefoe-encore.forum.card.delete')}
        </Button>
      </div>
    );
  }

  /** Next post, last post, who posts it and how many so far. */
  facts(schedule: Schedule): Mithril.Children {
    const tz = schedule.timezone();
    const next = schedule.nextRunAt();
    const slug = schedule.lastDiscussionSlug();
    const author = schedule.author();

    return (
      <dl className="EncoreCard-facts">
        <div>
          <dt>{t('ernestdefoe-encore.forum.card.next')}</dt>
          <dd>{next ? when(next, tz) : t('ernestdefoe-encore.forum.card.finished')}</dd>
        </div>
        <div>
          <dt>{t('ernestdefoe-encore.forum.card.last')}</dt>
          <dd>
            {slug ? (
              <Link className="EncoreCard-link" href={discussionUrl(slug)}>
                {schedule.lastDiscussionTitle()}
              </Link>
            ) : (
              t('ernestdefoe-encore.forum.card.never')
            )}
            {schedule.lastRunAt() ? <span className="EncoreCard-ago"> · {humanTime(schedule.lastRunAt()!)}</span> : null}
          </dd>
        </div>
        <div>
          <dt>{t('ernestdefoe-encore.forum.card.posted_as')}</dt>
          <dd>{author ? author.displayName() : t('ernestdefoe-encore.forum.card.no_author')}</dd>
        </div>
        <div>
          <dt>{t('ernestdefoe-encore.forum.card.count')}</dt>
          <dd>{schedule.runCount()}</dd>
        </div>
      </dl>
    );
  }

  log(): Mithril.Children {
    if (!this.runs.length)
      return this.loadingRuns ? <LoadingIndicator /> : <p className="EncorePage-empty">{t('ernestdefoe-encore.forum.log.empty')}</p>;

    return (
      <div className="EncoreLog">
        <ul className="EncoreLog-list">
          {this.runs.map((run) => {
            const slug = run.discussionSlug();
            return (
              <li className={classList('EncoreLog-item', `is-${run.status()}`)} key={run.id()}>
                <span className={classList('EncoreStatus', `EncoreStatus--${run.status()}`)}>
                  {STATUS[run.status()] ? t(STATUS[run.status()]) : run.status()}
                </span>
                <span className="EncoreLog-title">
                  {slug ? (
                    <Link className="EncoreLog-link" href={discussionUrl(slug)}>
                      {run.title()}
                    </Link>
                  ) : (
                    run.title()
                  )}
                </span>
                <span className="EncoreLog-meta">
                  {humanTime(run.createdAt())}
                  {` · ${text(run.manual() ? 'ernestdefoe-encore.forum.log.manual' : 'ernestdefoe-encore.forum.log.scheduled')}`}
                  {run.missed() ? ` · ${text('ernestdefoe-encore.forum.log.missed', { count: run.missed() })}` : ''}
                </span>
                {run.message() ? <span className="EncoreLog-message">{run.message()}</span> : null}
              </li>
            );
          })}
        </ul>
        {this.moreRuns ? (
          <Button className="Button" loading={this.loadingRuns} onclick={() => this.loadRuns(this.runs.length)}>
            {t('ernestdefoe-encore.forum.log.load_more')}
          </Button>
        ) : null}
      </div>
    );
  }

  edit(schedule?: Schedule) {
    app.modal.show(ScheduleModal, {
      schedule,
      onsave: (saved: Schedule) => {
        if (!this.schedules.includes(saved)) this.schedules = [saved, ...this.schedules];
        m.redraw();
      },
    });
  }

  postNow(schedule: Schedule) {
    if (!confirm(text('ernestdefoe-encore.forum.card.post_now_confirm'))) return;

    const key = `post${schedule.id()}`;
    this.busy[key] = true;
    app
      .request<{ data: { discussionId: number | null } }>({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/encore-schedules/${schedule.id()}/post`,
      })
      .then(() => {
        app.alerts.show({ type: 'success' }, text('ernestdefoe-encore.forum.card.posted'));
        return Promise.all([app.store.find('encore-schedules', schedule.id()!), this.loadRuns(0)]);
      })
      .catch(() => {
        // app.request already showed the reason; the card and the run log have it too.
        return Promise.all([app.store.find('encore-schedules', schedule.id()!), this.loadRuns(0)]);
      })
      .finally(() => {
        this.busy[key] = false;
        m.redraw();
      });
  }

  togglePause(schedule: Schedule) {
    const key = `pause${schedule.id()}`;
    this.busy[key] = true;
    schedule
      .save({ isPaused: !schedule.isPaused() })
      .catch(() => {
        // app.request already showed the error alert.
      })
      .finally(() => {
        this.busy[key] = false;
        m.redraw();
      });
  }

  remove(schedule: Schedule) {
    if (!confirm(text('ernestdefoe-encore.forum.card.delete_confirm'))) return;

    schedule
      .delete()
      .then(() => {
        this.schedules = this.schedules.filter((other) => other !== schedule);
      })
      .catch(() => {
        // app.request already showed the error alert.
      })
      .finally(() => m.redraw());
  }
}
