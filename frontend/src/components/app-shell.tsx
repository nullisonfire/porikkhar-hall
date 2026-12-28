// Student/admin/root sidebar shell — lazy chunk (perf P0-1): guests on the
// landing/auth pages never download console chrome. Public header/footer and
// gates stay in shells.tsx (eager). Nav contracts: STUDENT_NAV / ADMIN_NAV /
// ROOT_NAV (hrefs deep-linkable; App.tsx routes /admin/* and /root/* here).
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { can, localized, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { formatNumber } from '../i18n/messages';
import { Icon } from './icons';
import { Avatar, SlideDrawer } from './ui';
import { Brand, LangThemeToggles, logout, usePathname } from './shells';
import type { NavGroup, NavItem } from './shells';

export const STUDENT_NAV: NavGroup[] = [
  { titleKey: 'nav.group.learning', items: [
    { href: '/dashboard', labelKey: 'nav.dashboard', icon: 'dashboard' },
    { href: '/catalog', labelKey: 'nav.classes', icon: 'bookOpen' },
    { href: '/exam/setup', labelKey: 'nav.freeExam', icon: 'target' },
    { href: '/scheduled', labelKey: 'nav.scheduled', icon: 'calendar' },
  ] },
  { titleKey: 'nav.group.practice', items: [
    { href: '/question-bank', labelKey: 'nav.qbank', icon: 'database' },
    { href: '/wrong-questions', labelKey: 'nav.wrong', icon: 'rotateCcw' },
    { href: '/favourites', labelKey: 'nav.favourites', icon: 'heart' },
    { href: '/history', labelKey: 'nav.history', icon: 'history' },
    { href: '/analytics', labelKey: 'nav.analytics', icon: 'chart' },
  ] },
  { titleKey: 'nav.group.access', items: [
    { href: '/plans', labelKey: 'nav.plans', icon: 'card' },
    { href: '/subscriptions', labelKey: 'nav.subscriptions', icon: 'receipt' },
    { href: '/redeem-voucher', labelKey: 'nav.redeem', icon: 'ticket' },
    { href: '/my-orders', labelKey: 'nav.myOrders', icon: 'wallet' },
    { href: '/notifications', labelKey: 'nav.notifications', icon: 'bell' },
    { href: '/announcements', labelKey: 'nav.announcements', icon: 'megaphone' },
    { href: '/support', labelKey: 'nav.support', icon: 'headset' },
    { href: '/security', labelKey: 'nav.security', icon: 'shield' },
    { href: '/profile', labelKey: 'nav.profile', icon: 'user' },
  ] },
];

export const ADMIN_NAV: NavGroup[] = [
  { titleKey: 'adm.group.overview', items: [
    { href: '/admin', labelKey: 'adm.sec.dashboard', icon: 'dashboard', permissions: ['view_analytics'] },
    { href: '/admin/analytics', labelKey: 'adm.sec.analytics', icon: 'trending', permissions: ['view_analytics'] },
  ] },
  { titleKey: 'adm.group.academic', items: [
    { href: '/admin/taxonomy', labelKey: 'adm.sec.taxonomy', icon: 'layers', permissions: ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters'] },
    { href: '/admin/questions', labelKey: 'adm.sec.questions', icon: 'fileCheck', permissions: ['manage_questions', 'import_questions'] },
    { href: '/admin/exams', labelKey: 'adm.sec.exams', icon: 'clipboard', permissions: ['manage_exams'] },
    { href: '/admin/reports', labelKey: 'adm.sec.reports', icon: 'flag', permissions: ['manage_reports'] },
    { href: '/admin/results', labelKey: 'adm.sec.results', icon: 'trophy', permissions: ['view_results'] },
  ] },
  { titleKey: 'adm.group.people', items: [
    { href: '/admin/users', labelKey: 'adm.sec.users', icon: 'users', permissions: ['manage_students', 'manage_admins'] },
    { href: '/admin/admins', labelKey: 'adm.sec.admins', icon: 'userCog', permissions: ['manage_admins'] },
  ] },
  { titleKey: 'adm.group.money', items: [
    { href: '/admin/plans', labelKey: 'adm.sec.plans', icon: 'card', permissions: ['manage_plans'] },
    { href: '/admin/payment-accounts', labelKey: 'adm.sec.paymentAccounts', icon: 'building', permissions: ['manage_payment_accounts'] },
    { href: '/admin/orders', labelKey: 'adm.sec.orders', icon: 'receipt', permissions: ['view_orders'] },
    { href: '/admin/payments', labelKey: 'adm.sec.payments', icon: 'wallet', permissions: ['view_orders', 'approve_payments', 'reject_payments'] },
    { href: '/admin/subscriptions', labelKey: 'adm.sec.subscriptions', icon: 'receipt', permissions: ['manage_subscriptions'] },
    { href: '/admin/vouchers', labelKey: 'adm.sec.vouchers', icon: 'ticket', permissions: ['manage_vouchers'] },
  ] },
  { titleKey: 'adm.group.comms', items: [
    { href: '/admin/announcements', labelKey: 'adm.sec.announcements', icon: 'megaphone', permissions: ['manage_announcements'] },
    { href: '/admin/email', labelKey: 'adm.sec.email', icon: 'mail', permissions: ['manage_email'] },
    { href: '/admin/contact', labelKey: 'adm.sec.contact', icon: 'message', permissions: ['manage_content'] },
    { href: '/admin/support', labelKey: 'adm.sec.support', icon: 'headset', permissions: ['manage_support'] },
  ] },
  { titleKey: 'adm.group.governance', items: [
    { href: '/admin/permissions', labelKey: 'adm.sec.permissions', icon: 'key', permissions: ['manage_permissions'] },
    { href: '/admin/security', labelKey: 'adm.sec.security', icon: 'shieldAlert', permissions: ['manage_security'] },
    { href: '/admin/policies', labelKey: 'adm.sec.policies', icon: 'file', permissions: ['manage_policies'] },
  ] },
  { titleKey: 'adm.group.ops', items: [
    { href: '/admin/maintenance', labelKey: 'adm.sec.maintenance', icon: 'wrench', permissions: ['manage_maintenance'] },
    { href: '/admin/backups', labelKey: 'adm.sec.backups', icon: 'archive', permissions: ['manage_backups'] },
    { href: '/admin/ops', labelKey: 'adm.sec.ops', icon: 'activity', permissions: ['manage_security', 'manage_settings'] },
    { href: '/admin/flags', labelKey: 'adm.sec.flags', icon: 'flag', permissions: ['manage_settings'] },
    { href: '/admin/site', labelKey: 'adm.sec.site', icon: 'globe', permissions: ['manage_settings'] },
    { href: '/admin/content', labelKey: 'adm.sec.content', icon: 'grid', permissions: ['manage_content'] },
  ] },
  { titleKey: 'adm.group.oversight', items: [
    { href: '/admin/audit', labelKey: 'adm.sec.audit', icon: 'list', permissions: ['view_audit_logs'] },
  ] },
];

export const ROOT_NAV: NavGroup[] = [
  { titleKey: 'adm.group.overview', items: [
    { href: '/root', labelKey: 'adm.sec.dashboard', icon: 'dashboard', permissions: ['view_analytics'] },
    { href: '/root/analytics', labelKey: 'adm.sec.analytics', icon: 'trending', permissions: ['view_analytics'] },
  ] },
  { titleKey: 'adm.group.academic', items: [
    { href: '/root/taxonomy', labelKey: 'adm.sec.taxonomy', icon: 'layers', permissions: ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters'] },
    { href: '/root/questions', labelKey: 'adm.sec.questions', icon: 'fileCheck', permissions: ['manage_questions', 'import_questions'] },
    { href: '/root/exams', labelKey: 'adm.sec.exams', icon: 'clipboard', permissions: ['manage_exams'] },
    { href: '/root/reports', labelKey: 'adm.sec.reports', icon: 'flag', permissions: ['manage_reports'] },
    { href: '/root/results', labelKey: 'adm.sec.results', icon: 'trophy', permissions: ['view_results'] },
  ] },
  { titleKey: 'adm.group.people', items: [
    { href: '/root/users', labelKey: 'adm.sec.users', icon: 'users', permissions: ['manage_students', 'manage_admins'] },
    { href: '/root/admins', labelKey: 'adm.sec.admins', icon: 'userCog', permissions: ['manage_admins'] },
  ] },
  { titleKey: 'adm.group.money', items: [
    { href: '/root/plans', labelKey: 'adm.sec.plans', icon: 'card', permissions: ['manage_plans'] },
    { href: '/root/payment-accounts', labelKey: 'adm.sec.paymentAccounts', icon: 'building', permissions: ['manage_payment_accounts'] },
    { href: '/root/orders', labelKey: 'adm.sec.orders', icon: 'receipt', permissions: ['view_orders'] },
    { href: '/root/payments', labelKey: 'adm.sec.payments', icon: 'wallet', permissions: ['view_orders', 'approve_payments', 'reject_payments'] },
    { href: '/root/subscriptions', labelKey: 'adm.sec.subscriptions', icon: 'receipt', permissions: ['manage_subscriptions'] },
    { href: '/root/vouchers', labelKey: 'adm.sec.vouchers', icon: 'ticket', permissions: ['manage_vouchers'] },
  ] },
  { titleKey: 'adm.group.comms', items: [
    { href: '/root/announcements', labelKey: 'adm.sec.announcements', icon: 'megaphone', permissions: ['manage_announcements'] },
    { href: '/root/email', labelKey: 'adm.sec.email', icon: 'mail', permissions: ['manage_email'] },
    { href: '/root/contact', labelKey: 'adm.sec.contact', icon: 'message', permissions: ['manage_content'] },
    { href: '/root/support', labelKey: 'adm.sec.support', icon: 'headset', permissions: ['manage_support'] },
  ] },
  { titleKey: 'adm.group.governance', items: [
    { href: '/root/permissions', labelKey: 'adm.sec.permissions', icon: 'key', permissions: ['manage_permissions'] },
    { href: '/root/security', labelKey: 'adm.sec.security', icon: 'shieldAlert', permissions: ['manage_security'] },
    { href: '/root/policies', labelKey: 'adm.sec.policies', icon: 'file', permissions: ['manage_policies'] },
  ] },
  { titleKey: 'adm.group.ops', items: [
    { href: '/root/maintenance', labelKey: 'adm.sec.maintenance', icon: 'wrench', permissions: ['manage_maintenance'] },
    { href: '/root/backups', labelKey: 'adm.sec.backups', icon: 'archive', permissions: ['manage_backups'] },
    { href: '/root/ops', labelKey: 'adm.sec.ops', icon: 'activity', permissions: ['manage_security', 'manage_settings'] },
    { href: '/root/flags', labelKey: 'adm.sec.flags', icon: 'flag', permissions: ['manage_settings'] },
    { href: '/root/site', labelKey: 'adm.sec.site', icon: 'globe', permissions: ['manage_settings'] },
    { href: '/root/content', labelKey: 'adm.sec.content', icon: 'grid', permissions: ['manage_content'] },
  ] },
  { titleKey: 'adm.group.oversight', items: [
    { href: '/root/audit', labelKey: 'adm.sec.audit', icon: 'list', permissions: ['view_audit_logs'] },
  ] },
  { titleKey: 'adm.group.governance', items: [
    { href: '/root/danger', labelKey: 'adm.sec.danger', icon: 'alert', rootOnly: true },
  ] },
];

// --- Sidebar shells -----------------------------------------------------------
function SideNav({ groups, badges, onNavigate }: {
  groups: NavGroup[]; badges?: Record<string, number>; onNavigate?: () => void;
}) {
  const { t, navigate, locale, me } = useApp();
  const pathname = usePathname();
  const visible = (item: NavItem) =>
    (!item.rootOnly || me?.user.role === 'root')
    && (!item.permissions?.length || can(me?.permissions, me?.user.role, ...item.permissions));
  const active = (href: string) =>
    pathname === href || (href !== '/admin' && href !== '/root' && href !== '/dashboard'
      && pathname.startsWith(`${href}/`));
  return (
    <nav className="side-nav" aria-label={t('nav.menu')}>
      {groups.filter((g) => g.items.some(visible)).map((g, gi) => (
        <div key={`${g.titleKey}-${gi}`} className="side-group">
          <p className="side-group-title">{t(g.titleKey)}</p>
          {g.items.filter(visible).map((item) => {
            const badge = badges?.[item.href] ?? item.badge;
            return (
              <a key={item.href} className="side-link" href={item.href} title={t(item.labelKey)}
                aria-current={active(item.href) ? 'page' : undefined}
                aria-label={badge && badge > 0
                  ? `${t(item.labelKey)} (${formatNumber(locale, badge)})`
                  : t(item.labelKey)}
                onClick={(e) => { e.preventDefault(); onNavigate?.(); navigate(item.href); }}>
                <Icon name={item.icon} size={19} />
                <span className="side-label">{t(item.labelKey)}</span>
                {!!badge && badge > 0 && (
                  <span className="side-badge" aria-hidden="true">{formatNumber(locale, badge)}</span>
                )}
              </a>
            );
          })}
        </div>
      ))}
    </nav>
  );
}

function usePlanChip(): { label: string; href: string } | null {
  const { t, me, locale } = useApp();
  const [label, setLabel] = useState<string | null>(null);
  useEffect(() => {
    if (!me) return;
    let live = true;
    api<unknown>('/subscriptions')
      .then((d) => {
        if (!live) return;
        const items = unwrapList(d).items as Rec[];
        const activeSub = items.find((s) => ['active', 'approved'].includes(str(s.status))
          && (!s.ends_at || new Date(str(s.ends_at)).getTime() > Date.now()));
        if (activeSub?.ends_at) {
          const date = new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
            { dateStyle: 'medium' }).format(new Date(str(activeSub.ends_at)));
          setLabel(t('shell.planUntil', { date }));
        } else setLabel(t('shell.planFree'));
      })
      .catch(() => { if (live) setLabel(t('shell.planFree')); });
    return () => { live = false; };
  }, [me, locale, t]);
  return label ? { label, href: '/plans' } : null;
}

function AnnouncementBanner() {
  const { t, locale, navigate } = useApp();
  const [item, setItem] = useState<Rec | null>(null);
  const [dismissed, setDismissed] = useState(false);
  useEffect(() => {
    let live = true;
    api<unknown>('/catalog/announcements?per_page=1')
      .then((d) => {
        if (!live) return;
        const first = unwrapList(d).items[0] as Rec | undefined;
        if (first && sessionStorage.getItem(`ph-ann-${str(first.id)}`) !== '1') setItem(first);
      })
      .catch(() => undefined);
    return () => { live = false; };
  }, []);
  if (!item || dismissed) return null;
  const title = localized(item, 'title', locale);
  if (!title) return null;
  return (
    <div className="announce-banner" role="status">
      <Icon name="megaphone" size={20} />
      <p><strong>{t('shell.announcement')}:</strong> {title}{' '}
        <a href="/announcements" onClick={(e) => { e.preventDefault(); navigate('/announcements'); }}>
          {t('common.viewAll')}
        </a>
      </p>
      <button type="button" className="icon-btn" aria-label={t('shell.dismiss')}
        onClick={() => { sessionStorage.setItem(`ph-ann-${str(item.id)}`, '1'); setDismissed(true); }}>
        <Icon name="x" size={18} />
      </button>
    </div>
  );
}

export type ConsoleKind = 'student' | 'admin' | 'root';

/** Pending-queue badges for admin/root sidebar, from the existing dashboard
 *  counts endpoint. Permission-safe: only fetched when the user may view
 *  analytics (the endpoint's own gate), and SideNav only renders badges on
 *  nav items the user is allowed to see. One fetch per shell mount — the
 *  shell persists across console navigation, so no polling. */
function useAdminBadges(kind: ConsoleKind): Record<string, number> {
  const { me } = useApp();
  const [badges, setBadges] = useState<Record<string, number>>({});
  const allowed = kind !== 'student'
    && can(me?.permissions, me?.user.role, 'view_analytics');
  useEffect(() => {
    if (!allowed) { setBadges({}); return; }
    let live = true;
    api<unknown>('/admin/dashboard')
      .then((d) => {
        if (!live) return;
        const stats = unwrapRecord(d, 'stats', 'data');
        const base = kind === 'root' ? '/root' : '/admin';
        const count = (v: unknown) => Math.max(0, Number(v) || 0);
        setBadges({
          [`${base}/orders`]: count(stats.orders_pending),
          [`${base}/payments`]: count(stats.payments_pending),
          [`${base}/support`]: count(stats.support_open),
          [`${base}/reports`]: count(stats.reports_open),
        });
      })
      .catch(() => { if (live) setBadges({}); });
    return () => { live = false; };
  }, [allowed, kind]);
  return badges;
}

export function AppShell({ kind, titleKey, unread, badges, children }: {
  kind: ConsoleKind; titleKey: MessageKey; unread?: number;
  badges?: Record<string, number>; children: ReactNode;
}) {
  const { t, me, navigate, refreshMe, locale } = useApp();
  const pathname = usePathname();
  const [collapsed, setCollapsed] = useState(() => {
    try { return localStorage.getItem('ph-sidebar-collapsed') === '1'; } catch { return false; }
  });
  const [drawer, setDrawer] = useState(false);
  const plan = usePlanChip();
  const adminBadges = useAdminBadges(kind);
  const groups = kind === 'student' ? STUDENT_NAV : kind === 'admin' ? ADMIN_NAV : ROOT_NAV;
  const subKey: MessageKey = kind === 'student' ? 'shell.student' : kind === 'admin' ? 'shell.admin' : 'shell.root';
  const hasAdmin = !!me && (me.permissions.length > 0 || me.user.role === 'root' || me.user.role === 'admin');
  const crossLinks: NavItem[] = [
    ...(kind !== 'student' ? [{ href: '/dashboard', labelKey: 'shell.viewSite', icon: 'home' } as NavItem] : []),
    ...(kind === 'student' && hasAdmin ? [{ href: '/admin', labelKey: 'nav.admin', icon: 'settings' } as NavItem] : []),
    ...(kind !== 'root' && me?.user.role === 'root' ? [{ href: '/root', labelKey: 'nav.root', icon: 'crown' } as NavItem] : []),
  ];
  const toggleCollapsed = () => setCollapsed((c) => {
    try { localStorage.setItem('ph-sidebar-collapsed', c ? '0' : '1'); } catch { /* ignore */ }
    return !c;
  });
  // variant: the mobile drawer must ignore the persisted collapsed rail
  // (labels/avatar/meta always shown there); only the desktop sidebar rails.
  const sidebarBody = (variant: 'sidebar' | 'drawer', onNavigate?: () => void) => {
    const rail = variant === 'sidebar' && collapsed;
    return (
    <>
      <div className="sidebar-head">
        <Brand subKey={subKey} compact={rail} />
        {kind === 'root' && !rail && <span className="root-dot" aria-hidden="true" />}
      </div>
      <SideNav groups={groups} badges={{ '/notifications': unread ?? 0, ...adminBadges, ...badges }} onNavigate={onNavigate} />
      <div className="side-foot">
        {crossLinks.map((l) => (
          <a key={l.href} className="side-link" href={l.href} aria-label={t(l.labelKey)} title={t(l.labelKey)}
            onClick={(e) => { e.preventDefault(); onNavigate?.(); navigate(l.href); }}>
            <Icon name={l.icon} size={19} /><span className="side-label">{t(l.labelKey)}</span>
          </a>
        ))}
        {kind === 'student' && plan && !rail && (
          <a className="plan-chip" href={plan.href}
            onClick={(e) => { e.preventDefault(); onNavigate?.(); navigate(plan.href); }}>
            <Icon name="zap" size={16} /><span>{plan.label}</span>
          </a>
        )}
        {me && (
          <div className={`side-user${rail ? ' side-user-collapsed' : ''}`}>
            {!rail && <Avatar name={me.user.name} src={me.user.avatar_url} />}
            {!rail && (
              <div className="side-user-meta">
                <strong>{me.user.name}</strong><span>{me.user.email}</span>
              </div>
            )}
            <button type="button" aria-label={t('nav.logout')} title={t('nav.logout')}
              className={`icon-btn side-logout${rail ? '' : ' u-ms-auto'}`}
              onClick={() => void logout(navigate, refreshMe)}>
              <Icon name="logout" size={19} />
            </button>
          </div>
        )}
      </div>
    </>
    );
  };
  // Student: 4 items + More = 5 (grid is repeat(5,1fr)); wrong-questions
  // stays in the drawer. Admin/root: work queues first, then nav order.
  const permitted = groups.flatMap((g) => g.items)
    .filter((item) => (!item.rootOnly || me?.user.role === 'root')
      && (!item.permissions?.length
        || can(me?.permissions, me?.user.role, ...item.permissions)));
  const queueItems = [`/${kind}`, `/${kind}/orders`, `/${kind}/payments`, `/${kind}/support`]
    .flatMap((href) => {
      const found = permitted.find((item) => item.href === href);
      return found ? [found] : [];
    });
  const bottomItems: NavItem[] = kind === 'student'
    ? [
      { href: '/dashboard', labelKey: 'nav.home', icon: 'home' },
      { href: '/catalog', labelKey: 'nav.classes', icon: 'bookOpen' },
      { href: '/exam/setup', labelKey: 'nav.exam', icon: 'target' },
      { href: '/question-bank', labelKey: 'nav.qbank', icon: 'database' },
    ]
    : [...queueItems, ...permitted.filter((item) => !queueItems.includes(item))].slice(0, 4);
  return (
    <div className={`shell${kind !== 'student' ? ' console' : ''}${collapsed ? ' collapsed' : ''}`}
      data-console={kind}>
      <aside className="sidebar">{sidebarBody('sidebar')}</aside>
      <div className="shell-main">
        <div className="topbar">
          <button type="button" className="icon-btn shell-menu-btn" aria-label={t('nav.openMenu')}
            aria-expanded={drawer} onClick={() => setDrawer(true)}>
            <Icon name="menu" size={22} />
          </button>
          <button type="button" aria-label={t(collapsed ? 'nav.expand' : 'nav.collapse')}
            aria-pressed={collapsed} onClick={toggleCollapsed}
            className="icon-btn collapse-btn">
            <Icon name="panelLeft" size={20} />
          </button>
          <span className="topbar-title">{t(titleKey)}</span>
          <span className="topbar-spacer" />
          <LangThemeToggles />
          {me && (
            <a className="icon-btn u-rel" href="/notifications" aria-label={t('nav.notifications')}
              onClick={(e) => { e.preventDefault(); navigate('/notifications'); }}>
              <Icon name="bell" size={20} />
              {!!unread && unread > 0 && <span className="nav-badge" aria-hidden="true">{unread}</span>}
            </a>
          )}
        </div>
        <main id="main" className={`shell-content${kind !== 'student' ? ' console-dense' : ''}`} tabIndex={-1}>
          {kind === 'student' && <AnnouncementBanner />}
          {children}
        </main>
      </div>
      <nav className="bottom-nav" aria-label={t('nav.menu')}>
        {bottomItems.map((item) => {
          const badge = badges?.[item.href] ?? adminBadges[item.href] ?? item.badge;
          return (
            <a key={item.href} href={item.href} title={t(item.labelKey)}
              aria-label={badge && badge > 0
                ? `${t(item.labelKey)} (${formatNumber(locale, badge)})`
                : t(item.labelKey)}
              aria-current={pathname === item.href ? 'page' : undefined}
              onClick={(e) => { e.preventDefault(); navigate(item.href); }}>
              <Icon name={item.icon} size={22} />
              <span className="bottom-nav-label">{t(item.labelKey)}</span>
              {!!badge && badge > 0 && (
                <span className="nav-badge" aria-hidden="true">{formatNumber(locale, badge)}</span>
              )}
            </a>
          );
        })}
        <button type="button" aria-label={t('nav.more')} aria-haspopup="dialog"
          aria-expanded={drawer} onClick={() => setDrawer(true)}>
          <Icon name="menu" size={22} /><span className="bottom-nav-label">{t('nav.more')}</span>
        </button>
      </nav>
      <SlideDrawer open={drawer} onClose={() => setDrawer(false)} labelKey="nav.menu"
        className={`${kind !== 'student' ? 'console ' : ''}drawer-full`}>
        <div className="drawer-inner drawer-full">
          {sidebarBody('drawer', () => setDrawer(false))}
        </div>
      </SlideDrawer>
    </div>
  );
}

