// Pure partitioning/selection logic for announcement surfaces and the
// policy-acceptance modal (unit-tested without rendering).
import { str } from './adapters';
import type { Rec } from './adapters';

export type AnnounceType = 'banner' | 'modal' | 'ticker';

export const announceType = (a: Rec): AnnounceType => {
  const t = str(a.type ?? a.display_type);
  return t === 'modal' || t === 'ticker' ? t : 'banner';
};

export interface AnnounceQueues {
  banner: Rec[]; modal: Rec[]; ticker: Rec[];
}

/** Split visible announcements into per-type queues. Dismissed (server
 *  is_dismissed or local set) and expired rows never surface; important
 *  items lead their queue, server order otherwise preserved. */
export function partitionAnnouncements(
  items: Rec[], dismissed: ReadonlySet<string> = new Set(), nowMs = Date.now(),
): AnnounceQueues {
  const queues: AnnounceQueues = { banner: [], modal: [], ticker: [] };
  for (const a of items) {
    if (a.is_dismissed === true) continue;
    if (dismissed.has(str(a.id))) continue;
    const ends = str(a.ends_at);
    if (ends && !Number.isNaN(Date.parse(ends)) && Date.parse(ends) <= nowMs) continue;
    queues[announceType(a)].push(a);
  }
  for (const q of Object.values(queues)) {
    q.sort((x: Rec, y: Rec) => Number(y.is_important === true) - Number(x.is_important === true));
  }
  return queues;
}

export const POLICY_ORDER = ['terms', 'privacy', 'refund'] as const;

export function sortPolicies(rows: Rec[]): Rec[] {
  const rank = (k: string) => {
    const i = (POLICY_ORDER as readonly string[]).indexOf(k);
    return i === -1 ? POLICY_ORDER.length : i;
  };
  return [...rows].sort((a, b) => rank(str(a.kind)) - rank(str(b.kind)));
}

/** Policies still needing acceptance at their current version. A version
 *  bump publishes a new row with accepted=false, so this re-triggers. */
export function pendingPolicies(rows: Rec[]): Rec[] {
  return sortPolicies(rows).filter(
    (r) => r.requires_acceptance === true && r.accepted !== true);
}
