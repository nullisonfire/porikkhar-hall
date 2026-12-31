// Slice C shared console kit: permission context, dense data table with
// search/filter/sort/pagination/selection/bulk/CSV export, generic form
// modal, cascade taxonomy pickers, honest unavailable state.
// Every string goes through t(); server data renders via expressions.
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api, apiBase, ApiError } from '../lib/api';
import { formatDate, formatMoney, localized, num, statusKey, str, unwrapList } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { formatNumber } from '../i18n/messages';
import { Icon } from '../components/icons';
import type { IconName } from '../components/icons';
import {
  Badge, Button, EmptyState, ErrorState, Field, Modal, Pagination, SearchInput, Skeleton, StatusBadge, Switch,
} from '../components/ui';
import type { Tone } from '../components/ui';
import {
  emptyScope, scopePayload, scopeSelectionError, scopeSelectionFromRecord,
} from '../lib/plans';
import type { ScopeSelection, ScopeType } from '../lib/plans';

export { formatDate, formatMoney, localized, num, str };
export type { Rec };

// --- Console context (toast + confirm + identity provided by AdminPages) ---
export interface ConsoleCtx {
  variant: 'admin' | 'root';
  isRoot: boolean;
  can: (...keys: string[]) => boolean;
  toast: (message: string, tone?: Tone) => void;
  confirm: (messageKey: MessageKey, opts?: { titleKey?: MessageKey; confirmKey?: MessageKey; danger?: boolean; params?: Record<string, string | number> }) => Promise<boolean>;
}
const Ctx = createContext<ConsoleCtx | null>(null);
export const ConsoleProvider = Ctx.Provider;
export function useConsole(): ConsoleCtx {
  const ctx = useContext(Ctx);
  if (!ctx) throw new Error('useConsole outside console');
  return ctx;
}

/** 404/501 from a not-yet-landed Slice D endpoint = honest unavailable. */
export const isUnavailable = (e: unknown): boolean =>
  e instanceof ApiError && (e.status === 404 || e.status === 501);

export function Unavailable({ error, onRetry }: { error?: unknown; onRetry?: () => void }) {
  const { t } = useApp();
  if (error && !isUnavailable(error)) return <ErrorState error={error} onRetry={onRetry} />;
  return (
    <EmptyState icon="wrench" titleKey="adm.unavailable.title" bodyKey="adm.unavailable.body"
      action={onRetry ? <Button variant="secondary" icon="refresh" onClick={onRetry}>{t('common.retry')}</Button> : undefined} />
  );
}

export function Denied({ rootOnly }: { rootOnly?: boolean }) {
  const { t, navigate } = useApp();
  return (
    <EmptyState icon="lock" titleKey="adm.denied.title"
      bodyKey={rootOnly ? 'adm.denied.rootOnly' : 'adm.denied.body'}
      action={rootOnly
        ? <Button icon="dashboard" onClick={() => navigate('/admin')}>{t('adm.goAdmin')}</Button>
        : undefined} />
  );
}

/** Run a mutation with busy state + toast; returns true on success. */
export function useAction() {
  const { t } = useApp();
  const { toast } = useConsole();
  const [busy, setBusy] = useState(false);
  const run = useCallback(async (
    fn: () => Promise<unknown>,
    successKey: MessageKey = 'common.doneOk',
  ): Promise<boolean> => {
    setBusy(true);
    try {
      await fn();
      toast(t(successKey));
      return true;
    } catch (e) {
      toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
      return false;
    } finally { setBusy(false); }
  }, [t, toast]);
  return { busy, run };
}

export const qs = (params: Record<string, string | number | undefined | null>): string => {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) {
    if (v !== undefined && v !== null && v !== '') p.set(k, String(v));
  }
  const s = p.toString();
  return s ? `?${s}` : '';
};

/** Nested user/plan/level cell: name + muted email/subtitle. */
export function PersonCell({ rec, fallback }: { rec: unknown; fallback?: unknown }) {
  const r = (rec ?? {}) as Rec;
  const name = str(r.name) || str(fallback);
  if (!name && !r.email) return <span className="u-text-2">{'—'}</span>;
  return (
    <span className="u-min-w-0 u-break-anywhere">
      <strong>{name}</strong>
      {r.email ? <Subline>{str(r.email)}</Subline> : null}
    </span>
  );
}

export function BoolBadge({ value }: { value: unknown }) {
  const { t } = useApp();
  return value
    ? <Badge tone="success">{t('common.active')}</Badge>
    : <Badge tone="neutral">{t('common.inactive')}</Badge>;
}

export function DateCell({ value }: { value: unknown }) {
  const { locale } = useApp();
  if (!value) return <span className="u-text-2">{'—'}</span>;
  return <span className="num date-cell">{formatDate(locale, value)}</span>;
}

export function MoneyCell({ value }: { value: unknown }) {
  const { locale } = useApp();
  return <span className="num">{formatMoney(locale, value)}</span>;
}

export function NumCell({ value }: { value: unknown }) {
  const { locale } = useApp();
  return <span className="num">{formatNumber(locale, num(value))}</span>;
}

// --- Design-system layout helpers (shared by every console section) -------
/** Muted secondary line under a primary cell value (email, subject, …). */
export function Subline({ children }: { children: ReactNode }) {
  return <span className="u-text-2 u-small u-break-anywhere" style={{ display: 'block' }}>{children}</span>;
}

/** Pre-wrapped body text (email/contact/policy bodies, JSON meta). */
export function PreWrap({ children }: { children: ReactNode }) {
  return <span className="u-break-anywhere" style={{ whiteSpace: 'pre-wrap' }}>{children}</span>;
}

/** Hairline panel with an optional quiet title row + actions. */
export function Panel({ titleKey, actions, className, children }: {
  titleKey?: MessageKey; actions?: ReactNode; className?: string; children: ReactNode;
}) {
  const { t } = useApp();
  return (
    <section className={className ? `ds-panel ${className}` : 'ds-panel'}>
      {(titleKey || actions) && (
        <div className="ds-panel-head">
          {titleKey && <h3 className="ds-panel-title">{t(titleKey)}</h3>}
          {actions}
        </div>
      )}
      {children}
    </section>
  );
}

export interface StatItem {
  labelKey: MessageKey; value: ReactNode; hint?: ReactNode;
  onClick?: () => void;
}
/** Divided stat panel — one hairline panel, never a row of stat cards.
 *  Chunks of four so the ds-stat-panel grid/divider rules hold. */
export function StatPanel({ items, className }: { items: StatItem[]; className?: string }) {
  const { t } = useApp();
  const chunks: StatItem[][] = [];
  for (let i = 0; i < items.length; i += 4) chunks.push(items.slice(i, i + 4));
  return (
    <div className={className ? `u-stack-4 ${className}` : 'u-stack-4'}>
      {chunks.map((chunk, ci) => (
        <div key={ci} className="ds-stat-panel">
          {chunk.map((item) => {
            const body = (
              <>
                <span className="ds-stat-label u-row-between">
                  {t(item.labelKey)}
                  {item.onClick && <Icon name="arrowRight" size={14} />}
                </span>
                <span className="ds-stat-value">{item.value}</span>
                {item.hint && <span className="ds-stat-hint">{item.hint}</span>}
              </>
            );
            return item.onClick ? (
              <button key={item.labelKey} type="button" className="stat-card" onClick={item.onClick}
                style={{
                  textAlign: 'start', background: 'none', font: 'inherit', color: 'inherit',
                  cursor: 'pointer', borderTop: 0, borderBottom: 0, borderInlineEnd: 0,
                }}>
                {body}
              </button>
            ) : (
              <div key={item.labelKey} className="stat-card">{body}</div>
            );
          })}
        </div>
      ))}
    </div>
  );
}

/** Scroll-capped list region (drafts, voucher codes, chat history). */
export function ScrollRegion({ maxHeight, children }: { maxHeight: number; children: ReactNode }) {
  return <div className="u-scroll-x" style={{ maxHeight, overflowY: 'auto' }}>{children}</div>;
}

// --- CSV -------------------------------------------------------------------
function csvCell(v: string): string {
  const guarded = /^[=+\-@\t\r]/.test(v) ? `'${v}` : v; // formula-injection guard
  return `"${guarded.replace(/"/g, '""')}"`;
}
export function downloadCsv(filename: string, headers: string[], rows: string[][]) {
  const body = [headers, ...rows].map((r) => r.map(csvCell).join(',')).join('\r\n');
  const url = URL.createObjectURL(new Blob([`﻿${body}`], { type: 'text/csv;charset=utf-8' }));
  const a = document.createElement('a');
  a.href = url; a.download = filename; a.click();
  URL.revokeObjectURL(url);
}

// --- Generic form modal ------------------------------------------------------
export interface FieldOption { value: string; labelKey?: MessageKey; label?: string }
export interface FieldDef {
  name: string; labelKey: MessageKey;
  kind?: 'text' | 'number' | 'textarea' | 'select' | 'switch' | 'datetime' | 'date' | 'email' | 'color'
    // Coverage picker (plan/voucher/grant): value is the JSON-encoded
    // ScopeSelection; toPayload expands it to scope_type/track_id/level_ids.
    | 'scope';
  options?: FieldOption[]; required?: boolean; hintKey?: MessageKey;
  /** Number inputs only: native bounds/step (server + validate re-check). */
  min?: number; max?: number; step?: number;
  /** Number inputs only: cap that applies only while a sibling field
   *  holds a given value (e.g. discount_value ≤99 only for percent). */
  maxWhen?: { field: string; equals: string; max: number };
}
export type FormValues = Record<string, string | boolean>;

const parseScopeValue = (v: unknown): ScopeSelection => {
  if (typeof v === 'string' && v) {
    try {
      const parsed = JSON.parse(v) as Partial<ScopeSelection>;
      if (parsed && ['all', 'track', 'levels'].includes(str(parsed.scope_type))) {
        return {
          scope_type: parsed.scope_type as ScopeType,
          track_id: str(parsed.track_id),
          level_ids: Array.isArray(parsed.level_ids) ? parsed.level_ids.map(str) : [],
        };
      }
    } catch { /* fall through to empty */ }
  }
  if (v && typeof v === 'object') return scopeSelectionFromRecord(v as Rec);
  return emptyScope();
};

/** Localised error key when a payload's scope trio is incomplete. */
export function scopeErrorKey(payload: Rec): MessageKey | null {
  if (!('scope_type' in payload)) return null;
  const error = scopeSelectionError({
    scope_type: str(payload.scope_type) as ScopeType,
    track_id: str(payload.track_id),
    level_ids: Array.isArray(payload.level_ids) ? payload.level_ids.map(str) : [],
  });
  return error === 'track' ? 'adm.scope.errTrack'
    : error === 'levels' ? 'adm.scope.errLevels' : null;
}

export function toFormValues(fields: FieldDef[], rec?: Rec | null): FormValues {
  const out: FormValues = {};
  for (const f of fields) {
    const v = rec?.[f.name];
    if (f.kind === 'scope') {
      // Edit prefill: the record itself carries scope_type/track/levels
      // (or legacy level_id); create initials may pass a selection object.
      out[f.name] = JSON.stringify(v && typeof v === 'object'
        ? parseScopeValue(v) : scopeSelectionFromRecord(rec));
    }
    else if (f.kind === 'switch') out[f.name] = v === true || v === 1 || v === '1';
    else if (f.kind === 'datetime') out[f.name] = v ? str(v).slice(0, 16) : '';
    else if (f.kind === 'date') out[f.name] = v ? str(v).slice(0, 10) : '';
    else out[f.name] = v === null || v === undefined ? '' : str(v);
  }
  return out;
}

/** Convert form values to an API payload (empty optional -> null). */
export function toPayload(fields: FieldDef[], values: FormValues): Rec {
  const out: Rec = {};
  for (const f of fields) {
    const v = values[f.name];
    if (f.kind === 'scope') Object.assign(out, scopePayload(parseScopeValue(v)));
    else if (f.kind === 'switch') out[f.name] = v === true;
    else if (v === '' || v === undefined) out[f.name] = f.required ? '' : null;
    else if (f.kind === 'number') out[f.name] = Number(v);
    else if (f.kind === 'datetime') out[f.name] = new Date(str(v)).toISOString();
    else out[f.name] = v;
  }
  return out;
}

export function FormFields({ fields, values, onChange }: {
  fields: FieldDef[]; values: FormValues;
  onChange: (name: string, value: string | boolean) => void;
}) {
  const { t } = useApp();
  return (
    <>
      {fields.map((f) => {
        const v = values[f.name];
        if (f.kind === 'scope') {
          return (
            <ScopePicker key={f.name} value={parseScopeValue(v)}
              onChange={(next) => onChange(f.name, JSON.stringify(next))} />
          );
        }
        if (f.kind === 'switch') {
          return (
            <div key={f.name} className="field u-row">
              <Switch checked={v === true} onChange={(nv) => onChange(f.name, nv)} label={t(f.labelKey)} />
              <span>{t(f.labelKey)}</span>
            </div>
          );
        }
        return (
          <Field key={f.name} labelKey={f.labelKey} hintKey={f.hintKey}>
            {f.kind === 'select' ? (
              <select value={str(v)} required={f.required}
                onChange={(e) => onChange(f.name, e.target.value)}>
                {!f.required && <option value="">{t('common.select')}</option>}
                {(f.options ?? []).map((o) => (
                  <option key={o.value} value={o.value}>{o.labelKey ? t(o.labelKey) : o.label}</option>
                ))}
              </select>
            ) : f.kind === 'textarea' ? (
              <textarea value={str(v)} required={f.required} rows={4}
                onChange={(e) => onChange(f.name, e.target.value)} />
            ) : (
              <input
                type={f.kind === 'number' ? 'number' : f.kind === 'datetime' ? 'datetime-local'
                  : f.kind === 'date' ? 'date' : f.kind === 'email' ? 'email'
                  : f.kind === 'color' ? 'color' : 'text'}
                value={str(v)} required={f.required}
                min={f.kind === 'number' ? f.min : undefined}
                max={f.kind === 'number'
                  ? (f.maxWhen && str(values[f.maxWhen.field]) === f.maxWhen.equals
                    ? f.maxWhen.max : f.max)
                  : undefined}
                step={f.kind === 'number' ? (f.step ?? 'any') : undefined}
                onChange={(e) => onChange(f.name, e.target.value)} />
            )}
          </Field>
        );
      })}
    </>
  );
}

export function FormModal({ open, titleKey, fields, initial, onClose, onSubmit, submitKey, validate, children }: {
  open: boolean; titleKey: MessageKey; fields: FieldDef[]; initial?: Rec | null;
  onClose: () => void;
  onSubmit: (payload: Rec, values: FormValues) => Promise<boolean>;
  submitKey?: MessageKey; children?: ReactNode;
  /**
   * Optional localised validation: return a message key to block the
   * submit with that bn/en error shown inline (native browser bubbles
   * would not follow the app locale), or null to proceed.
   */
  validate?: (payload: Rec) => MessageKey | null;
}) {
  const { t } = useApp();
  const { variant } = useConsole();
  const [values, setValues] = useState<FormValues>({});
  const [busy, setBusy] = useState(false);
  const [errorKey, setErrorKey] = useState<MessageKey | null>(null);
  const wasOpen = useRef(false);
  useEffect(() => {
    if (open && !wasOpen.current) { setValues(toFormValues(fields, initial)); setErrorKey(null); }
    wasOpen.current = open;
  }, [open, fields, initial]);
  if (!open) return null;
  const submit = async () => {
    const payload = toPayload(fields, values);
    const problem = validate?.(payload) ?? null;
    if (problem) { setErrorKey(problem); return; }
    setErrorKey(null);
    setBusy(true);
    const ok = await onSubmit(payload, values);
    setBusy(false);
    if (ok) onClose();
  };
  return (
    <Modal open={open} onClose={onClose} titleKey={titleKey} wide>
      <form noValidate={!!validate} onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <FormFields fields={fields} values={values}
          onChange={(name, value) => {
            setErrorKey(null);
            setValues((cur) => ({ ...cur, [name]: value }));
          }} />
        {errorKey && (
          <div className="alert error" role="alert">
            <Icon name="alert" size={18} />{t(errorKey)}
          </div>
        )}
        {children}
        <div className="u-row u-mt-4">
          <Button variant={variant} type="submit" loading={busy} icon="check">
            {t(submitKey ?? 'common.save')}
          </Button>
          <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
        </div>
      </form>
    </Modal>
  );
}

/** Read-only detail modal: hairline label/value rows. */
export function DetailModal({ open, titleKey, rows, onClose }: {
  open: boolean; titleKey: MessageKey;
  rows: [MessageKey, ReactNode][]; onClose: () => void;
}) {
  const { t } = useApp();
  if (!open) return null;
  return (
    <Modal open={open} onClose={onClose} titleKey={titleKey} wide>
      <div className="ds-list">
        {rows.map(([labelKey, value], i) => (
          <div key={`${labelKey}-${i}`} className="ds-list-row">
            <span className="u-meta">{t(labelKey)}</span>
            <span className="u-grow u-break-anywhere">{value ?? <span className="u-text-2">{'—'}</span>}</span>
          </div>
        ))}
      </div>
      <div className="u-row u-mt-4">
        <Button variant="secondary" onClick={onClose}>{t('common.close')}</Button>
      </div>
    </Modal>
  );
}

export const prettyJson = (v: unknown): string => {
  if (v === null || v === undefined || v === '') return '—';
  if (typeof v === 'string') return v;
  try { return JSON.stringify(v, null, 2); } catch { return str(v); }
};

// --- Taxonomy pickers ---------------------------------------------------------
const OPTION_CACHE_TTL_MS = 15_000;
const optionCache = new Map<string, { at: number; rows: Promise<Rec[]> }>();
/** Admin list first (includes inactive), public catalog as fallback.
 *  All pages are fetched (a >100-row taxonomy must not hide the
 *  selected chapter) and the cache expires, so taxonomy created or
 *  imported moments ago appears without a full page reload. */
export function fetchOptions(resource: 'tracks' | 'levels' | 'subjects' | 'chapters' | 'plans'): Promise<Rec[]> {
  const cached = optionCache.get(resource);
  if (cached && Date.now() - cached.at < OPTION_CACHE_TTL_MS) return cached.rows;
  const p = (async (): Promise<Rec[]> => {
    for (const base of [`/admin/${resource}`, `/catalog/${resource}`]) {
      try {
        const all: Rec[] = [];
        for (let page = 1; page <= 20; page++) {
          const data = await api<unknown>(`${base}?per_page=100&page=${page}`);
          const { items, pages } = unwrapList(data);
          all.push(...items);
          if (page >= pages || items.length === 0) break;
        }
        if (all.length || base.startsWith('/catalog')) return all;
      } catch { /* try next */ }
    }
    return [];
  })();
  optionCache.set(resource, { at: Date.now(), rows: p });
  return p;
}
export const clearOptionCache = () => optionCache.clear();

export function useOptions(resource: 'tracks' | 'levels' | 'subjects' | 'chapters' | 'plans'): Rec[] {
  const [rows, setRows] = useState<Rec[]>([]);
  useEffect(() => {
    let live = true;
    fetchOptions(resource).then((r) => { if (live) setRows(r); }).catch(() => undefined);
    return () => { live = false; };
  }, [resource]);
  return rows;
}

/** Rows for a picker select. A selected value missing from the loaded
 *  rows (stale cache, filtered parent, >100-row taxonomy) still gets
 *  its own option — otherwise the select silently falls back to the
 *  "Select / বাছাই করুন" placeholder and looks unspecified. */
export function pickerRows(rows: Rec[], value: string): Rec[] {
  if (!value || rows.some((r) => str(r.id) === value)) return rows;
  return [{ id: value, name_en: `#${value}`, name_bn: `#${value}` }, ...rows];
}

export function Picker({ labelKey, rows, value, onChange, required, allKey, disabled, placeholderKey }: {
  labelKey: MessageKey; rows: Rec[]; value: string;
  onChange: (v: string) => void; required?: boolean; allKey?: MessageKey;
  disabled?: boolean; placeholderKey?: MessageKey;
}) {
  const { t, locale } = useApp();
  return (
    <Field labelKey={labelKey}>
      <select value={value} required={required} disabled={disabled}
        aria-disabled={disabled || undefined}
        onChange={(e) => onChange(e.target.value)}>
        <option value="">{t(placeholderKey ?? allKey ?? 'common.select')}</option>
        {pickerRows(rows, value).map((r) => (
          <option key={str(r.id)} value={str(r.id)}>{localized(r, 'name', locale) || str(r.id)}</option>
        ))}
      </select>
    </Field>
  );
}

/**
 * Coverage picker shared by plan / voucher / grant editors: All levels,
 * one whole track, or selected levels (searchable checkboxes grouped by
 * track). State is the ScopeSelection from lib/plans; scopePayload()
 * turns it into scope_type/track_id/level_ids for the API. Selected ids
 * missing from the loaded taxonomy stay visible as #id rows so an edit
 * prefill is never silently dropped.
 */
export function ScopePicker({ value, onChange }: {
  value: ScopeSelection; onChange: (v: ScopeSelection) => void;
}) {
  const { t, locale } = useApp();
  const tracks = useOptions('tracks');
  const levels = useOptions('levels');
  const [query, setQuery] = useState('');
  const selected = new Set(value.level_ids);
  const trackName = (level: Rec): string => {
    const nested = (level.track ?? null) as Rec | null;
    const row = nested ?? tracks.find((r) => str(r.id) === str(level.track_id));
    return row ? localized(row, 'name', locale) || str(row.slug) : '';
  };
  const q = query.trim().toLowerCase();
  const matches = (level: Rec) => !q
    || [localized(level, 'name', 'bn'), localized(level, 'name', 'en'),
      str(level.slug), trackName(level)]
      .some((x) => x.toLowerCase().includes(q));
  // Group by track (taxonomy order); unknown-track levels last, plus
  // selected ids the taxonomy did not return.
  const groups: { key: string; title: string; rows: Rec[] }[] = [];
  const addToGroup = (key: string, title: string, row: Rec) => {
    const group = groups.find((g) => g.key === key);
    if (group) group.rows.push(row);
    else groups.push({ key, title, rows: [row] });
  };
  for (const level of levels.filter(matches)) {
    addToGroup(str(level.track_id) || trackName(level), trackName(level), level);
  }
  for (const id of value.level_ids) {
    if (!levels.some((l) => str(l.id) === id) && (!q || id.includes(q))) {
      addToGroup('', '', { id, name_en: `#${id}`, name_bn: `#${id}` });
    }
  }
  const toggle = (id: string, checked: boolean) => {
    const next = new Set(selected);
    if (checked) next.add(id); else next.delete(id);
    onChange({ ...value, level_ids: [...next] });
  };
  const error = scopeSelectionError(value);
  return (
    <div>
      <Field labelKey="adm.scope.label">
        <select value={value.scope_type} required
          onChange={(e) => onChange({ ...value, scope_type: e.target.value as ScopeType })}>
          <option value="all">{t('adm.scope.all')}</option>
          <option value="track">{t('adm.scope.track')}</option>
          <option value="levels">{t('adm.scope.levels')}</option>
        </select>
      </Field>
      {value.scope_type === 'track' && (
        <Picker labelKey="adm.track" rows={tracks} value={value.track_id} required
          onChange={(track_id) => onChange({ ...value, track_id })} />
      )}
      {value.scope_type === 'levels' && (
        <div>
          <label className="u-stack-2">
            <span className="u-meta">{t('adm.scope.searchLevels')}</span>
            <input className="input" type="search" value={query}
              placeholder={t('adm.scope.searchLevels')}
              onChange={(e) => setQuery(e.target.value)} />
          </label>
          <p className="u-text-2 u-small u-mt-2" role="status">
            {t('adm.scope.selectedCount', {
              count: formatNumber(locale, selected.size) })}
          </p>
          <ScrollRegion maxHeight={300}>
            {groups.length === 0
              ? <p className="u-text-2 u-small">{t('adm.scope.noLevels')}</p>
              : groups.map((group) => (
                <div key={group.key || 'unknown'} className="u-mt-3">
                  {group.title && <h4 className="u-meta">{group.title}</h4>}
                  <div className="perm-grid u-mt-2">
                    {group.rows.map((level) => (
                      <label key={str(level.id)} className="perm-item">
                        <input type="checkbox" checked={selected.has(str(level.id))}
                          onChange={(e) => toggle(str(level.id), e.target.checked)} />
                        {localized(level, 'name', locale) || str(level.id)}
                      </label>
                    ))}
                  </div>
                </div>
              ))}
          </ScrollRegion>
        </div>
      )}
      {error && (
        <p className="u-text-2 u-small u-mt-2" role="alert">
          {t(error === 'track' ? 'adm.scope.errTrack' : 'adm.scope.errLevels')}
        </p>
      )}
    </div>
  );
}

export interface CascadeValue { track_id: string; level_id: string; subject_id: string; chapter_id: string }
export const emptyCascade: CascadeValue = { track_id: '', level_id: '', subject_id: '', chapter_id: '' };

export function CascadePicker({ value, onChange, depth = 4, requiredSubject }: {
  value: CascadeValue; onChange: (v: CascadeValue) => void;
  depth?: 2 | 3 | 4; requiredSubject?: boolean;
}) {
  const tracks = useOptions('tracks');
  const levels = useOptions('levels');
  const subjects = useOptions('subjects');
  const chapters = useOptions('chapters');
  // Strict cascade: children only ever list rows under the chosen parent,
  // and stay disabled (with a "select parent first" placeholder) until
  // the parent is picked — no invalid combination is reachable, and the
  // untouched state shows no pre-filled wrong options.
  const fLevels = value.track_id
    ? levels.filter((l) => str(l.track_id) === value.track_id) : [];
  const fSubjects = value.level_id
    ? subjects.filter((s) => str(s.level_id) === value.level_id) : [];
  const fChapters = value.subject_id
    ? chapters.filter((c) => str(c.subject_id) === value.subject_id) : [];
  // Prefilled values (question editor) may carry a subject/chapter whose
  // parents were not derived yet: fill track/level from the loaded rows
  // once, so the gated selects unlock with the correct ancestry.
  const derivedFor = useRef('');
  useEffect(() => {
    const signature = `${value.track_id}/${value.level_id}/${value.subject_id}/${value.chapter_id}`;
    if (derivedFor.current === signature) return;
    let { track_id, level_id } = value;
    if (value.subject_id && !level_id) {
      const subject = subjects.find((x) => str(x.id) === value.subject_id);
      if (subject) level_id = str(subject.level_id);
    }
    if (level_id && !track_id) {
      const level = levels.find((x) => str(x.id) === level_id);
      if (level) track_id = str(level.track_id);
    }
    if (track_id !== value.track_id || level_id !== value.level_id) {
      derivedFor.current = `${track_id}/${level_id}/${value.subject_id}/${value.chapter_id}`;
      onChange({ ...value, track_id, level_id });
    } else if (subjects.length && levels.length) {
      derivedFor.current = signature;
    }
  }, [value, subjects, levels, onChange]);
  return (
    <div className="grid cols-2">
      <Picker labelKey="adm.track" rows={tracks} value={value.track_id}
        onChange={(v) => onChange({ track_id: v, level_id: '', subject_id: '', chapter_id: '' })} />
      <Picker labelKey="adm.level" rows={fLevels} value={value.level_id}
        disabled={!value.track_id}
        placeholderKey={!value.track_id ? 'adm.cascade.selectTrackFirst' : undefined}
        onChange={(v) => onChange({ ...value, level_id: v, subject_id: '', chapter_id: '' })} />
      {depth >= 3 && (
        <Picker labelKey="adm.subject" rows={fSubjects} value={value.subject_id}
          required={requiredSubject} disabled={!value.level_id}
          placeholderKey={!value.level_id ? 'adm.cascade.selectLevelFirst' : undefined}
          onChange={(v) => onChange({ ...value, subject_id: v, chapter_id: '' })} />
      )}
      {depth >= 4 && (
        <Picker labelKey="adm.chapter" rows={fChapters} value={value.chapter_id}
          disabled={!value.subject_id}
          placeholderKey={!value.subject_id ? 'adm.cascade.selectSubjectFirst' : undefined}
          onChange={(v) => onChange({ ...value, chapter_id: v })} />
      )}
    </div>
  );
}

// --- Delete-result handling ---------------------------------------------------
// DELETE may not delete: in-use taxonomy/questions/plans/vouchers/exams come
// back 200 {archived:true, deleted:false, message_en, message_bn, usage:{…}}.
// Every admin delete routes through here so the toast never claims "Deleted"
// for an archived/deactivated row and never shows raw JSON.
export interface UsageEntry { key: string; labelKey: MessageKey; count: number }
const USAGE_LABELS: Record<string, MessageKey> = {
  tracks: 'admin.tracks', levels: 'admin.levels', subjects: 'admin.subjects',
  chapters: 'admin.chapters', questions: 'adm.usage.questions',
  exams: 'adm.usage.exams', attempted_questions: 'adm.usage.attemptedQuestions',
  attempt_questions: 'adm.usage.attemptedQuestions',
  attempts: 'adm.user.attempts', subscription_plans: 'adm.sec.plans',
  subscriptions: 'adm.sec.subscriptions',
  orders: 'adm.sec.orders', redemptions: 'adm.usage.redemptions',
  vouchers: 'adm.sec.vouchers', plans: 'adm.sec.plans', users: 'adm.sec.users',
};

/** Usage counts from a row/result `usage` or `counts` bag (flat `*_count`
 *  fields as fallback). Only known keys, so labels always localize. */
export function usageEntries(source: unknown): UsageEntry[] {
  const rec = (source ?? {}) as Rec;
  const bag = [rec.usage, rec.counts].find(
    (v) => v && typeof v === 'object' && !Array.isArray(v)) as Rec | undefined;
  const out: UsageEntry[] = [];
  for (const [key, labelKey] of Object.entries(USAGE_LABELS)) {
    // Flat fallback: `attempts_count`, or a plain numeric `attempts` field
    // (question rows/results may carry either). Arrays/objects (relations
    // named e.g. `exams`) are never counts.
    const flat = rec[key];
    const raw = bag ? bag[key]
      : rec[`${key}_count`] ?? (typeof flat === 'number'
        || (typeof flat === 'string' && flat.trim() !== '' && Number.isFinite(Number(flat)))
        ? flat : undefined);
    if (raw === undefined || raw === null) continue;
    const count = Number(raw);
    if (Number.isFinite(count)) out.push({ key, labelKey, count });
  }
  return out;
}
export const hasUsageData = (source: unknown): boolean => usageEntries(source).length > 0;
export const hasUsage = (source: unknown): boolean =>
  usageEntries(source).some((e) => e.count > 0);

/** Force (permanent) delete is root-only in the UI; the server re-checks
 *  and answers force_delete_forbidden for anyone else. Non-root admins
 *  must never even see the button/modal. */
export const canForceDelete = (isRoot: boolean): boolean => isRoot === true;

/** Archived rows (e.g. an attempted question the server archived instead
 *  of deleting) get an Unarchive/Reactivate action. */
export const isArchivedRow = (row: unknown): boolean =>
  str(((row ?? {}) as Rec).status) === 'archived';

/** Unarchiving a question republishes it (the pre-archive status is not
 *  stored, so 'published' is the restore target). */
export const UNARCHIVE_STATUS = 'published' as const;
export const unarchivePayload = (): Rec => ({ status: UNARCHIVE_STATUS });

type Translate = (key: MessageKey, params?: Record<string, string | number>) => string;

/** "Levels: 2 · Questions: 14" for the non-zero counts, localized numerals. */
export function formatUsage(
  source: unknown, locale: 'bn' | 'en', t: Translate,
): string {
  return usageEntries(source).filter((e) => e.count > 0)
    .map((e) => `${t(e.labelKey)}: ${formatNumber(locale, e.count)}`).join(' · ');
}

export interface DeleteOutcome {
  archived: boolean; message: string; tone: Tone; usage: UsageEntry[];
}

/** Map a DELETE response to its toast. Archived -> warning with the server
 *  message in the UI locale (i18n fallback); deleted -> success. A server
 *  message that looks like raw JSON is never shown. */
export function deleteResultToast(
  result: unknown, locale: 'bn' | 'en', t: Translate,
  successKey: MessageKey = 'common.deletedOk',
): DeleteOutcome {
  const outer = (result ?? {}) as Rec;
  const nested = outer.data;
  const rec: Rec = nested && typeof nested === 'object' && !Array.isArray(nested)
    && ('archived' in nested || 'deleted' in nested
      || 'message_en' in nested || 'message_bn' in nested)
    ? { ...outer, ...(nested as Rec) } : outer;
  const raw = locale === 'bn'
    ? rec.message_bn ?? rec.message_en : rec.message_en ?? rec.message_bn;
  const server = typeof raw === 'string' ? raw.trim() : '';
  const message = server && !server.startsWith('{') && !server.startsWith('[')
    ? server : '';
  const archived = rec.archived === true || rec.deleted === false;
  if (archived) {
    // Never echo a "deleted" claim for an archived row, even if a server
    // message says so; the deactivated-in-use text (+ counts) is the truth.
    const claimsDeleted = message === t('common.deletedOk')
      || /^deleted\.?$/i.test(message);
    const base = message && !claimsDeleted
      ? message : t('adm.delete.deactivatedInUse');
    const counts = formatUsage(rec, locale, t);
    return {
      archived, tone: 'warning', usage: usageEntries(rec),
      message: counts ? `${base} (${counts})` : base,
    };
  }
  return {
    archived, tone: 'success', usage: usageEntries(rec),
    // An explicit success key (force delete, session revoke) wins over the
    // generic server text so the toast says what actually happened.
    message: successKey === 'common.deletedOk'
      ? message || t(successKey) : t(successKey),
  };
}

/** Localized delete/force-delete failure; never raw server text. */
export function deleteErrorMessage(e: unknown, t: Translate): string {
  if (e instanceof ApiError) {
    if (e.code === 'force_delete_blocked_attempted') return t('adm.delete.forceBlockedAttempted');
    if (e.code === 'force_delete_forbidden') return t('adm.delete.forceForbidden');
    if (e.code === 'step_up_required') return t('error.stepUpRequired');
    return t(e.messageKey);
  }
  return t('common.error.body');
}

export interface BulkResult { message: string; tone?: Tone }

/** Aggregate bulk-delete toast: deleted vs deactivated/archived vs failed. */
export function bulkDeleteSummary(
  counts: { deleted: number; archived: number; failed: number }, t: Translate,
): BulkResult {
  const { deleted, archived, failed } = counts;
  let message = deleted > 0 && archived > 0
    ? t('adm.delete.bulkMixed', { deleted, archived })
    : archived > 0 ? t('adm.delete.bulkArchived', { count: archived })
    : t('adm.delete.bulkDeleted', { count: deleted });
  if (failed > 0) message += `; ${t('adm.delete.bulkFailed', { count: failed })}`;
  return { message, tone: failed > 0 ? 'danger' : archived > 0 ? 'warning' : 'success' };
}

/** Shared DELETE wiring: one toast per outcome, picker cache invalidated. */
export function useDeleteWithToast() {
  const { t, locale } = useApp();
  const { toast } = useConsole();
  const deleteOne = useCallback(async (
    path: string,
    opts?: { body?: Rec; successKey?: MessageKey; throwOnError?: boolean },
  ): Promise<DeleteOutcome | null> => {
    try {
      const res = await api<unknown>(path, {
        method: 'DELETE', ...(opts?.body ? { body: opts.body } : {}),
      });
      const outcome = deleteResultToast(res, locale, t, opts?.successKey);
      clearOptionCache();
      toast(outcome.message, outcome.tone);
      return outcome;
    } catch (e) {
      if (opts?.throwOnError) throw e;
      toast(deleteErrorMessage(e, t), 'danger');
      return null;
    }
  }, [t, locale, toast]);
  /** Bulk delete: per-item outcomes tallied, one summary toast via the
   *  table's BulkResult channel (no per-item toast spam). */
  const deleteMany = useCallback(async (paths: string[]): Promise<BulkResult> => {
    let deleted = 0; let archived = 0; let failed = 0;
    for (const path of paths) {
      try {
        const res = await api<unknown>(path, { method: 'DELETE' });
        if (deleteResultToast(res, locale, t).archived) archived += 1;
        else deleted += 1;
      } catch { failed += 1; }
    }
    clearOptionCache();
    return bulkDeleteSummary({ deleted, archived, failed }, t);
  }, [t, locale]);
  return { deleteOne, deleteMany };
}

// --- Dense data table section -------------------------------------------------
export interface Col {
  key: string; labelKey: MessageKey; sort?: string;
  /** Right-align + tabular numerals (.ds-num). Money/count/score columns
   *  are also auto-detected by key when this is unset. */
  numeric?: boolean;
  render?: (row: Rec) => ReactNode;
}
const NUMERIC_KEY = /(amount|price|total|count|score|percent|marks|revenue|balance|duration|size_bytes|latency|version|sort_order|attempt_limit|per_user_limit|discount|usage|question_count|imported_count|redeemed)/;
const isNumericCol = (col: Col): boolean => col.numeric ?? NUMERIC_KEY.test(col.key);
export interface FilterDef { param: string; labelKey: MessageKey; options: FieldOption[] }
export interface BulkDef {
  labelKey: MessageKey; icon?: IconName; danger?: boolean;
  /** Return a BulkResult to replace the generic bulk-done toast (bulk
   *  delete reports deleted vs deactivated/archived this way). */
  run: (rows: Rec[], reload: () => void) => Promise<void | BulkResult>;
}

export function TableSection({
  endpoint, columns, filters = [], searchParam = 'q', dateRange = false,
  exportType, extraParams, rowActions, bulk = [], toolbar, selectable = true,
  emptyIcon = 'list', reloadKey = 0, onData, searchPlaceholderKey,
}: {
  endpoint: string; columns: Col[]; filters?: FilterDef[];
  searchParam?: 'q' | 'search' | null; dateRange?: boolean;
  exportType?: string; extraParams?: Record<string, string>;
  rowActions?: (row: Rec, reload: () => void) => ReactNode;
  bulk?: BulkDef[]; toolbar?: ReactNode; selectable?: boolean;
  emptyIcon?: IconName; reloadKey?: number;
  onData?: (items: Rec[], raw: Rec) => void;
  searchPlaceholderKey?: MessageKey;
}) {
  const { t, locale } = useApp();
  const { toast, confirm } = useConsole();
  const [q, setQ] = useState('');
  const [debouncedQ, setDebouncedQ] = useState('');
  const [filterVals, setFilterVals] = useState<Record<string, string>>({});
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [sort, setSort] = useState<{ key: string; dir: 'asc' | 'desc' } | null>(null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [items, setItems] = useState<Rec[]>([]);
  const [pages, setPages] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<unknown>(null);
  const [tick, setTick] = useState(0);
  const reload = useCallback(() => setTick((v) => v + 1), []);
  const extraKey = JSON.stringify(extraParams ?? {});

  useEffect(() => {
    const id = window.setTimeout(() => { setDebouncedQ(q.trim()); setPage(1); }, 350);
    return () => window.clearTimeout(id);
  }, [q]);

  const path = useMemo(() => endpoint + qs({
    page, per_page: perPage,
    ...(searchParam && debouncedQ ? { [searchParam]: debouncedQ } : {}),
    ...filterVals,
    ...(dateRange && from ? { from } : {}),
    ...(dateRange && to ? { to } : {}),
    ...(sort ? { sort: sort.key, direction: sort.dir } : {}),
    ...(JSON.parse(extraKey) as Record<string, string>),
  }), [endpoint, page, perPage, searchParam, debouncedQ, filterVals, dateRange, from, to, sort, extraKey]);

  useEffect(() => {
    let live = true;
    setLoading(true); setError(null);
    api<unknown>(path)
      .then((data) => {
        if (!live) return;
        const parsed = unwrapList(data);
        setItems(parsed.items); setPages(parsed.pages); setTotal(parsed.total);
        setSelected(new Set());
        onData?.(parsed.items, (data ?? {}) as Rec);
      })
      .catch((e: unknown) => { if (live) setError(e); })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
    // onData is a stable-enough callback from section components.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [path, tick, reloadKey]);

  const sortedItems = useMemo(() => {
    if (!sort) return items;
    const dir = sort.dir === 'asc' ? 1 : -1;
    return [...items].sort((a, b) => {
      const av = a[sort.key]; const bv = b[sort.key];
      const an = Number(av); const bn = Number(bv);
      if (!Number.isNaN(an) && !Number.isNaN(bn) && av !== null && bv !== null) return (an - bn) * dir;
      return str(av).localeCompare(str(bv)) * dir;
    });
  }, [items, sort]);

  const rowId = (row: Rec, i: number) => str(row.id ?? row.fingerprint ?? row.key ?? i);
  const selectedRows = sortedItems.filter((row, i) => selected.has(rowId(row, i)));
  const allSelected = sortedItems.length > 0 && selectedRows.length === sortedItems.length;

  const doExport = async () => {
    if (exportType) {
      try {
        const res = await fetch(`${apiBase}/admin/exports/${exportType}${qs({
          q: debouncedQ || undefined, status: filterVals.status,
          from: from || undefined, to: to || undefined,
        })}`, { credentials: 'include', headers: { Accept: 'text/csv' } });
        if (res.ok) {
          const url = URL.createObjectURL(await res.blob());
          const a = document.createElement('a');
          a.href = url; a.download = `${exportType}.csv`; a.click();
          URL.revokeObjectURL(url);
          toast(t('adm.exportOk'));
          return;
        }
      } catch { /* fall through to client CSV */ }
      toast(t('adm.exportFallback'), 'warning');
    }
    downloadCsv(
      `${endpoint.replace(/[^a-z0-9]+/gi, '-')}.csv`,
      columns.map((c) => t(c.labelKey)),
      sortedItems.map((row) => columns.map((c) => {
        const v = row[c.key];
        return v && typeof v === 'object' ? prettyJson(v) : str(v);
      })),
    );
    if (!exportType) toast(t('adm.exportOk'));
  };

  const runBulk = async (def: BulkDef) => {
    if (!(await confirm('adm.bulkConfirm', { danger: def.danger, params: { count: selectedRows.length } }))) return;
    let ok = 0; let fail = 0;
    let summary: BulkResult | void = undefined;
    try {
      summary = await def.run(selectedRows, reload);
      ok = selectedRows.length;
    } catch { fail = selectedRows.length; }
    if (summary && !fail) toast(summary.message, summary.tone ?? 'success');
    else {
      toast(fail ? t('adm.bulkPartial', { ok, fail }) : t('adm.bulkDone', { count: ok }),
        fail ? 'danger' : 'success');
    }
    setSelected(new Set());
    reload();
  };

  const toggleSort = (col: Col) => {
    const key = col.sort ?? col.key;
    setSort((cur) => cur?.key === key
      ? { key, dir: cur.dir === 'asc' ? 'desc' : 'asc' }
      : { key, dir: 'asc' });
    setPage(1);
  };

  const hasActiveFilters = !!debouncedQ || !!from || !!to
    || Object.values(filterVals).some(Boolean);
  const clearFilters = () => {
    setQ(''); setDebouncedQ(''); setFilterVals({}); setFrom(''); setTo(''); setPage(1);
  };
  return (
    <div>
      <div className="ds-toolbar">
        {searchParam && (
          <SearchInput type="search" value={q}
            placeholder={t(searchPlaceholderKey ?? 'common.searchPlaceholder')}
            ariaLabel={t('common.search')}
            onChange={(e) => setQ(e.target.value)} />
        )}
        {filters.map((f) => (
          <label key={f.param} className="field u-stack-2 u-min-w-0">
            <span className="u-meta">{t(f.labelKey)}</span>
            <select className="input" value={filterVals[f.param] ?? ''}
              onChange={(e) => { setFilterVals((cur) => ({ ...cur, [f.param]: e.target.value })); setPage(1); }}>
              <option value="">{t('common.all')}</option>
              {f.options.map((o) => (
                <option key={o.value} value={o.value}>{o.labelKey ? t(o.labelKey) : o.label}</option>
              ))}
            </select>
          </label>
        ))}
        {dateRange && (
          <>
            <label className="field u-stack-2 u-min-w-0">
              <span className="u-meta">{t('adm.from')}</span>
              <input className="input" type="date" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} />
            </label>
            <label className="field u-stack-2 u-min-w-0">
              <span className="u-meta">{t('adm.to')}</span>
              <input className="input" type="date" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} />
            </label>
          </>
        )}
        <label className="field u-stack-2 u-min-w-0">
          <span className="u-meta">{t('adm.perPage')}</span>
          <select className="input" value={perPage} onChange={(e) => { setPerPage(Number(e.target.value)); setPage(1); }}>
            {[10, 20, 50].map((n) => <option key={n} value={n}>{formatNumber(locale, n)}</option>)}
          </select>
        </label>
        {hasActiveFilters && (
          <Button variant="ghost" size="sm" icon="x" onClick={clearFilters}>
            {t('adm.clearFilters')}
          </Button>
        )}
        <span className="spacer" />
        {toolbar}
        <Button variant="secondary" size="sm" icon="refresh" onClick={reload}>{t('adm.refresh')}</Button>
        <Button variant="secondary" size="sm" icon="download" onClick={() => void doExport()}>
          {t('adm.exportCsv')}
        </Button>
      </div>

      {selectedRows.length > 0 && bulk.length > 0 && (
        <div className="alert info u-row" role="status">
          <strong>{t('adm.selected', { count: selectedRows.length })}</strong>
          <span className="row-actions">
            {bulk.map((def) => (
              <Button key={def.labelKey} size="sm" icon={def.icon}
                variant={def.danger ? 'danger' : 'secondary'}
                onClick={() => void runBulk(def)}>{t(def.labelKey)}</Button>
            ))}
          </span>
          <Button variant="ghost" size="sm" icon="x" onClick={() => setSelected(new Set())}>
            {t('adm.clearSelection')}
          </Button>
        </div>
      )}

      {loading ? <Skeleton rows={5} variant="table" />
        : error ? <Unavailable error={error} onRetry={reload} />
        : sortedItems.length === 0 ? <EmptyState icon={emptyIcon} />
        : (
          <>
            <div className="table-wrap" tabIndex={0} role="region" aria-label={t('common.tableRegion')}>
              <table className="table">
                <thead>
                  <tr>
                    {selectable && bulk.length > 0 && (
                      <th scope="col">
                        <input type="checkbox" checked={allSelected} aria-label={t('adm.selectAll')}
                          onChange={(e) => setSelected(e.target.checked
                            ? new Set(sortedItems.map((row, i) => rowId(row, i)))
                            : new Set())} />
                      </th>
                    )}
                    {columns.map((col) => (
                      <th key={col.key} scope="col"
                        className={isNumericCol(col) ? 'ds-num' : undefined}
                        aria-sort={sort?.key === (col.sort ?? col.key)
                          ? (sort.dir === 'asc' ? 'ascending' : 'descending') : undefined}>
                        <button type="button" className="btn ghost small"
                          aria-label={t('adm.sortBy', { label: t(col.labelKey) })}
                          onClick={() => toggleSort(col)}>
                          {t(col.labelKey)}
                          {sort?.key === (col.sort ?? col.key) && (
                            <Icon name={sort.dir === 'asc' ? 'chevronDown' : 'chevronRight'} size={14} />
                          )}
                        </button>
                      </th>
                    ))}
                    {rowActions && <th scope="col">{t('common.actions')}</th>}
                  </tr>
                </thead>
                <tbody>
                  {sortedItems.map((row, i) => {
                    const id = rowId(row, i);
                    return (
                      <tr key={id}>
                        {selectable && bulk.length > 0 && (
                          <td data-label={t('adm.selectRow')}>
                            <input type="checkbox" checked={selected.has(id)}
                              aria-label={t('adm.selectRow')}
                              onChange={(e) => setSelected((cur) => {
                                const next = new Set(cur);
                                if (e.target.checked) next.add(id); else next.delete(id);
                                return next;
                              })} />
                          </td>
                        )}
                        {columns.map((col) => (
                          <td key={col.key} data-label={t(col.labelKey)}
                            className={isNumericCol(col) ? 'ds-num' : undefined}>
                            {col.render ? col.render(row)
                              : col.key === 'status' || col.key === 'role' || col.key === 'mode'
                                ? <StatusBadge value={row[col.key]} />
                                : str(row[col.key]) || <span className="u-text-2">{'—'}</span>}
                          </td>
                        ))}
                        {rowActions && (
                          <td data-label={t('common.actions')}>
                            <span className="row-actions">{rowActions(row, reload)}</span>
                          </td>
                        )}
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="u-row">
              <Pagination page={page} pages={pages} onPage={setPage} />
              <span className="u-meta">{t('common.total', { count: formatNumber(locale, total) })}</span>
            </div>
          </>
        )}
    </div>
  );
}

/** Standard create/edit/delete CRUD wiring for a REST resource. Delete
 *  goes through useDeleteWithToast: an in-use row the server archives /
 *  deactivates toasts that (warning, localized), never a false "Deleted". */
export function useCrud(resource: string) {
  const { confirm } = useConsole();
  const { run, busy } = useAction();
  const { deleteOne } = useDeleteWithToast();
  const create = (payload: Rec) => run(() => api(`/admin/${resource}`, { method: 'POST', body: payload }), 'common.savedOk');
  const update = (id: unknown, payload: Rec) =>
    run(() => api(`/admin/${resource}/${str(id)}`, { method: 'PUT', body: payload }), 'common.savedOk');
  const remove = async (
    row: Rec, reload: () => void,
    opts?: {
      confirmKey?: MessageKey;
      confirmParams?: Record<string, string | number>;
    },
  ): Promise<boolean> => {
    if (!(await confirm(opts?.confirmKey ?? 'common.confirmDelete',
      { danger: true, params: opts?.confirmParams }))) return false;
    const outcome = await deleteOne(`/admin/${resource}/${str(row.id)}`);
    if (outcome) { reload(); return true; }
    return false;
  };
  return { create, update, remove, busy, run };
}

/** Enum filter/form options localized via status.* keys (bn/en); an
 *  unmapped value falls back to the raw server enum, never invented text. */
export const statusOptions = (values: string[]): FieldOption[] =>
  values.map((v) => {
    const key = statusKey(v);
    return key ? { value: v, labelKey: key } : { value: v, label: v }; // scan-allow: raw-enum-fallback (unmapped server enum only)
  });
