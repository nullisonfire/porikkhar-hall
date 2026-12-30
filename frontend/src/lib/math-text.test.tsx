// LaTeX rendering in MathText: KaTeX for $..$ / $$..$$ / \(..\) / \[..\],
// plain fallback for invalid TeX, escaped surrounding text, Bangla
// preserved, and currency amounts never mistaken for math.
import { beforeAll, describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { MathText } from '../components/ui';
import { isMathLike, loadMathRenderer, parseMathSegments } from './math-text';

beforeAll(async () => { await loadMathRenderer(); });

const html = (text: string) => renderToStaticMarkup(<MathText text={text} />);

describe('MathText KaTeX rendering', () => {
  it('renders inline frac as KaTeX, not raw TeX', () => {
    const out = html('If $x + \\frac{1}{x} = 2$, find $x^2 + \\frac{1}{x^2}$.');
    expect(out).toContain('class="katex"');
    expect(out).toContain('mfrac');
    expect(out).toContain('math-inline');
    expect(out).not.toContain('katex-error');
  });

  it('renders $$..$$ and \\[..\\] as display math', () => {
    const block = html('$$\\int_0^1 x^2 \\, dx = \\frac{1}{3}$$');
    expect(block).toContain('math-block');
    expect(block).toContain('katex-display');
    const bracket = html('Before \\[a^2 + b^2 = c^2\\] after');
    expect(bracket).toContain('math-block');
    expect(bracket).toContain('Before');
    expect(bracket).toContain('after');
  });

  it('renders \\(.. \\) inline', () => {
    const out = html('Root: \\(\\sqrt{2}\\) approx');
    expect(out).toContain('class="katex"');
    expect(out).toContain('math-inline');
  });

  it('falls back to plain raw source for invalid TeX', () => {
    const out = html('Broken $\\frac{1}{$ here');
    expect(out).not.toContain('katex-error');
    expect(out).not.toContain('class="katex"');
    expect(out).toContain('$\\frac{1}{$');
  });

  it('escapes HTML around math (XSS attempt stays text)', () => {
    const out = html('$x$ <img src=x onerror="alert(1)"><script>alert(2)</script>');
    expect(out).toContain('class="katex"');
    expect(out).toContain('&lt;img');
    expect(out).not.toContain('<img');
    expect(out).not.toContain('<script>');
  });

  it('trust:false — \\href javascript: never becomes a link', () => {
    const out = html('$\\href{javascript:alert(1)}{click}$');
    expect(out).not.toContain('href="javascript:');
    expect(out).not.toContain('<a ');
  });

  it('preserves Bangla around math', () => {
    const out = html('যদি $x + \\frac{1}{x} = 2$ হয়, তবে মান কত?');
    expect(out).toContain('যদি');
    expect(out).toContain('হয়, তবে মান কত?');
    expect(out).toContain('mfrac');
  });

  it('keeps legacy sup/sub for plain text without delimiters', () => {
    const out = html('H_2O and x^2');
    expect(out).toContain('<sub>2</sub>');
    expect(out).toContain('<sup>2</sup>');
    expect(out).not.toContain('class="katex"');
  });
});

describe('bare LaTeX without $ delimiters (AI import)', () => {
  it('renders screenshot passage: x = 3 + 2\\sqrt{2} inside Bangla', () => {
    const out = html('ধরা যাক, x = 3 + 2\\sqrt{2} । এই মানের ওপর ভিত্তি করে উত্তর দাও।');
    expect(out).toContain('class="katex"');
    expect(out).toContain('sqrt');
    expect(out).toContain('ধরা যাক,');
    expect(out).toContain('এই মানের ওপর ভিত্তি করে উত্তর দাও।');
  });

  it('renders bare option values', () => {
    for (const opt of ['3 - 2\\sqrt{2}', '2\\sqrt{2} - 3', '3 + 2\\sqrt{2}', '\\sqrt{2} + 1']) {
      const out = html(opt);
      expect(out).toContain('class="katex"');
    }
  });

  it('renders bare explanation equation with 1/x fractions', () => {
    const out = html('ব্যাখ্যা: 1/x = 1/(3 + 2\\sqrt{2}) = (3 - 2\\sqrt{2})/((3 + 2\\sqrt{2})(3 - 2\\sqrt{2})) = (3 - 2\\sqrt{2})/(9 - 8) = 3 - 2\\sqrt{2} ।');
    expect(out).toContain('class="katex"');
    expect(out).toContain('ব্যাখ্যা:');
  });

  it('renders bare frac/times/pi/leq and braced scripts', () => {
    expect(html('\\frac{1}{2}')).toContain('mfrac');
    expect(html('a \\times b \\leq \\pi')).toContain('class="katex"');
    expect(html('x^{2} + y_{1}')).toContain('class="katex"');
    expect(html('90^\\circ')).toContain('class="katex"');
  });

  it('segment expansion stops at prose words', () => {
    const segs = parseMathSegments('The value is 2\\sqrt{2} units approx');
    expect(segs.map((s) => s.type)).toEqual(['text', 'math', 'text']);
    expect(segs[0]).toMatchObject({ value: 'The value is ' });
    expect(segs[1]).toMatchObject({ tex: '2\\sqrt{2}' });
    expect(segs[2]).toMatchObject({ value: ' units approx' });
  });

  it('leaves plain backslashes and unknown commands untouched', () => {
    for (const text of ['Path C:\\Users\\test', 'line\\nbreak', 'Use \\unknowncmd here']) {
      const out = html(text);
      expect(out).not.toContain('class="katex"');
      expect(parseMathSegments(text).every((s) => s.type === 'text')).toBe(true);
    }
  });

  it('unbalanced bare command falls back to plain text', () => {
    const out = html('Broken \\sqrt{2 here');
    expect(out).not.toContain('class="katex"');
    expect(out).toContain('\\sqrt{2 here');
  });
});

describe('currency / price text is not math', () => {
  it.each([
    'Price $5 and $10 total',
    'Only $5 today',
    'Was $1,000, now $2,000 for two',
    'Costs $5 million and $6 million',
    'Pay \\$5 or \\$10',
  ])('leaves %j plain', (text) => {
    const out = html(text);
    expect(out).not.toContain('class="katex"');
    expect(parseMathSegments(text).every((s) => s.type === 'text')).toBe(true);
  });

  it('escaped \\$ renders as a literal dollar', () => {
    expect(html('Pay \\$5')).toContain('Pay $5');
  });

  it('unclosed delimiter stays literal', () => {
    const out = html('What is $x + y');
    expect(out).not.toContain('class="katex"');
    expect(out).toContain('$x + y');
  });
});

describe('parseMathSegments / isMathLike', () => {
  it('splits mixed Bangla + inline + block', () => {
    const segs = parseMathSegments('মান $x^2$ এবং $$y^2$$ শেষ');
    expect(segs.map((s) => s.type)).toEqual(['text', 'math', 'text', 'math', 'text']);
    expect(segs[1]).toMatchObject({ tex: 'x^2', display: false });
    expect(segs[3]).toMatchObject({ tex: 'y^2', display: true });
  });

  it('classifies math-like vs money/prose', () => {
    expect(isMathLike('x')).toBe(true);
    expect(isMathLike('2x + 3')).toBe(true);
    expect(isMathLike('\\alpha')).toBe(true);
    expect(isMathLike('5')).toBe(false);
    expect(isMathLike('1,000')).toBe(false);
    expect(isMathLike('5 million')).toBe(false);
    expect(isMathLike('5-10')).toBe(false);
  });
});
