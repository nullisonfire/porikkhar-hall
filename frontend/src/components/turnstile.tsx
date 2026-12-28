// Cloudflare Turnstile widget (managed mode) for auth + contact forms.
//
// Backend gate: when TURNSTILE_SECRET_KEY is set, login/register/forgot/
// contact require a valid `cf-turnstile-response` token and fail closed.
// The public site key comes from GET /site (`turnstile_site_key`, public
// by design; the secret never reaches the browser). No site key and not
// required => render nothing and forms behave exactly as before (dev).
// Secret set without a site key => clear bn/en configuration error instead
// of the old silent captcha_failed. Script blocked => error + retry.
//
// Tokens are single-use: parents bump `resetSignal` after a failed submit
// and the widget resets for a fresh token.
import { useCallback, useEffect, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { Icon } from './icons';

export type TurnstileState =
  | 'pending'       // config not loaded yet — submit stays disabled
  | 'disabled'      // not configured — no widget, submit free
  | 'awaiting'      // widget shown, no token yet
  | 'verified'      // token ready
  | 'error'         // script/widget failed — retry offered
  | 'unconfigured'; // required by backend but no site key

export interface TurnstileConfig { siteKey: string | null; required: boolean }

export function parseTurnstileConfig(data: unknown): TurnstileConfig {
  const root = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>;
  const nested = (root.data && typeof root.data === 'object'
    ? root.data : {}) as Record<string, unknown>;
  const raw = root.turnstile_site_key ?? nested.turnstile_site_key;
  const siteKey = typeof raw === 'string' && raw.trim() !== '' ? raw.trim() : null;
  const required = root.turnstile_required === true || nested.turnstile_required === true;
  return { siteKey, required };
}

interface TurnstileApi {
  render: (el: HTMLElement, opts: Record<string, unknown>) => string;
  reset: (id?: string) => void;
  remove: (id?: string) => void;
}
declare global {
  interface Window { turnstile?: TurnstileApi }
}

const SCRIPT_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
let scriptPromise: Promise<TurnstileApi> | null = null;

/** Load api.js once (explicit render). Rejects if blocked/offline so the
 *  caller can show a retry instead of failing silently. Exported for tests. */
export function loadTurnstileScript(
  doc: Document = document,
  win: Window = window,
): Promise<TurnstileApi> {
  if (win.turnstile) return Promise.resolve(win.turnstile);
  if (scriptPromise) return scriptPromise;
  scriptPromise = new Promise<TurnstileApi>((resolve, reject) => {
    const script = doc.createElement('script');
    script.src = SCRIPT_SRC;
    script.async = true;
    script.defer = true;
    script.dataset.turnstile = 'true';
    script.onload = () => {
      if (win.turnstile) resolve(win.turnstile);
      else { scriptPromise = null; reject(new Error('turnstile_missing')); }
    };
    script.onerror = () => {
      scriptPromise = null;
      script.remove();
      reject(new Error('turnstile_blocked'));
    };
    doc.head.appendChild(script);
  });
  return scriptPromise;
}

/** Test hook: forget the cached script promise. */
export function resetTurnstileScriptCache(): void { scriptPromise = null; }

let configPromise: Promise<TurnstileConfig> | null = null;
function fetchConfig(): Promise<TurnstileConfig> {
  configPromise ??= api<unknown>('/site')
    .then(parseTurnstileConfig)
    .catch((err) => { configPromise = null; throw err; });
  return configPromise;
}

export function Turnstile({ onToken, onStateChange, resetSignal = 0 }: {
  onToken: (token: string | null) => void;
  onStateChange?: (state: TurnstileState) => void;
  resetSignal?: number;
}) {
  const { t, theme, locale } = useApp();
  const hostRef = useRef<HTMLDivElement>(null);
  const widgetIdRef = useRef<string | null>(null);
  const callbacksRef = useRef({ onToken, onStateChange });
  callbacksRef.current = { onToken, onStateChange };
  const [config, setConfig] = useState<TurnstileConfig | null>(null);
  const [configFailed, setConfigFailed] = useState(false);
  const [state, setState] = useState<TurnstileState>('pending');
  const [notice, setNotice] = useState<'expired' | null>(null);
  const [retryTick, setRetryTick] = useState(0);

  const emit = useCallback((next: TurnstileState, token: string | null) => {
    setState(next);
    callbacksRef.current.onToken(token);
    callbacksRef.current.onStateChange?.(next);
  }, []);

  // 1) Public config (site key only — never the secret).
  useEffect(() => {
    let live = true;
    fetchConfig()
      .then((cfg) => { if (live) { setConfig(cfg); setConfigFailed(false); } })
      .catch(() => { if (live) setConfigFailed(true); });
    return () => { live = false; };
  }, [retryTick]);

  useEffect(() => {
    if (configFailed) emit('error', null);
    else if (config && !config.siteKey) {
      emit(config.required ? 'unconfigured' : 'disabled', null);
    }
  }, [config, configFailed, emit]);

  // 2) Render widget when a site key exists; re-render on theme/locale.
  const siteKey = config?.siteKey ?? null;
  useEffect(() => {
    if (!siteKey) return;
    let live = true;
    emit('awaiting', null);
    loadTurnstileScript()
      .then((turnstile) => {
        if (!live || !hostRef.current) return;
        if (widgetIdRef.current) {
          try { turnstile.remove(widgetIdRef.current); } catch { /* gone */ }
          widgetIdRef.current = null;
        }
        hostRef.current.replaceChildren();
        widgetIdRef.current = turnstile.render(hostRef.current, {
          sitekey: siteKey,
          theme,
          language: locale,
          size: 'flexible',
          appearance: 'always',
          callback: (token: string) => { setNotice(null); emit('verified', token); },
          'expired-callback': () => { setNotice('expired'); emit('awaiting', null); },
          'timeout-callback': () => { setNotice('expired'); emit('awaiting', null); },
          'error-callback': () => emit('error', null),
        });
      })
      .catch(() => { if (live) emit('error', null); });
    return () => {
      live = false;
      if (widgetIdRef.current && window.turnstile) {
        try { window.turnstile.remove(widgetIdRef.current); } catch { /* gone */ }
        widgetIdRef.current = null;
      }
    };
  }, [siteKey, theme, locale, retryTick, emit]);

  // 3) Single-use tokens: parent bumps resetSignal after a failed submit.
  const firstReset = useRef(true);
  useEffect(() => {
    if (firstReset.current) { firstReset.current = false; return; }
    if (!siteKey) return;
    setNotice(null);
    emit('awaiting', null);
    if (widgetIdRef.current && window.turnstile) {
      try { window.turnstile.reset(widgetIdRef.current); } catch { /* re-render below */ }
    } else {
      setRetryTick((n) => n + 1);
    }
  }, [resetSignal, siteKey, emit]);

  if (state === 'disabled') return null;

  return (
    <div className="turnstile-wrap">
      <span className="turnstile-label" id="turnstile-label">{t('captcha.label')}</span>
      {siteKey && (
        <div ref={hostRef} className="turnstile-host" role="group"
          aria-labelledby="turnstile-label" aria-busy={state === 'awaiting' || undefined} />
      )}
      {state === 'pending' && (
        <p className="field-hint" role="status">{t('captcha.loading')}</p>
      )}
      {state === 'awaiting' && (
        <p className="field-hint" role="status">
          {t(notice === 'expired' ? 'captcha.expired' : 'captcha.verify')}
        </p>
      )}
      {state === 'error' && (
        <div className="alert warn" role="alert">
          <Icon name="alert" size={19} />
          <span>{t('captcha.failed')}</span>
          <button type="button" className="btn ghost small"
            onClick={() => { setConfigFailed(false); setRetryTick((n) => n + 1); }}>
            {t('common.retry')}
          </button>
        </div>
      )}
      {state === 'unconfigured' && (
        <div className="alert warn" role="alert">
          <Icon name="alert" size={19} />
          <span>{t('captcha.unconfigured')}</span>
        </div>
      )}
    </div>
  );
}

/** Submit gate: disabled while config/widget pending, awaiting a token,
 *  errored or misconfigured; free when disabled or verified. */
export function turnstileBlocksSubmit(state: TurnstileState): boolean {
  return state !== 'disabled' && state !== 'verified';
}
