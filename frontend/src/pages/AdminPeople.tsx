// Slice C people sections: users + inspector, admin management, permission
// matrix + presets, subscriptions admin, results admin.
import { useCallback, useEffect, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { formatMoney, localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { formatNumber } from '../i18n/messages';
import {
  Avatar, Badge, Button, EmptyState, Field, MathText, Modal, SegmentedControl, Skeleton,
  StatusBadge,
} from '../components/ui';
import {
  DateCell, DetailModal, FormModal, NumCell, Panel, PersonCell, ScopePicker, Subline,
  TableSection, Unavailable, prettyJson, statusOptions, useAction, useConsole, useOptions,
} from './AdminShared';
import type { FieldDef } from './AdminShared';
import { BulkImportButton } from '../components/bulk-import';
import {
  emptyScope, planNameWithScope, planScopeLabel, scopePayload, scopeSelectionError,
} from '../lib/plans';
import type { ScopeSelection } from '../lib/plans';

export const ALL_PERMISSIONS = [
  'manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters',
  'manage_questions', 'import_questions', 'manage_exams', 'view_results',
  'manage_results', 'manage_students', 'manage_admins', 'manage_permissions',
  'manage_plans', 'view_orders', 'approve_payments', 'reject_payments',
  'manage_vouchers', 'manage_announcements', 'manage_support', 'view_analytics',
  'manage_settings', 'manage_policies', 'view_audit_logs', 'manage_backups',
  'manage_email', 'manage_reports', 'manage_subscriptions',
  'manage_payment_accounts', 'manage_maintenance', 'manage_security',
  'manage_content',
] as const;

export const PERMISSION_GROUPS: { labelKey: MessageKey; keys: string[] }[] = [
  { labelKey: 'adm.perm.groupAcademic', keys: ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters', 'manage_questions', 'import_questions', 'manage_exams', 'view_results', 'manage_results', 'manage_reports'] },
  { labelKey: 'adm.perm.groupPeople', keys: ['manage_students', 'manage_admins', 'manage_permissions', 'manage_subscriptions'] },
  { labelKey: 'adm.perm.groupMoney', keys: ['manage_plans', 'view_orders', 'approve_payments', 'reject_payments', 'manage_vouchers', 'manage_payment_accounts'] },
  { labelKey: 'adm.perm.groupComms', keys: ['manage_announcements', 'manage_support', 'manage_email', 'manage_content'] },
  { labelKey: 'adm.perm.groupOps', keys: ['view_analytics', 'manage_settings', 'manage_policies', 'view_audit_logs', 'manage_backups', 'manage_maintenance', 'manage_security'] },
];

/** Preset keys mirror the backend catalogue (AdminOpsController::presets)
 *  plus full_admin / read_only / clear, which travel as explicit
 *  permission lists so they work even before the backend learns them. */
export const PERMISSION_PRESETS: { key: string; labelKey: MessageKey; keys: string[] }[] = [
  { key: 'support_agent', labelKey: 'adm.perm.presetSupport', keys: ['manage_support', 'manage_students'] },
  { key: 'content_editor', labelKey: 'adm.perm.presetContent', keys: ['manage_questions', 'manage_subjects', 'manage_chapters', 'manage_content', 'import_questions'] },
  { key: 'exam_manager', labelKey: 'adm.perm.presetExam', keys: ['manage_exams', 'manage_questions', 'view_results', 'manage_results', 'view_analytics'] },
  { key: 'finance', labelKey: 'adm.perm.presetFinance', keys: ['view_orders', 'approve_payments', 'reject_payments', 'manage_subscriptions', 'manage_vouchers'] },
  { key: 'ops', labelKey: 'adm.perm.presetOps', keys: ['manage_settings', 'manage_maintenance', 'manage_backups', 'manage_email', 'manage_security', 'view_analytics'] },
  { key: 'read_only', labelKey: 'adm.perm.presetReadOnly', keys: ['view_results', 'view_orders', 'view_analytics', 'view_audit_logs'] },
  { key: 'full_admin', labelKey: 'adm.perm.presetFull', keys: [...ALL_PERMISSIONS] },
  { key: 'clear', labelKey: 'adm.perm.presetClear', keys: [] },
];

/** Presets the backend already knows by name; others send explicit keys. */
const BACKEND_PRESET_KEYS = new Set(
  ['support_agent', 'content_editor', 'exam_manager', 'finance', 'ops']);

export function presetPayload(presetKey: string): Rec {
  const preset = PERMISSION_PRESETS.find((p) => p.key === presetKey);
  if (preset && BACKEND_PRESET_KEYS.has(presetKey)) return { preset: presetKey };
  return { permissions: preset ? [...preset.keys] : [] };
}

/** Granted count from a user row (root implicitly holds all 31). */
export function permissionCount(row: Rec): number {
  if (row.role === 'root') return ALL_PERMISSIONS.length;
  const held = Array.isArray(row.permissions) ? row.permissions.map(str) : [];
  return held.filter((k) => (ALL_PERMISSIONS as readonly string[]).includes(k)).length;
}

/** Inspector orders are always scoped to the inspected user — never global. */
export const inspectorOrdersPath = (userId: unknown): string =>
  `/admin/orders?user_id=${encodeURIComponent(str(userId))}&per_page=10`;

const permLabel = (key: string): MessageKey => `perm.${key}` as MessageKey;

// --- Permission matrix (shared: Admin Management modal + Permissions section) ---
function PermissionMatrix({ selected, onChange, readOnly }: {
  selected: Set<string>; onChange: (next: Set<string>) => void; readOnly?: boolean;
}) {
  const { t } = useApp();
  const [query, setQuery] = useState('');
  const q = query.trim().toLowerCase();
  const matches = (key: string) => !q
    || key.includes(q) || t(permLabel(key)).toLowerCase().includes(q);
  return (
    <div>
      <label className="u-stack-2">
        <span className="u-meta">{t('adm.perm.search')}</span>
        <input className="input" type="search" value={query}
          placeholder={t('adm.perm.search')}
          onChange={(e) => setQuery(e.target.value)} />
      </label>
      {PERMISSION_GROUPS.map((group) => {
        const keys = group.keys.filter(matches);
        if (!keys.length) return null;
        return (
          <div key={group.labelKey} className="u-mt-4">
            <h4 className="u-meta">{t(group.labelKey)}</h4>
            <div className="perm-grid u-mt-2">
              {keys.map((key) => (
                <label key={key} className="perm-item">
                  <input type="checkbox" checked={selected.has(key)} disabled={readOnly}
                    onChange={(e) => {
                      const next = new Set(selected);
                      if (e.target.checked) next.add(key); else next.delete(key);
                      onChange(next);
                    }} />
                  {t(permLabel(key))}
                </label>
              ))}
            </div>
          </div>
        );
      })}
    </div>
  );
}

function PresetButtons({ onPick, includeClear = true }: {
  onPick: (presetKey: string) => void; includeClear?: boolean;
}) {
  const { t } = useApp();
  return (
    <div className="u-row u-mt-3">
      <span className="u-text-2"><strong>{t('adm.perm.preset')}:</strong></span>
      {PERMISSION_PRESETS.filter((preset) => includeClear || preset.key !== 'clear')
        .map((preset) => (
          <Button key={preset.key} variant="secondary" size="sm"
            onClick={() => onPick(preset.key)}>{t(preset.labelKey)}</Button>
        ))}
    </div>
  );
}

/** Per-admin permission editor. Root is fixed (all 31); editing needs
 *  manage_permissions (or root) and never applies to oneself — the
 *  backend rejects self-edits and step-up may demand current_password. */
export function AdminPermissionsModal({ admin, onClose, onSaved }: {
  admin: Rec; onClose: () => void; onSaved: () => void;
}) {
  const { t, locale, me } = useApp();
  const { can, isRoot, confirm, toast } = useConsole();
  const isRootRow = admin.role === 'root';
  const isSelf = !!me && str(me.user.id) === str(admin.id);
  const editable = !isRootRow && !isSelf && (isRoot || can('manage_permissions'));
  const [selected, setSelected] = useState<Set<string> | null>(null);
  const [password, setPassword] = useState('');
  const [needPassword, setNeedPassword] = useState(false);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    let live = true;
    if (isRootRow) { setSelected(new Set(ALL_PERMISSIONS)); return; }
    if (Array.isArray(admin.permissions)) {
      setSelected(new Set(admin.permissions.map(str)
        .filter((k) => (ALL_PERMISSIONS as readonly string[]).includes(k))));
      return;
    }
    api<Rec>(`/admin/users/${str(admin.id)}/permissions`)
      .then((d) => {
        if (!live) return;
        const perms = Array.isArray(d.permissions) ? d.permissions.map(str) : [];
        setSelected(new Set(perms));
      })
      .catch(() => { if (live) setSelected(new Set()); });
    return () => { live = false; };
  }, [admin.id, admin.permissions, isRootRow]);
  const save = async () => {
    if (!selected || busy) return;
    if (!(await confirm('adm.perm.confirmSave',
      { params: { name: str(admin.name) }, confirmKey: 'common.save' }))) return;
    setBusy(true);
    try {
      await api(`/admin/users/${str(admin.id)}/permissions`, {
        method: 'PUT',
        body: { permissions: [...selected],
          ...(password ? { current_password: password } : {}) },
      });
      toast(t('adm.perm.savedFor', { name: str(admin.name) }));
      onSaved(); onClose();
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') {
        setNeedPassword(true);
        toast(t('error.stepUpRequired'), 'warning');
      } else {
        toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
      }
    } finally { setBusy(false); setPassword(''); }
  };
  return (
    <Modal open onClose={onClose} wide titleKey="adm.perm.button">
      <div className="u-row">
        <Avatar name={str(admin.name)} size={40}
          src={str(admin.avatar_url) || null} />
        <div className="u-grow">
          <strong>{t('adm.perm.title', { name: str(admin.name) })}</strong>
          <Subline>{str(admin.email)}</Subline>
        </div>
        <StatusBadge value={admin.role} />
        {selected && (
          <Badge tone={selected.size === 0 ? 'danger' : 'accent'}>
            {t('adm.perm.grantedCount', {
              count: formatNumber(locale, selected.size),
              total: formatNumber(locale, ALL_PERMISSIONS.length) })}
          </Badge>
        )}
      </div>
      {isRootRow && (
        <div className="alert info u-mt-3" role="status">
          <span className="root-dot" aria-hidden="true" />{t('adm.perm.rootFixed')}
        </div>
      )}
      {!isRootRow && isSelf && (
        <p className="u-text-2 u-small u-mt-3">{t('adm.perm.selfNote')}</p>
      )}
      {!isRootRow && !editable && !isSelf && (
        <p className="u-text-2 u-small u-mt-3">{t('adm.perm.readOnly')}</p>
      )}
      {selected === null ? <Skeleton rows={4} variant="table" /> : (
        <>
          {editable && (
            <PresetButtons onPick={(key) => {
              const preset = PERMISSION_PRESETS.find((p) => p.key === key);
              setSelected(new Set(preset?.keys ?? []));
            }} />
          )}
          <PermissionMatrix selected={selected} readOnly={!editable}
            onChange={setSelected} />
        </>
      )}
      {editable && (
        <>
          <Field labelKey="auth.password"
            error={needPassword ? t('adm.stepUp.failed') : undefined}>
            <input type="password" autoComplete="current-password" value={password}
              onChange={(e) => setPassword(e.target.value)} />
          </Field>
          <p className="u-text-2 u-small">{t('adm.perm.passwordHint')}</p>
          <div className="u-row u-mt-4">
            <Button variant="primary" icon="check" loading={busy}
              disabled={selected === null} onClick={() => void save()}>
              {t('common.save')}
            </Button>
            <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
          </div>
        </>
      )}
    </Modal>
  );
}

/** Grant-admin preset chooser: role + permissions land atomically, so a
 *  freshly granted admin never sits at zero permissions. Default support. */
function GrantAdminModal({ onClose, onConfirm }: {
  onClose: () => void;
  onConfirm: (presetKey: string, password: string) => Promise<void>;
}) {
  const { t } = useApp();
  const { toast } = useConsole();
  const [preset, setPreset] = useState('support_agent');
  const [password, setPassword] = useState('');
  const [needPassword, setNeedPassword] = useState(false);
  const [busy, setBusy] = useState(false);
  const submit = async () => {
    if (busy) return;
    setBusy(true);
    try {
      await onConfirm(preset, password);
      onClose();
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') {
        setNeedPassword(true);
        toast(t('error.stepUpRequired'), 'warning');
      } else {
        toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
      }
    } finally { setBusy(false); setPassword(''); }
  };
  return (
    <Modal open onClose={onClose} titleKey="adm.perm.grantTitle">
      <p className="u-text-2 u-small u-mb-4">{t('adm.perm.grantHint')}</p>
      <div className="ds-list" role="radiogroup" aria-label={t('adm.perm.preset')}>
        {PERMISSION_PRESETS.filter((p) => p.key !== 'clear').map((p) => (
          <label key={p.key} className="ds-list-row perm-item">
            <input type="radio" name="grant-preset" value={p.key}
              checked={preset === p.key} onChange={() => setPreset(p.key)} />
            <span className="u-grow">{t(p.labelKey)}</span>
            <Badge tone="neutral">
              {t('adm.perm.grantedCount', {
                count: p.keys.length, total: ALL_PERMISSIONS.length })}
            </Badge>
          </label>
        ))}
      </div>
      <Field labelKey="auth.password"
        error={needPassword ? t('adm.stepUp.failed') : undefined}>
        <input type="password" autoComplete="current-password" value={password}
          onChange={(e) => setPassword(e.target.value)} />
      </Field>
      <p className="u-text-2 u-small">{t('adm.perm.passwordHint')}</p>
      <div className="u-row u-mt-4">
        <Button variant="primary" icon="userCog" loading={busy}
          onClick={() => void submit()}>{t('adm.perm.grantConfirm')}</Button>
        <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
      </div>
    </Modal>
  );
}

// --- Grant subscription modal (shared by users + subscriptions) ---------------
export interface GrantInput {
  userId: string;
  mode: 'plan' | 'custom';
  planId: string;
  scope: ScopeSelection;
  durationDays: string;
  startsAt: string;
  note: string;
}

/** Grant body: a plan (its scope/duration apply) OR custom coverage
 *  (scope_type/track_id/level_ids + duration). Error = i18n key. */
export function buildGrantBody(input: GrantInput):
  { body: Rec; error: null } | { body: null; error: MessageKey } {
  if (!input.userId || !(Number(input.userId) > 0)) {
    return { body: null, error: 'common.required' };
  }
  const duration = input.durationDays.trim() ? Number(input.durationDays) : null;
  const base: Rec = {
    user_id: Number(input.userId),
    ...(input.startsAt ? { starts_at: new Date(input.startsAt).toISOString() } : {}),
    ...(input.note.trim() ? { note: input.note.trim() } : {}),
  };
  if (input.mode === 'plan') {
    if (!input.planId) return { body: null, error: 'adm.sub.errPlan' };
    return {
      body: { ...base, plan_id: Number(input.planId),
        ...(duration !== null && duration > 0 ? { duration_days: duration } : {}) },
      error: null,
    };
  }
  const scopeError = scopeSelectionError(input.scope);
  if (scopeError === 'track') return { body: null, error: 'adm.scope.errTrack' };
  if (scopeError === 'levels') return { body: null, error: 'adm.scope.errLevels' };
  if (duration === null || !(duration > 0)) {
    return { body: null, error: 'adm.sub.errDuration' };
  }
  return {
    body: { ...base, plan_id: null, ...scopePayload(input.scope),
      duration_days: duration },
    error: null,
  };
}

export function GrantSubscriptionModal({ open, userId, onClose, onDone }: {
  open: boolean; userId?: string; onClose: () => void; onDone: () => void;
}) {
  const { t, locale } = useApp();
  const plans = useOptions('plans');
  const { run, busy } = useAction();
  const [mode, setMode] = useState<'plan' | 'custom'>('plan');
  const [targetUserId, setTargetUserId] = useState('');
  const [planId, setPlanId] = useState('');
  const [scope, setScope] = useState<ScopeSelection>(emptyScope);
  const [durationDays, setDurationDays] = useState('');
  const [startsAt, setStartsAt] = useState('');
  const [note, setNote] = useState('');
  const [errorKey, setErrorKey] = useState<MessageKey | null>(null);
  useEffect(() => {
    if (!open) return;
    setMode('plan'); setTargetUserId(userId ?? ''); setPlanId('');
    setScope(emptyScope()); setDurationDays(''); setStartsAt('');
    setNote(''); setErrorKey(null);
  }, [open, userId]);
  if (!open) return null;
  const submit = async () => {
    const { body, error } = buildGrantBody({
      userId: targetUserId, mode, planId, scope, durationDays, startsAt, note,
    });
    if (error || !body) { setErrorKey(error); return; }
    setErrorKey(null);
    if (await run(() => api('/admin/subscriptions', { method: 'POST', body }),
      'common.doneOk')) onDone();
  };
  return (
    <Modal open onClose={onClose} wide titleKey="adm.user.grantSub">
      <form onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <p className="u-text-2">{t('adm.sub.grantHint')}</p>
        {!userId && (
          <Field labelKey="adm.sub.userId">
            <input type="number" required min={1} value={targetUserId}
              onChange={(e) => setTargetUserId(e.target.value)} />
          </Field>
        )}
        <SegmentedControl ariaLabel={t('adm.user.grantSub')} value={mode}
          onChange={(next) => {
            setMode(next); setErrorKey(null);
            // Plan mode: blank duration = the plan's own duration.
            if (next === 'custom' && !durationDays) setDurationDays('30');
          }}
          options={[
            { value: 'plan', label: t('adm.sub.modePlan'), icon: 'card' },
            { value: 'custom', label: t('adm.sub.modeCustom'), icon: 'layers' },
          ]} />
        {mode === 'plan' ? (
          <Field labelKey="admin.plan">
            <select value={planId} required onChange={(e) => setPlanId(e.target.value)}>
              <option value="">{t('common.select')}</option>
              {plans.map((plan) => (
                <option key={str(plan.id)} value={str(plan.id)}>
                  {planNameWithScope(plan, locale,
                    t('adm.plan.allLevels'), t('adm.scope.levels'))}
                </option>
              ))}
            </select>
          </Field>
        ) : (
          <ScopePicker value={scope} onChange={setScope} />
        )}
        <Field labelKey="admin.durationDays"
          hintKey={mode === 'plan' ? 'common.optional' : undefined}>
          <input type="number" min={1} step={1} required={mode === 'custom'}
            value={durationDays} onChange={(e) => setDurationDays(e.target.value)} />
        </Field>
        <Field labelKey="common.startsAt" hintKey="common.optional">
          <input type="datetime-local" value={startsAt}
            onChange={(e) => setStartsAt(e.target.value)} />
        </Field>
        <Field labelKey="adm.note" hintKey="common.optional">
          <textarea rows={3} value={note} onChange={(e) => setNote(e.target.value)} />
        </Field>
        {errorKey && (
          <div className="alert error" role="alert">{t(errorKey)}</div>
        )}
        <div className="u-row u-mt-4">
          <Button variant="primary" type="submit" loading={busy} icon="check">
            {t('adm.grant')}
          </Button>
          <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
        </div>
      </form>
    </Modal>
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
  const [summary, setSummary] = useState<Rec | null>(null);
  useEffect(() => {
    let live = true;
    const load = (path: string, set: (r: Rec[]) => void) =>
      api<unknown>(path).then((d) => { if (live) set(unwrapList(d).items); })
        .catch(() => { if (live) set([]); });
    if (can('manage_subscriptions')) void load(`/admin/subscriptions?user_id=${str(user.id)}&per_page=10`, setSubs);
    if (can('view_orders')) void load(inspectorOrdersPath(user.id), setOrders);
    // Per-user purchase summary from the inspector endpoint (never global).
    api<Rec>(`/admin/users/${str(user.id)}`).then((d) => {
      if (!live) return;
      const insp = (d.inspector ?? {}) as Rec;
      const purchases = (insp.purchases ?? insp) as Rec;
      if (purchases.orders_count !== undefined || purchases.approved_total !== undefined) {
        setSummary(purchases);
      }
    }).catch(() => undefined);
    if (can('view_results')) void load(`/admin/results?user_id=${str(user.id)}&per_page=10`, setResults);
    return () => { live = false; };
  }, [user.id, can]);
  const saveNotes = () => run(
    () => api(`/admin/users/${str(user.id)}`, { method: 'PUT', body: { admin_notes: notes } }),
    'common.savedOk');
  const revokeSessions = async () => {
    if (!(await confirm('common.confirmAction'))) return;
    await run(() => api(`/admin/users/${str(user.id)}/force-logout`,
      { method: 'POST', body: {} }), 'common.doneOk');
  };
  const miniList = (titleKey: MessageKey, rows: Rec[] | null, render: (r: Rec) => string) => rows && (
    <div className="u-mt-4">
      <h3 className="ds-panel-title u-mb-4">{t(titleKey)}</h3>
      {rows.length === 0 ? <p className="u-text-2">{t('common.empty.title')}</p> : (
        <div className="ds-list">
          {rows.map((r, i) => (
            <div key={str(r.id ?? i)} className="ds-list-row">
              <span className="u-grow">{render(r)}</span>
              <StatusBadge value={r.status} />
            </div>
          ))}
        </div>
      )}
    </div>
  );
  return (
    <Modal open onClose={onClose} wide titleKey="adm.user.inspector">
      <div className="u-row">
        <Avatar name={str(user.name)} size={52}
          src={str(user.avatar_url) || null} />
        <div className="u-grow">
          <strong className="ds-panel-title">{str(user.name)}</strong>
          <p className="u-text-2 u-small">{str(user.email)}{user.phone ? ` · ${str(user.phone)}` : ''}</p>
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
        const scope = planScopeLabel(r, locale,
          t('adm.plan.allLevels'), t('adm.scope.levels'));
        const name = localized(plan, 'name', locale);
        return `${name ? `${name} · ` : ''}${scope} · ${str(r.expires_at).slice(0, 10)}`;
      })}
      {summary && (
        <div className="u-mt-4">
          <h3 className="ds-panel-title u-mb-4">{t('adm.user.purchases')}</h3>
          <span className="row-actions">
            {summary.orders_count !== undefined && (
              <Badge tone="accent">{t('adm.user.ordersCount', {
                count: formatNumber(locale, num(summary.orders_count)) })}</Badge>
            )}
            {summary.approved_total !== undefined && (
              <Badge tone="success">{t('adm.user.approvedTotal', {
                amount: formatMoney(locale, summary.approved_total) })}</Badge>
            )}
          </span>
        </div>
      )}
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
  const [permFor, setPermFor] = useState<Rec | null>(null);
  // Pending grant-admin: runs with the chosen preset (role + permissions
  // atomically) once the chooser confirms; throws ApiError to the modal.
  const [grant, setGrant] = useState<{
    run: (presetKey: string, password: string) => Promise<void>;
  } | null>(null);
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
      setGrant({ run: async (presetKey, password) => {
        await api(`/admin/users/${str(found.id)}`, { method: 'PUT', body: {
          role: 'admin', ...presetPayload(presetKey),
          ...(password ? { current_password: password } : {}) } });
        toast(t('common.doneOk'));
        setAssignEmail(''); setReloadKey((v) => v + 1);
      } });
    } catch (e) {
      toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
    } finally { setAssignBusy(false); }
  };
  const promoteWithPreset = (row: Rec, reload: () => void) => {
    setGrant({ run: async (presetKey, password) => {
      await api(`/admin/users/${str(row.id)}`, { method: 'PUT', body: {
        role: 'admin', ...presetPayload(presetKey),
        ...(password ? { current_password: password } : {}) } });
      toast(t('common.doneOk'));
      reload();
    } });
  };

  return (
    <div>
      {adminsOnly && can('manage_admins') && (
        <Panel titleKey="adm.user.assignByEmail" className="u-mb-4">
          <p className="u-text-2 u-small u-mb-4">{t('adm.user.assignHint')}</p>
          <div className="u-row">
            <label className="u-stack-2 u-grow">
              <span className="u-meta">{t('common.email')}</span>
              <input className="input" type="email" value={assignEmail} onChange={(e) => setAssignEmail(e.target.value)} />
            </label>
            <Button variant={variant} icon="userCog" loading={assignBusy}
              disabled={!assignEmail.includes('@')} onClick={() => void assignByEmail()}>
              {t('adm.user.promote')}
            </Button>
          </div>
        </Panel>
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
          <>
            {can('manage_students') && (
              <BulkImportButton kind="users" titleKey="adm.sec.users"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>
              {t('adm.users.create')}
            </Button>
          </>
        )}
        columns={[
          { key: 'name', labelKey: 'common.name', render: (r) => (
            <span className="u-row">
              <Avatar name={str(r.name)} size={34}
                src={str(r.avatar_url) || null} />
              <PersonCell rec={r} />
            </span>) },
          { key: 'phone', labelKey: 'common.phone' },
          { key: 'role', labelKey: 'common.role' },
          ...(adminsOnly ? [{ key: 'permissions', labelKey: 'adm.perm.button' as const,
            render: (r: Rec) => r.role === 'root' ? (
              <Badge tone="neutral" icon="crown">{t('adm.perm.rootFixed')}</Badge>
            ) : permissionCount(r) === 0 ? (
              <Badge tone="danger" icon="alert">{t('adm.perm.zeroWarning')}</Badge>
            ) : (
              <Badge tone="accent">{t('adm.perm.grantedCount', {
                count: permissionCount(r), total: ALL_PERMISSIONS.length })}</Badge>
            ) }] : []),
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
            {(row.role === 'admin' || row.role === 'root') && (
              <Button variant="secondary" size="sm" icon="key"
                onClick={() => setPermFor(row)}>{t('adm.perm.button')}</Button>
            )}
            {can('manage_admins') && row.role === 'student' && (
              <Button variant="secondary" size="sm" icon="userCog"
                onClick={() => promoteWithPreset(row, reload)}>{t('adm.user.promote')}</Button>
            )}
            {can('manage_admins') && row.role === 'admin' && (
              <Button variant="secondary" size="sm" icon="user"
                onClick={() => void setRole(row, 'student', reload)}>{t('adm.user.demote')}</Button>
            )}
            {isRoot && row.role === 'admin' && (
              <Button variant="secondary" size="sm" icon="crown"
                onClick={() => void setRole(row, 'root', reload)}>
                <span className="root-dot" aria-hidden="true" />{t('adm.user.makeRoot')}
              </Button>
            )}
          </>
        )} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)}
        onSubmit={async (payload) => {
          if (payload.role === 'admin' && editing?.role !== 'admin') {
            const target = editing;
            setGrant({ run: async (presetKey, password) => {
              await api(`/admin/users/${str(target?.id)}`, { method: 'PUT', body: {
                ...payload, ...presetPayload(presetKey),
                ...(password ? { current_password: password } : {}) } });
              toast(t('common.savedOk'));
              setEditing(null); setReloadKey((v) => v + 1);
            } });
            return false; // chooser confirms; edit form stays underneath
          }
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
          if (payload.role === 'admin') {
            setGrant({ run: async (presetKey, password) => {
              await api('/admin/users', { method: 'POST', body: {
                ...payload, ...presetPayload(presetKey),
                ...(password ? { current_password: password } : {}) } });
              toast(t('common.doneOk'));
              setCreating(false); setReloadKey((v) => v + 1);
            } });
            return false;
          }
          const ok = await run(() => api('/admin/users', { method: 'POST', body: payload }),
            'common.doneOk');
          if (ok) { setCreating(false); setReloadKey((v) => v + 1); }
          return ok;
        }} />
      {inspecting && <UserInspector user={inspecting} onClose={() => setInspecting(null)} />}
      {permFor && (
        <AdminPermissionsModal admin={permFor} onClose={() => setPermFor(null)}
          onSaved={() => setReloadKey((v) => v + 1)} />
      )}
      {grant && (
        <GrantAdminModal onClose={() => setGrant(null)} onConfirm={grant.run} />
      )}
    </div>
  );
}

// --- Permission matrix ------------------------------------------------------------
// Same editor as Admin Management (AdminPermissionsModal): this section is
// the at-a-glance list of every admin/root with grant counts.
export function PermissionsSection() {
  const { t } = useApp();
  const [admins, setAdmins] = useState<Rec[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [permFor, setPermFor] = useState<Rec | null>(null);
  const load = useCallback(async () => {
    setError(null);
    try {
      const [adminData, rootData] = await Promise.all([
        api<unknown>('/admin/users?role=admin&per_page=50'),
        api<unknown>('/admin/users?role=root&per_page=50').catch(() => ({ data: [] })),
      ]);
      setAdmins([...unwrapList(rootData).items, ...unwrapList(adminData).items]);
    } catch (e) { setError(e); }
  }, []);
  useEffect(() => { void load(); }, [load]);
  if (error) return <Unavailable error={error} onRetry={() => void load()} />;
  if (!admins) return <Skeleton rows={4} variant="table" />;
  if (!admins.length) return <EmptyState icon="key" />;
  return (
    <div>
      <p className="u-text-2 u-small u-mb-4">{t('adm.perm.matrixHint')}</p>
      {admins.map((admin) => {
        const isRootRow = admin.role === 'root';
        const count = permissionCount(admin);
        return (
          <section key={str(admin.id)} className="ds-panel u-mb-4">
            <div className="u-row">
              <Avatar name={str(admin.name)} size={40}
                src={str(admin.avatar_url) || null} />
              <div className="u-grow">
                <strong>{str(admin.name)}</strong>
                <Subline>{str(admin.email)}</Subline>
              </div>
              <StatusBadge value={admin.role} />
              {isRootRow ? (
                <span className="u-row"><span className="root-dot" aria-hidden="true" />
                  <Badge tone="neutral" icon="crown">{t('adm.perm.rootFixed')}</Badge></span>
              ) : count === 0 ? (
                <Badge tone="danger" icon="alert">{t('adm.perm.zeroWarning')}</Badge>
              ) : (
                <Badge tone="accent">{t('adm.perm.grantedCount', {
                  count, total: ALL_PERMISSIONS.length })}</Badge>
              )}
              <Button variant="secondary" size="sm" icon="key"
                onClick={() => setPermFor(admin)}>{t('adm.perm.button')}</Button>
            </div>
          </section>
        );
      })}
      {permFor && (
        <AdminPermissionsModal admin={permFor} onClose={() => setPermFor(null)}
          onSaved={() => void load()} />
      )}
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
            options: plans.map((p) => ({ value: str(p.id),
              label: planNameWithScope(p, locale,
                t('adm.plan.allLevels'), t('adm.scope.levels')) })) },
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
          { key: 'scope', labelKey: 'adm.scope.label', render: (r) =>
            planScopeLabel(r, locale, t('adm.plan.allLevels'), t('adm.scope.levels')) },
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
            <div className="ds-list">
              {questions.slice(0, 50).map((q, i) => (
                <div key={str(q.id ?? i)} className="ds-list-row">
                  <span className="u-grow">
                  <strong>{formatNumber(locale, i + 1)}.</strong>{' '}
                  <MathText text={localized(q, 'body', locale)} />
                  <Subline>{prettyJson(q.awarded_marks ?? q.marks_awarded)}</Subline>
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
