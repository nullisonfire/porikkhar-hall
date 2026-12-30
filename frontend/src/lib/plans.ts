// Plans page current-plan detection.
//
// Bug this fixes: "Free" was marked Current for a user with an active
// 365-day all-levels subscription (dashboard/subscriptions showed
// Active, catalog unlocked). Three holes combined:
//  1. While /subscriptions was still loading (or had failed), no active
//     sub was known yet and Free was marked Current by default.
//     Unknown must never render as Free — callers gate on the fetch
//     having succeeded before marking anything current.
//  2. Detection ignored the backend `is_active` flag that the
//     subscriptions page trusts.
//  3. Manual/voucher grants can carry plan_id=null (scope + duration
//     only), so no paid plan matched by id. Those resolve by scope
//     (level_id, null = all levels) + duration instead.
import { num, str } from './adapters';
import type { Rec } from './adapters';

const DAY_MS = 86400000;

const expiryMs = (sub: Rec): number => {
  const raw = sub.expires_at ?? sub.ends_at;
  return raw ? Date.parse(str(raw)) : Number.NaN;
};

/** Active = backend flag, or active/approved status not yet expired. */
export function isActiveSubscription(sub: Rec, now: number = Date.now()): boolean {
  if (sub.is_active === true) return true;
  if (!['active', 'approved'].includes(str(sub.status))) return false;
  const expiry = expiryMs(sub);
  return Number.isNaN(expiry) || expiry > now;
}

const scopeOf = (rec: Rec): string =>
  rec.level_id === null || rec.level_id === undefined ? '' : str(rec.level_id);

const subDurationDays = (sub: Rec): number => {
  const start = Date.parse(str(sub.starts_at));
  const end = expiryMs(sub);
  if (Number.isNaN(start) || Number.isNaN(end) || end <= start) return 0;
  return Math.round((end - start) / DAY_MS);
};

/** Resolve one active subscription to a catalog plan id, or null. */
function planIdForSub(plans: Rec[], sub: Rec): string | null {
  const byId = str(sub.plan_id);
  if (byId && plans.some((p) => str(p.id) === byId)) return byId;
  // plan_id null (manual/voucher grant) or pointing at a plan no longer
  // in the catalog: match paid plans in the same scope by duration.
  const paid = plans.filter((p) => num(p.price) > 0 && scopeOf(p) === scopeOf(sub));
  if (paid.length === 0) return null;
  const days = subDurationDays(sub);
  const exact = days > 0
    ? paid.find((p) => Math.max(1, num(p.duration_days)) === days)
    : undefined;
  if (exact) return str(exact.id);
  if (paid.length === 1 || days <= 0) return str(paid[0].id);
  const closest = [...paid].sort((a, b) =>
    Math.abs(Math.max(1, num(a.duration_days)) - days)
    - Math.abs(Math.max(1, num(b.duration_days)) - days))[0];
  return str(closest.id);
}

/**
 * Ids of plans to mark "Current plan". With any active subscription the
 * resolved paid plan(s) are current and Free never is; with none, the
 * free plan is. Callers must only call this once subscriptions are
 * known to have loaded (see header note 1).
 */
export function currentPlanIds(
  plans: Rec[], subs: Rec[], now: number = Date.now(),
): Set<string> {
  const active = subs.filter((s) => isActiveSubscription(s, now));
  if (active.length === 0) {
    const free = plans.find((p) => num(p.price) <= 0);
    return new Set(free ? [str(free.id)] : []);
  }
  const ids = new Set<string>();
  for (const sub of active) {
    const id = planIdForSub(plans, sub);
    if (id) ids.add(id);
  }
  return ids;
}

// --- Special (promo) price display ------------------------------------------
// Backend contract (OrderService::effectivePrice): `price` is the base /
// list price and `promo_price` — when set, >= 0 and below `price` — is
// what checkout actually charges. There are no offer-date columns yet;
// promo_*/special_*/offer_*/sale_* start/end fields are honoured if the
// API ever sends them, so an out-of-window special never displays.
// compare_at_price/original_price (higher than `price`, no promo) keep
// their compare-at meaning. Every price surface (plans page, homepage
// pricing, checkout/order summary, admin list) reads this one helper so
// the shown price always matches the charged price.
export interface PlanPricing {
  /** Base/list price before any special offer. */
  base: number;
  /** Active special price, or null when none applies. */
  special: number | null;
  /** What checkout charges: special when active, else base. */
  effective: number;
  /** Rounded % saved vs base when special applies (may be 0 for a
   *  token discount — hide the badge then), else null. */
  savePct: number | null;
}

const SPECIAL_FIELDS = ['promo_price', 'special_price', 'sale_price', 'offer_price'];
const WINDOW_PREFIXES = ['promo', 'special', 'offer', 'sale'];

const present = (v: unknown): boolean => v !== null && v !== undefined && v !== '';

function withinOfferWindow(plan: Rec, now: number): boolean {
  for (const prefix of WINDOW_PREFIXES) {
    const start = plan[`${prefix}_starts_at`];
    const end = plan[`${prefix}_ends_at`];
    if (present(start)) {
      const ms = Date.parse(str(start));
      if (!Number.isNaN(ms) && now < ms) return false;
    }
    if (present(end)) {
      const ms = Date.parse(str(end));
      if (!Number.isNaN(ms) && now > ms) return false;
    }
  }
  return true;
}

export function planPricing(plan: Rec, now: number = Date.now()): PlanPricing {
  const price = num(plan.price);
  const specialField = SPECIAL_FIELDS.find((f) => present(plan[f]));
  let base = price;
  let special: number | null = null;
  if (specialField) {
    const candidate = num(plan[specialField]);
    if (candidate >= 0 && candidate < price && withinOfferWindow(plan, now)) {
      special = candidate;
    }
  } else {
    const compareAt = num(plan.compare_at_price ?? plan.original_price);
    if (compareAt > price && price >= 0 && withinOfferWindow(plan, now)) {
      base = compareAt;
      special = price;
    }
  }
  return {
    base,
    special,
    effective: special ?? base,
    savePct: special !== null && base > 0
      ? Math.round((1 - special / base) * 100)
      : null,
  };
}

/**
 * Pricing behind an order for the checkout/order summary. The order's
 * plan_snapshot ({list_price, price: charged}) is the historical truth
 * and wins over the plan's current prices; falls back to the embedded
 * plan record, else null (summary then shows amount/total only).
 */
export function orderPlanPricing(order: Rec): PlanPricing | null {
  const snapshot = (order.plan_snapshot ?? null) as Rec | null;
  if (snapshot && present(snapshot.list_price) && present(snapshot.price)) {
    const base = num(snapshot.list_price);
    const charged = num(snapshot.price);
    if (charged >= 0 && charged < base) {
      return {
        base, special: charged, effective: charged,
        savePct: base > 0 ? Math.round((1 - charged / base) * 100) : null,
      };
    }
    return { base, special: null, effective: charged, savePct: null };
  }
  const plan = (order.plan ?? null) as Rec | null;
  if (plan && present(plan.price) && present(order.amount)) {
    // Current order API: plan.price is the (current) base price and
    // order.amount is what was charged before any voucher discount,
    // so amount < base is exactly the special price checkout applied.
    const base = num(plan.price);
    const charged = num(order.amount);
    if (charged >= 0 && charged < base) {
      return {
        base, special: charged, effective: charged,
        savePct: Math.round((1 - charged / base) * 100),
      };
    }
    return { base, special: null, effective: charged, savePct: null };
  }
  return plan && present(plan.price) ? planPricing(plan) : null;
}
