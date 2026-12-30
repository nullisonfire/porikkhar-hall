import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { translate } from '../i18n/messages';
import type { Locale, MessageKey } from '../i18n/messages';
import {
  api, ApiError, HIJACK_EVENT, MAINTENANCE_EVENT, UNAUTHENTICATED_EVENT,
  registerStepUpHandler,
} from '../lib/api';
import type { StepUpRetry } from '../lib/api';
import {
  emptySiteConfig, parseMaintenance, parseSiteConfig, siteText, validColor,
} from '../lib/site-config';
import type { SiteConfig } from '../lib/site-config';
import { str } from '../lib/adapters';
import { applyPlatformFonts } from '../lib/appearance';
import type { Me } from '../lib/types';
import { mapMe } from '../lib/contract';

type Theme = 'light' | 'dark';
interface AppState {
  locale: Locale; setLocale: (l: Locale) => void;
  t: (key: MessageKey, params?: Record<string, string | number>) => string;
  theme: Theme; toggleTheme: () => void;
  me: Me | null; authLoading: boolean; refreshMe: () => Promise<void>;
  online: boolean; navigate: (path: string, replace?: boolean) => void; path: string;
  /** Public /site payload: branding, landing, maintenance, blocks. */
  site: SiteConfig; refreshSite: () => Promise<void>;
  /** Branding site name for the active locale ('' until loaded/unset). */
  siteName: string;
}
const Ctx = createContext<AppState | null>(null);

function initialLocale(): Locale {
  try { return localStorage.getItem('ph-lang') === 'en' ? 'en' : 'bn'; } catch { return 'bn'; }
}
function initialTheme(): Theme {
  try {
    const saved = localStorage.getItem('ph-theme');
    if (saved === 'dark' || saved === 'light') return saved;
  } catch { /* fall through */ }
  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}

export function AppProvider({ children }: { children: ReactNode }) {
  const [locale, setLocaleState] = useState<Locale>(initialLocale);
  const [theme, setTheme] = useState<Theme>(initialTheme);
  const [me, setMe] = useState<Me | null>(null);
  const [authLoading, setAuthLoading] = useState(true);
  const [online, setOnline] = useState(navigator.onLine);
  const [path, setPath] = useState(window.location.pathname + window.location.search);
  const [site, setSite] = useState<SiteConfig>(emptySiteConfig);

  const setLocale = useCallback((l: Locale) => {
    setLocaleState(l);
    document.documentElement.lang = l;
    try { localStorage.setItem('ph-lang', l); } catch { /* private mode */ }
  }, []);
  const toggleTheme = useCallback(() => setTheme((cur) => {
    const next = cur === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = next === 'dark' ? 'dark' : '';
    try { localStorage.setItem('ph-theme', next); } catch { /* ignore */ }
    return next;
  }), []);

  useEffect(() => { document.documentElement.lang = locale; }, [locale]);
  useEffect(() => {
    document.documentElement.dataset.theme = theme === 'dark' ? 'dark' : '';
  }, [theme]);
  useEffect(() => {
    const on = () => setOnline(true); const off = () => setOnline(false);
    window.addEventListener('online', on); window.addEventListener('offline', off);
    return () => { window.removeEventListener('online', on); window.removeEventListener('offline', off); };
  }, []);
  useEffect(() => {
    const onPop = () => setPath(window.location.pathname + window.location.search);
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  const navigate = useCallback((to: string, replace = false) => {
    if (replace) window.history.replaceState(null, '', to);
    else window.history.pushState(null, '', to);
    setPath(to);
    window.scrollTo({ top: 0 });
  }, []);

  const meSeq = useRef(0);
  const refreshMe = useCallback(async () => {
    // Latest call wins: parallel /auth/me calls (mount bootstrap +
    // login + hijack handler) must not resolve out of order and
    // resurrect a stale signed-in/signed-out state.
    const seq = ++meSeq.current;
    try {
      const next = mapMe(await api('/auth/me'));
      if (meSeq.current === seq) setMe(next);
    } catch (e) {
      if (meSeq.current === seq && e instanceof ApiError && e.status === 401) setMe(null);
    } finally { if (meSeq.current === seq) setAuthLoading(false); }
  }, []);
  // A 401 from any authed call means the session is gone server-side:
  // clear the signed-in UI at once (no "signed in but log in again").
  useEffect(() => {
    const onUnauth = () => { setMe(null); setAuthLoading(false); };
    window.addEventListener(UNAUTHENTICATED_EVENT, onUnauth);
    return () => window.removeEventListener(UNAUTHENTICATED_EVENT, onUnauth);
  }, []);
  useEffect(() => { void refreshMe(); }, [refreshMe]);
  // Hijack 401: this browser's session is rejected server-side; re-check
  // auth once (guarded against the event its own 401 re-fires) so the
  // shell drops to signed-out and /login is usable again. The original
  // device's session is untouched server-side.
  const hijackCheckedAt = useRef(0);
  useEffect(() => {
    const onHijack = () => {
      if (Date.now() - hijackCheckedAt.current < 10_000) return;
      hijackCheckedAt.current = Date.now();
      void refreshMe();
    };
    window.addEventListener(HIJACK_EVENT, onHijack);
    return () => window.removeEventListener(HIJACK_EVENT, onHijack);
  }, [refreshMe]);

  const refreshSite = useCallback(async () => {
    try {
      const parsed = parseSiteConfig(await api('/site', { timeoutMs: 6000 }));
      setSite(parsed);
      // First visit only: honour the admin default locale.
      try {
        if (!localStorage.getItem('ph-lang')) {
          const d = str(parsed.site.default_locale);
          if (d === 'en' || d === 'bn') setLocale(d);
        }
      } catch { /* private mode */ }
    } catch {
      // /site unreachable: mark loaded so the shell never hangs on a
      // splash; branding/maintenance fall back to i18n defaults. A 503
      // maintenance_mode here still arrives via the global event below.
      setSite((cur) => (cur.loaded ? cur : { ...cur, loaded: true }));
    }
  }, [setLocale]);
  useEffect(() => { void refreshSite(); }, [refreshSite]);
  // Live maintenance/branding transitions without a manual reload.
  useEffect(() => {
    const id = window.setInterval(() => { void refreshSite(); }, 45_000);
    const onVis = () => { if (!document.hidden) void refreshSite(); };
    document.addEventListener('visibilitychange', onVis);
    return () => { window.clearInterval(id); document.removeEventListener('visibilitychange', onVis); };
  }, [refreshSite]);
  // Any API 503 maintenance_mode flips the shell immediately.
  useEffect(() => {
    const onMaint = (e: Event) => {
      const detail = (e as CustomEvent).detail as unknown;
      if (detail && typeof detail === 'object') {
        setSite((cur) => ({ ...cur, loaded: true, maintenance: parseMaintenance(detail) }));
      } else void refreshSite();
    };
    window.addEventListener(MAINTENANCE_EVENT, onMaint);
    return () => window.removeEventListener(MAINTENANCE_EVENT, onMaint);
  }, [refreshSite]);

  // Root platform fonts -> @font-face + --font-bn/--font-en (defaults
  // Hind Siliguri/Inter when no custom font is active).
  useEffect(() => {
    if (site.loaded) applyPlatformFonts(site.appearance.fonts);
  }, [site.loaded, site.appearance.fonts]);

  // Branding -> DOM: colours as CSS vars, favicon, meta/SEO/OG tags.
  useEffect(() => {
    if (!site.loaded) return;
    const root = document.documentElement;
    const primary = validColor(site.site.primary_color);
    const accent = validColor(site.site.accent_color);
    const setVar = (name: string, value: string | null) => {
      if (value) root.style.setProperty(name, value);
      else root.style.removeProperty(name);
    };
    setVar('--site-primary', primary);
    setVar('--site-accent', accent);
    if (primary) {
      root.style.setProperty('--accent', primary);
      root.style.setProperty('--accent-hover',
        `color-mix(in srgb, ${primary} 82%, ${theme === 'dark' ? 'white' : 'black'})`);
      root.style.setProperty('--accent-text',
        theme === 'dark' ? `color-mix(in srgb, ${primary} 55%, white)` : primary);
      root.style.setProperty('--accent-soft',
        `color-mix(in srgb, ${primary} 12%, transparent)`);
      root.style.setProperty('--accent-ring',
        `color-mix(in srgb, ${primary} 22%, transparent)`);
    } else {
      ['--accent', '--accent-hover', '--accent-text', '--accent-soft', '--accent-ring']
        .forEach((n) => root.style.removeProperty(n));
    }
    const setMeta = (selector: string, attr: string, value: string) => {
      if (!value) return;
      let el = document.head.querySelector<HTMLMetaElement>(selector);
      if (!el) {
        el = document.createElement('meta');
        const m = selector.match(/\[(\w+)(?::\w+)?="([^"]+)"\]/);
        if (m) el.setAttribute(m[1] === 'property' ? 'property' : 'name', m[2]);
        document.head.appendChild(el);
      }
      el.setAttribute(attr, value);
    };
    const desc = siteText(site.site, 'meta_description', locale);
    setMeta('meta[name="description"]', 'content', desc);
    setMeta('meta[property="og:description"]', 'content', desc);
    setMeta('meta[name="twitter:description"]', 'content', desc);
    const seo = siteText(site.site, 'seo_title', locale);
    setMeta('meta[property="og:title"]', 'content', seo);
    setMeta('meta[name="twitter:title"]', 'content', seo);
    const name = siteText(site.site, 'name', locale);
    setMeta('meta[property="og:site_name"]', 'content', name);
    const og = str(site.site.og_image_url).trim();
    if (og) {
      setMeta('meta[property="og:image"]', 'content', og);
      setMeta('meta[name="twitter:image"]', 'content', og);
    }
    const favicon = str(site.site.favicon_url).trim();
    if (favicon) {
      let link = document.head.querySelector<HTMLLinkElement>('link[rel="icon"]');
      if (!link) {
        link = document.createElement('link');
        link.rel = 'icon';
        document.head.appendChild(link);
      }
      link.href = favicon;
      link.removeAttribute('type');
      link.removeAttribute('sizes');
    }
  }, [site, locale, theme]);

  const value = useMemo<AppState>(() => ({
    locale, setLocale, theme, toggleTheme, me, authLoading, refreshMe, online, navigate, path,
    site, refreshSite,
    siteName: siteText(site.site, 'name', locale),
    t: (key, params) => translate(locale, key, params),
  }), [locale, setLocale, theme, toggleTheme, me, authLoading, refreshMe, online, navigate, path,
    site, refreshSite]);
  return (
    <Ctx.Provider value={value}>
      {children}
      <StepUpModal locale={locale} />
    </Ctx.Provider>
  );
}

interface StepUpPrompt {
  retry: StepUpRetry;
  resolve: (done: boolean) => void;
  reject: (error: unknown) => void;
}

/** Global step-up password modal (see lib/api interceptor): any sensitive
 *  action answered 403 step_up_required prompts here instead of dying on
 *  a toast — maintenance toggle, site settings, subscriptions, … Wrong
 *  password keeps the modal open with an error; cancel rejects the
 *  original request. Concurrent prompts queue; one confirmed within the
 *  last minute auto-retries (backend stamps the session for 15 minutes,
 *  so no second password entry is needed and none is stored). */
function StepUpModal({ locale }: { locale: Locale }) {
  const t = useCallback(
    (key: MessageKey, params?: Record<string, string | number>) => translate(locale, key, params),
    [locale]);
  const [current, setCurrent] = useState<StepUpPrompt | null>(null);
  const [password, setPassword] = useState('');
  const [failed, setFailed] = useState(false);
  const [busy, setBusy] = useState(false);
  const queue = useRef<StepUpPrompt[]>([]);
  const active = useRef<StepUpPrompt | null>(null);
  const confirmedAt = useRef(0);

  useEffect(() => registerStepUpHandler(async (retry) => {
    if (Date.now() - confirmedAt.current < 60_000 && await retry('')) return true;
    return new Promise<boolean>((resolve, reject) => {
      const prompt = { retry, resolve, reject };
      if (active.current) queue.current.push(prompt);
      else { active.current = prompt; setCurrent(prompt); }
    });
  }), []);

  const finish = useCallback((done: boolean, error?: unknown) => {
    if (done) confirmedAt.current = Date.now();
    // A non-step-up retry failure rejects the original request with that
    // real error (validation, network, …), never a fake cancellation.
    if (error !== undefined) active.current?.reject(error);
    else active.current?.resolve(done);
    setPassword(''); setFailed(false); setBusy(false);
    const next = queue.current.shift() ?? null;
    active.current = next;
    if (!next) { setCurrent(null); return; }
    if (!done) { setCurrent(next); return; }
    // Just confirmed: the session stamp is fresh, so a queued prompt
    // retries without asking for the password again.
    setCurrent(null);
    void next.retry('').then(
      (ok) => { if (ok) { next.resolve(true); finish(true); } else setCurrent(next); },
      (err: unknown) => { next.reject(err); finish(false); },
    );
  }, []);

  const submit = async () => {
    if (!current || !password || busy) return;
    setBusy(true); setFailed(false);
    try {
      if (await current.retry(password)) finish(true);
      else { setFailed(true); setPassword(''); setBusy(false); }
    } catch (error) {
      finish(false, error);
    }
  };

  if (!current) return null;
  return (
    <div className="dialog-backdrop modal-backdrop sheet-backdrop" role="presentation"
      onClick={() => { if (!busy) finish(false); }}>
      <div className="dialog card modal modal-sheet" role="dialog" aria-modal="true"
        aria-label={t('adm.stepUp.title')} onClick={(e) => e.stopPropagation()}
        onKeyDown={(e) => { if (e.key === 'Escape' && !busy) finish(false); }}>
        <div className="modal-head">
          <h2>{t('adm.stepUp.title')}</h2>
          <button type="button" className="icon-btn" aria-label={t('common.close')}
            onClick={() => { if (!busy) finish(false); }}>
            <span aria-hidden="true">×</span>
          </button>
        </div>
        <p className="u-text-2">{t('adm.stepUp.body')}</p>
        <form onSubmit={(e) => { e.preventDefault(); void submit(); }}>
          <label className="field">
            <span>{t('auth.password')}</span>
            <input type="password" required autoFocus autoComplete="current-password"
              value={password} aria-invalid={failed || undefined}
              onChange={(e) => setPassword(e.target.value)} />
            {failed && <span className="field-error" role="alert">{t('adm.stepUp.failed')}</span>}
          </label>
          <div className="u-row u-mt-4">
            <button type="submit" className="btn" disabled={busy || !password} aria-busy={busy || undefined}>
              {busy && <span className="spinner" aria-hidden="true" />}
              {t('common.confirm')}
            </button>
            <button type="button" className="btn secondary" disabled={busy}
              onClick={() => finish(false)}>
              {t('common.cancel')}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

export function useApp(): AppState {
  const ctx = useContext(Ctx);
  if (!ctx) throw new Error('useApp outside AppProvider');
  return ctx;
}
