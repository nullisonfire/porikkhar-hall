// Root appearance: platform fonts + snowfall parsing/CSS/caps, and the
// scheduled answer-release countdown label.
import { describe, expect, it } from 'vitest';
import {
  applyPlatformFonts, FONT_UNICODE_RANGES, fontFaceCss, looksLegacyAnsiFont,
  parseAppearance, safeFamily, safeFontUrl, snowfallFlakeCount,
} from './appearance';
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';

// Vitest stubs CSS imports, so read the stylesheet from disk.
const stylesCss = readFileSync(new URL('../styles.css', import.meta.url), 'utf8');
import { parseSiteConfig } from './site-config';
import { countdownLabel } from '../pages/StudentLearn';

describe('parseAppearance', () => {
  it('defaults to Hind Siliguri / Inter with snowfall off', () => {
    const a = parseAppearance({});
    expect(a.snowfallEnabled).toBe(false);
    expect(a.snowfallDensity).toBe('light');
    expect(a.fonts.bn).toMatchObject({ family: 'Hind Siliguri', isDefault: true });
    expect(a.fonts.en).toMatchObject({ family: 'Inter', isDefault: true });
  });

  it('parses active custom fonts + snowfall from the /site payload', () => {
    const a = parseAppearance({
      appearance: { snowfall_enabled: true, snowfall_density: 'medium' },
      fonts: {
        bn: { family: 'PHF-abc123', url: '/storage/fonts/bn/x.woff2', format: 'woff2', is_default: false },
        en: { family: 'Inter', url: null, format: null, is_default: true },
      },
    });
    expect(a.snowfallEnabled).toBe(true);
    expect(a.snowfallDensity).toBe('medium');
    expect(a.fonts.bn).toMatchObject({ family: 'PHF-abc123', isDefault: false });
    expect(a.fonts.en.isDefault).toBe(true);
  });

  it('rejects unsafe families and font URLs (CSS injection guard)', () => {
    expect(safeFamily('x";}body{display:none')).toBeNull();
    expect(safeFamily('PHF-abc123')).toBe('PHF-abc123');
    expect(safeFontUrl('javascript:alert(1)')).toBeNull();
    expect(safeFontUrl('data:font/woff2;base64,AAAA')).toBeNull();
    expect(safeFontUrl('//evil.example/x.woff2')).toBeNull();
    expect(safeFontUrl('https://cdn.example.com/x.woff2')).toBe('https://cdn.example.com/x.woff2');
    expect(safeFontUrl('/storage/fonts/bn/x.woff2')).toBe('/storage/fonts/bn/x.woff2');
    const a = parseAppearance({
      fonts: { bn: { family: 'bad";}', url: 'javascript:x', is_default: false } },
    });
    expect(a.fonts.bn.isDefault).toBe(true);
  });

  it('rides along in parseSiteConfig', () => {
    const site = parseSiteConfig({
      site: {}, maintenance: { enabled: false },
      appearance: { snowfall_enabled: true, snowfall_density: 'light' },
      fonts: { en: { family: 'PHF-en1', url: 'https://cdn.example.com/e.ttf', format: 'ttf', is_default: false } },
    });
    expect(site.appearance.snowfallEnabled).toBe(true);
    expect(site.appearance.fonts.en.family).toBe('PHF-en1');
  });
});

describe('fontFaceCss', () => {
  it('emits @font-face with font-display swap only for custom fonts', () => {
    const css = fontFaceCss({
      bn: { family: 'PHF-abc', url: '/storage/fonts/bn/x.woff2', format: 'woff2', isDefault: false },
      en: { family: 'Inter', url: null, format: null, isDefault: true },
    });
    expect(css).toContain('@font-face');
    expect(css).toContain('font-family:"PHF-abc"');
    expect(css).toContain('font-display:swap');
    expect(css).toContain('url("/storage/fonts/bn/x.woff2") format("woff2")');
    expect(css).not.toContain('Inter');
  });

  it('is empty when both languages use defaults', () => {
    expect(fontFaceCss(parseAppearance({}).fonts)).toBe('');
  });

  // Regression: "Bangla font change does not apply, English works".
  // Without unicode-range, an active custom English font containing
  // Bengali glyphs claimed Bangla text (English-first stack) and the
  // Bangla font was never used. Each face must own only its script.
  it('stamps script unicode-ranges so en can never claim Bengali', () => {
    const css = fontFaceCss({
      bn: { family: 'PHF-bn1', url: '/storage/fonts/bn/x.woff2', format: 'woff2', isDefault: false },
      en: { family: 'PHF-en1', url: '/storage/fonts/en/y.woff2', format: 'woff2', isDefault: false },
    });
    const [bnRule, enRule] = css.split('\n');
    expect(bnRule).toContain('font-family:"PHF-bn1"');
    expect(bnRule).toContain(`unicode-range:${FONT_UNICODE_RANGES.bn}`);
    expect(bnRule).toContain('U+0980-09FF'); // Bengali block + digits
    expect(bnRule).toContain('U+200C-200D'); // ZWJ/ZWNJ conjunct shaping
    expect(enRule).toContain('font-family:"PHF-en1"');
    expect(enRule).toContain(`unicode-range:${FONT_UNICODE_RANGES.en}`);
    expect(enRule).not.toContain('0980');
    expect(enRule).not.toContain('09FF');
    expect(FONT_UNICODE_RANGES.en).not.toContain('U+200C');
    expect(FONT_UNICODE_RANGES.bn).not.toContain('U+0000');
  });

  it('keeps bn/en unswapped when both custom fonts are active', () => {
    const a = parseAppearance({
      fonts: {
        bn: { family: 'PHF-bn1', url: '/storage/fonts/bn/x.ttf', format: 'ttf', is_default: false },
        en: { family: 'PHF-en1', url: '/storage/fonts/en/y.ttf', format: 'ttf', is_default: false },
      },
    });
    expect(a.fonts.bn.family).toBe('PHF-bn1');
    expect(a.fonts.en.family).toBe('PHF-en1');
  });
});

describe('applyPlatformFonts', () => {
  const fakeDoc = () => {
    const vars = new Map<string, string>();
    const loads: Array<[string, string]> = [];
    let style: { id: string; textContent: string; remove: () => void } | null = null;
    const doc = {
      getElementById: (id: string) => (style && style.id === id ? style : null),
      createElement: () => {
        style = { id: '', textContent: '', remove: () => { style = null; } };
        return style;
      },
      head: { appendChild: () => undefined },
      documentElement: {
        style: {
          setProperty: (k: string, v: string) => vars.set(k, v),
          removeProperty: (k: string) => vars.delete(k),
        },
      },
      fonts: { load: (f: string, text: string) => { loads.push([f, text]); return Promise.resolve([]); } },
    };
    return { doc: doc as unknown as Document, vars, loads, getStyle: () => style };
  };

  it('sets --font-bn/--font-en to the right families and loads both faces', () => {
    const { doc, vars, loads, getStyle } = fakeDoc();
    applyPlatformFonts({
      bn: { family: 'PHF-bn1', url: '/storage/fonts/bn/x.woff2', format: 'woff2', isDefault: false },
      en: { family: 'PHF-en1', url: '/storage/fonts/en/y.woff2', format: 'woff2', isDefault: false },
    }, doc);
    expect(vars.get('--font-bn')).toBe('"PHF-bn1", "Hind Siliguri"');
    expect(vars.get('--font-en')).toBe('"PHF-en1", "Inter"');
    expect(getStyle()?.textContent).toContain('U+0980-09FF');
    // Bangla face is fetched with Bengali sample text (unicode-range
    // matching), English face with Latin.
    expect(loads).toContainEqual(['16px "PHF-bn1"', 'অআকখ১২৩']);
    expect(loads).toContainEqual(['16px "PHF-en1"', 'AaBb0123']);
  });

  it('removes vars and the style element when back to defaults', () => {
    const { doc, vars, getStyle } = fakeDoc();
    applyPlatformFonts({
      bn: { family: 'PHF-bn1', url: '/storage/fonts/bn/x.woff2', format: 'woff2', isDefault: false },
      en: { family: 'Inter', url: null, format: null, isDefault: true },
    }, doc);
    expect(vars.has('--font-bn')).toBe(true);
    applyPlatformFonts(parseAppearance({}).fonts, doc);
    expect(vars.size).toBe(0);
    expect(getStyle()).toBeNull();
  });
});

describe('styles.css font stack', () => {
  it('puts --font-bn first in the Bangla locale', () => {
    const bnBlock = stylesCss.match(/html\[lang="bn"\]\s*\{\s*--font:\s*([^;]+);/);
    expect(bnBlock).not.toBeNull();
    const stack = bnBlock![1];
    expect(stack.indexOf('var(--font-bn)')).toBeLessThan(stack.indexOf('var(--font-en)'));
    expect(stylesCss).toContain('[lang="bn"]');
  });
});

describe('snowfallFlakeCount', () => {
  it('is zero under reduced motion or save-data', () => {
    expect(snowfallFlakeCount({ width: 1440, height: 900, density: 'light', reducedMotion: true })).toBe(0);
    expect(snowfallFlakeCount({ width: 1440, height: 900, density: 'medium', saveData: true })).toBe(0);
  });

  it('caps flakes on phones and low-memory devices', () => {
    const phone = snowfallFlakeCount({ width: 390, height: 844, density: 'medium' });
    expect(phone).toBeLessThanOrEqual(44);
    expect(phone).toBeGreaterThan(0);
    const lowMem = snowfallFlakeCount({
      width: 1440, height: 900, density: 'medium', deviceMemory: 2,
    });
    expect(lowMem).toBeLessThanOrEqual(36);
    const desktop = snowfallFlakeCount({ width: 1920, height: 1080, density: 'light' });
    expect(desktop).toBeLessThanOrEqual(60);
    expect(desktop).toBeGreaterThan(phone - 20);
  });
});

describe('looksLegacyAnsiFont', () => {
  it('flags ANSI-named legacy Bangla fonts', () => {
    expect(looksLegacyAnsiFont('kalpurush ANSI')).toBe(true);
    expect(looksLegacyAnsiFont('Kalpurush-ANSI')).toBe(true);
    expect(looksLegacyAnsiFont('ANSI SutonnyMJ')).toBe(true);
  });
  it('does not flag Unicode Bangla or English fonts', () => {
    expect(looksLegacyAnsiFont('Kalpurush Unicode')).toBe(false);
    expect(looksLegacyAnsiFont('Hind Siliguri')).toBe(false);
    expect(looksLegacyAnsiFont('Inter')).toBe(false);
    expect(looksLegacyAnsiFont('')).toBe(false);
    expect(looksLegacyAnsiFont(null)).toBe(false);
  });
  it('root console warns in the bn column only, upload and list', () => {
    const ops = readFileSync(
      new URL('../pages/AdminOps.tsx', import.meta.url), 'utf8');
    expect(ops).toContain("t('adm.app.ansiWarning')");
    expect(ops).toContain('legacy_ansi_warning');
    expect(ops).toContain('looksLegacyAnsiFont');
  });
});

describe('scheduled countdown label', () => {
  it('formats remaining time with locale digits', () => {
    const t = (_key: 'scheduled.countdown', params?: Record<string, string | number>) =>
      `${params?.days}d ${params?.hours}h ${params?.minutes}m ${params?.seconds}s`;
    expect(countdownLabel(t, 'en', 90_061_000)).toBe('1d 1h 1m 1s');
    expect(countdownLabel(t, 'en', 0)).toBe('0d 0h 0m 0s');
    expect(countdownLabel(t, 'bn', 3_600_000)).toContain('১');
  });
});
