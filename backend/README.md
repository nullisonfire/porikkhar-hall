<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

---

## Porikkhar Hall backend notes

Laravel 13 API for Porikkhar Hall (MCQ exam platform). Runs on shared
cPanel hosting: PHP + MySQL/MariaDB, no daemons, no root.

### Auth model: session cookie, no Sanctum

The API is **stateful**: `bootstrap/app.php` appends the classic web
session stack (`EncryptCookies`, `AddQueuedCookiesToResponse`,
`StartSession`, `VerifyCsrfToken`) plus `RequestId`, `SecurityHeaders`
and `EnsureAccountActive` to the `api` middleware group. Auth is the
`web` guard; there are no bearer tokens.

Client flow:

1. `GET /api/csrf-cookie` → `{ "csrf_token": "..." }` (also sets the
   session and `XSRF-TOKEN` cookies).
2. Send the token as `X-CSRF-TOKEN` on every mutating request
   (or echo the `XSRF-TOKEN` cookie as `X-XSRF-TOKEN`).
3. `POST /api/auth/register` / `POST /api/auth/login` establish the
   session (regenerated on login); `GET /api/auth/me` returns the user;
   `POST /api/auth/logout` invalidates the session.

Passwords are hashed with the driver from `config/hashing.php`
(**argon2id**). Suspended/banned accounts are rejected at login and cut
off mid-session by `EnsureAccountActive` (logout stays reachable).

### Error envelope

Every `api/*` error is typed and bilingual, with no stack traces:

```json
{ "error": { "code": "validation_failed", "message_en": "...",
             "message_bn": "...", "request_id": "...", "errors": { } } }
```

Throw `App\Exceptions\ApiException($code, $status, $en, $bn)` or use
`App\Support\ApiError::abort(...)` anywhere in API code. Validation
failures are `422 validation_failed` with an `errors` field; auth is
`401 unauthenticated`, RBAC is `403 forbidden`, restricted accounts are
`403 account_restricted`, CSRF mismatch is `419 csrf_mismatch`.

### RBAC

Route middleware `permission:<key>` (e.g. `permission:manage_questions`):
guests get 401, `root` bypasses, other users need
`User::hasPermission($key)`. Admin user serialization includes the
effective `permissions` array (root: all keys, or `["*"]` before the
permissions table is seeded).

### Optional integrations (env-gated)

| Env | Behaviour when unset | Behaviour when set |
| --- | --- | --- |
| `TURNSTILE_SECRET` | Turnstile check skipped (local dev) | Register/login require a valid `cf-turnstile-response`; verification **fails closed** |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | Google routes return `501 google_not_configured` | Hand-rolled OIDC auth-code flow with state + PKCE; requires `email_verified`; links/creates the user by verified email |
| `GOOGLE_REDIRECT_URI` | Defaults to `{APP_URL}/api/auth/google/callback` | Used verbatim in the OAuth flow (must match Google console) |
| `FRONTEND_URL` | Password-reset mail contains the raw token; Google callback returns JSON | Reset mail links to `{FRONTEND_URL}/reset-password?...`; Google callback redirects to `{FRONTEND_URL}/?auth=google` |

Password reset: `POST /api/auth/password/forgot` always returns the same
generic 200 (no account enumeration); only a SHA-256 hash of the token is
stored in `password_reset_tokens`, valid 60 minutes, single use, compared
with `hash_equals`. Mail goes through the configured mailer (`log` driver
in local dev).

### Endpoints (Part B)

- `GET /api/health` → `{ "status": "ok" }`
- `GET /api/csrf-cookie`, `POST /api/auth/register|login|logout`,
  `GET /api/auth/me`, `POST /api/auth/password/forgot|reset`,
  `GET /api/auth/google/redirect|callback`
  (register/login/forgot/reset throttled `5,1`)
- Public catalog (active only, `per_page` capped at 50,
  `Cache-Control: public, max-age=300`, never answers):
  `GET /api/catalog/tracks|levels?track_id|subjects?level_id|chapters?subject_id|plans|announcements`
- Admin (auth + active + permission): CRUD
  `/api/admin/tracks|levels|subjects|chapters`
  (`manage_tracks|manage_levels|manage_subjects|manage_chapters`),
  CRUD `/api/admin/questions` (`manage_questions`) and
  `POST /api/admin/questions/import` (`import_questions`, JSON
  `{ "questions": [...] }`, max 500, all-or-nothing). Admin question
  serialization includes `is_correct` — never reuse it for students.
  Admin mutations are audit-logged when the `AuditLog` model exists.

Exam/commerce/support routes are appended by Part C below the marker at
the end of `routes/api.php`.

### Exam / commerce / support / upload endpoints

- Exam: `POST|GET /api/exams/attempts[/{id}]`,
  `POST .../autosave|submit|abandon|retry-incorrect`,
  `GET /api/exams/history`, `GET|POST|DELETE /api/favourites[/{question}]`,
  `POST /api/questions/{id}/report`. Pre-grade payloads never contain
  `is_correct`/explanations/correct numeric answers; scoring is
  server-side (exact set for multiple-choice, negative marking,
  idempotent submit, server deadline, single active attempt).
- Commerce: `POST|GET /api/orders`, `GET /api/orders/{public_code}`,
  `POST /api/orders/{public_code}/payments`, `POST /api/vouchers/redeem`,
  admin `GET /api/admin/orders`, `POST /api/admin/payments/{id}/approve|reject`,
  `POST|GET /api/admin/vouchers`. Server is price authority; voucher codes
  are stored SHA-256-hashed only; payment `(method, transaction_id)` unique.
- Support: `POST|GET /api/support/conversations`,
  `GET /api/support/conversations/{id}`,
  `POST|GET .../messages` (`?since_id=` polling),
  `POST /api/support/chat-token` (short-lived HMAC token for the Cloudflare
  Durable Object relay; `501 chat_not_configured` when
  `CHAT_RELAY_SECRET` is unset). Ownership failures return 404.
- Uploads: `POST /api/uploads/presign`, `POST /api/uploads/{id}/verify`.
  Manual AWS SigV4 presigned PUT to Cloudflare R2 (600s, server-chosen key,
  purpose/content-type/size allowlists); `501 storage_not_configured` when
  R2 env is unset.

### Run / test / deploy

```bash
cp .env.example .env   # fill MySQL + secrets; never commit .env
composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
SEED_ROOT_EMAIL=... SEED_ROOT_PASSWORD=... php artisan db:seed --force
php artisan config:cache && php artisan route:cache
php vendor/bin/phpunit  # SQLite in-memory; 92 tests
```

Shared cPanel: point the domain/subdomain document root at `backend/public`
(or symlink), PHP 8.3+ (8.5 on the target host), MySQL/MariaDB database +
user created in cPanel, cron every minute for
`php artisan schedule:run` and short queue runs
(`php artisan queue:work --stop-when-empty`). Serve the SPA separately
behind Cloudflare; same-site cookie auth requires the API and SPA to share
a registrable domain (e.g. `porikkharhall.com` + `api.porikkharhall.com`)
with `SESSION_DOMAIN=.porikkharhall.com`, `SESSION_SECURE_COOKIE=true`.

### Completion slice endpoints (student + admin operations)

All user-facing messages are bilingual (`message_en`/`message_bn`);
422 validation errors carry `errors` (en) + `errors_bn`. Notification and
announcement payloads carry `title_en/title_bn/body_en/body_bn`.

- Student: `GET /api/notifications?unread=1`,
  `POST /api/notifications/{id}/read`, `POST /api/notifications/read-all`,
  `GET /api/announcements` (targeted: all / my role / my subscribed level),
  `GET /api/subscriptions`, `GET /api/payment-accounts` (active only),
  `GET /api/analytics/summary` (aggregate SQL: totals, avg %, accuracy,
  by-subject, daily last 14 days, streak),
  `PUT|PATCH /api/profile`, `POST /api/auth/password/change`
  (current password required; other sessions revoked),
  `GET /api/auth/sessions`, `DELETE /api/auth/sessions/{id}`,
  `POST /api/auth/sessions/revoke-others`.
  Attempt history/favourites already existed
  (`GET /api/exams/history`, `GET /api/favourites` — no answers).
  Autosave now persists `current_index` (clamped server-side).
- Catalog scale: `GET /api/catalog/tree` (active
  tracks>levels>subjects>chapters in one payload);
  tracks/levels/subjects `per_page` cap raised to 200.
  Leaderboard best-per-student is ranked in SQL (`ROW_NUMBER()` window,
  MySQL 8+/MariaDB 10.2+/SQLite), paginated, display name only.
- Support broadcast: on message creation Laravel POSTs the persisted
  `message.created` event to `{CHAT_RELAY_URL}/internal/broadcast/{id}`
  (plus `inbox.new_message` to `/internal/broadcast/inbox` for student
  messages), signed `X-PH-Timestamp` + `X-PH-Signature`
  = base64url(HMAC-SHA256(`CHAT_INTERNAL_SECRET`, `"{ts}.{raw body}"`)).
  Failure only logs — the send never fails; polling recovers. Unset
  `CHAT_RELAY_URL`/`CHAT_INTERNAL_SECRET` = polling-only. Connect tokens
  use `CHAT_TOKEN_SECRET` (legacy `CHAT_RELAY_SECRET` fallback) — a
  different secret from the internal one.
- Admin (permission-gated, audit-logged): `GET /api/admin/dashboard`
  (`view_analytics`), users list/search/show/update
  (`manage_students`; role/status changes also need `manage_admins`,
  no self role/status change, only root manages root, final active root
  protected, restriction revokes sessions),
  `GET /api/admin/permissions`, `GET|PUT /api/admin/users/{id}/permissions`
  (`manage_permissions`), plans CRUD (`manage_plans`, in-use plan
  deactivates instead of deleting), payment-accounts CRUD
  (`manage_payment_accounts`), `GET /api/admin/payments?status=`
  (`view_orders`; approve/reject pre-existing),
  voucher show/update/delete (`manage_vouchers`; code shown once at
  creation only, hash never exposed, redeemed voucher deactivates),
  announcements CRUD (`manage_announcements`, bilingual fields required,
  `target_type` all|role|level), question-reports list/resolve
  (`manage_reports`), support inbox list/assign/close/reopen
  (`manage_support`; assignee must hold `manage_support`),
  settings list/show/update (`manage_settings`; secret-like values
  redacted in audit meta), `GET /api/admin/audit-logs`
  (`view_audit_logs`).


## Slice D control plane + security hardening (2026-12-28)

268 API routes (was 136). All eight formerly-dead permissions now gate real
endpoints: `view_results`, `manage_policies`, `manage_backups`,
`manage_email`, `manage_subscriptions`, `manage_maintenance`,
`manage_security`, `manage_content` (proof:
`test_every_seeded_permission_gates_a_route` + route×permission sweep).

Surfaces: public `/site` + `/public/settings` (branding/landing CMS from
typed `system_settings` registry — settings are actually read: maintenance,
registration/google/support/voucher/leaderboard/practice/question-bank/
contact/AI feature flags, exam defaults), `/feature-flags`,
`/content-blocks`, `/policies` + acceptance gate, `/contact` inbox,
email center (templates/logs/test/send/broadcast, queued + logged) +
email verification, admin subscriptions/results (invalidate/regrade),
security center (events, login attempts, IP block/allow CIDR, hijack
reports, session revoke by HMAC fingerprint, client errors), ops
(health detail, cache clear/version, encrypted backups, failed jobs by
UUID, deep analytics, root-only typed-confirmation platform reset),
CSV exports (formula-injection guarded), AI import (Gemini, flag-gated,
501 unconfigured, human-approve drafts, import history), learning
(dashboard, wrong-questions + drill, entitled question bank, eligible
count, practice-check), catalog detail counts, sitemap/robots.

Scheduler (`routes/console.php`, one cPanel cron minute): queue bursts
(`--stop-when-empty --memory=128 --timeout=50`) + heartbeat job, expire
attempts, warm cache, prune tokens/orders/reservations, daily encrypted
backup, subscription expiry notices. Backups are Crypt-encrypted at rest
(`.sql.enc`, APP_KEY); admin download decrypts local copies; escrow
APP_KEY or backups are unrecoverable. Re-seeding never overwrites
admin-edited catalog/plans/questions (`firstOrCreate`); production root
seeding requires `SEED_ROOT_ALLOW=1` once.

Security (upgrade-security + reaudit union): free-plan one-claim ledger,
database sessions enforced in production boot, permission-takeover and
demotion stripping, reset/Google session+password invalidation,
per-email+IP rate limits + trusted-proxy allowlist, generic register,
scheduled-exam pool/abandon/review-withholding, favourites entitlement,
payment claims (canonical TxID, double-approve block), voucher
reservations, upload purpose/quota/content verify, settings secret
redaction, targeted-announcement leak, masked money audit + creator
self-dealing blocks, final-root locking. Known residuals: registration
success/failure remains distinguishable (auto-login contract; generic
duplicate + Turnstile + throttles mitigate), broad access vouchers can
still be minted by `manage_vouchers` holders (creator cannot redeem),
frontend chat-token-in-URL / Cloudflare relay single-use / CI pinning are
coordinator-owned.
