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
//
// Bare LaTeX: AI imports also emit commands with NO delimiters
// ("x = 3 + 2\sqrt{2}", options "3 - 2\sqrt{2}"). A known TeX command
// (or a braced script x^{2} / a_{n}) starts a bare-math span that
// expands over adjacent math tokens only (numbers, single-letter
// variables, operators, parens, further commands) and stops at prose
// words / Bangla / sentence punctuation, so surrounding text and
// plain backslashes (C:\Users, \n) stay untouched. Stored questions
// therefore render correctly without re-import.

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

// --- Bare LaTeX (no $ delimiters) ------------------------------------------
const BARE_COMMANDS = new Set([
  'sqrt', 'frac', 'dfrac', 'tfrac', 'cfrac', 'binom', 'times', 'div',
  'pm', 'mp', 'leq', 'le', 'leqslant', 'geq', 'ge', 'geqslant', 'neq',
  'ne', 'approx', 'equiv', 'sim', 'propto', 'infty', 'partial', 'nabla',
  'pi', 'theta', 'alpha', 'beta', 'gamma', 'delta', 'epsilon',
  'varepsilon', 'zeta', 'eta', 'lambda', 'mu', 'nu', 'xi', 'rho',
  'sigma', 'tau', 'phi', 'varphi', 'chi', 'psi', 'omega', 'Gamma',
  'Delta', 'Theta', 'Lambda', 'Sigma', 'Phi', 'Omega', 'sum', 'prod',
  'int', 'oint', 'lim', 'log', 'ln', 'sin', 'cos', 'tan', 'sec', 'csc',
  'cot', 'arcsin', 'arccos', 'arctan', 'sinh', 'cosh', 'tanh', 'exp',
  'min', 'max', 'gcd', 'lcm', 'text', 'textbf', 'textit', 'mathrm',
  'mathbf', 'mathit', 'mathbb', 'mathcal', 'hat', 'bar', 'vec', 'dot',
  'ddot', 'tilde', 'overline', 'underline', 'overbrace', 'underbrace',
  'cdot', 'cdots', 'ldots', 'dots', 'vdots', 'ddots', 'subset',
  'subseteq', 'supset', 'supseteq', 'in', 'notin', 'cup', 'cap',
  'emptyset', 'forall', 'exists', 'angle', 'triangle', 'perp',
  'parallel', 'degree', 'circ', 'prime', 'left', 'right', 'big',
  'Big', 'bigg', 'Bigg', 'quad', 'qquad', 'displaystyle', 'begin',
  'end', 'cases', 'matrix', 'pmatrix', 'bmatrix', 'overline', 'to',
  'rightarrow', 'leftarrow', 'Rightarrow', 'Leftarrow', 'implies',
  'iff', 'mapsto', 'le', 'ge', 'ne', 'emptyset', 'varnothing',
  'therefore', 'because', 'checkmark', 'degree', 'ang', 'measuredangle',
]);
const MATH_WORDS = new Set([
  'sin', 'cos', 'tan', 'sec', 'csc', 'cot', 'log', 'ln', 'lim', 'max',
  'min', 'gcd', 'lcm', 'exp', 'det', 'mod',
]);

/** Command name at `i` (text[i] === '\\') when it is a known TeX command. */
function bareCommandAt(text: string, i: number): string | null {
  const m = /^\\([a-zA-Z]+)/.exec(text.slice(i, i + 24));
  return m && BARE_COMMANDS.has(m[1]) ? m[1] : null;
}

/** End index of a balanced {...} group starting at `i` (text[i]==='{'), -1 if unclosed. */
function consumeGroup(text: string, i: number): number {
  let depth = 0;
  for (let j = i; j < text.length; j += 1) {
    if (text[j] === '\\') { j += 1; continue; }
    if (text[j] === '{') depth += 1;
    else if (text[j] === '}') { depth -= 1; if (depth === 0) return j + 1; }
    else if (text[j] === '\n' && depth > 1) return -1;
  }
  return -1;
}

/** End index after a command + optional [..] + consecutive {..} args. */
function consumeCommand(text: string, i: number): number {
  const m = /^\\[a-zA-Z]+/.exec(text.slice(i));
  if (!m) return i;
  let j = i + m[0].length;
  for (;;) {
    let k = j;
    while (text[k] === ' ') k += 1;
    if (text[k] === '[') {
      const close = text.indexOf(']', k);
      if (close === -1) return j;
      j = close + 1; continue;
    }
    if (text[k] === '{') {
      const end = consumeGroup(text, k);
      if (end === -1) return -1;
      j = end; continue;
    }
    return j;
  }
}

/** End index after a ^/_ script (braced group, command, or one token). */
function consumeScript(text: string, i: number): number {
  let j = i + 1;
  while (text[j] === ' ') j += 1;
  if (text[j] === '{') return consumeGroup(text, j);
  if (text[j] === '\\') return consumeCommand(text, j);
  const m = /^[A-Za-z0-9]/.exec(text.slice(j));
  return m ? j + 1 : i;
}

const isMathToken = (tok: string): boolean =>
  /^\d[\d,]*(\.\d+)?$/.test(tok) || /^[০-৯]+$/.test(tok)
  || /^[A-Za-z]$/.test(tok)
  || /^(\d+[A-Za-z]+|[A-Za-z]+\d+)$/.test(tok)
  || MATH_WORDS.has(tok);

/** Can a math expression continue with the token starting at `i`? */
function mathStartsAt(text: string, i: number): boolean {
  const ch = text[i];
  if (!ch || ch === '\n') return false;
  if (ch === '\\') return bareCommandAt(text, i) !== null;
  if ('([{'.includes(ch)) return true;
  const m = /^[A-Za-z0-9০-৯]+(\.\d+)?/.exec(text.slice(i));
  return !!m && isMathToken(m[0]);
}

/** Expand a bare-math span rightwards over adjacent math tokens. */
function expandBareRight(text: string, from: number): number {
  let j = from;
  for (;;) {
    let k = j;
    while (text[k] === ' ') k += 1;
    const ch = text[k];
    if (!ch || ch === '\n' || ch === '$') return j;
    if (ch === '\\' && bareCommandAt(text, k)) {
      const end = consumeCommand(text, k);
      if (end === -1) return j;
      j = end; continue;
    }
    if (ch === '^' || ch === '_') {
      const end = consumeScript(text, k);
      if (end <= k) return j;
      j = end; continue;
    }
    if ('=<>+-*/'.includes(ch)) {
      // Operator continues only when a math token follows it, so a
      // prose hyphen/dash after a formula is not swallowed.
      let n = k + 1;
      while (text[n] === ' ') n += 1;
      if (!mathStartsAt(text, n) && !'-+'.includes(text[n] ?? '')) return j;
      j = k + 1; continue;
    }
    if ('()[]|!'.includes(ch)) { j = k + 1; continue; }
    if (ch === '{') {
      const end = consumeGroup(text, k);
      if (end === -1) return j;
      j = end; continue;
    }
    if (ch === ',') {
      let n = k + 1;
      while (text[n] === ' ') n += 1;
      if (!mathStartsAt(text, n)) return j;
      j = k + 1; continue;
    }
    const m = /^[A-Za-z0-9০-৯]+(\.\d+)?/.exec(text.slice(k));
    if (m && isMathToken(m[0])) { j = k + m[0].length; continue; }
    return j;
  }
}

/**
 * Start index (within `buf`, the text accumulated so far) of the math
 * expression suffix immediately before a bare command — e.g. buf
 * "ধরা যাক, x = 3 + 2" -> start at "x". Prose words and Bangla stop it.
 */
function expandBareLeft(buf: string): number {
  let pos = buf.length;
  while (pos > 0 && buf[pos - 1] === ' ') pos -= 1;
  let start = pos;
  for (;;) {
    if (pos <= 0) break;
    const ch = buf[pos - 1];
    if (ch === '\n') break;
    if ('=<>+-*/()[]|^_'.includes(ch)) { pos -= 1; start = pos; continue; }
    if (ch === '}') {
      // Balanced group backwards: {..} plus a preceding command name.
      let depth = 0; let j = pos - 1; let ok = false;
      for (; j >= 0; j -= 1) {
        if (buf[j] === '}') depth += 1;
        else if (buf[j] === '{') { depth -= 1; if (depth === 0) { ok = true; break; } }
      }
      if (!ok) break;
      pos = j;
      const cmd = /\\[a-zA-Z]+$/.exec(buf.slice(0, pos));
      if (cmd) pos -= cmd[0].length;
      start = pos; continue;
    }
    const m = /[A-Za-z0-9০-৯]+(\.\d+)?$/.exec(buf.slice(0, pos));
    if (m && isMathToken(m[0])) { pos -= m[0].length; start = pos; continue; }
    if (ch === ' ') {
      // Cross a space only when a math token/operator precedes it.
      let j = pos - 1;
      while (j > 0 && buf[j - 1] === ' ') j -= 1;
      const prev = buf[j - 1] ?? '';
      const tok = /[A-Za-z0-9০-৯]+(\.\d+)?$/.exec(buf.slice(0, j));
      if ('=<>+-*/()[]|^_}'.includes(prev) || (tok && isMathToken(tok[0]))) {
        pos = j; continue;
      }
      break;
    }
    break;
  }
  // A leading binary operator with nothing before it is prose, not a
  // sign, unless it is + or - (signed option values like -2\sqrt{2}).
  while (start < buf.length && '=<>*/'.includes(buf[start])) start += 1;
  while (start < buf.length && buf[start] === ' ') start += 1;
  return start;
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

    // Bare LaTeX: known command, or braced script x^{2} / a_{n} after
    // a math base. Expand over adjacent math tokens both ways.
    const bareCmd = ch === '\\' ? bareCommandAt(text, i) : null;
    const bareScript = (ch === '^' || ch === '_') && text[i + 1] === '{'
      && /[A-Za-z0-9})\]]$/.test(buf.trimEnd());
    if (bareCmd || bareScript) {
      const initialEnd = bareCmd ? consumeCommand(text, i) : consumeScript(text, i);
      if (initialEnd > i) {
        const end = expandBareRight(text, initialEnd);
        const leftStart = expandBareLeft(buf);
        const tex = (buf.slice(leftStart) + text.slice(i, end)).trim();
        if (tex) {
          buf = buf.slice(0, leftStart);
          pushMath(tex, false, tex);
          i = end;
          continue;
        }
      }
      // Unbalanced/invalid: fall through, emit literally.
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
