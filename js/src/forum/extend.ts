import Extend from 'flarum/common/extenders';
import Schedule from './models/Schedule';
import Run from './models/Run';

/* The models and the schedules page (a lazy chunk, fetched when opened). */
export default [
  new Extend.Store().add('encore-schedules', Schedule).add('encore-runs', Run),
  new Extend.Routes().add('ernestdefoe-encore.schedules', '/encore', () => import('./components/SchedulesPage')),
];
