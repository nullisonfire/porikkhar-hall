// Student/admin/root sidebar shell — lazy chunk (perf P0-1): guests on the
// landing/auth pages never download console chrome. Public header/footer and
// gates stay in shells.tsx (eager). Nav contracts: STUDENT_NAV / ADMIN_NAV /
// ROOT_NAV (hrefs deep-linkable; App.tsx routes /admin/* and /root/* here).
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { localized, str, unwrapList } from '../lib/adapters';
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
    { href: '/question-bank', labelKey: 'nav.qbank', icon: 'bookOpen' },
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
  { titleKey: 'nav.group.core', items: [
    { href: '/admin', labelKey: 'admin.dashboard', icon: 'dashboard' },
    { href: '/admin/users', labelKey: 'admin.users', icon: 'users' },
    { href: '/admin/support', labelKey: 'admin.supportInbox', icon: 'headset' },
  ] },
  { titleKey: 'nav.group.academic', items: [
    { href: '/admin/taxonomy', labelKey: 'admin.taxonomy', icon: 'layers' },
    { href: '/admin/questions', labelKey: 'admin.questions', icon: 'fileCheck' },
    { href: '/admin/exams', labelKey: 'admin.exams', icon: 'clipboard' },
    { href: '/admin/reports', labelKey: 'admin.reports', icon: 'flag' },
  ] },
  { titleKey: 'nav.group.money', items: [
    { href: '/admin/plans', labelKey: 'admin.plans', icon: 'card' },
    { href: '/admin/orders', labelKey: 'admin.orders', icon: 'receipt' },
    { href: '/admin/payments', labelKey: 'admin.payments', icon: 'wallet' },
    { href: '/admin/payment-accounts', labelKey: 'admin.paymentAccounts', icon: 'building' },
    { href: '/admin/vouchers', labelKey: 'admin.vouchers', icon: 'ticket' },
  ] },
  { titleKey: 'nav.group.comms', items: [
    { href: '/admin/announcements', labelKey: 'admin.announcements', icon: 'megaphone' },
  ] },
  { titleKey: 'nav.group.ops', items: [
    { href: '/admin/settings', labelKey: 'admin.settings', icon: 'settings' },
    { href: '/admin/audit', labelKey: 'admin.auditLogs', icon: 'list' },
  ] },
];

export const ROOT_NAV: NavGroup[] = [
  { titleKey: 'nav.group.governance', items: [
    { href: '/root', labelKey: 'admin.dashboard', icon: 'crown' },
    { href: '/root/admins', labelKey: 'admin.users', icon: 'userCog' },
    { href: '/root/permissions', labelKey: 'common.permissions', icon: 'key' },
    { href: '/root/security', labelKey: 'nav.security', icon: 'shieldAlert' },
  ] },
  { titleKey: 'nav.group.ops', items: [
    { href: '/root/settings', labelKey: 'admin.settings', icon: 'settings' },
    { href: '/root/maintenance', labelKey: 'gate.maintenance.title', icon: 'wrench' },
    { href: '/root/policies', labelKey: 'nav.terms', icon: 'file' },
    { href: '/root/backups', labelKey: 'shell.backups', icon: 'archive' },
    { href: '/root/health', labelKey: 'shell.health', icon: 'activity' },
  ] },
  { titleKey: 'nav.group.oversight', items: [
    { href: '/admin', labelKey: 'shell.admin', icon: 'dashboard' },
    { href: '/root/audit', labelKey: 'admin.auditLogs', icon: 'list' },
    { href: '/root/analytics', labelKey: 'nav.analytics', icon: 'trending' },
  ] },
];

// --- Sidebar shells -----------------------------------------------------------
function SideNav({ groups, badges, onNavigate }: {
  groups: NavGroup[]; badges?: Record<string, number>; onNavigate?: () => void;
}) {
  const { t, navigate, locale } = useApp();
  const pathname = usePathname();
  const active = (href: string) =>
    pathname === href || (href !== '/admin' && href !== '/root' && href !== '/dashboard'
      && pathname.startsWith(`${href}/`));
  return (
    <nav className="side-nav" aria-label={t('nav.menu')}>
      {groups.map((g) => (
        <div key={g.titleKey} style={{ display: 'contents' }}>
          <p className="side-group-title">{t(g.titleKey)}</p>
          {g.items.map((item) => {
            const badge = badges?.[item.href] ?? item.badge;
            return (
              <a key={item.href} className="side-link" href={item.href}
                aria-current={active(item.href) ? 'page' : undefined}
                aria-label={t(item.labelKey)}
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

export function AppShell({ kind, titleKey, unread, badges, children }: {
  kind: ConsoleKind; titleKey: MessageKey; unread?: number;
  badges?: Record<string, number>; children: ReactNode;
}) {
  const { t, me, navigate, refreshMe } = useApp();
  const pathname = usePathname();
  const [collapsed, setCollapsed] = useState(() => {
    try { return localStorage.getItem('ph-sidebar-collapsed') === '1'; } catch { return false; }
  });
  const [drawer, setDrawer] = useState(false);
  const plan = usePlanChip();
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
  const sidebarBody = (onNavigate?: () => void) => (
    <>
      <div className="sidebar-head">
        <Brand subKey={subKey} />
      </div>
      <SideNav groups={groups} badges={{ '/notifications': unread ?? 0, ...badges }} onNavigate={onNavigate} />
      <div className="side-foot">
        {crossLinks.map((l) => (
          <a key={l.href} className="side-link" href={l.href} aria-label={t(l.labelKey)}
            onClick={(e) => { e.preventDefault(); onNavigate?.(); navigate(l.href); }}>
            <Icon name={l.icon} size={19} /><span className="side-label">{t(l.labelKey)}</span>
          </a>
        ))}
        {kind === 'student' && plan && (
          <a className="plan-chip" href={plan.href}
            onClick={(e) => { e.preventDefault(); onNavigate?.(); navigate(plan.href); }}>
            <Icon name="zap" size={16} /><span>{plan.label}</span>
          </a>
        )}
        {me && (
          <div className="side-user">
            <Avatar name={me.user.name} />
            <div className="side-user-meta">
              <strong>{me.user.name}</strong><span>{me.user.email}</span>
            </div>
            <button type="button" className="icon-btn" aria-label={t('nav.logout')}
              style={{ marginInlineStart: 'auto' }}
              onClick={() => void logout(navigate, refreshMe)}>
              <Icon name="logout" size={19} />
            </button>
          </div>
        )}
      </div>
    </>
  );
  const bottomItems: NavItem[] = kind === 'student'
    ? [
      { href: '/dashboard', labelKey: 'nav.home', icon: 'home' },
      { href: '/catalog', labelKey: 'nav.classes', icon: 'bookOpen' },
      { href: '/exam/setup', labelKey: 'nav.exam', icon: 'target' },
      { href: '/question-bank', labelKey: 'nav.qbank', icon: 'bookOpen' },
    { href: '/wrong-questions', labelKey: 'nav.wrong', icon: 'rotateCcw' },
    ]
    : groups.flatMap((g) => g.items).slice(0, 4);
  return (
    <div className={`shell${kind !== 'student' ? ' console' : ''}${collapsed ? ' collapsed' : ''}`}
      data-console={kind}>
      <aside className="sidebar">{sidebarBody()}</aside>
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
            <a className="icon-btn" href="/notifications" aria-label={t('nav.notifications')}
              style={{ position: 'relative' }}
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
        {bottomItems.map((item) => (
          <a key={item.href} href={item.href}
            aria-current={pathname === item.href ? 'page' : undefined}
            onClick={(e) => { e.preventDefault(); navigate(item.href); }}>
            <Icon name={item.icon} size={22} /><span>{t(item.labelKey)}</span>
          </a>
        ))}
        <button type="button" aria-label={t('nav.more')} onClick={() => setDrawer(true)}>
          <Icon name="menu" size={22} /><span>{t('nav.more')}</span>
        </button>
      </nav>
      <SlideDrawer open={drawer} onClose={() => setDrawer(false)} labelKey="nav.menu"
        className={kind !== 'student' ? 'console' : undefined}>
        <div className={kind !== 'student' ? 'drawer-console-inner' : undefined}
          style={{ display: 'flex', flexDirection: 'column', minHeight: '100%' }}>
          {sidebarBody(() => setDrawer(false))}
        </div>
      </SlideDrawer>
    </div>
  );
}

