# Security fix loop 2 — contract changes

## S-08 verification-first registration (BREAKING for clients)

`POST /api/auth/register` no longer returns a user or a session, for new
or duplicate emails. Both cases return the identical response:

```
201 { "status": "ok", "verification_required": true,
      "message_en": "If this email can be registered, a verification link
                     has been sent. Please verify your email, then log in.",
      "message_bn": "…" }
```

- New account: created unverified, verification link mailed (24h token).
- Duplicate email: nothing created; the existing owner is mailed a notice.
- `POST /api/auth/login` with correct credentials on an unverified
  account returns `403 email_not_verified` (only after the correct
  password, so it is not an enumeration oracle).
- `POST /api/auth/email/resend` is now public with `{email}` (generic
  response for known/unknown); it also still works authenticated.
- Completing a password reset marks the email verified (mailbox proven),
  so admin-invited users can log in after setting their password.
- Existing unverified accounts must verify (resend link) before login.
- Google sign-in is unaffected (Google-verified email).

Frontend: after register, show the generic message and route to login /
"check your inbox"; on `email_not_verified`, offer resend.

## Other behaviour changes

- Plans: effective price 0 (price **or** promo) is root-only to create,
  reach via PATCH, or activate (root activation = approval). Non-root
  duration cap 366 days. Promo must be < price. Plan creator cannot
  order their own free/promo plan. Price/promo/duration/level changes
  require step-up password confirmation and are audit-logged before/after.
- Results: `view_results` is read-only; invalidate/regrade now require
  the new `manage_results` permission (seeded by migration + seeder;
  root must grant it to exam managers).
- Subscriptions: `manage_subscriptions` holders cannot grant/extend/
  reactivate their own subscription; non-root cap 366 days per operation;
  grants route through `grantSubscription` (extension, 5-year horizon).
- Uploads: presigned PUT is 300s with signed `Content-Length`; verify is
  fail-closed, records ETag, and copies the object to a fresh key
  (rotation) so the original presign cannot overwrite verified files.
  Download is purpose-scoped and verified-only, with ETag re-check.
  Attachments are single-use claims (support/payment/avatar/question).
- Orders: expired orders accept no payment (`422 order_expired`) without
  waiting for prune; a payment submitted in time can still be approved
  after the window, with the voucher reservation held throughout.
