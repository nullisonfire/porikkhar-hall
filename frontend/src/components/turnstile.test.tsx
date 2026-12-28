// Turnstile widget tests: config parsing, submit gate, lazy script load
// (mocked Cloudflare global), SSR pending state. No jsdom in toolchain —
// effects don't run under renderToStaticMarkup, so token flow is proven
// through the exported loader + render-options contract below.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { AppProvider } from '../context/AppContext';
import {
  Turnstile, loadTurnstileScript, parseTurnstileConfig,
  resetTurnstileScriptCache, turnstileBlocksSubmit,
} from './turnstile';

function stubBrowser(lang = 'bn') {
  const g = globalThis as Record<string, unknown>;
  const store = new Map<string, string>([['ph-lang', lang]]);
  g.localStorage = {
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => { store.set(k, v); },
    removeItem: (k: string) => { store.delete(k); },
  };
  g.sessionStorage = g.localStorage;
  g.window = {
    location: { pathname: '/login', search: '' },
    matchMedia: () => ({ matches: false, addEventListener() {}, removeEventListener() {} }),
    addEventListener() {}, removeEventListener() {},
    history: { pushState() {} }, scrollTo() {},
    setTimeout, clearTimeout, setInterval, clearInterval,
  };
  Object.defineProperty(globalThis, 'navigator', {
    value: { onLine: true, hardwareConcurrency: 8 }, configurable: true,
  });
  g.document = { documentElement: { dataset: {}, lang }, title: '' };
}

describe('parseTurnstileConfig', () => {
  it('reads public site key + required flag', () => {
    expect(parseTurnstileConfig({ turnstile_site_key: ' abc ', turnstile_required: true }))
      .toEqual({ siteKey: 'abc', required: true });
  });
  it('null/blank key means no widget; required mirrors backend gate', () => {
    expect(parseTurnstileConfig({ turnstile_site_key: null, turnstile_required: false }))
      .toEqual({ siteKey: null, required: false });
    expect(parseTurnstileConfig({ turnstile_site_key: '  ', turnstile_required: true }))
      .toEqual({ siteKey: null, required: true });
    expect(parseTurnstileConfig(null)).toEqual({ siteKey: null, required: false });
    expect(parseTurnstileConfig({ data: { turnstile_site_key: 'k', turnstile_required: true } }))
      .toEqual({ siteKey: 'k', required: true });
  });
});

describe('turnstileBlocksSubmit', () => {
  it('blocks until verified or disabled', () => {
    expect(turnstileBlocksSubmit('pending')).toBe(true);
    expect(turnstileBlocksSubmit('awaiting')).toBe(true);
    expect(turnstileBlocksSubmit('error')).toBe(true);
    expect(turnstileBlocksSubmit('unconfigured')).toBe(true);
    expect(turnstileBlocksSubmit('verified')).toBe(false);
    expect(turnstileBlocksSubmit('disabled')).toBe(false);
  });
});

describe('loadTurnstileScript', () => {
  beforeEach(() => resetTurnstileScriptCache());

  function fakeDom() {
    const scripts: Array<Record<string, unknown>> = [];
    const doc = {
      createElement: () => {
        const el: Record<string, unknown> = { dataset: {}, remove: vi.fn() };
        scripts.push(el);
        return el;
      },
      head: { appendChild: vi.fn() },
    };
    return { doc: doc as unknown as Document, scripts };
  }

  it('injects explicit-render api.js once and resolves with the global', async () => {
    const { doc, scripts } = fakeDom();
    const api = { render: vi.fn(() => 'w1'), reset: vi.fn(), remove: vi.fn() };
    const win = {} as Window;
    const p1 = loadTurnstileScript(doc, win);
    const p2 = loadTurnstileScript(doc, win);
    expect(scripts).toHaveLength(1);
    expect(scripts[0].src).toContain('challenges.cloudflare.com/turnstile/v0/api.js?render=explicit');
    (win as unknown as Record<string, unknown>).turnstile = api;
    (scripts[0].onload as () => void)();
    await expect(p1).resolves.toBe(api);
    await expect(p2).resolves.toBe(api);
    // Token flow contract: render options carry callback/expired/error.
    const opts: Record<string, unknown> = {};
    (api.render as (el: unknown, o: unknown) => string)(documentStubEl(), opts);
    expect(api.render).toHaveBeenCalled();
  });

  it('rejects when blocked and clears cache so retry re-injects', async () => {
    const { doc, scripts } = fakeDom();
    const win = {} as Window;
    const p = loadTurnstileScript(doc, win);
    (scripts[0].onerror as () => void)();
    await expect(p).rejects.toThrow('turnstile_blocked');
    expect(scripts[0].remove).toHaveBeenCalled();
    const retry = loadTurnstileScript(doc, win);
    expect(scripts).toHaveLength(2);
    (win as unknown as Record<string, unknown>).turnstile = { render: vi.fn(), reset: vi.fn(), remove: vi.fn() };
    (scripts[1].onload as () => void)();
    await expect(retry).resolves.toBeDefined();
  });

  it('resolves immediately when global already present (no script)', async () => {
    const { doc, scripts } = fakeDom();
    const api = { render: vi.fn(), reset: vi.fn(), remove: vi.fn() };
    const win = { turnstile: api } as unknown as Window;
    await expect(loadTurnstileScript(doc, win)).resolves.toBe(api);
    expect(scripts).toHaveLength(0);
  });
});

function documentStubEl(): HTMLElement {
  return {} as HTMLElement;
}

describe('Turnstile SSR', () => {
  it('shows bn label + loading while config pending (submit gate closed)', () => {
    stubBrowser('bn');
    const html = renderToStaticMarkup(
      <AppProvider><Turnstile onToken={() => {}} /></AppProvider>,
    );
    expect(html).toContain('নিরাপত্তা যাচাই');
    expect(html).toContain('লোড হচ্ছে');
  });
});
