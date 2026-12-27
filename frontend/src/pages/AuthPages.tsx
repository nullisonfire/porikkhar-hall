import { useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError, apiBase } from '../lib/api';

export function AuthPage({ mode }: { mode: 'login' | 'register' }) {
  const { t, navigate, refreshMe } = useApp();
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      await api(mode === 'login' ? '/auth/login' : '/auth/register', {
        method: 'POST',
        body: mode === 'login' ? { email, password }
          : { name, email, password, password_confirmation: password },
      });
      await refreshMe();
      navigate('/catalog');
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
    } finally { setBusy(false); }
  }

  const fieldError = (field: string) => error?.fields?.[field]?.[0];
  return (
    <div className="page" style={{ maxWidth: 440, margin: '0 auto' }}>
      <h1>{t(mode === 'login' ? 'auth.login.title' : 'auth.register.title')}</h1>
      {error && (
        <div className="alert error" role="alert">
          {t(error.messageKey)}
          {error.correlationId && <div className="muted">{t('common.requestId', { id: error.correlationId })}</div>}
        </div>
      )}
      <form onSubmit={onSubmit} noValidate={false}>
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
        <label className="field">
          <span>{t('auth.password')}</span>
          <input type="password" value={password} onChange={(e) => setPassword(e.target.value)} required
            minLength={10} autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
            aria-invalid={!!fieldError('password')} aria-describedby="pw-hint" />
          <span id="pw-hint" className="muted">{t('auth.passwordHint')}</span>
          {fieldError('password') && <span className="field-error">{fieldError('password')}</span>}
        </label>
        <button className="btn" type="submit" disabled={busy} style={{ width: '100%' }}>
          {t(mode === 'login' ? 'nav.login' : 'nav.register')}
        </button>
      </form>
      <p className="muted" style={{ textAlign: 'center' }}>{t('auth.or')}</p>
      {/* Full-page redirect: OAuth authorization-code flow on the API. */}
      <a className="btn secondary" href={`${apiBase}/auth/google/redirect`} style={{ width: '100%' }}>
        {t('auth.google')}
      </a>
      <p>
        {t(mode === 'login' ? 'auth.noAccount' : 'auth.haveAccount')}{' '}
        <a href={mode === 'login' ? '/register' : '/login'}
          onClick={(e) => { e.preventDefault(); navigate(mode === 'login' ? '/register' : '/login'); }}>
          {t(mode === 'login' ? 'nav.register' : 'nav.login')}
        </a>
      </p>
    </div>
  );
}
