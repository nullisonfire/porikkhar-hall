// Root appearance: platform fonts + snowfall (pure helpers + DOM apply).
// Backend contract (GET /site): fonts:{bn,en:{family,url,format,
// is_default}}, appearance:{snowfall_enabled,snowfall_density}.
// Active fonts apply platform-wide via @font-face (font-display:swap)
// and the --font-bn / --font-en CSS variables; bundled defaults are
// Hind Siliguri (bn) and Inter (en) from styles.css.
//
// Script ownership (the "Bangla font does not apply" bug): the stack in
// styles.css is English-first, and a custom @font-face WITHOUT
// unicode-range claims every codepoint. So an active custom English
// font that happens to contain Bengali glyphs (most Bangla-capable
// fonts do) rendered all Bangla text itself and the active Bangla font
// was never consulted — English changes showed, Bangla changes did
// not. Each custom face therefore declares the unicode-range of its
// script, exactly like the bundled Inter/Hind Siliguri faces: the en
// face can never claim Bengali, the bn face owns Bengali + danda +
// joiners, and styles.css additionally puts --font-bn first when the
// UI locale is bn.
import { str } from './adapters';
import type { Rec } from './adapters';

export interface PlatformFontInfo {
  family: string;
  url: string | null;
  format: string | null;
  isDefault: boolean;
}
export interface AppearanceState {
  snowfallEnabled: boolean;
  snowfallDensity: 'light' | 'medium';
  fonts: { bn: PlatformFontInfo; en: PlatformFontInfo };
}

export const DEFAULT_FONTS: AppearanceState['fonts'] = {
  bn: { family: 'Hind Siliguri', url: null, format: null, isDefault: true },
  en: { family: 'Inter', url: null, format: null, isDefault: true },
};

export const emptyAppearance = (): AppearanceState => ({
  snowfallEnabled: false,
  snowfallDensity: 'light',
  fonts: DEFAULT_FONTS,
});

const asRec = (v: unknown): Rec =>
  (v && typeof v === 'object' && !Array.isArray(v) ? v as Rec : {});

/** CSS family names we will ever emit: generated PHF-* or the defaults. */
export const safeFamily = (v: unknown): string | null => {
  const s = str(v).trim();
  return /^[A-Za-z0-9][A-Za-z0-9 -]{0,63}$/.test(s) ? s : null;
};

/** Font file URL: same-site path or https only (never data:/javascript:). */
export const safeFontUrl = (v: unknown): string | null => {
  const s = str(v).trim();
  if (!s || /[\s"'()\\]/.test(s)) return null;
  if (s.startsWith('/') && !s.startsWith('//')) return s;
  if (/^https:\/\//i.test(s)) return s;
  return null;
};

/**
 * Legacy ANSI Bangla fonts (e.g. "kalpurush ANSI") map glyphs onto
 * Latin codepoints, so they can never render Unicode Bangla text —
 * activating one in the bn slot silently falls back / shows wrong
 * glyphs. Name heuristic for the root console warning (the backend
 * also checks the cmap Bengali block at upload). Warning only, never
 * a block, and only ever shown for the Bangla column.
 */
export const looksLegacyAnsiFont = (name: unknown): boolean =>
  /ansi(\b|$)/i.test(str(name).trim());

const FORMAT_HINT: Record<string, string> = {
  woff2: 'woff2', woff: 'woff', ttf: 'truetype', otf: 'opentype',
};

function parseFont(raw: unknown, fallback: PlatformFontInfo): PlatformFontInfo {
  const r = asRec(raw);
  const family = safeFamily(r.family);
  if (!family) return fallback;
  const url = safeFontUrl(r.url);
  const isDefault = r.is_default === true || !url;
  return {
    family: isDefault ? fallback.family : family,
    url: isDefault ? null : url,
    format: FORMAT_HINT[str(r.format)] ? str(r.format) : null,
    isDefault,
  };
}

export function parseAppearance(raw: unknown): AppearanceState {
  const root = asRec(raw);
  const inner = asRec(root.data);
  const bag = root.appearance || root.fonts ? root : inner;
  const appearance = asRec(bag.appearance);
  const fonts = asRec(bag.fonts);
  return {
    snowfallEnabled: appearance.snowfall_enabled === true
      || appearance.snowfall_enabled === 1,
    snowfallDensity: appearance.snowfall_density === 'medium' ? 'medium' : 'light',
    fonts: {
      bn: parseFont(fonts.bn, DEFAULT_FONTS.bn),
      en: parseFont(fonts.en, DEFAULT_FONTS.en),
    },
  };
}

/**
 * unicode-range each language's custom face may claim. bn: Bengali
 * block (incl. Bengali digits), danda, ZWJ/ZWNJ (conjunct shaping must
 * stay in the Bengali face) and the dotted circle. en: Latin + Latin
 * Extended + Greek + punctuation/symbols/arrows/math — deliberately
 * excluding the Bengali block, danda and joiners so an English font
 * with Bengali coverage can never shadow the Bangla font.
 */
export const FONT_UNICODE_RANGES: Record<'bn' | 'en', string> = {
  bn: 'U+0951-0952, U+0964-0965, U+0980-09FF, U+200C-200D, U+25CC',
  en: 'U+0000-00FF, U+0100-024F, U+0370-03FF, U+1E00-1EFF, '
    + 'U+2000-200B, U+200E-206F, U+2070-209F, U+20A0-20BF, '
    + 'U+2100-214F, U+2190-21FF, U+2200-22FF, U+FB00-FB06, '
    + 'U+FEFF, U+FFFD',
};

/** @font-face CSS for the active custom fonts ('' when both default). */
export function fontFaceCss(fonts: AppearanceState['fonts']): string {
  const rules: string[] = [];
  for (const lang of ['bn', 'en'] as const) {
    const font = fonts[lang];
    if (font.isDefault || !font.url) continue;
    const hint = font.format ? ` format("${FORMAT_HINT[font.format]}")` : '';
    rules.push(
      `@font-face{font-family:"${font.family}";font-style:normal;`
      + `font-weight:100 900;font-display:swap;`
      + `unicode-range:${FONT_UNICODE_RANGES[lang]};`
      + `src:url("${font.url}")${hint};}`,
    );
  }
  return rules.join('\n');
}

/**
 * Apply active fonts to the document: one managed <style> for
 * @font-face plus --font-bn/--font-en variables (styles.css composes
 * --font from them, defaults first in the fallback chain so a failed
 * font load never breaks layout).
 */
export function applyPlatformFonts(
  fonts: AppearanceState['fonts'],
  doc: Document = document,
): void {
  const css = fontFaceCss(fonts);
  let style = doc.getElementById('ph-platform-fonts') as HTMLStyleElement | null;
  if (css) {
    if (!style) {
      style = doc.createElement('style');
      style.id = 'ph-platform-fonts';
      doc.head.appendChild(style);
    }
    if (style.textContent !== css) style.textContent = css;
  } else if (style) {
    style.remove();
  }
  const root = doc.documentElement;
  const setVar = (name: string, font: PlatformFontInfo, fallback: string) => {
    if (font.isDefault) root.style.removeProperty(name);
    else root.style.setProperty(name, `"${font.family}", "${fallback}"`);
  };
  setVar('--font-bn', fonts.bn, DEFAULT_FONTS.bn.family);
  setVar('--font-en', fonts.en, DEFAULT_FONTS.en.family);
  // Fetch the faces now (with in-range sample text, which unicode-range
  // matching requires) so activation swaps in immediately instead of
  // waiting for the first Bangla/Latin glyphs to render somewhere.
  try {
    const samples = { bn: 'অআকখ১২৩', en: 'AaBb0123' } as const;
    for (const lang of ['bn', 'en'] as const) {
      const font = fonts[lang];
      if (!font.isDefault && font.url) {
        void doc.fonts?.load(`16px "${font.family}"`, samples[lang]);
      }
    }
  } catch { /* Font Loading API unavailable: font-display:swap covers it */ }
}

/**
 * Snowflake count: light on low-end phones. Capped by viewport area and
 * density; zero when reduced motion / save-data / tiny screens.
 */
export function snowfallFlakeCount(args: {
  width: number; height: number;
  density: 'light' | 'medium';
  reducedMotion?: boolean; saveData?: boolean; deviceMemory?: number;
}): number {
  if (args.reducedMotion || args.saveData) return 0;
  if (args.width < 240 || args.height < 240) return 0;
  const area = args.width * args.height;
  const base = args.density === 'medium' ? area / 16000 : area / 30000;
  let cap = args.density === 'medium' ? 110 : 60;
  if (args.deviceMemory !== undefined && args.deviceMemory <= 2) cap = Math.min(cap, 36);
  if (args.width < 640) cap = Math.min(cap, 44);
  return Math.max(12, Math.min(cap, Math.round(base)));
}
