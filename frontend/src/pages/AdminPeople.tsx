// Slice C people sections: users + inspector, admin management, permission
// matrix + presets, subscriptions admin, results admin.
import { useCallback, useEffect, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { formatNumber } from '../i18n/messages';
import {
  Avatar, Badge, Button, EmptyState, Field, Modal, Skeleton, StatusBadge,
} from '../components/ui';
import {
  DateCell, DetailModal, FormModal, NumCell, PersonCell, TableSection,
  Unavailable, prettyJson, statusOptions, useAction, useConsole, useOptions,
} from './AdminShared';
import type { FieldDef } from './AdminShared';

export const ALL_PERMISSIONS = [
  'manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters',
  'manage_questions', 'import_questions', 'manage_exams', 'view_results',
  'manage_students', 'manage_admins', 'manage_permissions', 'manage_plans',
  'view_orders', 'approve_payments', 'reject_payments', 'manage_vouchers',
  'manage_announcements', 'manage_support', 'view_analytics', 'manage_settings',
  'manage_policies', 'view_audit_logs', 'manage_backups', 'manage_email',
  'manage_reports', 'manage_subscriptions', 'manage_payment_accounts',
  'manage_maintenance', 'manage_security', 'manage_content',
] as const;

export const PERMISSION_GROUPS: { labelKey: MessageKey; keys: string[] }[] = [
  { labelKey: 'adm.perm.groupAcademic', keys: ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters', 'manage_questions', 'import_questions', 'manage_exams', 'view_results', 'manage_reports'] },
  { labelKey: 'adm.perm.groupPeople', keys: ['manage_students', 'manage_admins', 'manage_permissions', 'manage_subscriptions'] },
  { labelKey: 'adm.perm.groupMoney', keys: ['manage_plans', 'view_orders', 'approve_payments', 'reject_payments', 'manage_vouchers', 'manage_payment_accounts'] },
  { labelKey: 'adm.perm.groupComms', keys: ['manage_announcements', 'manage_support', 'manage_email', 'manage_content'] },
  { labelKey: 'adm.perm.groupOps', keys: ['view_analytics', 'manage_settings', 'manage_policies', 'view_audit_logs', 'manage_backups', 'manage_maintenance', 'manage_security'] },
];

export const PERMISSION_PRESETS: { labelKey: MessageKey; keys: string[] }[] = [
  { labelKey: 'adm.perm.presetContent', keys: ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters', 'manage_questions', 'import_questions', 'manage_exams', 'manage_reports', 'view_analytics'] },
  { labelKey: 'adm.perm.presetFinance', keys: ['view_orders', 'approve_payments', 'reject_payments', 'manage_plans', 'manage_vouchers', 'manage_payment_accounts', 'manage_subscriptions', 'view_analytics'] },
  { labelKey: 'adm.perm.presetSupport', keys: ['manage_students', 'manage_support', 'manage_announcements', 'manage_email', 'view_orders', 'manage_content'] },
  { labelKey: 'adm.perm.presetFull', keys: [...ALL_PERMISSIONS] },
  { labelKey: 'adm.perm.presetClear', keys: [] },
];

const permLabel = (key: string): MessageKey => `perm.${key}` as MessageKey;

// --- Grant subscription modal (shared by users + subscriptions) ---------------
export function GrantSubscriptionModal({ open, userId, onClose, onDone }: {
  open: boolean; userId?: string; onClose: () => void; onDone: () => void;
}) {
  const { t, locale } = useApp();
  const plans = useOptions('plans');
  const levels = useOptions('levels');
  const { run } = useAction();
  const fields: FieldDef[] = [
    ...(userId ? [] : [{ name: 'user_id', labelKey: 'adm.sub.userId', kind: 'number', required: true } as FieldDef]),
    { name: 'plan_id', labelKey: 'admin.plan', kind: 'select',
      options: plans.map((p) => ({ value: str(p.id), label: localized(p, 'name', locale) })) },
    { name: 'level_id', labelKey: 'adm.level', kind: 'select',
      options: levels.map((l) => ({ value: str(l.id), label: localized(l, 'name', locale) })) },
    { name: 'duration_days', labelKey: 'admin.durationDays', kind: 'number' },
    { name: 'starts_at', labelKey: 'common.startsAt', kind: 'datetime' },
    { name: 'note', labelKey: 'adm.note', kind: 'textarea' },
  ];
  return (
    <FormModal open={open} titleKey="adm.user.grantSub" fields={fields}
      initial={{ duration_days: 30 }} onClose={onClose} submitKey="adm.grant"
      onSubmit={async (payload) => {
        const body = { ...payload,
          user_id: userId ? Number(userId) : Number(payload.user_id),
          plan_id: payload.plan_id ? Number(payload.plan_id) : null,
          level_id: payload.level_id ? Number(payload.level_id) : null };
        const ok = await run(() => api('/admin/subscriptions', { method: 'POST', body }), 'common.doneOk');
        if (ok) onDone();
        return ok;
      }}>
      <p className="muted">{t('adm.sub.grantHint')}</p>
    </FormModal>
  );
}

// --- User inspector -------------------------------------------------------------
function UserInspector({ user, onClose }: { user: Rec; onClose: () => void }) {
  const { t, locale } = useApp();
  const { variant, can, confirm } = useConsole();
  const { run, busy } = useAction();
  const [notes, setNotes] = useState(str(user.admin_notes));
  const [granting, setGranting] = useState(false);
  const [subs, setSubs] = useState<Rec[] | null>(null);
  const [orders, setOrders] = useState<Rec[] | null>(null);
  const [results, setResults] = useState<Rec[] | null>(null);
  useEffect(() => {
    let live = true;
    const load = (path: string, set: (r: Rec[]) => void) =>
      api<unknown>(path).then((d) => { if (live) set(unwrapList(d).items); })
        .catch(() => { if (live) set([]); });
    if (can('manage_subscriptions')) void load(`/admin/subscriptions?user_id=${str(user.id)}&per_page=10`, setSubs);
    if (can('view_orders')) void load(`/admin/orders?q=${encodeURIComponent(str(user.email))}&per_page=10`, setOrders);
    if (can('view_results')) void load(`/admin/results?user_id=${str(user.id)}&per_page=10`, setResults);
    return () => { live = false; };
  }, [user.id, user.email, can]);
  const saveNotes = () => run(
    () => api(`/admin/users/${str(user.id)}`, { method: 'PUT', body: { admin_notes: notes } }),
    'common.savedOk');
  const revokeSessions = async () => {
    if (!(await confirm('common.confirmAction'))) return;
    await run(() => api(`/admin/users/${str(user.id)}/force-logout`,
      { method: 'POST', body: {} }), 'common.doneOk');
  };
  const miniList = (titleKey: MessageKey, rows: Rec[] | null, render: (r: Rec) => string) => rows && (
    <div style={{ marginTop: 14 }}>
      <h3>{t(titleKey)}</h3>
      {rows.length === 0 ? <p className="muted">{t('common.empty.title')}</p> : (
        <div className="row-list">
          {rows.map((r, i) => (
            <div key={str(r.id ?? i)} className="card" style={{ padding: 10, display: 'flex', gap: 10, alignItems: 'center' }}>
              <span style={{ flex: 1 }}>{render(r)}</span>
              <StatusBadge value={r.status} />
            </div>
          ))}
        </div>
      )}
    </div>
  );
  return (
    <Modal open onClose={onClose} wide titleKey="adm.user.inspector">
      <div style={{ display: 'flex', gap: 14, alignItems: 'center', flexWrap: 'wrap' }}>
        <Avatar name={str(user.name)} size={52} />
        <div style={{ flex: 1, minWidth: 200 }}>
          <strong style={{ fontSize: '1.15rem' }}>{str(user.name)}</strong>
          <p className="muted" style={{ margin: '2px 0' }}>{str(user.email)}{user.phone ? ` · ${str(user.phone)}` : ''}</p>
          <span className="row-actions">
            <StatusBadge value={user.role} /><StatusBadge value={user.status} />
            {user.ban_reason ? <Badge tone="danger">{str(user.ban_reason)}</Badge> : null}
          </span>
        </div>
        <span className="row-actions">
          {can('manage_subscriptions') && (
            <Button variant={variant} size="sm" icon="card" onClick={() => setGranting(true)}>
              {t('adm.user.grantSub')}
            </Button>
          )}
          {can('manage_security') && (
            <Button variant="danger" size="sm" icon="logout" loading={busy}
              onClick={() => void revokeSessions()}>{t('adm.user.revokeSessions')}</Button>
          )}
        </span>
      </div>
      <Field labelKey="adm.user.adminNotes">
        <textarea value={notes} rows={3} onChange={(e) => setNotes(e.target.value)} />
      </Field>
      <Button variant="secondary" size="sm" icon="check" loading={busy}
        onClick={() => void saveNotes()}>{t('common.save')}</Button>
      {miniList('adm.user.subs', subs, (r) => {
        const plan = (r.plan ?? {}) as Rec;
        return `${localized(plan, 'name', locale) || t('admin.plan')} · ${str(r.expires_at).slice(0, 10)}`;
      })}
      {miniList('adm.user.orders', orders, (r) => `${str(r.public_code ?? r.id)} · ${str(r.total_amount)}`)}
      {miniList('adm.user.attempts', results, (r) => `${str(r.mode)} · ${str(r.score)}/${str(r.max_score)}`)}
      <GrantSubscriptionModal open={granting} userId={str(user.id)}
        onClose={() => setGranting(false)} onDone={() => setGranting(false)} />
    </Modal>
  );
}

// --- Users ----------------------------------------------------------------------
export function UsersSection({ adminsOnly = false }: { adminsOnly?: boolean }) {
  const { t } = useApp();
  const { variant, can, isRoot, confirm } = useConsole();
  const { run } = useAction();
  const [editing, setEditing] = useState<Rec | null>(null);
  const [inspecting, setInspecting] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [assignEmail, setAssignEmail] = useState('');
  const [creating, setCreating] = useState(false);
  const [assignBusy, setAssignBusy] = useState(false);
  const { toast } = useConsole();

  const fields: FieldDef[] = [
    { name: 'name', labelKey: 'common.name', required: true },
    { name: 'phone', labelKey: 'common.phone' },
    { name: 'locale', labelKey: 'profile.locale', kind: 'select', options: [
      { value: 'bn', label: 'বাংলা' }, { value: 'en', label: 'English' }] },
    ...(can('manage_admins') ? [
      { name: 'role', labelKey: 'common.role', kind: 'select', options: [
        { value: 'student', labelKey: 'status.student' }, { value: 'admin', labelKey: 'status.admin' },
        ...(isRoot ? [{ value: 'root', labelKey: 'status.root' as const }] : []),
      ] } as FieldDef,
      { name: 'status', labelKey: 'common.status', kind: 'select',
        options: statusOptions(['active', 'suspended', 'banned']) } as FieldDef,
      { name: 'ban_reason', labelKey: 'adm.user.banReason' } as FieldDef,
      { name: 'restricted_until', labelKey: 'adm.user.restrictedUntil', kind: 'datetime' } as FieldDef,
    ] : []),
  ];

  const setStatus = (status: string) => async (rows: Rec[]) => {
    await api('/admin/users/bulk-status', { method: 'POST',
      body: { user_ids: rows.map((r) => num(r.id)), status } });
  };
  const setRole = async (row: Rec, role: string, reload: () => void) => {
    if (!(await confirm('common.confirmAction', { danger: role === 'root' }))) return;
    if (await run(() => api(`/admin/users/${str(row.id)}`, { method: 'PUT', body: { role } }),
      'common.doneOk')) reload();
  };
  const assignByEmail = async () => {
    setAssignBusy(true);
    try {
      const data = await api<unknown>(`/admin/users?q=${encodeURIComponent(assignEmail.trim())}&per_page=20`);
      const found = unwrapList(data).items.find(
        (u) => str(u.email).toLowerCase() === assignEmail.trim().toLowerCase());
      if (!found) { toast(t('adm.user.notFoundEmail'), 'danger'); return; }
      const ok = await run(() => api(`/admin/users/${str(found.id)}`,
        { method: 'PUT', body: { role: 'admin' } }), 'common.doneOk');
      if (ok) { setAssignEmail(''); setReloadKey((v) => v + 1); }
    } catch (e) {
      toast(t('common.error.body'), 'danger');
      void e;
    } finally { setAssignBusy(false); }
  };

  return (
    <div>
      {adminsOnly && can('manage_admins') && (
        <div className="card" style={{ marginBottom: 16 }}>
          <h3 style={{ marginTop: 0 }}>{t('adm.user.assignByEmail')}</h3>
          <p className="muted">{t('adm.user.assignHint')}</p>
          <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'end' }}>
            <label className="field" style={{ flex: '1 1 260px', marginBottom: 0 }}>
              <span>{t('common.email')}</span>
              <input type="email" value={assignEmail} onChange={(e) => setAssignEmail(e.target.value)} />
            </label>
            <Button variant={variant} icon="userCog" loading={assignBusy}
              disabled={!assignEmail.includes('@')} onClick={() => void assignByEmail()}>
              {t('adm.user.promote')}
            </Button>
          </div>
        </div>
      )}
      <TableSection endpoint="/admin/users" searchParam="q" emptyIcon="users"
        exportType="users" reloadKey={reloadKey} dateRange
        extraParams={adminsOnly ? { role: 'admin' } : undefined}
        filters={adminsOnly ? [
          { param: 'status', labelKey: 'common.status', options: statusOptions(['active', 'suspended', 'banned']) },
        ] : [
          { param: 'role', labelKey: 'common.role', options: [
            { value: 'student', labelKey: 'status.student' }, { value: 'admin', labelKey: 'status.admin' },
            { value: 'root', labelKey: 'status.root' }] },
          { param: 'status', labelKey: 'common.status', options: statusOptions(['active', 'suspended', 'banned']) },
        ]}
        toolbar={(
          <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>
            {t('adm.users.create')}
          </Button>
        )}
        columns={[
          { key: 'name', labelKey: 'common.name', render: (r) => (
            <span style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
              <Avatar name={str(r.name)} size={34} />
              <PersonCell rec={r} />
            </span>) },
          { key: 'phone', labelKey: 'common.phone' },
          { key: 'role', labelKey: 'common.role' },
          { key: 'status', labelKey: 'common.status' },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        bulk={can('manage_admins') ? [
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: setStatus('active') },
          { labelKey: 'status.suspended', icon: 'ban', danger: true, run: setStatus('suspended') },
          { labelKey: 'status.banned', icon: 'shieldAlert', danger: true, run: setStatus('banned') },
        ] : []}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => setInspecting(row)}>
              {t('adm.user.inspector')}
            </Button>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>
              {t('common.edit')}
            </Button>
            {can('manage_admins') && row.role === 'student' && (
              <Button variant="secondary" size="sm" icon="userCog"
                onClick={() => void setRole(row, 'admin', reload)}>{t('adm.user.promote')}</Button>
            )}
            {can('manage_admins') && row.role === 'admin' && (
              <Button variant="secondary" size="sm" icon="user"
                onClick={() => void setRole(row, 'student', reload)}>{t('adm.user.demote')}</Button>
            )}
            {isRoot && row.role === 'admin' && (
              <Button variant="root" size="sm" icon="crown"
                onClick={() => void setRole(row, 'root', reload)}>{t('adm.user.makeRoot')}</Button>
            )}
          </>
        )} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)}
        onSubmit={async (payload) => {
          const ok = await run(() => api(`/admin/users/${str(editing?.id)}`,
            { method: 'PUT', body: payload }), 'common.savedOk');
          if (ok) { setEditing(null); setReloadKey((v) => v + 1); }
          return ok;
        }} />
      <FormModal open={creating} titleKey="adm.users.create" fields={[
        { name: 'name', labelKey: 'common.name', required: true },
        { name: 'email', labelKey: 'common.email', kind: 'email', required: true },
        { name: 'phone', labelKey: 'common.phone' },
        { name: 'locale', labelKey: 'profile.locale', kind: 'select', options: [
          { value: 'bn', label: 'বাংলা' }, { value: 'en', label: 'English' }] },
        ...(can('manage_admins') ? [{ name: 'role', labelKey: 'common.role', kind: 'select',
          options: [{ value: 'student', labelKey: 'status.student' },
            { value: 'admin', labelKey: 'status.admin' }] } as FieldDef] : []),
      ]} initial={{ locale: 'bn', role: 'student' }}
        onClose={() => setCreating(false)}
        onSubmit={async (payload) => {
          const ok = await run(() => api('/admin/users', { method: 'POST', body: payload }),
            'common.doneOk');
          if (ok) { setCreating(false); setReloadKey((v) => v + 1); }
          return ok;
        }} />
      {inspecting && <UserInspector user={inspecting} onClose={() => setInspecting(null)} />}
    </div>
  );
}

// --- Permission matrix ------------------------------------------------------------
export function PermissionsSection() {
  const { t, locale } = useApp();
  const { toast } = useConsole();
  const [admins, setAdmins] = useState<Rec[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [grants, setGrants] = useState<Record<string, Set<string>>>({});
  const [saving, setSaving] = useState<string | null>(null);
  const [serverPresets, setServerPresets] = useState<Rec>({});
  useEffect(() => {
    api<Rec>('/admin/permission-presets')
      .then((d) => setServerPresets((d.data ?? {}) as Rec)).catch(() => undefined);
  }, []);
  const applyServerPreset = async (admin: Rec, key: string) => {
    setSaving(str(admin.id));
    try {
      await api(`/admin/users/${str(admin.id)}/permission-preset`,
        { method: 'POST', body: { preset: key } });
      toast(t('adm.perm.savedFor', { name: str(admin.name) }));
      await load();
    } catch { toast(t('common.error.body'), 'danger'); }
    finally { setSaving(null); }
  };

  const load = useCallback(async () => {
    setError(null);
    try {
      const [adminData, rootData] = await Promise.all([
        api<unknown>('/admin/users?role=admin&per_page=50'),
        api<unknown>('/admin/users?role=root&per_page=50').catch(() => ({ data: [] })),
      ]);
      const rows = [...unwrapList(rootData).items, ...unwrapList(adminData).items];
      setAdmins(rows);
      const next: Record<string, Set<string>> = {};
      await Promise.all(rows.filter((r) => r.role !== 'root').map(async (r) => {
        try {
          const data = await api<Rec>(`/admin/users/${str(r.id)}/permissions`);
          const perms = Array.isArray(data.permissions) ? data.permissions.map(str) : [];
          next[str(r.id)] = new Set(perms);
        } catch { next[str(r.id)] = new Set(); }
      }));
      setGrants(next);
    } catch (e) { setError(e); }
  }, []);
  useEffect(() => { void load(); }, [load]);

  const save = async (admin: Rec, keys: Set<string>) => {
    setSaving(str(admin.id));
    try {
      await api(`/admin/users/${str(admin.id)}/permissions`,
        { method: 'PUT', body: { permissions: [...keys] } });
      setGrants((cur) => ({ ...cur, [str(admin.id)]: keys }));
      toast(t('adm.perm.savedFor', { name: str(admin.name) }));
    } catch {
      toast(t('common.error.body'), 'danger');
      void load();
    } finally { setSaving(null); }
  };
  const toggle = (admin: Rec, key: string, on: boolean) => {
    const next = new Set(grants[str(admin.id)] ?? []);
    if (on) next.add(key); else next.delete(key);
    void save(admin, next);
  };

  if (error) return <Unavailable error={error} onRetry={() => void load()} />;
  if (!admins) return <Skeleton rows={4} variant="table" />;
  if (!admins.length) return <EmptyState icon="key" />;
  return (
    <div>
      <p className="muted">{t('adm.perm.matrixHint')}</p>
      {admins.map((admin) => {
        const isRootRow = admin.role === 'root';
        const mine = grants[str(admin.id)] ?? new Set<string>();
        return (
          <section key={str(admin.id)} className="card" style={{ marginBottom: 16 }}>
            <div style={{ display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap' }}>
              <Avatar name={str(admin.name)} size={40} />
              <div style={{ flex: 1, minWidth: 180 }}>
                <strong>{str(admin.name)}</strong>
                <p className="muted" style={{ margin: '2px 0' }}>{str(admin.email)}</p>
              </div>
              <StatusBadge value={admin.role} />
              {isRootRow
                ? <Badge tone="warning" icon="crown">{t('adm.perm.rootFixed')}</Badge>
                : <Badge tone="accent">{t('common.total', { count: formatNumber(locale, mine.size) })}</Badge>}
              {saving === str(admin.id) && <span className="spinner" aria-hidden="true" />}
            </div>
            {!isRootRow && (
              <>
                <div className="row-actions" style={{ margin: '12px 0' }}>
                  <span className="muted"><strong>{t('adm.perm.preset')}:</strong></span>
                  {Object.entries(serverPresets).map(([key, preset]) => (
                    <Button key={key} variant="secondary" size="sm"
                      onClick={() => void applyServerPreset(admin, key)}>
                      {localized(preset as Rec, 'name', locale) || key}
                    </Button>
                  ))}
                  {PERMISSION_PRESETS.map((preset) => (
                    <Button key={preset.labelKey} variant="secondary" size="sm"
                      onClick={() => void save(admin, new Set(preset.keys))}>
                      {t(preset.labelKey)}
                    </Button>
                  ))}
                </div>
                {PERMISSION_GROUPS.map((group) => (
                  <div key={group.labelKey} style={{ marginTop: 10 }}>
                    <h4 style={{ margin: '0 0 6px' }}>{t(group.labelKey)}</h4>
                    <div className="perm-grid">
                      {group.keys.map((key) => (
                        <label key={key} className="perm-item">
                          <input type="checkbox" checked={mine.has(key)}
                            onChange={(e) => toggle(admin, key, e.target.checked)} />
                          {t(permLabel(key))}
                        </label>
                      ))}
                    </div>
                  </div>
                ))}
              </>
            )}
          </section>
        );
      })}
    </div>
  );
}

// --- Subscriptions ------------------------------------------------------------------
export function SubscriptionsSection() {
  const { t, locale } = useApp();
  const { variant, confirm } = useConsole();
  const { run } = useAction();
  const plans = useOptions('plans');
  const levels = useOptions('levels');
  const [granting, setGranting] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const [extendFor, setExtendFor] = useState<Rec | null>(null);
  const act = async (row: Rec, action: string, body: Rec, reload: () => void, danger = false) => {
    if (danger && !(await confirm('common.confirmAction'))) return;
    if (await run(() => api(`/admin/subscriptions/${str(row.id)}/${action}`,
      { method: 'POST', body }), 'common.doneOk')) reload();
  };
  return (
    <div>
      <TableSection endpoint="/admin/subscriptions" searchParam="q" emptyIcon="receipt"
        exportType="subscriptions" reloadKey={reloadKey} dateRange
        filters={[
          { param: 'status', labelKey: 'common.status', options: statusOptions(['active', 'expired', 'cancelled']) },
          { param: 'plan_id', labelKey: 'admin.plan',
            options: plans.map((p) => ({ value: str(p.id), label: localized(p, 'name', locale) })) },
          { param: 'level_id', labelKey: 'adm.level',
            options: levels.map((l) => ({ value: str(l.id), label: localized(l, 'name', locale) })) },
          { param: 'expiring_days', labelKey: 'adm.sub.expiring', options: [{ value: '7', label: '7' }] },
        ]}
        toolbar={(
          <Button variant={variant} size="sm" icon="plus" onClick={() => setGranting(true)}>
            {t('adm.user.grantSub')}
          </Button>
        )}
        columns={[
          { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'plan', labelKey: 'admin.plan', render: (r) => {
            const plan = (r.plan ?? {}) as Rec;
            const level = (r.level ?? {}) as Rec;
            return localized(plan, 'name', locale) || localized(level, 'name', locale) || '—';
          } },
          { key: 'status', labelKey: 'common.status' },
          { key: 'source', labelKey: 'adm.sub.source' },
          { key: 'starts_at', labelKey: 'common.startsAt', render: (r) => <DateCell value={r.starts_at} /> },
          { key: 'expires_at', labelKey: 'common.expiresAt', sort: 'expires_at', render: (r) => <DateCell value={r.expires_at} /> },
        ]}
        bulk={[
          { labelKey: 'adm.revoke', icon: 'ban', danger: true, run: async (rows) => {
            for (const r of rows) await api(`/admin/subscriptions/${str(r.id)}/cancel`, { method: 'POST', body: {} });
          } },
          { labelKey: 'adm.reactivate', icon: 'refresh', run: async (rows) => {
            for (const r of rows) await api(`/admin/subscriptions/${str(r.id)}/reactivate`, { method: 'POST', body: { days: 30 } });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="clock" onClick={() => setExtendFor(row)}>
              {t('adm.extend')}
            </Button>
            {row.status !== 'cancelled' && (
              <Button variant="danger" size="sm" icon="ban"
                onClick={() => void act(row, 'cancel', {}, reload, true)}>{t('adm.revoke')}</Button>
            )}
            {row.status === 'cancelled' && (
              <Button variant="secondary" size="sm" icon="refresh"
                onClick={() => void act(row, 'reactivate', { days: 30 }, reload)}>{t('adm.reactivate')}</Button>
            )}
          </>
        )} />
      <GrantSubscriptionModal open={granting} onClose={() => setGranting(false)}
        onDone={() => { setGranting(false); setReloadKey((v) => v + 1); }} />
      <FormModal open={!!extendFor} titleKey="adm.extend" initial={{ days: 30 }}
        fields={[
          { name: 'days', labelKey: 'adm.days', kind: 'number', required: true },
          { name: 'note', labelKey: 'adm.note' },
        ]}
        onClose={() => setExtendFor(null)} submitKey="adm.extend"
        onSubmit={async (payload) => {
          const ok = await run(() => api(`/admin/subscriptions/${str(extendFor?.id)}/extend`,
            { method: 'POST', body: payload }), 'common.doneOk');
          if (ok) { setExtendFor(null); setReloadKey((v) => v + 1); }
          return ok;
        }} />
    </div>
  );
}

// --- Results admin ---------------------------------------------------------------------
export function ResultsSection() {
  const { t, locale } = useApp();
  const { run } = useAction();
  const [detail, setDetail] = useState<Rec | null>(null);
  const [attempt, setAttempt] = useState<Rec | null>(null);
  const [invalidateFor, setInvalidateFor] = useState<{ row: Rec; reload: () => void } | null>(null);
  const [reloadKey] = useState(0);
  const openDetail = async (row: Rec) => {
    setDetail(row); setAttempt(null);
    try {
      const data = await api<Rec>(`/admin/results/${str(row.id)}`);
      setAttempt(unwrapRecord(data, 'attempt', 'result'));
    } catch { setAttempt(null); }
  };
  const invalidate = (row: Rec, reload: () => void) => setInvalidateFor({ row, reload });
  const regrade = async (row: Rec, reload: () => void) => {
    if (await run(() => api(`/admin/results/${str(row.id)}/regrade`,
      { method: 'POST', body: {} }), 'common.doneOk')) reload();
  };
  const questions = attempt && Array.isArray(attempt.questions) ? attempt.questions as Rec[] : [];
  return (
    <div>
      <TableSection endpoint="/admin/results" searchParam="q" emptyIcon="trophy"
        exportType="results" reloadKey={reloadKey} dateRange
        filters={[
          { param: 'status', labelKey: 'common.status',
            options: statusOptions(['in_progress', 'submitted', 'graded', 'expired', 'abandoned', 'invalidated']) },
          { param: 'mode', labelKey: 'adm.result.mode', options: [
            { value: 'practice', labelKey: 'status.practice' }, { value: 'adhoc', labelKey: 'status.adhoc' },
            { value: 'scheduled', labelKey: 'status.scheduled' }, { value: 'model_test', labelKey: 'status.model_test' }] },
        ]}
        columns={[
          { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'exam', labelKey: 'admin.exams', render: (r) => {
            const exam = (r.exam ?? {}) as Rec;
            return localized(exam, 'title', locale) || str(r.mode);
          } },
          { key: 'mode', labelKey: 'adm.result.mode' },
          { key: 'score', labelKey: 'adm.result.score', sort: 'score',
            render: (r) => <span className="num">{str(r.score)}/{str(r.max_score)}</span> },
          { key: 'score_percent', labelKey: 'adm.result.percent',
            render: (r) => <span className="num">{str(r.score_percent)}%</span> },
          { key: 'status', labelKey: 'common.status' },
          { key: 'submitted_at', labelKey: 'adm.result.submittedAt', sort: 'submitted_at',
            render: (r) => <DateCell value={r.submitted_at} /> },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => void openDetail(row)}>
              {t('adm.result.review')}
            </Button>
            <Button variant="secondary" size="sm" icon="refresh" onClick={() => void regrade(row, reload)}>
              {t('adm.result.regrade')}
            </Button>
            {row.status !== 'invalidated' && (
              <Button variant="danger" size="sm" icon="ban" onClick={() => void invalidate(row, reload)}>
                {t('adm.result.invalidate')}
              </Button>
            )}
          </>
        )} />
      <DetailModal open={!!detail} titleKey="adm.result.review" onClose={() => setDetail(null)}
        rows={detail ? [
          ['adm.result.score', `${str(detail.score)}/${str(detail.max_score)} (${str(detail.score_percent)}%)`],
          ['adm.dash.correct', <NumCell value={detail.correct_count} />],
          ['result.wrong', <NumCell value={detail.wrong_count} />],
          ['result.skipped', <NumCell value={detail.skipped_count} />],
          ['common.status', <StatusBadge value={detail.status} />],
          ['adm.reason', str(detail.invalidation_reason)],
          ['adm.result.review', questions.length ? (
            <div className="row-list">
              {questions.slice(0, 50).map((q, i) => (
                <div key={str(q.id ?? i)} style={{ padding: '6px 0', borderBottom: '1px solid var(--border-hairline)' }}>
                  <strong>{formatNumber(locale, i + 1)}.</strong>{' '}
                  {localized(q, 'body', locale)}
                  <span className="muted" style={{ display: 'block', fontSize: '.88em' }}>
                    {prettyJson(q.awarded_marks ?? q.marks_awarded)}
                  </span>
                </div>
              ))}
            </div>
          ) : t('common.empty.title')],
        ] : []} />
      <FormModal open={!!invalidateFor} titleKey="adm.result.invalidate" fields={[
        { name: 'reason', labelKey: 'adm.reason', kind: 'textarea', required: true },
      ]} initial={{}}
        onClose={() => setInvalidateFor(null)}
        onSubmit={async (payload) => {
          const target = invalidateFor;
          if (!target) return false;
          const ok = await run(() => api(`/admin/results/${str(target.row.id)}/invalidate`,
            { method: 'POST', body: { reason: str(payload.reason) } }), 'common.doneOk');
          if (ok) { setInvalidateFor(null); target.reload(); }
          return ok;
        }} />
    </div>
  );
}
