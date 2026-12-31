// Current-plan detection: an active paid subscription must mark its
// plan Current and never Free (regression: Free showed Current for a
// 365-day all-levels subscriber). Manual grants carry plan_id=null and
// resolve by scope + duration.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import {
  currentPlanIds, isActiveSubscription, isFullScope, orderPlanPricing, planNameWithScope,
  planPricing, planScopeLabel, scopePayload, scopeSelectionError,
  scopeSelectionFromRecord } from './plans';
import type { Rec } from './adapters';

const NOW = Date.parse('2026-12-30T00:00:00Z');
const plans: Rec[] = [
  { id: 1, price: 0, duration_days: 365, level_id: null },
  { id: 2, price: 199, duration_days: 30, level_id: null },
  { id: 3, price: 999, duration_days: 365, level_id: null },
  { id: 4, price: 499, duration_days: 365, level_id: 7 },
];
const active365: Rec = {
  id: 10, plan_id: 3, level_id: null, status: 'active', is_active: true,
  starts_at: '2026-12-29T00:00:00Z', expires_at: '2027-12-29T00:00:00Z',
};

describe('currentPlanIds', () => {
  it('marks the subscribed paid plan current, not Free', () => {
    expect([...currentPlanIds(plans, [active365], NOW)]).toEqual(['3']);
  });

  it('resolves a manual grant with plan_id=null by scope + duration', () => {
    const grant = { ...active365, plan_id: null };
    expect([...currentPlanIds(plans, [grant], NOW)]).toEqual(['3']);
  });

  it('resolves a level-scoped grant to the level plan', () => {
    const grant = { ...active365, plan_id: null, level_id: 7 };
    expect([...currentPlanIds(plans, [grant], NOW)]).toEqual(['4']);
  });

  it('resolves track / multi-level grants to the same-scope plan', () => {
    const scoped: Rec[] = [
      { id: 1, price: 0, duration_days: 365, scope_type: 'all' },
      { id: 5, price: 499, duration_days: 365, scope_type: 'track', track_id: 2 },
      { id: 6, price: 299, duration_days: 365, scope_type: 'levels', level_ids: [7, 8] },
    ];
    const trackGrant = { ...active365, plan_id: null, scope_type: 'track', track_id: 2 };
    const levelsGrant = { ...active365, plan_id: null, scope_type: 'levels', level_ids: [8, 7] };
    expect([...currentPlanIds(scoped, [trackGrant], NOW)]).toEqual(['5']);
    expect([...currentPlanIds(scoped, [levelsGrant], NOW)]).toEqual(['6']);
  });

  it('trusts backend is_active even without status/expiry match', () => {
    const sub = { ...active365, status: 'granted', expires_at: null };
    expect(isActiveSubscription(sub, NOW)).toBe(true);
    expect([...currentPlanIds(plans, [sub], NOW)]).toEqual(['3']);
  });

  it('supports ends_at instead of expires_at', () => {
    const sub: Rec = {
      id: 11, plan_id: 2, level_id: null, status: 'active',
      starts_at: '2026-12-29T00:00:00Z', ends_at: '2027-01-28T00:00:00Z',
    };
    expect([...currentPlanIds(plans, [sub], NOW)]).toEqual(['2']);
  });

  it('marks Free current only when no subscription is active', () => {
    expect([...currentPlanIds(plans, [], NOW)]).toEqual(['1']);
    const expired = {
      ...active365, is_active: false, expires_at: '2026-01-01T00:00:00Z',
    };
    expect([...currentPlanIds(plans, [expired], NOW)]).toEqual(['1']);
  });
});

describe('PlansPage wiring', () => {
  const page = readFileSync(
    new URL('../pages/StudentCommerce.tsx', import.meta.url), 'utf8');
  it('uses the shared resolver and never marks Free while subs unknown', () => {
    expect(page).toContain('currentPlanIds(');
    expect(page).toContain('subsKnown');
    expect(page).not.toContain('isFreePlan ? !activeSub');
  });
});

describe('planPricing (special/promo price display)', () => {
  it('promo_price below price is the effective price with save %', () => {
    expect(planPricing({ price: 1000, promo_price: 500 }, NOW)).toEqual({
      base: 1000, special: 500, effective: 500, savePct: 50,
    });
    expect(planPricing({ price: 999, promo_price: 666 }, NOW).savePct).toBe(33);
  });

  it('no promo: effective is base, nothing struck through', () => {
    expect(planPricing({ price: 499, promo_price: null }, NOW)).toEqual({
      base: 499, special: null, effective: 499, savePct: null,
    });
    expect(planPricing({ price: 0 }, NOW).effective).toBe(0);
  });

  it('promo at/above base or negative never displays as a discount', () => {
    for (const promo_price of [1000, 1200, -5]) {
      const p = planPricing({ price: 1000, promo_price }, NOW);
      expect(p.special).toBeNull();
      expect(p.effective).toBe(1000);
    }
  });

  it('accepts special_price alias and a free special (0)', () => {
    expect(planPricing({ price: 800, special_price: 600 }, NOW))
      .toMatchObject({ special: 600, effective: 600, savePct: 25 });
    expect(planPricing({ price: 800, promo_price: 0 }, NOW))
      .toMatchObject({ special: 0, effective: 0, savePct: 100 });
  });

  it('honours offer window dates when the API sends them', () => {
    const plan = {
      price: 1000, promo_price: 500,
      promo_starts_at: '2026-12-01T00:00:00Z',
      promo_ends_at: '2027-01-31T00:00:00Z',
    };
    expect(planPricing(plan, NOW).special).toBe(500);
    expect(planPricing(plan, Date.parse('2026-11-01T00:00:00Z')).special).toBeNull();
    expect(planPricing(plan, Date.parse('2027-03-01T00:00:00Z')).effective).toBe(1000);
  });

  it('compare_at_price above price keeps compare-at meaning', () => {
    expect(planPricing({ price: 500, compare_at_price: 1000 }, NOW)).toEqual({
      base: 1000, special: 500, effective: 500, savePct: 50,
    });
  });

  it('token discount rounds save % to 0 (badge hidden by callers)', () => {
    expect(planPricing({ price: 1000, promo_price: 998 }, NOW).savePct).toBe(0);
  });
});

describe('orderPlanPricing (checkout summary)', () => {
  it('snapshot list_price vs charged price wins over current plan', () => {
    const order = {
      amount: 500,
      plan_snapshot: { list_price: 1000, price: 500 },
      plan: { price: 1200, promo_price: 900 },
    };
    expect(orderPlanPricing(order)).toEqual({
      base: 1000, special: 500, effective: 500, savePct: 50,
    });
  });

  it('derives special from charged amount vs plan base price', () => {
    // Current API shape: plan.price = base, amount = charged pre-voucher.
    expect(orderPlanPricing({
      amount: 500, discount_amount: 50, total_amount: 450,
      plan: { price: 1000 },
    })).toEqual({ base: 1000, special: 500, effective: 500, savePct: 50 });
    expect(orderPlanPricing({ amount: 1000, plan: { price: 1000 } }))
      .toMatchObject({ special: null, effective: 1000 });
  });

  it('falls back to embedded plan, else null', () => {
    expect(orderPlanPricing({ plan: { price: 1000, promo_price: 750 } }))
      .toMatchObject({ special: 750, savePct: 25 });
    expect(orderPlanPricing({ amount: 100 })).toBeNull();
    expect(orderPlanPricing({
      plan_snapshot: { list_price: 500, price: 500 },
    })).toMatchObject({ special: null, effective: 500 });
  });
});

describe('special-price wiring', () => {
  const read = (rel: string) => readFileSync(new URL(rel, import.meta.url), 'utf8');
  it('plans page + homepage share PlanPrice; promo is not the was-price', () => {
    const commerce = read('../pages/StudentCommerce.tsx');
    const home = read('../pages/PublicPages.tsx');
    expect(commerce).toContain('<PlanPrice plan={plan} />');
    expect(home).toContain('<PlanPrice plan={plan} />');
    expect(commerce).not.toContain('compare_at_price ?? plan.promo_price');
    expect(commerce).toContain('orderPlanPricing(order)');
  });
});

describe('plan scope label', () => {
  const plan = {
    level_id: 3,
    level: {
      id: 3, name_en: 'Certificate', name_bn: 'সার্টিফিকেট',
      track: { id: 2, name_en: 'ICAB', name_bn: 'আইসিএবি' },
    },
  };
  it('names the intended level + track, localized', () => {
    expect(planScopeLabel(plan, 'en', 'All levels', 'One level')).toBe('ICAB · Certificate');
    expect(planScopeLabel(plan, 'bn', 'সব স্তর', 'একটি স্তর')).toBe('আইসিএবি · সার্টিফিকেট');
  });
  it('all-levels keeps all label; missing level falls back', () => {
    expect(planScopeLabel({ level_id: null }, 'en', 'All levels', 'One level')).toBe('All levels');
    expect(planScopeLabel({ level_id: 9 }, 'en', 'All levels', 'One level')).toBe('One level');
    expect(planScopeLabel(
      { level_id: 3, level_name_en: 'Certificate', level_name_bn: 'সার্টিফিকেট' },
      'bn', 'সব স্তর', 'একটি স্তর')).toBe('সার্টিফিকেট');
  });
  const ssc = { id: 1, name_en: 'SSC', name_bn: 'এসএসসি', slug: 'ssc' };
  const hsc = { id: 2, name_en: 'HSC', name_bn: 'এইচএসসি', slug: 'hsc' };
  const lvl = (id: number, en: string, bn: string, track: Rec) =>
    ({ id, name_en: en, name_bn: bn, slug: en.toLowerCase(), track_id: track.id, track });

  it('all / track scope types', () => {
    expect(planScopeLabel({ scope_type: 'all', level_id: null },
      'en', 'All levels', 'Selected levels')).toBe('All levels');
    expect(planScopeLabel({ scope_type: 'track', track_id: 1, track: ssc },
      'en', 'All levels', 'Selected levels')).toBe('SSC');
    expect(planScopeLabel({ scope_type: 'track', track_id: 1, track: ssc },
      'bn', 'সব স্তর', 'নির্দিষ্ট স্তরসমূহ')).toBe('এসএসসি');
    expect(isFullScope({ scope_type: 'track', track_id: 1 })).toBe(false);
    expect(isFullScope({ scope_type: 'all' })).toBe(true);
    expect(isFullScope({ level_id: null })).toBe(true);
  });

  it('levels in one track group as "SSC · General + Science", localized', () => {
    const rec = { scope_type: 'levels', level_ids: [11, 12], levels: [
      lvl(11, 'General', 'সাধারণ', ssc), lvl(12, 'Science', 'বিজ্ঞান', ssc)] };
    expect(planScopeLabel(rec, 'en', 'All levels', 'Selected levels'))
      .toBe('SSC · General + Science');
    expect(planScopeLabel(rec, 'bn', 'সব স্তর', 'নির্দিষ্ট স্তরসমূহ'))
      .toBe('এসএসসি · সাধারণ + বিজ্ঞান');
  });

  it('multi-track levels list each track group', () => {
    const rec = { scope_type: 'levels', level_ids: [11, 12, 21], levels: [
      lvl(11, 'General', 'সাধারণ', ssc), lvl(12, 'Science', 'বিজ্ঞান', ssc),
      lvl(21, 'Science', 'বিজ্ঞান', hsc)] };
    expect(planScopeLabel(rec, 'en', 'All levels', 'Selected levels'))
      .toBe('SSC · General + Science, HSC · Science');
  });

  it('subscription without own scope falls back to nested plan scope', () => {
    const sub = { plan_id: 5, plan: { scope_type: 'track', track_id: 1, track: ssc } };
    expect(planScopeLabel(sub, 'en', 'All levels', 'Selected levels')).toBe('SSC');
    // Explicit legacy all-levels (level_id null) is not overridden by plan.
    expect(planScopeLabel({ ...sub, level_id: null },
      'en', 'All levels', 'Selected levels')).toBe('All levels');
  });

  it('selection prefill + payload round-trip, stale ids cleared', () => {
    expect(scopeSelectionFromRecord(
      { scope_type: 'levels', level_ids: [7, 8], track_id: null }))
      .toEqual({ scope_type: 'levels', track_id: '', level_ids: ['7', '8'] });
    expect(scopeSelectionFromRecord({ level_id: 7 }))
      .toEqual({ scope_type: 'levels', track_id: '', level_ids: ['7'] });
    expect(scopeSelectionFromRecord({ scope_type: 'track', track_id: 2 }))
      .toEqual({ scope_type: 'track', track_id: '2', level_ids: [] });
    expect(scopeSelectionFromRecord(null))
      .toEqual({ scope_type: 'all', track_id: '', level_ids: [] });
    expect(scopePayload({ scope_type: 'levels', track_id: '2', level_ids: ['7', '7', '8'] }))
      .toEqual({ scope_type: 'levels', track_id: null, level_ids: [7, 8] });
    expect(scopePayload({ scope_type: 'all', track_id: '2', level_ids: ['7'] }))
      .toEqual({ scope_type: 'all', track_id: null, level_ids: [] });
    expect(scopePayload({ scope_type: 'track', track_id: '2', level_ids: ['7'] }))
      .toEqual({ scope_type: 'track', track_id: 2, level_ids: [] });
    expect(scopeSelectionError({ scope_type: 'track', track_id: '', level_ids: [] }))
      .toBe('track');
    expect(scopeSelectionError({ scope_type: 'levels', track_id: '', level_ids: [] }))
      .toBe('levels');
    expect(scopeSelectionError({ scope_type: 'all', track_id: '', level_ids: [] }))
      .toBeNull();
  });

  it('plan option label carries name + scope', () => {
    expect(planNameWithScope(
      { id: 5, name_en: 'SSC Pack', name_bn: 'এসএসসি প্যাক',
        scope_type: 'track', track_id: 1, track: ssc },
      'en', 'All levels', 'Selected levels')).toBe('SSC Pack — SSC');
  });

  it('wiring: plans/homepage/checkout use the scope label, not bare One level', () => {
    const read = (rel: string) => readFileSync(new URL(rel, import.meta.url), 'utf8');
    const commerce = read('../pages/StudentCommerce.tsx');
    const home = read('../pages/PublicPages.tsx');
    expect(commerce).toContain('planScopeLabel(plan, locale');
    expect(commerce).toContain('planScopeLabel(sub, locale');
    expect(home).toContain('planScopeLabel(plan, locale');
    expect(commerce).not.toContain("<Badge>{t('plans.scopeLevel')}</Badge>");
  });
});
