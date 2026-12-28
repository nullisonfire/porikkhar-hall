# Security fix loop 4 — contract changes

Closes verify4 X-1 and X-2, the zero-total combo residual, and the
`manage_admins`-only promotion nit. No migration: the zero-total
ledger reuses `free_plan_grants` (unique user+plan).

## X-1 Voucher minting (store + batch)

- **Step-up**: `POST /admin/vouchers` and `POST /admin/vouchers/batch`
  require password confirmation (`ConfirmPassword`, 15-min window or
  `current_password`), same as economics edits. Frontend follow-up:
  wire a step-up dialog for voucher create/batch (403
  `step_up_required` otherwise) and make `max_redemptions` required
  in the create form for non-root admins.
- **Full-economics audit**: `voucher.created` / `voucher.batch_created`
  are written strict (fail-closed, same transaction as the mint) with
  type, discount_type/value, plan_id, level_id, max_redemptions,
  per_user_limit, starts_at/expires_at, min/max amounts,
  allowed_email, is_active, count (batch also `voucher_ids`), plus an
  `after` snapshot. Codes/hashes are never in the audit meta.
- **Non-root bounds** (`VoucherService::assertMintAllowed`; root
  exempt — root keeps 100%/access-long/unlimited scholarship vouchers):
  - Finite usage caps mandatory on store: `max_redemptions`
    (1–1000) and `per_user_limit` (1–10) must both be set.
  - Batch: count ≤ 50 for non-root, per-code caps default 1/1, and
    count × per-code `max_redemptions` ≤ 1000. Batch now honours the
    economics fields the admin UI already sends (caps, window,
    min/max, allowed_email, is_active) instead of dropping them;
    discount batches need a positive value (percent ≤ 100).
  - Access vouchers only for plans ≤ 366 days whose effective price
    is sane (non-epsilon and ≥ ~1 BDT per 10 days, mirroring W-2).
    Unscoped access still grants the default 30 days.
  - Fixed discounts are capped at ≤ 99% of the plan's effective
    (promo-aware) price when plan-scoped — a fixed voucher can no
    longer zero an order. Unscoped/level fixed vouchers must set a
    `min_order_amount` the discount stays ≤ 99% of.
    `max_discount_amount` ceilings count toward the effective fixed
    amount.
  - Discounts deeper than 50% on a >366d plan are root-only.
- **Update mirror** (`assertUpdateAllowed`, changed-field judged so
  deactivating a root voucher still works): non-root edits cannot
  null/raise caps past the bounds, raise fixed past the cap (incl.
  via lowering `min_order_amount` / raising `max_discount_amount`),
  or reactivate a voucher beyond non-root bounds (long access,
  100%, price-zeroing fixed). Tightening caps is always allowed.
- **Redemption-side horizon** for non-root-minted vouchers (covers
  pre-policy vouchers, unscoped codes applied to long plans, and
  plans lengthened after minting): deep (>50%) discounts on >366d
  plans are `voucher_invalid`; access and zero-total grants may
  never push a scope's expiry past now + 366d, however many codes
  are stacked. Refused codes are not burned.
- Residual (documented, unchanged): `manage_vouchers` is trusted —
  a holder can still mint e.g. 99% / bounded access for an
  accomplice, now step-up, fully audited, finitely capped, and
  never redeemable by creator/editors.

## Zero-total claim ledger (combo residual)

- Every zero-total order now claims the `free_plan_grants` ledger
  (one per user per plan, ever), whether the plan is free/epsilon
  or a voucher zeroed the total (100%, fixed = price, promo+fixed
  combo). Repeat zero-total orders for the same plan fail with
  `422 zero_total_already_claimed` (`free_plan_already_claimed` when
  the plan price itself is 0); the transaction rolls back, so the
  voucher code is not burned. Paid orders are unaffected.
- Product consequence: a second scholarship renewal for the same
  plan cannot be a zero-total order — root grants the subscription
  directly or uses a paid/discounted order instead.

## X-2 Root sessions

- `GET /admin/security/sessions` hides root sessions (and their
  fingerprints) from non-root callers, including `?user_id=` filters.
- `DELETE /admin/security/sessions/{fingerprint}` refuses root
  targets for non-root callers (403), matching
  `revokeUserSessions`. Audit/security-event meta carries
  `target_role`.

## Promotion route nit

- `EnsurePermission` supports any-of keys
  (`permission:manage_students,manage_admins`).
- `PUT|PATCH /admin/users/{id}` accepts `manage_students` **or**
  `manage_admins`, so a `manage_admins`-only admin can promote. The
  controller still re-checks: role/status changes and admin/root
  targets need `manage_admins`, root targets are root-only, and
  self role/status changes are blocked.
