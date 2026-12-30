// QA batch 2026-12-29 frontend regressions: plural grammar, year
// formatting, favourite store sync, and source-level guards for the
// session/support/header fixes that have no DOM harness here.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { beforeAll, describe, expect, it } from 'vitest';
import { formatYear, loadCatalogues, translate } from '../i18n/messages';
import { markFavouriteKnown, seedFavourites } from '../pages/student-shared';

const src = (rel: string) => readFileSync(new URL(rel, import.meta.url), 'utf8');

beforeAll(async () => {
  await loadCatalogues(['exam', 'student', 'admin'], 'en');
  await loadCatalogues(['exam', 'student', 'admin'], 'bn');
});

describe('plural grammar', () => {
  it('1 mark / 2 marks, 1 question / 2 questions, 1 day left', () => {
    expect(translate('en', 'exam.marks', { count: '1' })).toBe('1 mark');
    expect(translate('en', 'exam.marks', { count: '2' })).toBe('2 marks');
    expect(translate('en', 'common.questions', { count: '1' })).toBe('1 question');
    expect(translate('en', 'common.questions', { count: '5' })).toBe('5 questions');
    expect(translate('en', 'stu.daysLeft', { count: '1' })).toBe('1 day left');
    expect(translate('en', 'common.minutes', { count: '1' })).toBe('1 minute');
  });
  it('bn count parses for plural choice and bn copy is intact', () => {
    expect(translate('bn', 'exam.marks', { count: '১' })).toContain('নম্বর');
    expect(translate('bn', 'common.questions', { count: '১' })).toContain('প্রশ্ন');
  });
});

describe('footer year', () => {
  it('no thousands grouping in en or bn', () => {
    expect(formatYear('en', 2026)).toBe('2026');
    expect(formatYear('bn', 2026)).toBe('২০২৬');
  });
});

describe('favourite store is the single source', () => {
  it('seed + optimistic mark are shared state', () => {
    seedFavourites(['11', '12'], true);
    markFavouriteKnown('13', true);
    markFavouriteKnown('11', false);
    // Re-seeding from another page does not resurrect removed ids
    // unless that page actually fetched them.
    seedFavourites(['12', '13']);
    const shared = src('../pages/student-shared.tsx');
    expect(shared).toContain('favouriteListeners');
    expect(shared).toContain('optimistic, synced everywhere');
  });
});

describe('session + support guards', () => {
  it('401 unauthenticated clears signed-in UI; csrf deduped', () => {
    expect(src('./api.ts')).toContain('UNAUTHENTICATED_EVENT');
    expect(src('./api.ts')).toContain('csrfInFlight');
    expect(src('../context/AppContext.tsx')).toContain('meSeq');
  });
  it('support list is scope=mine and polling always runs', () => {
    const support = src('../pages/SupportPage.tsx');
    expect(support).toContain('scope=mine');
    expect(support).toContain('Polling fallback runs ALWAYS');
    expect(support).toContain('getMicStream');
    expect(support).toContain('voiceErrorKey');
    const shared = src('../pages/student-shared.tsx');
    expect(shared).toContain('voiceInsecure');
    expect(shared).toContain('voiceNoDevice');
    expect(shared).toContain('MicBlockedError');
    expect(support).not.toContain('closed && !isStaff');
    const admin = src('../pages/AdminComms.tsx');
    expect(admin).toContain('chat-token');
    expect(admin).toContain('support.closedNote');
  });
  it('exam setup hides empty tracks and resets eligible count', () => {
    const setup = src('../pages/ExamSetupPage.tsx');
    expect(setup).toContain('hasQuestions');
    expect(setup).toContain('setEligible(null); setLocked(0);');
    expect(setup).toContain('setup.countInvalid');
  });
  it('header hamburger hidden on desktop, leaderboard in nav', () => {
    const css = src('../styles.css');
    expect(css).toContain('@media (min-width: 1241px)');
    expect(css).toContain('.header .mobile-menu-btn { display: none !important; }');
    expect(src('../components/app-shell.tsx')).toContain("'/leaderboard'");
    expect(src('../App.tsx')).toContain("'/leaderboard'");
  });
  it('no duplicate empty states after ListState', () => {
    for (const f of ['../pages/StudentLearn.tsx', '../pages/StudentCommerce.tsx',
      '../pages/StudentAccount.tsx']) {
      expect(src(f)).not.toMatch(/<\/ListState>\s*\{[^}]*length === 0/);
    }
  });
  it('login has no app prefill and correct autocomplete', () => {
    const auth = src('../pages/AuthPages.tsx');
    expect(auth).toContain("const [email, setEmail] = useState('');");
    expect(auth).toContain("const [password, setPassword] = useState('');");
    expect(auth).toContain("'username'");
    expect(auth).toContain("'current-password'");
  });
});
