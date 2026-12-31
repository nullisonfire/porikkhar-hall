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
//     (all / track / selected levels, legacy level_id included)
//     + duration instead.
import { localized, num, str } from './adapters';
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

const scopeOf = (rec: Rec): string => {
  const type = resolvedScopeType(rec);
  if (type === 'track') return `track:${str(rec.track_id ?? (rec.track as Rec | null)?.id)}`;
  if (type === 'levels') return `levels:${[...levelIdsOf(rec)].sort().join(',')}`;
  return 'all';
};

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

// --- Plan scope ---------------------------------------------------------------
// Serializer contract (plan / subscription / voucher): scope_type
// 'all' | 'track' | 'levels', track_id, track {id,name_en,name_bn,slug}|null,
// level_ids[], levels [{id,name_en,name_bn,slug,track_id,track}], plus the
// legacy level/level_id. Records predating the contract (level_id only,
// null = all levels) keep working, and a subscription/voucher with no scope
// fields of its own falls back to its nested plan's scope.
export type ScopeType = 'all' | 'track' | 'levels';

/** Editor state for the scope picker (ids as strings, form-friendly). */
export interface ScopeSelection {
  scope_type: ScopeType;
  track_id: string;
  level_ids: string[];
}

export const emptyScope = (): ScopeSelection =>
  ({ scope_type: 'all', track_id: '', level_ids: [] });

const asRec = (v: unknown): Rec | null =>
  v && typeof v === 'object' && !Array.isArray(v) ? v as Rec : null;
const asRecList = (v: unknown): Rec[] =>
  Array.isArray(v) ? v.filter((x) => asRec(x)) as Rec[] : [];

/** Selected level ids: level_ids[], else levels[].id, else legacy level_id. */
export function levelIdsOf(rec: Rec): string[] {
  const ids = Array.isArray(rec.level_ids)
    ? rec.level_ids.map(str).filter(Boolean)
    : asRecList(rec.levels).map((l) => str(l.id)).filter(Boolean);
  if (ids.length) return [...new Set(ids)];
  return rec.level_id === null || rec.level_id === undefined || rec.level_id === ''
    ? [] : [str(rec.level_id)];
}

function hasOwnScope(rec: Rec): boolean {
  return ['all', 'track', 'levels'].includes(str(rec.scope_type))
    || levelIdsOf(rec).length > 0
    || rec.level_id !== undefined
    || (rec.track_id !== null && rec.track_id !== undefined && rec.track_id !== '');
}

/** Effective scope type, resolving legacy + nested-plan fallbacks. */
export function resolvedScopeType(rec: Rec): ScopeType {
  const declared = str(rec.scope_type);
  if (declared === 'all' || declared === 'track' || declared === 'levels') return declared;
  if (levelIdsOf(rec).length) return 'levels';
  if (rec.track_id !== null && rec.track_id !== undefined && rec.track_id !== '') return 'track';
  if (rec.level_id !== undefined) return 'all'; // legacy null = all levels
  const plan = asRec(rec.plan);
  return plan ? resolvedScopeType(plan) : 'all';
}

/** True when the record covers every level (student filter/badge tone). */
export const isFullScope = (rec: Rec): boolean => resolvedScopeType(rec) === 'all';

/** Prefill editor state from a plan/subscription/voucher record. */
export function scopeSelectionFromRecord(rec: Rec | null | undefined): ScopeSelection {
  if (!rec) return emptyScope();
  const source = hasOwnScope(rec) ? rec : (asRec(rec.plan) ?? rec);
  const type = resolvedScopeType(source);
  return {
    scope_type: type,
    track_id: str(source.track_id ?? asRec(source.track)?.id),
    level_ids: levelIdsOf(source),
  };
}

/** API body fields for a selection; irrelevant ids are cleared, not stale. */
export function scopePayload(sel: ScopeSelection): Rec {
  return {
    scope_type: sel.scope_type,
    track_id: sel.scope_type === 'track' && sel.track_id ? Number(sel.track_id) : null,
    level_ids: sel.scope_type === 'levels'
      ? [...new Set(sel.level_ids.filter(Boolean).map(Number))]
      : [],
  };
}

/** Which required picker is still empty, or null when submittable. */
export function scopeSelectionError(sel: ScopeSelection): 'track' | 'levels' | null {
  if (sel.scope_type === 'track' && !sel.track_id) return 'track';
  if (sel.scope_type === 'levels' && sel.level_ids.filter(Boolean).length === 0) return 'levels';
  return null;
}

const nameOf = (rec: Rec | null, locale: 'bn' | 'en'): string =>
  rec ? localized(rec, 'name', locale) || str(rec.slug) : '';

export function planLevelName(rec: Rec, locale: 'bn' | 'en'): string {
  const level = asRec(rec.level);
  if (level) {
    const name = nameOf(level, locale);
    if (name) return name;
  }
  return localized(rec, 'level_name', locale);
}

/**
 * Localized coverage label: all => caller's all-levels label; track =>
 * track name; levels grouped by track ("SSC · General + Science",
 * multi-track groups comma-listed). `oneLabel` is the fallback when a
 * scoped record carries no names to show.
 */
export function planScopeLabel(
  rec: Rec, locale: 'bn' | 'en', allLabel: string, oneLabel: string,
): string {
  const source = hasOwnScope(rec) ? rec : (asRec(rec.plan) ?? rec);
  const type = resolvedScopeType(source);
  if (type === 'all') return allLabel;
  if (type === 'track') {
    return nameOf(asRec(source.track), locale)
      || localized(source, 'track_name', locale)
      || oneLabel;
  }
  const levels = asRecList(source.levels);
  if (levels.length) {
    const ownTrack = asRec(source.track);
    const groups: { trackName: string; names: string[] }[] = [];
    const seen = new Set<string>();
    for (const level of levels) {
      const id = str(level.id);
      if (id && seen.has(id)) continue;
      seen.add(id);
      const name = nameOf(level, locale) || (id ? `#${id}` : '');
      if (!name) continue;
      const levelTrack = asRec(level.track)
        ?? (ownTrack && str(level.track_id) === str(ownTrack.id) ? ownTrack : null);
      const trackName = nameOf(levelTrack, locale);
      const group = groups.find((g) => g.trackName === trackName);
      if (group) group.names.push(name);
      else groups.push({ trackName, names: [name] });
    }
    const label = groups.map((g) => {
      const names = g.names.join(' + ');
      return g.trackName && g.trackName !== names ? `${g.trackName} · ${names}` : names;
    }).join(', ');
    if (label) return label;
  }
  const name = planLevelName(source, locale);
  if (!name) return oneLabel;
  const trackName = nameOf(asRec(asRec(source.level)?.track), locale)
    || nameOf(asRec(source.track), locale)
    || localized(source, 'track_name', locale);
  return trackName && trackName !== name ? `${trackName} · ${name}` : name;
}

/** Plan picker option: "Name — coverage" so scope is visible pre-choice. */
export function planNameWithScope(
  plan: Rec, locale: 'bn' | 'en', allLabel: string, oneLabel: string,
): string {
  const name = localized(plan, 'name', locale) || str(plan.slug) || str(plan.id);
  return `${name} — ${planScopeLabel(plan, locale, allLabel, oneLabel)}`;
}
