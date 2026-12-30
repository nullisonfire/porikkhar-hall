// Slice C academic sections: taxonomy, question bank (+ JSON import, AI
// import, import history), exams, reported questions.
import { useEffect, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError, AI_TIMEOUT_MS } from '../lib/api';
import { localized, str, unwrapRecord, num } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { formatNumber } from '../i18n/messages';
import type { MessageKey } from '../i18n/messages';
import { Icon } from '../components/icons';
import {
  Badge, Button, EmptyState, Field, MathText, Modal, Skeleton, StatusBadge, Switch, TabPanel, Tabs,
} from '../components/ui';
import {
  BoolBadge, CascadePicker, DateCell, DetailModal, FormModal, NumCell, Picker, ScrollRegion,
  Subline, TableSection, Unavailable, canForceDelete, clearOptionCache, deleteErrorMessage,
  emptyCascade, formatUsage, hasUsage, hasUsageData, isArchivedRow, isUnavailable, statusOptions,
  unarchivePayload, usageEntries, useAction, useConsole, useCrud, useDeleteWithToast, useOptions,
} from './AdminShared';
import type { CascadeValue, FieldDef } from './AdminShared';
import { BulkImportButton, SampleJsonButton, aiErrorText } from '../components/bulk-import';
import {
  buildQuestionImportBody, cascadeFromQuestion, questionImportErrors,
} from '../lib/question-import';

export { buildQuestionImportBody, cascadeFromQuestion };

// --- Taxonomy -----------------------------------------------------------------
type TaxKind = 'tracks' | 'levels' | 'subjects' | 'chapters';
const TAX_PARENT: Record<TaxKind, { field: string; resource: TaxKind } | null> = {
  tracks: null,
  levels: { field: 'track_id', resource: 'tracks' },
  subjects: { field: 'level_id', resource: 'levels' },
  chapters: { field: 'subject_id', resource: 'subjects' },
};

const rowActive = (r: Rec): boolean =>
  r.is_active !== false && r.is_active !== 0 && r.is_active !== '0';

/** Root-only permanent delete: usage counts + warning + password step-up.
 *  Sends DELETE {force:true, current_password}; step_up_required keeps the
 *  modal open prompting for the password again, blocked/forbidden errors
 *  show localized inline (never raw server text). */
function ForceDeleteModal({ path, label, row, usageKnown = true, onClose, onDone }: {
  path: string; label: string; row: Rec;
  /** False when the list row carries no usage data (question index may
   *  omit it): say so instead of claiming "no usage". */
  usageKnown?: boolean;
  onClose: () => void; onDone: () => void;
}) {
  const { t, locale } = useApp();
  const { deleteOne } = useDeleteWithToast();
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [passwordFailed, setPasswordFailed] = useState(false);
  const entries = usageEntries(row);
  const submit = async () => {
    if (!password || busy) return;
    setBusy(true); setError(''); setPasswordFailed(false);
    try {
      const outcome = await deleteOne(path, {
        body: { force: true, current_password: password },
        successKey: 'adm.delete.forceDone', throwOnError: true,
      });
      onDone();
      if (outcome && !outcome.archived) onClose();
      else if (outcome) setError(outcome.message);
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') setPasswordFailed(true);
      else setError(deleteErrorMessage(e, t));
    } finally { setBusy(false); setPassword(''); }
  };
  return (
    <Modal open onClose={onClose} titleKey="adm.delete.force">
      <div className="alert warn" role="alert">
        <Icon name="alert" size={18} />
        <span>
          <strong>{label || str(row.id)}</strong>
          {' '}{t('adm.delete.forceWarning')}
        </span>
      </div>
      {entries.length > 0 ? (
        <div className="ds-list u-mt-3">
          {entries.map((e) => (
            <div key={e.key} className="ds-list-row">
              <span className="u-meta">{t(e.labelKey)}</span>
              <span className="num">{formatNumber(locale, e.count)}</span>
            </div>
          ))}
        </div>
      ) : <p className="u-text-2 u-mt-3">{t(usageKnown ? 'adm.tax.noUsage' : 'adm.delete.usageUnknown')}</p>}
      {error && (
        <div className="alert error u-mt-3" role="alert">
          <Icon name="alert" size={18} />{error}
        </div>
      )}
      <form onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <Field labelKey="auth.password"
          error={passwordFailed ? t('adm.stepUp.failed') : undefined}>
          <input type="password" required autoComplete="current-password"
            value={password} onChange={(e) => setPassword(e.target.value)} />
        </Field>
        <p className="u-text-2 u-small">{t('adm.delete.forcePasswordHint')}</p>
        <div className="u-row u-mt-4">
          <Button variant="danger" type="submit" loading={busy} icon="trash"
            disabled={!password}>{t('adm.delete.force')}</Button>
          <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
        </div>
      </form>
    </Modal>
  );
}

function TaxonomyKind({ kind }: { kind: TaxKind }) {
  const { t, locale } = useApp();
  const { variant, can, isRoot } = useConsole();
  const { run: runAction } = useAction();
  const { deleteMany } = useDeleteWithToast();
  const [forceFor, setForceFor] = useState<{ row: Rec; reload: () => void } | null>(null);
  const [rows, setRows] = useState<Rec[]>([]);
  const [total, setTotal] = useState(0);
  const crud = useCrud(kind);
  const parent = TAX_PARENT[kind];
  const parentRows = useOptions(parent?.resource ?? 'tracks');
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [parentFilter, setParentFilter] = useState('');
  const [reloadKey, setReloadKey] = useState(0);
  const [parentValue, setParentValue] = useState('');
  const parentName = (id: unknown) => {
    const row = parentRows.find((r) => str(r.id) === str(id));
    return row ? localized(row, 'name', locale) : str(id);
  };
  const fields: FieldDef[] = [
    { name: 'name_bn', labelKey: 'common.nameBn', required: true },
    { name: 'name_en', labelKey: 'common.nameEn', required: true },
    { name: 'slug', labelKey: 'common.slug' },
    { name: 'description_bn', labelKey: 'common.descriptionBn', kind: 'textarea' },
    { name: 'description_en', labelKey: 'common.descriptionEn', kind: 'textarea' },
    ...(kind === 'levels' ? [{ name: 'is_free', labelKey: 'adm.tax.isFree', kind: 'switch' } as FieldDef] : []),
    ...(kind === 'tracks' ? [
      { name: 'color', labelKey: 'adm.tax.color' } as FieldDef,
      { name: 'icon', labelKey: 'adm.tax.icon' } as FieldDef,
    ] : []),
    { name: 'sort_order', labelKey: 'common.sortOrder', kind: 'number' },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const body = { ...payload };
    if (parent) body[parent.field] = parentValue ? Number(parentValue) : null;
    const ok = editing ? await crud.update(editing.id, body) : await crud.create(body);
    if (ok) { clearOptionCache(); setEditing(null); setCreating(false); }
    return ok;
  };
  const parentPicker = () => parent ? (
    <Picker labelKey="adm.parent" rows={parentRows} value={parentValue} required
      onChange={setParentValue} />
  ) : null;
  // Reorder renumbers sort_order for the ids sent, so it is only safe when
  // the table shows the complete sibling set: no parent (tracks), or a
  // parent filter chosen, and every row fits on the current page.
  const canReorder = can(`manage_${kind}`) && rows.length > 1
    && rows.length >= total && (!parent || !!parentFilter);
  const move = async (row: Rec, dir: -1 | 1, reload: () => void) => {
    const ordered = [...rows].sort((a, b) => num(a.sort_order) - num(b.sort_order));
    const idx = ordered.findIndex((r) => str(r.id) === str(row.id));
    const swap = idx + dir;
    if (idx < 0 || swap < 0 || swap >= ordered.length) return;
    [ordered[idx], ordered[swap]] = [ordered[swap], ordered[idx]];
    const ok = await runAction(() => api(`/admin/${kind}/reorder`, {
      method: 'POST', body: { ids: ordered.map((r) => num(r.id)) },
    }), 'adm.tax.reordered');
    if (ok) { clearOptionCache(); reload(); }
  };
  const reactivate = async (row: Rec, reload: () => void) => {
    const ok = await runAction(() => api(`/admin/${kind}/${str(row.id)}`, {
      method: 'PUT', body: { is_active: true },
    }), 'adm.delete.reactivated');
    if (ok) { clearOptionCache(); reload(); }
  };
  // In-use rows are deactivated by the server, not deleted — say so (with
  // the counts) before the admin confirms, not just in the toast after.
  const removeTax = (row: Rec, reload: () => void) => crud.remove(row, reload,
    hasUsage(row) ? {
      confirmKey: 'adm.tax.deleteInUseConfirm',
      confirmParams: { usage: formatUsage(row, locale, t) },
    } : undefined);
  return (
    <div>
      <div className="ds-toolbar">
        {parent && (
          <Picker labelKey="adm.parent" rows={parentRows} value={parentFilter}
            allKey="common.all" onChange={setParentFilter} />
        )}
        <span className="spacer" />
        {can(`manage_${kind}`) && (
          <BulkImportButton kind={kind}
            titleKey={kind === 'tracks' ? 'admin.tracks' : kind === 'levels' ? 'admin.levels'
              : kind === 'subjects' ? 'admin.subjects' : 'admin.chapters'}
            onImported={() => { clearOptionCache(); setReloadKey((v) => v + 1); }} />
        )}
        <Button variant={variant} size="sm" icon="plus" onClick={() => { setParentValue(parentFilter); setCreating(true); }}>{t('admin.newItem')}</Button>
      </div>
      <p className="u-text-2 u-small u-mb-4">{t('adm.tax.reorderHint')}</p>
      <TableSection
        endpoint={`/admin/${kind}`} searchParam="search" emptyIcon="layers" reloadKey={reloadKey}
        onData={(items, raw) => {
          setRows(items);
          setTotal(Number((raw.meta as Rec | undefined)?.total) || items.length);
        }}
        extraParams={parent && parentFilter ? { [parent.field]: parentFilter } : undefined}
        columns={[
          { key: 'name', labelKey: 'common.name', sort: 'sort_order',
            render: (r) => (
              <span>
                <strong>{localized(r, 'name', locale) || str(r.id)}</strong>
                {hasUsageData(r) && (
                  <Subline>{hasUsage(r)
                    ? t('adm.tax.usage', { usage: formatUsage(r, locale, t) })
                    : t('adm.tax.noUsage')}</Subline>
                )}
              </span>) },
          ...(parent ? [{ key: parent.field, labelKey: 'adm.parent' as MessageKey,
            render: (r: Rec) => parentName(r[parent.field]) }] : []),
          { key: 'slug', labelKey: 'common.slug', render: (r) => <span className="mono">{str(r.slug)}</span> },
          ...(kind === 'levels' ? [{ key: 'is_free', labelKey: 'adm.tax.isFree' as MessageKey,
            render: (r: Rec) => <BoolBadge value={r.is_free} /> }] : []),
          { key: 'sort_order', labelKey: 'common.sortOrder', render: (r) => <NumCell value={r.sort_order} /> },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={rowActive(r)} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/${kind}/${str(r.id)}`, { method: 'PUT', body: { is_active: true } });
            clearOptionCache();
          } },
          { labelKey: 'adm.bulkDeactivate', icon: 'ban', run: async (rows) => {
            for (const r of rows) await api(`/admin/${kind}/${str(r.id)}`, { method: 'PUT', body: { is_active: false } });
            clearOptionCache();
          } },
          { labelKey: 'adm.bulkDelete', icon: 'trash', danger: true,
            run: (rows) => deleteMany(rows.map((r) => `/admin/${kind}/${str(r.id)}`)) },
        ]}
        rowActions={(row, reload) => (
          <>
            {canReorder && (
              <>
                <Button variant="ghost" size="sm" icon="chevronUp"
                  aria-label={t('adm.tax.moveUp')} title={t('adm.tax.moveUp')}
                  onClick={() => void move(row, -1, reload)} />
                <Button variant="ghost" size="sm" icon="chevronDown"
                  aria-label={t('adm.tax.moveDown')} title={t('adm.tax.moveDown')}
                  onClick={() => void move(row, 1, reload)} />
              </>
            )}
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => { setParentValue(parent ? str(row[parent.field]) : ''); setEditing(row); }}>{t('common.edit')}</Button>
            {can(`manage_${kind}`) && !rowActive(row) && (
              <Button variant="secondary" size="sm" icon="checkCircle"
                onClick={() => void reactivate(row, reload)}>{t('adm.reactivate')}</Button>
            )}
            {can(`manage_${kind}`) && (
              <Button variant="danger" size="sm" icon="trash" onClick={() => void removeTax(row, reload)}>{t('common.delete')}</Button>
            )}
            {canForceDelete(isRoot) && (
              <Button variant="danger" size="sm" icon="trash"
                onClick={() => setForceFor({ row, reload })}>{t('adm.delete.force')}</Button>
            )}
          </>
        )}
      />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_active: true }} onClose={() => setCreating(false)} onSubmit={save}>
        {parentPicker()}
      </FormModal>
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save}>
        {parentPicker()}
      </FormModal>
      {canForceDelete(isRoot) && forceFor && (
        <ForceDeleteModal path={`/admin/${kind}/${str(forceFor.row.id)}`}
          label={localized(forceFor.row, 'name', locale) || str(forceFor.row.id)}
          row={forceFor.row}
          onClose={() => setForceFor(null)} onDone={forceFor.reload} />
      )}
    </div>
  );
}

export function TaxonomySection() {
  const { t } = useApp();
  const { can } = useConsole();
  const kinds = (['tracks', 'levels', 'subjects', 'chapters'] as TaxKind[])
    .filter((k) => can(`manage_${k}`));
  const [kind, setKind] = useState<TaxKind>(kinds[0] ?? 'tracks');
  const [importTick, setImportTick] = useState(0);
  if (!kinds.length) return <EmptyState icon="lock" titleKey="adm.denied.title" bodyKey="adm.denied.body" />;
  return (
    <div>
      <div className="u-row-between u-mb-4">
        <p className="u-text-2 u-small">{t('adm.tax.countsHint')}</p>
        {can('manage_tracks') && can('manage_levels') && can('manage_subjects') && can('manage_chapters') && (
          <BulkImportButton kind="taxonomy" titleKey="adm.sec.taxonomy"
            onImported={() => { clearOptionCache(); setImportTick((v) => v + 1); }} />
        )}
      </div>
      <Tabs idPrefix="adm-taxonomy" value={kind} onChange={setKind} ariaLabel={t('adm.sec.taxonomy')}
        options={kinds.map((k) => ({
          value: k,
          label: t(k === 'tracks' ? 'admin.tracks' : k === 'levels' ? 'admin.levels'
            : k === 'subjects' ? 'admin.subjects' : 'admin.chapters'),
        }))} />
      <TabPanel idPrefix="adm-taxonomy" value={kind} className="u-mt-4">
        <TaxonomyKind key={`${kind}-${importTick}`} kind={kind} />
      </TabPanel>
    </div>
  );
}

// --- Questions ------------------------------------------------------------------
interface QOption { body_bn: string; body_en: string; is_correct: boolean }

/** Which import defaults will apply: the picked track/level/subject/
 *  chapter by name, or "from JSON" where nothing is picked (the item's
 *  own ids — or pasted defaults — decide, server-validated). */
function ImportDefaultsLine({ cascade }: { cascade: CascadeValue }) {
  const { t, locale } = useApp();
  const tracks = useOptions('tracks');
  const levels = useOptions('levels');
  const subjects = useOptions('subjects');
  const chapters = useOptions('chapters');
  const nameOf = (rows: Rec[], id: string) => {
    if (!id) return t('adm.q.importFromJson');
    const row = rows.find((r) => str(r.id) === id);
    return row ? localized(row, 'name', locale) || id : id;
  };
  const parts = [
    `${t('adm.track')}: ${nameOf(tracks, cascade.track_id)}`,
    `${t('adm.level')}: ${nameOf(levels, cascade.level_id)}`,
    `${t('adm.subject')}: ${nameOf(subjects, cascade.subject_id)}`,
    `${t('adm.chapter')}: ${nameOf(chapters, cascade.chapter_id)}`,
  ];
  return (
    <p className="u-text-2 u-small" role="status">
      {t('adm.q.importDefaults', { defaults: parts.join(' · ') })}
    </p>
  );
}

function QuestionEditor({ open, initial, onClose, onSaved }: {
  open: boolean; initial: Rec | null; onClose: () => void; onSaved: () => void;
}) {
  const { t, locale } = useApp();
  const { variant } = useConsole();
  const { run, busy } = useAction();
  const [cascade, setCascade] = useState<CascadeValue>(emptyCascade);
  const [form, setForm] = useState<Record<string, string>>({});
  const [options, setOptions] = useState<QOption[]>([]);
  const [preview, setPreview] = useState(false);
  const subjectOptions = useOptions('subjects');
  const levelOptions = useOptions('levels');
  useEffect(() => {
    if (!open) return;
    const r = initial ?? {};
    // Prefill track/level too (serializer fields; the effect below
    // derives them from options when an older payload omits them).
    setCascade(cascadeFromQuestion(r, subjectOptions, levelOptions));
    setForm({
      body_bn: str(r.body_bn), body_en: str(r.body_en),
      explanation_bn: str(r.explanation_bn), explanation_en: str(r.explanation_en),
      type: str(r.type) || 'single_choice', difficulty: str(r.difficulty) || 'medium',
      access_scope: str(r.access_scope) || 'subscription', status: str(r.status) || 'draft',
      marks: str(r.marks) || '1', negative_marks: str(r.negative_marks) || '0',
      source: str(r.source), tags: Array.isArray(r.tags) ? r.tags.join(', ') : str(r.tags),
      image_url: str(r.image_url),
    });
    const opts = Array.isArray(r.options) ? (r.options as Rec[]) : [];
    setOptions(opts.length
      ? opts.map((o) => ({ body_bn: str(o.body_bn), body_en: str(o.body_en), is_correct: o.is_correct === true || o.is_correct === 1 }))
      : Array.from({ length: 4 }, (_, i) => ({ body_bn: '', body_en: '', is_correct: i === 0 })));
    setPreview(false);
    // Options may not have loaded yet; the fill-in effect below re-runs
    // cascadeFromQuestion when they arrive.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, initial]);
  // Async options: fill only still-blank track/level (never overwrite a
  // user pick) while the subject is still the question's own.
  useEffect(() => {
    if (!open || !initial) return;
    const derived = cascadeFromQuestion(initial, subjectOptions, levelOptions);
    if (!derived.track_id && !derived.level_id) return;
    setCascade((cur) => (cur.subject_id !== derived.subject_id
      || (cur.track_id && cur.level_id)
      ? cur
      : {
        ...cur,
        track_id: cur.track_id || derived.track_id,
        level_id: cur.level_id || derived.level_id,
      }));
  }, [open, initial, subjectOptions, levelOptions]);
  if (!open) return null;
  const set = (k: string, v: string) => setForm((cur) => ({ ...cur, [k]: v }));
  const save = async () => {
    const payload: Rec = {
      subject_id: Number(cascade.subject_id),
      chapter_id: cascade.chapter_id ? Number(cascade.chapter_id) : null,
      type: form.type, difficulty: form.difficulty, access_scope: form.access_scope,
      status: form.status, body_bn: form.body_bn || null, body_en: form.body_en || null,
      explanation_bn: form.explanation_bn || null, explanation_en: form.explanation_en || null,
      marks: Number(form.marks) || 1, negative_marks: Number(form.negative_marks) || 0,
      source: form.source || null,
      tags: form.tags ? form.tags.split(',').map((s) => s.trim()).filter(Boolean) : null,
      image_url: form.image_url || null,
      options: options.map((o, i) => ({ ...o, sort_order: i })),
    };
    const ok = await run(() => initial?.id
      ? api(`/admin/questions/${str(initial.id)}`, { method: 'PUT', body: payload })
      : api('/admin/questions', { method: 'POST', body: payload }), 'common.savedOk');
    if (ok) { onClose(); onSaved(); }
  };
  const previewBody = locale === 'bn' ? form.body_bn || form.body_en : form.body_en || form.body_bn;
  return (
    <Modal open={open} onClose={onClose} wide
      titleKey={initial?.id ? 'admin.editItem' : 'admin.newItem'}>
      <form onSubmit={(e) => { e.preventDefault(); void save(); }}>
        <CascadePicker value={cascade} onChange={setCascade} requiredSubject />
        <div className="grid cols-2">
          <Field labelKey="admin.questionBodyBn">
            <textarea value={form.body_bn ?? ''} onChange={(e) => set('body_bn', e.target.value)} rows={3} />
          </Field>
          <Field labelKey="admin.questionBodyEn">
            <textarea value={form.body_en ?? ''} onChange={(e) => set('body_en', e.target.value)} rows={3} />
          </Field>
        </div>
        <h3 className="ds-panel-title u-mb-4">{t('admin.options')}</h3>
        {options.map((o, i) => (
          <div key={i} className="u-row u-mb-4">
            <label className="u-stack-2 u-grow">
              <span className="u-meta">{t('admin.optionBn', { n: i + 1 })}</span>
              <input className="input" value={o.body_bn} onChange={(e) => setOptions((cur) =>
                cur.map((x, j) => (j === i ? { ...x, body_bn: e.target.value } : x)))} />
            </label>
            <label className="u-stack-2 u-grow">
              <span className="u-meta">{t('admin.optionEn', { n: i + 1 })}</span>
              <input className="input" value={o.body_en} onChange={(e) => setOptions((cur) =>
                cur.map((x, j) => (j === i ? { ...x, body_en: e.target.value } : x)))} />
            </label>
            <label className="perm-item">
              <input type="radio" name="correct-option" checked={o.is_correct}
                onChange={() => setOptions((cur) => cur.map((x, j) => ({ ...x, is_correct: j === i })))} />
              {t('adm.q.correct')}
            </label>
            {options.length > 2 && (
              <Button variant="ghost" size="sm" icon="trash" aria-label={t('adm.q.removeOption')}
                onClick={() => setOptions((cur) => cur.filter((_, j) => j !== i))} />
            )}
          </div>
        ))}
        {options.length < 10 && (
          <Button variant="secondary" size="sm" icon="plus"
            onClick={() => setOptions((cur) => [...cur, { body_bn: '', body_en: '', is_correct: false }])}>
            {t('adm.q.addOption')}
          </Button>
        )}
        <div className="grid cols-3 u-mt-3">
          <Field labelKey="admin.questionType">
            <select value={form.type} onChange={(e) => set('type', e.target.value)}>
              {['single_choice', 'multiple_choice', 'true_false'].map((v) => (
                <option key={v} value={v}>{t(`status.${v}` as MessageKey)}</option>
              ))}
            </select>
          </Field>
          <Field labelKey="adm.q.difficulty">
            <select value={form.difficulty} onChange={(e) => set('difficulty', e.target.value)}>
              {['easy', 'medium', 'hard'].map((v) => (
                <option key={v} value={v}>{t(`status.${v}` as MessageKey)}</option>
              ))}
            </select>
          </Field>
          <Field labelKey="admin.accessScope">
            <select value={form.access_scope} onChange={(e) => set('access_scope', e.target.value)}>
              {['free', 'subscription'].map((v) => (
                <option key={v} value={v}>{t(`status.${v}` as MessageKey)}</option>
              ))}
            </select>
          </Field>
          <Field labelKey="adm.q.status">
            <select value={form.status} onChange={(e) => set('status', e.target.value)}>
              {statusOptions(['draft', 'active', 'published', 'inactive', 'archived']).map((o) => (
                <option key={o.value} value={o.value}>{o.labelKey ? t(o.labelKey) : o.label}</option>
              ))}
            </select>
          </Field>
          <Field labelKey="admin.marks">
            <input type="number" step="any" min="0" value={form.marks}
              onChange={(e) => set('marks', e.target.value)} />
          </Field>
          <Field labelKey="admin.negativeMarks">
            <input type="number" step="any" min="0" value={form.negative_marks}
              onChange={(e) => set('negative_marks', e.target.value)} />
          </Field>
          <Field labelKey="adm.q.source">
            <input value={form.source} onChange={(e) => set('source', e.target.value)} />
          </Field>
          <Field labelKey="adm.q.tags">
            <input value={form.tags} onChange={(e) => set('tags', e.target.value)} />
          </Field>
          <Field labelKey="adm.q.imageUrl">
            <input value={form.image_url} onChange={(e) => set('image_url', e.target.value)} />
          </Field>
        </div>
        <div className="grid cols-2">
          <Field labelKey="admin.explanationBn">
            <textarea value={form.explanation_bn ?? ''} rows={2}
              onChange={(e) => set('explanation_bn', e.target.value)} />
          </Field>
          <Field labelKey="admin.explanationEn">
            <textarea value={form.explanation_en ?? ''} rows={2}
              onChange={(e) => set('explanation_en', e.target.value)} />
          </Field>
        </div>
        <div className="u-row u-mt-2 u-mb-4">
          <Switch checked={preview} onChange={setPreview} label={t('adm.studentPreview')} />
          <span>{t('adm.studentPreview')}</span>
        </div>
        {preview && (
          <div className="ds-panel u-mb-4">
            <p className="question-text"><MathText text={previewBody} /></p>
            {form.image_url ? <img src={form.image_url} alt={t('adm.preview')} /> : null}
            <div className="options-list">
              {options.map((o, i) => (
                <div key={i} className="option" aria-disabled="true">
                  <MathText text={(locale === 'bn' ? o.body_bn || o.body_en : o.body_en || o.body_bn)} />
                  {o.is_correct && <Badge tone="success" icon="check">{t('adm.q.correct')}</Badge>}
                </div>
              ))}
            </div>
          </div>
        )}
        <div className="u-row u-mt-6">
          <Button variant={variant} type="submit" loading={busy} icon="check">{t('common.save')}</Button>
          <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
        </div>
      </form>
    </Modal>
  );
}

function QuestionBank() {
  const { t, locale } = useApp();
  const { variant, can, isRoot } = useConsole();
  const crud = useCrud('questions');
  const { run: runAction } = useAction();
  const { deleteMany } = useDeleteWithToast();
  const [forceFor, setForceFor] = useState<{ row: Rec; reload: () => void } | null>(null);
  const subjects = useOptions('subjects');
  const tracks = useOptions('tracks');
  const levels = useOptions('levels');
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const optionName = (rows: Rec[], id: unknown) => {
    const row = rows.find((r) => str(r.id) === str(id));
    return row ? localized(row, 'name', locale) : '';
  };
  const subjectName = (id: unknown) => optionName(subjects, id) || str(id);
  // Serializer names (track_name_bn/en, …) win; option lookup is the
  // fallback for rows that only carry ids.
  const taxonomyLine = (r: Rec) => [
    localized(r, 'track_name', locale) || optionName(tracks, r.track_id),
    localized(r, 'level_name', locale) || optionName(levels, r.level_id),
    localized(r, 'subject_name', locale) || subjectName(r.subject_id),
    localized(r, 'chapter_name', locale),
  ].filter(Boolean).join(' · ');
  const bulkStatus = (status: string) => async (rows: Rec[]) => {
    await api('/admin/questions/bulk-status', { method: 'POST', body: { ids: rows.map((r) => num(r.id)), status } });
  };
  // Archived (attempted, kept for history) -> republish. Partial PUT:
  // update validation is all-`sometimes`, so {status} alone is valid.
  const unarchive = async (row: Rec, reload: () => void) => {
    const ok = await runAction(() => api(`/admin/questions/${str(row.id)}`, {
      method: 'PUT', body: unarchivePayload(),
    }), 'adm.q.unarchived');
    if (ok) reload();
  };
  // In-use questions are archived by the server, not deleted — warn with
  // the counts first when the row carries usage data.
  const removeQuestion = (row: Rec, reload: () => void) => crud.remove(row, reload,
    hasUsage(row) ? {
      confirmKey: 'adm.q.deleteInUseConfirm',
      confirmParams: { usage: formatUsage(row, locale, t) },
    } : undefined);
  return (
    <div>
      <TableSection
        endpoint="/admin/questions" searchParam="search" emptyIcon="fileCheck"
        searchPlaceholderKey="adm.q.searchHint" exportType="questions" reloadKey={reloadKey}
        filters={[
          { param: 'status', labelKey: 'adm.q.status', options: statusOptions(['draft', 'active', 'published', 'inactive', 'archived']) },
          { param: 'difficulty', labelKey: 'adm.q.difficulty', options: [
            { value: 'easy', labelKey: 'status.easy' }, { value: 'medium', labelKey: 'status.medium' },
            { value: 'hard', labelKey: 'status.hard' }] },
          { param: 'access_scope', labelKey: 'admin.accessScope', options: [
            { value: 'free', labelKey: 'status.free' }, { value: 'subscription', labelKey: 'status.subscription' }] },
          { param: 'track_id', labelKey: 'adm.track',
            options: tracks.map((s) => ({ value: str(s.id), label: localized(s, 'name', locale) })) },
          { param: 'level_id', labelKey: 'adm.level',
            options: levels.map((s) => ({ value: str(s.id), label: localized(s, 'name', locale) })) },
          { param: 'subject_id', labelKey: 'adm.subject',
            options: subjects.map((s) => ({ value: str(s.id), label: localized(s, 'name', locale) })) },
        ]}
        toolbar={<Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>}
        columns={[
          { key: 'body', labelKey: 'admin.question', render: (r) => (
            <span><MathText text={localized(r, 'body', locale).slice(0, 140)} />
              <Subline>{taxonomyLine(r)}</Subline>
              {hasUsageData(r) && (
                <Subline>{hasUsage(r)
                  ? t('adm.tax.usage', { usage: formatUsage(r, locale, t) })
                  : t('adm.tax.noUsage')}</Subline>
              )}</span>) },
          { key: 'difficulty', labelKey: 'adm.q.difficulty', render: (r) => <StatusBadge value={r.difficulty} /> },
          { key: 'access_scope', labelKey: 'admin.accessScope', render: (r) => <StatusBadge value={r.access_scope} /> },
          { key: 'status', labelKey: 'common.status' },
          { key: 'marks', labelKey: 'admin.marks', render: (r) => <NumCell value={r.marks} /> },
          { key: 'source', labelKey: 'adm.q.source' },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: bulkStatus('active') },
          { labelKey: 'adm.archive', icon: 'archive', run: bulkStatus('archived') },
          { labelKey: 'adm.bulkDelete', icon: 'trash', danger: true,
            run: (rows) => deleteMany(rows.map((r) => `/admin/questions/${str(r.id)}`)) },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            {isArchivedRow(row) && (
              <Button variant="secondary" size="sm" icon="checkCircle"
                onClick={() => void unarchive(row, reload)}>{t('adm.q.unarchive')}</Button>
            )}
            <Button variant="danger" size="sm" icon="trash" onClick={() => void removeQuestion(row, reload)}>{t('common.delete')}</Button>
            {canForceDelete(isRoot) && (
              <Button variant="danger" size="sm" icon="trash"
                onClick={() => setForceFor({ row, reload })}>{t('adm.delete.force')}</Button>
            )}
          </>
        )}
      />
      {canForceDelete(isRoot) && forceFor && (
        <ForceDeleteModal path={`/admin/questions/${str(forceFor.row.id)}`}
          label={localized(forceFor.row, 'body', locale).slice(0, 120) || str(forceFor.row.id)}
          row={forceFor.row} usageKnown={hasUsageData(forceFor.row)}
          onClose={() => setForceFor(null)} onDone={forceFor.reload} />
      )}
      {!can('import_questions') && null}
      <QuestionEditor open={creating} initial={null} onClose={() => setCreating(false)}
        onSaved={() => setReloadKey((v) => v + 1)} />
      <QuestionEditor open={!!editing} initial={editing} onClose={() => setEditing(null)}
        onSaved={() => setReloadKey((v) => v + 1)} />
    </div>
  );
}

function JsonImport() {
  const { t, locale } = useApp();
  const { variant, toast } = useConsole();
  const [cascade, setCascade] = useState<CascadeValue>(emptyCascade);
  const [text, setText] = useState('');
  interface Preview {
    fingerprint: string; total: number; valid: number; invalid: number;
    options: number; types: string; first: string; errors: string[];
  }
  const [preview, setPreview] = useState<Preview | null>(null);
  const [committed, setCommitted] = useState<number | null>(null);
  const [busy, setBusy] = useState<'preview' | 'commit' | null>(null);
  // Any text or cascade (incl. track/level) change stales the preview.
  const fingerprint = `${text.length}:${cascade.track_id}:${cascade.level_id}:${
    cascade.subject_id}:${cascade.chapter_id}:${
    [...text].reduce((a, c) => (a * 31 + c.charCodeAt(0)) >>> 0, 7)}`;
  const parse = (): { items: Rec[]; defaults: Rec | null } | null => {
    try {
      const data = JSON.parse(text) as unknown;
      if (Array.isArray(data)) return { items: data as Rec[], defaults: null };
      const rec = data as Rec;
      const items = Array.isArray(rec.questions) ? rec.questions
        : Array.isArray(rec.items) ? rec.items : null;
      if (!items) return null;
      const defaults = rec.defaults && typeof rec.defaults === 'object'
        && !Array.isArray(rec.defaults) ? rec.defaults as Rec : null;
      return { items: items as Rec[], defaults };
    } catch { return null; }
  };
  const formatErrors = (source: unknown): string[] =>
    questionImportErrors(source).map((e) => {
      const detail = e.field ? `${e.field}: ${e.message}` : e.message;
      return e.index === null
        ? detail
        : t('adm.q.importItemError', { n: e.index + 1, error: detail });
    });
  // Client-side counts only (types / first / options); validity and
  // per-item errors come from the server preview, which applies the
  // picked track/level/subject/chapter as defaults and flags items
  // whose own subject/chapter falls outside them. Nothing is saved.
  const clientCounts = (items: Rec[]) => {
    const typeCounts = new Map<string, number>();
    let optionTotal = 0;
    items.forEach((item) => {
      optionTotal += Array.isArray(item.options) ? item.options.length : 0;
      const type = str(item.type) || 'single_choice';
      typeCounts.set(type, (typeCounts.get(type) ?? 0) + 1);
    });
    return {
      options: optionTotal,
      types: [...typeCounts.entries()].map(([k, v]) => `${k}: ${v}`).join(', '),
      first: items.length ? localized(items[0], 'body', locale).slice(0, 120) : '',
    };
  };
  const dryRun = async () => {
    setCommitted(null);
    const parsed = parse();
    if (!parsed) {
      setPreview({
        fingerprint, total: 0, valid: 0, invalid: 0, options: 0,
        types: '', first: '', errors: [t('adm.site.invalidJson')],
      });
      return;
    }
    const counts = clientCounts(parsed.items);
    setBusy('preview');
    try {
      const res = await api<Rec>('/admin/questions/import/preview', {
        method: 'POST',
        body: buildQuestionImportBody(cascade, parsed.items, parsed.defaults),
      });
      const errors = formatErrors(res);
      const invalid = Number(res.invalid ?? NaN);
      setPreview({
        fingerprint,
        total: Number(res.total ?? parsed.items.length) || 0,
        valid: Number(res.valid ?? parsed.items.length) || 0,
        invalid: Number.isFinite(invalid) ? invalid : errors.length,
        ...counts, errors,
      });
    } catch (e) {
      const errors = formatErrors(e);
      setPreview({
        fingerprint, total: parsed.items.length, valid: 0,
        invalid: parsed.items.length, ...counts,
        errors: errors.length ? errors
          : [e instanceof ApiError ? t(e.messageKey) : t('common.error.body')],
      });
    } finally { setBusy(null); }
  };
  const previewCurrent = preview !== null && preview.fingerprint === fingerprint;
  const canCommit = previewCurrent && preview.invalid === 0
    && preview.errors.length === 0 && preview.total > 0 && busy === null;
  const commit = async () => {
    const parsed = parse();
    if (!parsed || !canCommit) return;
    setBusy('commit');
    try {
      // Items travel exactly as pasted; the server applies `defaults`.
      const res = await api<Rec>('/admin/questions/import', {
        method: 'POST',
        body: buildQuestionImportBody(cascade, parsed.items, parsed.defaults),
      });
      setCommitted(Number(res.imported ?? parsed.items.length));
      setPreview(null);
      toast(t('common.doneOk'));
    } catch (e) {
      // Per-index validation errors land in the preview area and block
      // re-commit until a fresh preview passes.
      const errors = formatErrors(e);
      if (errors.length) {
        const bad = new Set(questionImportErrors(e)
          .map((err) => err.index).filter((i) => i !== null));
        setPreview({
          fingerprint, total: parsed.items.length,
          valid: Math.max(0, parsed.items.length - bad.size),
          invalid: bad.size || errors.length,
          ...clientCounts(parsed.items), errors,
        });
      }
      toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
    } finally { setBusy(null); }
  };
  return (
    <div className="ds-panel">
      <p className="u-text-2">{t('admin.importHint')} {t('adm.q.importTargetHint')}</p>
      <CascadePicker value={cascade} onChange={setCascade} />
      <ImportDefaultsLine cascade={cascade} />
      <Field labelKey="admin.importJson">
        <textarea value={text} rows={10} className="mono" onChange={(e) => setText(e.target.value)} />
      </Field>
      <div className="row-actions">
        <SampleJsonButton kind="questions" onUse={setText} />
        <label className="btn secondary small">
          <Icon name="upload" size={16} />{t('adm.q.importFile')}
          <input type="file" accept=".json,application/json" hidden
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) void file.text().then(setText);
            }} />
        </label>
        <Button variant="secondary" icon="fileCheck" disabled={!text.trim() || busy !== null}
          loading={busy === 'preview'}
          onClick={() => void dryRun()}>{t('adm.q.importDryRun')}</Button>
        <Button variant={variant} icon="upload" loading={busy === 'commit'} disabled={!canCommit}
          onClick={() => void commit()}>{t('adm.q.importCommit')}</Button>
      </div>
      <p className="u-text-2">{t('adm.q.importCommitHint')}</p>
      {committed !== null && (
        <div className="alert ok u-mt-3" role="status">
          <strong>{t('adm.q.importValid', { count: committed })}</strong>
        </div>
      )}
      {preview && (
        <div className={`alert ${preview.errors.length ? 'error' : 'ok'} u-mt-3`} role="status">
          <div>
            <strong>{t('adm.q.importPreview', {
              total: preview.total, valid: preview.valid,
              invalid: preview.invalid, options: preview.options,
            })}</strong>
            <ImportDefaultsLine cascade={cascade} />
            {preview.types && <p className="u-mt-2">{t('adm.q.importPreviewTypes', { types: preview.types })}</p>}
            {preview.first && <p className="u-mt-2">{t('adm.q.importPreviewFirst', { body: preview.first })}</p>}
            {!previewCurrent && <p className="u-mt-2">{t('adm.q.importStalePreview')}</p>}
            {previewCurrent && preview.invalid > 0 && (
              <p className="u-mt-2">{t('adm.q.importMismatch')}</p>
            )}
            {preview.errors.slice(0, 20).map((e, i) => <p key={i} className="u-mt-2">{e}</p>)}
          </div>
        </div>
      )}
    </div>
  );
}

function ImportBatchDetail({ batch, onClose, onDone }: {
  batch: Rec; onClose: () => void; onDone: () => void;
}) {
  const { t, locale } = useApp();
  const { variant } = useConsole();
  const { run, busy } = useAction();
  const [drafts, setDrafts] = useState<Rec[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [picked, setPicked] = useState<Set<number>>(new Set());
  useEffect(() => {
    let live = true;
    api<unknown>(`/admin/imports/${str(batch.id)}`)
      .then((data) => {
        if (!live) return;
        const rec = unwrapRecord(data, 'import_batch', 'data');
        let list: unknown = rec.draft_questions ?? rec.drafts ?? [];
        if (typeof list === 'string') { try { list = JSON.parse(list); } catch { list = []; } }
        const arr = Array.isArray(list) ? list as Rec[] : [];
        setDrafts(arr);
        setPicked(new Set(arr.map((_, i) => i)));
      })
      .catch((e: unknown) => { if (live) setError(e); });
    return () => { live = false; };
  }, [batch.id]);
  const approve = async (all: boolean) => {
    const ok = await run(() => api(`/admin/imports/${str(batch.id)}/approve`, {
      method: 'POST',
      body: all ? {} : { indexes: [...picked].sort((a, b) => a - b) },
    }), 'common.doneOk');
    if (ok) { onClose(); onDone(); }
  };
  const reject = async () => {
    const ok = await run(() => api(`/admin/imports/${str(batch.id)}/reject`, { method: 'POST', body: {} }),
      'common.doneOk');
    if (ok) { onClose(); onDone(); }
  };
  return (
    <Modal open onClose={onClose} wide titleKey="adm.q.historyTab">
      {error ? <Unavailable error={error} />
        : drafts === null ? <Skeleton rows={4} variant="table" />
        : (
          <>
            <p><strong>{t('adm.q.draftQuestions', { count: drafts.length })}</strong>{' '}
              <StatusBadge value={batch.status} /></p>
            <ScrollRegion maxHeight={380}><div className="ds-list">
              {drafts.map((d, i) => (
                <label key={i} className="ds-list-row">
                  <input type="checkbox" checked={picked.has(i)} aria-label={t('adm.selectRow')}
                    onChange={(e) => setPicked((cur) => {
                      const next = new Set(cur);
                      if (e.target.checked) next.add(i); else next.delete(i);
                      return next;
                    })} />
                  <span>
                    <MathText text={localized(d, 'body', locale)} />
                    <Subline>
                      {(Array.isArray(d.options) ? d.options as Rec[] : [])
                        .map((o) => `${o.is_correct ? '✓ ' : ''}${localized(o, 'body', locale)}`).join(' · ')}
                    </Subline>
                  </span>
                </label>
              ))}
            </div></ScrollRegion>
            <div className="u-row u-mt-3">
              <Button variant={variant} icon="check" loading={busy} disabled={!picked.size}
                onClick={() => void approve(false)}>{t('adm.q.approveSelected')}</Button>
              <Button variant="secondary" icon="checkCircle" loading={busy}
                onClick={() => void approve(true)}>{t('adm.q.approveAll')}</Button>
              <Button variant="danger" icon="x" loading={busy}
                onClick={() => void reject()}>{t('adm.q.rejectBatch')}</Button>
            </div>
          </>
        )}
    </Modal>
  );
}

function AiImport({ onBatch }: { onBatch: (b: Rec) => void }) {
  const { t, locale } = useApp();
  const { variant, toast } = useConsole();
  const [cascade, setCascade] = useState<CascadeValue>(emptyCascade);
  const [text, setText] = useState('');
  const [count, setCount] = useState('10');
  const [busy, setBusy] = useState(false);
  const [unavailable, setUnavailable] = useState(false);
  const extract = async () => {
    setBusy(true); setUnavailable(false);
    try {
      const res = await api<Rec>('/admin/questions/ai-import', {
        method: 'POST', timeoutMs: AI_TIMEOUT_MS,
        body: {
          track_id: cascade.track_id ? Number(cascade.track_id) : null,
          level_id: cascade.level_id ? Number(cascade.level_id) : null,
          subject_id: Number(cascade.subject_id),
          chapter_id: cascade.chapter_id ? Number(cascade.chapter_id) : null,
          text, count: Number(count) || 10,
        },
      });
      const batch = unwrapRecord(res, 'import_batch', 'data');
      toast(t('adm.q.pendingReview'));
      onBatch(batch);
    } catch (e) {
      if (isUnavailable(e) || (e instanceof ApiError && (e.code === 'ai_not_configured' || e.status === 501))) {
        setUnavailable(true);
      } else {
        toast(aiErrorText(t, locale, e, text.length), 'danger');
      }
    } finally { setBusy(false); }
  };
  return (
    <div className="ds-panel">
      <p className="u-text-2">{t('adm.q.aiHint')}</p>
      {unavailable && <div className="alert warn" role="alert"><Icon name="alert" size={18} />{t('adm.q.aiUnavailable')}</div>}
      <CascadePicker value={cascade} onChange={setCascade} requiredSubject />
      <ImportDefaultsLine cascade={cascade} />
      <Field labelKey="adm.q.aiText">
        <textarea value={text} rows={8} disabled={busy}
          onChange={(e) => setText(e.target.value)} />
      </Field>
      <p className="u-text-2 u-small">
        {t('adm.import.aiChars', { count: formatNumber(locale, text.length) })}
      </p>
      {busy && (
        <div className="alert warn u-mt-3" role="status" aria-live="polite">
          <Icon name="sparkles" size={18} />{t('adm.import.aiWorking')}
        </div>
      )}
      <Field labelKey="adm.q.aiCount">
        <input type="number" min="1" max="50" value={count} onChange={(e) => setCount(e.target.value)} />
      </Field>
      <div className="row-actions">
        <Button variant={variant} icon="sparkles" loading={busy}
          disabled={!cascade.subject_id || !text.trim()} onClick={() => void extract()}>
          {t('adm.q.aiExtract')}
        </Button>
        <SampleJsonButton kind="questions" />
      </div>
    </div>
  );
}

function ImportHistory() {
  const { t } = useApp();
  const [detail, setDetail] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  return (
    <div>
      <TableSection endpoint="/admin/imports" searchParam={null} emptyIcon="history" reloadKey={reloadKey}
        filters={[
          { param: 'source', labelKey: 'adm.q.importSource', options: statusOptions(['json', 'ai']) },
          { param: 'status', labelKey: 'common.status',
            options: statusOptions(['pending_review', 'committed', 'rejected', 'draft']) },
        ]}
        columns={[
          { key: 'id', labelKey: 'adm.key', render: (r) => <span className="mono">{str(r.id)}</span> },
          { key: 'source', labelKey: 'adm.q.importSource' },
          { key: 'status', labelKey: 'common.status' },
          { key: 'question_count', labelKey: 'admin.questionCount', render: (r) => <NumCell value={r.question_count} /> },
          { key: 'imported_count', labelKey: 'adm.q.importedCount', render: (r) => <NumCell value={r.imported_count} /> },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        rowActions={(row) => (
          <Button variant="secondary" size="sm" icon="eye" onClick={() => setDetail(row)}>{t('common.view')}</Button>
        )} />
      {detail && (
        <ImportBatchDetail batch={detail} onClose={() => setDetail(null)}
          onDone={() => setReloadKey((v) => v + 1)} />
      )}
    </div>
  );
}

export function QuestionsSection() {
  const { t } = useApp();
  const { can } = useConsole();
  const [tab, setTab] = useState<'bank' | 'json' | 'ai' | 'history'>('bank');
  const [batch, setBatch] = useState<Rec | null>(null);
  const options = [
    { value: 'bank' as const, label: t('adm.q.bankTab'), icon: 'fileCheck' as const },
    ...(can('import_questions') ? [
      { value: 'json' as const, label: t('adm.q.importTab'), icon: 'upload' as const },
      { value: 'ai' as const, label: t('adm.q.aiTab'), icon: 'sparkles' as const },
      { value: 'history' as const, label: t('adm.q.historyTab'), icon: 'history' as const },
    ] : []),
  ];
  return (
    <div>
      <Tabs idPrefix="adm-questions" value={tab} onChange={setTab} ariaLabel={t('adm.sec.questions')} options={options} />
      <TabPanel idPrefix="adm-questions" value={tab} className="u-mt-4">
        {tab === 'bank' && <QuestionBank />}
        {tab === 'json' && <JsonImport />}
        {tab === 'ai' && <AiImport onBatch={setBatch} />}
        {tab === 'history' && <ImportHistory />}
      </TabPanel>
      {batch && <ImportBatchDetail batch={batch} onClose={() => setBatch(null)} onDone={() => setTab('history')} />}
    </div>
  );
}

// --- Exams ----------------------------------------------------------------------
export function ExamsSection() {
  const { t, locale } = useApp();
  const { variant, can, confirm, toast } = useConsole();
  const crud = useCrud('exams');
  const levels = useOptions('levels');
  const tracks = useOptions('tracks');
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'title_bn', labelKey: 'common.titleBn' },
    { name: 'title_en', labelKey: 'common.titleEn', required: true },
    { name: 'mode', labelKey: 'admin.mode', kind: 'select', required: true, options: [
      { value: 'practice', labelKey: 'status.practice' }, { value: 'adhoc', labelKey: 'status.adhoc' },
      { value: 'scheduled', labelKey: 'status.scheduled' }, { value: 'model_test', labelKey: 'status.model_test' }] },
    { name: 'track_id', labelKey: 'adm.track', kind: 'select',
      options: tracks.map((r) => ({ value: str(r.id), label: localized(r, 'name', locale) })) },
    { name: 'level_id', labelKey: 'adm.level', kind: 'select',
      options: levels.map((r) => ({ value: str(r.id), label: localized(r, 'name', locale) })) },
    { name: 'starts_at', labelKey: 'admin.windowStart', kind: 'datetime' },
    { name: 'ends_at', labelKey: 'admin.windowEnd', kind: 'datetime' },
    { name: 'duration_minutes', labelKey: 'admin.durationMinutes', kind: 'number' },
    { name: 'question_count', labelKey: 'admin.questionCount', kind: 'number' },
    { name: 'attempt_limit', labelKey: 'admin.attemptLimit', kind: 'number' },
    { name: 'negative_marking', labelKey: 'adm.exam.negativeMarking', kind: 'switch' },
    { name: 'leaderboard_enabled', labelKey: 'admin.leaderboard', kind: 'switch' },
    { name: 'status', labelKey: 'common.status', kind: 'select',
      options: statusOptions(['draft', 'active', 'archived']) },
  ];
  const save = async (payload: Rec) => {
    const body = { ...payload,
      track_id: payload.track_id ? Number(payload.track_id) : null,
      level_id: payload.level_id ? Number(payload.level_id) : null };
    const ok = editing ? await crud.update(editing.id, body) : await crud.create(body);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  const forceClose = async (row: Rec, reload: () => void) => {
    const ok = await confirm('adm.exam.forceCloseBody', {
      titleKey: 'adm.exam.forceCloseTitle', confirmKey: 'adm.exam.forceCloseYes', danger: true,
    });
    if (!ok) return;
    try {
      const res = await api<Rec>(`/admin/exams/${str(row.id)}/force-close`,
        { method: 'POST', body: {} });
      toast(t('adm.exam.forceClosed', { count: num(res.graded_attempts) }));
      reload();
    } catch (e) {
      toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
    }
  };
  const clone = async (row: Rec, reload: () => void) => {
    const { id: _id, created_at: _c, updated_at: _u, ...rest } = row;
    if (await crud.create({ ...rest, status: 'draft' })) reload();
  };
  return (
    <div>
      <TableSection endpoint="/admin/exams" searchParam={null} emptyIcon="clipboard" reloadKey={reloadKey}
        filters={[
          { param: 'mode', labelKey: 'admin.mode', options: [
            { value: 'practice', labelKey: 'status.practice' }, { value: 'adhoc', labelKey: 'status.adhoc' },
            { value: 'scheduled', labelKey: 'status.scheduled' }, { value: 'model_test', labelKey: 'status.model_test' }] },
          { param: 'status', labelKey: 'common.status', options: statusOptions(['draft', 'active', 'archived']) },
        ]}
        toolbar={(
          <>
            {can('manage_exams') && (
              <BulkImportButton kind="exams" titleKey="adm.sec.exams"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>
          </>
        )}
        columns={[
          { key: 'title_en', labelKey: 'common.titleEn', render: (r) => (
            <span><strong>{str(r.title_en) || '—'}</strong>
              <Subline>{str(r.title_bn)}</Subline></span>) },
          { key: 'mode', labelKey: 'admin.mode' },
          { key: 'status', labelKey: 'common.status' },
          { key: 'starts_at', labelKey: 'admin.windowStart', render: (r) => <DateCell value={r.starts_at} /> },
          { key: 'ends_at', labelKey: 'admin.windowEnd', render: (r) => <DateCell value={r.ends_at} /> },
          { key: 'question_count', labelKey: 'admin.questionCount', render: (r) => <NumCell value={r.question_count} /> },
          { key: 'attempt_limit', labelKey: 'admin.attemptLimit', render: (r) => <NumCell value={r.attempt_limit} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/exams/${str(r.id)}`, { method: 'PUT', body: { status: 'active' } });
          } },
          { labelKey: 'adm.archive', icon: 'archive', run: async (rows) => {
            for (const r of rows) await api(`/admin/exams/${str(r.id)}`, { method: 'PUT', body: { status: 'archived' } });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="secondary" size="sm" icon="copy" onClick={() => void clone(row, reload)}>{t('adm.exam.clone')}</Button>
            {str(row.status) === 'active' && (
              <Button variant="danger" size="sm" icon="ban" onClick={() => void forceClose(row, reload)}>
                {t('adm.exam.forceClose')}
              </Button>
            )}
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ mode: 'scheduled', status: 'draft', leaderboard_enabled: true }}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
    </div>
  );
}

// --- Reported questions -----------------------------------------------------------
export function ReportsSection() {
  const { t, locale } = useApp();
  const { run } = useAction();
  const [detail, setDetail] = useState<Rec | null>(null);
  const [fixing, setFixing] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const resolve = async (row: Rec, status: string, reload: () => void) => {
    if (await run(() => api(`/admin/question-reports/${str(row.id)}/resolve`,
      { method: 'POST', body: { status } }), 'common.doneOk')) reload();
  };
  const openFix = async (row: Rec) => {
    try {
      const data = await api<unknown>(`/admin/questions/${str(row.question_id)}`);
      setFixing(unwrapRecord(data, 'data', 'question'));
    } catch { setFixing({ id: row.question_id }); }
  };
  return (
    <div>
      <TableSection endpoint="/admin/question-reports" searchParam={null} emptyIcon="flag" reloadKey={reloadKey}
        filters={[{ param: 'status', labelKey: 'common.status',
          options: statusOptions(['open', 'reviewed', 'resolved', 'rejected']) }]}
        columns={[
          { key: 'question', labelKey: 'admin.question', render: (r) => {
            const q = (r.question ?? {}) as Rec;
            return <MathText text={localized(q, 'body', locale).slice(0, 120)} />;
          } },
          { key: 'reason', labelKey: 'admin.reportReason' },
          { key: 'user', labelKey: 'admin.reportedBy', render: (r) => {
            const u = (r.user ?? {}) as Rec;
            return <span>{str(u.name)}<Subline>{str(u.email)}</Subline></span>;
          } },
          { key: 'status', labelKey: 'common.status' },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        bulk={[
          { labelKey: 'adm.report.markResolved', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/question-reports/${str(r.id)}/resolve`, { method: 'POST', body: { status: 'resolved' } });
          } },
          { labelKey: 'adm.report.markRejected', icon: 'x', danger: true, run: async (rows) => {
            for (const r of rows) await api(`/admin/question-reports/${str(r.id)}/resolve`, { method: 'POST', body: { status: 'rejected' } });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => setDetail(row)}>{t('common.view')}</Button>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => void openFix(row)}>{t('adm.report.quickFix')}</Button>
            <Button variant="secondary" size="sm" icon="check" onClick={() => void resolve(row, 'resolved', reload)}>
              {t('adm.report.markResolved')}
            </Button>
          </>
        )} />
      <DetailModal open={!!detail} titleKey="adm.sec.reports" onClose={() => setDetail(null)}
        rows={detail ? [
          ['admin.reportReason', str(detail.reason)],
          ['common.status', <StatusBadge value={detail.status} />],
          ['adm.report.resolutionNote', str(detail.resolution_note)],
          ['common.createdAt', <DateCell value={detail.created_at} />],
        ] : []} />
      <QuestionEditor open={!!fixing} initial={fixing} onClose={() => setFixing(null)}
        onSaved={() => setReloadKey((v) => v + 1)} />
    </div>
  );
}
