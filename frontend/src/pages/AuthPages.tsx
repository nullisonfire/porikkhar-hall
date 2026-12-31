// Auth surfaces: split editorial layout (quiet product panel, no photo /
// gradient), login/register (email+password+Google), forgot/reset/verify
// wired to the existing API — handlers unchanged by the design slice.
// Routes (App.tsx): /login /register /forgot-password /reset-password?token&email
import { useEffect, useId, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError, apiBase } from '../lib/api';
import { Badge, Button, Modal } from '../components/ui';
import { Turnstile, turnstileBlocksSubmit } from '../components/turnstile';
import type { TurnstileState } from '../components/turnstile';
import { Icon } from '../components/icons';
import type { MessageKey } from '../i18n/messages';
import { PolicyModal } from '../components/surfaces';
import { siteText } from '../lib/site-config';
import { mergeDeviceLimit, parseDeviceLimit } from '../lib/device-limit';
import type { DeviceLimitPayload } from '../lib/device-limit';
import { formatDate } from '../lib/adapters';

/** Monochrome Google "G" mark (one-accent system; no brand hexes). */
function GoogleMark() {
  return (
    <svg width={19} height={19} viewBox="0 0 24 24" fill="none" stroke="currentColor"
      strokeWidth={2} strokeLinecap="round" aria-hidden="true" focusable="false">
      <path d="M20.8 12.6A8.8 8.8 0 1 1 12 3.2c2.4 0 4.5.8 6.2 2.3" />
      <path d="M21 12H12" />
    </svg>
  );
}

function AuthLayout({ titleKey, sub, children }: {
  titleKey: MessageKey; sub?: ReactNode; children: ReactNode;
}) {
  const { t, navigate, site, siteName, locale } = useApp();
  const tagline = siteText(site.site, 'tagline', locale);
  const benefits: MessageKey[] = ['auth.benefit1', 'auth.benefit2', 'auth.benefit3'];
  const options: MessageKey[] = [
    'landing.mock.opt1', 'landing.mock.opt2', 'landing.mock.opt3', 'landing.mock.opt4',
  ];
  const keys = ['A', 'B', 'C', 'D'];
  return (
    <div className="auth-wrap page" data-console="student">
      <aside className="auth-side" aria-hidden="true">
        <div>
          <p className="eyebrow">{siteName || t('app.name')}</p>
          <h2>{t('auth.side.title')}</h2>
          <p className="u-mt-3">{tagline || t('app.tagline')}</p>
        </div>
        {/* Quiet product panel: the real exam UI shape with the generic
            example question (illustrative only, no invented numbers). */}
        <div className="ds-panel">
          <div className="ds-panel-head">
            <span className="ds-panel-title">{t('landing.mock.title')}</span>
            <span className="u-meta">{t('landing.mock.try')}</span>
          </div>
          <p className="mock-question u-mt-0">{t('landing.mock.q')}</p>
          <div className="mock-options u-mt-4">
            {options.map((key, i) => (
              <div key={key} className="option" aria-checked={i === 0}>
                <span className="key">{keys[i]}</span>
                <span>{t(key)}</span>
                {i === 0 && <Icon name="check" size={17} className="u-ms-auto" />}
              </div>
            ))}
          </div>
        </div>
        <ul className="auth-benefits">
          {benefits.map((key, i) => (
            <li key={key}>
              <span className="icon-tile"><Icon name={(['timer', 'rotateCcw', 'trending'] as const)[i]} size={18} /></span>
              {t(key)}
            </li>
          ))}
        </ul>
      </aside>
      <div className="auth-main">
        <div className="auth-card">
          <a href="/" className="btn ghost small u-mb-4"
            onClick={(e) => { e.preventDefault(); navigate('/'); }}>
            <Icon name="arrowLeft" size={17} />{t('auth.backHome')}
          </a>
          <h1>{t(titleKey)}</h1>
          {sub && <p className="sub">{sub}</p>}
          {children}
        </div>
      </div>
    </div>
  );
}

function ErrorAlert({ error }: { error: ApiError | null }) {
  const { t } = useApp();
  if (!error) return null;
  return (
    <div className="alert error" role="alert">
      <Icon name="alert" size={19} />
      <span>
        {t(error.messageKey)}
        {error.correlationId && <span className="muted"> · {t('common.requestId', { id: error.correlationId })}</span>}
      </span>
    </div>
  );
}

function PasswordField({ value, onChange, autoComplete, error, hint }: {
  value: string; onChange: (v: string) => void; autoComplete: string;
  error?: string; hint?: boolean;
}) {
  const { t } = useApp();
  const [show, setShow] = useState(false);
  const hintId = useId();
  const errorId = useId();
  const describedBy = [hint ? hintId : '', error ? errorId : ''].filter(Boolean).join(' ') || undefined;
  const score = Math.min(4,
    (value.length >= 8 ? 1 : 0) + (value.length >= 12 ? 1 : 0)
    + (/[0-9]/.test(value) && /[A-Za-z\u0980-\u09FF]/.test(value) ? 1 : 0)
    + (/[^A-Za-z0-9]/.test(value) ? 1 : 0));
  const strengthKey: MessageKey = score <= 1 ? 'auth.strength.weak'
    : score === 2 ? 'auth.strength.fair' : score === 3 ? 'auth.strength.good' : 'auth.strength.strong';
  return (
    <label className="field">
      <span>{t('auth.password')}</span>
      <span className="pw-wrap u-rel">
        <input name="password" type={show ? 'text' : 'password'} value={value} required minLength={10}
          autoComplete={autoComplete} aria-invalid={!!error}
          aria-describedby={describedBy}
          onChange={(e) => onChange(e.target.value)} />
        <button type="button" className="icon-btn pw-toggle touch-target"
          aria-label={t(show ? 'auth.hidePassword' : 'auth.showPassword')}
          aria-pressed={show} onClick={() => setShow((s) => !s)}>
          <Icon name={show ? 'eyeOff' : 'eye'} size={20} />
        </button>
      </span>
      {hint && value.length > 0 && (
        <span className="strength" aria-live="polite">
          <span className="strength-bars" aria-hidden="true">
            {[1, 2, 3, 4].map((i) => (
              <span key={i} className={i <= score ? `on-${score}` : undefined} />
            ))}
          </span>
          {t('auth.strength')}: {t(strengthKey)}
        </span>
      )}
      {hint && <span id={hintId} className="field-hint">{t('auth.passwordHint')}</span>}
      {error && <span id={errorId} className="field-error" role="alert">{error}</span>}
    </label>
  );
}

/** Public resend (POST /auth/email/resend {email}): generic response for
 *  known/unknown emails, so the confirmation never confirms an account. */
function ResendVerification({ email }: { email: string }) {
  const { t } = useApp();
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(false);
  const [failed, setFailed] = useState(false);
  if (!email) return null;
  return (
    <div className="u-mt-4">
      <Button variant="ghost" icon="send" loading={busy} onClick={async () => {
        setBusy(true); setFailed(false);
        try {
          await api('/auth/email/resend', { method: 'POST', body: { email } });
          setSent(true);
        } catch { setFailed(true); } finally { setBusy(false); }
      }}>{t('auth.verify.resend')}</Button>
      {sent && (
        <p className="alert ok u-mt-3" role="status">
          <Icon name="checkCircle" size={18} /><span>{t('auth.verify.resent')}</span>
        </p>
      )}
      {failed && <p role="alert" className="field-error u-mt-3">{t('error.unknown')}</p>}
    </div>
  );
}

/** Max-device modal: shown after correct email/password or Google
 *  verification when the account is at its device limit. Continue is
 *  enabled only when the server reports a free seat — and the server
 *  re-counts on continue, so removing `disabled` cannot force entry. */
function DeviceLimitModal({ payload, onChange, onClose, onDone }: {
  payload: DeviceLimitPayload | null;
  onChange: (p: DeviceLimitPayload) => void;
  onClose: () => void;
  onDone: () => void;
}) {
  const { t, locale } = useApp();
  const [busyFp, setBusyFp] = useState<string | null>(null);
  const [continuing, setContinuing] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  if (!payload) return null;

  const logoutDevice = async (fingerprint: string) => {
    setBusyFp(fingerprint); setError(null);
    try {
      const data = await api<unknown>('/auth/device-limit/logout-device', {
        method: 'POST',
        body: { pending_token: payload.pending_token, fingerprint },
      });
      onChange(mergeDeviceLimit(payload, parseDeviceLimit(data, payload.pending_token)));
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
    } finally { setBusyFp(null); }
  };

  const continueLogin = async () => {
    setContinuing(true); setError(null);
    try {
      await api('/auth/device-limit/continue', {
        method: 'POST', body: { pending_token: payload.pending_token },
      });
      onDone();
    } catch (err) {
      // Still full (race / tampered disabled): server returns the
      // refreshed device list with the same pending token.
      if (err instanceof ApiError && err.code === 'device_limit_reached') {
        onChange(mergeDeviceLimit(payload, parseDeviceLimit(err.data, payload.pending_token)));
      } else {
        setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
      }
    } finally { setContinuing(false); }
  };

  return (
    <Modal open onClose={onClose} titleKey="auth.deviceLimit.title">
      <p className="u-text-2">{t('auth.deviceLimit.body', { max: payload.max_devices })}</p>
      <ErrorAlert error={error} />
      {payload.seat_available && (
        <p className="alert ok u-mt-3" role="status">
          <Icon name="checkCircle" size={18} /><span>{t('auth.deviceLimit.seatFree')}</span>
        </p>
      )}
      <ul className="u-stack-3 u-mt-4" style={{ listStyle: 'none', padding: 0, margin: 0 }}>
        {payload.sessions.map((session) => (
          <li key={session.fingerprint} className="ds-panel u-row" style={{ alignItems: 'center' }}>
            <span className="u-grow">
              <strong>{session.device_label || session.user_agent}</strong>
              {session.is_current && (
                <Badge tone="accent">{t('auth.deviceLimit.current')}</Badge>
              )}
              <span className="u-meta u-block">
                {session.ip_address}
                {' · '}
                {t('auth.deviceLimit.lastActive', { time: formatDate(locale, session.last_activity) })}
              </span>
            </span>
            <Button variant="danger" size="sm" icon="logout"
              loading={busyFp === session.fingerprint}
              disabled={busyFp !== null || continuing}
              onClick={() => void logoutDevice(session.fingerprint)}>
              {t('auth.deviceLimit.logoutDevice')}
            </Button>
          </li>
        ))}
      </ul>
      <Button size="lg" icon="login" className="u-full u-mt-4"
        loading={continuing} disabled={!payload.seat_available}
        onClick={() => void continueLogin()}>
        {t('auth.deviceLimit.continue')}
      </Button>
    </Modal>
  );
}

export function AuthPage({ mode }: { mode: 'login' | 'register' }) {
  const { t, navigate, refreshMe } = useApp();
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  const [shake, setShake] = useState(false);
  const [registered, setRegistered] = useState(false);
  const [captchaToken, setCaptchaToken] = useState<string | null>(null);
  const [captchaState, setCaptchaState] = useState<TurnstileState>('pending');
  const [captchaReset, setCaptchaReset] = useState(0);
  const [accepted, setAccepted] = useState(false);
  const [acceptError, setAcceptError] = useState(false);
  const [policyTab, setPolicyTab] = useState<string | null>(null);
  const [deviceLimit, setDeviceLimit] = useState<DeviceLimitPayload | null>(null);

  // Google path: pending token arrives in the URL fragment after
  // successful verification; scrub it from history, then load the
  // device list for the modal.
  useEffect(() => {
    if (mode !== 'login') return;
    const hash = new URLSearchParams(window.location.hash.replace(/^#/, ''));
    const token = hash.get('pending_login') ?? '';
    if (!token) return;
    try { window.history.replaceState(null, '', '/login'); } catch { /* ignore */ }
    api<unknown>('/auth/device-limit/status', {
      method: 'POST', body: { pending_token: token },
    }).then((data) => {
      const parsed = parseDeviceLimit(data, token);
      if (parsed) setDeviceLimit(parsed);
    }).catch((err: unknown) => {
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
    });
  }, [mode]);

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      if (mode === 'register') {
        if (!accepted) { setAcceptError(true); setBusy(false); return; }
        // Verification-first (S-08): register returns a generic 201 with
        // no session/user for new AND duplicate emails — never auto-login.
        // accept_terms/accept_policies record acceptance of the current
        // terms+privacy+refund versions server-side.
        await api('/auth/register', {
          method: 'POST',
          body: { name, email, password, password_confirmation: password, accept_terms: true, accept_policies: true, 'cf-turnstile-response': captchaToken ?? undefined },
        });
        setRegistered(true);
        return;
      }
      await api('/auth/login', { method: 'POST', body: { email, password, 'cf-turnstile-response': captchaToken ?? undefined } });
      await refreshMe();
      navigate('/dashboard');
    } catch (err) {
      // Correct credentials but device limit full: open the modal
      // instead of an error banner (no session was created).
      if (err instanceof ApiError && err.code === 'device_limit_reached') {
        const parsed = parseDeviceLimit(err.data);
        if (parsed) { setDeviceLimit(parsed); setBusy(false); return; }
      }
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
      setShake(true);
      setCaptchaReset((n) => n + 1); // token is single-use
      window.setTimeout(() => setShake(false), 450);
    } finally { setBusy(false); }
  }
  if (registered) {
    return (
      <AuthLayout titleKey="auth.register.title" sub={t('app.tagline')}>
        <div className="empty-state" role="status">
          <span className="icon-tile tone-success big" aria-hidden="true"><Icon name="mail" size={26} /></span>
          <p>{t('auth.register.sent')}</p>
          <ResendVerification email={email} />
          <Button className="u-mt-4" onClick={() => navigate('/login')}>{t('nav.login')}</Button>
        </div>
      </AuthLayout>
    );
  }
  const fieldError = (field: string) => error?.fields?.[field]?.[0];
  return (
    <AuthLayout titleKey={mode === 'login' ? 'auth.login.title' : 'auth.register.title'}
      sub={t('app.tagline')}>
      <div className={shake ? 'shake' : undefined}>
        <ErrorAlert error={error} />
        {mode === 'login' && error?.code === 'email_not_verified' && (
          <ResendVerification email={email} />
        )}
        <form onSubmit={onSubmit} method="post" aria-busy={busy || undefined}>
          {mode === 'register' && (
            <label className="field">
              <span>{t('auth.name')}</span>
              <input name="name" value={name} onChange={(e) => setName(e.target.value)} required
                autoComplete="name" aria-invalid={!!fieldError('name')}
                aria-describedby={fieldError('name') ? 'auth-name-error' : undefined} />
              {fieldError('name') && (
                <span id="auth-name-error" className="field-error" role="alert">{fieldError('name')}</span>
              )}
            </label>
          )}
          <label className="field">
            <span>{t('auth.email')}</span>
            <input name="email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} required
              autoComplete={mode === 'login' ? 'username' : 'email'} inputMode="email" aria-invalid={!!fieldError('email')}
              aria-describedby={fieldError('email') ? 'auth-email-error' : undefined} />
            {fieldError('email') && (
              <span id="auth-email-error" className="field-error" role="alert">{fieldError('email')}</span>
            )}
          </label>
          <PasswordField value={password} onChange={setPassword} hint={mode === 'register'}
            autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
            error={fieldError('password')} />
          {mode === 'login' && (
            <p className="u-row u-mb-4">
              <a className="u-ms-auto" href="/forgot-password"
                onClick={(e) => { e.preventDefault(); navigate('/forgot-password'); }}>
                {t('auth.forgot')}
              </a>
            </p>
          )}
          {mode === 'register' && (
            <div className="field">
              <label className="ds-check">
                <input type="checkbox" checked={accepted}
                  aria-invalid={acceptError || undefined}
                  onChange={(e) => { setAccepted(e.target.checked); setAcceptError(false); }} />
                <span>{t('auth.acceptPolicies')}</span>
              </label>
              <p className="auth-legal policy-links">
                {(['terms', 'privacy', 'refund'] as const).map((kind) => (
                  <button key={kind} type="button" className="btn ghost small"
                    onClick={() => setPolicyTab(kind)}>
                    {t(kind === 'terms' ? 'nav.terms' : kind === 'privacy' ? 'nav.privacy' : 'nav.refund')}
                  </button>
                ))}
              </p>
              {acceptError && (
                <span className="field-error" role="alert">{t('auth.acceptRequired')}</span>
              )}
            </div>
          )}
          <Turnstile onToken={setCaptchaToken} onStateChange={setCaptchaState}
            resetSignal={captchaReset} />
          <Button type="submit" size="lg" loading={busy} className="u-full"
            disabled={turnstileBlocksSubmit(captchaState)}
            icon={mode === 'login' ? 'login' : 'user'}>
            {t(mode === 'login' ? 'nav.login' : 'nav.register')}
          </Button>
        </form>
        <p className="auth-or" aria-hidden="true">{t('auth.or')}</p>
        {/* Full-page redirect: OAuth authorization-code flow on the API. */}
        <a className="btn google-btn" href={`${apiBase}/auth/google/redirect`}>
          <GoogleMark />{t('auth.google')}
        </a>
        <p className="auth-foot">
          {t(mode === 'login' ? 'auth.noAccount' : 'auth.haveAccount')}{' '}
          <a href={mode === 'login' ? '/register' : '/login'}
            onClick={(e) => { e.preventDefault(); navigate(mode === 'login' ? '/register' : '/login'); }}>
            {t(mode === 'login' ? 'nav.register' : 'nav.login')}
          </a>
        </p>
        <PolicyModal open={policyTab !== null} mode="view"
          initialKind={policyTab ?? 'terms'} onClose={() => setPolicyTab(null)} />
        <DeviceLimitModal payload={deviceLimit} onChange={setDeviceLimit}
          onClose={() => setDeviceLimit(null)}
          onDone={async () => {
            setDeviceLimit(null);
            await refreshMe();
            navigate('/dashboard');
          }} />
      </div>
    </AuthLayout>
  );
}

export function ForgotPasswordPage() {
  const { t, navigate } = useApp();
  const [email, setEmail] = useState('');
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [captchaToken, setCaptchaToken] = useState<string | null>(null);
  const [captchaState, setCaptchaState] = useState<TurnstileState>('pending');
  const [captchaReset, setCaptchaReset] = useState(0);
  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      await api('/auth/password/forgot', {
        method: 'POST',
        body: { email, 'cf-turnstile-response': captchaToken ?? undefined },
      });
      setSent(true); // same message whether or not the account exists
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
      setCaptchaReset((n) => n + 1);
    } finally { setBusy(false); }
  }
  return (
    <AuthLayout titleKey="auth.forgot.title" sub={t('auth.forgot.body')}>
      {sent ? (
        <div className="empty-state" role="status">
          <span className="icon-tile tone-success big" aria-hidden="true"><Icon name="mail" size={26} /></span>
          <p>{t('auth.forgot.sent')}</p>
          <Button onClick={() => navigate('/login')}>{t('nav.login')}</Button>
        </div>
      ) : (
        <form onSubmit={onSubmit} method="post" aria-busy={busy || undefined}>
          <ErrorAlert error={error} />
          <label className="field">
            <span>{t('auth.email')}</span>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)}
              required autoComplete="email" inputMode="email" />
          </label>
          <Turnstile onToken={setCaptchaToken} onStateChange={setCaptchaState}
            resetSignal={captchaReset} />
          <Button type="submit" size="lg" icon="send" loading={busy} className="u-full"
            disabled={turnstileBlocksSubmit(captchaState)}>
            {t('auth.forgot.send')}
          </Button>
          <p className="auth-foot">
            <a href="/login" onClick={(e) => { e.preventDefault(); navigate('/login'); }}>
              {t('nav.login')}
            </a>
          </p>
        </form>
      )}
    </AuthLayout>
  );
}

export function ResetPasswordPage() {
  const { t, navigate, path } = useApp();
  const params = new URLSearchParams(path.split('?')[1] ?? '');
  const [email, setEmail] = useState(params.get('email') ?? '');
  const [token, setToken] = useState(params.get('token') ?? '');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [mismatch, setMismatch] = useState(false);
  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    if (password !== confirm) { setMismatch(true); return; }
    setMismatch(false); setBusy(true); setError(null);
    try {
      await api('/auth/password/reset', {
        method: 'POST',
        body: { email, token, password, password_confirmation: confirm },
      });
      setDone(true);
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
    } finally { setBusy(false); }
  }
  return (
    <AuthLayout titleKey="auth.reset.title" sub={t('auth.reset.body')}>
      {done ? (
        <div className="empty-state" role="status">
          <span className="icon-tile tone-success big" aria-hidden="true"><Icon name="checkCircle" size={26} /></span>
          <p>{t('auth.reset.done')}</p>
          <Button onClick={() => navigate('/login')}>{t('nav.login')}</Button>
        </div>
      ) : (
        <form onSubmit={onSubmit} method="post" aria-busy={busy || undefined}>
          <ErrorAlert error={error} />
          <label className="field">
            <span>{t('auth.email')}</span>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)}
              required autoComplete="email" inputMode="email" />
          </label>
          <label className="field">
            <span>{t('auth.reset.token')}</span>
            <input value={token} onChange={(e) => setToken(e.target.value)} required
              autoComplete="one-time-code" className="mono" />
          </label>
          <PasswordField value={password} onChange={setPassword} hint autoComplete="new-password" />
          <label className="field">
            <span>{t('auth.reset.confirm')}</span>
            <input type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)}
              required minLength={10} autoComplete="new-password" aria-invalid={mismatch}
              aria-describedby={mismatch ? 'auth-confirm-error' : undefined} />
            {mismatch && (
              <span id="auth-confirm-error" className="field-error" role="alert">{t('auth.reset.mismatch')}</span>
            )}
          </label>
          <Button type="submit" size="lg" icon="key" loading={busy} className="u-full">
            {t('auth.reset.submit')}
          </Button>
        </form>
      )}
    </AuthLayout>
  );
}

/** /verify-email#token=…&email=… — landing for the verification mail link.
 *  Token rides in the hash (never sent to servers/logs); it is scrubbed
 *  from history as soon as it is read. */
export function VerifyEmailPage() {
  const { t, navigate, me, refreshMe } = useApp();
  const [state, setState] = useState<'working' | 'ok' | 'failed' | 'missing'>('working');
  const [linkEmail, setLinkEmail] = useState('');
  const started = useRef(false);
  useEffect(() => {
    if (started.current) return;
    started.current = true;
    const hash = new URLSearchParams(window.location.hash.replace(/^#/, ''));
    const query = new URLSearchParams(window.location.search);
    const token = hash.get('token') ?? query.get('token') ?? '';
    const email = hash.get('email') ?? query.get('email') ?? '';
    setLinkEmail(email);
    try { window.history.replaceState(null, '', '/verify-email'); } catch { /* ignore */ }
    if (!token || !email) { setState('missing'); return; }
    api('/auth/email/verify', { method: 'POST', body: { email, token } })
      .then(async () => { setState('ok'); await refreshMe().catch(() => undefined); })
      .catch(() => setState('failed'));
  }, [refreshMe]);
  return (
    <AuthLayout titleKey="auth.verify.title">
      <div className="empty-state" role="status" aria-busy={state === 'working' || undefined}>
        <span className={`icon-tile big${state === 'ok' ? ' tone-success' : state === 'working' ? '' : ' tone-danger'}`}
          aria-hidden="true">
          {state === 'working'
            ? <span className="spinner" />
            : <Icon name={state === 'ok' ? 'checkCircle' : 'alert'} size={26} />}
        </span>
        <p>{t(state === 'working' ? 'auth.verify.working'
          : state === 'ok' ? 'auth.verify.ok'
            : state === 'missing' ? 'auth.verify.missing' : 'auth.verify.failed')}</p>
        {(state === 'failed' || state === 'missing') && !me && (
          <ResendVerification email={linkEmail} />
        )}
        {state !== 'working' && (
          <Button className="u-mt-4" onClick={() => navigate(me ? '/profile' : '/login')}>
            {t(me ? 'auth.verify.goProfile' : 'auth.verify.goLogin')}
          </Button>
        )}
      </div>
    </AuthLayout>
  );
}
