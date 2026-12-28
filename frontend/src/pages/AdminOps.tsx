// Slice C operations/governance sections: security center, maintenance,
// backups, health/cache/failed-jobs, feature flags, site settings/branding,
// landing content CMS, policies + acceptances, audit logs, deep analytics,
// danger zone.
import { useEffect, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api, apiBase, ApiError } from '../lib/api';
import { localized, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { formatNumber } from '../i18n/messages';
import { BarChart, LineChart } from '../components/charts';
import { Icon } from '../components/icons';
import {
  Badge, Button, EmptyState, Field, Modal, SegmentedControl, Skeleton, StatCard, StatusBadge, Switch,
} from '../components/ui';
import {
  BoolBadge, DateCell, DetailModal, FormModal, MoneyCell, NumCell, PersonCell, TableSection,
  Unavailable, isUnavailable, prettyJson, statusOptions, useAction, useConsole, useCrud,
} from './AdminShared';
import type { FieldDef } from './AdminShared';

// --- Security center ------------------------------------------------------------------
function SecurityOverview() {
  const { t } = useApp();
  const [data, setData] = useState<Rec | null>(null);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null);
    api<Rec>('/admin/security/overview')
      .then((d) => setData(unwrapRecord(d, 'security', 'data')))
      .catch((e: unknown) => setError(e));
  };
  useEffect(load, []);
  if (error) return <Unavailable error={error} onRetry={load} />;
  if (!data) return <Skeleton rows={3} variant="cards" />;
  const cards: { icon: 'shieldAlert' | 'activity' | 'ban' | 'lock' | 'users'; labelKey: MessageKey; value: unknown; tone?: 'danger' | 'warning' | 'accent' }[] = [
    { icon: 'shieldAlert', labelKey: 'adm.sec2.failures7d', value: data.login_failures_7d, tone: 'danger' },
    { icon: 'activity', labelKey: 'adm.sec2.events7d', value: data.security_events_7d },
    { icon: 'shieldAlert', labelKey: 'adm.sec2.critical7d', value: data.critical_events_7d, tone: 'danger' },
    { icon: 'ban', labelKey: 'adm.sec2.ipActive', value: data.ip_restrictions_active, tone: 'warning' },
    { icon: 'lock', labelKey: 'adm.sec2.hijackOpen', value: data.hijack_reports_open, tone: 'warning' },
    { icon: 'users', labelKey: 'adm.sec2.activeSessions', value: data.active_sessions },
    { icon: 'ban', labelKey: 'adm.sec2.restrictedUsers', value: data.restricted_users },
    { icon: 'activity', labelKey: 'adm.sec2.loginAttempts', value: data.login_attempts_7d },
  ];
  const recent = Array.isArray(data.recent_events) ? data.recent_events as Rec[] : [];
  return (
    <div>
      <div className="grid cols-4">
        {cards.map((c) => (
          <StatCard key={c.labelKey} icon={c.icon} labelKey={c.labelKey} tone={c.tone}
            value={<NumCell value={c.value} />} />
        ))}
      </div>
      {recent.length > 0 && (
        <section className="card" style={{ marginTop: 16 }}>
          <h3 style={{ marginTop: 0 }}>{t('adm.sec2.events')}</h3>
          <div className="row-list">
            {recent.map((e) => (
              <div key={str(e.id)} style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
                <Badge tone={e.severity === 'critical' ? 'danger' : e.severity === 'warning' ? 'warning' : 'neutral'}>
                  {str(e.severity)}
                </Badge>
                <span className="mono">{str(e.type)}</span>
                <span className="muted">{str(e.ip_address)}</span>
                <span style={{ flex: 1 }} />
                <DateCell value={e.created_at} />
              </div>
            ))}
          </div>
        </section>
      )}
    </div>
  );
}

function IpRules() {
  const { t } = useApp();
  const { variant } = useConsole();
  const crud = useCrud('security/ip-restrictions');
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'type', labelKey: 'adm.type', kind: 'select', required: true, options: [
      { value: 'block', labelKey: 'adm.sec2.block' }, { value: 'allow', labelKey: 'adm.sec2.allow' }] },
    { name: 'ip_or_cidr', labelKey: 'adm.sec2.ipOrCidr', required: true },
    { name: 'reason', labelKey: 'adm.reason' },
    { name: 'expires_at', labelKey: 'common.expiresAt', kind: 'datetime' },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const ok = editing ? await crud.update(editing.id, payload) : await crud.create(payload);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  return (
    <div>
      <TableSection endpoint="/admin/security/ip-restrictions" searchParam={null}
        emptyIcon="ban" reloadKey={reloadKey}
        toolbar={<Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>}
        columns={[
          { key: 'type', labelKey: 'adm.type', render: (r) => (
            <Badge tone={r.type === 'block' ? 'danger' : 'success'}>
              {r.type === 'block' ? t('adm.sec2.block') : t('adm.sec2.allow')}
            </Badge>) },
          { key: 'ip_or_cidr', labelKey: 'adm.sec2.ipOrCidr',
            render: (r) => <span className="mono">{str(r.ip_or_cidr)}</span> },
          { key: 'reason', labelKey: 'adm.reason' },
          { key: 'expires_at', labelKey: 'common.expiresAt', render: (r) => <DateCell value={r.expires_at} /> },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={r.is_active} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/security/ip-restrictions/${str(r.id)}`, { method: 'PUT', body: { is_active: true } });
          } },
          { labelKey: 'adm.bulkDeactivate', icon: 'ban', run: async (rows) => {
            for (const r of rows) await api(`/admin/security/ip-restrictions/${str(r.id)}`, { method: 'PUT', body: { is_active: false } });
          } },
          { labelKey: 'adm.bulkDelete', icon: 'trash', danger: true, run: async (rows) => {
            for (const r of rows) await api(`/admin/security/ip-restrictions/${str(r.id)}`, { method: 'DELETE' });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ type: 'block', is_active: true }}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
    </div>
  );
}

function HijackReports() {
  const { t } = useApp();
  const { run } = useAction();
  const [detail, setDetail] = useState<Rec | null>(null);
  const act = async (row: Rec, action: string, reload: () => void) => {
    if (await run(() => api(`/admin/security/hijack-reports/${str(row.id)}/resolve`,
      { method: 'POST', body: { action } }), 'common.doneOk')) reload();
  };
  return (
    <div>
      <TableSection endpoint="/admin/security/hijack-reports" searchParam={null} emptyIcon="shieldAlert"
        filters={[{ param: 'status', labelKey: 'common.status',
          options: statusOptions(['open', 'reviewing', 'resolved', 'dismissed']) }]}
        columns={[
          { key: 'reporter', labelKey: 'adm.sec2.reporter',
            render: (r) => <PersonCell rec={r.reporter} fallback={r.email} /> },
          { key: 'reported_user', labelKey: 'adm.sec2.reportedUser',
            render: (r) => <PersonCell rec={r.reported_user} fallback={r.reported_user_id} /> },
          { key: 'description', labelKey: 'adm.description', render: (r) => str(r.description).slice(0, 100) },
          { key: 'ip_address', labelKey: 'adm.ip' },
          { key: 'status', labelKey: 'common.status' },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => setDetail(row)}>{t('common.view')}</Button>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => void act(row, 'reviewing', reload)}>
              {t('adm.sec2.markReviewing')}
            </Button>
            <Button variant="secondary" size="sm" icon="check" onClick={() => void act(row, 'resolve', reload)}>
              {t('adm.sec2.resolveHijack')}
            </Button>
            <Button variant="secondary" size="sm" icon="x" onClick={() => void act(row, 'dismiss', reload)}>
              {t('adm.sec2.dismissHijack')}
            </Button>
            <Button variant="danger" size="sm" icon="ban" onClick={() => void act(row, 'block', reload)}>
              {t('adm.sec2.blockAccount')}
            </Button>
          </>
        )} />
      <DetailModal open={!!detail} titleKey="adm.sec2.hijack" onClose={() => setDetail(null)}
        rows={detail ? [
          ['adm.sec2.reporter', <PersonCell rec={detail.reporter} fallback={detail.email} />],
          ['adm.sec2.reportedUser', <PersonCell rec={detail.reported_user} fallback={detail.reported_user_id} />],
          ['adm.description', <span style={{ whiteSpace: 'pre-wrap' }}>{str(detail.description)}</span>],
          ['adm.ip', str(detail.ip_address)],
          ['common.status', <StatusBadge value={detail.status} />],
          ['adm.note', str(detail.resolution_note)],
          ['common.createdAt', <DateCell value={detail.created_at} />],
        ] : []} />
    </div>
  );
}

function SecuritySessions() {
  const { t } = useApp();
  const { isRoot, confirm } = useConsole();
  const { run } = useAction();
  const [reloadKey, setReloadKey] = useState(0);
  const revoke = async (row: Rec, reload: () => void) => {
    if (!(await confirm('common.confirmAction'))) return;
    if (await run(() => api(`/admin/security/sessions/${str(row.fingerprint)}`,
      { method: 'DELETE' }), 'common.doneOk')) reload();
  };
  const revokeAll = async () => {
    if (!(await confirm('adm.sec2.revokeAllHint'))) return;
    if (await run(() => api('/admin/security/sessions/revoke-all',
      { method: 'POST', body: { confirm: true } }), 'common.doneOk')) {
      setReloadKey((v) => v + 1);
    }
  };
  return (
    <div>
      {isRoot && (
        <div className="alert warn" role="alert" style={{ alignItems: 'center' }}>
          <Icon name="alert" size={18} />
          <span style={{ flex: 1 }}>{t('adm.sec2.revokeAllHint')}</span>
          <Button variant="danger" size="sm" icon="logout" onClick={() => void revokeAll()}>
            {t('adm.sec2.revokeAllSessions')}
          </Button>
        </div>
      )}
      <TableSection endpoint="/admin/security/sessions" searchParam="q" emptyIcon="users" reloadKey={reloadKey}
        columns={[
          { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'ip_address', labelKey: 'adm.ip' },
          { key: 'user_agent', labelKey: 'adm.userAgent', render: (r) => str(r.user_agent).slice(0, 70) },
          { key: 'fingerprint', labelKey: 'adm.sec2.fingerprint',
            render: (r) => <span className="mono">{str(r.fingerprint).slice(0, 12)}…</span> },
          { key: 'last_activity', labelKey: 'adm.lastActivity', render: (r) => <DateCell value={r.last_activity} /> },
        ]}
        rowActions={(row, reload) => (
          <Button variant="danger" size="sm" icon="logout" onClick={() => void revoke(row, reload)}>
            {t('adm.sec2.revokeSession')}
          </Button>
        )} />
    </div>
  );
}

export function SecuritySection() {
  const { t } = useApp();
  const [tab, setTab] = useState<'overview' | 'events' | 'logins' | 'ip' | 'hijack' | 'sessions' | 'client'>('overview');
  return (
    <div>
      <SegmentedControl value={tab} onChange={setTab} ariaLabel={t('adm.sec.security')}
        options={[
          { value: 'overview', label: t('adm.sec2.overview'), icon: 'shield' },
          { value: 'events', label: t('adm.sec2.events'), icon: 'activity' },
          { value: 'logins', label: t('adm.sec2.loginAttempts'), icon: 'login' },
          { value: 'ip', label: t('adm.sec2.ipRules'), icon: 'ban' },
          { value: 'hijack', label: t('adm.sec2.hijack'), icon: 'shieldAlert' },
          { value: 'sessions', label: t('adm.sec2.sessions'), icon: 'users' },
          { value: 'client', label: t('adm.sec2.clientErrors'), icon: 'alert' },
        ]} />
      <div style={{ marginTop: 16 }}>
        {tab === 'overview' && <SecurityOverview />}
        {tab === 'events' && (
          <TableSection endpoint="/admin/security/events" searchParam={null} emptyIcon="activity" dateRange
            filters={[{ param: 'severity', labelKey: 'adm.severity',
              options: statusOptions(['info', 'warning', 'critical']) }]}
            columns={[
              { key: 'type', labelKey: 'adm.eventType', render: (r) => <span className="mono">{str(r.type)}</span> },
              { key: 'severity', labelKey: 'adm.severity', render: (r) => (
                <Badge tone={r.severity === 'critical' ? 'danger' : r.severity === 'warning' ? 'warning' : 'neutral'}>
                  {str(r.severity)}
                </Badge>) },
              { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
              { key: 'ip_address', labelKey: 'adm.ip' },
              { key: 'meta', labelKey: 'adm.audit.meta', render: (r) => prettyJson(r.meta).slice(0, 90) },
              { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
            ]} />
        )}
        {tab === 'logins' && (
          <TableSection endpoint="/admin/security/login-attempts" searchParam={null} emptyIcon="login" dateRange
            filters={[{ param: 'success', labelKey: 'adm.success', options: [
              { value: '1', labelKey: 'adm.success' }, { value: '0', labelKey: 'adm.failed' }] }]}
            columns={[
              { key: 'email', labelKey: 'common.email' },
              { key: 'success', labelKey: 'adm.success', render: (r) => r.success
                ? <Badge tone="success">{t('adm.success')}</Badge>
                : <Badge tone="danger">{t('adm.failed')}</Badge> },
              { key: 'reason', labelKey: 'adm.reason' },
              { key: 'ip_address', labelKey: 'adm.ip' },
              { key: 'user_agent', labelKey: 'adm.userAgent', render: (r) => str(r.user_agent).slice(0, 60) },
              { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
            ]} />
        )}
        {tab === 'ip' && <IpRules />}
        {tab === 'hijack' && <HijackReports />}
        {tab === 'sessions' && <SecuritySessions />}
        {tab === 'client' && (
          <TableSection endpoint="/admin/security/client-errors" searchParam="q" emptyIcon="alert" dateRange
            columns={[
              { key: 'message', labelKey: 'adm.description', render: (r) => str(r.message ?? r.error).slice(0, 120) },
              { key: 'url', labelKey: 'adm.key', render: (r) => str(r.url ?? r.path).slice(0, 80) },
              { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
              { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
            ]} />
        )}
      </div>
    </div>
  );
}

// --- Maintenance -------------------------------------------------------------------------
export function MaintenanceSection() {
  const { t } = useApp();
  const { variant, toast } = useConsole();
  const { run, busy } = useAction();
  const [form, setForm] = useState<Record<string, string>>(
    { message_bn: '', message_en: '', starts_at: '', ends_at: '' });
  const [enabled, setEnabled] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null); setLoading(true);
    api<Rec>('/admin/maintenance')
      .then((d) => {
        const m = unwrapRecord(d, 'maintenance', 'data');
        setEnabled(m.enabled === true || m.enabled === 1);
        setForm({
          message_bn: str(m.message_bn), message_en: str(m.message_en),
          starts_at: str(m.starts_at).slice(0, 16), ends_at: str(m.ends_at).slice(0, 16),
        });
      })
      .catch((e: unknown) => setError(e))
      .finally(() => setLoading(false));
  };
  useEffect(load, []);
  const save = async () => {
    const ok = await run(() => api('/admin/maintenance', {
      method: 'PUT',
      body: {
        enabled,
        message_bn: form.message_bn || null, message_en: form.message_en || null,
        starts_at: form.starts_at ? new Date(form.starts_at).toISOString() : null,
        ends_at: form.ends_at ? new Date(form.ends_at).toISOString() : null,
      },
    }), 'common.savedOk');
    if (ok) toast(enabled ? t('adm.maint.on') : t('adm.maint.off'), enabled ? 'warning' : 'success');
  };
  if (error) return <Unavailable error={error} onRetry={load} />;
  if (loading) return <Skeleton rows={3} />;
  return (
    <section className="card" style={{ maxWidth: 720 }}>
      <div className={`alert ${enabled ? 'warn' : 'ok'}`} role="status">
        <Icon name="wrench" size={18} />{enabled ? t('adm.maint.on') : t('adm.maint.off')}
      </div>
      <p className="muted">{t('adm.maint.hint')}</p>
      <div style={{ display: 'flex', gap: 12, alignItems: 'center', margin: '14px 0' }}>
        <Switch checked={enabled} onChange={setEnabled} label={t('adm.maint.toggle')} />
        <strong>{t('adm.maint.toggle')}</strong>
      </div>
      <Field labelKey="adm.maint.messageBn">
        <textarea value={form.message_bn} rows={3}
          onChange={(e) => setForm((c) => ({ ...c, message_bn: e.target.value }))} />
      </Field>
      <Field labelKey="adm.maint.messageEn">
        <textarea value={form.message_en} rows={3}
          onChange={(e) => setForm((c) => ({ ...c, message_en: e.target.value }))} />
      </Field>
      <div className="grid cols-2" style={{ gap: 12 }}>
        <Field labelKey="common.startsAt">
          <input type="datetime-local" value={form.starts_at}
            onChange={(e) => setForm((c) => ({ ...c, starts_at: e.target.value }))} />
        </Field>
        <Field labelKey="common.endsAt">
          <input type="datetime-local" value={form.ends_at}
            onChange={(e) => setForm((c) => ({ ...c, ends_at: e.target.value }))} />
        </Field>
      </div>
      <Button variant={variant} icon="check" loading={busy} onClick={() => void save()}>
        {t('common.save')}
      </Button>
    </section>
  );
}

// --- Backups --------------------------------------------------------------------------------
export function BackupsSection() {
  const { t, locale } = useApp();
  const { variant, toast } = useConsole();
  const { run, busy } = useAction();
  const [reloadKey, setReloadKey] = useState(0);
  const [retention, setRetention] = useState(0);
  const create = async () => {
    if (await run(() => api('/admin/backups', { method: 'POST', body: {} }), 'common.doneOk')) {
      setReloadKey((v) => v + 1);
    }
  };
  const download = async (row: Rec) => {
    try {
      const res = await fetch(`${apiBase}/admin/backups/${str(row.id)}/download`,
        { credentials: 'include', headers: { Accept: 'application/json' } });
      const type = res.headers.get('content-type') ?? '';
      if (res.ok && type.includes('application/json')) {
        const data = await res.json() as Rec;
        if (data.download_url) { window.open(str(data.download_url), '_blank', 'noopener'); return; }
      }
      if (res.ok) {
        const url = URL.createObjectURL(await res.blob());
        const a = document.createElement('a');
        a.href = url; a.download = str(row.filename) || 'backup.sql'; a.click();
        URL.revokeObjectURL(url);
        toast(t('adm.exportOk'));
        return;
      }
      toast(t('common.error.body'), 'danger');
    } catch { toast(t('common.error.body'), 'danger'); }
  };
  const fmtSize = (v: unknown) => {
    const n = Number(v) || 0;
    if (!n) return '—';
    const units = ['B', 'KB', 'MB', 'GB'];
    let i = 0; let size = n;
    while (size >= 1024 && i < units.length - 1) { size /= 1024; i += 1; }
    return `${formatNumber(locale, Math.round(size * 10) / 10)} ${units[i]}`;
  };
  return (
    <div>
      <p className="muted">{t('adm.backup.hint')}
        {retention ? <> · {t('adm.retention', { count: retention })}</> : null}</p>
      <TableSection endpoint="/admin/backups" searchParam={null} emptyIcon="archive" reloadKey={reloadKey}
        onData={(_items, raw) => setRetention(Number(raw.retention_count) || 0)}
        toolbar={(
          <Button variant={variant} size="sm" icon="database" loading={busy} onClick={() => void create()}>
            {t('adm.createBackup')}
          </Button>
        )}
        columns={[
          { key: 'filename', labelKey: 'adm.filename', render: (r) => <span className="mono">{str(r.filename)}</span> },
          { key: 'status', labelKey: 'common.status' },
          { key: 'size_bytes', labelKey: 'adm.size', render: (r) => <span className="num">{fmtSize(r.size_bytes)}</span> },
          { key: 'storage', labelKey: 'adm.storage' },
          { key: 'checksum', labelKey: 'adm.checksum',
            render: (r) => <span className="mono">{str(r.checksum).slice(0, 12)}</span> },
          { key: 'note', labelKey: 'adm.note', render: (r) => str(r.note).slice(0, 80) },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        rowActions={(row) => row.status === 'completed' ? (
          <Button variant="secondary" size="sm" icon="download" onClick={() => void download(row)}>
            {t('adm.download')}
          </Button>
        ) : null} />
      {/* Decision: restore is CLI-only (see docs/DEPLOY_CPANEL.md restore
          runbook) — a web restore endpoint would be a database-wipe button
          behind a single admin session. */}
      <section className="card" style={{ marginTop: 16 }}>
        <h3 style={{ marginTop: 0 }}>{t('adm.backup.restoreTitle')}</h3>
        <p className="muted" style={{ marginBottom: 0 }}>{t('adm.backup.restoreBody')}</p>
      </section>
    </div>
  );
}

// --- Health / cache / failed jobs --------------------------------------------------------------
export function OpsSection() {
  const { t } = useApp();
  const { variant } = useConsole();
  const { run, busy } = useAction();
  const [health, setHealth] = useState<Rec | null>(null);
  const [healthError, setHealthError] = useState<unknown>(null);
  const [cache, setCache] = useState<Rec | null>(null);
  const [scope, setScope] = useState('all');
  const [reloadKey] = useState(0);
  const [pendingJobs, setPendingJobs] = useState(0);
  const load = () => {
    setHealthError(null);
    api<Rec>('/admin/ops/health').then(setHealth).catch((e: unknown) => setHealthError(e));
    api<Rec>('/admin/ops/cache')
      .then((d) => setCache(unwrapRecord(d, 'cache', 'data'))).catch(() => setCache(null));
  };
  useEffect(load, []);
  const checks = (health?.checks ?? {}) as Record<string, Rec>;
  const integrations = (health?.integrations ?? {}) as Rec;
  const versions = (health?.versions ?? {}) as Rec;
  return (
    <div>
      <div className="grid cols-2" style={{ alignItems: 'start' }}>
        <section className="card">
          <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
            <h3 style={{ margin: 0, flex: 1 }}>{t('adm.ops.health')}</h3>
            {health && <StatusBadge value={health.status} />}
            <Button variant="secondary" size="sm" icon="refresh" onClick={load}>{t('adm.refresh')}</Button>
          </div>
          {healthError ? <Unavailable error={healthError} onRetry={load} />
            : !health ? <Skeleton rows={3} />
            : (
              <>
                <div className="table-wrap" style={{ marginTop: 12 }}><table className="table">
                  <thead><tr>
                    <th scope="col">{t('adm.ops.check')}</th>
                    <th scope="col">{t('common.status')}</th>
                    <th scope="col">{t('adm.ops.latency')}</th>
                    <th scope="col">{t('common.details')}</th>
                  </tr></thead>
                  <tbody>
                    {Object.entries(checks).map(([name, check]) => (
                      <tr key={name}>
                        <td className="mono">{name}</td>
                        <td><Badge tone={check.status === 'ok' ? 'success' : 'danger'}>{str(check.status)}</Badge></td>
                        <td className="num">{str(check.latency_ms)}</td>
                        <td>{str(check.detail)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table></div>
                <h4>{t('adm.ops.integrations')}</h4>
                <div className="row-actions">
                  {Object.entries(integrations).map(([name, value]) => (
                    <Badge key={name} tone={value ? 'success' : 'neutral'}>
                      {name}: {value === true ? t('adm.ops.configured')
                        : value === false ? t('adm.ops.notConfigured') : str(value)}
                    </Badge>
                  ))}
                </div>
                <p className="muted">
                  PHP {str(versions.php)} · Laravel {str(versions.laravel)} ·{' '}
                  {t('adm.ops.cacheVersion')}: {str(versions.cache_version)} ·{' '}
                  {t('adm.ops.schedulerLastRun')}: {str(health.scheduler_last_run_at) || '—'}
                </p>
                <Button variant="secondary" size="sm" icon="copy"
                  onClick={() => void navigator.clipboard?.writeText(prettyJson(health))}>
                  {t('adm.copy')}
                </Button>
              </>
            )}
        </section>

        <section className="card">
          <h3 style={{ marginTop: 0 }}>{t('adm.ops.cache')}</h3>
          {cache ? (
            <p className="muted">
              {t('adm.ops.cacheDriver')}: <span className="mono">{str(cache.driver)}</span> ·{' '}
              {t('adm.ops.cacheVersion')}: {str(cache.version)}
            </p>
          ) : <Skeleton rows={1} />}
          <Field labelKey="adm.scope">
            <select value={scope} onChange={(e) => setScope(e.target.value)}>
              {['all', 'settings', 'catalog', 'flags'].map((s) => (
                <option key={s} value={s}>{s === 'all' ? t('common.all') : s}</option>
              ))}
            </select>
          </Field>
          <Button variant={variant} icon="refresh" loading={busy}
            onClick={() => void (async () => {
              if (await run(() => api('/admin/ops/cache/clear',
                { method: 'POST', body: { scope } }), 'common.doneOk')) load();
            })()}>
            {t('adm.clearCache')}
          </Button>
        </section>
      </div>

      <section style={{ marginTop: 20 }}>
        <h3>{t('adm.ops.failedJobs')} · {t('adm.ops.pendingJobs', { count: pendingJobs })}</h3>
        <TableSection endpoint="/admin/ops/failed-jobs" searchParam={null} emptyIcon="alert"
          reloadKey={reloadKey}
          onData={(_items, raw) => setPendingJobs(Number(raw.pending_jobs) || 0)}
          columns={[
            { key: 'uuid', labelKey: 'adm.key', render: (r) => <span className="mono">{str(r.uuid).slice(0, 18)}…</span> },
            { key: 'connection', labelKey: 'adm.email.queue' },
            { key: 'queue', labelKey: 'adm.group' },
            { key: 'failed_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.failed_at} /> },
          ]}
          rowActions={(row, reload) => (
            <>
              <Button variant="secondary" size="sm" icon="refresh"
                onClick={() => void (async () => {
                  if (await run(() => api(`/admin/ops/failed-jobs/${str(row.id ?? row.uuid)}/retry`,
                    { method: 'POST', body: {} }), 'common.doneOk')) reload();
                })()}>{t('adm.ops.retryJob')}</Button>
              <Button variant="danger" size="sm" icon="trash"
                onClick={() => void (async () => {
                  if (await run(() => api(`/admin/ops/failed-jobs/${str(row.id ?? row.uuid)}`,
                    { method: 'DELETE' }), 'common.deletedOk')) reload();
                })()}>{t('adm.ops.forgetJob')}</Button>
            </>
          )} />
      </section>
    </div>
  );
}

// --- Feature flags --------------------------------------------------------------------------------
export function FlagsSection() {
  const { t, locale } = useApp();
  const { variant } = useConsole();
  const crud = useCrud('feature-flags');
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'key', labelKey: 'adm.key', required: true },
    { name: 'name_bn', labelKey: 'common.nameBn' },
    { name: 'name_en', labelKey: 'common.nameEn', required: true },
    { name: 'description', labelKey: 'adm.description', kind: 'textarea' },
    { name: 'is_enabled', labelKey: 'adm.enabled', kind: 'switch' },
    { name: 'is_public', labelKey: 'adm.isPublic', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const ok = editing ? await crud.update(editing.id, payload) : await crud.create(payload);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  const toggle = async (row: Rec, on: boolean, reload: () => void) => {
    if (await crud.update(row.id, { is_enabled: on })) reload();
  };
  return (
    <div>
      <p className="muted">{t('adm.flag.hint')}</p>
      <TableSection endpoint="/admin/feature-flags" searchParam={null} emptyIcon="flag" reloadKey={reloadKey}
        toolbar={<Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>}
        columns={[
          { key: 'key', labelKey: 'adm.key', render: (r) => <span className="mono">{str(r.key)}</span> },
          { key: 'name', labelKey: 'common.name', render: (r) => (
            <span><strong>{localized(r, 'name', locale)}</strong>
              <span className="muted" style={{ display: 'block', fontSize: '.88em' }}>{str(r.description)}</span></span>) },
          { key: 'is_public', labelKey: 'adm.isPublic', render: (r) => <BoolBadge value={r.is_public} /> },
          { key: 'is_enabled', labelKey: 'adm.enabled', render: (r) => (
            <span style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
              <Switch checked={r.is_enabled === true || r.is_enabled === 1}
                label={t('adm.enabled')}
                onChange={(on) => void toggle(r, on, () => setReloadKey((v) => v + 1))} />
              {r.is_enabled ? t('adm.enabled') : t('adm.disabled')}
            </span>) },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_enabled: false, is_public: true }}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
    </div>
  );
}

// --- Site settings / branding ------------------------------------------------------------------------
export function SiteSettingsSection() {
  const { t, locale } = useApp();
  const { variant, toast } = useConsole();
  const { run, busy } = useAction();
  const [rows, setRows] = useState<Rec[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [values, setValues] = useState<Record<string, string | boolean>>({});
  const load = () => {
    setError(null);
    api<unknown>('/admin/site-settings')
      .then((d) => {
        const items = unwrapList(d).items;
        setRows(items);
        const next: Record<string, string | boolean> = {};
        for (const r of items) {
          next[str(r.key)] = r.type === 'bool'
            ? r.value === true || r.value === 1
            : r.type === 'array' || (r.value && typeof r.value === 'object')
              ? JSON.stringify(r.value ?? [], null, 2)
              : str(r.value);
        }
        setValues(next);
      })
      .catch((e: unknown) => setError(e));
  };
  useEffect(load, []);
  const saveGroup = async (groupRows: Rec[]) => {
    const settings: Rec = {};
    for (const r of groupRows) {
      const key = str(r.key);
      const v = values[key];
      if (r.type === 'bool') settings[key] = v === true;
      else if (r.type === 'int') settings[key] = Number(v) || 0;
      else if (r.type === 'array') {
        try { settings[key] = JSON.parse(str(v) || '[]'); }
        catch { toast(t('adm.site.invalidJson'), 'danger'); return; }
      } else settings[key] = v === '' ? null : v;
    }
    if (await run(() => api('/admin/site-settings',
      { method: 'PUT', body: { settings } }), 'common.savedOk')) load();
  };
  if (error) return <Unavailable error={error} onRetry={load} />;
  if (!rows) return <Skeleton rows={4} variant="table" />;
  const groups = [...new Set(rows.map((r) => str(r.group) || str(r.key).split('.')[0]))];
  return (
    <div>
      <p className="muted">{t('adm.site.hint')}</p>
      {groups.map((group) => {
        const groupRows = rows.filter((r) => (str(r.group) || str(r.key).split('.')[0]) === group);
        return (
          <section key={group} className="card" style={{ marginBottom: 16 }}>
            <h3 style={{ marginTop: 0, textTransform: 'capitalize' }}>{group}</h3>
            <div className="grid cols-2" style={{ gap: 12 }}>
              {groupRows.map((r) => {
                const key = str(r.key);
                const label = locale === 'bn' ? str(r.label_bn) || key : str(r.label_en) || key;
                if (r.type === 'bool') {
                  return (
                    <div key={key} className="field" style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
                      <Switch checked={values[key] === true} label={label}
                        onChange={(on) => setValues((c) => ({ ...c, [key]: on }))} />
                      <span>{label} <span className="muted mono" style={{ fontSize: '.82em' }}>{key}</span></span>
                    </div>
                  );
                }
                return (
                  <label key={key} className="field">
                    <span>{label} <span className="muted mono" style={{ fontSize: '.82em' }}>{key}</span>{' '}
                      <Badge tone={r.is_public ? 'success' : 'neutral'}>
                        {r.is_public ? t('adm.site.public') : t('adm.site.private')}
                      </Badge>
                    </span>
                    {r.type === 'text' || r.type === 'array' ? (
                      <textarea value={str(values[key])} rows={r.type === 'array' ? 5 : 3}
                        className={r.type === 'array' ? 'mono' : undefined}
                        placeholder={r.type === 'array' ? t('adm.site.jsonHint') : undefined}
                        onChange={(e) => setValues((c) => ({ ...c, [key]: e.target.value }))} />
                    ) : (
                      <input
                        type={r.type === 'color' ? 'color' : r.type === 'email' ? 'email'
                          : r.type === 'int' ? 'number' : r.type === 'datetime' ? 'datetime-local' : 'text'}
                        value={str(values[key])}
                        onChange={(e) => setValues((c) => ({ ...c, [key]: e.target.value }))} />
                    )}
                  </label>
                );
              })}
            </div>
            <Button variant={variant} icon="check" loading={busy}
              onClick={() => void saveGroup(groupRows)}>{t('common.save')}</Button>
          </section>
        );
      })}
    </div>
  );
}

// --- Landing content CMS --------------------------------------------------------------------------------
export function ContentSection() {
  const { t, locale } = useApp();
  const { variant } = useConsole();
  const crud = useCrud('content-blocks');
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'key', labelKey: 'adm.key', required: true },
    { name: 'section', labelKey: 'adm.content.section' },
    { name: 'title_bn', labelKey: 'common.titleBn' },
    { name: 'title_en', labelKey: 'common.titleEn' },
    { name: 'body_bn', labelKey: 'common.bodyBn', kind: 'textarea' },
    { name: 'body_en', labelKey: 'common.bodyEn', kind: 'textarea' },
    { name: 'sort_order', labelKey: 'common.sortOrder', kind: 'number' },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const ok = editing ? await crud.update(editing.id, payload) : await crud.create(payload);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  return (
    <div>
      <p className="muted">{t('adm.content.hint')}</p>
      <TableSection endpoint="/admin/content-blocks" searchParam="q" emptyIcon="grid" reloadKey={reloadKey}
        toolbar={<Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>}
        columns={[
          { key: 'key', labelKey: 'adm.key', render: (r) => <span className="mono">{str(r.key)}</span> },
          { key: 'section', labelKey: 'adm.content.section' },
          { key: 'title', labelKey: 'common.titleEn', render: (r) => (
            <span><strong>{localized(r, 'title', locale)}</strong>
              <span className="muted" style={{ display: 'block', fontSize: '.88em' }}>
                {localized(r, 'body', locale).slice(0, 110)}
              </span></span>) },
          { key: 'sort_order', labelKey: 'common.sortOrder', render: (r) => <NumCell value={r.sort_order} /> },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={r.is_active} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/content-blocks/${str(r.id)}`, { method: 'PUT', body: { is_active: true } });
          } },
          { labelKey: 'adm.bulkDeactivate', icon: 'ban', run: async (rows) => {
            for (const r of rows) await api(`/admin/content-blocks/${str(r.id)}`, { method: 'PUT', body: { is_active: false } });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_active: true, section: 'landing' }}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
    </div>
  );
}

// --- Policies ------------------------------------------------------------------------------------------------
function AcceptancesModal({ policy, onClose }: { policy: Rec; onClose: () => void }) {
  const { t } = useApp();
  const [rows, setRows] = useState<Rec[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  useEffect(() => {
    let live = true;
    api<unknown>(`/admin/policy-acceptances?policy_id=${str(policy.id)}&per_page=50`)
      .then((d) => { if (live) setRows(unwrapList(d).items); })
      .catch((e: unknown) => { if (live) setError(e); });
    return () => { live = false; };
  }, [policy.id]);
  return (
    <Modal open onClose={onClose} titleKey="adm.policy.acceptances" wide>
        {error ? <Unavailable error={error} />
          : rows === null ? <Skeleton rows={3} variant="table" />
          : rows.length === 0 ? <p className="muted">{t('common.empty.title')}</p>
          : (
            <div className="table-wrap"><table className="table">
              <thead><tr>
                <th scope="col">{t('admin.customer')}</th>
                <th scope="col">{t('adm.policy.kind')}</th>
                <th scope="col">{t('adm.version')}</th>
                <th scope="col">{t('adm.ip')}</th>
                <th scope="col">{t('adm.policy.acceptedAt')}</th>
              </tr></thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={str(r.id ?? i)}>
                    <td><PersonCell rec={r.user} fallback={r.user_id} /></td>
                    <td>{str(r.kind)}</td>
                    <td className="num">{str(r.version)}</td>
                    <td>{str(r.ip_address)}</td>
                    <td><DateCell value={r.accepted_at} /></td>
                  </tr>
                ))}
              </tbody>
            </table></div>
          )}
    </Modal>
  );
}

export function PoliciesSection() {
  const { t, locale } = useApp();
  const { variant, confirm } = useConsole();
  const crud = useCrud('policies');
  const { run } = useAction();
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Rec | null>(null);
  const [acceptancesFor, setAcceptancesFor] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'kind', labelKey: 'adm.policy.kind', kind: 'select', required: true,
      options: statusOptions(['terms', 'privacy', 'refund']) },
    { name: 'title_bn', labelKey: 'common.titleBn', required: true },
    { name: 'title_en', labelKey: 'common.titleEn', required: true },
    { name: 'body_bn', labelKey: 'common.bodyBn', kind: 'textarea', required: true },
    { name: 'body_en', labelKey: 'common.bodyEn', kind: 'textarea', required: true },
    { name: 'status', labelKey: 'common.status', kind: 'select',
      options: statusOptions(['draft', 'published', 'archived']) },
    { name: 'requires_acceptance', labelKey: 'adm.policy.requiresAcceptance', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const ok = editing ? await crud.update(editing.id, payload) : await crud.create(payload);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  const publish = async (row: Rec, reload: () => void) => {
    if (!(await confirm('adm.policy.publishHint', { danger: false, confirmKey: 'adm.publish' }))) return;
    if (await run(() => api(`/admin/policies/${str(row.id)}/publish`,
      { method: 'POST', body: { requires_acceptance: row.requires_acceptance === true } }),
    'common.doneOk')) reload();
  };
  return (
    <div>
      <p className="muted">{t('adm.policy.publishHint')}</p>
      <TableSection endpoint="/admin/policies" searchParam={null} emptyIcon="file" reloadKey={reloadKey}
        filters={[
          { param: 'kind', labelKey: 'adm.policy.kind', options: statusOptions(['terms', 'privacy', 'refund']) },
          { param: 'status', labelKey: 'common.status', options: statusOptions(['draft', 'published', 'archived']) },
        ]}
        toolbar={<Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>}
        columns={[
          { key: 'kind', labelKey: 'adm.policy.kind', render: (r) => <Badge tone="accent">{str(r.kind)}</Badge> },
          { key: 'title', labelKey: 'common.titleEn', render: (r) => <strong>{localized(r, 'title', locale)}</strong> },
          { key: 'version', labelKey: 'adm.version', render: (r) => <NumCell value={r.version} /> },
          { key: 'status', labelKey: 'common.status' },
          { key: 'requires_acceptance', labelKey: 'adm.policy.requiresAcceptance',
            render: (r) => <BoolBadge value={r.requires_acceptance} /> },
          { key: 'published_at', labelKey: 'adm.publish', render: (r) => <DateCell value={r.published_at} /> },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            {row.status !== 'published' && (
              <Button variant="secondary" size="sm" icon="checkCircle" onClick={() => void publish(row, reload)}>
                {t('adm.publish')}
              </Button>
            )}
            <Button variant="secondary" size="sm" icon="users" onClick={() => setAcceptancesFor(row)}>
              {t('adm.policy.acceptances')}
            </Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ kind: 'terms', status: 'draft' }}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
      {acceptancesFor && (
        <AcceptancesModal policy={acceptancesFor} onClose={() => setAcceptancesFor(null)} />
      )}
    </div>
  );
}

// --- Audit logs --------------------------------------------------------------------------------------------------
export function AuditSection() {
  const { t } = useApp();
  const [detail, setDetail] = useState<Rec | null>(null);
  const [actionFilter, setActionFilter] = useState('');
  return (
    <div>
      <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'end', marginBottom: 12 }}>
        <label className="field" style={{ marginBottom: 0, minWidth: 240 }}>
          <span>{t('adm.audit.action')}</span>
          <input value={actionFilter} placeholder={t('common.searchPlaceholder')}
            onChange={(e) => setActionFilter(e.target.value.trim())} />
        </label>
      </div>
      <TableSection endpoint="/admin/audit-logs" searchParam={null} emptyIcon="list"
        exportType="audit-logs" dateRange
        extraParams={actionFilter ? { action: actionFilter } : undefined}
        columns={[
          { key: 'action', labelKey: 'adm.audit.action', render: (r) => <span className="mono">{str(r.action)}</span> },
          { key: 'user', labelKey: 'adm.audit.actor', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'subject', labelKey: 'adm.audit.target',
            render: (r) => <span className="mono">{str(r.subject_type).split('\\').pop()} {str(r.subject_id)}</span> },
          { key: 'ip_address', labelKey: 'adm.ip' },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        rowActions={(row) => (
          <Button variant="secondary" size="sm" icon="eye" onClick={() => setDetail(row)}>{t('common.view')}</Button>
        )} />
      <DetailModal open={!!detail} titleKey="adm.sec.audit" onClose={() => setDetail(null)}
        rows={detail ? [
          ['adm.audit.action', <span className="mono">{str(detail.action)}</span>],
          ['adm.audit.actor', <PersonCell rec={detail.user} fallback={detail.user_id} />],
          ['adm.audit.target', `${str(detail.subject_type)} ${str(detail.subject_id)}`],
          ['adm.ip', str(detail.ip_address)],
          ['adm.audit.meta', <pre style={{ whiteSpace: 'pre-wrap', margin: 0 }}>{prettyJson(detail.meta)}</pre>],
          ['common.createdAt', <DateCell value={detail.created_at} />],
        ] : []} />
    </div>
  );
}

// --- Deep analytics --------------------------------------------------------------------------------------------------
export function AnalyticsSection() {
  const { t, locale } = useApp();
  const [days, setDays] = useState('30');
  const [data, setData] = useState<Rec | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [loading, setLoading] = useState(true);
  useEffect(() => {
    let live = true;
    setLoading(true); setError(null);
    api<Rec>(`/admin/analytics/deep?days=${days}`)
      .then((d) => { if (live) setData(unwrapRecord(d, 'analytics', 'data')); })
      .catch((e: unknown) => { if (live) setError(e); })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [days]);
  const series = (rec: unknown) => {
    const r = (rec ?? {}) as Rec;
    const list = Array.isArray(r.series) ? r.series as Rec[] : [];
    return list.map((p) => ({ label: str(p.day).slice(5), value: Number(p.value) || 0 }));
  };
  const revenue = (data?.revenue ?? {}) as Rec;
  const signups = (data?.signups ?? {}) as Rec;
  const attempts = (data?.attempts ?? {}) as Rec;
  const subs = (data?.subscriptions ?? {}) as Rec;
  const orders = (data?.orders ?? {}) as Rec;
  const byMethod = Array.isArray(revenue.by_method) ? revenue.by_method as Rec[] : [];
  const byPlan = Array.isArray(revenue.by_plan) ? revenue.by_plan as Rec[] : [];
  const byLevel = Array.isArray(attempts.by_level) ? attempts.by_level as Rec[] : [];
  const qStats = Array.isArray(data?.question_stats_by_subject)
    ? data.question_stats_by_subject as Rec[] : [];
  const maxMethod = Math.max(1, ...byMethod.map((r) => Number(r.revenue) || 0));
  return (
    <div>
      <SegmentedControl value={days} onChange={setDays} ariaLabel={t('adm.dash.range')}
        options={[
          { value: '7', label: t('adm.dash.days7') },
          { value: '30', label: t('adm.dash.days30') },
          { value: '90', label: t('adm.dash.days90') },
        ]} />
      <div style={{ marginTop: 16 }}>
        {loading ? <Skeleton rows={4} variant="cards" />
          : error ? <Unavailable error={error} />
          : !data ? <EmptyState icon="chart" />
          : (
            <>
              <div className="grid cols-4">
                <StatCard icon="wallet" labelKey="adm.dash.revenue" value={<MoneyCell value={revenue.total} />} />
                <StatCard icon="users" labelKey="adm.dash.signupsChart" value={<NumCell value={signups.total} />} />
                <StatCard icon="clipboard" labelKey="adm.dash.attemptsChart" value={<NumCell value={attempts.total} />}
                  hint={`${t('adm.dash.graded')}: ${formatNumber(locale, Number(attempts.graded) || 0)}`} />
                <StatCard icon="card" labelKey="adm.dash.activeSubs" value={<NumCell value={subs.active} />}
                  hint={`${t('adm.dash.newSubs')}: ${formatNumber(locale, Number(subs.new_in_range) || 0)} · ${t('adm.dash.cancelledSubs')}: ${formatNumber(locale, Number(subs.cancelled_in_range) || 0)}`} />
              </div>
              <div className="grid cols-2" style={{ marginTop: 16, alignItems: 'start' }}>
                <section className="card">
                  <h3 style={{ marginTop: 0 }}>{t('adm.dash.revenueChart')}</h3>
                  {series(revenue).length
                    ? <LineChart points={series(revenue)} ariaLabel={t('adm.dash.revenueChart')}
                        format={(v) => formatNumber(locale, Math.round(v))} />
                    : <p className="muted">{t('common.empty.title')}</p>}
                </section>
                <section className="card">
                  <h3 style={{ marginTop: 0 }}>{t('adm.dash.signupsChart')}</h3>
                  {series(signups).length
                    ? <LineChart points={series(signups)} ariaLabel={t('adm.dash.signupsChart')}
                        format={(v) => formatNumber(locale, Math.round(v))} />
                    : <p className="muted">{t('common.empty.title')}</p>}
                </section>
                <section className="card">
                  <h3 style={{ marginTop: 0 }}>{t('adm.dash.attemptsChart')}</h3>
                  {series(attempts).length
                    ? <LineChart points={series(attempts)} ariaLabel={t('adm.dash.attemptsChart')}
                        format={(v) => formatNumber(locale, Math.round(v))} />
                    : <p className="muted">{t('common.empty.title')}</p>}
                </section>
                <section className="card">
                  <h3 style={{ marginTop: 0 }}>{t('adm.dash.byMethod')}</h3>
                  {byMethod.length ? (
                    <BarChart ariaLabel={t('adm.dash.byMethod')}
                      rows={byMethod.map((r) => ({
                        label: str(r.method),
                        value: ((Number(r.revenue) || 0) / maxMethod) * 100,
                        hint: str(r.payments),
                      }))}
                      format={(v) => `${Math.round(v)}%`} />
                  ) : <p className="muted">{t('common.empty.title')}</p>}
                  <p className="muted">
                    {t('adm.sec.orders')}: {formatNumber(locale, Number(orders.total) || 0)} ·{' '}
                    {t('status.approved')}: {formatNumber(locale, Number(orders.approved) || 0)} ·{' '}
                    {t('adm.dash.pendingOrders')}: {formatNumber(locale, Number(orders.pending) || 0)}
                  </p>
                </section>
                <section className="card">
                  <h3 style={{ marginTop: 0 }}>{t('adm.dash.byPlan')}</h3>
                  {byPlan.length ? (
                    <div className="table-wrap"><table className="table">
                      <thead><tr>
                        <th scope="col">{t('admin.plan')}</th>
                        <th scope="col">{t('adm.sec.orders')}</th>
                        <th scope="col">{t('adm.dash.revenue')}</th>
                      </tr></thead>
                      <tbody>
                        {byPlan.map((r) => (
                          <tr key={str(r.plan_id)}>
                            <td>{localized(r, 'name', locale)}</td>
                            <td><NumCell value={r.orders} /></td>
                            <td><MoneyCell value={r.revenue} /></td>
                          </tr>
                        ))}
                      </tbody>
                    </table></div>
                  ) : <p className="muted">{t('common.empty.title')}</p>}
                </section>
                <section className="card">
                  <h3 style={{ marginTop: 0 }}>{t('adm.dash.byLevel')}</h3>
                  {byLevel.length ? (
                    <div className="table-wrap"><table className="table">
                      <thead><tr>
                        <th scope="col">{t('adm.level')}</th>
                        <th scope="col">{t('adm.dash.attemptsChart')}</th>
                        <th scope="col">{t('adm.dash.accuracy')}</th>
                      </tr></thead>
                      <tbody>
                        {byLevel.map((r, i) => (
                          <tr key={str(r.level_id ?? i)}>
                            <td>{str(r.track_name)} · {str(r.level_name)}</td>
                            <td><NumCell value={r.attempts} /></td>
                            <td className="num">{str(r.avg_percent)}%</td>
                          </tr>
                        ))}
                      </tbody>
                    </table></div>
                  ) : <p className="muted">{t('common.empty.title')}</p>}
                </section>
              </div>
              {qStats.length > 0 && (
                <section className="card" style={{ marginTop: 16 }}>
                  <h3 style={{ marginTop: 0 }}>{t('adm.dash.questionStats')}</h3>
                  <BarChart ariaLabel={t('adm.dash.questionStats')}
                    rows={qStats.map((r) => ({
                      label: localized(r, 'name', locale),
                      value: Number(r.accuracy_percent) || 0,
                      hint: `${formatNumber(locale, Number(r.correct) || 0)}/${formatNumber(locale, Number(r.answered) || 0)}`,
                    }))} />
                </section>
              )}
            </>
          )}
      </div>
    </div>
  );
}

// --- Danger zone --------------------------------------------------------------------------------------------------------
export function DangerSection() {
  const { t } = useApp();
  const { isRoot, toast, confirm } = useConsole();
  const [typed, setTyped] = useState('');
  const [reseed, setReseed] = useState(false);
  const [busy, setBusy] = useState(false);
  if (!isRoot) {
    return <EmptyState icon="lock" titleKey="adm.danger.title" bodyKey="adm.danger.rootOnly" />;
  }
  const reset = async () => {
    if (!(await confirm('adm.danger.body'))) return;
    setBusy(true);
    try {
      await api('/admin/platform/reset', {
        method: 'POST', body: { confirm_text: typed, reseed },
      });
      toast(t('common.doneOk'));
      setTyped('');
    } catch (e) {
      if (isUnavailable(e)) toast(t('adm.danger.unavailable'), 'warning');
      else toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
    } finally { setBusy(false); }
  };
  return (
    <section className="card" style={{ maxWidth: 720, borderColor: 'var(--danger)' }}>
      <div className="alert error" role="alert">
        <Icon name="alert" size={20} />
        <div><strong>{t('adm.danger.title')}</strong><p style={{ margin: '4px 0' }}>{t('adm.danger.body')}</p></div>
      </div>
      <Field labelKey="adm.danger.typeConfirm">
        <input value={typed} autoComplete="off" onChange={(e) => setTyped(e.target.value)} />
      </Field>
      <div style={{ display: 'flex', gap: 12, alignItems: 'center', margin: '12px 0' }}>
        <Switch checked={reseed} onChange={setReseed} label={t('adm.danger.reseed')} />
        <span>{t('adm.danger.reseed')}</span>
      </div>
      <Button variant="danger" icon="trash" loading={busy} disabled={typed !== 'RESET'}
        onClick={() => void reset()}>
        {t('adm.danger.reset')}
      </Button>
    </section>
  );
}
