// Results/bank option tiles: exam-style .option tiles with correct
// green + check, user wrong red + x, unanswered, true/false, numeric
// your-vs-correct, bn keys/labels, MathText in options.
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactNode } from 'react';
import { AppProvider } from '../context/AppContext';
import { loadCatalogues } from '../i18n/messages';
import { NumericAnswerTiles, OptionTiles } from './option-tiles';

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
    location: { pathname: '/results/1', search: '' },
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
  stubBrowser('bn');
  await loadCatalogues(['exam', 'student'], 'bn');
  await loadCatalogues(['exam', 'student'], 'en');
});

const opts = [
  { id: '1', text: 'ঢাকা' }, { id: '2', text: 'খুলনা' },
  { id: '3', text: '$x^2$' }, { id: '4', text: 'রাজশাহী' },
];

describe('OptionTiles (results review)', () => {
  it('wrong pick red + x, correct green + check, bn keys/labels', () => {
    stubBrowser('bn');
    const html = render(
      <OptionTiles options={opts} selectedIds={['2']} correctIds={['1']} />);
    expect(html).toContain('option practice-wrong');
    expect(html).toContain('option practice-correct');
    expect(html).toContain('>ক<');
    expect(html).toContain('আপনার উত্তর');
    expect(html).toContain('সঠিক উত্তর');
    expect(html.match(/class="option[ "]/g)).toHaveLength(4);
  });

  it('correct pick: green only, no wrong tile', () => {
    stubBrowser('en');
    const html = render(
      <OptionTiles options={opts} selectedIds={['1']} correctIds={['1']} />);
    expect(html).toContain('option practice-correct');
    expect(html).not.toContain('practice-wrong');
    expect(html).toContain('>A<');
    expect(html).toContain('Your answer');
  });

  it('unanswered: correct highlighted, no your-answer label', () => {
    stubBrowser('en');
    const html = render(
      <OptionTiles options={opts} selectedIds={[]} correctIds={['3']} />);
    expect(html).toContain('option practice-correct');
    expect(html).not.toContain('practice-wrong');
    expect(html).not.toContain('Your answer');
  });

  it('multiple choice: two correct, one wrong pick', () => {
    stubBrowser('en');
    const html = render(
      <OptionTiles options={opts} selectedIds={['1', '4']} correctIds={['1', '3']} />);
    expect(html.match(/practice-correct/g)).toHaveLength(2);
    expect(html.match(/practice-wrong/g)).toHaveLength(1);
  });

  it('true/false tiles', () => {
    stubBrowser('bn');
    const html = render(
      <OptionTiles options={[{ id: 't', text: 'সত্য' }, { id: 'f', text: 'মিথ্যা' }]}
        selectedIds={['f']} correctIds={['t']} />);
    expect(html.match(/class="option[ "]/g)).toHaveLength(2);
    expect(html).toContain('practice-correct');
    expect(html).toContain('practice-wrong');
  });

  it('pre-reveal: no correctness styling leaks', () => {
    stubBrowser('en');
    const html = render(
      <OptionTiles options={opts} selectedIds={['2']} correctIds={['1']}
        reveal={false} />);
    expect(html).not.toContain('practice-correct');
    expect(html).not.toContain('practice-wrong');
  });
});

describe('NumericAnswerTiles', () => {
  it('wrong: red your tile + green correct tile with unit/tolerance', () => {
    stubBrowser('en');
    const html = render(
      <NumericAnswerTiles yourValue="25" correctValue="30" unit="cm"
        tolerance="0.5" isCorrect={false} />);
    expect(html).toContain('option practice-wrong');
    expect(html).toContain('option practice-correct');
    expect(html).toContain('Your answer: 25');
    expect(html).toContain('Correct answer: 30 cm');
    expect(html).toContain('±0.5');
  });

  it('right: single green tile, no correct tile duplicate', () => {
    stubBrowser('bn');
    const html = render(
      <NumericAnswerTiles yourValue="30" correctValue="30" unit="cm"
        isCorrect />);
    expect(html.match(/practice-correct/g)).toHaveLength(1);
    expect(html).toContain('আপনার উত্তর: 30');
  });

  it('skipped: neutral no-answer tile + correct tile', () => {
    stubBrowser('bn');
    const html = render(
      <NumericAnswerTiles yourValue="" correctValue="30" isCorrect={null} />);
    expect(html).toContain('উত্তর দেননি');
    expect(html).toContain('practice-correct');
    expect(html).not.toContain('practice-wrong');
  });
});
