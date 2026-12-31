// Scope editors wiring: plan/voucher FormModal scope field expands to
// scope_type/track_id/level_ids and prefills on edit; grant modal sends
// plan OR custom scope + duration; admin surfaces show covered scope.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { scopeErrorKey, toFormValues, toPayload } from './AdminShared';
import type { FieldDef } from './AdminShared';
import { buildGrantBody } from './AdminPeople';
import { bnAdmin } from '../i18n/slice-admin';
import { enAdmin } from '../i18n/slice-admin-en';

const scopeField: FieldDef[] = [{ name: 'scope', labelKey: 'adm.scope.label', kind: 'scope' }];
const read = (rel: string) => readFileSync(new URL(rel, import.meta.url), 'utf8');

describe('scope form field', () => {
  it('edit prefill from serializer record, payload expands the trio', () => {
    const values = toFormValues(scopeField, {
      scope_type: 'levels', track_id: null, level_ids: [7, 8], level_id: 7,
    });
    expect(toPayload(scopeField, values)).toEqual({
      scope_type: 'levels', track_id: null, level_ids: [7, 8],
    });
  });

  it('legacy level_id prefills as selected levels; empty record is all', () => {
    expect(toPayload(scopeField, toFormValues(scopeField, { level_id: 7 })))
      .toEqual({ scope_type: 'levels', track_id: null, level_ids: [7] });
    expect(toPayload(scopeField, toFormValues(scopeField, null)))
      .toEqual({ scope_type: 'all', track_id: null, level_ids: [] });
    expect(toPayload(scopeField, toFormValues(scopeField, {
      scope_type: 'track', track_id: 2, level_ids: [],
    }))).toEqual({ scope_type: 'track', track_id: 2, level_ids: [] });
  });

  it('incomplete scope maps to localized error keys', () => {
    expect(scopeErrorKey({ scope_type: 'track', track_id: null, level_ids: [] }))
      .toBe('adm.scope.errTrack');
    expect(scopeErrorKey({ scope_type: 'levels', track_id: null, level_ids: [] }))
      .toBe('adm.scope.errLevels');
    expect(scopeErrorKey({ scope_type: 'all', track_id: null, level_ids: [] }))
      .toBeNull();
    expect(scopeErrorKey({})).toBeNull();
  });
});

describe('grant body (plan OR custom)', () => {
  const base = {
    userId: '9', planId: '', durationDays: '30', startsAt: '', note: '',
    scope: { scope_type: 'all' as const, track_id: '', level_ids: [] as string[] },
  };
  it('plan mode sends plan_id, duration only when set', () => {
    expect(buildGrantBody({ ...base, mode: 'plan', planId: '5' })).toEqual({
      body: { user_id: 9, plan_id: 5, duration_days: 30 }, error: null,
    });
    expect(buildGrantBody({ ...base, mode: 'plan', planId: '5', durationDays: '' }).body)
      .toEqual({ user_id: 9, plan_id: 5 });
    expect(buildGrantBody({ ...base, mode: 'plan' }).error).toBe('adm.sub.errPlan');
  });

  it('custom mode sends scope trio + duration, no plan', () => {
    expect(buildGrantBody({
      ...base, mode: 'custom',
      scope: { scope_type: 'levels', track_id: '', level_ids: ['7', '8'] },
    })).toEqual({
      body: {
        user_id: 9, plan_id: null, scope_type: 'levels',
        track_id: null, level_ids: [7, 8], duration_days: 30,
      },
      error: null,
    });
    expect(buildGrantBody({
      ...base, mode: 'custom', durationDays: '',
      scope: { scope_type: 'track', track_id: '2', level_ids: [] },
    }).error).toBe('adm.sub.errDuration');
    expect(buildGrantBody({
      ...base, mode: 'custom',
      scope: { scope_type: 'levels', track_id: '', level_ids: [] },
    }).error).toBe('adm.scope.errLevels');
  });
});

describe('scope wiring', () => {
  it('plan + voucher editors use the scope field, not a level select', () => {
    const money = read('./AdminMoney.tsx');
    expect(money).toContain("kind: 'scope'");
    expect(money).not.toContain("{ name: 'level_id'");
    expect(money).toContain('planNameWithScope(p, locale');
    expect(money).toContain('scopeErrorKey(payload)');
  });

  it('grant modal + inspector + subscriptions show covered scope', () => {
    const people = read('./AdminPeople.tsx');
    expect(people).toContain('<ScopePicker value={scope}');
    expect(people).toContain('planNameWithScope(plan, locale');
    expect(people).toContain('planScopeLabel(r, locale');
    expect(people).not.toContain("{ name: 'level_id'");
  });

  it('scope picker groups levels by track with search + checkboxes', () => {
    const shared = read('./AdminShared.tsx');
    expect(shared).toContain('export function ScopePicker');
    expect(shared).toContain("t('adm.scope.searchLevels')");
    expect(shared).toContain('type="checkbox"');
    expect(shared).toContain("useOptions('tracks')");
    expect(shared).toContain("useOptions('levels')");
  });

  it('student plans filter/tone are scope-aware', () => {
    const commerce = read('./StudentCommerce.tsx');
    expect(commerce).toContain('isFullScope(p)');
    expect(commerce).not.toContain('p.level_id === null');
  });

  it('every scope key exists in bn and en', () => {
    const keys = [
      'adm.scope.label', 'adm.scope.all', 'adm.scope.track', 'adm.scope.levels',
      'adm.scope.searchLevels', 'adm.scope.selectedCount', 'adm.scope.errTrack',
      'adm.scope.errLevels', 'adm.scope.noLevels', 'adm.sub.modePlan',
      'adm.sub.modeCustom', 'adm.sub.errPlan', 'adm.sub.errDuration',
    ] as const;
    for (const key of keys) {
      expect(bnAdmin[key], `bn ${key}`).toBeTruthy();
      expect(enAdmin[key], `en ${key}`).toBeTruthy();
    }
  });
});
