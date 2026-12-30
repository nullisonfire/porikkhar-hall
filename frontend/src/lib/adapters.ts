// Defensive adapters for list/record payloads. Backend endpoints added in
// parallel may return {data,meta}, {items}, a bare array, or a wrapped
// record — UI code only ever sees the normalized shapes below.
import type { MessageKey } from '../i18n/messages';

export type Rec = Record<string, unknown>;

export interface Page<T = Rec> { items: T[]; page: number; pages: number; total: number }

export function unwrapList<T = Rec>(raw: unknown): Page<T> {
  const obj = (raw ?? {}) as Rec;
  const arr = Array.isArray(raw) ? raw
    : Array.isArray(obj.data) ? obj.data
    : Array.isArray(obj.items) ? obj.items
    : Array.isArray(obj.results) ? obj.results : [];
  const meta = (obj.meta ?? {}) as Rec;
  const total = Number(meta.total ?? obj.total ?? arr.length) || arr.length;
  const perPage = Number(meta.per_page ?? arr.length) || arr.length || 1;
  return {
    items: arr as T[],
    page: Number(meta.current_page ?? obj.page ?? 1) || 1,
    pages: Number(meta.last_page ?? Math.max(1, Math.ceil(total / perPage))) || 1,
    total,
  };
}

export function unwrapRecord(raw: unknown, ...keys: string[]): Rec {
  const obj = (raw ?? {}) as Rec;
  for (const k of keys) {
    if (obj[k] && typeof obj[k] === 'object') return obj[k] as Rec;
  }
  return obj;
}

export const str = (v: unknown): string =>
  v === null || v === undefined ? '' : String(v);
export const num = (v: unknown): number => Number(v) || 0;

/** Bilingual record field: name_bn/name_en, title_*, body_* with fallback. */
export function localized(rec: Rec, base: string, locale: 'bn' | 'en'): string {
  const bn = str(rec[`${base}_bn`]);
  const en = str(rec[`${base}_en`]);
  return (locale === 'bn' ? bn || en : en || bn) || str(rec[base]);
}

const STATUS_KEYS: Record<string, MessageKey> = {
  pending: 'status.pending', payment_submitted: 'status.payment_submitted',
  approved: 'status.approved', rejected: 'status.rejected', cancelled: 'status.cancelled',
  active: 'status.active', inactive: 'status.inactive', suspended: 'status.suspended',
  banned: 'status.banned', open: 'status.open', closed: 'status.closed',
  in_progress: 'status.in_progress', submitted: 'status.submitted', graded: 'status.graded',
  expired: 'status.expired', abandoned: 'status.abandoned', draft: 'status.draft',
  published: 'status.published', archived: 'status.archived', resolved: 'status.resolved',
  student: 'status.student', admin: 'status.admin', root: 'status.root',
  free: 'status.free', subscription: 'status.subscription', practice: 'status.practice',
  adhoc: 'status.adhoc', scheduled: 'status.scheduled', model_test: 'status.model_test',
  easy: 'status.easy', medium: 'status.medium', hard: 'status.hard',
  single_choice: 'status.single_choice', multiple_choice: 'status.multiple_choice',
  true_false: 'status.true_false', numeric: 'status.numeric',
  passage: 'status.passage',
  access: 'status.access', discount: 'status.discount',
  percent: 'status.percent', fixed: 'status.fixed',
  pending_review: 'status.pending_review', committed: 'status.committed',
  invalidated: 'status.invalidated', refunded: 'status.refunded',
  queued: 'status.queued', sent: 'status.sent', failed: 'status.failed',
  new: 'status.new', read: 'status.read', replied: 'status.replied',
  spam: 'status.spam', reviewing: 'status.reviewing', dismissed: 'status.dismissed',
  info: 'status.info', warning: 'status.warning', critical: 'status.critical',
  terms: 'status.terms', privacy: 'status.privacy', refund: 'status.refund',
  json: 'status.json', ai: 'status.ai', reviewed: 'status.reviewed',
};

/** Status/role/mode value -> i18n key, or null for unknown (show raw value,
 *  which is server data, not UI text). */
export function statusKey(value: unknown): MessageKey | null {
  return STATUS_KEYS[str(value)] ?? null;
}

export function formatMoney(locale: 'bn' | 'en', value: unknown): string {
  return new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
    { style: 'currency', currency: 'BDT', maximumFractionDigits: 2 }).format(num(value));
}

export function formatDate(locale: 'bn' | 'en', value: unknown): string {
  const d = new Date(str(value));
  if (Number.isNaN(d.getTime())) return str(value);
  return new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
    { dateStyle: 'medium', timeStyle: 'short' }).format(d);
}

/** Permission check mirroring backend keys; root ('*' or role root) passes. */
export function can(permissions: string[] | undefined, role: string | undefined,
  ...keys: string[]): boolean {
  if (role === 'root' || permissions?.includes('*')) return true;
  return keys.some((k) => permissions?.includes(k));
}
