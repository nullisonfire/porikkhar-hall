import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import {
  ConfirmDialog, DataTable, Field, ListState, Pagination, Skeleton,
  StatusBadge, Toast, useFetch, useToast,
} from '../components/ui';
import type { Column } from '../components/ui';
import { api, ApiError } from '../lib/api';
import {
  can, formatDate, formatMoney, localized, num, str, unwrapList, unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';

// Admin console. Every label/status/toast/aria text is an i18n key (bn+en);
// record content (names, titles) renders in the active locale with fallback.
// Sections hide when the user lacks the permission; the server re-checks.

const PERMISSIONS = [
  'manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters',
  'manage_questions', 'import_questions', 'manage_exams', 'view_results',
  'manage_students', 'manage_admins', 'manage_permissions', 'manage_plans',
  'view_orders', 'approve_payments', 'reject_payments', 'manage_vouchers',
  'manage_announcements', 'manage_support', 'view_analytics', 'manage_settings',
  'manage_policies', 'view_audit_logs', 'manage_backups', 'manage_email',
  'manage_reports', 'manage_subscriptions', 'manage_payment_accounts',
  'manage_maintenance', 'manage_security', 'manage_content',
] as const;

interface FieldDef {
  name: string; labelKey: MessageKey;
  labelParams?: Record<string, string | number>;
  type?: 'text' | 'number' | 'textarea' | 'select' | 'checkbox' | 'datetime-local';
  options?: { value: string; labelKey: MessageKey }[];
  required?: boolean;
}
const opts = (...values: string[]) =>
  values.map((v) => ({ value: v, labelKey: `status.${v}` as MessageKey }));

function GenericForm({ fields, initial, onSubmit, onCancel }: {
  fields: FieldDef[]; initial: Rec;
  onSubmit: (values: Rec) => Promise<void>; onCancel: () => void;
}) {
  const { t } = useApp();
  const [values, setValues] = useState<Rec>(() => {
    const v: Rec = {};
    for (const f of fields) v[f.name] = initial[f.name] ?? (f.type === 'checkbox' ? false : '');
    return v;
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Record<string, string> = {};
    for (const f of fields) {
      if (f.required && !str(values[f.name]).trim()) errs[f.name] = t('common.required');
    }
    setErrors(errs);
    if (Object.keys(errs).length) return;
    setBusy(true); setFormError(null);
    const payload: Rec = {};
    for (const f of fields) {
      const v = values[f.name];
      if (f.type === 'checkbox') payload[f.name] = !!v;
      else if (f.type === 'number') payload[f.name] = v === '' ? null : Number(v);
      else if (str(v) !== '') payload[f.name] = v;
    }
    try { await onSubmit(payload); }
    catch (err) {
      if (err instanceof ApiError && err.fields) {
        const mapped: Record<string, string> = {};
        for (const k of Object.keys(err.fields)) mapped[k] = t('error.validation');
        setErrors(mapped);
      }
      setFormError(err instanceof ApiError ? t(err.messageKey) : t('common.error.body'));
    } finally { setBusy(false); }
  }

  return (
    <form className="card form-card" onSubmit={submit} noValidate>
      {formError && <div className="alert error" role="alert">{formError}</div>}
      {fields.map((f) => (
        <Field key={f.name} labelKey={f.labelKey} labelParams={f.labelParams} error={errors[f.name]}>
          {f.type === 'textarea' ? (
            <textarea rows={4} value={str(values[f.name])} aria-invalid={!!errors[f.name]}
              onChange={(e) => setValues({ ...values, [f.name]: e.target.value })} />
          ) : f.type === 'select' ? (
            <select value={str(values[f.name])} aria-invalid={!!errors[f.name]}
              onChange={(e) => setValues({ ...values, [f.name]: e.target.value })}>
              <option value="">{t('common.select')}</option>
              {(f.options ?? []).map((o) => (
                <option key={o.value} value={o.value}>{t(o.labelKey)}</option>
              ))}
            </select>
          ) : f.type === 'checkbox' ? (
            <input type="checkbox" checked={!!values[f.name]}
              onChange={(e) => setValues({ ...values, [f.name]: e.target.checked })} />
          ) : (
            <input type={f.type ?? 'text'} value={str(values[f.name])}
              aria-invalid={!!errors[f.name]}
              onChange={(e) => setValues({ ...values, [f.name]: e.target.value })} />
          )}
        </Field>
      ))}
      <div className="exam-actions">
        <button type="submit" className="btn" disabled={busy}>{t('common.save')}</button>
        <button type="button" className="btn secondary" onClick={onCancel}>{t('common.cancel')}</button>
      </div>
    </form>
  );
}

interface CrudProps {
  endpoint: string; fields: FieldDef[]; columns: Column[];
  canCreate?: boolean; canEdit?: boolean; canDelete?: boolean;
  wrapKeys?: string[]; extra?: (reload: () => void, toast: (m: string) => void) => ReactNode;
  transform?: (values: Rec) => Rec; rowKey?: string;
  // Custom submit for endpoints that are not plain POST/PUT CRUD
  // (e.g. settings PUT-by-key, report POST .../resolve).
  onCreate?: (values: Rec) => Promise<unknown>;
  onEdit?: (row: Rec, values: Rec) => Promise<unknown>;
}

function CrudSection({ endpoint, fields, columns, canCreate = true, canEdit = true,
  canDelete = true, wrapKeys = [], extra, transform, rowKey = 'id',
  onCreate, onEdit }: CrudProps) {
  const { t } = useApp();
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [deleting, setDeleting] = useState<Rec | null>(null);
  const [toast, showToast] = useToast();
  const { data, error, loading, reload } =
    useFetch<unknown>(`${endpoint}?page=${page}&per_page=20`);
  const list = unwrapList(data);

  const actionColumn: Column = {
    labelKey: 'common.actions',
    render: (row) => (
      <span className="row-actions">
        {canEdit && (
          <button type="button" className="btn secondary small"
            onClick={() => { setCreating(false); setEditing(row); }}>{t('common.edit')}</button>
        )}
        {canDelete && (
          <button type="button" className="btn danger small"
            onClick={() => setDeleting(row)}>{t('common.delete')}</button>
        )}
      </span>
    ),
  };

  return (
    <div>
      <Toast message={toast} />
      {extra?.(reload, showToast)}
      {canCreate && !creating && !editing && (
        <p><button type="button" className="btn" onClick={() => setCreating(true)}>
          {t('admin.newItem')}</button></p>
      )}
      {(creating || editing) && (
        <GenericForm fields={fields} initial={editing ?? {}}
          onCancel={() => { setCreating(false); setEditing(null); }}
          onSubmit={async (values) => {
            const payload = transform ? transform(values) : values;
            if (editing) {
              if (onEdit) await onEdit(editing, payload);
              else await api(`${endpoint}/${str(editing[rowKey])}`, { method: 'PUT', body: payload });
            } else {
              const res = onCreate ? await onCreate(payload)
                : await api(endpoint, { method: 'POST', body: payload });
              const rec = unwrapRecord(res, ...wrapKeys);
              if (rec.code) showToast(`${t('admin.codeShownOnce')} ${str(rec.code)}`);
              else showToast(t('common.savedOk'));
            }
            if (editing) showToast(t('common.savedOk'));
            setCreating(false); setEditing(null); reload();
          }} />
      )}
      <ListState loading={loading} error={error} empty={list.items.length === 0} onRetry={reload}>
        <DataTable columns={[...columns, actionColumn]} rows={list.items} rowKey={rowKey} />
        <Pagination page={list.page} pages={list.pages} onPage={setPage} />
      </ListState>
      <ConfirmDialog open={!!deleting} messageKey="common.confirmDelete"
        onCancel={() => setDeleting(null)}
        onConfirm={async () => {
          if (!deleting) return;
          try {
            await api(`${endpoint}/${str(deleting[rowKey])}`, { method: 'DELETE' });
            showToast(t('common.deletedOk'));
          } catch (e) {
            showToast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
          }
          setDeleting(null); reload();
        }} />
    </div>
  );
}

const nameCols = (locale: 'bn' | 'en'): Column[] => [
  { labelKey: 'common.id', render: (r) => str(r.id) },
  { labelKey: 'common.name', render: (r) => localized(r, 'name', locale) || localized(r, 'title', locale) },
  { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status ?? (r.is_active === false ? 'inactive' : 'active')} /> },
];
const taxonomyFields = (parent?: FieldDef): FieldDef[] => [
  ...(parent ? [parent] : []),
  { name: 'name_bn', labelKey: 'common.nameBn' },
  { name: 'name_en', labelKey: 'common.nameEn' },
  { name: 'slug', labelKey: 'common.slug' },
  { name: 'sort_order', labelKey: 'common.sortOrder', type: 'number' },
  { name: 'is_active', labelKey: 'common.active', type: 'checkbox' },
];

function Dashboard() {
  const { t, locale } = useApp();
  const { data, error, loading, reload } = useFetch<Rec>('/admin/dashboard');
  if (loading) return <Skeleton rows={4} />;
  if (error || !data) {
    return (
      <div className="state card" role="alert">
        <h2>{t('admin.dashboard')}</h2><p>{t('common.notAvailable')}</p>
        <button type="button" className="btn" onClick={reload}>{t('common.retry')}</button>
      </div>
    );
  }
  const stats = unwrapRecord(data, 'stats', 'data');
  const cards: [MessageKey, string][] = [
    ['admin.stats.users', 'users_total'], ['admin.stats.questions', 'questions_active'],
    ['admin.stats.attempts', 'attempts_total'], ['admin.stats.orders', 'orders_pending'],
    ['admin.stats.pendingPayments', 'payments_pending'],
    ['admin.stats.supportOpen', 'support_open'], ['admin.stats.revenue', 'revenue_approved'],
  ];
  return (
    <div className="grid cols-3">
      {cards.filter(([, k]) => stats[k] !== undefined).map(([label, k]) => (
        <article className="card" key={k}>
          <h2>{t(label)}</h2>
          <p className="score-big">
            {k === 'revenue_approved' ? formatMoney(locale, stats[k])
              : new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB').format(num(stats[k]))}
          </p>
        </article>
      ))}
    </div>
  );
}

function QuestionsSection() {
  const { t, locale } = useApp();
  const [importText, setImportText] = useState('');
  const [showImport, setShowImport] = useState(false);
  return (
    <CrudSection endpoint="/admin/questions"
      fields={[
        { name: 'subject_id', labelKey: 'admin.subjectId', type: 'number', required: true },
        { name: 'chapter_id', labelKey: 'admin.chapterId', type: 'number' },
        { name: 'body_bn', labelKey: 'admin.questionBodyBn', type: 'textarea' },
        { name: 'body_en', labelKey: 'admin.questionBodyEn', type: 'textarea' },
        { name: 'type', labelKey: 'admin.questionType', type: 'select',
          options: opts('single_choice', 'multiple_choice', 'true_false', 'numeric') },
        { name: 'difficulty', labelKey: 'setup.difficulty', type: 'select', options: opts('easy', 'medium', 'hard') },
        { name: 'access_scope', labelKey: 'admin.accessScope', type: 'select', options: opts('free', 'subscription') },
        { name: 'status', labelKey: 'common.status', type: 'select', options: opts('draft', 'active', 'archived') },
        { name: 'marks', labelKey: 'admin.marks', type: 'number' },
        { name: 'negative_marks', labelKey: 'admin.negativeMarks', type: 'number' },
        { name: 'explanation_bn', labelKey: 'admin.explanationBn', type: 'textarea' },
        { name: 'explanation_en', labelKey: 'admin.explanationEn', type: 'textarea' },
        ...[1, 2, 3, 4].flatMap((n): FieldDef[] => [
          { name: `option_${n}_bn`, labelKey: 'admin.optionBn', labelParams: { n } },
          { name: `option_${n}_en`, labelKey: 'admin.optionEn', labelParams: { n } },
        ]),
        { name: 'correct_option', labelKey: 'admin.correctOption', type: 'number' },
      ]}
      transform={(v) => {
        const { correct_option, ...rest } = v;
        const options = [1, 2, 3, 4]
          .map((n) => ({
            body_bn: str(v[`option_${n}_bn`]), body_en: str(v[`option_${n}_en`]),
            is_correct: num(correct_option) === n,
          }))
          .filter((o) => o.body_bn || o.body_en);
        const clean: Rec = { ...rest };
        for (const n of [1, 2, 3, 4]) { delete clean[`option_${n}_bn`]; delete clean[`option_${n}_en`]; }
        return options.length ? { ...clean, options } : clean;
      }}
      columns={[
        { labelKey: 'common.id', render: (r) => str(r.id) },
        { labelKey: 'admin.question', render: (r) => localized(r, 'body', locale) },
        { labelKey: 'admin.questionType', render: (r) => <StatusBadge value={r.type} /> },
        { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
      ]}
      extra={(reload, toast) => (
        <div>
          <p><button type="button" className="btn secondary"
            onClick={() => setShowImport((v) => !v)}>{t('admin.importJson')}</button></p>
          {showImport && (
            <form className="card form-card" onSubmit={async (e) => {
              e.preventDefault();
              try {
                const parsed = JSON.parse(importText) as unknown;
                const res = await api<Rec>('/admin/questions/import',
                  { method: 'POST', body: Array.isArray(parsed) ? { questions: parsed } : parsed });
                toast(t('admin.importOk', { count: num(res.imported) }));
                setImportText(''); reload();
              } catch (err) {
                toast(err instanceof ApiError ? t(err.messageKey) : t('error.validation'));
              }
            }}>
              <Field labelKey="admin.importJson">
                <textarea rows={8} value={importText} placeholder={t('admin.importHint')}
                  aria-label={t('admin.importHint')}
                  onChange={(e) => setImportText(e.target.value)} />
              </Field>
              <button type="submit" className="btn">{t('common.submit')}</button>
            </form>
          )}
        </div>
      )} />
  );
}

function UsersSection() {
  const { t } = useApp();
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Rec | null>(null);
  const [toast, showToast] = useToast();
  const { data, error, loading, reload } =
    useFetch<unknown>(`/admin/users?page=${page}&per_page=20`);
  const list = unwrapList(data);
  const [perms, setPerms] = useState<string[]>([]);
  return (
    <div>
      <Toast message={toast} />
      {editing && (
        <GenericForm
          fields={[
            { name: 'name', labelKey: 'common.name' },
            { name: 'role', labelKey: 'common.role', type: 'select', options: opts('student', 'admin', 'root') },
            { name: 'status', labelKey: 'admin.userStatus', type: 'select', options: opts('active', 'suspended', 'banned') },
          ]}
          initial={editing}
          onCancel={() => setEditing(null)}
          onSubmit={async (values) => {
            await api(`/admin/users/${str(editing.id)}`,
              { method: 'PUT', body: values });
            await api(`/admin/users/${str(editing.id)}/permissions`,
              { method: 'PUT', body: { permissions: perms } });
            showToast(t('common.savedOk')); setEditing(null); reload();
          }} />
      )}
      {editing && (
        <fieldset className="card form-card">
          <legend>{t('admin.grantPermissions')}</legend>
          <div className="perm-grid">
            {PERMISSIONS.map((p) => (
              <label key={p} className="perm-item">
                <input type="checkbox" checked={perms.includes(p)}
                  onChange={(e) => setPerms(e.target.checked
                    ? [...perms, p] : perms.filter((x) => x !== p))} />
                {t(`perm.${p}` as MessageKey)}
              </label>
            ))}
          </div>
        </fieldset>
      )}
      <ListState loading={loading} error={error} empty={list.items.length === 0} onRetry={reload}>
        <DataTable rows={list.items} columns={[
          { labelKey: 'common.id', render: (r) => str(r.id) },
          { labelKey: 'common.name', render: (r) => str(r.name) },
          { labelKey: 'common.email', render: (r) => str(r.email) },
          { labelKey: 'common.role', render: (r) => <StatusBadge value={r.role} /> },
          { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
          { labelKey: 'common.actions', render: (r) => (
            <button type="button" className="btn secondary small" onClick={() => {
              setEditing(r);
              setPerms(Array.isArray(r.permissions) ? r.permissions.map(str) : []);
            }}>{t('common.edit')}</button>
          ) },
        ]} />
        <Pagination page={list.page} pages={list.pages} onPage={setPage} />
      </ListState>
    </div>
  );
}

function OrdersSection() {
  const { t, locale } = useApp();
  const [page, setPage] = useState(1);
  const [toast, showToast] = useToast();
  const [rejecting, setRejecting] = useState<Rec | null>(null);
  const [reason, setReason] = useState('');
  const orders = useFetch<unknown>(`/admin/orders?page=${page}&per_page=20`);
  const payments = useFetch<unknown>('/admin/payments?per_page=50');
  const orderList = unwrapList(orders.data);
  const paymentRows: Rec[] = payments.data
    ? unwrapList(payments.data).items
    : orderList.items.flatMap((o) =>
      (Array.isArray(o.payments) ? o.payments as Rec[] : []));
  async function act(path: string, body: Rec = {}) {
    try {
      await api(path, { method: 'POST', body });
      showToast(t('common.doneOk')); orders.reload(); payments.reload();
    } catch (e) {
      showToast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
    }
  }
  return (
    <div>
      <Toast message={toast} />
      <h2>{t('admin.orders')}</h2>
      <ListState loading={orders.loading} error={orders.error}
        empty={orderList.items.length === 0} onRetry={orders.reload}>
        <DataTable rows={orderList.items} columns={[
          { labelKey: 'admin.orderCode', render: (r) => str(r.public_code ?? r.code ?? r.id) },
          { labelKey: 'admin.customer', render: (r) => str((r.user as Rec | undefined)?.name ?? r.user_id) },
          { labelKey: 'common.amount', render: (r) => formatMoney(locale, r.total ?? r.amount) },
          { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
          { labelKey: 'common.createdAt', render: (r) => formatDate(locale, r.created_at) },
        ]} />
        <Pagination page={orderList.page} pages={orderList.pages} onPage={setPage} />
      </ListState>
      <h2>{t('admin.payments')}</h2>
      {paymentRows.length === 0 && !payments.loading
        ? <p className="muted">{t('common.empty.title')}</p>
        : (
          <DataTable rows={paymentRows} columns={[
            { labelKey: 'common.id', render: (r) => str(r.id) },
            { labelKey: 'admin.paymentMethod', render: (r) => str(r.method) },
            { labelKey: 'admin.transactionId', render: (r) => str(r.transaction_id) },
            { labelKey: 'common.amount', render: (r) => formatMoney(locale, r.amount) },
            { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
            { labelKey: 'common.actions', render: (r) => (
              <span className="row-actions">
                <button type="button" className="btn small"
                  onClick={() => void act(`/admin/payments/${str(r.id)}/approve`)}>
                  {t('admin.approve')}</button>
                <button type="button" className="btn danger small"
                  onClick={() => setRejecting(r)}>{t('admin.reject')}</button>
              </span>
            ) },
          ]} />
        )}
      {rejecting && (
        <form className="card form-card" onSubmit={async (e) => {
          e.preventDefault();
          await act(`/admin/payments/${str(rejecting.id)}/reject`, { reason });
          setRejecting(null); setReason('');
        }}>
          <Field labelKey="admin.rejectReason">
            <textarea rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <div className="exam-actions">
            <button type="submit" className="btn danger">{t('admin.reject')}</button>
            <button type="button" className="btn secondary"
              onClick={() => setRejecting(null)}>{t('common.cancel')}</button>
          </div>
        </form>
      )}
    </div>
  );
}

function SupportInbox() {
  const { t, locale, me } = useApp();
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState<Rec | null>(null);
  const [reply, setReply] = useState('');
  const [toast, showToast] = useToast();
  const listFetch = useFetch<unknown>(`/admin/support/conversations?page=${page}&per_page=20`);
  const detail = useFetch<Rec>(open ? `/support/conversations/${str(open.id)}` : null);
  const list = unwrapList(listFetch.data);
  const messages = detail.data
    ? (Array.isArray(detail.data.messages) ? detail.data.messages as Rec[] : []) : [];
  return (
    <div>
      <Toast message={toast} />
      <ListState loading={listFetch.loading} error={listFetch.error}
        empty={list.items.length === 0} onRetry={listFetch.reload}>
        <DataTable rows={list.items} columns={[
          { labelKey: 'common.id', render: (r) => str(r.id) },
          { labelKey: 'admin.subject', render: (r) => str(r.subject) },
          { labelKey: 'admin.customer', render: (r) => str((r.user as Rec | undefined)?.name ?? r.user_id) },
          { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
          { labelKey: 'common.createdAt', render: (r) => formatDate(locale, r.created_at) },
          { labelKey: 'common.actions', render: (r) => (
            <button type="button" className="btn secondary small"
              onClick={() => setOpen(r)}>{t('common.view')}</button>
          ) },
        ]} />
        <Pagination page={list.page} pages={list.pages} onPage={setPage} />
      </ListState>
      {open && (
        <section className="card" aria-label={t('admin.supportInbox')}>
          <h2>{str(open.subject)}</h2>
          {detail.loading ? <Skeleton rows={3} /> : (
            <div className="chat-log">
              {messages.map((m) => (
                <div key={str(m.id)}
                  className={`bubble${String(m.sender_id) === String(me?.user.id) ? ' mine' : ''}`}>
                  <small>{String(m.sender_id) === String(me?.user.id)
                    ? t('support.staff') : t('support.you')}</small>
                  {str(m.body)}
                </div>
              ))}
            </div>
          )}
          <form className="chat-form" onSubmit={async (e) => {
            e.preventDefault();
            if (!reply.trim()) return;
            try {
              await api(`/support/conversations/${str(open.id)}/messages`,
                { method: 'POST', body: { body: reply } });
              setReply(''); detail.reload();
            } catch (err) {
              showToast(err instanceof ApiError ? t(err.messageKey) : t('common.error.body'));
            }
          }}>
            <input value={reply} placeholder={t('support.placeholder')}
              aria-label={t('support.placeholder')}
              onChange={(e) => setReply(e.target.value)} />
            <button type="submit" className="btn">{t('admin.reply')}</button>
          </form>
          <p>
            <button type="button" className="btn danger" onClick={async () => {
              try {
                await api(`/admin/support/conversations/${str(open.id)}/close`,
                  { method: 'POST', body: {} });
                showToast(t('common.doneOk')); setOpen(null); listFetch.reload();
              } catch (err) {
                showToast(err instanceof ApiError ? t(err.messageKey) : t('common.notAvailable'));
              }
            }}>{t('admin.closeConversation')}</button>
          </p>
        </section>
      )}
    </div>
  );
}

interface Section {
  id: string; labelKey: MessageKey; permissions: string[]; render: () => ReactNode;
}

export function AdminConsolePage() {
  const { t, locale, me, authLoading } = useApp();
  const [section, setSection] = useState('dashboard');
  const [taxonomy, setTaxonomy] = useState('tracks');
  if (authLoading) return <Skeleton rows={4} />;
  const perms = me?.permissions ?? [];
  const role = me?.user.role;
  const taxonomySections: Record<string, { endpoint: string; fields: FieldDef[] }> = {
    tracks: { endpoint: '/admin/tracks', fields: taxonomyFields() },
    levels: {
      endpoint: '/admin/levels',
      fields: [...taxonomyFields({ name: 'track_id', labelKey: 'admin.trackId', type: 'number', required: true }),
        { name: 'is_free', labelKey: 'admin.isFree', type: 'checkbox' }],
    },
    subjects: {
      endpoint: '/admin/subjects',
      fields: taxonomyFields({ name: 'level_id', labelKey: 'admin.levelId', type: 'number', required: true }),
    },
    chapters: {
      endpoint: '/admin/chapters',
      fields: taxonomyFields({ name: 'subject_id', labelKey: 'admin.subjectId', type: 'number', required: true }),
    },
  };
  const sections: Section[] = [
    { id: 'dashboard', labelKey: 'admin.dashboard', permissions: [], render: () => <Dashboard /> },
    {
      id: 'taxonomy', labelKey: 'admin.taxonomy',
      permissions: ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters'],
      render: () => (
        <div>
          <div className="tabs" role="tablist" aria-label={t('admin.taxonomy')}>
            {(Object.keys(taxonomySections) as string[]).map((k) => (
              <button key={k} type="button" role="tab" aria-selected={taxonomy === k}
                className={taxonomy === k ? 'btn small' : 'btn secondary small'}
                onClick={() => setTaxonomy(k)}>{t(`admin.${k}` as MessageKey)}</button>
            ))}
          </div>
          <CrudSection key={taxonomy} endpoint={taxonomySections[taxonomy].endpoint}
            fields={taxonomySections[taxonomy].fields} columns={nameCols(locale)} />
        </div>
      ),
    },
    { id: 'questions', labelKey: 'admin.questions', permissions: ['manage_questions'],
      render: () => <QuestionsSection /> },
    {
      id: 'exams', labelKey: 'admin.exams', permissions: ['manage_exams'],
      render: () => (
        <CrudSection endpoint="/admin/exams"
          fields={[
            { name: 'title_bn', labelKey: 'common.titleBn' },
            { name: 'title_en', labelKey: 'common.titleEn', required: true },
            { name: 'mode', labelKey: 'admin.mode', type: 'select', required: true,
              options: opts('practice', 'adhoc', 'scheduled', 'model_test') },
            { name: 'track_id', labelKey: 'admin.trackId', type: 'number' },
            { name: 'level_id', labelKey: 'admin.levelId', type: 'number' },
            { name: 'starts_at', labelKey: 'admin.windowStart', type: 'datetime-local' },
            { name: 'ends_at', labelKey: 'admin.windowEnd', type: 'datetime-local' },
            { name: 'duration_minutes', labelKey: 'admin.durationMinutes', type: 'number' },
            { name: 'question_count', labelKey: 'admin.questionCount', type: 'number' },
            { name: 'attempt_limit', labelKey: 'admin.attemptLimit', type: 'number' },
            { name: 'negative_marking', labelKey: 'admin.negativeMarking', type: 'checkbox' },
            { name: 'leaderboard_enabled', labelKey: 'admin.leaderboard', type: 'checkbox' },
            { name: 'status', labelKey: 'common.status', type: 'select', options: opts('draft', 'active', 'archived') },
          ]}
          columns={[
            { labelKey: 'common.id', render: (r) => str(r.id) },
            { labelKey: 'common.name', render: (r) => localized(r, 'title', locale) },
            { labelKey: 'admin.mode', render: (r) => <StatusBadge value={r.mode} /> },
            { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
            { labelKey: 'admin.windowStart', render: (r) => formatDate(locale, r.starts_at) },
          ]} />
      ),
    },
    { id: 'users', labelKey: 'admin.users',
      permissions: ['manage_students', 'manage_admins', 'manage_permissions'],
      render: () => <UsersSection /> },
    {
      id: 'plans', labelKey: 'admin.plans', permissions: ['manage_plans'],
      render: () => (
        <CrudSection endpoint="/admin/plans"
          fields={[
            { name: 'name_bn', labelKey: 'common.nameBn' },
            { name: 'name_en', labelKey: 'common.nameEn' },
            { name: 'description_bn', labelKey: 'common.descriptionBn', type: 'textarea' },
            { name: 'description_en', labelKey: 'common.descriptionEn', type: 'textarea' },
            { name: 'price', labelKey: 'common.price', type: 'number', required: true },
            { name: 'duration_days', labelKey: 'admin.durationDays', type: 'number', required: true },
            { name: 'level_id', labelKey: 'admin.levelId', type: 'number' },
            { name: 'is_active', labelKey: 'common.active', type: 'checkbox' },
          ]}
          columns={[...nameCols(locale),
            { labelKey: 'common.price', render: (r) => formatMoney(locale, r.price) },
            { labelKey: 'admin.durationDays', render: (r) => str(r.duration_days) }]} />
      ),
    },
    {
      id: 'paymentAccounts', labelKey: 'admin.paymentAccounts',
      permissions: ['manage_payment_accounts'],
      render: () => (
        <CrudSection endpoint="/admin/payment-accounts"
          fields={[
            { name: 'method', labelKey: 'orders.method', required: true },
            { name: 'name_bn', labelKey: 'common.nameBn', required: true },
            { name: 'name_en', labelKey: 'common.nameEn', required: true },
            { name: 'account_number', labelKey: 'orders.accountNumber', required: true },
            { name: 'account_name', labelKey: 'orders.accountName' },
            { name: 'instructions_bn', labelKey: 'orders.instructions', type: 'textarea' },
            { name: 'instructions_en', labelKey: 'orders.instructions', type: 'textarea' },
            { name: 'sort_order', labelKey: 'common.sortOrder', type: 'number' },
            { name: 'is_active', labelKey: 'common.active', type: 'checkbox' },
          ]}
          columns={[
            { labelKey: 'common.id', render: (r) => str(r.id) },
            { labelKey: 'orders.method', render: (r) => str(r.method) },
            { labelKey: 'common.name', render: (r) => localized(r, 'name', locale) },
            { labelKey: 'orders.accountNumber', render: (r) => str(r.account_number) },
            { labelKey: 'common.status', render: (r) => <StatusBadge value={r.is_active === false ? 'inactive' : 'active'} /> },
          ]} />
      ),
    },
    { id: 'orders', labelKey: 'admin.orders',
      permissions: ['view_orders', 'approve_payments', 'reject_payments'],
      render: () => <OrdersSection /> },
    {
      id: 'vouchers', labelKey: 'admin.vouchers', permissions: ['manage_vouchers'],
      render: () => (
        <CrudSection endpoint="/admin/vouchers" canEdit={false} wrapKeys={['voucher']}
          fields={[
            { name: 'code', labelKey: 'admin.voucherCode' },
            { name: 'type', labelKey: 'admin.voucherType', type: 'select', required: true, options: opts('access', 'discount') },
            { name: 'discount_type', labelKey: 'admin.discountType', type: 'select', options: opts('percent', 'fixed') },
            { name: 'discount_value', labelKey: 'admin.discountValue', type: 'number' },
            { name: 'plan_id', labelKey: 'admin.planId', type: 'number' },
            { name: 'level_id', labelKey: 'admin.levelId', type: 'number' },
            { name: 'max_redemptions', labelKey: 'admin.maxRedemptions', type: 'number' },
            { name: 'per_user_limit', labelKey: 'admin.perUserLimit', type: 'number' },
            { name: 'starts_at', labelKey: 'common.startsAt', type: 'datetime-local' },
            { name: 'expires_at', labelKey: 'common.expiresAt', type: 'datetime-local' },
            { name: 'is_active', labelKey: 'common.active', type: 'checkbox' },
          ]}
          columns={[
            { labelKey: 'common.id', render: (r) => str(r.id) },
            { labelKey: 'admin.voucherType', render: (r) => <StatusBadge value={r.type} /> },
            { labelKey: 'admin.discountValue', render: (r) => str(r.discount_value) },
            { labelKey: 'admin.maxRedemptions', render: (r) => str(r.max_redemptions) },
            { labelKey: 'common.status', render: (r) => <StatusBadge value={r.is_active === false ? 'inactive' : 'active'} /> },
            { labelKey: 'common.expiresAt', render: (r) => formatDate(locale, r.expires_at) },
          ]} />
      ),
    },
    {
      id: 'announcements', labelKey: 'admin.announcements', permissions: ['manage_announcements'],
      render: () => (
        <CrudSection endpoint="/admin/announcements"
          fields={[
            { name: 'title_bn', labelKey: 'common.titleBn' },
            { name: 'title_en', labelKey: 'common.titleEn' },
            { name: 'body_bn', labelKey: 'common.bodyBn', type: 'textarea' },
            { name: 'body_en', labelKey: 'common.bodyEn', type: 'textarea' },
            { name: 'starts_at', labelKey: 'common.startsAt', type: 'datetime-local' },
            { name: 'ends_at', labelKey: 'common.endsAt', type: 'datetime-local' },
            { name: 'is_active', labelKey: 'common.active', type: 'checkbox' },
          ]}
          columns={[...nameCols(locale),
            { labelKey: 'common.createdAt', render: (r) => formatDate(locale, r.created_at) }]} />
      ),
    },
    {
      id: 'reports', labelKey: 'admin.reports', permissions: ['manage_reports'],
      render: () => (
        <CrudSection endpoint="/admin/question-reports" canCreate={false} canDelete={false}
          onEdit={async (row, values) => api(
            `/admin/question-reports/${str(row.id)}/resolve`,
            { method: 'POST', body: values })}
          fields={[
            { name: 'status', labelKey: 'admin.reportStatus', type: 'select', required: true,
              options: opts('reviewed', 'resolved', 'rejected') },
            { name: 'resolution_note', labelKey: 'admin.resolutionNote', type: 'textarea' },
          ]}
          columns={[
            { labelKey: 'common.id', render: (r) => str(r.id) },
            { labelKey: 'admin.question', render: (r) => str(r.question_id) },
            { labelKey: 'admin.reportReason', render: (r) => str(r.reason) },
            { labelKey: 'admin.reportedBy', render: (r) => str((r.user as Rec | undefined)?.name ?? r.user_id) },
            { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
          ]} />
      ),
    },
    { id: 'support', labelKey: 'admin.support', permissions: ['manage_support'],
      render: () => <SupportInbox /> },
    {
      id: 'settings', labelKey: 'admin.settings', permissions: ['manage_settings'],
      render: () => (
        <CrudSection endpoint="/admin/settings" canDelete={false}
          onCreate={async (values) => api(
            `/admin/settings/${encodeURIComponent(str(values.key))}`,
            { method: 'PUT', body: { value: values.value ?? '' } })}
          onEdit={async (row, values) => api(
            `/admin/settings/${encodeURIComponent(str(row.key))}`,
            { method: 'PUT', body: { value: values.value ?? '' } })}
          fields={[
            { name: 'key', labelKey: 'admin.settingKey', required: true },
            { name: 'value', labelKey: 'admin.settingValue', type: 'textarea' },
          ]}
          columns={[
            { labelKey: 'admin.settingKey', render: (r) => str(r.key) },
            { labelKey: 'admin.settingValue', render: (r) => str(r.value) },
          ]} rowKey="key" />
      ),
    },
    {
      id: 'audit', labelKey: 'admin.auditLogs', permissions: ['view_audit_logs'],
      render: () => (
        <CrudSection endpoint="/admin/audit-logs" canCreate={false} canEdit={false} canDelete={false}
          fields={[]}
          columns={[
            { labelKey: 'common.id', render: (r) => str(r.id) },
            { labelKey: 'admin.actor', render: (r) => str((r.user as Rec | undefined)?.name ?? r.user_id) },
            { labelKey: 'admin.actionName', render: (r) => str(r.action) },
            { labelKey: 'admin.target', render: (r) => str(r.target_type ?? r.subject_type) },
            { labelKey: 'admin.ipAddress', render: (r) => str(r.ip_address ?? r.ip) },
            { labelKey: 'common.createdAt', render: (r) => formatDate(locale, r.created_at) },
          ]} />
      ),
    },
  ];
  const allowed = sections.filter((s) =>
    s.permissions.length === 0
      ? !!me && (perms.length > 0 || role === 'root' || role === 'admin')
      : can(perms, role, ...s.permissions));
  if (!me || allowed.length === 0) {
    return (
      <div className="state card" role="alert">
        <h1>{t('admin.title')}</h1><p>{t('admin.denied')}</p>
      </div>
    );
  }
  const current = allowed.find((s) => s.id === section) ?? allowed[0];
  return (
    <div className="page">
      <h1>{t('admin.title')}</h1>
      <p className="muted">{t('auth.welcome', { name: me.user.name })}</p>
      <div className="tabs" role="tablist" aria-label={t('admin.title')}>
        {allowed.map((s) => (
          <button key={s.id} type="button" role="tab" aria-selected={current.id === s.id}
            className={current.id === s.id ? 'btn small' : 'btn secondary small'}
            onClick={() => setSection(s.id)}>{t(s.labelKey)}</button>
        ))}
      </div>
      <section aria-label={t(current.labelKey)}>{current.render()}</section>
    </div>
  );
}
