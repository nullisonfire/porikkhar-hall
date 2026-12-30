// Shared component library. Existing exports/signatures are stable (other
// slices depend on them); new primitives are additive. All strings via t().
// Charts live in ./charts (lazy pages only), icons in ./icons.
import { Component, cloneElement, isValidElement, useCallback, useEffect, useId, useMemo, useRef, useState } from 'react';
import type {
  ButtonHTMLAttributes, InputHTMLAttributes, ReactElement, ReactNode,
  SelectHTMLAttributes, TextareaHTMLAttributes,
} from 'react';
import { createPortal } from 'react-dom';
import { useApp } from '../context/AppContext';
import {
  getLoadedMathRenderer, loadMathRenderer, parseMathSegments,
} from '../lib/math-text';
import type { MathRenderer } from '../lib/math-text';
import { api, ApiError } from '../lib/api';
import { formatMoney, statusKey, str } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { formatNumber } from '../i18n/messages';
import type { MessageKey } from '../i18n/messages';
import { planPricing } from '../lib/plans';
import { Icon } from './icons';
import type { IconName } from './icons';

// --- Buttons / badges / surfaces -------------------------------------------
export type ButtonVariant = 'primary' | 'secondary' | 'ghost' | 'danger' | 'admin' | 'root' | 'success';
export function Button({ variant = 'primary', size, icon, iconEnd, loading, className, children, disabled, ...rest }:
  ButtonHTMLAttributes<HTMLButtonElement> & {
    variant?: ButtonVariant; size?: 'sm' | 'md' | 'lg';
    icon?: IconName; iconEnd?: IconName; loading?: boolean;
  }) {
  const cls = ['btn', variant !== 'primary' ? variant : '', size === 'sm' ? 'small' : size === 'lg' ? 'large' : '', className ?? '']
    .filter(Boolean).join(' ');
  return (
    <button type="button" {...rest} className={cls} disabled={disabled || loading}
      aria-busy={loading || undefined}>
      {loading ? <span className="spinner" aria-hidden="true" /> : icon ? <Icon name={icon} size={17} /> : null}
      {children}
      {!loading && iconEnd ? <Icon name={iconEnd} size={17} className="arrow" /> : null}
    </button>
  );
}

export type Tone = 'neutral' | 'accent' | 'success' | 'warning' | 'danger' | 'info';
export function Badge({ tone = 'neutral', icon, children }: {
  tone?: Tone; icon?: IconName; children: ReactNode;
}) {
  return (
    <span className={`badge tone-${tone}`}>
      {icon && <Icon name={icon} size={13} />}{children}
    </span>
  );
}

export function StatusIndicator({ tone = 'neutral', children }: { tone?: Tone; children: ReactNode }) {
  return <span className={`status-ind tone-${tone}`}><span className="dot" aria-hidden="true" />{children}</span>;
}

export function Avatar({ name, size = 36, src }: { name: string; size?: number; src?: string | null }) {
  const initials = name.trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase() || '?';
  const [broken, setBroken] = useState(false);
  useEffect(() => { setBroken(false); }, [src]);
  if (src && !broken) {
    return (
      <img className="avatar u-object-cover" src={src} alt="" aria-hidden="true"
        width={size} height={size} loading="lazy" referrerPolicy="no-referrer"
        style={{ width: size, height: size }} onError={() => setBroken(true)} />
    );
  }
  return (
    <span className="avatar" style={{ width: size, height: size, fontSize: size * 0.38 }}
      aria-hidden="true">{initials}</span>
  );
}

export function PageHeader({ titleKey, bodyKey, eyebrowKey, actions }: {
  titleKey: MessageKey; bodyKey?: MessageKey; eyebrowKey?: MessageKey; actions?: ReactNode;
}) {
  const { t } = useApp();
  return (
    <header className="page-head">
      <div className="page-head-text">
        {eyebrowKey && <p className="eyebrow">{t(eyebrowKey)}</p>}
        <h1>{t(titleKey)}</h1>
        {bodyKey && <p className="muted">{t(bodyKey)}</p>}
      </div>
      {actions && <div className="page-head-actions">{actions}</div>}
    </header>
  );
}

export function StatCard({ icon, labelKey, value, hint, tone }: {
  icon: IconName; labelKey: MessageKey; value: ReactNode; hint?: ReactNode; tone?: Tone;
}) {
  const { t } = useApp();
  return (
    <article className="card stat-card">
      <span className={`icon-tile tone-${tone ?? 'accent'}`} aria-hidden="true"><Icon name={icon} size={22} /></span>
      <div className="stat-card-body">
        <p className="stat-value">{value}</p>
        <p className="stat-label">{t(labelKey)}</p>
        {hint && <p className="muted stat-hint">{hint}</p>}
      </div>
    </article>
  );
}

export function SegmentedControl<T extends string>({ options, value, onChange, ariaLabel }: {
  options: { value: T; label: string; icon?: IconName }[];
  value: T; onChange: (v: T) => void; ariaLabel: string;
}) {
  return (
    <div className="segmented" role="group" aria-label={ariaLabel}>
      {options.map((o) => (
        <button key={o.value} type="button" aria-pressed={value === o.value}
          className={value === o.value ? 'active' : undefined} onClick={() => onChange(o.value)}>
          {o.icon && <Icon name={o.icon} size={16} />}{o.label}
        </button>
      ))}
    </div>
  );
}

export function ProgressBar({ value, ariaLabel, tone }: {
  value: number; ariaLabel: string; tone?: Tone;
}) {
  const pct = Math.max(0, Math.min(100, value));
  return (
    <div className={`progress tone-${tone ?? 'accent'}`} role="progressbar"
      aria-label={ariaLabel} aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(pct)}>
      <div style={{ transform: `scaleX(${pct / 100})` }} />
    </div>
  );
}

export function Switch({ checked, onChange, label }: {
  checked: boolean; onChange: (v: boolean) => void; label: string;
}) {
  return (
    <button type="button" role="switch" aria-checked={checked} aria-label={label}
      className={`switch${checked ? ' on' : ''}`} onClick={() => onChange(!checked)}>
      <span aria-hidden="true" />
    </button>
  );
}

/** Legacy plain-text math: ^sup and _sub / _{..} ^{..} as sup/sub.
 *  Text nodes only — React escapes them (question content is data). */
function plainMathNodes(text: string, keyPrefix: string): ReactNode[] {
  const parts: ReactNode[] = [];
  const re = /([\^_])(\{[^}]+\}|[^\s^_])/g;
  let last = 0; let m: RegExpExecArray | null; let k = 0;
  while ((m = re.exec(text)) !== null) {
    if (m.index > last) parts.push(text.slice(last, m.index));
    const body = m[2].startsWith('{') ? m[2].slice(1, -1) : m[2];
    parts.push(m[1] === '^'
      ? <sup key={`${keyPrefix}-${k++}`}>{body}</sup>
      : <sub key={`${keyPrefix}-${k++}`}>{body}</sub>);
    last = m.index + m[0].length;
  }
  if (last < text.length) parts.push(text.slice(last));
  return parts;
}

/**
 * Question/option/explanation/passage text with LaTeX: inline $..$ and
 * \(..\), display $$..$$ and \[..\] render via KaTeX (lazy-loaded only
 * when math is present; see lib/math-text for the currency-safe parser
 * and trust:false / plain-fallback rules). Surrounding text — Bangla
 * included — stays escaped plain text with legacy ^/_ sup/sub. While
 * KaTeX loads, or if a span is invalid TeX, its raw source shows.
 */
export function MathText({ text, className }: { text: string; className?: string }) {
  const segments = useMemo(() => parseMathSegments(text), [text]);
  const hasMathSeg = segments.some((s) => s.type === 'math');
  const [renderer, setRenderer] = useState<MathRenderer | null>(
    () => getLoadedMathRenderer());
  useEffect(() => {
    if (!hasMathSeg || renderer) return;
    let live = true;
    loadMathRenderer()
      .then((r) => { if (live) setRenderer(() => r); })
      .catch(() => { /* raw-source fallback stays */ });
    return () => { live = false; };
  }, [hasMathSeg, renderer]);
  return (
    <span className={className ? `math-readable ${className}` : 'math-readable'}>
      {segments.map((seg, i) => {
        if (seg.type === 'text') return plainMathNodes(seg.value, `t${i}`);
        const html = renderer ? renderer(seg.tex, seg.display) : null;
        if (!html) return <span key={i}>{seg.raw}</span>;
        // Only KaTeX's own output (trust:false) is injected; all
        // author text around it goes through React text nodes above.
        return (
          <span key={i} className={seg.display ? 'math-block' : 'math-inline'}
            dangerouslySetInnerHTML={{ __html: html }} />
        );
      })}
    </span>
  );
}

/**
 * Plan price block shared by the plans page and homepage pricing:
 * effective (special/promo when active) price big, base price struck
 * through, and a "Special price · Save N%" badge (bn/en). Pricing
 * rules live in lib/plans planPricing — the same effective price
 * checkout charges.
 */
export function PlanPrice({ plan }: { plan: Rec }) {
  const { t, locale } = useApp();
  const pricing = planPricing(plan);
  return (
    <>
      <p className="price-amount">{formatMoney(locale, pricing.effective)}</p>
      {pricing.special !== null && (
        <p className="muted u-mt-0 plan-price-was">
          <s className="num">
            {t('pricing.wasPrice', { amount: formatMoney(locale, pricing.base) })}
          </s>{' '}
          <Badge tone="warning">
            {t('pricing.specialPrice')}
            {pricing.savePct !== null && pricing.savePct >= 1
              ? ` · ${t('pricing.savePct', {
                value: formatNumber(locale, pricing.savePct),
              })}`
              : ''}
          </Badge>
        </p>
      )}
    </>
  );
}

export function SafeImage({ src, alt, className, eager }: {
  src: string; alt: string; className?: string; eager?: boolean;
}) {
  const [failed, setFailed] = useState(false);
  if (failed) {
    return (
      <span className={`safe-img-fallback${className ? ` ${className}` : ''}`} role="img" aria-label={alt}
        style={{ width: '100%', maxWidth: '100%', aspectRatio: '16 / 10' }}>
        <Icon name="image" size={28} />
      </span>
    );
  }
  return (
    <img src={src} alt={alt} loading={eager ? 'eager' : 'lazy'}
      decoding="async" width={640} height={400}
      className={`safe-img u-aspect-16-10 u-object-contain u-max-w-full u-h-auto${className ? ` ${className}` : ''}`}
      style={{ width: '100%', maxWidth: '100%', height: 'auto', aspectRatio: '16 / 10', objectFit: 'contain' }}
      onError={() => setFailed(true)} />
  );
}

/** In-view reveal wrapper (once), disabled under reduced-motion/low-end. */
export function Reveal({ children, delay = 0, className }: {
  children: ReactNode; delay?: number; className?: string;
}) {
  const ref = useRef<HTMLDivElement>(null);
  const [seen, setSeen] = useState(false);
  useEffect(() => {
    const el = ref.current;
    if (!el || typeof IntersectionObserver === 'undefined') { setSeen(true); return; }
    const io = new IntersectionObserver((es) => {
      if (es.some((e) => e.isIntersecting)) { setSeen(true); io.disconnect(); }
    }, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' });
    io.observe(el);
    const fallback = window.setTimeout(() => setSeen(true), 1500);
    return () => { io.disconnect(); window.clearTimeout(fallback); };
  }, []);
  return (
    <div ref={ref} className={`reveal${seen ? ' seen' : ''}${className ? ` ${className}` : ''}`}
      style={delay ? { transitionDelay: `${delay}ms` } : undefined}>{children}</div>
  );
}

// --- Overlays: modal / bottom sheet / drawer --------------------------------
let overlayLocks = 0;
function useOverlay(open: boolean, onClose: () => void) {
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const prev = document.activeElement as HTMLElement | null;
    const el = ref.current;
    el?.querySelector<HTMLElement>('[data-autofocus],button,[href],input,select,textarea')?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
      if (e.key === 'Tab' && el) {
        const f = [...el.querySelectorAll<HTMLElement>('button,[href],input,select,textarea,[tabindex]:not([tabindex="-1"])')]
          .filter((n) => !n.hasAttribute('disabled') && n.offsetParent !== null);
        if (!f.length) return;
        const first = f[0]; const lastEl = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); lastEl.focus(); }
        else if (!e.shiftKey && document.activeElement === lastEl) { e.preventDefault(); first.focus(); }
      }
    };
    document.addEventListener('keydown', onKey);
    overlayLocks += 1;
    document.body.style.overflow = 'hidden';
    return () => {
      document.removeEventListener('keydown', onKey);
      overlayLocks = Math.max(0, overlayLocks - 1);
      if (overlayLocks === 0) document.body.style.overflow = '';
      prev?.focus?.();
    };
  }, [open, onClose]);
  return ref;
}

// Overlays portal to <body>: ancestors with backdrop-filter/transform
// (sticky public header, topbar) otherwise become the containing block
// for position:fixed and trap drawers/dialogs inside the header row.
function overlayPortal(node: ReactNode) {
  return typeof document === 'undefined' || !document.body ? node : createPortal(node, document.body);
}

export function Modal({ open, onClose, titleKey, children, wide }: {
  open: boolean; onClose: () => void; titleKey: MessageKey; children: ReactNode; wide?: boolean;
}) {
  const { t } = useApp();
  const ref = useOverlay(open, onClose);
  if (!open) return null;
  return overlayPortal(
    <div className="dialog-backdrop modal-backdrop sheet-backdrop" role="presentation" onClick={onClose}>
      <div ref={ref} className={`dialog card modal modal-sheet${wide ? ' wide' : ''}`} role="dialog"
        aria-modal="true" aria-label={t(titleKey)} onClick={(e) => e.stopPropagation()}>
        <div className="modal-head">
          <h2>{t(titleKey)}</h2>
          <button type="button" className="icon-btn" aria-label={t('common.close')} onClick={onClose}>
            <Icon name="x" size={20} />
          </button>
        </div>
        {children}
      </div>
    </div>
  );
}

/** Bottom sheet on mobile, centred dialog on desktop (exam palette, filters). */
export function BottomSheet({ open, onClose, titleKey, children }: {
  open: boolean; onClose: () => void; titleKey: MessageKey; children: ReactNode;
}) {
  const { t } = useApp();
  const ref = useOverlay(open, onClose);
  if (!open) return null;
  return overlayPortal(
    <div className="dialog-backdrop sheet-backdrop" role="presentation" onClick={onClose}>
      <div ref={ref} className="sheet card modal-sheet" role="dialog" aria-modal="true"
        aria-label={t(titleKey)} onClick={(e) => e.stopPropagation()}>
        <span className="sheet-grab" aria-hidden="true" />
        <div className="modal-head">
          <h2>{t(titleKey)}</h2>
          <button type="button" className="icon-btn" aria-label={t('common.close')} onClick={onClose}>
            <Icon name="x" size={20} />
          </button>
        </div>
        {children}
      </div>
    </div>
  );
}

export function SlideDrawer({ open, onClose, labelKey, children, className }: {
  open: boolean; onClose: () => void; labelKey: MessageKey; children: ReactNode; className?: string;
}) {
  const { t } = useApp();
  const ref = useOverlay(open, onClose);
  if (!open) return null;
  return overlayPortal(
    <div className="drawer-backdrop" role="presentation" onClick={onClose}>
      <div ref={ref} className={`drawer${className ? ` ${className}` : ''}`} role="dialog" aria-modal="true"
        aria-label={t(labelKey)} onClick={(e) => e.stopPropagation()}>
        <button type="button" className="icon-btn drawer-close" aria-label={t('common.close')} onClick={onClose}>
          <Icon name="x" size={20} />
        </button>
        {children}
      </div>
    </div>
  );
}

// --- States: skeleton / empty / error / boundary -----------------------------
export function Skeleton({ rows = 3, variant }: {
  rows?: number; variant?: 'lines' | 'cards' | 'table' | 'page';
}) {
  const { t } = useApp();
  if (variant === 'cards') {
    return (
      <div className="grid cols-3" role="status" aria-label={t('common.loading')}>
        {Array.from({ length: rows }, (_, i) => (
          <div key={i} className="skeleton-card" aria-hidden="true">
            <div className="sk tall" /><div className="sk" /><div className="sk short" />
          </div>
        ))}
      </div>
    );
  }
  if (variant === 'table') {
    return (
      <div className="skeleton" role="status" aria-label={t('common.loading')}>
        {Array.from({ length: rows }, (_, i) => <div key={i} className="sk-row" aria-hidden="true" />)}
      </div>
    );
  }
  return (
    <div className="skeleton" role="status" aria-label={t('common.loading')}>
      {Array.from({ length: rows }, (_, i) => (
        <div key={i} className={i === 0 ? 'tall' : undefined} aria-hidden="true" />
      ))}
    </div>
  );
}

export function EmptyState({ icon = 'bookOpen', titleKey, bodyKey, action }: {
  icon?: IconName; titleKey?: MessageKey; bodyKey?: MessageKey; action?: ReactNode;
} = {}) {
  const { t } = useApp();
  return (
    <div className="state card empty-state">
      <span className="icon-tile tone-accent big" aria-hidden="true"><Icon name={icon} size={28} /></span>
      <h2>{t(titleKey ?? 'common.empty.title')}</h2>
      <p className="muted">{t(bodyKey ?? 'common.empty.body')}</p>
      {action}
    </div>
  );
}

export function ErrorState({ error, onRetry }: { error: unknown; onRetry?: () => void }) {
  const { t } = useApp();
  const apiErr = error instanceof ApiError ? error : null;
  return (
    <div className="state card empty-state" role="alert">
      <span className="icon-tile tone-danger big" aria-hidden="true"><Icon name="alert" size={28} /></span>
      <h2>{t('common.error.title')}</h2>
      <p>{apiErr ? t(apiErr.messageKey) : t('common.error.body')}</p>
      {apiErr?.correlationId && (
        <p className="muted">{t('common.requestId', { id: apiErr.correlationId })}</p>
      )}
      {onRetry && <Button icon="refresh" onClick={onRetry}>{t('common.retry')}</Button>}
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
    <div className="state card empty-state" role="alert">
      <span className="icon-tile tone-danger big" aria-hidden="true"><Icon name="alert" size={28} /></span>
      <h2>{t('common.error.title')}</h2>
      <p>{t('common.error.body')}</p>
      <Button icon="refresh" onClick={() => window.location.reload()}>{t('common.retry')}</Button>
    </div>
  );
}

// --- Data helpers -------------------------------------------------------------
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

// --- Toasts: legacy single + stacked typed ------------------------------------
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

export interface ToastItem { id: number; message: string; tone: Tone }
/** Stacked toasts: const [toasts, push] = useToasts(); render <ToastStack items={toasts}/> */
export function useToasts(): [ToastItem[], (message: string, tone?: Tone) => void] {
  const [items, setItems] = useState<ToastItem[]>([]);
  const push = useCallback((message: string, tone: Tone = 'success') => {
    const id = Date.now() + Math.random();
    setItems((cur) => [...cur.slice(-3), { id, message, tone }]);
    window.setTimeout(() => setItems((cur) => cur.filter((i) => i.id !== id)),
      tone === 'danger' || tone === 'warning' ? 10000 : 4500);
  }, []);
  return [items, push];
}

const TONE_ICON: Record<Tone, IconName> = {
  neutral: 'info', accent: 'info', info: 'info',
  success: 'checkCircle', warning: 'alert', danger: 'ban',
};
export function ToastStack({ items }: { items: ToastItem[] }) {
  if (!items.length) return null;
  return (
    <div className="toast-stack" aria-live="polite">
      {items.map((i) => (
        <div key={i.id} className={`toast-item tone-${i.tone}`}>
          <Icon name={TONE_ICON[i.tone]} size={18} /><span>{i.message}</span>
        </div>
      ))}
    </div>
  );
}

export function ConfirmDialog({ open, messageKey, onConfirm, onCancel, titleKey, confirmKey, danger = true, params }: {
  open: boolean; messageKey: MessageKey;
  onConfirm: () => void; onCancel: () => void;
  titleKey?: MessageKey; confirmKey?: MessageKey; danger?: boolean;
  params?: Record<string, string | number>;
}) {
  const { t } = useApp();
  const ref = useOverlay(open, onCancel);
  if (!open) return null;
  return (
    <div className="dialog-backdrop sheet-backdrop" role="presentation" onClick={onCancel}>
      <div ref={ref} className="dialog card sheet-dialog modal-sheet confirm-dialog" role="alertdialog" aria-modal="true"
        aria-label={t(titleKey ?? messageKey)} onClick={(e) => e.stopPropagation()}>
        <span className={`icon-tile ${danger ? 'tone-danger' : 'tone-accent'} big`} aria-hidden="true">
          <Icon name={danger ? 'alert' : 'info'} size={26} />
        </span>
        {titleKey && <h2>{t(titleKey)}</h2>}
        <p>{t(messageKey, params)}</p>
        <div className="exam-actions modal-actions">
          <Button variant={danger ? 'danger' : 'primary'} onClick={onConfirm} autoFocus>
            {t(confirmKey ?? 'common.confirm')}
          </Button>
          <Button variant="secondary" onClick={onCancel}>{t('common.cancel')}</Button>
        </div>
      </div>
    </div>
  );
}

const STATUS_TONE: Record<string, Tone> = {
  active: 'success', approved: 'success', graded: 'success', resolved: 'success',
  published: 'success', free: 'success', open: 'info', in_progress: 'info',
  pending: 'warning', payment_submitted: 'warning', draft: 'warning',
  rejected: 'danger', banned: 'danger', suspended: 'danger', expired: 'danger',
  cancelled: 'neutral', closed: 'neutral', archived: 'neutral', abandoned: 'neutral',
};
export function StatusBadge({ value }: { value: unknown }) {
  const { t } = useApp();
  const key = statusKey(value);
  const tone = STATUS_TONE[str(value)] ?? 'neutral';
  return <span className={`badge tone-${tone}`}>{key ? t(key) : str(value)}</span>;
}

export function Pagination({ page, pages, onPage }: {
  page: number; pages: number; onPage: (p: number) => void;
}) {
  const { t } = useApp();
  if (pages <= 1) return null;
  return (
    <nav className="pagination" aria-label={t('common.pageOf', { page, pages })}>
      <Button variant="secondary" size="sm" icon="chevronLeft" disabled={page <= 1}
        onClick={() => onPage(page - 1)}>{t('common.previous')}</Button>
      <span aria-live="polite">{t('common.pageOf', { page, pages })}</span>
      <Button variant="secondary" size="sm" disabled={page >= pages}
        onClick={() => onPage(page + 1)}>{t('common.next')}<Icon name="chevronRight" size={16} /></Button>
    </nav>
  );
}

export interface Column { labelKey: MessageKey; render: (row: Rec) => ReactNode }
export function DataTable({ columns, rows, rowKey = 'id', ariaLabel }: {
  columns: Column[]; rows: Rec[]; rowKey?: string; ariaLabel?: string;
}) {
  const { t } = useApp();
  return (
    <div className="table-wrap data-table-wrap" tabIndex={0} role="region"
      aria-label={ariaLabel ?? t('common.tableRegion')}>
      <table className="table data-table">
        <thead><tr>{columns.map((c) => <th key={c.labelKey} scope="col">{t(c.labelKey)}</th>)}</tr></thead>
        <tbody>
          {rows.map((row, i) => (
            <tr key={str(row[rowKey]) || i}>
              {columns.map((c) => (
                <td key={c.labelKey} data-label={t(c.labelKey)}>{c.render(row)}</td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Loading / error / empty / content switch used by every list page. */
export function ListState({ loading, error, empty, onRetry, children, skeleton, emptyState }: {
  loading: boolean; error: unknown; empty: boolean;
  onRetry?: () => void; children: ReactNode; skeleton?: 'lines' | 'cards' | 'table';
  /** Custom empty UI rendered INSTEAD of the generic one — pages must
   *  not also render their own empty block after ListState (QA:
   *  duplicate empty states). */
  emptyState?: ReactNode;
}) {
  if (loading) return <Skeleton rows={4} variant={skeleton} />;
  if (error) return <ErrorState error={error} onRetry={onRetry} />;
  if (empty) return <>{emptyState ?? <EmptyState />}</>;
  return <>{children}</>;
}

export function Field({ labelKey, labelParams, error, children, hintKey }: {
  labelKey: MessageKey; labelParams?: Record<string, string | number>;
  error?: string; hintKey?: MessageKey; children: ReactNode;
}) {
  const { t, locale } = useApp();
  const errorId = useId();
  const params = labelParams
    ? Object.fromEntries(Object.entries(labelParams).map(([k, v]) => [
      k, typeof v === 'number'
        ? new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB').format(v) : v,
    ]))
    : undefined;
  // Wire the control to its error programmatically (aria-invalid +
  // aria-describedby), not just visually (P1-11).
  const control = isValidElement(children)
    ? cloneElement(children as ReactElement<Record<string, unknown>>, {
      'aria-invalid': error ? true : undefined,
      'aria-describedby': error ? errorId : undefined,
    })
    : children;
  return (
    <label className="field">
      <span>{t(labelKey, params)}{hintKey ? ` (${t(hintKey)})` : ''}</span>
      {control}
      {error && <span id={errorId} className="field-error" role="alert">{error}</span>}
    </label>
  );
}

// --- Form controls (new, additive) -------------------------------------------
export function Input({ className, ...rest }: InputHTMLAttributes<HTMLInputElement>) {
  return <input {...rest} className={className ? `input ${className}` : 'input'} />;
}
export function Select({ className, children, ...rest }: SelectHTMLAttributes<HTMLSelectElement>) {
  return <select {...rest} className={className ? `input ${className}` : 'input'}>{children}</select>;
}
export function Textarea({ className, ...rest }: TextareaHTMLAttributes<HTMLTextAreaElement>) {
  return <textarea {...rest} className={className ? `input ${className}` : 'input'} />;
}
export function SearchInput({ ariaLabel, className, ...rest }:
  InputHTMLAttributes<HTMLInputElement> & { ariaLabel: string }) {
  return (
    <div className={className ? `ds-search ${className}` : 'ds-search'}>
      <Icon name="search" size={17} />
      <input {...rest} type="search" className="input" aria-label={ariaLabel} />
    </div>
  );
}
export function Checkbox(props: InputHTMLAttributes<HTMLInputElement> & { children: ReactNode }) {
  const { children, ...rest } = props;
  return (
    <label className="ds-check">
      <input {...rest} type="checkbox" />
      <span>{children}</span>
    </label>
  );
}

// --- Tabs (underline, roving tabindex) ----------------------------------------
// Pair with <TabPanel idPrefix value> using the same idPrefix so each tab's
// aria-controls resolves to a role="tabpanel" labelled by that tab.
export function Tabs<T extends string>({ options, value, onChange, ariaLabel, idPrefix }: {
  options: { value: T; label: string; icon?: IconName }[];
  value: T; onChange: (v: T) => void; ariaLabel: string; idPrefix?: string;
}) {
  const autoId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
  const prefix = idPrefix ?? `tabs-${autoId}`;
  const refs = useRef<(HTMLButtonElement | null)[]>([]);
  const prevValue = useRef(value);
  useEffect(() => {
    if (prevValue.current === value) return;
    prevValue.current = value;
    const i = options.findIndex((o) => o.value === value);
    refs.current[i]?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }, [value, options]);
  const onKey = (e: React.KeyboardEvent, i: number) => {
    const dir = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
    if (!dir) return;
    e.preventDefault();
    const next = (i + dir + options.length) % options.length;
    onChange(options[next].value);
    refs.current[next]?.focus();
  };
  return (
    <div className="ds-tabs" role="tablist" aria-label={ariaLabel}>
      {options.map((o, i) => (
        <button key={o.value} type="button" role="tab" className="ds-tab"
          id={`${prefix}-tab-${o.value}`} aria-controls={`${prefix}-panel-${o.value}`}
          ref={(el) => { refs.current[i] = el; }}
          aria-selected={value === o.value} tabIndex={value === o.value ? 0 : -1}
          onClick={() => onChange(o.value)} onKeyDown={(e) => onKey(e, i)}>
          {o.icon && <Icon name={o.icon} size={16} />}{o.label}
        </button>
      ))}
    </div>
  );
}

export function TabPanel({ idPrefix, value, className, children }: {
  idPrefix: string; value: string; className?: string; children: ReactNode;
}) {
  return (
    <div role="tabpanel" id={`${idPrefix}-panel-${value}`}
      aria-labelledby={`${idPrefix}-tab-${value}`} tabIndex={0} className={className}>
      {children}
    </div>
  );
}

// --- Dropdown menu --------------------------------------------------------------
export interface MenuItem {
  label: string; icon?: IconName; danger?: boolean; disabled?: boolean;
  onSelect?: () => void; href?: string;
}
export function DropdownMenu({ triggerLabel, triggerIcon = 'more', items, ariaLabel }: {
  triggerLabel?: string; triggerIcon?: IconName; items: (MenuItem | 'sep')[];
  ariaLabel: string;
}) {
  const { navigate } = useApp();
  const [open, setOpen] = useState(false);
  const wrapRef = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => {
      if (!wrapRef.current?.contains(e.target as Node)) setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false); };
    document.addEventListener('mousedown', onDoc);
    document.addEventListener('keydown', onKey);
    wrapRef.current?.querySelector<HTMLElement>('[role="menuitem"]:not([disabled])')?.focus();
    return () => {
      document.removeEventListener('mousedown', onDoc);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);
  return (
    <div className="ds-menu-wrap" ref={wrapRef}>
      <button type="button" className={triggerLabel ? 'btn secondary small' : 'icon-btn'}
        aria-haspopup="menu" aria-expanded={open} aria-label={ariaLabel}
        onClick={() => setOpen((v) => !v)}>
        {triggerLabel ?? <Icon name={triggerIcon} size={19} />}
        {triggerLabel && <Icon name="chevronDown" size={15} />}
      </button>
      {open && (
        <div className="ds-menu" role="menu" aria-label={ariaLabel}
          style={{
            maxWidth: 'min(320px, calc(100dvw - 32px))',
            maxHeight: 'min(70dvh, 480px)', overflowY: 'auto',
          }}>
          {items.map((item, i) => item === 'sep'
            ? <div key={i} className="ds-menu-sep" role="separator" />
            : (
              <button key={i} type="button" role="menuitem" disabled={item.disabled}
                className={`ds-menu-item${item.danger ? ' danger' : ''}`}
                onClick={() => {
                  setOpen(false);
                  if (item.href) navigate(item.href);
                  item.onSelect?.();
                }}>
                {item.icon && <Icon name={item.icon} size={16} />}{item.label}
              </button>
            ))}
        </div>
      )}
    </div>
  );
}

// --- Tooltip (hover + focus, text only) -----------------------------------------
export function Tooltip({ label, children }: { label: string; children: ReactNode }) {
  const [show, setShow] = useState(false);
  const id = useId();
  return (
    <span className="ds-tooltip-wrap"
      onMouseEnter={() => setShow(true)} onMouseLeave={() => setShow(false)}
      onFocus={() => setShow(true)} onBlur={() => setShow(false)}>
      {isValidElement(children)
        ? cloneElement(children as ReactElement<Record<string, unknown>>,
          { 'aria-describedby': show ? id : undefined })
        : children}
      {show && (
        <span className="ds-tooltip" role="tooltip" id={id}
          style={{
            width: 'max-content', maxWidth: 'calc(100dvw - 32px)',
            whiteSpace: 'normal', textAlign: 'center',
          }}>{label}</span>
      )}
    </span>
  );
}
