// LaTeX/math segment parsing + lazy KaTeX loading for MathText.
//
// AI/imported questions arrive with raw TeX: "$x + \frac{1}{x} = 2$",
// "$$...$$" display math, occasionally "\(..\)" / "\[..\]". This module
// splits text into plain-text and math segments; the component renders
// text as React text nodes (always escaped) and math via KaTeX with
// trust:false. KaTeX (~76 kB gzip) is dynamic-imported only when a
// math segment is actually on screen, so the initial bundle and
// math-free pages stay light on low-end phones; until it loads (and
// if it fails) the raw source shows as plain text, never blank.
//
// Currency safety: a lone "$5" or "$5 and $10" must stay plain text.
// Inline $..$ is math only with a closing $ on the same line, no
// leading/trailing space inside, and math-like content (a TeX command,
// an operator, or a letter-bearing token). "\$" is a literal dollar.

export type MathSegment =
  | { type: 'text'; value: string }
  | { type: 'math'; tex: string; display: boolean; raw: string };

export type MathRenderer = (tex: string, display: boolean) => string | null;

/** Math-like enough to treat $..$ as TeX rather than money/prose. */
export function isMathLike(tex: string): boolean {
  const s = tex.trim();
  if (!s) return false;
  // TeX command (\frac, \sqrt, \alpha, \text{..}) — unambiguous.
  if (/\\[a-zA-Z]/.test(s)) return true;
  // Pure number / amount ("5", "1,000", "5.50") is currency, not math.
  if (/^[\d][\d,]*(\.\d+)?$/.test(s)) return false;
  // Operators / grouping / relations.
  if (/[=<>+\-*/^_{}()[\]|]/.test(s)) {
    // ...but a hyphenated amount range or date-like token is prose.
    if (/^[\d][\d,.\s-]*$/.test(s)) return false;
    return true;
  }
  // Weak punctuation only counts without spaces: $x,y$ / $x'$ are math,
  // "$5,000 total, $6,000" (spaces, prose words) is not.
  if (!/\s/.test(s) && /[,:;!']/.test(s) && /[A-Za-z]/.test(s)) return true;
  // Single variable or digit+variable token: x, y, x2, 2x, ab.
  if (/^[A-Za-z]$/.test(s)) return true;
  if (/^(\d+[A-Za-z]+|[A-Za-z]+\d+)$/.test(s)) return true;
  // Anything with spaces and no math symbols is prose ("5 million").
  return false;
}

const isEscaped = (text: string, i: number): boolean => {
  let backslashes = 0;
  for (let j = i - 1; j >= 0 && text[j] === '\\'; j -= 1) backslashes += 1;
  return backslashes % 2 === 1;
};

/** Index of the closing delimiter at/after `from`, skipping escaped
 *  dollars; -1 when unclosed (or, for inline $, a newline intervenes). */
function findClosing(
  text: string, from: number, closer: string, sameLine: boolean,
): number {
  for (let i = from; i <= text.length - closer.length; i += 1) {
    if (sameLine && text[i] === '\n') return -1;
    if (text.startsWith(closer, i) && !isEscaped(text, i)) return i;
  }
  return -1;
}

/**
 * Split `text` into text/math segments. `\$` becomes a literal `$` in
 * the surrounding text. Unclosed or non-math-like delimiters stay in
 * the text verbatim, so nothing is ever swallowed.
 */
export function parseMathSegments(text: string): MathSegment[] {
  const segments: MathSegment[] = [];
  let buf = '';
  const flush = () => {
    if (buf) segments.push({ type: 'text', value: buf });
    buf = '';
  };
  const pushMath = (tex: string, display: boolean, raw: string) => {
    flush();
    segments.push({ type: 'math', tex: tex.trim(), display, raw });
  };

  let i = 0;
  while (i < text.length) {
    const ch = text[i];
    if (ch === '\\' && text[i + 1] === '$') { buf += '$'; i += 2; continue; }

    if (ch === '\\' && (text[i + 1] === '(' || text[i + 1] === '[')) {
      const display = text[i + 1] === '[';
      const closer = display ? '\\]' : '\\)';
      const end = findClosing(text, i + 2, closer, false);
      const tex = end === -1 ? '' : text.slice(i + 2, end);
      if (end !== -1 && tex.trim()) {
        pushMath(tex, display, text.slice(i, end + 2));
        i = end + 2;
        continue;
      }
      buf += ch; i += 1; continue;
    }

    if (ch === '$' && text[i + 1] === '$') {
      const end = findClosing(text, i + 2, '$$', false);
      const tex = end === -1 ? '' : text.slice(i + 2, end);
      if (end !== -1 && isMathLike(tex)) {
        pushMath(tex, true, text.slice(i, end + 2));
        i = end + 2;
        continue;
      }
      // Not display math: emit one literal $ and rescan (the second $
      // may still open an inline span, e.g. "$$x$ and $y").
      buf += '$'; i += 1; continue;
    }

    if (ch === '$') {
      const end = findClosing(text, i + 1, '$', true);
      const tex = end === -1 ? '' : text.slice(i + 1, end);
      if (end !== -1 && tex && !/^\s|\s$/.test(tex) && isMathLike(tex)) {
        pushMath(tex, false, text.slice(i, end + 1));
        i = end + 1;
        continue;
      }
      buf += '$'; i += 1; continue;
    }

    buf += ch; i += 1;
  }
  flush();
  return segments;
}

export const hasMath = (text: string): boolean =>
  parseMathSegments(text).some((s) => s.type === 'math');

/**
 * Render one TeX span to KaTeX HTML, or null to fall back to the raw
 * source as plain text. trust:false blocks \href/\htmlClass etc.;
 * throwOnError:false makes KaTeX emit a .katex-error node for bad
 * TeX, which we detect and replace with the plain fallback instead
 * of showing red error markup to students.
 */
export function renderTex(
  renderToString: (tex: string, options: Record<string, unknown>) => string,
  tex: string,
  display: boolean,
): string | null {
  try {
    const html = renderToString(tex, {
      displayMode: display,
      trust: false,
      throwOnError: false,
      strict: false,
      output: 'htmlAndMathml',
    });
    return html.includes('katex-error') ? null : html;
  } catch {
    return null;
  }
}

// --- Lazy KaTeX -------------------------------------------------------------
let loaded: MathRenderer | null = null;
let loading: Promise<MathRenderer> | null = null;

/** Renderer once KaTeX has loaded (synchronous re-renders), else null. */
export const getLoadedMathRenderer = (): MathRenderer | null => loaded;

/** Load KaTeX JS + bundled CSS/fonts (Vite chunks/assets) once. */
export function loadMathRenderer(): Promise<MathRenderer> {
  if (loaded) return Promise.resolve(loaded);
  loading ??= (async () => {
    const [{ default: katex }] = await Promise.all([
      import('katex'),
      import('katex/dist/katex.min.css'),
    ]);
    loaded = (tex, display) => renderTex(
      (t, o) => katex.renderToString(t, o), tex, display);
    return loaded;
  })();
  return loading;
}
