import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';

/* Every setting and permission. */
export default [
  new Extend.Admin()
    .setting(
      () => ({
        setting: 'ernestdefoe-encore.authors',
        type: 'text',
        label: app.translator.trans('ernestdefoe-encore.admin.settings.authors'),
        help: app.translator.trans('ernestdefoe-encore.admin.settings.authors_help'),
        placeholder: 'forumbot',
      }),
      100
    )
    .setting(
      () => ({
        setting: 'ernestdefoe-encore.timezone',
        type: 'text',
        label: app.translator.trans('ernestdefoe-encore.admin.settings.timezone'),
        help: app.translator.trans('ernestdefoe-encore.admin.settings.timezone_help'),
        placeholder: 'America/New_York',
      }),
      90
    )
    .setting(
      () => ({
        setting: 'ernestdefoe-encore.log_days',
        type: 'number',
        min: 7,
        max: 3650,
        label: app.translator.trans('ernestdefoe-encore.admin.settings.log_days'),
        help: app.translator.trans('ernestdefoe-encore.admin.settings.log_days_help'),
      }),
      80
    )
    .permission(
      () => ({
        permission: 'ernestdefoe-encore.manage',
        icon: 'fas fa-calendar-alt',
        label: app.translator.trans('ernestdefoe-encore.admin.permissions.manage'),
      }),
      'moderate',
      50
    ),
];
