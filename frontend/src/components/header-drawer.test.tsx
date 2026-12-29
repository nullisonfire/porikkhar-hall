// Homepage header/drawer regression (2026-12-29 screenshot): the public
// mobile menu must render as a full drawer with stacked links, and
// overlays must portal to <body> so the sticky header's backdrop-filter
// cannot trap position:fixed inside the header row.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactNode } from 'react';
import { AppProvider } from '../context/AppContext';
import { PublicHeader } from './shells';
import { SlideDrawer } from './ui';
import { loadCatalogues } from '../i18n/messages';

const store = new Map<string, string>();
function stubBrowser(pathname = '/', lang = 'en') {
  store.set('ph-lang', lang);
  const g = globalThis as Record<string, unknown>;
  g.localStorage = {
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => { store.set(k, v); },
    removeItem: (k: string) => { store.delete(k); },
  };
  g.sessionStorage = g.localStorage;
  g.window = {
    location: { pathname, search: '' },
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
const render = (node: ReactNode) =>
  renderToStaticMarkup(<AppProvider>{node}</AppProvider>);

const uiSource = readFileSync(new URL('./ui.tsx', import.meta.url), 'utf8');
const css = readFileSync(new URL('../styles.css', import.meta.url), 'utf8');

beforeAll(async () => {
  stubBrowser();
  await loadCatalogues(['exam', 'student', 'admin'], 'en');
  await loadCatalogues(['exam', 'student', 'admin'], 'bn');
});

describe('public header mobile menu', () => {
  it('hamburger is a labelled toggle, closed by default', () => {
    stubBrowser('/');
    const html = render(<PublicHeader unread={0} />);
    expect(html).toContain('mobile-menu-btn');
    expect(html).toMatch(/aria-expanded="false"/);
    expect(html).not.toContain('drawer-backdrop');
  });

  it('open drawer renders dialog with stacked nav links and close button', () => {
    stubBrowser('/');
    const html = render(
      <SlideDrawer open onClose={() => {}} labelKey="nav.menu" className="public-drawer">
        <div className="drawer-head"><span>brand</span></div>
        <nav className="drawer-nav" aria-label="menu">
          <a href="/catalog">Courses</a>
          <a href="/plans">Plans</a>
          <a href="/login">Login</a>
        </nav>
        <div className="drawer-foot">toggles</div>
      </SlideDrawer>,
    );
    expect(html).toContain('drawer-backdrop');
    expect(html).toMatch(/role="dialog"[^>]*aria-modal="true"/);
    expect(html).toContain('drawer-close');
    expect(html).toContain('href="/catalog"');
    expect(html).toContain('href="/login"');
    expect(html).toContain('drawer-foot');
  });

  it('overlays portal to body (header backdrop-filter cannot trap them)', () => {
    expect(uiSource).toContain('createPortal(node, document.body)');
    expect(uiSource.match(/return overlayPortal\(/g)?.length).toBe(3);
  });

  it('drawer CSS is a full-height sheet above the header', () => {
    expect(css).toContain('.drawer-backdrop { z-index: 90; }');
    expect(css).toContain('height: 100dvh');
    expect(css).toContain('.public-drawer .drawer-nav');
    expect(css).toContain('env(safe-area-inset-top');
  });

  it('header/hero alignment contract', () => {
    expect(css).toContain('.mobile-menu-btn { margin-inline-start: 4px;');
    expect(css).toContain('.header-dashboard-btn { display: inline-flex; align-items: center;');
    expect(css).toContain('.hero-proof > span { display: inline-flex; align-items: baseline;');
    expect(css).toContain('.hero-cta .btn { min-height: 48px;');
  });
});
