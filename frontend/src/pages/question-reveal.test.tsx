// Question-bank tiles + answer reveal + mic error mapping.
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { AppProvider } from '../context/AppContext';
import { QuestionCard, voiceErrorKey } from './student-shared';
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
