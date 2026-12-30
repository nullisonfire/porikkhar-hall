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
