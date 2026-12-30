// Console router: deep-linkable /admin/* and /root/* sections (one indigo
// accent; root marked by an amber dot only). Section navigation lives in
// the app shell sidebar (grouped, permission-filtered) — there is no
// in-page tab wall. Executive dashboard below; section components live in
// AdminContent/AdminPeople/AdminMoney/AdminComms/AdminOps; shared kit in
// AdminShared.
import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { can, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { formatNumber } from '../i18n/messages';
import { LineChart } from '../components/charts';
import type { IconName } from '../components/icons';
import {
  Badge, Button, ConfirmDialog, EmptyState, PageHeader, SegmentedControl, Skeleton,
  StatusBadge, ToastStack, useToasts,
} from '../components/ui';
import {
  ConsoleProvider, DateCell, Denied, MoneyCell, NumCell, Panel, PersonCell, StatPanel, Unavailable,
} from './AdminShared';
import type { StatItem } from './AdminShared';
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
const AppearanceSection = lazySection(() => import('./AdminOps'), 'AppearanceSection');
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
    permissions: ['manage_reports'], render: () => <ReportsSection /> },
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
    permissions: ['view_orders'], render: () => <OrdersSection /> },
  { id: 'payments', labelKey: 'adm.sec.payments', icon: 'wallet', group: 'adm.group.money',
    permissions: ['view_orders', 'approve_payments', 'reject_payments'], render: () => <PaymentsSection /> },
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
    permissions: ['manage_support'], render: () => <SupportSection /> },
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
  { id: 'appearance', labelKey: 'adm.sec.appearance', icon: 'type', group: 'adm.group.ops',
    permissions: [], rootOnly: true, render: () => <AppearanceSection /> },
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
  'contact-messages': 'contact', 'danger-zone': 'danger', fonts: 'appearance', snowfall: 'appearance',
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
  const go = (to: string) => () => navigate(`${base}/${to}`);
  const primary: StatItem[] = [
    { labelKey: 'admin.stats.users', value: <NumCell value={stats.users_total} />,
      hint: `${t('adm.dash.students')}: ${formatNumber(locale, Number(stats.students_total) || 0)} · ${t('adm.dash.signups7d')}: ${formatNumber(locale, Number(stats.users_new_7d) || 0)}`,
      onClick: go('users') },
    { labelKey: 'adm.dash.revenue', value: <MoneyCell value={stats.revenue_approved} />,
      onClick: go('payments') },
    { labelKey: 'admin.stats.attempts', value: <NumCell value={stats.attempts_total} />,
      hint: `${t('adm.dash.attemptsToday')}: ${formatNumber(locale, Number(stats.attempts_today) || 0)}`,
      onClick: go('results') },
    { labelKey: 'adm.dash.activeSubs', value: <NumCell value={stats.subscriptions_active} />,
      onClick: go('subscriptions') },
  ];
  const queue: { labelKey: MessageKey; count: unknown; to: string; danger?: boolean }[] = [
    { labelKey: 'adm.dash.pendingOrders', count: stats.orders_pending, to: 'orders' },
    { labelKey: 'admin.stats.pendingPayments', count: stats.payments_pending, to: 'payments' },
    { labelKey: 'admin.stats.supportOpen', count: stats.support_open, to: 'support' },
    { labelKey: 'adm.dash.openReports', count: stats.reports_open, to: 'reports', danger: true },
  ];
  const catalog: { labelKey: MessageKey; count: unknown; to: string }[] = [
    { labelKey: 'admin.stats.questions', count: stats.questions_active, to: 'questions' },
    { labelKey: 'admin.exams', count: stats.exams_active, to: 'exams' },
  ];
  const countRow = (labelKey: MessageKey, count: unknown, to: string, danger = false) => (
    <a key={labelKey} className="ds-list-row" href={`${base}/${to}`}
      onClick={(e) => { e.preventDefault(); navigate(`${base}/${to}`); }}>
      <span className="u-grow">{t(labelKey)}</span>
      {Number(count) > 0
        ? <Badge tone={danger ? 'danger' : 'warning'}>{formatNumber(locale, Number(count))}</Badge>
        : <span className="ds-num u-text-2">{formatNumber(locale, Number(count) || 0)}</span>}
    </a>
  );
  const recentBlock = (titleKey: MessageKey, rows: Rec[] | undefined, render: (r: Rec) => ReactNode, to: string) => (
    <Panel titleKey={titleKey} actions={(
      <Button variant="ghost" size="sm" icon="arrowRight" onClick={go(to)}>{t('common.view')}</Button>
    )}>
      {!rows?.length ? <p className="u-text-2 u-small">{t('common.empty.title')}</p> : (
        <div className="ds-list">
          {rows.map((r, i) => (
            <div key={str(r.id ?? i)} className="ds-list-row">
              <span className="u-grow">{render(r)}</span>
              <StatusBadge value={r.status} />
              <DateCell value={r.created_at ?? r.last_message_at} />
            </div>
          ))}
        </div>
      )}
    </Panel>
  );
  return (
    <div className="u-stack-6">
      <StatPanel items={primary} />

      <Panel titleKey="adm.dash.queue">
        <div className="grid cols-2">
          <div className="ds-list">
            {queue.map((q) => countRow(q.labelKey, q.count, q.to, q.danger))}
          </div>
          <div>
            <p className="u-meta u-mb-4">{t('adm.dash.catalog')}</p>
            <div className="ds-list">
              {catalog.map((c) => countRow(c.labelKey, c.count, c.to))}
            </div>
          </div>
        </div>
      </Panel>

      <div>
        <div className="u-row-between u-mb-4">
          <h2 className="ds-panel-title">{t('adm.sec.analytics')}</h2>
          <span className="u-row">
            <SegmentedControl value={days} onChange={setDays} ariaLabel={t('adm.dash.range')}
              options={[
                { value: '7', label: t('adm.dash.days7') },
                { value: '30', label: t('adm.dash.days30') },
                { value: '90', label: t('adm.dash.days90') },
              ]} />
            <Button variant="secondary" size="sm" icon="trending" onClick={go('analytics')}>
              {t('common.view')}
            </Button>
          </span>
        </div>
        {analytics ? (
          <div className="grid cols-3">
            {([
              ['adm.dash.revenueChart', revenue],
              ['adm.dash.signupsChart', signups],
              ['adm.dash.attemptsChart', attempts],
            ] as [MessageKey, Rec][]).map(([labelKey, rec]) => (
              <Panel key={labelKey} titleKey={labelKey}>
                {seriesOf(rec).length ? (
                  <LineChart points={seriesOf(rec)} ariaLabel={t(labelKey)} height={130}
                    format={(v) => formatNumber(locale, Math.round(v))} />
                ) : <p className="u-text-2 u-small">{t('common.empty.title')}</p>}
              </Panel>
            ))}
          </div>
        ) : analyticsFailed
          ? <div className="alert warn" role="status">{t('adm.unavailable.body')}</div>
          : <Skeleton rows={2} variant="cards" />}
      </div>

      <div className="grid cols-2">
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

  const active = SECTIONS.find((sec) => sec.id === sectionId);

  return (
    <ConsoleProvider value={ctx}>
      <div data-console={isRootConsole ? 'root' : 'admin'}>
        <PageHeader
          titleKey={active?.labelKey ?? (isRootConsole ? 'adm.console.root' : 'adm.console.admin')}
          bodyKey={isRootConsole ? 'adm.console.rootBody' : 'adm.console.adminBody'}
          eyebrowKey={isRootConsole ? 'adm.console.root' : 'adm.console.admin'}
          actions={(
            <span className="u-row">
              {isRootConsole && <span className="root-dot" aria-hidden="true" />}
              <Badge tone={isRootConsole ? 'neutral' : 'accent'} icon={isRootConsole ? 'crown' : 'shield'}>
                {isRootConsole ? t('status.root') : t('status.admin')}
              </Badge>
              {isRoot && !isRootConsole && (
                <Button variant="secondary" size="sm" icon="crown" onClick={() => navigate('/root')}>
                  {t('adm.console.root')}
                </Button>
              )}
              {isRootConsole && (
                <Button variant="secondary" size="sm" icon="dashboard" onClick={() => navigate('/admin')}>
                  {t('adm.console.admin')}
                </Button>
              )}
            </span>
          )} />

        {!active ? (
          <EmptyState icon="search" titleKey="common.empty.title" bodyKey="adm.denied.body"
            action={(
              <Button icon="dashboard" onClick={() => navigate(base)}>{t('adm.sec.dashboard')}</Button>
            )} />
        ) : active.rootOnly && !isRoot ? <Denied rootOnly />
          : active.permissions.length && !canFn(...active.permissions) ? <Denied />
          : (
            <section aria-label={t(active.labelKey)}>
              <Suspense fallback={<Skeleton rows={4} />}>{active.render()}</Suspense>
            </section>
          )}

        {confirmState && (
          <ConfirmDialog open messageKey={confirmState.messageKey}
            titleKey={confirmState.titleKey} confirmKey={confirmState.confirmKey}
            danger={confirmState.danger} params={confirmState.params}
            onConfirm={() => settleConfirm(true)}
            onCancel={() => settleConfirm(false)} />
        )}
        <ToastStack items={toasts} />
      </div>
    </ConsoleProvider>
  );
}
