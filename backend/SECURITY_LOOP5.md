# Security fix loop 5 — contract changes

Closes verify5 Y-1 and Y-2. One migration
(`2026_12_28_000006_security_loop5`): sticky voucher provenance flags
`minted_by_root` / `non_root_touched`, backfilled from creator /
`updated_by` / `voucher_editors` roles. Both flags are serialized on
admin voucher payloads (and therefore in voucher audit snapshots).

## Y-1 Voucher update/reactivate = merged voucher vs mint bounds

- `VoucherService::assertUpdateAllowed` no longer judges changed
  fields in isolation. Any non-root edit that **widens** a voucher or
  **reactivates** it is judged on the **merged** voucher against the
  full non-root mint bounds (`assertMintAllowed`): finite caps
  (`max_redemptions` 1–1000, `per_user_limit` 1–10), percent ≤99
  (≤50 on >366d plans), fixed fraction (≤99% of effective price, ≤50%
  long-plan, unscoped/level fixed needs a `min_order_amount` floor the
  discount stays ≤99% of), access only for ≤366d sane-priced plans,
  `allowed_email` never self/staff.
- Widening includes: reactivation; raising/nulling either cap;
  raising `discount_value`/`max_discount_amount` (or nulling the
  ceiling); lowering/nulling `min_order_amount`; **any**
  `allowed_email` change (clearing widens the audience,
  setting/retargeting picks a beneficiary — both mint-like); opening
  the window (`starts_at` earlier/nulled, `expires_at` later/nulled).
  So staff can no longer reactivate, retarget, or extend a
  root-minted unlimited / 99.99% / long-access / floor-less-fixed
  voucher one innocent field at a time.
- Pure tightening/deactivation stays allowed even beyond bounds
  (deactivate, shrink caps/window, cut discount, add a floor/ceiling):
  staff can always mitigate a root voucher, and can tighten it into
  bounds while inactive and then reactivate it.
- Step-up unchanged and now explicitly covers allowed_email/window
  widening: every economics change requires password confirmation
  (403 `step_up_required` on a stale session).
- A no-op update is not an economics edit: it stamps no editor and
  taints no provenance. Archive-deactivation via DELETE stamps the
  editor and taints like an update.

## Y-1 Redemption provenance (creator OR any economics editor)

- Horizon/deep-discount guards (`requiresNonRootHorizon`, replacing
  creator-only `mintedByNonRoot`) apply when the creator **or any
  economics editor** is/was non-root: sticky `non_root_touched`
  (set at non-root mint/batch and on any non-root economics edit,
  including tightening/retargeting), creator/`updated_by` role, or a
  `voucher_editors` row. A root voucher retargeted/extended by staff
  is staff-shaped at redemption: no deep discount on >366d plans, no
  access/zero/epsilon grant pushing expiry past now+366d.
- `created_by = null` (legacy/seeded, or creator deleted —
  `nullOnDelete`) **fails closed**: treated as non-root unless the
  sticky `minted_by_root` flag proves root minted it (set at root
  mint/batch, and when a root economics edit leaves the voucher
  active — root endorsement) or a still-existing root creator is on
  record. Deleting the creator/editor account no longer launders
  provenance in either direction.
- Consequence: staff deactivating/tightening a root scholarship
  voucher taints it — after root reactivates it, redemption horizon
  guards apply. Root-only handling keeps the exemption.

## Y-2 Percent cap 99 and epsilon-total ledger

- Non-root percent cap is **99 exactly** (mint, batch, update,
  reactivation): 99.01–100 is root-only, since it leaves an epsilon
  total. Root keeps 100%/99.99% scholarship vouchers.
- **Epsilon totals claim the zero-total ledger** (`free_plan_grants`,
  unique user+plan) exactly like a 0 total: total <10 BDT **or**
  total <1% of the plan's list price, however reached (99% voucher,
  fixed/promo combo, epsilon-priced plan itself). Boundaries are
  strict: exactly 10 BDT (on a ≤1000 list) or exactly 1% of list is a
  normal paid total and repeats fine.
- The claim is taken at order creation (repeat epsilon orders fail
  `422 zero_total_already_claimed`, transaction rolls back, voucher
  code not burned; `free_plan_already_claimed` when the plan price
  itself is 0). Epsilon orders stay pending/payable — they are not
  auto-approved. Cancelling or prune-expiring the unpaid epsilon
  order releases the claim, and a claim held by a cancelled/expired
  unpaid order transfers to the next epsilon order (cron or not);
  payment approval re-checks the claim
  (covers pre-policy pending orders) and the non-root horizon at
  grant time, rolling back on conflict. Paid (non-epsilon) orders
  are unaffected.
- Product consequence (as with zero totals): one effectively-free
  grant per user per plan, ever — a second scholarship/epsilon
  renewal for the same plan needs a root direct grant or a
  non-epsilon paid order. Frontend follow-up: surface
  `zero_total_already_claimed` on epsilon checkouts, and cap the
  non-root percent input at 99 in the voucher form.

## Residual (documented, unchanged)

`manage_vouchers` remains trusted within bounds: a holder can still
mint e.g. 99% / bounded access for an accomplice — step-up, fully
audited, finitely capped, never redeemable by creator/editors, and
now ledger/horizon-bound at redemption.
