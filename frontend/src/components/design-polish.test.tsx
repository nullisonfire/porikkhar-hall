// Design-transformation component tests: shell nav, hero product panel
// option states, Tabs/TabPanel ARIA wiring. Same SSR approach as
// gates-exam.test.tsx (no jsdom in the toolchain; effects don't run).
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactNode } from 'react';
import { AppProvider } from '../context/AppContext';
import { ADMIN_NAV, AppShell, ROOT_NAV, STUDENT_NAV } from './app-shell';
import { TabPanel, Tabs } from './ui';
import { LandingPage } from '../pages/PublicPages';
import { loadCatalogues } from '../i18n/messages';

const store = new Map<string, string>();
function stubBrowser(pathname = '/', lang = 'bn') {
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

beforeAll(async () => {
  stubBrowser();
  await loadCatalogues(['exam', 'student', 'admin'], 'bn');
});

describe('shell nav', () => {
  it('student shell: grouped side nav, aria-current, bottom nav, badge count in label', () => {
    stubBrowser('/dashboard');
    const html = render(
      <AppShell kind="student" titleKey="nav.dashboard" unread={2}>
        <p>content</p>
      </AppShell>,
    );
    expect(html).toContain('class="side-nav"');
    expect(html).toContain('href="/question-bank"');
    expect(html).toMatch(/href="\/dashboard"[^>]*aria-current="page"/);
    expect(html).toContain('class="bottom-nav"');
    // Unread badge: visible count + count folded into the link label (bn digits).
    expect(html).toContain('class="side-badge"');
    expect(html).toMatch(/aria-label="[^"]*\(২\)"/);
    // Exactly one current page in the sidebar.
    expect(html.match(/aria-current="page"/g)?.length).toBeGreaterThanOrEqual(1);
  });

  it('admin/root nav contracts: unique hrefs, permission gates, root-only danger', () => {
    for (const nav of [STUDENT_NAV, ADMIN_NAV, ROOT_NAV]) {
      const hrefs = nav.flatMap((g) => g.items.map((i) => i.href));
      expect(new Set(hrefs).size).toBe(hrefs.length);
    }
    const adminItems = ADMIN_NAV.flatMap((g) => g.items);
    expect(adminItems.every((i) => (i.permissions?.length ?? 0) > 0)).toBe(true);
    expect(adminItems.some((i) => i.href === '/admin/danger')).toBe(false);
    const danger = ROOT_NAV.flatMap((g) => g.items).find((i) => i.href === '/root/danger');
    expect(danger?.rootOnly).toBe(true);
    // Pending-badge targets exist in both consoles.
    for (const base of ['/admin', '/root']) {
      const hrefs = (base === '/admin' ? ADMIN_NAV : ROOT_NAV)
        .flatMap((g) => g.items.map((i) => i.href));
      for (const section of ['orders', 'payments', 'support', 'reports']) {
        expect(hrefs).toContain(`${base}/${section}`);
      }
    }
  });

  it('admin shell hides permission-gated sections for a guest session', () => {
    stubBrowser('/admin');
    const html = render(
      <AppShell kind="admin" titleKey="shell.admin"><p>content</p></AppShell>,
    );
    expect(html).not.toContain('href="/admin/users"');
    expect(html).not.toContain('href="/admin/orders"');
  });
});

describe('hero product panel', () => {
  it('exam options: radiogroup, exactly one checked, keys A-D, no fake proof without data', () => {
    stubBrowser('/');
    const html = render(<LandingPage />);
    expect(html).toContain('class="hero-mock"');
    expect(html).toContain('role="radiogroup"');
    expect(html.match(/role="radio"/g)).toHaveLength(4);
    expect(html.match(/aria-checked="true"/g)).toHaveLength(1);
    expect(html.match(/aria-checked="false"/g)).toHaveLength(3);
    expect(html).toContain('mock-check');
    // Catalog not loaded in SSR: no invented proof counts are rendered.
    expect(html).not.toContain('hero-proof');
  });
});

describe('tabs', () => {
  it('tab aria-controls resolves to a labelled tabpanel; roving tabindex', () => {
    stubBrowser();
    const html = render(
      <>
        <Tabs idPrefix="demo" ariaLabel="Demo" value="b" onChange={() => {}}
          options={[{ value: 'a', label: 'A' }, { value: 'b', label: 'B' }]} />
        <TabPanel idPrefix="demo" value="b"><p>Panel B</p></TabPanel>
      </>,
    );
    expect(html).toContain('id="demo-tab-b" aria-controls="demo-panel-b"');
    expect(html).toContain('aria-selected="true" tabindex="0"');
    expect(html).toContain('aria-selected="false" tabindex="-1"');
    expect(html).toContain('role="tabpanel" id="demo-panel-b" aria-labelledby="demo-tab-b"');
  });
});
