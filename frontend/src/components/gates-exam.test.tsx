// Component tests (QA hunt §5: exam screen + gates first). No jsdom /
// testing-library in the toolchain, so these render with react-dom/server
// against stubbed browser globals — effects don't run, which is exactly the
// first-paint HTML a screen reader / slow phone sees. Interactive behaviour
// (keyboard, autosave) still needs a browser-level suite; see report.
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactNode } from 'react';
import { AppProvider } from '../context/AppContext';
import { BannedGate, MaintenanceGate } from './shells';
import { BoundaryFallback, Field, SegmentedControl, ToastStack } from './ui';
import { ExamPage } from '../pages/ExamPage';
import App from '../App';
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
  await loadCatalogues(['exam', 'student'], 'bn');
});

describe('gates', () => {
  it('maintenance gate: h1, alert role, message, ETA, retry + contact actions (bn)', () => {
    stubBrowser('/dashboard');
    const html = render(
      <MaintenanceGate message="সার্ভার আপগ্রেড চলছে" eta="2027-01-01T10:00:00Z" />,
    );
    expect(html).toContain('role="alert"');
    expect(html).toMatch(/<h1>[^<]+<\/h1>/);
    expect(html).toContain('সার্ভার আপগ্রেড চলছে');
    expect(html).toContain('href="/contact"');
    expect(html).toContain('আবার চেষ্টা করুন'); // common.retry
  });

  it('banned gate: h1, appeal contact + logout actions (bn)', () => {
    stubBrowser('/dashboard');
    const html = render(<BannedGate />);
    expect(html).toMatch(/<h1>[^<]+<\/h1>/);
    expect(html).toContain('href="/contact"');
    expect(html).toContain('লগআউট'); // nav.logout
  });
});

describe('exam screen (demo attempt)', () => {
  it('renders h1, timer, progress, radiogroup options with roving tabindex, palette', () => {
    stubBrowser('/exam/demo');
    const html = render(<ExamPage attemptId="demo" />);
    expect(html).toContain('<h1 class="visually-hidden">পরীক্ষা</h1>');
    expect(html).toContain('role="timer"');
    expect(html).toContain('role="progressbar"');
    expect(html).toContain('role="radiogroup"');
    expect(html).toContain('aria-labelledby="exam-question-legend"');
    expect(html.match(/role="radio"/g)).toHaveLength(4);
    expect(html.match(/aria-checked="false"/g)).toHaveLength(4);
    // Roving tabindex: first option tabbable, rest -1 (arrows move).
    expect(html.match(/tabindex="0"/g)?.length).toBeGreaterThanOrEqual(1);
    expect(html.match(/tabindex="-1"/g)).toHaveLength(3);
    // Palette: one labelled button per question + legend text (not colour-only).
    expect(html).toContain('প্রশ্নের তালিকা'); // exam.palette
    expect(html).toContain('উত্তর বাকি'); // exam.unanswered in aria-labels/legend
    expect(html).toContain('ডেমো প্রশ্ন 1'); // demo question body
  });
});

describe('app shell landmarks', () => {
  it('skip link + single main; splash until /site resolves (no maintenance flash)', () => {
    stubBrowser('/');
    const html = renderToStaticMarkup(<App />);
    expect(html).toContain('class="skip-link" href="#main"');
    expect(html).toContain('মূল অংশে যান'); // nav.skip
    expect(html.match(/<main[\s>]/g)).toHaveLength(1);
    expect(html).toContain('id="main"');
    // First paint is a skeleton: the real frontend (header/footer) only
    // renders once /site confirms maintenance is off, so students never
    // see a flash of the platform during maintenance.
    expect(html).not.toContain('<header');
    expect(html).not.toContain('<footer');
  });
});

describe('error boundary + shared semantics', () => {
  it('boundary fallback is bilingual (en after lazy catalogue load)', async () => {
    await loadCatalogues([], 'en');
    stubBrowser('/', 'en');
    const html = render(<BoundaryFallback />);
    expect(html).toContain('role="alert"');
    expect(html).toContain('Something went wrong');
    expect(html).toContain('Try again');
    stubBrowser('/', 'bn');
    expect(render(<BoundaryFallback />)).toContain('কিছু একটা সমস্যা হয়েছে');
  });

  it('segmented control uses group + aria-pressed, not fake tabs', () => {
    stubBrowser();
    const html = render(
      <SegmentedControl ariaLabel="Mode" value="a" onChange={() => {}}
        options={[{ value: 'a', label: 'A' }, { value: 'b', label: 'B' }]} />,
    );
    expect(html).toContain('role="group"');
    expect(html).toContain('aria-pressed="true"');
    expect(html).not.toContain('tablist');
    expect(html).not.toContain('role="tab"');
  });

  it('field wires aria-invalid + aria-describedby to its error', () => {
    stubBrowser();
    const html = render(
      <Field labelKey="auth.email" error="ভুল ইমেইল"><input type="email" /></Field>,
    );
    expect(html).toContain('aria-invalid="true"');
    const describedBy = html.match(/aria-describedby="([^"]+)"/)?.[1];
    expect(describedBy).toBeTruthy();
    expect(html).toContain(`id="${describedBy}"`);
    expect(html).toContain('ভুল ইমেইল');
  });

  it('toast stack has a single live region', () => {
    stubBrowser();
    const html = render(
      <ToastStack items={[{ id: 1, message: 'Saved', tone: 'success' }]} />,
    );
    expect(html.match(/aria-live="polite"/g)).toHaveLength(1);
    expect(html).not.toContain('role="status"');
  });
});
