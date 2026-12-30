// Current-plan detection: an active paid subscription must mark its
// plan Current and never Free (regression: Free showed Current for a
// 365-day all-levels subscriber). Manual grants carry plan_id=null and
// resolve by scope + duration.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import {
  currentPlanIds, isActiveSubscription, orderPlanPricing, planPricing,
} from './plans';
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
