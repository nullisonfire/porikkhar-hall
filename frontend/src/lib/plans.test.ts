// Current-plan detection: an active paid subscription must mark its
// plan Current and never Free (regression: Free showed Current for a
// 365-day all-levels subscriber). Manual grants carry plan_id=null and
// resolve by scope + duration.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { currentPlanIds, isActiveSubscription } from './plans';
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
