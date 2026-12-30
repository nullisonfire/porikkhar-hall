// Show-all reveal must persist across pagination/filter/search on
// Question Bank, Wrong Questions and Favourites: newly visible ids are
// auto-fetched while the toggle stays on (no off/on per page).
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { revealFetchIds } from './student-shared';
import type { Rec } from '../lib/adapters';

const src = (p: string) => readFileSync(new URL(p, import.meta.url), 'utf8');

const state = (over: Partial<Parameters<typeof revealFetchIds>[1]> = {}) => ({
  revealAll: true,
  overrides: new Map<string, boolean>(),
  answers: {} as Record<string, Rec>,
  unavailable: new Set<string>(),
  ...over,
});

describe('revealFetchIds (pagination sync)', () => {
  it('page 2 ids are fetched while show-all stays on', () => {
    // Page 1 answers already cached from the initial toggle-on.
    const answers: Record<string, Rec> = { 1: { id: 1 }, 2: { id: 2 } };
    expect(revealFetchIds(['1', '2'], state({ answers }))).toEqual([]);
    // Next page: brand-new ids, toggle still on -> all fetched.
    expect(revealFetchIds(['3', '4'], state({ answers }))).toEqual(['3', '4']);
    // Page 3 likewise, cached ids never refetched.
    const answers2 = { ...answers, 3: { id: 3 }, 4: { id: 4 } };
    expect(revealFetchIds(['5', '3'], state({ answers: answers2 }))).toEqual(['5']);
  });

  it('nothing fetched while show-all is off', () => {
    expect(revealFetchIds(['3', '4'], state({ revealAll: false }))).toEqual([]);
  });

  it('per-question hidden override is preserved and not fetched', () => {
    const overrides = new Map([['3', false]]);
    expect(revealFetchIds(['3', '4'], state({ overrides }))).toEqual(['4']);
  });

  it('per-question shown override fetches even with show-all off', () => {
    const overrides = new Map([['3', true]]);
    expect(revealFetchIds(['3', '4'],
      state({ revealAll: false, overrides }))).toEqual(['3']);
  });

  it('unavailable (locked) ids are not refetched every page', () => {
    const unavailable = new Set(['3']);
    expect(revealFetchIds(['3', '4'], state({ unavailable }))).toEqual(['4']);
  });

  it('passage parent satisfied by cached child is not refetched', () => {
    const answers: Record<string, Rec> = {
      11: { id: 11, parent_id: 10 }, 12: { id: 12, parent_id: 10 },
    };
    expect(revealFetchIds(['10', '13'], state({ answers }))).toEqual(['13']);
  });

  it('dedupes repeated visible ids', () => {
    expect(revealFetchIds(['3', '3', '4'], state())).toEqual(['3', '4']);
  });
});

describe('all three pages sync visible ids', () => {
  const learn = src('./StudentLearn.tsx');
  const shared = src('./student-shared.tsx');

  it('hook exposes syncVisible gated on revealAll, preserving overrides', () => {
    expect(shared).toContain('const syncVisible');
    expect(shared).toContain('if (local || !revealAll) return;');
    expect(shared).toContain('revealFetchIds(ids');
    // Sync never clears per-question overrides.
    const syncBody = shared.slice(shared.indexOf('const syncVisible'),
      shared.indexOf('const toggleOne'));
    expect(syncBody).not.toContain('setOverrides');
  });

  it('Question Bank, Wrong and Favourites each sync on visible-id change', () => {
    const syncs = learn.match(/reveal\.syncVisible\(visibleIds\)/g) ?? [];
    expect(syncs).toHaveLength(3);
    // Each effect keys on the visible id set + revealAll, so pagination,
    // filter, search and page-size changes all retrigger it.
    const effects = learn.match(
      /\[visibleKey, reveal\.revealAll, reveal\.syncVisible\]/g) ?? [];
    expect(effects).toHaveLength(3);
    // Wrong + Question Bank derive ids from list items; Favourites from
    // the filtered (search/difficulty) set.
    expect(learn).toContain('const visibleIds = revealIdsFor(list.items);');
    expect(learn).toContain('const visibleIds = filtered.map');
  });

  it('answers merge only by matching id (no stale paint)', () => {
    expect(shared).toContain('answers[str(row.id)]');
    expect(shared).toContain('nextAnswers[str(r.id)] = r');
    // Overlapping fetches dedupe via inflight set; busy is ref-counted.
    expect(shared).toContain('inflightRef');
    expect(shared).toContain('busyCountRef');
  });
});
