// Auth surfaces (Slice A): split-screen login/register (email+password+Google),
// forgot-password and reset-password wired to the existing API.
// Routes (App.tsx): /login /register /forgot-password /reset-password?token&email
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError, apiBase } from '../lib/api';
import { Button } from '../components/ui';
import { Icon } from '../components/icons';
import type { MessageKey } from '../i18n/messages';

function AuthLayout({ titleKey, sub, children }: {
  titleKey: MessageKey; sub?: ReactNode; children: ReactNode;
}) {
  const { t, navigate } = useApp();
  const benefits: MessageKey[] = ['auth.benefit1', 'auth.benefit2', 'auth.benefit3'];
  return (
    <div className="auth-wrap page" data-console="student">
      <aside className="auth-side" aria-hidden="true">
        <div>
          <h2>{t('auth.side.title')}</h2>
          <p style={{ marginTop: 14 }}>{t('app.tagline')}</p>
        </div>
        <ul className="auth-benefits">
          {benefits.map((key, i) => (
            <li key={key}>
              <span className="icon-tile"><Icon name={(['timer', 'rotateCcw', 'trending'] as const)[i]} size={20} /></span>
              {t(key)}
            </li>
          ))}
        </ul>
        <picture>
          {/* auth-side is display:none <=900px: media source stops the
              download on mobile instead of fetching a hidden image. */}
          <source media="(min-width: 901px)" srcSet="/images/hero-stem-sm.webp" type="image/webp" />
          <source media="(min-width: 901px)" srcSet="/images/hero-stem-sm.jpg" />
          <img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="
            alt="" width={640} height={357} loading="lazy" decoding="async" />
        </picture>
      </aside>
      <div className="auth-main">
        <div className="auth-card">
          <a href="/" className="btn ghost small" style={{ marginBottom: 18, paddingInlineStart: 4 }}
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
  const score = Math.min(4,
    (value.length >= 8 ? 1 : 0) + (value.length >= 12 ? 1 : 0)
    + (/[0-9]/.test(value) && /[A-Za-z\u0980-\u09FF]/.test(value) ? 1 : 0)
    + (/[^A-Za-z0-9]/.test(value) ? 1 : 0));
  const strengthKey: MessageKey = score <= 1 ? 'auth.strength.weak'
    : score === 2 ? 'auth.strength.fair' : score === 3 ? 'auth.strength.good' : 'auth.strength.strong';
  return (
    <label className="field">
      <span>{t('auth.password')}</span>
      <span className="pw-wrap" style={{ display: 'block' }}>
        <input type={show ? 'text' : 'password'} value={value} required minLength={10}
          autoComplete={autoComplete} aria-invalid={!!error}
          aria-describedby={hint ? 'pw-hint' : undefined}
          onChange={(e) => onChange(e.target.value)} />
        <button type="button" className="icon-btn pw-toggle"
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
      {hint && <span id="pw-hint" className="field-hint">{t('auth.passwordHint')}</span>}
      {error && <span className="field-error">{error}</span>}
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
    <div style={{ marginTop: 14 }}>
      <Button variant="ghost" icon="send" loading={busy} onClick={async () => {
        setBusy(true); setFailed(false);
        try {
          await api('/auth/email/resend', { method: 'POST', body: { email } });
          setSent(true);
        } catch { setFailed(true); } finally { setBusy(false); }
      }}>{t('auth.verify.resend')}</Button>
      {sent && <p role="status" style={{ marginTop: 10 }}>{t('auth.verify.resent')}</p>}
      {failed && <p role="alert" className="field-error" style={{ marginTop: 10 }}>{t('error.unknown')}</p>}
    </div>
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

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      if (mode === 'register') {
        // Verification-first (S-08): register returns a generic 201 with
        // no session/user for new AND duplicate emails — never auto-login.
        await api('/auth/register', {
          method: 'POST',
          body: { name, email, password, password_confirmation: password },
        });
        setRegistered(true);
        return;
      }
      await api('/auth/login', { method: 'POST', body: { email, password } });
      await refreshMe();
      navigate('/dashboard');
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
      setShake(true);
      window.setTimeout(() => setShake(false), 450);
    } finally { setBusy(false); }
  }
  if (registered) {
    return (
      <AuthLayout titleKey="auth.register.title" sub={t('app.tagline')}>
        <div className="empty-state" role="status">
          <span className="icon-tile tone-success big" aria-hidden="true"><Icon name="mail" size={28} /></span>
          <p>{t('auth.register.sent')}</p>
          <ResendVerification email={email} />
          <Button onClick={() => navigate('/login')} style={{ marginTop: 14 }}>{t('nav.login')}</Button>
        </div>
      </AuthLayout>
    );
  }
  const fieldError = (field: string) => error?.fields?.[field]?.[0];
  const agree = t('auth.agree', { terms: t('nav.terms'), privacy: t('nav.privacy') });
  return (
    <AuthLayout titleKey={mode === 'login' ? 'auth.login.title' : 'auth.register.title'}
      sub={t('app.tagline')}>
      <div className={shake ? 'shake' : undefined}>
        <ErrorAlert error={error} />
        {mode === 'login' && error?.code === 'email_not_verified' && (
          <ResendVerification email={email} />
        )}
        <form onSubmit={onSubmit}>
          {mode === 'register' && (
            <label className="field">
              <span>{t('auth.name')}</span>
              <input value={name} onChange={(e) => setName(e.target.value)} required
                autoComplete="name" aria-invalid={!!fieldError('name')} />
              {fieldError('name') && <span className="field-error">{fieldError('name')}</span>}
            </label>
          )}
          <label className="field">
            <span>{t('auth.email')}</span>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} required
              autoComplete="email" aria-invalid={!!fieldError('email')} />
            {fieldError('email') && <span className="field-error">{fieldError('email')}</span>}
          </label>
          <PasswordField value={password} onChange={setPassword} hint={mode === 'register'}
            autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
            error={fieldError('password')} />
          {mode === 'login' && (
            <p style={{ textAlign: 'end', margin: '-6px 0 16px' }}>
              <a href="/forgot-password"
                onClick={(e) => { e.preventDefault(); navigate('/forgot-password'); }}>
                {t('auth.forgot')}
              </a>
            </p>
          )}
          <Button type="submit" size="lg" loading={busy} style={{ width: '100%' }}
            icon={mode === 'login' ? 'login' : 'user'}>
            {t(mode === 'login' ? 'nav.login' : 'nav.register')}
          </Button>
        </form>
        <p className="auth-or">{t('auth.or')}</p>
        {/* Full-page redirect: OAuth authorization-code flow on the API. */}
        <a className="btn google-btn" href={`${apiBase}/auth/google/redirect`}>
          <Icon name="globe" size={19} />{t('auth.google')}
        </a>
        <p className="auth-foot">
          {t(mode === 'login' ? 'auth.noAccount' : 'auth.haveAccount')}{' '}
          <a href={mode === 'login' ? '/register' : '/login'}
            onClick={(e) => { e.preventDefault(); navigate(mode === 'login' ? '/register' : '/login'); }}>
            {t(mode === 'login' ? 'nav.register' : 'nav.login')}
          </a>
        </p>
        {mode === 'register' && (
          <p className="auth-legal">
            {agree.split(t('nav.terms'))[0]}
            <a href="/terms" onClick={(e) => { e.preventDefault(); navigate('/terms'); }}>{t('nav.terms')}</a>
            {agree.split(t('nav.terms'))[1]?.split(t('nav.privacy'))[0]}
            <a href="/privacy" onClick={(e) => { e.preventDefault(); navigate('/privacy'); }}>{t('nav.privacy')}</a>
            {agree.split(t('nav.privacy'))[1]}
          </p>
        )}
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
  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      await api('/auth/password/forgot', { method: 'POST', body: { email } });
      setSent(true); // same message whether or not the account exists
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
    } finally { setBusy(false); }
  }
  return (
    <AuthLayout titleKey="auth.forgot.title" sub={t('auth.forgot.body')}>
      {sent ? (
        <div className="empty-state" role="status">
          <span className="icon-tile tone-success big" aria-hidden="true"><Icon name="mail" size={28} /></span>
          <p>{t('auth.forgot.sent')}</p>
          <Button onClick={() => navigate('/login')}>{t('nav.login')}</Button>
        </div>
      ) : (
        <form onSubmit={onSubmit}>
          <ErrorAlert error={error} />
          <label className="field">
            <span>{t('auth.email')}</span>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)}
              required autoComplete="email" />
          </label>
          <Button type="submit" size="lg" icon="send" loading={busy} style={{ width: '100%' }}>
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
          <span className="icon-tile tone-success big" aria-hidden="true"><Icon name="checkCircle" size={28} /></span>
          <p>{t('auth.reset.done')}</p>
          <Button onClick={() => navigate('/login')}>{t('nav.login')}</Button>
        </div>
      ) : (
        <form onSubmit={onSubmit}>
          <ErrorAlert error={error} />
          <label className="field">
            <span>{t('auth.email')}</span>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)}
              required autoComplete="email" />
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
              required minLength={10} autoComplete="new-password" aria-invalid={mismatch} />
            {mismatch && <span className="field-error" role="alert">{t('auth.reset.mismatch')}</span>}
          </label>
          <Button type="submit" size="lg" icon="key" loading={busy} style={{ width: '100%' }}>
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
      <div className="empty-state" role="status">
        <span className={`icon-tile big${state === 'ok' ? ' tone-success' : ''}`} aria-hidden="true">
          <Icon name={state === 'ok' ? 'checkCircle' : state === 'working' ? 'refresh' : 'alert'} size={28} />
        </span>
        <p>{t(state === 'working' ? 'auth.verify.working'
          : state === 'ok' ? 'auth.verify.ok'
            : state === 'missing' ? 'auth.verify.missing' : 'auth.verify.failed')}</p>
        {(state === 'failed' || state === 'missing') && !me && (
          <ResendVerification email={linkEmail} />
        )}
        {state !== 'working' && (
          <Button onClick={() => navigate(me ? '/profile' : '/login')} style={{ marginTop: 14 }}>
            {t(me ? 'auth.verify.goProfile' : 'auth.verify.goLogin')}
          </Button>
        )}
      </div>
    </AuthLayout>
  );
}
