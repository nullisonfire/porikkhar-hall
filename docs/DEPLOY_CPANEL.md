# Deploying Porikkhar Hall on shared cPanel

Runbook for the one supported layout. Host facts confirmed 2026-12-27:
PHP 8.5, cron available, SSH limited to the user account (no root),
Node.js available. Everything below uses only the user account; no daemons.
Staging/test env: `https://mytube.sectester.xyz` (cPanel account
`easysite@s12636`). Production target: `https://porikkharhall.com`.

## Layout on the host (exactly this — no alternatives)

```
~/porikkhar-hall/            git checkout (deploy by tag, see Releases)
  backend/                   Laravel API; .env lives here (600, never in git)
    public/                  ← domain document root points HERE
      .htaccess              tracked: DirectoryIndex index.html index.php,
                             /api/* → index.php, SPA fallback, cache +
                             security headers (see file header)
      index.php              tracked Laravel front controller
      index.html, assets/,   SPA build artifacts copied from frontend/dist
      favicon-*.png, …       at deploy time — gitignored, never committed
  frontend/                  React SPA source (built, then dist copied in)
  cloudflare/                Durable Objects chat relay (deployed separately
                             with Wrangler from a dev machine, not on cPanel)
```

MySQL/MariaDB database + user are created in cPanel → MySQL Databases.
The SPA and API are same-origin (`VITE_API_BASE=/api`, build-time only —
changing it requires a frontend rebuild).

## Releases: tags + CHANGELOG

- Every production deploy is a **git tag** (`vX.Y.Z`, semver), never a
  floating `git pull` of `main`. Record the tag + commit in
  `CHANGELOG.md` (repo root) under the release heading before tagging.
- Rollback = check out the previous tag (+ DB restore if migrations ran).
- Flow: CI green on the commit → deploy to staging (`mytube.sectester.xyz`)
  → verify checklist → tag → deploy the same tag to production.

## Environment variables (production checklist)

Copy `backend/.env.example` to `backend/.env` on first install and fill in.
On updates, diff `.env.example` against `.env` for **new names**; never
overwrite `.env`. After any `.env` edit: `php artisan config:cache`
(stale config cache silently ignores edits — this has bitten us).

| Name | Production guidance |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false`. The app **refuses to boot** in production with `APP_DEBUG=true`. |
| `APP_KEY` | `php artisan key:generate` once. Escrow it off-host: backups are encrypted with it (see Backups). Rotating it invalidates sessions/cookies and old backups. |
| `APP_URL` / `FRONTEND_URL` | `https://porikkharhall.com` (staging: the staging origin). |
| `DB_*` | cPanel MySQL database/user/password. |
| `SESSION_DRIVER` | **`database`** (boot refuses `cookie` in production — cookie sessions cannot be revoked on ban/reset/force-logout). |
| `SESSION_SECURE_COOKIE` | `true`. `SESSION_DOMAIN`: leave `null` same-origin; set `.porikkharhall.com` only if the SPA moves to a subdomain. |
| `SESSION_ABSOLUTE_LIFETIME` / `SESSION_ADMIN_ABSOLUTE_LIFETIME` | Absolute caps in minutes (defaults 720 / 480). |
| `QUEUE_CONNECTION` / `CACHE_STORE` | `database` / `database` (no daemon; cron runs queue bursts). Never `sync` in production. |
| `LOG_CHANNEL` / `LOG_LEVEL` | `daily` (rotation, `LOG_DAILY_DAYS` files, default 14) / `warning`. `debug` fills the shared-hosting quota and leaks detail. |
| `MAIL_*` | cPanel mailbox or free SMTP; `MAIL_FROM_ADDRESS` on the site domain (SPF/DKIM in cPanel → Email Deliverability). |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` / `GOOGLE_REDIRECT_URI` | OAuth client; redirect URI must be `https://<domain>/api/auth/google/callback` and registered in Google Cloud Console. |
| `R2_*` | Private R2 bucket (uploads + backups). Bucket CORS: site origins only (staging `https://mytube.sectester.xyz` + production), PUT/GET/HEAD, `content-type`, expose `etag` — exact JSON in cloudflare/README.md §2.2. Keep bucket private; avatars display via signed URL unless `R2_PUBLIC_URL` set (§2.2a). After `.env` edits: `php artisan config:cache`. |
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` | Production boot **fails without the secret** unless `TURNSTILE_OPT_OUT=1` is set deliberately (not recommended). Add every hostname (staging + production) in the Turnstile widget config. |
| `TRUSTED_PROXIES` | Cloudflare IP ranges **only if** the origin is locked to Cloudflare (see Origin lock). Never `*` — clients could spoof `X-Forwarded-For` and bypass rate limits. Empty = trust none. ⚠️ **Required for session IP binding:** behind Cloudflare without this, every request appears to come from a Cloudflare edge IP, so IP-change logout either never fires or fires for everyone when the edge IP rotates. Set it to Cloudflare's published ranges (origin locked first), then verify in admin → Security that session IPs are real client IPs. |
| `CHAT_RELAY_URL` | Deployed Worker URL (e.g. `https://porikkhar-hall-chat.<account>.workers.dev`). Unset = support chat falls back to polling only. |
| `CHAT_TOKEN_SECRET` / `CHAT_INTERNAL_SECRET` | Two **different** long random values. Must match the Worker's secrets (`wrangler secret put …`). `CHAT_RELAY_SECRET` is a legacy fallback for the token secret — leave blank once the new pair is set. |
| `GEMINI_API_KEY` / `GEMINI_MODEL` | Optional AI question import; unset = feature returns `501 ai_not_configured`. |
| `UPSTASH_REDIS_REST_URL` / `UPSTASH_REDIS_REST_TOKEN` | Optional free Redis REST for rate limiting/cache. |
| `SEED_ROOT_*` / `SEED_ROOT_ALLOW` | First install only (see below). Blank/remove after bootstrap. |
| `HASH_DRIVER` etc. | Keep argon2id defaults from the template. |

Known template gaps (backend-owned, tracked in `docs/UPGRADE_GAPS.md`):
no `APP_TIMEZONE` name — `config/app.php` is hardcoded `UTC`, so scheduler
times below are UTC (02:30 UTC = 08:30 Asia/Dhaka). `VITE_APP_NAME` in the
backend template is stray; the frontend only reads `VITE_API_BASE`.

## First install

```bash
# 1. Clone at the release tag, install backend deps
cd ~ && git clone <repo> porikkhar-hall && cd porikkhar-hall
git checkout <tag>
cd backend && composer install --no-dev --optimize-autoloader --no-interaction
# (if Composer is absent on the host, upload vendor/ built locally with the
#  same PHP minor version; never upload a dev .env)

# 2. Create MySQL DB/user in cPanel, then configure
cp .env.example .env && chmod 600 .env   # fill per the table above
php artisan key:generate

# 3. Migrate + seed (FIRST INSTALL ONLY — full seed, with root bootstrap)
#    Set SEED_ROOT_EMAIL / SEED_ROOT_PASSWORD (>=12 chars) and, in
#    production, SEED_ROOT_ALLOW=1 in .env first.
php artisan migrate --force
php artisan db:seed --force
#    Then IMMEDIATELY blank SEED_ROOT_PASSWORD, remove SEED_ROOT_ALLOW,
#    and re-run config:cache. Log in as root and change the password.

# 4. Frontend build + copy into the docroot
cd ~/porikkhar-hall/frontend && npm ci && npm run build
rsync -a --exclude sitemap.xml --exclude robots.txt \
  dist/ ~/porikkhar-hall/backend/public/
grep -q "DirectoryIndex index.html" ~/porikkhar-hall/backend/public/.htaccess

# 5. Caches, permissions, cron (below)
cd ~/porikkhar-hall/backend
php artisan config:cache && php artisan route:cache && php artisan view:cache
chmod -R ug+rwX storage bootstrap/cache && chmod 600 .env
```

Point the domain document root at `~/porikkhar-hall/backend/public`
(cPanel → Domains). Do not also copy anything into `public_html`.

## Cron (exactly one line)

cPanel → Cron Jobs, every minute:

```
* * * * * cd ~/porikkhar-hall/backend && php artisan schedule:run >> ~/porikkhar-hall/backend/storage/logs/cron.log 2>&1
```

Log to a file, not `/dev/null` — a dead cron otherwise fails silently
(attempts never expire, mail stalls). The scheduler (`routes/console.php`,
all `withoutOverlapping`, times UTC) runs: queue bursts every minute
(`queue:work --stop-when-empty --max-time=55 --tries=3`), attempt expiry
every 5 min, cache warm + scheduler heartbeat hourly, prune daily 02:30,
daily backup 03:00, subscription notices 08:00.

Verify: `php artisan schedule:list`, then watch `storage/logs/cron.log`
and the admin ops health page (queue depth, failed jobs, heartbeats).
Rotate `cron.log` monthly (it is not covered by Laravel's daily channel):
`mv storage/logs/cron.log storage/logs/cron.log.1` is safe; cron recreates it.

## Update sequence (staging first, then production)

Run in a low-traffic window. Replace `<tag>` / `<domain>`.

```bash
# 0. Pre-flight: CI green on the exact commit (backend, frontend,
#    cloudflare, smoke, MySQL jobs) and staging verified on this tag.

# 1. Snapshot current state + BACKUP BEFORE MIGRATE (mandatory)
cd ~/porikkhar-hall && git rev-parse --short HEAD   # note for rollback
cd backend
php artisan ph:daily-backup
php artisan tinker --execute="echo App\Models\Backup::latest()->value('status'),PHP_EOL;"
#    MUST print: completed. If metadata_only/failed: STOP — take a cPanel
#    MySQL backup (cPanel → Backup) and verify the download before continuing.
cp .env ~/env-backup-$(date +%F).txt && chmod 600 ~/env-backup-$(date +%F).txt

# 2. Maintenance mode
php artisan down --retry=60 --secret="<random-word>"   # bypass: /<random-word>

# 3. Check out the release tag (not floating main)
cd ~/porikkhar-hall && git fetch --tags && git checkout <tag>
git status --short    # must be clean except gitignored dist artifacts

# 4. Backend deps + env review (new names from .env.example)
cd backend
composer install --no-dev --optimize-autoloader --no-interaction
php artisan config:clear && php artisan route:clear && php artisan view:clear

# 5. Migrate. Before a release that adds unique indexes, run the duplicate
#    checks in "Migration safety" below; index creation fails on duplicates.
php artisan migrate --force
php artisan migrate:status | tail -5    # all Ran

# 6. Seeders: PERMISSIONS ONLY on a live site.
php artisan db:seed --class=PermissionSeeder --force
#    NEVER full `db:seed` on a site with real data: CatalogSeeder
#    updateOrCreate overwrites admin edits (plan prices, seeded questions)
#    and resurrects deactivated seeded rows.

# 7. Frontend build + copy. rsync WITHOUT --delete: previous hashed assets
#    stay one release so open tabs / cached shells never 404. Prune old
#    hashes weekly. Exclude sitemap.xml/robots.txt (Laravel serves both).
cd ~/porikkhar-hall/frontend && npm ci && npm run build
rsync -a --exclude sitemap.xml --exclude robots.txt \
  dist/ ~/porikkhar-hall/backend/public/
grep -q "DirectoryIndex index.html" ~/porikkhar-hall/backend/public/.htaccess \
  || { echo "htaccess broken — restore from git"; git -C ~/porikkhar-hall checkout -- backend/public/.htaccess; }

# 8. Caches + queue + permissions
cd ~/porikkhar-hall/backend
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
chmod -R ug+rwX storage bootstrap/cache && chmod 600 .env

# 9. Up + verify (checklist below), then purge Cloudflare cache
php artisan up
```

### Verify after every deploy

```bash
curl -s https://<domain>/api/health; echo                 # {"status":"ok",…}
curl -s https://<domain>/ | grep -i '<title>'            # Bangla title (SPA shell)
curl -s -o /dev/null -w '%{http_code}\n' https://<domain>/dashboard   # 200 SPA deep route
curl -s https://<domain>/api/catalog/tracks | head -c 200; echo
curl -sI https://<domain>/ | grep -i cache-control        # no-cache on index.html
```

Browser: root login → admin console loads; student register → free exam →
submit → score; support message round-trip (chat relay or polling);
admin → ops health all green; no stack traces anywhere (`APP_DEBUG=false`).

### Rollback

```bash
cd ~/porikkhar-hall/backend && php artisan down
cd ~/porikkhar-hall && git checkout <previous-tag>
cd backend && composer install --no-dev --optimize-autoloader --no-interaction
# Restore the DB from the step-1 backup (see Restore runbook).
# Do NOT use migrate:rollback as the first resort: down() drops the
# control-plane tables = data loss.
# Re-copy the previous frontend dist (kept hashed assets make this mostly
# index.html; rebuild from the previous tag if unsure).
php artisan config:cache && php artisan route:cache && php artisan queue:restart
php artisan up
curl -s https://<domain>/api/health; echo
```

## Migration safety (shared MySQL)

- Long `ALTER`s lock tables on shared MySQL (no online-DDL guarantee):
  migrate in a low-traffic window with maintenance mode on.
- Unique-index releases: check for duplicates first, e.g. for
  orders/attempts idempotency and payments TxID:
  ```sql
  SELECT user_id, idempotency_key, COUNT(*) c FROM orders
   WHERE idempotency_key IS NOT NULL GROUP BY 1,2 HAVING c>1;
  SELECT method, transaction_id, COUNT(*) c FROM payments
   GROUP BY 1,2 HAVING c>1;
  ```
  Dedupe (keep the earliest/approved row) before migrating.
- CI runs migrations + the test suite against MySQL 8 (`backend-mysql`
  job) as well as SQLite, so MySQL-specific failures surface pre-deploy.

## Staging → production promotion

1. Deploy the tag to staging with the update sequence; run the verify
   checklist against `mytube.sectester.xyz` (staging `.env` differs only in
   `APP_URL`/`FRONTEND_URL`/`GOOGLE_REDIRECT_URI`/DB/mail/chat secrets).
2. Exercise: register/login/Google, exam submit+score, order+payment
   approve, voucher, support chat, admin ops health, backup create.
3. Only then run the same sequence on production with production values.
   Never copy staging `.env`, DB, or `SEED_ROOT_*` to production.

## Production domain move (e.g. staging → porikkharhall.com)

- [ ] DNS: domain + `www` proxied through Cloudflare; document root →
      `backend/public`; AutoSSL/HTTPS on; Cloudflare Always-HTTPS.
- [ ] `.env`: `APP_URL`, `FRONTEND_URL`, `MAIL_FROM_ADDRESS`/SMTP host,
      `SESSION_DOMAIN` (if subdomain SPA), then `config:cache`.
- [ ] Google Cloud Console: add `https://porikkharhall.com/api/auth/google/callback`
      to the OAuth client's redirect URIs.
- [ ] Turnstile widget: add `porikkharhall.com` (+ `www`) hostnames.
- [ ] Chat relay: add the origin to `ALLOWED_ORIGINS` in
      `cloudflare/wrangler.toml`, `wrangler deploy`; confirm
      `CHAT_TOKEN_SECRET`/`CHAT_INTERNAL_SECRET` match backend `.env`.
- [ ] R2 bucket CORS: replace staging origin with the production origin.
- [ ] Cloudflare cache rules (below) + purge everything once.
- [ ] Uptime monitor + alert email pointed at the new domain.
- [ ] Verify checklist on the new domain; keep staging running until
      production passes, then decommission or keep as staging.

## Cloudflare (DNS, cache, R2, chat relay)

- Cache rules — allowlist only:
  - Cache: `/assets/*` (hashed, immutable) and public catalog GETs
    (`/api/catalog/*`, `/api/site`, `/api/feature-flags`) respecting origin
    `Cache-Control`.
  - Bypass: everything else, especially `/api/*` authenticated, exam,
    order, payment, support and admin responses. Never cache those.
  - After each deploy purge `index.html` + catalog (or purge everything;
    hashed assets re-cache instantly).
- R2: private bucket; Laravel issues presigned PUT/GET URLs. CORS = site
  origin, PUT/GET only. Enable bucket versioning/lifecycle if available —
  receipts/attachments have no other copy.
- Chat relay: deploy `cloudflare/` with Wrangler from a dev machine
  (`cd cloudflare && npm ci && npm test && npx wrangler deploy`);
  secrets via `wrangler secret put CHAT_TOKEN_SECRET` /
  `CHAT_INTERNAL_SECRET`, matching backend `.env` exactly.
- Origin lock (before setting `TRUSTED_PROXIES` to Cloudflare ranges):
  restrict origin HTTP access to Cloudflare IPs (.htaccess `Require ip`
  with Cloudflare's published ranges, kept current) or Authenticated
  Origin Pulls; only then trust `X-Forwarded-For`. Verify rate limits see
  real client IPs, not the Cloudflare edge or a spoofable header.

## Release notes: maintenance / branding / policies / session binding (2026-12-29)

- Migrations in this batch: `2026_12_29_000002_session_binding_columns`
  (sessions.device_label/bound_ip) and
  `2026_12_29_000003_ensure_core_policies` (seeds published
  terms/privacy/refund if missing). Run `php artisan migrate --force`
  before deploying the frontend; both are additive.
- Maintenance mode (admin/root → Maintenance): while active, students
  and guests see only the full-screen maintenance screen (message
  bn/en + live countdown to the end time, auto-reload when it lifts;
  no end time = "coming back soon"). The only reachable frontend route
  is `/login` for staff sign-in; student login is rejected with
  `503 maintenance_mode`. Admin/root keep the full app and see a
  maintenance-on banner. It auto-expires at the end time.
- Branding/landing (admin → Site settings / Content): site name, logo,
  favicon, SEO/meta/OG, colours (CSS vars), footer text/links, social
  links, support email, hero title/subtitle/image/CTA + secondary CTA,
  FAQ/features JSON (empty = built-in text) and landing content blocks
  all render live after save (≤~15s cache). JSON shapes are shown as
  examples under each field in the admin form.
- Policies: terms/privacy/refund live in one tabbed modal. Signed-in
  users with pending acceptance (including after a version bump) must
  accept before continuing; registration records acceptance via the
  checkbox. Public pages: `/terms`, `/privacy`, `/refund`.
- Session binding (admin → Security → Session binding): device-cookie
  + browser (UA) + IP binding. A copied session cookie used elsewhere
  gets `401 session_hijack_detected` and a critical security event;
  the original device stays signed in. The device cookie (`ph_device`,
  minted only at credential/Google login) is the primary signal: a
  session presented without it is rejected even from the same IP with
  an identical UA (Brave sends a Chrome UA). Sessions created before
  device binding shipped carry no device hash and are forced to log in
  once after deploy instead of being silently bound to whoever
  presents them — expect a one-time re-login for everyone signed in
  at deploy time, plus a `session_hijack_detected` security event /
  owner notification per such session (deduplicated 10 min). No new
  env vars; `SESSION_*` cookie settings apply to `ph_device` too, so
  keep `SESSION_SECURE_COOKIE=true` on HTTPS. IP tolerance `strict`
  (default) or `subnet24` for mobile networks. See the
  `TRUSTED_PROXIES` warning above — IP binding is only as good as the
  client IP Laravel sees; the device cookie does not depend on it.
- Announcements render per type: banner strip, modal (dismissal
  persisted server-side), scrolling ticker (static under
  reduced-motion). AI import calls use a 90s client timeout and typed
  errors (`ai_timeout`, `ai_rate_limited`, `ai_unavailable`,
  `ai_invalid_response`, `ai_input_too_large` with split guidance).

## Backups: encryption + restore runbook

- `ph:daily-backup` (03:00 UTC) dumps MySQL via `mysqldump` (password via
  `MYSQL_PWD`, never argv), **encrypts with Laravel Crypt (AES-256-CBC +
  HMAC, keyed by `APP_KEY`)** to `<name>.sql.enc`, stores locally under
  `storage/app/backups` (outside the docroot) and uploads to R2 when
  configured. Retention is the `backups.retention_count` setting.
  Status `metadata_only`/`failed` means **no usable dump** — treat as an
  incident, not a backup.
- ⚠️ Losing `APP_KEY` loses every backup. Escrow `APP_KEY` (and the
  `~/env-backup-*.txt` copies) off-host in a password manager. Rotating
  `APP_KEY` orphans older backups — keep the old key until they age out.
- Also take a periodic cPanel full-account backup (files + `.env` +
  storage) — the DB dump alone does not restore uploads/branding.
- Local backup copies count against the cPanel disk quota; watch it.

Restore (drill on staging quarterly; record the date/result):

```bash
# 1. Get the ciphertext: admin → backups → download (local backups are
#    decrypted on the fly by the endpoint; R2 backups return a presigned
#    URL for the .sql.enc file), or copy from storage/app/backups.
# 2. If you have a .sql.enc, decrypt with the SAME APP_KEY:
cd ~/porikkhar-hall/backend
php artisan tinker --execute="file_put_contents('restore.sql', Illuminate\Support\Facades\Crypt::decryptString(file_get_contents('backup.sql.enc')));"
# 3. Verify before importing: head restore.sql (mysqldump header),
#    compare sha256 with the backup record's checksum if recorded.
# 4. Maintenance on, import into a FRESH database (never over live data
#    until verified), point .env at it:
php artisan down
mysql -u <db_user> -p <db_name> < restore.sql    # or phpMyAdmin import
# 5. Re-run migrations (backup may predate the code), clear caches, up:
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan queue:restart
php artisan up
curl -s https://<domain>/api/health; echo
# 6. Shred restore.sql and backup.sql.enc copies when done.
```

## Logging, monitoring, alerting

- App log: `LOG_CHANNEL=daily`, `LOG_LEVEL=warning` in production;
  `storage/logs/laravel-*.log` rotates daily (`LOG_DAILY_DAYS`, default
  14). Check quota monthly; prune is part of `ph:prune`.
- Cron log: `storage/logs/cron.log` (rotate monthly, see Cron).
- Uptime: free external monitor (5-min) on `https://<domain>/api/health`
  **and** the homepage, alerting root by email. `/api/health` is liveness
  only and reveals nothing; deep checks live in admin → ops health
  (DB/cache/storage/queue depth/failed jobs/heartbeats).
- Watch weekly (admin ops/security pages): failed jobs growth, backup
  age/status, disk quota, client-error reports, security events,
  Cloudflare Worker errors (observability is on in `wrangler.toml`) and
  R2/Workers free-tier usage.
- Error tracking (Sentry free tier or similar) is not yet wired —
  decision tracked in `docs/UPGRADE_GAPS.md`.

## Secrets rotation

Rotate on suspicion of leak, staff change, and at least annually.
After each rotation: `config:cache`, verify checklist, note date here.

| Secret | How | Side effects |
|---|---|---|
| `CHAT_TOKEN_SECRET` + `CHAT_INTERNAL_SECRET` | Generate new pair; set in backend `.env` **and** `wrangler secret put` both, deploy relay, `config:cache`. | Live chat sockets reconnect; polling unaffected. |
| R2 access keys | Create new key in Cloudflare, update `.env`, `config:cache`, verify upload/download + backup, delete old key. | None if overlapped. |
| Google client secret | Rotate in Google Cloud Console, update `.env`, `config:cache`, test Google login. | In-flight OAuth flows fail once. |
| Turnstile secret | Rotate in Cloudflare, update `.env`, `config:cache`, test register/contact. | — |
| Mail SMTP password | Change mailbox password in cPanel, update `.env`, send test mail (admin → email). | Queued mail retries. |
| DB password | Change in cPanel MySQL, update `.env`, `config:cache`, verify health. | Brief downtime; do in maintenance window. |
| `APP_KEY` | **Last resort.** `key:generate` invalidates sessions/encrypted cookies and makes existing encrypted backups undecryptable. Take a fresh backup after rotation; escrow old + new keys. | All users logged out. |
| Root/admin passwords | In-app password change; revoke other sessions (admin → security). | — |

Never commit secrets: CI runs a secret scan over tracked files, and
`.env`/key files must never be tracked. A leaked secret is rotated
first, then scrubbed from history — deleting the line is not enough.
