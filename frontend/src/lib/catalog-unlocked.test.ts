// Subscription detection in Classes & Courses: catalog gates must use
// the backend per-user `unlocked` flag (active covering plan / staff),
// not only level.is_free — otherwise subscribers still saw
// "Plan required / See plans to unlock".
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const src = (rel: string) => readFileSync(new URL(rel, import.meta.url), 'utf8');

describe('catalog subscription gate', () => {
  const page = src('../pages/PublicPages.tsx');
  it('start buttons unlock on entitlement, not only free levels', () => {
    expect(page.match(/level\.unlocked \|\| level\.is_free/g)?.length).toBe(2);
    expect(page).toContain("t('catalog.unlocked')");
    expect(page).not.toContain('lockBadge(level.is_free)');
  });
  it('tree cache is keyed by signed-in user', () => {
    expect(page).toContain('treeCacheOwner');
    expect(page).toContain('me.user.id');
  });
  it('exam setup labels covered premium levels unlocked', () => {
    const setup = src('../pages/ExamSetupPage.tsx');
    expect(setup).toContain('level.unlocked === true');
    expect(setup).toContain('x.unlocked === true');
  });
});
