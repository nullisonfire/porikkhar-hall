// Student account routes: notifications, announcements, profile, security
// (lazy chunk, perf P0-1).
// Defensive by design: slice-D endpoints (/dashboard, /wrong-questions,
// /security/overview, /policies/status, targeted /announcements) are used
// when present and degrade to honest composed/pending states when not —
// never fake data. All UI text via i18n keys (bn + en).
import { useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import {
  Avatar, Badge, Button, EmptyState, Field, ListState, PageHeader, Pagination, SegmentedControl,
  Skeleton, StatusBadge, Switch, ToastStack, useFetch, useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import type { IconName } from '../components/icons';
import { api, ApiError } from '../lib/api';
import {
  formatDate, localized, num, str, unwrapList,
  unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import type { MessageKey } from '../i18n/messages';
import { PolicyModal } from '../components/surfaces';

// --- shared helpers ----------------------------------------------------------
import {
  LoginGate,
  dismissAnnouncement, errText, fmt,
  readDismissed, uploadFile, useSoftFetch,
} from './student-shared';

const NOTIF_ICON: Record<string, IconName> = {
  exam: 'clipboard', result: 'award', payment: 'card', order: 'receipt',
  subscription: 'crown', support: 'headset', announcement: 'megaphone',
  security: 'shield', voucher: 'ticket',
};
function notifLink(n: Rec): string | null {
  let data: Rec = {};
  if (n.data && typeof n.data === 'object') data = n.data as Rec;
  else if (typeof n.data === 'string') {
    try { data = JSON.parse(n.data) as Rec; } catch { data = {}; }
  }
  const url = str(data.url ?? data.path ?? n.url);
  if (url.startsWith('/') && !url.startsWith('//')) return url;
  if (data.attempt_id) return `/results/${str(data.attempt_id)}`;
  if (data.order_code ?? data.public_code) {
    return `/my-orders?order=${encodeURIComponent(str(data.order_code ?? data.public_code))}`;
  }
  if (data.conversation_id) return '/support';
  return null;
}

export function NotificationsPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [filter, setFilter] = useState('all');
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useFetch<unknown>(
    `/notifications?page=${page}&per_page=20${filter === 'unread' ? '&unread=1' : ''}`);
  const list = unwrapList(data);
  const unreadCount = data ? num((data as Rec).unread_count) : 0;
  const today = new Date().toDateString();
  const groups: { key: MessageKey; items: Rec[] }[] = [
    { key: 'notif.today', items: list.items.filter((n) => new Date(str(n.created_at)).toDateString() === today) },
    { key: 'notif.earlier', items: list.items.filter((n) => new Date(str(n.created_at)).toDateString() !== today) },
  ];
  async function mark(path: string, okMsg?: string) {
    try { await api(path, { method: 'POST', body: {} }); if (okMsg) push(okMsg); reload(); }
    catch (e) { push(errText(t, e), 'danger'); }
  }
  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="stu.head.notifications" bodyKey="notif.body"
          actions={unreadCount > 0 ? (
            <Button variant="secondary" size="sm" icon="check"
              onClick={() => void mark('/notifications/read-all', t('notif.markedAll'))}>
              {t('notifications.markAllRead')}
            </Button>
          ) : undefined} />
        <div className="ds-toolbar">
          <SegmentedControl ariaLabel={t('notifications.title')} value={filter}
            onChange={(v) => { setFilter(v); setPage(1); }}
            options={[
              { value: 'all', label: t('notif.filterAll'), icon: 'bell' },
              { value: 'unread', label: t('notif.filterUnread') },
            ]} />
          {unreadCount > 0 && (
            <Badge tone="accent">{t('notifications.unread', { count: fmt(locale, unreadCount) })}</Badge>
          )}
        </div>
        <ListState loading={loading} error={error} empty={list.items.length === 0}
          onRetry={reload} skeleton="table" emptyState={(<EmptyState icon="bell" titleKey="stu.head.notifications" bodyKey="notif.emptyBody" />)}>
          <div className="u-stack-6">
            {groups.filter((g) => g.items.length).map((g) => (
              <section key={g.key}>
                <h2 className="ds-panel-title u-mb-4">{t(g.key)}</h2>
                <div className="ds-panel stagger"><div className="ds-list">
                  {g.items.map((n) => {
                    const link = notifLink(n);
                    const typeKey = Object.keys(NOTIF_ICON)
                      .find((k) => str(n.type).toLowerCase().includes(k));
                    return (
                      <article className="ds-list-row u-row" key={str(n.id)}>
                          <span className="icon-tile" aria-hidden="true">
                            <Icon name={typeKey ? NOTIF_ICON[typeKey] : 'bell'} size={20} />
                          </span>
                          <div className="row-main">
                            <h3 className="ds-panel-title u-row">
                              {localized(n, 'title', locale)}
                              {!n.read_at && <Badge tone="accent">{t('notif.filterUnread')}</Badge>}
                            </h3>
                            <p className="u-small u-text-2 u-mt-2">{localized(n, 'body', locale)}</p>
                            <p className="u-meta u-mt-2">{formatDate(locale, n.created_at)}</p>
                            <div className="exam-actions">
                              {link && (
                                <Button size="sm" icon="arrowRight" onClick={async () => {
                                  if (!n.read_at) {
                                    await api(`/notifications/${str(n.id)}/read`,
                                      { method: 'POST', body: {} }).catch(() => undefined);
                                  }
                                  navigate(link);
                                }}>{t('notif.open')}</Button>
                              )}
                              {!n.read_at && (
                                <Button variant="secondary" size="sm" icon="check"
                                  onClick={() => void mark(`/notifications/${str(n.id)}/read`)}>
                                  {t('notifications.markRead')}
                                </Button>
                              )}
                            </div>
                          </div>
                      </article>
                    );
                  })}
                </div></div>
              </section>
            ))}
          </div>
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
      </div>
    </LoginGate>
  );
}

// --- Announcements ------------------------------------------------------------------------

export function AnnouncementsPage() {
  const { t, locale } = useApp();
  const [toasts, push] = useToasts();
  const [dismissed, setDismissed] = useState<Set<string>>(readDismissed);
  const targeted = useSoftFetch('/announcements?per_page=50');
  const catalog = useSoftFetch(targeted.failed ? '/catalog/announcements?per_page=50' : null);
  const source = targeted.failed ? catalog : targeted;
  const items = (source.data ? unwrapList(source.data).items : [])
    .filter((a) => !dismissed.has(str(a.id)));
  return (
    <div className="page">
      <ToastStack items={toasts} />
      <PageHeader titleKey="stu.head.announcements" bodyKey="announce.body" />
      {source.loading ? <Skeleton rows={5} variant="table" />
        : items.length === 0 ? (
          <EmptyState icon="megaphone" titleKey="stu.head.announcements" bodyKey="announce.emptyBody" />
        ) : (
          <div className="ds-panel stagger"><div className="ds-list">
            {items.map((a) => (
              <article className="ds-list-row u-row" key={str(a.id)}>
                  <span className={`icon-tile${a.is_important ? ' tone-warning' : ''}`} aria-hidden="true">
                    <Icon name="megaphone" size={20} />
                  </span>
                  <div className="row-main">
                    <h2 className="ds-panel-title u-row">
                      {localized(a, 'title', locale)}
                      <Badge>{t(str(a.type ?? a.display_type) === 'modal'
                        ? 'announce.typeModal'
                        : str(a.type ?? a.display_type) === 'ticker'
                          ? 'announce.typeTicker' : 'announce.typeBanner')}</Badge>
                      {!!a.is_important && <Badge tone="warning">{t('announce.important')}</Badge>}
                    </h2>
                    <p className="u-small u-text-2 u-mt-2">{localized(a, 'body', locale)}</p>
                    <p className="u-meta u-mt-2">
                      {formatDate(locale, a.published_at ?? a.created_at)}
                      {a.ends_at ? <> · {t('announce.endsAt', { date: formatDate(locale, a.ends_at) })}</> : null}
                    </p>
                  </div>
                  <button type="button" className="icon-btn" aria-label={t('dash.dismiss')}
                    onClick={() => {
                      dismissAnnouncement(str(a.id));
                      setDismissed(readDismissed());
                      push(t('announce.dismissed'));
                    }}>
                    <Icon name="x" size={18} />
                  </button>
              </article>
            ))}
          </div></div>
        )}
    </div>
  );
}

// --- Profile --------------------------------------------------------------------------------

const PREF_KEYS = ['exam', 'payment', 'support', 'announce'] as const;
type PrefKey = typeof PREF_KEYS[number];

/** Unverified-email banner + resend (POST /auth/email/resend). */
function EmailVerifyBanner({ email, push }: {
  email: string; push: (msg: string, tone?: 'danger' | 'warning') => void;
}) {
  const { t } = useApp();
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(false);
  return (
    <section className="ds-panel u-mb-6" role="alert">
      <h2 className="ds-panel-title u-row">
        <Icon name="mail" size={18} />{t('profile.verifyBannerTitle')}
        <Badge tone="warning">{t('security.emailUnverified')}</Badge>
      </h2>
      <p className="muted u-small u-mt-2 u-mb-4 u-break-anywhere">{t('profile.verifyBannerBody', { email })}</p>
      {sent
        ? <p role="status"><Badge tone="success" icon="checkCircle">{t('profile.verifyResent')}</Badge></p>
        : (
          <Button size="sm" icon="send" loading={busy} onClick={async () => {
            setBusy(true);
            try {
              await api('/auth/email/resend', { method: 'POST', body: {} });
              setSent(true);
            } catch (e) { push(errText(t, e), 'danger'); } finally { setBusy(false); }
          }}>{t('profile.verifyResend')}</Button>
        )}
    </section>
  );
}

export function ProfilePage() {
  const { t, locale, setLocale, theme, toggleTheme, me, refreshMe, navigate } = useApp();
  const [toasts, push] = useToasts();
  const user = (me?.user ?? {}) as unknown as Rec;
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [saving, setSaving] = useState(false);
  const [avatarPreview, setAvatarPreview] = useState('');
  const [avatarBusy, setAvatarBusy] = useState(false);
  const [prefs, setPrefs] = useState<Record<PrefKey, boolean>>(() => {
    try {
      return { exam: true, payment: true, support: true, announce: false,
        ...JSON.parse(localStorage.getItem('ph-email-prefs') ?? '{}') };
    } catch { return { exam: true, payment: true, support: true, announce: false }; }
  });
  const subs = useSoftFetch('/subscriptions');
  const subList = subs.data ? unwrapList(subs.data).items : [];
  const activeSub = subList.find((s) => s.is_active === true || str(s.status) === 'active');
  const policies = useSoftFetch('/policies/status');
  const [policyTab, setPolicyTab] = useState<string | null>(null);
  const policyRows = policies.data ? unwrapList(policies.data).items : [];

  function setPref(key: PrefKey, value: boolean) {
    const next = { ...prefs, [key]: value };
    setPrefs(next);
    try { localStorage.setItem('ph-email-prefs', JSON.stringify(next)); } catch { /* ignore */ }
    // Server-side prefs when available; local copy remains the honest fallback.
    void api('/profile', { method: 'PATCH', body: { email_preferences: next } })
      .catch(() => undefined);
  }

  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="stu.head.profile" bodyKey="profile.body"
          actions={(
            <Button variant="secondary" icon="shield" onClick={() => navigate('/security')}>
              {t('profile.securityLink')}
            </Button>
          )} />
        {!user.email_verified_at && (
          <EmailVerifyBanner email={str(user.email)} push={push} />
        )}
        <div className="grid cols-2 cols-2-wide stagger">
          <form className="ds-panel" onSubmit={async (e: FormEvent) => {
            e.preventDefault(); setSaving(true);
            try {
              await api('/profile', {
                method: 'PATCH',
                body: { name: name || str(user.name), phone: phone || str(user.phone), locale },
              });
              push(t('profile.savedOk')); await refreshMe();
            } catch (err) { push(errText(t, err), 'danger'); } finally { setSaving(false); }
          }}>
            <div className="u-row u-mb-4">
              <Avatar name={str(user.name)} size={64}
                src={avatarPreview || str(user.avatar_url) || null} />
              <div className="u-grow u-break-anywhere">
                <p className="ds-panel-title">{str(user.name)}</p>
                <p className="muted u-small u-break-anywhere">{str(user.email)}</p>
                <p className="u-row u-mt-2">
                  <StatusBadge value={user.role} />
                  <StatusBadge value={user.status ?? 'active'} />
                  {!!user.email_verified_at && (
                    <Badge tone="success" icon="checkCircle">{t('profile.verifyDone')}</Badge>
                  )}
                </p>
              </div>
            </div>
            <Field labelKey="profile.avatar" hintKey="common.optional">
              <input type="file" accept="image/jpeg,image/png,image/webp,image/gif"
                aria-label={t('profile.avatar')} disabled={avatarBusy}
                onChange={async (e) => {
                  const file = e.target.files?.[0];
                  if (!file) return;
                  if (file.size > 2 * 1024 * 1024) {
                    push(t('stu.fileTooBig', { mb: fmt(locale, 2) }), 'danger'); return;
                  }
                  setAvatarPreview(URL.createObjectURL(file));
                  setAvatarBusy(true);
                  try {
                    const up = await uploadFile(file, 'avatar');
                    const res = await api<Rec>('/profile', {
                      method: 'PATCH', body: { avatar_attachment_id: up.id },
                    });
                    const saved = unwrapRecord(res, 'user');
                    const savedUrl = str(saved.avatar_url) || up.url || '';
                    // Cache-bust so the new photo shows immediately.
                    setAvatarPreview(savedUrl
                      ? savedUrl + (savedUrl.includes('?') ? '&' : '?') + 'v=' + up.id : '');
                    await refreshMe();
                    push(t('profile.avatarPending'));
                  } catch (err) {
                    setAvatarPreview(''); // unsaved photo must not look saved
                    push(err instanceof ApiError && err.code === 'storage_not_configured'
                      ? t('stu.storageOff') : errText(t, err), 'danger');
                  } finally { setAvatarBusy(false); }
                }} />
            </Field>
            <p className="muted u-small u-mb-4">{t('profile.avatarHint')}</p>
            <Field labelKey="auth.name">
              <input value={name} placeholder={str(user.name)} minLength={2} maxLength={120}
                onChange={(e) => setName(e.target.value)} />
            </Field>
            <Field labelKey="common.email">
              <input value={str(user.email)} disabled aria-readonly="true" />
            </Field>
            <Field labelKey="common.phone">
              <input value={phone} placeholder={str(user.phone)} maxLength={32}
                onChange={(e) => setPhone(e.target.value)} />
            </Field>
            <div className="grid cols-2">
              <Field labelKey="profile.locale">
                <select value={locale} onChange={(e) => setLocale(e.target.value as 'bn' | 'en')}>
                  <option value="bn">বাংলা</option>
                  <option value="en">English</option>
                </select>
              </Field>
              <Field labelKey="profile.theme">
                <SegmentedControl ariaLabel={t('profile.theme')} value={theme}
                  onChange={(v) => { if (v !== theme) toggleTheme(); }}
                  options={[
                    { value: 'light', label: t('profile.themeLight'), icon: 'sun' },
                    { value: 'dark', label: t('profile.themeDark'), icon: 'moon' },
                  ]} />
              </Field>
            </div>
            <Button type="submit" loading={saving} disabled={avatarBusy} icon="check">{t('common.save')}</Button>
          </form>
          <div className="u-stack-6">
            <section className="ds-panel">
              <h2 className="ds-panel-title u-mb-4">{t('profile.subscriptionSummary')}</h2>
              {activeSub ? (
                <>
                  <p><Badge tone="success" icon="crown">{t('dash.planActive')}</Badge></p>
                  <p className="muted u-small u-mt-2 u-mb-4">
                    {t('orders.validUntil', { date: formatDate(locale, activeSub.expires_at) })}
                  </p>
                  <Button variant="secondary" size="sm" onClick={() => navigate('/subscriptions')}>
                    {t('nav.subscriptions')}
                  </Button>
                </>
              ) : (
                <>
                  <p className="muted u-small u-mb-4">{t('profile.noSubBody')}</p>
                  <Button size="sm" icon="crown" onClick={() => navigate('/plans')}>
                    {t('nav.plans')}
                  </Button>
                </>
              )}
            </section>
            <section className="ds-panel">
              <h2 className="ds-panel-title">{t('profile.emailPrefs')}</h2>
              <p className="muted u-small u-mt-2">{t('profile.emailPrefsBody')}</p>
              <div className="ds-list u-mt-2">
              {([
                ['exam', 'profile.prefExam'], ['payment', 'profile.prefPayment'],
                ['support', 'profile.prefSupport'], ['announce', 'profile.prefAnnounce'],
              ] as [PrefKey, MessageKey][]).map(([key, label]) => (
                <div key={key} className="ds-list-row">
                  <span className="row-main u-small">{t(label)}</span>
                  <Switch checked={prefs[key]} label={t(label)}
                    onChange={(v) => setPref(key, v)} />
                </div>
              ))}
              </div>
            </section>
            {!policies.failed && policyRows.length > 0 && (
              <section className="ds-panel">
                <h2 className="ds-panel-title">{t('profile.policyTitle')}</h2>
                <div className="ds-list u-mt-2">
                {policyRows.map((r) => (
                  <div key={str(r.kind)} className="ds-list-row u-row">
                    <span className="row-main u-small">{localized(r, 'title', locale) || str(r.kind)}</span>
                    {r.accepted === true
                      ? <Badge tone="success" icon="checkCircle">
                          {t('profile.policyAccepted', { date: formatDate(locale, r.accepted_at) })}
                        </Badge>
                      : <Badge tone="warning">{t('profile.policyPending')}</Badge>}
                    <Button variant="ghost" size="sm"
                      onClick={() => setPolicyTab(str(r.kind))}>
                      {t('profile.policyView')}
                    </Button>
                    {r.accepted !== true && r.requires_acceptance === true && (
                      <Button size="sm" onClick={async () => {
                        try {
                          await api('/policies/accept', { method: 'POST', body: { all: true } });
                          push(t('policy.acceptedOk')); policies.reload();
                        } catch (e) { push(errText(t, e), 'danger'); }
                      }}>{t('profile.policyAccept')}</Button>
                    )}
                  </div>
                ))}
                </div>
              </section>
            )}
          </div>
        </div>
        <PolicyModal open={policyTab !== null} mode="view"
          initialKind={policyTab ?? 'terms'} onClose={() => setPolicyTab(null)} />
      </div>
    </LoginGate>
  );
}

// --- Security ---------------------------------------------------------------------------------

function deviceLabel(ua: string): string {
  const os = /Android/i.test(ua) ? 'Android' : /iPhone|iPad/i.test(ua) ? 'iOS'
    : /Windows/i.test(ua) ? 'Windows' : /Macintosh/i.test(ua) ? 'macOS'
    : /Linux/i.test(ua) ? 'Linux' : '';
  const browser = /Edg\//i.test(ua) ? 'Edge' : /Chrome\//i.test(ua) ? 'Chrome'
    : /Firefox\//i.test(ua) ? 'Firefox' : /Safari\//i.test(ua) ? 'Safari' : '';
  return [browser, os].filter(Boolean).join(' · ');
}

export function SecurityPage() {
  const { t, locale, me } = useApp();
  const [toasts, push] = useToasts();
  const overview = useSoftFetch('/security/overview');
  const eventsFetch = useSoftFetch('/security/events?per_page=50');
  const sessions = useFetch<unknown>('/auth/sessions');
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [confirm, setConfirm] = useState('');
  const [pwBusy, setPwBusy] = useState(false);
  const [hijackDesc, setHijackDesc] = useState('');
  const [hijackBusy, setHijackBusy] = useState(false);
  const ov = overview.data ? unwrapRecord(overview.data, 'data') : {};
  const overviewSessions: Rec[] = Array.isArray(ov.sessions) ? ov.sessions as Rec[] : [];
  const byFingerprint = new Map(overviewSessions.map((x) => [str(x.fingerprint), x]));
  const sessionRows: Rec[] = (sessions.data ? unwrapList(sessions.data).items : [])
    .map((row) => ({ ...byFingerprint.get(str(row.fingerprint ?? row.id)), ...row,
      device_label: row.device_label ?? byFingerprint.get(str(row.fingerprint ?? row.id))?.device_label,
      bound_ip: row.bound_ip ?? byFingerprint.get(str(row.fingerprint ?? row.id))?.bound_ip }));
  const loginAttempts: Rec[] = Array.isArray(ov.login_attempts) ? ov.login_attempts as Rec[] : [];
  const eventRows: Rec[] = eventsFetch.data ? unwrapList(eventsFetch.data).items : [];
  const incidents: Rec[] = eventRows.length > 0 ? eventRows
    : Array.isArray(ov.security_events) ? ov.security_events as Rec[]
    : Array.isArray(ov.incidents) ? ov.incidents as Rec[] : [];
  const binding = (ov.session_binding ?? null) as Rec | null;
  const hijackEvents = incidents.filter(
    (ev) => str(ev.type ?? ev.code) === 'session_hijack_detected' && !ev.acknowledged_at);
  const eventTitle = (ev: Rec): string =>
    localized(ev, 'title', locale) || localized(ev, 'label', locale)
    || t('security.eventFallback');
  const reports: Rec[] = Array.isArray(ov.hijack_reports) ? ov.hijack_reports as Rec[] : [];
  const emailVerified = ov.email_verified_at ?? (me?.user as Rec | undefined)?.email_verified_at;

  return (
    <LoginGate>
      <div className="page">
        <ToastStack items={toasts} />
        <PageHeader titleKey="stu.head.security" bodyKey="security.body"
          actions={(
            <Badge tone={emailVerified ? 'success' : 'warning'}
              icon={emailVerified ? 'checkCircle' : 'alert'}>
              {emailVerified ? t('security.emailVerified') : t('security.emailUnverified')}
            </Badge>
          )} />
        {!emailVerified && (
          <EmailVerifyBanner email={str((me?.user as Rec | undefined)?.email)} push={push} />
        )}
        {overview.failed && (
          <div className="alert warn" role="status">
            <Icon name="info" size={18} /><span>{t('security.pendingBody')}</span>
          </div>
        )}
        {hijackEvents.length > 0 && (
          <section className="alert error hijack-alert" role="alert">
            <Icon name="shieldAlert" size={22} />
            <div className="u-grow">
              <strong>{t('security.hijackWarningTitle')}</strong>
              <p>{t('security.hijackWarningBody')}</p>
              <p className="u-meta u-mt-2">
                {eventTitle(hijackEvents[0])} · {formatDate(locale, hijackEvents[0].created_at)}
                {hijackEvents[0].ip_address
                  ? <> · {t('security.ip')}: <span className="mono">{str(hijackEvents[0].ip_address)}</span></>
                  : null}
              </p>
            </div>
          </section>
        )}
        {binding && (
          <section className="ds-panel u-mb-6">
            <h2 className="ds-panel-title u-row">
              <Icon name="shield" size={19} />{t('security.bindingTitle')}
            </h2>
            <div className="ds-list u-mt-2">
              {([
                ['security.bindingUa', binding.ua_binding],
                ['security.bindingDevice', binding.device_binding],
                ['security.bindingIp', binding.ip_change_logout],
              ] as const).map(([labelKey, on]) => (
                <div key={labelKey} className="ds-list-row u-row">
                  <span className="row-main u-small">{t(labelKey)}</span>
                  <Badge tone={on === true ? 'success' : 'neutral'}>
                    {t(on === true ? 'security.bindingOn' : 'security.bindingOff')}
                  </Badge>
                </div>
              ))}
              <div className="ds-list-row u-row">
                <span className="row-main u-small">{t('security.bindingTolerance')}</span>
                <Badge>{t(str(binding.ip_tolerance) === 'subnet24'
                  ? 'security.toleranceSubnet' : 'security.toleranceStrict')}</Badge>
              </div>
            </div>
          </section>
        )}
        <div className="stagger u-stack-6">
          <section className="ds-panel">
            <div className="ds-panel-head">
              <h2 className="ds-panel-title">{t('security.sessionsTitle')}</h2>
              {sessionRows.length > 1 && (
                <Button variant="danger" size="sm" icon="logout" onClick={async () => {
                  try {
                    await api('/auth/sessions/revoke-others', { method: 'POST', body: {} });
                    push(t('security.revokedOthers')); sessions.reload();
                  } catch (e) { push(errText(t, e), 'danger'); }
                }}>{t('security.revokeOthers')}</Button>
              )}
            </div>
            <ListState loading={sessions.loading} error={sessions.error}
              empty={sessionRows.length === 0} onRetry={sessions.reload} skeleton="table">
              <div className="ds-list">
                {sessionRows.map((s) => (
                  <article key={str(s.id)} className="ds-list-row u-row">
                    <span className="icon-tile" aria-hidden="true"><Icon name="shield" size={20} /></span>
                    <div className="row-main">
                      <p className="u-row">
                        <strong>{str(s.device_label)
                          || deviceLabel(str(s.user_agent)) || t('security.deviceUnknown')}</strong>
                        {s.is_current ? <Badge tone="success">{t('profile.thisDevice')}</Badge> : null}
                      </p>
                      <p className="u-meta u-mt-2 u-break-anywhere">
                        {t('security.ip')}: <span className="mono">{str(s.ip_address ?? s.ip)}</span>
                        {s.bound_ip ? (
                          <> · {t('security.boundIp')}: <span className="mono">{str(s.bound_ip)}</span></>
                        ) : null}
                        {' · '}{t('security.lastActive', {
                          date: formatDate(locale, s.last_activity ?? s.last_active_at),
                        })}
                      </p>
                      <p className="u-meta mono u-break-anywhere">{str(s.user_agent)}</p>
                    </div>
                    {!s.is_current && (
                      <Button variant="danger" size="sm" onClick={async () => {
                        try {
                          await api(`/auth/sessions/${encodeURIComponent(str(s.id))}`, { method: 'DELETE' });
                          push(t('security.revokedOne')); sessions.reload();
                        } catch (e) { push(errText(t, e), 'danger'); }
                      }}>{t('profile.revoke')}</Button>
                    )}
                  </article>
                ))}
              </div>
            </ListState>
          </section>
          <div className="grid cols-2 cols-2-wide">
            <form className="ds-panel" onSubmit={async (e: FormEvent) => {
              e.preventDefault();
              if (next !== confirm) { push(t('error.validation'), 'danger'); return; }
              setPwBusy(true);
              try {
                await api('/auth/password/change', {
                  method: 'POST',
                  body: {
                    current_password: current, password: next, password_confirmation: confirm,
                  },
                });
                push(t('profile.passwordChanged'));
                setCurrent(''); setNext(''); setConfirm(''); sessions.reload();
              } catch (err) { push(errText(t, err), 'danger'); } finally { setPwBusy(false); }
            }}>
              <h2 className="ds-panel-title u-mb-4">{t('security.changePasswordTitle')}</h2>
              <Field labelKey="profile.currentPassword">
                <input type="password" required autoComplete="current-password"
                  value={current} onChange={(e) => setCurrent(e.target.value)} />
              </Field>
              <Field labelKey="profile.newPassword">
                <input type="password" required minLength={10} autoComplete="new-password"
                  value={next} onChange={(e) => setNext(e.target.value)} />
              </Field>
              <Field labelKey="profile.confirmPassword">
                <input type="password" required autoComplete="new-password"
                  value={confirm} onChange={(e) => setConfirm(e.target.value)} />
              </Field>
              <Button type="submit" loading={pwBusy} icon="key">
                {t('profile.changePassword')}
              </Button>
            </form>
            <form className="ds-panel"
              onSubmit={async (e: FormEvent) => {
                e.preventDefault(); setHijackBusy(true);
                try {
                  await api('/security/hijack-reports', {
                    method: 'POST',
                    body: { description: hijackDesc, revoke_other_sessions: true },
                  });
                  push(t('security.hijackDone')); setHijackDesc('');
                  sessions.reload(); overview.reload();
                } catch (err) { push(errText(t, err), 'danger'); }
                finally { setHijackBusy(false); }
              }}>
              <h2 className="ds-panel-title u-row">
                <span className="icon-tile tone-danger" aria-hidden="true">
                  <Icon name="shieldAlert" size={20} />
                </span>
                {t('security.hijackTitle')}
              </h2>
              <p className="muted u-small u-mt-2 u-mb-4">{t('security.hijackBody')}</p>
              <Field labelKey="security.hijackDesc">
                <textarea required minLength={10} maxLength={5000} value={hijackDesc}
                  onChange={(e) => setHijackDesc(e.target.value)} />
              </Field>
              <Button type="submit" variant="danger" loading={hijackBusy} icon="shieldAlert">
                {t('security.hijackSubmit')}
              </Button>
              {reports.length > 0 && (
                <>
                  <hr className="ds-divider" />
                  <h3 className="ds-panel-title u-mb-4">{t('security.myReports')}</h3>
                  <div className="ds-list">
                  {reports.map((r) => (
                    <p key={str(r.id)} className="ds-list-row u-small">
                      <StatusBadge value={r.status} />
                      <span className="u-meta">{formatDate(locale, r.created_at)}</span>
                      <span className="row-main">{str(r.description)}</span>
                    </p>
                  ))}
                  </div>
                </>
              )}
            </form>
          </div>
          {!overview.failed && (
            <div className="grid cols-2 cols-2-wide">
              <section className="ds-panel">
                <h2 className="ds-panel-title u-mb-4">{t('security.eventsTitle')}</h2>
                {incidents.length === 0
                  ? <p className="muted u-small">{t('security.incidentsEmpty')}</p>
                  : <div className="ds-list">{incidents.map((ev) => (
                    <article key={str(ev.id)} className="ds-list-row">
                      <div className="row-main u-stack-2">
                      <p className="u-row">
                        <Badge tone={str(ev.severity) === 'critical' ? 'danger'
                          : str(ev.severity) === 'warning' ? 'warning' : 'neutral'}>
                          <span className="u-break-anywhere">{eventTitle(ev)}</span>
                        </Badge>
                        <span className="u-meta">{formatDate(locale, ev.created_at)}</span>
                      </p>
                      {!!ev.ip_address && (
                        <p className="u-meta mono u-break-anywhere">
                          {t('security.ip')}: {str(ev.ip_address)}
                        </p>
                      )}
                      {!ev.acknowledged_at && (
                        <Button variant="secondary" size="sm" onClick={async () => {
                          try {
                            await api(`/security/incidents/${str(ev.id)}/acknowledge`,
                              { method: 'POST', body: {} });
                            push(t('security.acknowledged')); overview.reload(); eventsFetch.reload();
                          } catch (e) { push(errText(t, e), 'danger'); }
                        }}>{t('security.acknowledge')}</Button>
                      )}
                      </div>
                    </article>
                  ))}</div>}
              </section>
              <section className="ds-panel">
                <h2 className="ds-panel-title u-mb-4">{t('security.loginHistory')}</h2>
                {loginAttempts.length === 0
                  ? <p className="muted u-small">{t('security.incidentsEmpty')}</p>
                  : <div className="ds-list">{loginAttempts.map((a) => (
                    <p key={str(a.id)} className="ds-list-row u-row u-small">
                      <Icon name={a.success ? 'checkCircle' : 'ban'} size={17} />
                      <span>{a.success ? t('security.loginOk') : t('security.loginFail')}</span>
                      <span className="u-meta mono u-break-anywhere">{str(a.ip_address)}</span>
                      <span className="u-meta">{deviceLabel(str(a.user_agent))}</span>
                      <span className="u-meta u-ms-auto">{formatDate(locale, a.created_at)}</span>
                    </p>
                  ))}</div>}
              </section>
            </div>
          )}
        </div>
      </div>
    </LoginGate>
  );
}

// --- Plans / orders / subscriptions / redeem ----------------------------------------------
