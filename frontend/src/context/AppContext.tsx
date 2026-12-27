import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { translate } from '../i18n/messages';
import type { Locale, MessageKey } from '../i18n/messages';
import { api, ApiError } from '../lib/api';
import type { Me } from '../lib/types';
import { mapMe } from '../lib/contract';

type Theme = 'light' | 'dark';
interface AppState {
  locale: Locale; setLocale: (l: Locale) => void;
  t: (key: MessageKey, params?: Record<string, string | number>) => string;
  theme: Theme; toggleTheme: () => void;
  me: Me | null; authLoading: boolean; refreshMe: () => Promise<void>;
  online: boolean; navigate: (path: string) => void; path: string;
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

  const navigate = useCallback((to: string) => {
    window.history.pushState(null, '', to);
    setPath(to);
    window.scrollTo({ top: 0 });
  }, []);

  const refreshMe = useCallback(async () => {
    try { setMe(mapMe(await api('/auth/me'))); }
    catch (e) { if (e instanceof ApiError && e.status === 401) setMe(null); }
    finally { setAuthLoading(false); }
  }, []);
  useEffect(() => { void refreshMe(); }, [refreshMe]);

  const value = useMemo<AppState>(() => ({
    locale, setLocale, theme, toggleTheme, me, authLoading, refreshMe, online, navigate, path,
    t: (key, params) => translate(locale, key, params),
  }), [locale, setLocale, theme, toggleTheme, me, authLoading, refreshMe, online, navigate, path]);
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export function useApp(): AppState {
  const ctx = useContext(Ctx);
  if (!ctx) throw new Error('useApp outside AppProvider');
  return ctx;
}
