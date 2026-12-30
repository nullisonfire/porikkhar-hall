// Question-bank tiles + answer reveal + mic error mapping.
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { AppProvider } from '../context/AppContext';
import { GroupedQuestionCards, QuestionCard, voiceErrorKey } from './student-shared';
import { loadCatalogues } from '../i18n/messages';

const q = {
  id: 1, type: 'single_choice', difficulty: 'easy', marks: 1,
  body_en: 'Capital?', body_bn: 'রাজধানী?',
  explanation_en: 'Dhaka.', explanation_bn: 'ঢাকা।',
  correct_option_ids: [11],
  options: [
    { id: 11, body_en: 'Dhaka', body_bn: 'ঢাকা' },
    { id: 12, body_en: 'Khulna', body_bn: 'খুলনা' },
  ],
};

beforeAll(async () => {
  const g = globalThis as Record<string, unknown>;
  const store = new Map([['ph-lang', 'en']]);
  g.localStorage = {
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => { store.set(k, v); },
    removeItem: (k: string) => { store.delete(k); },
  };
  g.sessionStorage = g.localStorage;
  g.window = {
    location: { pathname: '/question-bank', search: '' },
    matchMedia: () => ({ matches: false, addEventListener() {}, removeEventListener() {} }),
    addEventListener() {}, removeEventListener() {},
    history: { pushState() {} }, scrollTo() {},
    setTimeout, clearTimeout, setInterval, clearInterval,
  };
  Object.defineProperty(globalThis, 'navigator', {
    value: { onLine: true, hardwareConcurrency: 8 }, configurable: true,
  });
  g.document = { documentElement: { dataset: {}, lang: 'en' }, title: '' };
  await loadCatalogues(['exam', 'student'], 'en');
});

describe('QuestionCard option tiles', () => {
  it('renders exam-style tiles, answer hidden until reveal', () => {
    const hidden = renderToStaticMarkup(
      <AppProvider><QuestionCard q={q} /></AppProvider>);
    expect(hidden).toContain('class="option"');
    expect(hidden).toContain('>A</span>');
    expect(hidden).toContain('>B</span>');
    expect(hidden).not.toContain('practice-correct');
    expect(hidden).not.toContain('Dhaka.');
    const shown = renderToStaticMarkup(
      <AppProvider><QuestionCard q={q} reveal /></AppProvider>);
    expect(shown).toContain('option practice-correct');
    expect(shown).toContain('Dhaka.');
  });
});

describe('voiceErrorKey', () => {
  it('maps mic failures accurately', () => {
    const err = (name: string) => Object.assign(new Error(name), { name });
    expect(voiceErrorKey(err('MicBlockedError'))).toBe('support.voiceBlocked');
    expect(voiceErrorKey(err('NotAllowedError'))).toBe('support.voiceDenied');
    expect(voiceErrorKey(err('NotFoundError'))).toBe('support.voiceNoDevice');
    expect(voiceErrorKey(err('NotReadableError'))).toBe('support.voiceBusy');
    expect(voiceErrorKey(err('SecurityError'))).toBe('support.voiceInsecure');
  });
});

const passageParent = {
  id: 10, type: 'passage', difficulty: 'medium', marks: 0,
  body_en: 'Read and answer.', body_bn: 'পড়ে উত্তর দিন।',
  passage_title_en: 'The river', passage_title_bn: 'নদী',
  passage_en: 'The river rose by 3 metres.', passage_bn: 'নদীর পানি বেড়েছিল।',
  child_count: 2, total_marks: 3,
  children: [
    {
      id: 11, parent_id: 10, type: 'single_choice', marks: 1,
      body_en: 'By how much?', body_bn: 'কতটুকু?',
      explanation_en: 'Three metres.', explanation_bn: '৩ মিটার।',
      correct_option_ids: [111],
      options: [
        { id: 111, body_en: '3 metres', body_bn: '৩ মিটার' },
        { id: 112, body_en: '2 metres', body_bn: '২ মিটার' },
      ],
    },
    {
      id: 12, parent_id: 10, type: 'numeric', marks: 2,
      body_en: 'For how many days?', body_bn: 'কত দিন?',
      correct_numeric_answer: 2, numeric_tolerance: 0, numeric_unit: 'days',
      options: [],
    },
  ],
};

describe('passage QuestionCard', () => {
  it('renders stimulus once with nested children, answers gated by reveal', () => {
    const hidden = renderToStaticMarkup(
      <AppProvider><QuestionCard q={passageParent} /></AppProvider>);
    expect(hidden).toContain('The river rose by 3 metres.');
    expect(hidden).toContain('Read and answer.');
    expect(hidden).toContain('By how much?');
    expect(hidden).toContain('For how many days?');
    expect(hidden).toContain('Sub-question 1');
    expect(hidden).toContain('Sub-question 2');
    expect(hidden).not.toContain('practice-correct');
    expect(hidden).not.toContain('Correct answer: 2 days');
    const shown = renderToStaticMarkup(
      <AppProvider><QuestionCard q={passageParent} reveal /></AppProvider>);
    expect(shown).toContain('option practice-correct');
    expect(shown).toContain('Correct answer: 2 days');
    expect(shown).toContain('Three metres.');
  });

  it('grouped flat children share one stimulus card', () => {
    const flat = passageParent.children.map((c) => ({
      ...c,
      passage: {
        parent_id: 10, title_en: 'The river', title_bn: 'নদী',
        passage_en: 'The river rose by 3 metres.',
        passage_bn: 'নদীর পানি বেড়েছিল।',
        body_en: 'Read and answer.', body_bn: 'পড়ে উত্তর দিন।',
      },
    }));
    const html = renderToStaticMarkup(
      <AppProvider><GroupedQuestionCards items={flat} reveal numbered /></AppProvider>);
    expect(html.split('The river rose by 3 metres.')).toHaveLength(2);
    expect(html).toContain('By how much?');
    expect(html).toContain('Correct answer: 2 days');
  });
});
