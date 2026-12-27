import { Component } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { ApiError } from '../lib/api';

export function Skeleton({ rows = 3 }: { rows?: number }) {
  const { t } = useApp();
  return (
    <div className="skeleton" role="status" aria-label={t('common.loading')}>
      {Array.from({ length: rows }, (_, i) => (
        <div key={i} className={i === 0 ? 'tall' : undefined} aria-hidden="true" />
      ))}
    </div>
  );
}

export function EmptyState() {
  const { t } = useApp();
  return (
    <div className="state card">
      <h2>{t('common.empty.title')}</h2>
      <p className="muted">{t('common.empty.body')}</p>
    </div>
  );
}

export function ErrorState({ error, onRetry }: { error: unknown; onRetry?: () => void }) {
  const { t } = useApp();
  const apiErr = error instanceof ApiError ? error : null;
  return (
    <div className="state card" role="alert">
      <h2>{t('common.error.title')}</h2>
      <p>{apiErr ? t(apiErr.messageKey) : t('common.error.body')}</p>
      {apiErr?.correlationId && (
        <p className="muted">{t('common.requestId', { id: apiErr.correlationId })}</p>
      )}
      {onRetry && <button className="btn" onClick={onRetry}>{t('common.retry')}</button>}
    </div>
  );
}

interface BoundaryProps { children: ReactNode; fallback: ReactNode }
export class ErrorBoundary extends Component<BoundaryProps, { failed: boolean }> {
  state = { failed: false };
  static getDerivedStateFromError() { return { failed: true }; }
  render() { return this.state.failed ? this.props.fallback : this.props.children; }
}

export function BoundaryFallback() {
  const { t } = useApp();
  return (
    <div className="state card" role="alert">
      <h2>{t('common.error.title')}</h2>
      <p>{t('common.error.body')}</p>
      <button className="btn" onClick={() => window.location.reload()}>{t('common.retry')}</button>
    </div>
  );
}

// --- Completion-slice shared components (all strings via i18n keys) -------
import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from '../lib/api';
import { statusKey, str } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';

export interface FetchState<T> {
  data: T | null; error: unknown; loading: boolean; reload: () => void;
}

/** GET with loading/error/reload; honest states, never silent fallback. */
export function useFetch<T>(path: string | null): FetchState<T> {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [loading, setLoading] = useState(!!path);
  const [tick, setTick] = useState(0);
  const reload = useCallback(() => setTick((v) => v + 1), []);
  useEffect(() => {
    if (!path) { setLoading(false); return; }
    let live = true;
    setLoading(true); setError(null);
    api<T>(path).then((d) => { if (live) setData(d); })
      .catch((e: unknown) => { if (live) setError(e); })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [path, tick]);
  return { data, error, loading, reload };
}

export function Toast({ message }: { message: string | null }) {
  if (!message) return null;
  return <div className="toast" role="status" aria-live="polite">{message}</div>;
}

/** Returns [toastMessage, showToast]; auto-dismisses, reduced-motion safe. */
export function useToast(): [string | null, (m: string) => void] {
  const [msg, setMsg] = useState<string | null>(null);
  const timer = useRef<number | undefined>(undefined);
  const show = useCallback((m: string) => {
    setMsg(m);
    window.clearTimeout(timer.current);
    timer.current = window.setTimeout(() => setMsg(null), 4000);
  }, []);
  return [msg, show];
}

export function ConfirmDialog({ open, messageKey, onConfirm, onCancel }: {
  open: boolean; messageKey: MessageKey;
  onConfirm: () => void; onCancel: () => void;
}) {
  const { t } = useApp();
  if (!open) return null;
  return (
    <div className="dialog-backdrop" role="presentation" onClick={onCancel}>
      <div className="dialog card" role="alertdialog" aria-modal="true"
        aria-label={t(messageKey)} onClick={(e) => e.stopPropagation()}>
        <p>{t(messageKey)}</p>
        <div className="exam-actions">
          <button type="button" className="btn danger" onClick={onConfirm} autoFocus>
            {t('common.confirm')}
          </button>
          <button type="button" className="btn secondary" onClick={onCancel}>
            {t('common.cancel')}
          </button>
        </div>
      </div>
    </div>
  );
}

export function StatusBadge({ value }: { value: unknown }) {
  const { t } = useApp();
  const key = statusKey(value);
  return <span className="badge">{key ? t(key) : str(value)}</span>;
}

export function Pagination({ page, pages, onPage }: {
  page: number; pages: number; onPage: (p: number) => void;
}) {
  const { t } = useApp();
  if (pages <= 1) return null;
  return (
    <nav className="pagination" aria-label={t('common.pageOf', { page, pages })}>
      <button type="button" className="btn secondary" disabled={page <= 1}
        onClick={() => onPage(page - 1)}>{t('common.previous')}</button>
      <span aria-live="polite">{t('common.pageOf', { page, pages })}</span>
      <button type="button" className="btn secondary" disabled={page >= pages}
        onClick={() => onPage(page + 1)}>{t('common.next')}</button>
    </nav>
  );
}

export interface Column { labelKey: MessageKey; render: (row: Rec) => ReactNode }

export function DataTable({ columns, rows, rowKey = 'id' }: {
  columns: Column[]; rows: Rec[]; rowKey?: string;
}) {
  const { t } = useApp();
  return (
    <div className="table-wrap">
      <table className="table">
        <thead><tr>{columns.map((c) => <th key={c.labelKey} scope="col">{t(c.labelKey)}</th>)}</tr></thead>
        <tbody>
          {rows.map((row, i) => (
            <tr key={str(row[rowKey]) || i}>
              {columns.map((c) => <td key={c.labelKey}>{c.render(row)}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Loading / error / empty / content switch used by every list page. */
export function ListState({ loading, error, empty, onRetry, children }: {
  loading: boolean; error: unknown; empty: boolean;
  onRetry?: () => void; children: ReactNode;
}) {
  if (loading) return <Skeleton rows={4} />;
  if (error) return <ErrorState error={error} onRetry={onRetry} />;
  if (empty) return <EmptyState />;
  return <>{children}</>;
}

export function Field({ labelKey, labelParams, error, children, hintKey }: {
  labelKey: MessageKey; labelParams?: Record<string, string | number>;
  error?: string; hintKey?: MessageKey; children: ReactNode;
}) {
  const { t, locale } = useApp();
  const params = labelParams
    ? Object.fromEntries(Object.entries(labelParams).map(([k, v]) => [
      k, typeof v === 'number'
        ? new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB').format(v) : v,
    ]))
    : undefined;
  return (
    <label className="field">
      <span>{t(labelKey, params)}{hintKey ? ` (${t(hintKey)})` : ''}</span>
      {children}
      {error && <span className="field-error" role="alert">{error}</span>}
    </label>
  );
}
