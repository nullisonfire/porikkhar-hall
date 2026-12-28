// Slice C console router: deep-linkable /admin/* (indigo) and /root/*
// (amber) sections, grouped permission-gated nav with pending badges,
// executive dashboard. Section components live in AdminContent/AdminPeople/
// AdminMoney/AdminComms/AdminOps; shared kit in AdminShared.
import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { can, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { formatNumber } from '../i18n/messages';
import { LineChart, Sparkline } from '../components/charts';
import { Icon } from '../components/icons';
import type { IconName } from '../components/icons';
import {
  Badge, Button, ConfirmDialog, EmptyState, PageHeader, SegmentedControl, Skeleton,
  StatusBadge, ToastStack, useToasts,
} from '../components/ui';
import type { Tone } from '../components/ui';
import {
  ConsoleProvider, DateCell, Denied, MoneyCell, NumCell, PersonCell, Unavailable,
} from './AdminShared';
import type { ConsoleCtx } from './AdminShared';
// Section modules are lazy per group (perf P0-1): opening /admin/users no
// longer downloads money/comms/ops code. Dashboard stays eager (landing).
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type SectionModule = Record<string, React.ComponentType<any>>;
const lazySection = (load: () => Promise<unknown>, name: string) =>
  lazy(() => load().then((m) => ({ default: (m as SectionModule)[name] })));
const TaxonomySection = lazySection(() => import('./AdminContent'), 'TaxonomySection');
const QuestionsSection = lazySection(() => import('./AdminContent'), 'QuestionsSection');
const ExamsSection = lazySection(() => import('./AdminContent'), 'ExamsSection');
const ReportsSection = lazySection(() => import('./AdminContent'), 'ReportsSection');
const UsersSection = lazySection(() => import('./AdminPeople'), 'UsersSection');
const PermissionsSection = lazySection(() => import('./AdminPeople'), 'PermissionsSection');
const ResultsSection = lazySection(() => import('./AdminPeople'), 'ResultsSection');
const SubscriptionsSection = lazySection(() => import('./AdminPeople'), 'SubscriptionsSection');
const PlansSection = lazySection(() => import('./AdminMoney'), 'PlansSection');
const PaymentAccountsSection = lazySection(() => import('./AdminMoney'), 'PaymentAccountsSection');
const OrdersSection = lazySection(() => import('./AdminMoney'), 'OrdersSection');
const PaymentsSection = lazySection(() => import('./AdminMoney'), 'PaymentsSection');
const VouchersSection = lazySection(() => import('./AdminMoney'), 'VouchersSection');
const AnnouncementsSection = lazySection(() => import('./AdminComms'), 'AnnouncementsSection');
const EmailSection = lazySection(() => import('./AdminComms'), 'EmailSection');
const ContactSection = lazySection(() => import('./AdminComms'), 'ContactSection');
const SupportSection = lazySection(() => import('./AdminComms'), 'SupportSection');
const AnalyticsSection = lazySection(() => import('./AdminOps'), 'AnalyticsSection');
const AuditSection = lazySection(() => import('./AdminOps'), 'AuditSection');
const BackupsSection = lazySection(() => import('./AdminOps'), 'BackupsSection');
const ContentSection = lazySection(() => import('./AdminOps'), 'ContentSection');
const DangerSection = lazySection(() => import('./AdminOps'), 'DangerSection');
const FlagsSection = lazySection(() => import('./AdminOps'), 'FlagsSection');
const MaintenanceSection = lazySection(() => import('./AdminOps'), 'MaintenanceSection');
const OpsSection = lazySection(() => import('./AdminOps'), 'OpsSection');
const PoliciesSection = lazySection(() => import('./AdminOps'), 'PoliciesSection');
const SecuritySection = lazySection(() => import('./AdminOps'), 'SecuritySection');
const SiteSettingsSection = lazySection(() => import('./AdminOps'), 'SiteSettingsSection');

interface SectionDef {
  id: string;
  labelKey: MessageKey;
  icon: IconName;
  group: MessageKey;
  permissions: string[]; // any-of; empty = any staff; root bypasses
  rootOnly?: boolean;
  badgeKey?: string; // dashboard stats key for pending badge
  render: () => ReactNode;
}

const SECTIONS: SectionDef[] = [
  { id: 'dashboard', labelKey: 'adm.sec.dashboard', icon: 'dashboard', group: 'adm.group.overview',
    permissions: ['view_analytics'], render: () => <DashboardSection /> },
  { id: 'analytics', labelKey: 'adm.sec.analytics', icon: 'trending', group: 'adm.group.overview',
    permissions: ['view_analytics'], render: () => <AnalyticsSection /> },
  { id: 'taxonomy', labelKey: 'adm.sec.taxonomy', icon: 'layers', group: 'adm.group.academic',
    permissions: ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters'],
    render: () => <TaxonomySection /> },
  { id: 'questions', labelKey: 'adm.sec.questions', icon: 'fileCheck', group: 'adm.group.academic',
    permissions: ['manage_questions', 'import_questions'], render: () => <QuestionsSection /> },
  { id: 'exams', labelKey: 'adm.sec.exams', icon: 'clipboard', group: 'adm.group.academic',
    permissions: ['manage_exams'], render: () => <ExamsSection /> },
  { id: 'reports', labelKey: 'adm.sec.reports', icon: 'flag', group: 'adm.group.academic',
    permissions: ['manage_reports'], badgeKey: 'reports_open', render: () => <ReportsSection /> },
  { id: 'results', labelKey: 'adm.sec.results', icon: 'trophy', group: 'adm.group.academic',
    permissions: ['view_results'], render: () => <ResultsSection /> },
  { id: 'users', labelKey: 'adm.sec.users', icon: 'users', group: 'adm.group.people',
    permissions: ['manage_students', 'manage_admins'], render: () => <UsersSection /> },
  { id: 'admins', labelKey: 'adm.sec.admins', icon: 'userCog', group: 'adm.group.people',
    permissions: ['manage_admins'], render: () => <UsersSection adminsOnly /> },
  { id: 'permissions', labelKey: 'adm.sec.permissions', icon: 'key', group: 'adm.group.governance',
    permissions: ['manage_permissions'], render: () => <PermissionsSection /> },
  { id: 'plans', labelKey: 'adm.sec.plans', icon: 'card', group: 'adm.group.money',
    permissions: ['manage_plans'], render: () => <PlansSection /> },
  { id: 'payment-accounts', labelKey: 'adm.sec.paymentAccounts', icon: 'building', group: 'adm.group.money',
    permissions: ['manage_payment_accounts'], render: () => <PaymentAccountsSection /> },
  { id: 'orders', labelKey: 'adm.sec.orders', icon: 'receipt', group: 'adm.group.money',
    permissions: ['view_orders'], badgeKey: 'orders_pending', render: () => <OrdersSection /> },
  { id: 'payments', labelKey: 'adm.sec.payments', icon: 'wallet', group: 'adm.group.money',
    permissions: ['view_orders', 'approve_payments', 'reject_payments'],
    badgeKey: 'payments_pending', render: () => <PaymentsSection /> },
  { id: 'subscriptions', labelKey: 'adm.sec.subscriptions', icon: 'receipt', group: 'adm.group.money',
    permissions: ['manage_subscriptions'], render: () => <SubscriptionsSection /> },
  { id: 'vouchers', labelKey: 'adm.sec.vouchers', icon: 'ticket', group: 'adm.group.money',
    permissions: ['manage_vouchers'], render: () => <VouchersSection /> },
  { id: 'announcements', labelKey: 'adm.sec.announcements', icon: 'megaphone', group: 'adm.group.comms',
    permissions: ['manage_announcements'], render: () => <AnnouncementsSection /> },
  { id: 'email', labelKey: 'adm.sec.email', icon: 'mail', group: 'adm.group.comms',
    permissions: ['manage_email'], render: () => <EmailSection /> },
  { id: 'contact', labelKey: 'adm.sec.contact', icon: 'message', group: 'adm.group.comms',
    permissions: ['manage_content'], render: () => <ContactSection /> },
  { id: 'support', labelKey: 'adm.sec.support', icon: 'headset', group: 'adm.group.comms',
    permissions: ['manage_support'], badgeKey: 'support_open', render: () => <SupportSection /> },
  { id: 'security', labelKey: 'adm.sec.security', icon: 'shieldAlert', group: 'adm.group.governance',
    permissions: ['manage_security'], render: () => <SecuritySection /> },
  { id: 'policies', labelKey: 'adm.sec.policies', icon: 'file', group: 'adm.group.governance',
    permissions: ['manage_policies'], render: () => <PoliciesSection /> },
  { id: 'maintenance', labelKey: 'adm.sec.maintenance', icon: 'wrench', group: 'adm.group.ops',
    permissions: ['manage_maintenance'], render: () => <MaintenanceSection /> },
  { id: 'backups', labelKey: 'adm.sec.backups', icon: 'archive', group: 'adm.group.ops',
    permissions: ['manage_backups'], render: () => <BackupsSection /> },
  { id: 'ops', labelKey: 'adm.sec.ops', icon: 'activity', group: 'adm.group.ops',
    permissions: ['manage_security', 'manage_settings'], render: () => <OpsSection /> },
  { id: 'flags', labelKey: 'adm.sec.flags', icon: 'flag', group: 'adm.group.ops',
    permissions: ['manage_settings'], render: () => <FlagsSection /> },
  { id: 'site', labelKey: 'adm.sec.site', icon: 'globe', group: 'adm.group.ops',
    permissions: ['manage_settings'], render: () => <SiteSettingsSection /> },
  { id: 'content', labelKey: 'adm.sec.content', icon: 'grid', group: 'adm.group.ops',
    permissions: ['manage_content'], render: () => <ContentSection /> },
  { id: 'audit', labelKey: 'adm.sec.audit', icon: 'list', group: 'adm.group.oversight',
    permissions: ['view_audit_logs'], render: () => <AuditSection /> },
  { id: 'danger', labelKey: 'adm.sec.danger', icon: 'alert', group: 'adm.group.governance',
    permissions: [], rootOnly: true, render: () => <DangerSection /> },
];

/** Deep-link aliases (shell nav + original console paths). */
const ALIASES: Record<string, string> = {
  '': 'dashboard', overview: 'dashboard', home: 'dashboard',
  settings: 'site', 'site-settings': 'site', branding: 'site',
  health: 'ops', cache: 'ops', 'failed-jobs': 'ops',
  'audit-logs': 'audit', emails: 'email', 'email-center': 'email',
  'payment-verification': 'payments', 'hijack-reports': 'security',
  'question-reports': 'reports', 'feature-flags': 'flags',
  'landing': 'content', 'content-blocks': 'content',
  'contact-messages': 'contact', 'danger-zone': 'danger',
};

function sectionFromPath(pathname: string): string {
  const parts = pathname.split('/').filter(Boolean);
  const raw = parts[1] ?? '';
  return ALIASES[raw] ?? raw;
}

// --- Executive dashboard ----------------------------------------------------------
function DashboardSection() {
  const { t, locale, navigate } = useApp();
  const [stats, setStats] = useState<Rec | null>(null);
  const [analytics, setAnalytics] = useState<Rec | null>(null);
  const [analyticsFailed, setAnalyticsFailed] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [days, setDays] = useState('30');
  const [recent, setRecent] = useState<Record<string, Rec[]>>({});
  const base = window.location.pathname.startsWith('/root') ? '/root' : '/admin';

  useEffect(() => {
    let live = true;
    api<Rec>('/admin/dashboard')
      .then((d) => { if (live) setStats(unwrapRecord(d, 'stats', 'data')); })
      .catch((e: unknown) => { if (live) setError(e); });
    const loadRecent = (key: string, path: string) =>
      api<unknown>(path)
        .then((d) => { if (live) setRecent((cur) => ({ ...cur, [key]: unwrapList(d).items.slice(0, 5) })); })
        .catch(() => undefined);
    void loadRecent('orders', '/admin/orders?per_page=5');
    void loadRecent('payments', '/admin/payments?per_page=5');
    void loadRecent('support', '/admin/support/conversations?per_page=5');
    void loadRecent('audit', '/admin/audit-logs?per_page=5');
    return () => { live = false; };
  }, []);

  useEffect(() => {
    let live = true;
    setAnalyticsFailed(false);
    api<Rec>(`/admin/analytics/deep?days=${days}`)
      .then((d) => { if (live) setAnalytics(unwrapRecord(d, 'analytics', 'data')); })
      .catch(() => { if (live) { setAnalytics(null); setAnalyticsFailed(true); } });
    return () => { live = false; };
  }, [days]);

  if (error && !stats) return <Unavailable error={error} />;
  if (!stats) return <Skeleton rows={4} variant="cards" />;
  const revenue = (analytics?.revenue ?? {}) as Rec;
  const signups = (analytics?.signups ?? {}) as Rec;
  const attempts = (analytics?.attempts ?? {}) as Rec;
  const seriesOf = (rec: Rec) => (Array.isArray(rec.series) ? rec.series as Rec[] : [])
    .map((p) => ({ label: str(p.day).slice(5), value: Number(p.value) || 0 }));
  const cards: { icon: IconName; labelKey: MessageKey; value: ReactNode; hint?: ReactNode; tone?: Tone; to?: string }[] = [
    { icon: 'users', labelKey: 'admin.stats.users', value: <NumCell value={stats.users_total} />,
      hint: `${t('adm.dash.signups7d')}: ${formatNumber(locale, Number(stats.users_new_7d) || 0)}`, to: 'users' },
    { icon: 'wallet', labelKey: 'adm.dash.revenue', value: <MoneyCell value={stats.revenue_approved} />,
      tone: 'success', to: 'payments' },
    { icon: 'fileCheck', labelKey: 'admin.stats.questions', value: <NumCell value={stats.questions_active} />, to: 'questions' },
    { icon: 'clipboard', labelKey: 'admin.stats.attempts', value: <NumCell value={stats.attempts_total} />,
      hint: `${t('adm.dash.attemptsToday')}: ${formatNumber(locale, Number(stats.attempts_today) || 0)}`, to: 'results' },
    { icon: 'card', labelKey: 'adm.dash.activeSubs', value: <NumCell value={stats.subscriptions_active} />, to: 'subscriptions' },
    { icon: 'receipt', labelKey: 'adm.dash.pendingOrders', value: <NumCell value={stats.orders_pending} />,
      tone: Number(stats.orders_pending) ? 'warning' : 'neutral', to: 'orders' },
    { icon: 'wallet', labelKey: 'admin.stats.pendingPayments', value: <NumCell value={stats.payments_pending} />,
      tone: Number(stats.payments_pending) ? 'warning' : 'neutral', to: 'payments' },
    { icon: 'headset', labelKey: 'admin.stats.supportOpen', value: <NumCell value={stats.support_open} />,
      tone: Number(stats.support_open) ? 'warning' : 'neutral', to: 'support' },
    { icon: 'flag', labelKey: 'adm.dash.openReports', value: <NumCell value={stats.reports_open} />,
      tone: Number(stats.reports_open) ? 'danger' : 'neutral', to: 'reports' },
    { icon: 'calendar', labelKey: 'admin.exams', value: <NumCell value={stats.exams_active} />, to: 'exams' },
  ];
  const recentBlock = (titleKey: MessageKey, rows: Rec[] | undefined, render: (r: Rec) => ReactNode, to: string) => (
    <section className="card">
      <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
        <h3 style={{ margin: 0, flex: 1 }}>{t(titleKey)}</h3>
        <Button variant="ghost" size="sm" icon="arrowRight" onClick={() => navigate(`${base}/${to}`)}>
          {t('common.view')}
        </Button>
      </div>
      {!rows?.length ? <p className="muted">{t('common.empty.title')}</p> : (
        <div className="row-list" style={{ marginTop: 10 }}>
          {rows.map((r, i) => (
            <div key={str(r.id ?? i)} style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
              <span style={{ flex: 1, minWidth: 160 }}>{render(r)}</span>
              <StatusBadge value={r.status} />
              <DateCell value={r.created_at ?? r.last_message_at} />
            </div>
          ))}
        </div>
      )}
    </section>
  );
  return (
    <div>
      <div className="grid cols-4">
        {cards.map((c) => (
          <button key={c.labelKey} type="button" className="card stat-card hover-lift press-subtle"
            style={{ textAlign: 'start', cursor: 'pointer', font: 'inherit', color: 'inherit' }}
            onClick={() => c.to && navigate(`${base}/${c.to}`)}>
            <span className={`icon-tile tone-${c.tone ?? 'accent'}`} aria-hidden="true">
              <Icon name={c.icon} size={22} />
            </span>
            <span>
              <span className="stat-value" style={{ display: 'block' }}>{c.value}</span>
              <span className="stat-label" style={{ display: 'block' }}>{t(c.labelKey)}</span>
              {c.hint && <span className="muted stat-hint" style={{ display: 'block' }}>{c.hint}</span>}
            </span>
          </button>
        ))}
      </div>

      <div style={{ display: 'flex', gap: 12, alignItems: 'center', margin: '20px 0 12px', flexWrap: 'wrap' }}>
        <h2 style={{ margin: 0, flex: 1 }}>{t('adm.sec.analytics')}</h2>
        <SegmentedControl value={days} onChange={setDays} ariaLabel={t('adm.dash.range')}
          options={[
            { value: '7', label: t('adm.dash.days7') },
            { value: '30', label: t('adm.dash.days30') },
            { value: '90', label: t('adm.dash.days90') },
          ]} />
        <Button variant="secondary" size="sm" icon="trending"
          onClick={() => navigate(`${base}/analytics`)}>{t('common.view')}</Button>
      </div>
      {analytics ? (
        <div className="grid cols-3" style={{ alignItems: 'start' }}>
          {([
            ['adm.dash.revenueChart', revenue],
            ['adm.dash.signupsChart', signups],
            ['adm.dash.attemptsChart', attempts],
          ] as [MessageKey, Rec][]).map(([labelKey, rec]) => (
            <section key={labelKey} className="card">
              <h3 style={{ marginTop: 0 }}>{t(labelKey)}</h3>
              {seriesOf(rec).length ? (
                <>
                  <LineChart points={seriesOf(rec)} ariaLabel={t(labelKey)} height={130}
                    format={(v) => formatNumber(locale, Math.round(v))} />
                  <Sparkline values={seriesOf(rec).map((p) => p.value)} ariaLabel={t(labelKey)} />
                </>
              ) : <p className="muted">{t('common.empty.title')}</p>}
            </section>
          ))}
        </div>
      ) : analyticsFailed
        ? <div className="alert warning" role="status">{t('adm.unavailable.body')}</div>
        : <Skeleton rows={2} variant="cards" />}

      <div className="grid cols-2" style={{ marginTop: 16, alignItems: 'start' }}>
        {recentBlock('adm.dash.recentOrders', recent.orders, (r) => (
          <span><span className="mono">{str(r.public_code ?? r.id)}</span>{' '}
            <PersonCell rec={r.user} fallback={r.user_id} /> · <MoneyCell value={r.total_amount} /></span>
        ), 'orders')}
        {recentBlock('adm.dash.recentPayments', recent.payments, (r) => (
          <span>{str(r.method)} · <span className="mono">{str(r.transaction_id)}</span>{' '}
            · <MoneyCell value={r.amount} /></span>
        ), 'payments')}
        {recentBlock('adm.dash.recentSupport', recent.support, (r) => (
          <span><PersonCell rec={r.user} fallback={r.user_id} /> · {str(r.subject)}</span>
        ), 'support')}
        {recentBlock('adm.dash.recentAudit', recent.audit, (r) => (
          <span><span className="mono">{str(r.action)}</span>{' '}
            <PersonCell rec={r.user} fallback={r.user_id} /></span>
        ), 'audit')}
      </div>
    </div>
  );
}

// --- Console shell ---------------------------------------------------------------------
export function AdminConsolePage() {
  const { t, me, authLoading, navigate, path } = useApp();
  const pathname = path.split('?')[0];
  const isRootConsole = pathname === '/root' || pathname.startsWith('/root/');
  const base = isRootConsole ? '/root' : '/admin';
  const sectionId = sectionFromPath(pathname);
  const [toasts, pushToast] = useToasts();
  const [stats, setStats] = useState<Rec>({});
  const confirmRef = useRef<((ok: boolean) => void) | null>(null);
  const [confirmState, setConfirmState] = useState<{
    messageKey: MessageKey; titleKey?: MessageKey; confirmKey?: MessageKey;
    danger: boolean; params?: Record<string, string | number>;
  } | null>(null);

  const role = me?.user.role;
  const isRoot = role === 'root';
  const canFn = useCallback(
    (...keys: string[]) => can(me?.permissions, role, ...keys),
    [me?.permissions, role],
  );

  useEffect(() => {
    if (!me || !canFn('view_analytics')) return;
    let live = true;
    api<Rec>('/admin/dashboard')
      .then((d) => { if (live) setStats(unwrapRecord(d, 'stats', 'data')); })
      .catch(() => undefined);
    return () => { live = false; };
  }, [me, canFn]);

  const ctx = useMemo<ConsoleCtx>(() => ({
    variant: isRootConsole ? 'root' : 'admin',
    isRoot,
    can: canFn,
    toast: pushToast,
    confirm: (messageKey, opts) => new Promise<boolean>((resolve) => {
      confirmRef.current = resolve;
      setConfirmState({
        messageKey, titleKey: opts?.titleKey, confirmKey: opts?.confirmKey,
        danger: opts?.danger ?? true, params: opts?.params,
      });
    }),
  }), [isRootConsole, isRoot, canFn, pushToast]);

  const settleConfirm = (ok: boolean) => {
    confirmRef.current?.(ok);
    confirmRef.current = null;
    setConfirmState(null);
  };

  if (authLoading) return <Skeleton rows={5} variant="cards" />;
  if (!me) {
    return (
      <EmptyState icon="lock" titleKey="common.loginRequired" bodyKey="adm.denied.body"
        action={<Button icon="login" onClick={() => navigate('/login')}>{t('adm.goLogin')}</Button>} />
    );
  }
  if (isRootConsole && !isRoot) return <Denied rootOnly />;
  const isStaff = isRoot || role === 'admin' || (me.permissions?.length ?? 0) > 0;
  if (!isStaff) return <Denied />;

  const visible = SECTIONS.filter((s) => {
    if (s.rootOnly) return isRoot;
    if (!s.permissions.length) return true;
    return canFn(...s.permissions);
  });
  const active = SECTIONS.find((s) => s.id === sectionId);
  const groups = [...new Set(visible.map((s) => s.group))];

  return (
    <ConsoleProvider value={ctx}>
      <div data-console={isRootConsole ? 'root' : 'admin'}>
        <PageHeader
          titleKey={isRootConsole ? 'adm.console.root' : 'adm.console.admin'}
          bodyKey={isRootConsole ? 'adm.console.rootBody' : 'adm.console.adminBody'}
          eyebrowKey={active?.labelKey}
          actions={(
            <span className="row-actions">
              <Badge tone={isRootConsole ? 'warning' : 'accent'} icon={isRootConsole ? 'crown' : 'shield'}>
                {isRootConsole ? t('status.root') : t('status.admin')}
              </Badge>
              {isRoot && !isRootConsole && (
                <Button variant="root" size="sm" icon="crown" onClick={() => navigate('/root')}>
                  {t('adm.console.root')}
                </Button>
              )}
              {isRootConsole && (
                <Button variant="admin" size="sm" icon="dashboard" onClick={() => navigate('/admin')}>
                  {t('adm.console.admin')}
                </Button>
              )}
            </span>
          )} />

        <nav aria-label={t(isRootConsole ? 'adm.console.root' : 'adm.console.admin')}
          style={{ display: 'grid', gap: 14, marginBottom: 20 }}>
          {groups.map((group) => (
            <div key={group}>
              <p className="eyebrow" style={{ margin: '0 0 6px' }}>{t(group)}</p>
              <div className="tabs" style={{ margin: 0 }} role="group" aria-label={t(group)}>
                {visible.filter((s) => s.group === group).map((s) => {
                  const badge = s.badgeKey ? Number(stats[s.badgeKey]) || 0 : 0;
                  const isActive = s.id === sectionId;
                  return (
                    <button key={s.id} type="button" aria-current={isActive ? 'page' : undefined}
                      className={`btn small ${isActive ? (isRootConsole ? 'root' : 'admin') : 'secondary'}`}
                      onClick={() => navigate(s.id === 'dashboard' ? base : `${base}/${s.id}`)}>
                      <Icon name={s.icon} size={16} />
                      {t(s.labelKey)}
                      {badge > 0 && (
                        <span className="nav-badge" aria-label={t('adm.pending', { count: badge })}>
                          {formatNumber('en', badge)}
                        </span>
                      )}
                    </button>
                  );
                })}
              </div>
            </div>
          ))}
        </nav>

        <div>
          {!active ? (
            <EmptyState icon="search" titleKey="common.empty.title" bodyKey="adm.denied.body"
              action={(
                <Button icon="dashboard" onClick={() => navigate(base)}>{t('adm.sec.dashboard')}</Button>
              )} />
          ) : active.rootOnly && !isRoot ? <Denied rootOnly />
            : active.permissions.length && !canFn(...active.permissions) ? <Denied />
            : (
              <section aria-label={t(active.labelKey)}>
                <h2 style={{ display: 'flex', gap: 10, alignItems: 'center', marginTop: 0 }}>
                  <span className="icon-tile tone-accent" aria-hidden="true">
                    <Icon name={active.icon} size={20} />
                  </span>
                  {t(active.labelKey)}
                </h2>
                <Suspense fallback={<Skeleton rows={4} />}>{active.render()}</Suspense>
              </section>
            )}
        </div>

        {confirmState && (
          <ConfirmDialog open messageKey={confirmState.messageKey}
            titleKey={confirmState.titleKey} confirmKey={confirmState.confirmKey}
            danger={confirmState.danger}
            onConfirm={() => settleConfirm(true)}
            onCancel={() => settleConfirm(false)} />
        )}
        <ToastStack items={toasts} />
      </div>
    </ConsoleProvider>
  );
}
