// Running-exam conflict modal + history running row. Server-rendered
// (no jsdom in the toolchain, same approach as gates-exam.test.tsx);
// end/retry wiring is asserted by source scan over every start path.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactNode } from 'react';
import { AppProvider } from '../context/AppContext';
import { loadCatalogues } from '../i18n/messages';
import { ApiError } from '../lib/api';
import {
  ActiveAttemptModal, activeAttemptFromError, activeAttemptFromRecord,
  remainingLabel,
} from './active-attempt';
import type { ActiveAttemptInfo } from './active-attempt';
import { AttemptRow } from '../pages/student-shared';

const store = new Map<string, string>();
function stubBrowser(lang = 'bn') {
  store.set('ph-lang', lang);
  const g = globalThis as Record<string, unknown>;
  g.localStorage = {
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => { store.set(k, v); },
    removeItem: (k: string) => { store.delete(k); },
  };
  g.sessionStorage = g.localStorage;
  g.window = {
    location: { pathname: '/exam/setup', search: '' },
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

const INFO: ActiveAttemptInfo = {
  id: '42', examId: '7', mode: 'scheduled', source: '',
  titleEn: 'SSC Model Test 1', titleBn: 'এসএসসি মডেল টেস্ট ১',
  deadlineAt: '2026-12-30T10:00:00+06:00', remainingSeconds: 754,
  answeredCount: 3, questionCount: 25,
};

beforeAll(async () => {
  stubBrowser();
  await loadCatalogues(['exam', 'student'], 'bn');
  await loadCatalogues(['exam', 'student'], 'en');
});

describe('activeAttemptFromError', () => {
  it('parses the extended 409 payload', () => {
    const err = new ApiError('active_attempt_exists', 'error.unknown', 409,
      undefined, undefined, {
        error: {
          code: 'active_attempt_exists', attempt_id: 42,
          attempt: {
            id: 42, exam_id: 7, mode: 'scheduled',
            title_en: 'SSC Model Test 1', title_bn: 'এসএসসি মডেল টেস্ট ১',
            deadline_at: '2026-12-30T10:00:00+06:00', remaining_seconds: 754,
            answered_count: 3, question_count: 25,
          },
        },
      });
    expect(activeAttemptFromError(err)).toEqual(INFO);
  });

  it('tolerates the older payload and rejects other errors', () => {
    const old = new ApiError('active_attempt_exists', 'error.unknown', 409,
      undefined, undefined,
      { error: { attempt_id: 9, attempt: { id: 9, deadline_at: 'x' } } });
    expect(activeAttemptFromError(old)?.id).toBe('9');
    expect(activeAttemptFromError(old)?.remainingSeconds).toBeNull();
    expect(activeAttemptFromError(new ApiError('nope', 'error.unknown', 422))).toBeNull();
    expect(activeAttemptFromError(new Error('x'))).toBeNull();
  });

  it('parses a history row record', () => {
    expect(activeAttemptFromRecord({
      id: 42, exam_id: 7, mode: 'scheduled', title_en: 'SSC Model Test 1',
      title_bn: 'এসএসসি মডেল টেস্ট ১', deadline_at: INFO.deadlineAt,
      remaining_seconds: 754, answered_count: 3, question_count: 25,
    })).toEqual(INFO);
    expect(activeAttemptFromRecord({})).toBeNull();
  });
});

describe('remainingLabel', () => {
  it('formats mm:ss and h:mm:ss in en and bn digits', () => {
    expect(remainingLabel('en', 754)).toBe('12:34');
    expect(remainingLabel('en', 3725)).toBe('1:02:05');
    expect(remainingLabel('en', 0)).toBe('0:00');
    expect(remainingLabel('bn', 754)).toContain('১২');
  });
});

describe('ActiveAttemptModal', () => {
  const noop = () => undefined;
  it('bn: title, time left, answered, Resume + End (no toast text as body)', () => {
    stubBrowser('bn');
    const html = render(
      <ActiveAttemptModal info={INFO} ending={null}
        onClose={noop} onResume={noop} onEnd={noop} />,
    );
    expect(html).toContain('role="dialog"');
    expect(html).toContain('একটি পরীক্ষা চলমান আছে');
    expect(html).toContain('এসএসসি মডেল টেস্ট ১');
    expect(html).toContain('বাকি সময়');
    expect(html).toContain('১২:৩৪');
    expect(html).toContain('৩ / ২৫টি প্রশ্নের উত্তর দেওয়া হয়েছে');
    expect(html).toContain('চলমান পরীক্ষায় ফিরুন'); // Resume
    expect(html).toContain('চলমান পরীক্ষা শেষ করুন'); // End
  });

  it('en: same modal in English', () => {
    stubBrowser('en');
    const html = render(
      <ActiveAttemptModal info={INFO} ending={null}
        onClose={noop} onResume={noop} onEnd={noop} />,
    );
    expect(html).toContain('An exam is already running');
    expect(html).toContain('SSC Model Test 1');
    expect(html).toContain('Time left 12:34');
    expect(html).toContain('3 of 25 questions answered');
    expect(html).toContain('Return to the running exam');
    expect(html).toContain('End running exam');
  });

  it('history context: resume-or-end wording, no new-exam promise', () => {
    stubBrowser('bn');
    const html = render(
      <ActiveAttemptModal info={INFO} context="history" ending={null}
        onClose={noop} onResume={noop} onEnd={noop} />,
    );
    expect(html).toContain('এই পরীক্ষাটি এখনো চলমান');
    expect(html).not.toContain('নতুন পরীক্ষা শুরু করার আগে');
  });
});

describe('history running row', () => {
  it('bn: চলমান badge, title, answered/time, Resume + End actions', () => {
    stubBrowser('bn');
    const html = render(
      <AttemptRow
        attempt={{
          id: 42, mode: 'scheduled', status: 'in_progress',
          title_en: 'SSC Model Test 1', title_bn: 'এসএসসি মডেল টেস্ট ১',
          started_at: '2026-12-30T09:00:00+06:00',
          answered_count: 3, question_count: 25, remaining_seconds: 754,
        }}
        onEnd={() => undefined}
      />,
    );
    expect(html).toContain('এসএসসি মডেল টেস্ট ১');
    expect(html).toContain('চলমান'); // status badge
    expect(html).toContain('চালিয়ে যান'); // Resume
    expect(html).toContain('শেষ করুন'); // End
    expect(html).toContain('৩ / ২৫');
  });

  it('en: In progress badge + Resume/End', () => {
    stubBrowser('en');
    const html = render(
      <AttemptRow
        attempt={{
          id: 42, mode: 'adhoc', status: 'in_progress',
          title_en: 'Mathematics', title_bn: 'গণিত',
          started_at: '2026-12-30T09:00:00+06:00',
          answered_count: 1, question_count: 10, remaining_seconds: 300,
        }}
        onEnd={() => undefined}
      />,
    );
    expect(html).toContain('Mathematics');
    expect(html).toContain('In progress');
    expect(html).toContain('Resume');
    expect(html).toContain('End');
  });
});

describe('start-path wiring (source scan)', () => {
  const src = (rel: string) =>
    readFileSync(new URL(rel, import.meta.url), 'utf8');

  it('every start path routes 409 through the conflict modal', () => {
    const setup = src('../pages/ExamSetupPage.tsx');
    // configured start (incl. catalog/favourites/wrong via setup) + scheduled mini-list
    expect(setup.match(/conflict\.handle\(/g)).toHaveLength(2);
    expect(setup).not.toContain("push(t('setup.activeAttempt')");
    const learn = src('../pages/StudentLearn.tsx');
    // scheduled list + scheduled detail + wrong drill
    expect(learn.match(/conflict\.handle\(/g)).toHaveLength(3);
    expect(learn).toContain('ActiveAttemptModal'); // history End
    const result = src('../pages/ResultPage.tsx');
    expect(result.match(/conflict\.handle\(/g)).toHaveLength(1); // retry-incorrect
  });

  it('end flow uses existing submit/abandon endpoints then retries', () => {
    const modal = src('./active-attempt.tsx');
    expect(modal).toContain('/exams/attempts/${info.id}/${kind}');
    expect(modal).toContain('await retry()');
  });
});
