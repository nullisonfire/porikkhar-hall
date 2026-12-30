// Platform surfaces (fix batch 2026-12-29): full-screen maintenance
// screen, tabbed policy-acceptance modal, announcement banner/modal/
// ticker queues, session-hijack banner. Mounted once from App.tsx so
// every route gets identical behaviour. All text bn/en via i18n keys or
// localized server content.
import { useCallback, useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError, HIJACK_EVENT } from '../lib/api';
import { formatDate, localized, str, unwrapList } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { countdownParts, maintenanceRemainingMs } from '../lib/site-config';
import type { MaintenanceState } from '../lib/site-config';
import {
  announceType, partitionAnnouncements, pendingPolicies, sortPolicies,
} from '../lib/announce-policy';
import { formatNumber } from '../i18n/messages';
import type { MessageKey } from '../i18n/messages';
import { Icon } from './icons';
import { Brand, LangThemeToggles, logout } from './shells';
import { Badge, Button, Modal, Skeleton } from './ui';

// --- Maintenance ---------------------------------------------------------------

export function MaintenanceScreen({ maintenance, preview }: {
  maintenance: MaintenanceState;
  /** Admin preview: same screen, no auto-reload, no staff actions. */
  preview?: boolean;
}) {
  const { t, locale, me, navigate, refreshMe, site, siteName, refreshSite } = useApp();
  const [now, setNow] = useState(Date.now());
  const remaining = maintenanceRemainingMs(maintenance, now);
  const reloaded = useRef(false);

  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(id);
  }, []);
  // At zero: poll /site; reload into the real app once maintenance lifts
  // (auto-expire server-side). If still active, keep counting/checking.
  useEffect(() => {
    if (preview || remaining === null || remaining > 0) return;
    let live = true;
    const check = async () => {
      await refreshSite();
      if (!live || reloaded.current) return;
      try {
        const fresh = await api<Rec>('/site');
        const m = (fresh.maintenance ?? {}) as Rec;
        if (m.active !== true) {
          reloaded.current = true;
          window.location.reload();
        }
      } catch { /* keep waiting; next tick retries */ }
    };
    void check();
    const id = window.setInterval(() => void check(), 10_000);
    return () => { live = false; window.clearInterval(id); };
  }, [preview, remaining, refreshSite]);

  const message = (locale === 'bn'
    ? maintenance.messageBn || maintenance.messageEn
    : maintenance.messageEn || maintenance.messageBn) || t('gate.maintenance.body');
  const logo = str(site.site.logo_url).trim();
  const parts = remaining !== null && remaining > 0 ? countdownParts(remaining) : null;
  const units: { value: number; labelKey: MessageKey }[] = parts ? [
    { value: parts.days, labelKey: 'gate.maintenance.unitDays' },
    { value: parts.hours, labelKey: 'gate.maintenance.unitHours' },
    { value: parts.minutes, labelKey: 'gate.maintenance.unitMinutes' },
    { value: parts.seconds, labelKey: 'gate.maintenance.unitSeconds' },
  ] : [];
  const eta = maintenance.endsAt
    ? t('gate.maintenance.eta', {
      time: new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
        { dateStyle: 'medium', timeStyle: 'short', timeZone: maintenance.timezone || undefined })
        .format(new Date(maintenance.endsAt)),
    }) : null;

  return (
    <div className="maintenance-screen" data-console="student">
      <div className="maintenance-card animate-fade-up" role="alertdialog"
        aria-label={t('gate.maintenance.title')}>
        <div className="maintenance-brand">
          {logo
            ? <img className="brand-logo maintenance-logo" src={logo} alt={siteName || t('app.name')} />
            : preview
              ? <span className="brand-name">{siteName || t('app.name')}</span>
              : <Brand />}
          <span className="maintenance-lang"><LangThemeToggles /></span>
        </div>
        <span className="icon-tile big maintenance-icon" aria-hidden="true">
          <Icon name="wrench" size={30} />
        </span>
        <h1>{t('gate.maintenance.title')}</h1>
        <p className="maintenance-message">{message}</p>
        {parts ? (
          <>
            <p className="maintenance-countdown-label">{t('gate.maintenance.countdown')}</p>
            <div className="maintenance-countdown" role="timer"
              aria-label={t('gate.maintenance.countdown')}>
              {units.map((u) => (
                <span key={u.labelKey} className="maintenance-unit">
                  <strong>{formatNumber(locale, u.value)}</strong>
                  <span>{t(u.labelKey)}</span>
                </span>
              ))}
            </div>
            {eta && <p className="muted u-small">{eta}</p>}
          </>
        ) : (
          <p className="maintenance-soon">{t('gate.maintenance.comingSoon')}</p>
        )}
        {me && !preview && (
          <p className="muted u-small">{t('gate.maintenance.studentNote')}</p>
        )}
        {!preview && (
          <div className="gate-actions maintenance-actions">
            {me ? (
              <Button variant="secondary" icon="logout"
                onClick={() => void logout(navigate, refreshMe)}>
                {t('nav.logout')}
              </Button>
            ) : (
              <Button icon="login" onClick={() => navigate('/login')}>
                {t('gate.maintenance.staffLogin')}
              </Button>
            )}
            <Button variant="ghost" icon="refresh"
              onClick={() => window.location.reload()}>
              {t('common.retry')}
            </Button>
          </div>
        )}
      </div>
    </div>
  );
}

/** Visible strip for admin/root while maintenance is on. */
export function MaintenanceAdminBanner() {
  const { t, navigate, me, site } = useApp();
  const role = me?.user.role;
  if (!site.maintenance.active) return null;
  if (role !== 'admin' && role !== 'root') return null;
  const base = role === 'root' ? '/root' : '/admin';
  return (
    <div className="maintenance-admin-banner" role="alert">
      <Icon name="wrench" size={18} />
      <span className="u-grow">{t('gate.maintenance.bannerOn')}</span>
      <a href={`${base}/maintenance`}
        onClick={(e) => { e.preventDefault(); navigate(`${base}/maintenance`); }}>
        {t('gate.maintenance.bannerManage')}
      </a>
    </div>
  );
}

// --- Session hijack banner -------------------------------------------------------

export function HijackBanner() {
  const { t, navigate } = useApp();
  const [shown, setShown] = useState(false);
  useEffect(() => {
    const on = () => setShown(true);
    window.addEventListener(HIJACK_EVENT, on);
    return () => window.removeEventListener(HIJACK_EVENT, on);
  }, []);
  if (!shown) return null;
  return (
    <div className="hijack-banner" role="alert">
      <Icon name="shieldAlert" size={20} />
      <div className="u-grow">
        <strong>{t('security.hijackBannerTitle')}</strong>
        <p>{t('security.hijackBannerBody')}</p>
      </div>
      <Button size="sm" icon="login" onClick={() => { setShown(false); navigate('/login'); }}>
        {t('security.hijackBannerLogin')}
      </Button>
      <button type="button" className="icon-btn" aria-label={t('common.close')}
        onClick={() => setShown(false)}>
        <Icon name="x" size={18} />
      </button>
    </div>
  );
}

// --- Policy modal ------------------------------------------------------------------

const POLICY_TAB_KEYS: Record<string, MessageKey> = {
  terms: 'nav.terms', privacy: 'nav.privacy', refund: 'nav.refund',
};

export function policyTabLabel(
  row: Rec, locale: 'bn' | 'en', t: (k: MessageKey) => string,
): string {
  const key = POLICY_TAB_KEYS[str(row.kind)];
  return key ? t(key) : localized(row, 'title', locale) || str(row.kind);
}

/** One modal, Terms/Privacy/Refund tabs with full bn/en bodies inside.
 *  mode=accept: blocking gate (checkbox + POST {all:true}, logout escape).
 *  mode=view: read-only viewer (register links, footer) with close. */
export function PolicyModal({ open, initialKind, mode, onClose, onAccepted }: {
  open: boolean;
  initialKind?: string;
  mode: 'accept' | 'view';
  onClose?: () => void;
  onAccepted?: () => void;
}) {
  const { t, locale, navigate, refreshMe } = useApp();
  const [rows, setRows] = useState<Rec[] | null>(null);
  const [failed, setFailed] = useState(false);
  const [tab, setTab] = useState(initialKind ?? 'terms');
  const [checked, setChecked] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => { if (open) setTab(initialKind ?? 'terms'); }, [open, initialKind]);
  useEffect(() => {
    if (!open) return;
    let live = true;
    setRows(null); setFailed(false); setChecked(false); setError('');
    api<unknown>('/policies')
      .then((d) => { if (live) setRows(sortPolicies(unwrapList(d).items)); })
      .catch(() => { if (live) setFailed(true); });
    return () => { live = false; };
  }, [open]);

  if (!open) return null;
  const active = rows?.find((r) => str(r.kind) === tab) ?? rows?.[0];
  const body = active ? localized(active, 'body', locale) : '';
  const pending = rows ? pendingPolicies(rows) : [];

  const accept = async () => {
    setBusy(true); setError('');
    try {
      await api('/policies/accept', { method: 'POST', body: { all: true } });
      onAccepted?.();
      onClose?.();
    } catch (e) {
      setError(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
    } finally { setBusy(false); }
  };

  return (
    <Modal open wide titleKey="policy.modalTitle"
      onClose={mode === 'view' ? (onClose ?? (() => undefined)) : () => undefined}>
      {mode === 'accept' && <p className="muted u-small u-mb-4">{t('policy.modalBody')}</p>}
      {failed && (
        <div className="alert error" role="alert">
          <Icon name="alert" size={18} /><span>{t('policy.loadFailed')}</span>
        </div>
      )}
      {!rows && !failed && <Skeleton rows={5} />}
      {rows && rows.length > 0 && (
        <>
          <div className="policy-tabs" role="tablist" aria-label={t('policy.modalTitle')}>
            {rows.map((r) => {
              const kind = str(r.kind);
              const isPending = pending.some((p) => str(p.kind) === kind);
              return (
                <button key={kind} type="button" role="tab"
                  aria-selected={active && str(active.kind) === kind}
                  className={`policy-tab${active && str(active.kind) === kind ? ' active' : ''}`}
                  onClick={() => setTab(kind)}>
                  {policyTabLabel(r, locale, t)}
                  {mode === 'accept' && (isPending
                    ? <Badge tone="warning">{t('policy.pendingBadge')}</Badge>
                    : <Badge tone="success" icon="check">{t('policy.acceptedBadge')}</Badge>)}
                </button>
              );
            })}
          </div>
          {active && (
            <div className="policy-body" role="tabpanel" tabIndex={0}>
              <p className="u-meta u-mb-2">
                {t('policy.version', { version: formatNumber(locale, Number(active.version) || 1) })}
                {active.updated_at
                  ? <> · {t('policy.updated', { date: formatDate(locale, active.updated_at) })}</>
                  : null}
              </p>
              {body
                ? body.split(/\n{2,}/).map((p, i) => <p key={i}>{p}</p>)
                : <p className="muted">{t('common.empty.body')}</p>}
            </div>
          )}
        </>
      )}
      {error && (
        <div className="alert error u-mt-3" role="alert">
          <Icon name="alert" size={18} /><span>{error}</span>
        </div>
      )}
      {mode === 'accept' ? (
        <>
          <label className="ds-check policy-check">
            <input type="checkbox" checked={checked}
              onChange={(e) => setChecked(e.target.checked)} />
            <span>{t('policy.checkbox')}</span>
          </label>
          <div className="modal-actions u-mt-4">
            <Button icon="check" loading={busy} disabled={!checked || !rows}
              onClick={() => void accept()}>
              {t('policy.acceptButton')}
            </Button>
            <Button variant="secondary" icon="logout"
              onClick={() => void logout(navigate, refreshMe)}>
              {t('policy.logout')}
            </Button>
          </div>
        </>
      ) : (
        <div className="modal-actions u-mt-4">
          <Button variant="secondary" onClick={onClose}>{t('common.close')}</Button>
        </div>
      )}
    </Modal>
  );
}

/** Blocking gate: after login, whenever acceptance is pending at the
 *  current policy versions (incl. version re-accept). Staff included —
 *  backend PolicyGate applies to everyone. */
export function PolicyGate() {
  const { me } = useApp();
  const [pending, setPending] = useState(false);
  const [tick, setTick] = useState(0);
  const userId = me?.user.id;
  useEffect(() => {
    if (!userId) { setPending(false); return; }
    let live = true;
    api<unknown>('/policies')
      .then((d) => { if (live) setPending(pendingPolicies(unwrapList(d).items).length > 0); })
      .catch(() => { if (live) setPending(false); });
    return () => { live = false; };
  }, [userId, tick]);
  if (!me || !pending) return null;
  return (
    <PolicyModal open mode="accept"
      onAccepted={() => { setPending(false); setTick((v) => v + 1); }} />
  );
}

// --- Announcements -------------------------------------------------------------------

const DISMISSED_KEY = 'ph-dismissed-announcements';
export function readDismissedAnnouncements(): Set<string> {
  try {
    return new Set(JSON.parse(localStorage.getItem(DISMISSED_KEY) ?? '[]') as string[]);
  } catch { return new Set(); }
}
export function persistDismissal(id: string) {
  const set = readDismissedAnnouncements();
  set.add(id);
  try {
    localStorage.setItem(DISMISSED_KEY, JSON.stringify([...set].slice(-100)));
  } catch { /* private mode */ }
  void api(`/announcements/${id}/dismiss`, { method: 'POST', body: {} })
    .catch(() => undefined);
}

/** Banner strip + modal queue + ticker, each from its own type queue.
 *  Dismissal persists server-side (POST dismiss) + localStorage, per id,
 *  so it survives reloads/devices and never blocks another type. */
export function AnnouncementSurfaces() {
  const { t, locale, me, navigate } = useApp();
  const [items, setItems] = useState<Rec[]>([]);
  const [dismissed, setDismissed] = useState<Set<string>>(readDismissedAnnouncements);
  const userId = me?.user.id;

  useEffect(() => {
    if (!userId) { setItems([]); return; }
    let live = true;
    // One fetch, partitioned client-side by type (backend also supports
    // ?type=banner|modal|ticker; queues here mirror that contract).
    api<unknown>('/announcements?per_page=50')
      .then((d) => { if (live) setItems(unwrapList(d).items); })
      .catch(() => { if (live) setItems([]); });
    return () => { live = false; };
  }, [userId]);

  const dismiss = useCallback((id: string) => {
    persistDismissal(id);
    setDismissed(readDismissedAnnouncements());
  }, []);

  if (!me) return null;
  const queues = partitionAnnouncements(items, dismissed);
  const banner = queues.banner[0];
  const modal = queues.modal[0];
  const tickers = queues.ticker;

  return (
    <>
      {tickers.length > 0 && (
        <div className="announce-ticker" role="region" aria-label={t('announce.tickerLabel')}>
          <Icon name="megaphone" size={16} />
          <div className="announce-ticker-viewport">
            <div className="announce-ticker-track">
              {[0, 1].map((copy) => (
                <span key={copy} className="announce-ticker-copy"
                  aria-hidden={copy === 1 || undefined}>
                  {tickers.map((a) => (
                    <span key={str(a.id)} className="announce-ticker-item">
                      <strong>{localized(a, 'title', locale)}</strong>
                      {localized(a, 'body', locale)
                        ? <> — {localized(a, 'body', locale)}</> : null}
                    </span>
                  ))}
                </span>
              ))}
            </div>
          </div>
          <button type="button" className="icon-btn" aria-label={t('announce.dismiss')}
            onClick={() => tickers.forEach((a) => dismiss(str(a.id)))}>
            <Icon name="x" size={16} />
          </button>
        </div>
      )}
      {banner && (
        <div className="announce-banner" role="status">
          <Icon name="megaphone" size={20} />
          <p>
            <strong>{localized(banner, 'title', locale)}</strong>
            {localized(banner, 'body', locale)
              ? <> — {localized(banner, 'body', locale)}</> : null}{' '}
            <a href="/announcements"
              onClick={(e) => { e.preventDefault(); navigate('/announcements'); }}>
              {t('common.viewAll')}
            </a>
          </p>
          <button type="button" className="icon-btn" aria-label={t('announce.dismiss')}
            onClick={() => dismiss(str(banner.id))}>
            <Icon name="x" size={18} />
          </button>
        </div>
      )}
      {modal && (
        <Modal open titleKey="shell.announcement"
          onClose={() => dismiss(str(modal.id))}>
          <h3 className="ds-panel-title">{localized(modal, 'title', locale)}</h3>
          {localized(modal, 'body', locale)
            .split(/\n{2,}/).map((p, i) => <p key={i} className="u-mt-2">{p}</p>)}
          <div className="modal-actions u-mt-4">
            <Button onClick={() => dismiss(str(modal.id))}>{t('announce.dismiss')}</Button>
          </div>
        </Modal>
      )}
    </>
  );
}

export { announceType };
export type { ReactNode };
