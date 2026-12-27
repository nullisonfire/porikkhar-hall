// Guard for the user's rule: EVERY component has Bangla + English.
// Scans component sources for likely hardcoded UI text: JSX text nodes and
// literal placeholder/aria-label/title/alt attributes. All such strings
// must come from i18n keys (t('...')). Exempt: language names themselves,
// brand/symbol glyphs, and server/user content rendered via expressions.
import { describe, expect, it } from 'vitest';
import { bn, en } from './messages';

// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readdirSync, readFileSync, statSync } from 'node:fs';
// @ts-expect-error -- node builtin
import { join } from 'node:path';

declare const process: { cwd(): string };

const ALLOW = new Set(['EN', 'বাংলা', 'English', 'A+', '·', '☀', '☾', '✓']);

function tsxFiles(dir: string): string[] {
  const out: string[] = [];
  for (const name of readdirSync(dir) as string[]) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) out.push(...tsxFiles(path));
    else if (name.endsWith('.tsx') && !name.endsWith('.test.tsx')) out.push(path);
  }
  return out;
}

export function findHardcoded(source: string): string[] {
  const hits: string[] = [];
  // Literal user-facing attributes: placeholder="...", aria-label="...", etc.
  for (const m of source.matchAll(/\b(?:placeholder|aria-label|title|alt)="([^"]+)"/g)) {
    if (/[A-Za-z\u0980-\u09FF]/.test(m[1]) && !ALLOW.has(m[1].trim())) hits.push(m[0]);
  }
  // JSX text nodes: >Some words< on one line (expressions {..} are fine).
  // Charset excludes code (generics, arrows, calls) to avoid false hits.
  for (const m of source.matchAll(/(?<![=-])>([^<>{}\n]+)</g)) {
    const text = m[1].trim();
    if (!text || ALLOW.has(text)) continue;
    if (/^[\p{L}][\p{L}\p{M}\s.,!?'-]*$/u.test(text)
      && /[A-Za-z]{2,}|[\u0980-\u09FF]{2,}/.test(text)) hits.push(`>${text}<`);
  }
  return hits;
}

describe('i18n completeness', () => {
  it('bn and en catalogues have identical keys, all non-empty', () => {
    expect(Object.keys(en).sort()).toEqual(Object.keys(bn).sort());
    for (const [key, value] of Object.entries(bn)) {
      expect(value.trim(), `bn ${key}`).not.toBe('');
      expect(en[key as keyof typeof en].trim(), `en ${key}`).not.toBe('');
    }
  });

  it('no hardcoded UI text in components (all strings via t())', () => {
    const root = join(process.cwd(), 'src');
    const violations: string[] = [];
    for (const file of tsxFiles(root)) {
      const source = readFileSync(file, 'utf8') as string;
      for (const hit of findHardcoded(source)) {
        violations.push(`${file.replace(`${process.cwd()}/`, '')}: ${hit}`);
      }
    }
    expect(violations).toEqual([]);
  });

  it('scanner actually catches hardcoded text (negative control)', () => {
    expect(findHardcoded('<p>Hello students</p>')).not.toEqual([]);
    expect(findHardcoded('<input placeholder="Enter name" />')).not.toEqual([]);
    expect(findHardcoded('<p>{t("nav.home")}</p>')).toEqual([]);
  });
});
