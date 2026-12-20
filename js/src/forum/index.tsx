import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import LinkButton from 'flarum/common/components/LinkButton';
import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

export { default as extend } from './extend';

app.initializers.add('ernestdefoe-encore', () => {
  // The schedules page in the sidebar, for those who manage schedules. Read inside the hook: the
  // forum payload is not loaded yet when initializers run.
  extend('flarum/forum/components/IndexSidebar', 'navItems', function (items: ItemList<Mithril.Children>) {
    if (!app.forum.attribute<boolean>('encoreCanManage')) return;

    items.add(
      'ernestdefoe-encore',
      <LinkButton href={app.route('ernestdefoe-encore.schedules')} icon="fas fa-calendar-alt">
        {app.translator.trans('ernestdefoe-encore.forum.nav.schedules')}
      </LinkButton>,
      -5
    );
  });
});
