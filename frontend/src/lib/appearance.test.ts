// Root appearance: platform fonts + snowfall parsing/CSS/caps, and the
// scheduled answer-release countdown label.
import { describe, expect, it } from 'vitest';
import {
  fontFaceCss, parseAppearance, safeFamily, safeFontUrl, snowfallFlakeCount,
} from './appearance';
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

describe('scheduled countdown label', () => {
  it('formats remaining time with locale digits', () => {
    const t = (_key: 'scheduled.countdown', params?: Record<string, string | number>) =>
      `${params?.days}d ${params?.hours}h ${params?.minutes}m ${params?.seconds}s`;
    expect(countdownLabel(t, 'en', 90_061_000)).toBe('1d 1h 1m 1s');
    expect(countdownLabel(t, 'en', 0)).toBe('0d 0h 0m 0s');
    expect(countdownLabel(t, 'bn', 3_600_000)).toContain('১');
  });
});
