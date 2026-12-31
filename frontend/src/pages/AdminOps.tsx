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
  Badge, Button, Checkbox, EmptyState, Field, Modal, SearchInput, SegmentedControl, Skeleton, StatusBadge, Switch, TabPanel, Tabs,
} from '../components/ui';
import {
  BoolBadge, DateCell, DetailModal, FormModal, MoneyCell, NumCell, Panel, PersonCell, PreWrap,
  StatPanel, Subline, TableSection, Unavailable, isUnavailable, prettyJson, statusOptions,
  useAction, useConsole, useCrud, useDeleteWithToast,
} from './AdminShared';
import type { FieldDef } from './AdminShared';
import { BulkImportButton } from '../components/bulk-import';
import { MaintenanceScreen } from '../components/surfaces';
import { parseMaintenance } from '../lib/site-config';
import {
  fontFaceCss, looksLegacyAnsiFont, safeFamily, safeFontUrl,
} from '../lib/appearance';

// --- Security center ------------------------------------------------------------------
function SecurityOverview() {
  const { t, locale } = useApp();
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
  const stats: { labelKey: MessageKey; value: unknown; alert?: boolean }[] = [
    { labelKey: 'adm.sec2.failures7d', value: data.login_failures_7d, alert: true },
    { labelKey: 'adm.sec2.events7d', value: data.security_events_7d },
    { labelKey: 'adm.sec2.critical7d', value: data.critical_events_7d, alert: true },
    { labelKey: 'adm.sec2.ipActive', value: data.ip_restrictions_active },
    { labelKey: 'adm.sec2.hijackOpen', value: data.hijack_reports_open, alert: true },
    { labelKey: 'adm.sec2.activeSessions', value: data.active_sessions },
    { labelKey: 'adm.sec2.restrictedUsers', value: data.restricted_users },
    { labelKey: 'adm.sec2.loginAttempts', value: data.login_attempts_7d },
  ];
  const recent = Array.isArray(data.recent_events) ? data.recent_events as Rec[] : [];
  return (
    <div>
      <StatPanel items={stats.map((c) => ({
        labelKey: c.labelKey,
        value: <NumCell value={c.value} />,
        hint: c.alert && Number(c.value) > 0
          ? <Badge tone="danger">{t('adm.pending', { count: Number(c.value) })}</Badge>
          : undefined,
      }))} />
      {recent.length > 0 && (
        <Panel titleKey="adm.sec2.events" className="u-mt-4">
          <div className="ds-list">
            {recent.map((e) => (
              <div key={str(e.id)} className="ds-list-row">
                <StatusBadge value={e.severity} />
                <span className="u-grow">{localized(e, 'title', locale) || localized(e, 'label', locale)}</span>
                <span className="u-text-2 u-small">{str(e.ip_address)}</span>
                <DateCell value={e.created_at} />
              </div>
            ))}
          </div>
        </Panel>
      )}
    </div>
  );
}

function IpRules() {
  const { t } = useApp();
  const { variant } = useConsole();
  const crud = useCrud('security/ip-restrictions');
  const { deleteMany } = useDeleteWithToast();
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
          { labelKey: 'adm.bulkDelete', icon: 'trash', danger: true,
            run: (rows) => deleteMany(rows.map((r) => `/admin/security/ip-restrictions/${str(r.id)}`)) },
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
          ['adm.description', <PreWrap>{str(detail.description)}</PreWrap>],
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
  const { deleteOne } = useDeleteWithToast();
  const [reloadKey, setReloadKey] = useState(0);
  const revoke = async (row: Rec, reload: () => void) => {
    if (!(await confirm('common.confirmAction'))) return;
    if (await deleteOne(`/admin/security/sessions/${str(row.fingerprint)}`,
      { successKey: 'common.doneOk' })) reload();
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
        <div className="alert warn u-row" role="alert">
          <Icon name="alert" size={18} />
          <span className="u-grow">{t('adm.sec2.revokeAllHint')}</span>
          <Button variant="danger" size="sm" icon="logout" onClick={() => void revokeAll()}>
            {t('adm.sec2.revokeAllSessions')}
          </Button>
        </div>
      )}
      <TableSection endpoint="/admin/security/sessions" searchParam="q" emptyIcon="users" reloadKey={reloadKey}
        columns={[
          { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'device_label', labelKey: 'adm.sec2.device', render: (r) => str(r.device_label) || '—' },
          { key: 'ip_address', labelKey: 'adm.ip' },
          { key: 'bound_ip', labelKey: 'adm.sec2.boundIp', render: (r) => (
            <span className="mono">{str(r.bound_ip) || '—'}</span>) },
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

// --- Session-binding settings (security.* registry keys) ---------------------
function SessionBindingSettings() {
  const { t, refreshSite } = useApp();
  const { variant, isRoot } = useConsole();
  const [maxDevicesError, setMaxDevicesError] = useState(false);
  const { run, busy } = useAction();
  const [values, setValues] = useState<Record<string, string | boolean> | null>(null);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null);
    api<unknown>('/admin/site-settings')
      .then((d) => {
        const next: Record<string, string | boolean> = {};
        for (const r of unwrapList(d).items) {
          const key = str(r.key);
          if (!key.startsWith('security.')) continue;
          next[key] = r.type === 'bool' ? r.value === true || r.value === 1 : str(r.value);
        }
        setValues(next);
      })
      .catch((e: unknown) => setError(e));
  };
  useEffect(load, []);
  if (error) {
    return (error instanceof ApiError && error.status === 403)
      ? <div className="alert warn" role="alert"><Icon name="lock" size={18} />{t('adm.sec2.bindingNoPerm')}</div>
      : <Unavailable error={error} onRetry={load} />;
  }
  if (!values) return <Skeleton rows={3} />;
  const toggles: { key: string; labelKey: MessageKey }[] = [
    { key: 'security.device_binding', labelKey: 'adm.sec2.deviceBinding' },
    { key: 'security.ua_binding', labelKey: 'adm.sec2.uaBinding' },
    { key: 'security.ip_change_logout', labelKey: 'adm.sec2.ipLogout' },
  ];
  const save = async () => {
    const settings: Rec = {};
    for (const { key } of toggles) settings[key] = values[key] === true;
    settings['security.ip_tolerance'] = str(values['security.ip_tolerance']) || 'strict';
    if (isRoot) {
      const amount = Number(str(values['security.max_devices']) || '2');
      if (!Number.isInteger(amount) || amount < 1 || amount > 20) {
        setMaxDevicesError(true);
        return;
      }
      setMaxDevicesError(false);
      settings['security.max_devices_enabled'] = values['security.max_devices_enabled'] === true;
      settings['security.max_devices'] = amount;
    }
    if (await run(() => api('/admin/site-settings',
      { method: 'PUT', body: { settings } }), 'common.savedOk')) {
      await refreshSite();
      load();
    }
  };
  return (
    <section className="ds-panel">
      <h3 className="ds-panel-title">{t('adm.sec2.bindingTitle')}</h3>
      <p className="u-text-2 u-small u-mt-2 u-mb-4">{t('adm.sec2.bindingHint')}</p>
      <div className="u-stack-4">
        {toggles.map(({ key, labelKey }) => (
          <div key={key} className="u-row">
            <Switch checked={values[key] === true} label={t(labelKey)}
              onChange={(on) => setValues((c) => ({ ...(c ?? {}), [key]: on }))} />
            <strong>{t(labelKey)}</strong>
            <span className="u-text-2 mono u-small">{key}</span>
          </div>
        ))}
        <Field labelKey="adm.sec2.ipTolerance">
          <select value={str(values['security.ip_tolerance']) || 'strict'}
            onChange={(e) => setValues((c) => ({
              ...(c ?? {}), 'security.ip_tolerance': e.target.value,
            }))}>
            <option value="strict">{t('adm.sec2.toleranceStrict')}</option>
            <option value="subnet24">{t('adm.sec2.toleranceSubnet')}</option>
          </select>
        </Field>
      </div>
      <h3 className="ds-panel-title u-mt-6">{t('adm.sec2.maxDevicesTitle')}</h3>
      <p className="u-text-2 u-small u-mt-2 u-mb-4">{t('adm.sec2.maxDevicesHint')}</p>
      {isRoot ? (
        <div className="u-stack-4">
          <div className="u-row">
            <Switch checked={values['security.max_devices_enabled'] === true}
              label={t('adm.sec2.maxDevicesEnabled')}
              onChange={(on) => setValues((c) => ({
                ...(c ?? {}), 'security.max_devices_enabled': on,
              }))} />
            <strong>{t('adm.sec2.maxDevicesEnabled')}</strong>
            <span className="u-text-2 mono u-small">security.max_devices_enabled</span>
          </div>
          <Field labelKey="adm.sec2.maxDevicesAmount">
            <input type="number" min={1} max={20} step={1} inputMode="numeric"
              value={str(values['security.max_devices']) || '2'}
              aria-invalid={maxDevicesError || undefined}
              onChange={(e) => {
                setMaxDevicesError(false);
                setValues((c) => ({ ...(c ?? {}), 'security.max_devices': e.target.value }));
              }} />
          </Field>
          {maxDevicesError && (
            <p role="alert" className="field-error">{t('adm.sec2.maxDevicesInvalid')}</p>
          )}
        </div>
      ) : (
        <p className="u-text-2 u-small">
          {t('adm.sec2.maxDevicesRootOnly')}
          {' '}
          {values['security.max_devices_enabled'] === true
            ? `${t('adm.sec2.maxDevicesEnabled')}: ${str(values['security.max_devices']) || '2'}`
            : ''}
        </p>
      )}
      <Button variant={variant} icon="check" loading={busy} className="u-mt-4"
        onClick={() => void save()}>
        {t('common.save')}
      </Button>
    </section>
  );
}

export function SecuritySection() {
  const { t, locale } = useApp();
  const [tab, setTab] = useState<'overview' | 'events' | 'logins' | 'ip' | 'hijack' | 'sessions' | 'binding' | 'client'>('overview');
  return (
    <div>
      <Tabs idPrefix="adm-security" value={tab} onChange={setTab} ariaLabel={t('adm.sec.security')}
        options={[
          { value: 'overview', label: t('adm.sec2.overview'), icon: 'shield' },
          { value: 'events', label: t('adm.sec2.events'), icon: 'activity' },
          { value: 'logins', label: t('adm.sec2.loginAttempts'), icon: 'login' },
          { value: 'ip', label: t('adm.sec2.ipRules'), icon: 'ban' },
          { value: 'hijack', label: t('adm.sec2.hijack'), icon: 'shieldAlert' },
          { value: 'sessions', label: t('adm.sec2.sessions'), icon: 'users' },
          { value: 'binding', label: t('adm.sec2.bindingTab'), icon: 'shield' },
          { value: 'client', label: t('adm.sec2.clientErrors'), icon: 'alert' },
        ]} />
      <TabPanel idPrefix="adm-security" value={tab} className="u-mt-4">
        {tab === 'overview' && <SecurityOverview />}
        {tab === 'events' && (
          <TableSection endpoint="/admin/security/events" searchParam={null} emptyIcon="activity" dateRange
            filters={[{ param: 'severity', labelKey: 'adm.severity',
              options: statusOptions(['info', 'warning', 'critical']) }]}
            columns={[
              { key: 'type', labelKey: 'adm.eventType', render: (r) => (
                <span>{localized(r, 'title', locale) || localized(r, 'label', locale)}</span>) },
              { key: 'severity', labelKey: 'adm.severity', render: (r) => (
                <StatusBadge value={r.severity} />) },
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
        {tab === 'binding' && <SessionBindingSettings />}
        {tab === 'client' && (
          <TableSection endpoint="/admin/security/client-errors" searchParam="q" emptyIcon="alert" dateRange
            columns={[
              { key: 'message', labelKey: 'adm.description', render: (r) => str(r.message ?? r.error).slice(0, 120) },
              { key: 'url', labelKey: 'adm.key', render: (r) => str(r.url ?? r.path).slice(0, 80) },
              { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
              { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
            ]} />
        )}
      </TabPanel>
    </div>
  );
}

// --- Maintenance -------------------------------------------------------------------------
/** ISO instant -> datetime-local wall-clock value in the browser zone. */
function toLocalInput(iso: string): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso.slice(0, 16);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function MaintenanceSection() {
  const { t, refreshSite, site } = useApp();
  const { variant, toast } = useConsole();
  const { run, busy } = useAction();
  const [form, setForm] = useState<Record<string, string>>(
    { message_bn: '', message_en: '', starts_at: '', ends_at: '' });
  const [enabled, setEnabled] = useState(false);
  const [active, setActive] = useState(false);
  const [timezone, setTimezone] = useState('Asia/Dhaka');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null); setLoading(true);
    api<Rec>('/admin/maintenance')
      .then((d) => {
        const m = unwrapRecord(d, 'maintenance', 'data');
        setEnabled(m.enabled === true || m.enabled === 1);
        setActive(m.active === true);
        if (str(m.timezone)) setTimezone(str(m.timezone));
        setForm({
          message_bn: str(m.message_bn), message_en: str(m.message_en),
          starts_at: toLocalInput(str(m.starts_at)), ends_at: toLocalInput(str(m.ends_at)),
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
    if (ok) {
      toast(enabled ? t('adm.maint.on') : t('adm.maint.off'), enabled ? 'warning' : 'success');
      await refreshSite();
      load();
    }
  };
  if (error) return <Unavailable error={error} onRetry={load} />;
  if (loading) return <Skeleton rows={3} />;
  return (
    <section className="ds-panel prose">
      <div className={`alert ${enabled ? 'warn' : 'ok'}`} role="status">
        <Icon name="wrench" size={18} />{enabled ? t('adm.maint.on') : t('adm.maint.off')}
        {enabled && (
          <Badge tone={active ? 'danger' : 'warning'}>
            {t(active ? 'adm.maint.activeNow' : 'adm.maint.scheduled')}
          </Badge>
        )}
      </div>
      <p className="u-text-2 u-small">{t('adm.maint.timezoneHint', { tz: timezone })}</p>
      <p className="u-text-2 u-small">{t('adm.maint.hint')}</p>
      <div className="u-row u-mt-4 u-mb-4">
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
      <div className="grid cols-2">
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
      <h3 className="ds-panel-title u-mt-6">{t('adm.maint.preview')}</h3>
      <p className="u-text-2 u-small u-mb-4">{t('adm.maint.previewHint')}</p>
      <div className="maintenance-preview">
        <MaintenanceScreen preview maintenance={parseMaintenance({
          enabled, active: enabled,
          message_bn: form.message_bn, message_en: form.message_en,
          starts_at: form.starts_at ? new Date(form.starts_at).toISOString() : null,
          ends_at: form.ends_at ? new Date(form.ends_at).toISOString() : null,
          server_time: site.maintenance.serverTime, timezone,
        })} />
      </div>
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
      <p className="u-text-2 u-small u-mb-4">{t('adm.backup.hint')}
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
      <Panel titleKey="adm.backup.restoreTitle" className="u-mt-4">
        <p className="u-text-2 u-small">{t('adm.backup.restoreBody')}</p>
      </Panel>
    </div>
  );
}

// --- Health / cache / failed jobs --------------------------------------------------------------
export function OpsSection() {
  const { t } = useApp();
  const { variant } = useConsole();
  const { run, busy } = useAction();
  const { deleteOne } = useDeleteWithToast();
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
      <div className="grid cols-2">
        <Panel titleKey="adm.ops.health" actions={(
          <span className="u-row">
            {health && <StatusBadge value={health.status} />}
            <Button variant="secondary" size="sm" icon="refresh" onClick={load}>{t('adm.refresh')}</Button>
          </span>
        )}>
          {healthError ? <Unavailable error={healthError} onRetry={load} />
            : !health ? <Skeleton rows={3} />
            : (
              <>
                <div className="table-wrap"><table className="table">
                  <thead><tr>
                    <th scope="col">{t('adm.ops.check')}</th>
                    <th scope="col">{t('common.status')}</th>
                    <th scope="col" className="ds-num">{t('adm.ops.latency')}</th>
                    <th scope="col">{t('common.details')}</th>
                  </tr></thead>
                  <tbody>
                    {Object.entries(checks).map(([name, check]) => (
                      <tr key={name}>
                        <td className="mono">{name}</td>
                        <td><Badge tone={check.status === 'ok' ? 'success' : 'danger'}>{str(check.status)}</Badge></td>
                        <td className="ds-num">{str(check.latency_ms)}</td>
                        <td>{str(check.detail)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table></div>
                <h4 className="u-meta u-mt-4 u-mb-4">{t('adm.ops.integrations')}</h4>
                <div className="row-actions">
                  {Object.entries(integrations).map(([name, value]) => (
                    <Badge key={name} tone={value ? 'success' : 'neutral'}>
                      {name}: {value === true ? t('adm.ops.configured')
                        : value === false ? t('adm.ops.notConfigured') : str(value)}
                    </Badge>
                  ))}
                </div>
                <p className="u-text-2 u-small u-mt-4 u-mb-4">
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
        </Panel>

        <Panel titleKey="adm.ops.cache">
          {cache ? (
            <p className="u-text-2">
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
        </Panel>
      </div>

      <section className="u-mt-6">
        <h3 className="ds-panel-title u-mb-4">{t('adm.ops.failedJobs')} · {t('adm.ops.pendingJobs', { count: pendingJobs })}</h3>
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
                  if (await deleteOne(`/admin/ops/failed-jobs/${str(row.id ?? row.uuid)}`)) reload();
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
      <p className="u-text-2 u-small u-mb-4">{t('adm.flag.hint')}</p>
      <TableSection endpoint="/admin/feature-flags" searchParam={null} emptyIcon="flag" reloadKey={reloadKey}
        toolbar={<Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>}
        columns={[
          { key: 'key', labelKey: 'adm.key', render: (r) => <span className="mono">{str(r.key)}</span> },
          { key: 'name', labelKey: 'common.name', render: (r) => (
            <span><strong>{localized(r, 'name', locale)}</strong>
              <Subline>{str(r.description)}</Subline></span>) },
          { key: 'is_public', labelKey: 'adm.isPublic', render: (r) => <BoolBadge value={r.is_public} /> },
          { key: 'is_enabled', labelKey: 'adm.enabled', render: (r) => (
            <span className="u-row">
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
const SITE_JSON_EXAMPLES: Record<string, string> = {
  'site.footer_links': '[{"label_bn":"ব্লগ","label_en":"Blog","url":"https://example.com"}]',
  'site.social_links': '[{"label_bn":"ফেসবুক","label_en":"Facebook","url":"https://facebook.com/yourpage"}]',
  'landing.faq': '[{"question_bn":"প্রশ্ন?","question_en":"Question?","answer_bn":"উত্তর","answer_en":"Answer"}]',
  'landing.features': '[{"title_bn":"শিরোনাম","title_en":"Title","body_bn":"বিবরণ","body_en":"Body","icon":"target"}]',
};

export function SiteSettingsSection() {
  const { t, locale, refreshSite, navigate } = useApp();
  const { variant, toast, isRoot } = useConsole();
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
      { method: 'PUT', body: { settings } }), 'common.savedOk')) {
      await refreshSite();
      load();
    }
  };
  if (error) return <Unavailable error={error} onRetry={load} />;
  if (!rows) return <Skeleton rows={4} variant="table" />;
  const groups = [...new Set(rows.map((r) => str(r.group) || str(r.key).split('.')[0]))];
  return (
    <div>
      {isRoot && (
        <p className="u-row u-mb-4">
          <Button variant="secondary" icon="type"
            onClick={() => navigate('/root/appearance')}>
            {t('adm.sec.appearance')}
          </Button>
        </p>
      )}
      <p className="u-text-2 u-small u-mb-2">{t('adm.site.hint')}</p>
      <p className="u-text-2 u-small u-mb-4">{t('adm.site.roundTripHint')}</p>
      {groups.map((group) => {
        const groupRows = rows.filter((r) => (str(r.group) || str(r.key).split('.')[0]) === group);
        return (
          <section key={group} className="ds-panel u-mb-4">
            <h3 className="ds-panel-title u-mb-4">{group}</h3>
            <div className="grid cols-2">
              {groupRows.map((r) => {
                const key = str(r.key);
                const label = locale === 'bn' ? str(r.label_bn) || key : str(r.label_en) || key;
                if (r.type === 'bool') {
                  return (
                    <div key={key} className="field u-row">
                      <Switch checked={values[key] === true} label={label}
                        onChange={(on) => setValues((c) => ({ ...c, [key]: on }))} />
                      <span>{label} <span className="u-text-2 mono">{key}</span></span>
                    </div>
                  );
                }
                const isEnum = str(r.type).startsWith('enum:');
                const enumOptions = isEnum ? str(r.type).slice(5).split(',') : [];
                return (
                  <label key={key} className="field">
                    <span>{label} <span className="u-text-2 mono">{key}</span>{' '}
                      <Badge tone={r.is_public ? 'success' : 'neutral'}>
                        {r.is_public ? t('adm.site.public') : t('adm.site.private')}
                      </Badge>
                    </span>
                    {isEnum ? (
                      <select value={str(values[key])}
                        onChange={(e) => setValues((c) => ({ ...c, [key]: e.target.value }))}>
                        {enumOptions.map((o) => <option key={o} value={o}>{o}</option>)}
                      </select>
                    ) : r.type === 'text' || r.type === 'array' ? (
                      <>
                        <textarea value={str(values[key])} rows={r.type === 'array' ? 5 : 3}
                          className={r.type === 'array' ? 'mono' : undefined}
                          placeholder={r.type === 'array' ? t('adm.site.jsonHint') : undefined}
                          onChange={(e) => setValues((c) => ({ ...c, [key]: e.target.value }))} />
                        {SITE_JSON_EXAMPLES[key] && (
                          <span className="field-hint mono u-break-anywhere">
                            {t('adm.site.jsonExample')} {SITE_JSON_EXAMPLES[key]}
                          </span>
                        )}
                      </>
                    ) : r.type === 'color' ? (
                      <span className="u-row">
                        <input type="color" aria-label={label}
                          value={/^#[0-9a-fA-F]{6}$/.test(str(values[key])) ? str(values[key]) : '#000000'}
                          onChange={(e) => setValues((c) => ({ ...c, [key]: e.target.value }))} />
                        <input type="text" className="mono" value={str(values[key])}
                          placeholder={str(r.default)}
                          onChange={(e) => setValues((c) => ({ ...c, [key]: e.target.value }))} />
                      </span>
                    ) : (
                      <input
                        type={r.type === 'email' ? 'email'
                          : r.type === 'int' ? 'number' : r.type === 'datetime' ? 'datetime-local' : 'text'}
                        value={r.type === 'datetime' ? toLocalInput(str(values[key])) : str(values[key])}
                        onChange={(e) => setValues((c) => ({
                          ...c,
                          [key]: r.type === 'datetime' && e.target.value
                            ? new Date(e.target.value).toISOString() : e.target.value,
                        }))} />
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
  const { t } = useApp();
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
      <p className="u-text-2 u-small u-mb-4">{t('adm.content.hint')}</p>
      <TableSection endpoint="/admin/content-blocks" searchParam="q" emptyIcon="grid" reloadKey={reloadKey}
        toolbar={<Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>}
        columns={[
          { key: 'key', labelKey: 'adm.key', render: (r) => <span className="mono">{str(r.key)}</span> },
          { key: 'section', labelKey: 'adm.content.section' },
          { key: 'title_en', labelKey: 'common.titleEn', render: (r) => (
            <span><strong>{str(r.title_en) || '—'}</strong>
              <Subline>{str(r.body_en).slice(0, 110)}</Subline></span>) },
          { key: 'title_bn', labelKey: 'common.titleBn', render: (r) => (
            <span><strong>{str(r.title_bn) || '—'}</strong>
              <Subline>{str(r.body_bn).slice(0, 110)}</Subline></span>) },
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
          : rows.length === 0 ? <p className="u-text-2 u-small">{t('common.empty.title')}</p>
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
                    <td className="ds-num">{str(r.version)}</td>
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
  const { t } = useApp();
  const { variant, can, confirm } = useConsole();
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
      <p className="u-text-2 u-small u-mb-4">{t('adm.policy.publishHint')}</p>
      <TableSection endpoint="/admin/policies" searchParam={null} emptyIcon="file" reloadKey={reloadKey}
        filters={[
          { param: 'kind', labelKey: 'adm.policy.kind', options: statusOptions(['terms', 'privacy', 'refund']) },
          { param: 'status', labelKey: 'common.status', options: statusOptions(['draft', 'published', 'archived']) },
        ]}
        toolbar={(
          <>
            {can('manage_policies') && (
              <BulkImportButton kind="policies" titleKey="adm.sec.policies"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>
          </>
        )}
        columns={[
          { key: 'kind', labelKey: 'adm.policy.kind', render: (r) => <Badge tone="accent">{str(r.kind)}</Badge> },
          { key: 'title_en', labelKey: 'common.titleEn', render: (r) => (
            <span><strong>{str(r.title_en) || '—'}</strong>
              <Subline>{str(r.title_bn)}</Subline></span>) },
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
      <div className="ds-toolbar">
        <SearchInput value={actionFilter} placeholder={t('common.searchPlaceholder')}
          ariaLabel={t('adm.audit.action')}
          onChange={(e) => setActionFilter(e.target.value.trim())} />
        {actionFilter && (
          <Button variant="ghost" size="sm" icon="x" onClick={() => setActionFilter('')}>
            {t('adm.clearFilters')}
          </Button>
        )}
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
          ['adm.audit.meta', <PreWrap>{prettyJson(detail.meta)}</PreWrap>],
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
      <div className="u-mt-4">
        {loading ? <Skeleton rows={4} variant="cards" />
          : error ? <Unavailable error={error} />
          : !data ? <EmptyState icon="chart" />
          : (
            <>
              <StatPanel items={[
                { labelKey: 'adm.dash.revenue', value: <MoneyCell value={revenue.total} /> },
                { labelKey: 'adm.dash.signupsChart', value: <NumCell value={signups.total} /> },
                { labelKey: 'adm.dash.attemptsChart', value: <NumCell value={attempts.total} />,
                  hint: `${t('adm.dash.graded')}: ${formatNumber(locale, Number(attempts.graded) || 0)}` },
                { labelKey: 'adm.dash.activeSubs', value: <NumCell value={subs.active} />,
                  hint: `${t('adm.dash.newSubs')}: ${formatNumber(locale, Number(subs.new_in_range) || 0)} · ${t('adm.dash.cancelledSubs')}: ${formatNumber(locale, Number(subs.cancelled_in_range) || 0)}` },
              ]} />
              <div className="grid cols-2 u-mt-4">
                <Panel titleKey="adm.dash.revenueChart">
                  {series(revenue).length
                    ? <LineChart points={series(revenue)} ariaLabel={t('adm.dash.revenueChart')}
                        format={(v) => formatNumber(locale, Math.round(v))} />
                    : <p className="u-text-2 u-small">{t('common.empty.title')}</p>}
                </Panel>
                <Panel titleKey="adm.dash.signupsChart">
                  {series(signups).length
                    ? <LineChart points={series(signups)} ariaLabel={t('adm.dash.signupsChart')}
                        format={(v) => formatNumber(locale, Math.round(v))} />
                    : <p className="u-text-2 u-small">{t('common.empty.title')}</p>}
                </Panel>
                <Panel titleKey="adm.dash.attemptsChart">
                  {series(attempts).length
                    ? <LineChart points={series(attempts)} ariaLabel={t('adm.dash.attemptsChart')}
                        format={(v) => formatNumber(locale, Math.round(v))} />
                    : <p className="u-text-2 u-small">{t('common.empty.title')}</p>}
                </Panel>
                <Panel titleKey="adm.dash.byMethod">
                  {byMethod.length ? (
                    <BarChart ariaLabel={t('adm.dash.byMethod')}
                      rows={byMethod.map((r) => ({
                        label: str(r.method),
                        value: ((Number(r.revenue) || 0) / maxMethod) * 100,
                        hint: str(r.payments),
                      }))}
                      format={(v) => `${Math.round(v)}%`} />
                  ) : <p className="u-text-2 u-small">{t('common.empty.title')}</p>}
                  <p className="u-text-2 u-small u-mt-4">
                    {t('adm.sec.orders')}: {formatNumber(locale, Number(orders.total) || 0)} ·{' '}
                    {t('status.approved')}: {formatNumber(locale, Number(orders.approved) || 0)} ·{' '}
                    {t('adm.dash.pendingOrders')}: {formatNumber(locale, Number(orders.pending) || 0)}
                  </p>
                </Panel>
                <Panel titleKey="adm.dash.byPlan">
                  {byPlan.length ? (
                    <div className="table-wrap"><table className="table">
                      <thead><tr>
                        <th scope="col">{t('admin.plan')}</th>
                        <th scope="col" className="ds-num">{t('adm.sec.orders')}</th>
                        <th scope="col" className="ds-num">{t('adm.dash.revenue')}</th>
                      </tr></thead>
                      <tbody>
                        {byPlan.map((r) => (
                          <tr key={str(r.plan_id)}>
                            <td>{localized(r, 'name', locale)}</td>
                            <td className="ds-num"><NumCell value={r.orders} /></td>
                            <td className="ds-num"><MoneyCell value={r.revenue} /></td>
                          </tr>
                        ))}
                      </tbody>
                    </table></div>
                  ) : <p className="u-text-2 u-small">{t('common.empty.title')}</p>}
                </Panel>
                <Panel titleKey="adm.dash.byLevel">
                  {byLevel.length ? (
                    <div className="table-wrap"><table className="table">
                      <thead><tr>
                        <th scope="col">{t('adm.level')}</th>
                        <th scope="col" className="ds-num">{t('adm.dash.attemptsChart')}</th>
                        <th scope="col" className="ds-num">{t('adm.dash.accuracy')}</th>
                      </tr></thead>
                      <tbody>
                        {byLevel.map((r, i) => (
                          <tr key={str(r.level_id ?? i)}>
                            <td>{str(r.track_name)} · {str(r.level_name)}</td>
                            <td className="ds-num"><NumCell value={r.attempts} /></td>
                            <td className="ds-num">{str(r.avg_percent)}%</td>
                          </tr>
                        ))}
                      </tbody>
                    </table></div>
                  ) : <p className="u-text-2 u-small">{t('common.empty.title')}</p>}
                </Panel>
              </div>
              {qStats.length > 0 && (
                <Panel titleKey="adm.dash.questionStats" className="u-mt-4">
                  <BarChart ariaLabel={t('adm.dash.questionStats')}
                    rows={qStats.map((r) => ({
                      label: localized(r, 'name', locale),
                      value: Number(r.accuracy_percent) || 0,
                      hint: `${formatNumber(locale, Number(r.correct) || 0)}/${formatNumber(locale, Number(r.answered) || 0)}`,
                    }))} />
                </Panel>
              )}
            </>
          )}
      </div>
    </div>
  );
}

// --- Danger zone --------------------------------------------------------------------------------------------------------
// Backend contract (OpsController::platformReset, root only):
// POST /admin/platform/reset {confirmation:"RESET", scopes:[...],
// current_password?} — scoped deletion only; users, catalog, questions,
// plans, settings, policies and audit logs are never touched. A stale
// session answers 403 step_up_required; retry with current_password.
export const RESET_SCOPES = [
  'attempts', 'orders_payments', 'subscriptions', 'support',
  'contact_messages', 'notifications', 'security_events',
  'client_errors', 'cache',
] as const;
export type ResetScope = typeof RESET_SCOPES[number];

export function buildResetPayload(
  typed: string, scopes: readonly string[], password?: string,
): { confirmation: string; scopes: string[]; current_password?: string } {
  const allowed = new Set<string>(RESET_SCOPES);
  return {
    confirmation: typed,
    scopes: [...new Set(scopes.filter((x) => allowed.has(x)))],
    ...(password ? { current_password: password } : {}),
  };
}

export function DangerSection() {
  const { t, locale } = useApp();
  const { isRoot, toast, confirm } = useConsole();
  const [typed, setTyped] = useState('');
  const [scopes, setScopes] = useState<Set<ResetScope>>(new Set(RESET_SCOPES));
  const [busy, setBusy] = useState(false);
  const [stepUp, setStepUp] = useState(false);
  const [password, setPassword] = useState('');
  const [passwordFailed, setPasswordFailed] = useState(false);
  const [deleted, setDeleted] = useState<Record<string, number> | null>(null);
  if (!isRoot) {
    return <EmptyState icon="lock" titleKey="adm.danger.title" bodyKey="adm.danger.rootOnly" />;
  }
  const toggle = (scope: ResetScope, on: boolean) => {
    setScopes((prev) => {
      const next = new Set(prev);
      if (on) next.add(scope); else next.delete(scope);
      return next;
    });
  };
  const run = async (withPassword?: string): Promise<boolean> => {
    setBusy(true);
    try {
      const res = await api<{ deleted?: Record<string, number> }>('/admin/platform/reset', {
        method: 'POST',
        body: buildResetPayload(typed, [...scopes], withPassword),
      });
      setDeleted(res.deleted ?? {});
      toast(t('common.doneOk'));
      setTyped('');
      setStepUp(false);
      return true;
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') {
        if (withPassword) setPasswordFailed(true);
        setStepUp(true);
      } else if (isUnavailable(e)) toast(t('adm.danger.unavailable'), 'warning');
      else toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
      return false;
    } finally { setBusy(false); setPassword(''); }
  };
  const reset = async () => {
    if (typed !== 'RESET' || scopes.size === 0 || busy) return;
    if (!(await confirm('adm.danger.body'))) return;
    setDeleted(null);
    await run();
  };
  return (
    <section className="ds-panel ds-panel-danger prose">
      <div className="alert error" role="alert">
        <Icon name="alert" size={20} />
        <div>
          <strong>{t('adm.danger.title')}</strong>
          <p className="u-mt-2">{t('adm.danger.body')}</p>
          <p className="u-mt-2">{t('adm.danger.preserved')}</p>
        </div>
      </div>
      <fieldset className="u-mt-4">
        <legend>
          {t('adm.danger.scopes')} · {t('adm.danger.selected', { count: formatNumber(locale, scopes.size) })}
        </legend>
        <Checkbox checked={scopes.size === RESET_SCOPES.length}
          onChange={(e) => setScopes(e.target.checked ? new Set(RESET_SCOPES) : new Set())}>
          {t('adm.selectAll')}
        </Checkbox>
        {RESET_SCOPES.map((scope) => (
          <Checkbox key={scope} checked={scopes.has(scope)}
            onChange={(e) => toggle(scope, e.target.checked)}>
            {t(`adm.danger.scope.${scope}` as MessageKey)}
          </Checkbox>
        ))}
      </fieldset>
      <Field labelKey="adm.danger.typeConfirm">
        <input value={typed} autoComplete="off" onChange={(e) => setTyped(e.target.value)} />
      </Field>
      <Button variant="danger" icon="trash" loading={busy}
        disabled={typed !== 'RESET' || scopes.size === 0}
        onClick={() => void reset()}>
        {t('adm.danger.reset')}
      </Button>
      {deleted && (
        <div className="u-mt-4" role="status">
          <strong>{t('adm.danger.resultTitle')}</strong>
          <ul>
            {RESET_SCOPES.filter((scope) => scope in deleted).map((scope) => (
              <li key={scope}>
                {t(`adm.danger.scope.${scope}` as MessageKey)}: {formatNumber(locale, deleted[scope] ?? 0)}
              </li>
            ))}
          </ul>
        </div>
      )}
      {stepUp && (
        <Modal open onClose={() => { setStepUp(false); setPasswordFailed(false); }}
          titleKey="adm.stepUp.title">
          <p className="u-text-2">{t('adm.stepUp.body')}</p>
          <form onSubmit={(e) => {
            e.preventDefault();
            if (password && !busy) { setPasswordFailed(false); void run(password); }
          }}>
            <Field labelKey="auth.password"
              error={passwordFailed ? t('adm.stepUp.failed') : undefined}>
              <input type="password" required autoComplete="current-password"
                value={password} onChange={(e) => setPassword(e.target.value)} />
            </Field>
            <div className="u-row u-mt-4">
              <Button variant="danger" type="submit" loading={busy} icon="trash">
                {t('adm.danger.reset')}
              </Button>
              <Button variant="secondary"
                onClick={() => { setStepUp(false); setPasswordFailed(false); }}>
                {t('common.cancel')}
              </Button>
            </div>
          </form>
        </Modal>
      )}
    </section>
  );
}

// --- Appearance: platform fonts + snowfall (root only) ------------------------------------
// Backend contract (RootAppearanceController): GET/POST /admin/root/fonts,
// POST /admin/root/fonts/{id}/activate|deactivate, DELETE .../{id},
// GET/PUT /admin/root/appearance. Upload/delete are step-up confirmed: a
// stale session answers 403 step_up_required and we retry with password.

type FontLang = 'bn' | 'en';

export function AppearanceSection() {
  const { t, locale, refreshSite } = useApp();
  const { isRoot, toast, confirm } = useConsole();
  const [fonts, setFonts] = useState<Record<FontLang, Rec[]>>({ bn: [], en: [] });
  const [defaults, setDefaults] = useState<Rec>({});
  const [snow, setSnow] = useState(false);
  const [density, setDensity] = useState<'light' | 'medium'>('light');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState('');
  const [names, setNames] = useState<Record<FontLang, string>>({ bn: '', en: '' });
  const [files, setFiles] = useState<Record<FontLang, File | null>>({ bn: null, en: null });
  // Backend cmap verdict from the last bn upload (name heuristic alone
  // cannot see a misnamed legacy font); cleared when a new file is picked.
  const [uploadAnsiWarn, setUploadAnsiWarn] = useState(false);
  const [stepUp, setStepUp] = useState<((password: string) => Promise<boolean>) | null>(null);
  const [password, setPassword] = useState('');
  const [passwordFailed, setPasswordFailed] = useState(false);

  const load = () => {
    setError(null); setLoading(true);
    Promise.all([
      api<Rec>('/admin/root/fonts'),
      api<Rec>('/admin/root/appearance'),
    ]).then(([fontRes, appRes]) => {
      const grouped = (fontRes.fonts ?? {}) as Rec;
      setFonts({
        bn: Array.isArray(grouped.bn) ? grouped.bn as Rec[] : [],
        en: Array.isArray(grouped.en) ? grouped.en as Rec[] : [],
      });
      setDefaults((fontRes.defaults ?? {}) as Rec);
      const appearance = unwrapRecord(appRes, 'appearance', 'data');
      setSnow(appearance.snowfall_enabled === true);
      setDensity(appearance.snowfall_density === 'medium' ? 'medium' : 'light');
    }).catch((e: unknown) => setError(e))
      .finally(() => setLoading(false));
  };
  useEffect(load, []);

  // Preview faces for every listed font (not just the active ones).
  // Each font goes in ITS OWN language slot: fontFaceCss stamps the
  // script unicode-range for that slot, so an English preview face
  // must not carry the Bengali range (or vice versa).
  useEffect(() => {
    const css = (['bn', 'en'] as FontLang[]).flatMap((lang) => fonts[lang].map((f) => {
      const family = safeFamily(f.family);
      const url = safeFontUrl(f.url);
      if (!family || !url) return '';
      const face = { family, url, format: str(f.format) || null, isDefault: false };
      const fallback = { family: 'Inter', url: null, format: null, isDefault: true };
      return fontFaceCss(lang === 'bn'
        ? { bn: face, en: fallback }
        : { bn: { ...fallback, family: 'Hind Siliguri' }, en: face });
    })).filter(Boolean).join('\n');
    let style = document.getElementById('ph-font-previews') as HTMLStyleElement | null;
    if (css) {
      if (!style) {
        style = document.createElement('style');
        style.id = 'ph-font-previews';
        document.head.appendChild(style);
      }
      style.textContent = css;
    } else if (style) style.remove();
    return () => { document.getElementById('ph-font-previews')?.remove(); };
  }, [fonts]);

  if (!isRoot) {
    return <EmptyState icon="lock" titleKey="adm.app.title" bodyKey="adm.app.rootOnly" />;
  }
  if (error) return <Unavailable error={error} onRetry={load} />;
  if (loading) return <Skeleton rows={4} variant="cards" />;

  /** Run a mutation; on step_up_required, ask for the password and retry. */
  const runStepUp = async (
    key: string,
    fn: (password?: string) => Promise<unknown>,
  ): Promise<boolean> => {
    setBusy(key);
    try {
      await fn();
      toast(t('common.doneOk'));
      setStepUp(null);
      load();
      await refreshSite();
      return true;
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') {
        setPasswordFailed(false);
        setStepUp(() => async (pw: string) => {
          setBusy(key);
          try {
            await fn(pw);
            toast(t('common.doneOk'));
            setStepUp(null);
            load();
            await refreshSite();
            return true;
          } catch (e2) {
            if (e2 instanceof ApiError && e2.code === 'step_up_required') {
              setPasswordFailed(true);
            } else {
              toast(e2 instanceof ApiError ? t(e2.messageKey) : t('common.error.body'), 'danger');
              setStepUp(null);
            }
            return false;
          } finally { setBusy(''); setPassword(''); }
        });
      } else {
        toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
      }
      return false;
    } finally { setBusy(''); }
  };

  const upload = (lang: FontLang) => {
    const file = files[lang];
    if (!file) return;
    void runStepUp(`upload-${lang}`, async (pw) => {
      const form = new FormData();
      form.append('language', lang);
      if (names[lang].trim()) form.append('name', names[lang].trim());
      form.append('font', file);
      if (pw) form.append('current_password', pw);
      const res = await api<Rec>('/admin/root/fonts',
        { method: 'POST', body: form, timeoutMs: 60_000 });
      const uploaded = (res.font ?? {}) as Rec;
      setUploadAnsiWarn(lang === 'bn' && uploaded.legacy_ansi_warning === true);
      setFiles((c) => ({ ...c, [lang]: null }));
      setNames((c) => ({ ...c, [lang]: '' }));
    });
  };

  const fontColumn = (lang: FontLang) => {
    const def = (defaults[lang] ?? {}) as Rec;
    const sampleKey = lang === 'bn' ? 'adm.app.sampleBn' : 'adm.app.sampleEn';
    return (
      <Panel titleKey={lang === 'bn' ? 'adm.app.bnFonts' : 'adm.app.enFonts'}>
        <p className="u-text-2 u-small u-mb-4">
          {t('adm.app.defaultFont', { name: lang === 'bn' ? 'Hind Siliguri' : 'Inter' })}
          {def.is_default === false && (
            <> · <Badge tone="success">{t('adm.app.activeNow')}: {str(def.name)}</Badge></>
          )}
        </p>
        {fonts[lang].length === 0
          ? <p className="u-text-2 u-small">{t('adm.app.noFonts')}</p>
          : (
            <div className="ds-list">
              {fonts[lang].map((f) => {
                const family = safeFamily(f.family) ?? undefined;
                const active = f.is_active === true;
                return (
                  <article key={str(f.id)} className="ds-list-row u-stack-2">
                    <p className="u-row">
                      <strong>{str(f.name)}</strong>
                      {active && <Badge tone="success" icon="checkCircle">{t('adm.app.activeNow')}</Badge>}
                      <span className="font-preview-meta">
                        {str(f.format).toUpperCase()} · {formatNumber(locale, Math.round(Number(f.size_bytes) / 1024))} KB
                      </span>
                    </p>
                    {/* Preview in the actual uploaded face; out-of-script
                        characters (e.g. the dash) fall to the platform stack. */}
                    <p className="font-preview" style={{ fontFamily: family ? `"${family}", var(--font)` : undefined }}>
                      {t(sampleKey)}
                    </p>
                    {lang === 'bn'
                      && (f.legacy_ansi_warning === true || looksLegacyAnsiFont(f.name)) && (
                      <div className="alert warn u-row" role="alert">
                        <Icon name="alert" size={18} />
                        <span>{t('adm.app.ansiWarning')}</span>
                      </div>
                    )}
                    <p className="u-row">
                      {active ? (
                        <Button variant="secondary" size="sm" icon="rotateCcw"
                          loading={busy === `deactivate-${str(f.id)}`}
                          onClick={() => void runStepUp(`deactivate-${str(f.id)}`,
                            () => api(`/admin/root/fonts/${str(f.id)}/deactivate`, { method: 'POST', body: {} }))}>
                          {t('adm.app.deactivate')}
                        </Button>
                      ) : (
                        <Button variant="secondary" size="sm" icon="check"
                          loading={busy === `activate-${str(f.id)}`}
                          onClick={() => void runStepUp(`activate-${str(f.id)}`,
                            () => api(`/admin/root/fonts/${str(f.id)}/activate`, { method: 'POST', body: {} }))}>
                          {t('adm.app.activate')}
                        </Button>
                      )}
                      <Button variant="danger" size="sm" icon="trash" disabled={active}
                        loading={busy === `delete-${str(f.id)}`}
                        onClick={async () => {
                          if (await confirm('adm.app.deleteFontConfirm')) {
                            void runStepUp(`delete-${str(f.id)}`, (pw) => api(
                              `/admin/root/fonts/${str(f.id)}`,
                              { method: 'DELETE', body: pw ? { current_password: pw } : {} },
                            ));
                          }
                        }}>
                        {t('common.delete')}
                      </Button>
                    </p>
                  </article>
                );
              })}
            </div>
          )}
        <div className="u-mt-4">
          <Field labelKey="adm.app.fontName">
            <input value={names[lang]} maxLength={120}
              onChange={(e) => setNames((c) => ({ ...c, [lang]: e.target.value }))} />
          </Field>
          <Field labelKey="adm.app.fontFile">
            <input type="file" accept=".woff2,.woff,.ttf,.otf"
              onChange={(e) => {
                if (lang === 'bn') setUploadAnsiWarn(false);
                setFiles((c) => ({ ...c, [lang]: e.target.files?.[0] ?? null }));
              }} />
          </Field>
          {lang === 'bn' && (uploadAnsiWarn
            || looksLegacyAnsiFont(names.bn)
            || looksLegacyAnsiFont(files.bn?.name)) && (
            <div className="alert warn u-row u-mb-4" role="alert">
              <Icon name="alert" size={18} />
              <span>{t('adm.app.ansiWarning')}</span>
            </div>
          )}
          <Button icon="upload" disabled={!files[lang]}
            loading={busy === `upload-${lang}`} onClick={() => upload(lang)}>
            {t('adm.app.upload')}
          </Button>
        </div>
      </Panel>
    );
  };

  const saveSnow = (enabled: boolean, dens: 'light' | 'medium') => {
    setSnow(enabled); setDensity(dens);
    void runStepUp('snow', () => api('/admin/root/appearance', {
      method: 'PUT',
      body: { snowfall_enabled: enabled, snowfall_density: dens },
    }));
  };

  return (
    <div className="u-stack-6">
      <Panel titleKey="adm.app.fontsTitle">
        <p className="u-text-2 u-small">{t('adm.app.fontsBody')}</p>
      </Panel>
      <div className="grid cols-2">
        {fontColumn('bn')}
        {fontColumn('en')}
      </div>
      <Panel titleKey="adm.app.snowTitle">
        <p className="u-text-2 u-small u-mb-4">{t('adm.app.snowBody')}</p>
        <div className="u-row u-mb-4">
          <Switch checked={snow} onChange={(v) => saveSnow(v, density)}
            label={t('adm.app.snowToggle')} />
          <strong>{t('adm.app.snowToggle')}</strong>
          <Icon name="snowflake" size={18} />
        </div>
        <Field labelKey="adm.app.snowDensity">
          <SegmentedControl value={density} ariaLabel={t('adm.app.snowDensity')}
            onChange={(v) => saveSnow(snow, v as 'light' | 'medium')}
            options={[
              { value: 'light', label: t('adm.app.snowLight') },
              { value: 'medium', label: t('adm.app.snowMedium') },
            ]} />
        </Field>
      </Panel>
      {stepUp && (
        <Modal open onClose={() => { setStepUp(null); setPasswordFailed(false); }}
          titleKey="adm.stepUp.title">
          <p className="u-text-2">{t('adm.stepUp.body')}</p>
          <form onSubmit={(e) => {
            e.preventDefault();
            if (password) { setPasswordFailed(false); void stepUp(password); }
          }}>
            <Field labelKey="auth.password"
              error={passwordFailed ? t('adm.stepUp.failed') : undefined}>
              <input type="password" required autoComplete="current-password"
                value={password} onChange={(e) => setPassword(e.target.value)} />
            </Field>
            <div className="u-row u-mt-4">
              <Button type="submit" icon="check" loading={busy !== ''}>
                {t('common.save')}
              </Button>
              <Button variant="secondary"
                onClick={() => { setStepUp(null); setPasswordFailed(false); }}>
                {t('common.cancel')}
              </Button>
            </div>
          </form>
        </Modal>
      )}
    </div>
  );
}
