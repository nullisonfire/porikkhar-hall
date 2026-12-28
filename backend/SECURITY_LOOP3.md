# Security fix loop 3 — contract changes

Closes verify3 W-1..W-5; mitigates S-11 and S-14. Migration
`2026_12_28_000005_security_loop3` must run before/with this code
(`vouchers.updated_by`, `voucher_editors`,
`subscription_plans.updated_by`, `plan_economics_editors`,
`payments.sender_mismatch/sender_flag_reason`).

## W-1 Voucher editor self-dealing

- Every voucher edit stamps `updated_by` and records the editor in
  `voucher_editors`. Creator **or any editor** cannot redeem or order
  with the voucher (`422 voucher_invalid`, constant shape; root
  exempt). A later edit by someone else does not launder eligibility.
- Economics changes (discount_value, allowed_email, caps,
  min/max amounts, window, is_active) require step-up password
  confirmation and are audit-logged strict (fail-closed) with
  before/after + changed_fields.
- Non-root cannot create/raise/batch a percent voucher to 100%, nor
  set `allowed_email` to their own or any staff email (root-only).
  Judged on fields actually changed, so staff can still deactivate a
  root-minted 100% voucher.
- Voucher `type`, `discount_type`, `plan_id`, `level_id` are
  immutable after minting (`422 voucher_scope_immutable` on change):
  an access voucher can never be widened to another plan/level.
  Caps/window widening is step-up + audited + editor-barred.
- Residual: `manage_vouchers` remains a trusted permission — a holder
  can still mint e.g. 99% (or an equivalent fixed amount) for an
  accomplice. That is now step-up, before/after audited, and never
  redeemable by creator/editors.

## W-2 Epsilon-price plans

- Effective price (price or promo) below **10 BDT** or below **1% of
  list price** is treated as free: root-only to create, reach via
  PATCH, activate, or change economics of. Non-sensitive edits
  (name/description) of an existing free/epsilon plan stay allowed.
- Duration/price sanity for non-root: effective price must be at
  least ~1 BDT per 10 days (366d ⇒ ≥36.6 BDT); duration cap 366d
  unchanged.
- Plan edits stamp `updated_by`; anyone who changed price/promo/
  duration/level is recorded in `plan_economics_editors` and cannot
  order that plan at all (`422 plan_creator_self_order_forbidden`).
  Creator still cannot order own free/epsilon/promo plan; a name-only
  editor may buy at full price.

## W-3 Subscription cumulative horizon

- Non-root grant/extend/reactivate: the **resulting** expiry may
  never exceed **now + 366 days** for that subscription scope,
  regardless of operation count or grantor (reciprocal pairs
  included) — `403 subscription_horizon_cap`. Per-operation 366d cap
  and self-grant block unchanged. Root keeps the 5-year horizon.
- Grant audit meta now includes resulting `expires_at`.
- Note: horizons are per subscription scope (level); a user can hold
  366d on separate levels. Extending a root-granted long subscription
  is root-only in effect, since any non-root extension would land
  beyond the horizon.

## W-4 Upload verify copy race

- Verify requires **dest ETag === source ETag** (plus size/type)
  after the rotation copy, fail-closed: mismatch rejects the
  attachment, deletes the swapped dest object, and audits
  `attachment.integrity_failed` (stage `verify_copy_etag_mismatch`).
- On success the original key is deleted (signed DELETE, best-effort)
  so the uploader's presigned PUT leaves no second addressable copy.

## W-5 Force-logout scope

- `manage_students` alone can force-logout students only. Admin
  targets need `manage_admins`; root targets remain root-only.

## S-11 Harvesting mitigation (partial by design)

- Practice/adhoc/drill/retry attempt creation is DB-capped per user:
  **40/hour, 150/day, 8000 distinct questions exposed/day**
  (`429 attempt_rate_limited`). Crossing half the hourly/exposure
  rate records a deduped `attempt_harvesting_anomaly` security event;
  hitting a cap records `attempt_rate_limited`. Scheduled/model exam
  starts are exempt (attempt_limit + window bound them; practice
  volume must not lock a student out of a live exam).
  `retry-incorrect` also gained the `throttle:exam-start` middleware.
- Residual (accepted): an entitled student can still harvest slowly
  within caps — practice reveal is a product feature — and
  multi-account harvesting is only slowed/detected, not eliminated.
  Admins should review `attempt_harvesting_anomaly` events.

## S-14 TxID sender soft-binding

- When the account has a phone and the payment claims a
  `sender_number`, numbers are compared after BD normalization
  (+8801…/8801…/01… equivalent). A mismatch does **not** reject the
  payment (family members pay legitimately): it sets
  `sender_mismatch=true`, `sender_flag_reason=sender_number_mismatch`,
  records a `payment_sender_mismatch` security event, is surfaced in
  admin payment lists/serializers, requires step-up to approve, and
  is carried into the approval audit meta. Missing sender/phone is
  not flagged (nothing to bind).
- Residual: sender number is self-claimed, so this binds careless/
  stolen-TxID claims to review, not to proof; receiving-account
  binding still depends on admin checking the provider statement.
