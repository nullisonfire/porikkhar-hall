// Lazy catalogue loading (perf P0-1): Bangla core is eager; English and
// audience slices (student/admin/exam) load on demand with Bangla fallback.
// NOTE: tests in this file run in order against the module registry.
import { describe, expect, it } from 'vitest';
import {
  audiencesForPath, isCatalogueLoaded, loadCatalogues, subscribeCatalogues,
  translate,
} from './messages';

describe('lazy i18n catalogues', () => {
  it('Bangla core is instant; English falls back to Bangla before load', () => {
    expect(isCatalogueLoaded('core', 'bn')).toBe(true);
    expect(isCatalogueLoaded('core', 'en')).toBe(false);
    expect(translate('bn', 'nav.home')).toBe('হোম');
    // en not loaded yet: honest Bangla fallback, never blank/key for core.
    expect(translate('en', 'nav.home')).toBe('হোম');
    // Unloaded slice key falls back to the key itself (visible, no crash).
    expect(translate('bn', 'adm.console.admin')).toBe('adm.console.admin');
  });

  it('loadCatalogues(en) registers English core and notifies subscribers', async () => {
    let notified = 0;
    const off = subscribeCatalogues(() => { notified += 1; });
    await loadCatalogues([], 'en');
    off();
    expect(isCatalogueLoaded('core', 'en')).toBe(true);
    expect(notified).toBeGreaterThan(0);
    expect(translate('en', 'nav.home')).toBe('Home');
    expect(translate('en', 'exam.question', { n: 3 })).toBe('Question 3');
    // Bangla unaffected by the English load.
    expect(translate('bn', 'nav.home')).toBe('হোম');
  });

  it('audience slices load per locale only', async () => {
    await loadCatalogues(['admin'], 'bn');
    expect(isCatalogueLoaded('admin', 'bn')).toBe(true);
    expect(isCatalogueLoaded('admin', 'en')).toBe(false);
    expect(translate('bn', 'adm.console.admin')).toBe('অ্যাডমিন কনসোল');
    // English admin not loaded: falls back to the Bangla slice string.
    expect(translate('en', 'adm.console.admin')).toBe('অ্যাডমিন কনসোল');
    await loadCatalogues(['admin'], 'en');
    expect(translate('en', 'adm.console.admin')).toBe('Admin console');
  });

  it('repeat/concurrent loads are idempotent', async () => {
    await Promise.all([
      loadCatalogues(['exam', 'student'], 'bn'),
      loadCatalogues(['exam'], 'bn'),
      loadCatalogues(['admin'], 'en'),
    ]);
    expect(isCatalogueLoaded('exam', 'bn')).toBe(true);
    expect(isCatalogueLoaded('student', 'bn')).toBe(true);
    expect(translate('bn', 'result.ringLabel', { score: 1, total: 2, pct: 50 }))
      .toContain('50');
  });

  it('audiencesForPath maps routes to the catalogues they render', () => {
    expect(audiencesForPath('/')).toEqual([]);
    expect(audiencesForPath('/login')).toEqual([]);
    expect(audiencesForPath('/admin/users')).toEqual(['admin']);
    expect(audiencesForPath('/root/security')).toEqual(['admin']);
    expect(audiencesForPath('/dashboard')).toEqual(['student', 'exam']);
    expect(audiencesForPath('/exam/abc123')).toEqual(['exam', 'student']);
    expect(audiencesForPath('/exam/setup')).toEqual(['student', 'exam']);
    expect(audiencesForPath('/results/9')).toEqual(['exam', 'student']);
    expect(audiencesForPath('/support')).toEqual(['student', 'exam']);
    expect(audiencesForPath('/question-bank')).toEqual(['student', 'exam']);
  });
});
