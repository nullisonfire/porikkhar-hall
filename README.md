# Porikkhar Hall (পরীক্ষার হল)

MCQ exam platform for school classes, ICAB, ICMAB and university admission
tests. Bangla-first UI with English, fast on low-end phones and slow
networks. Everything runs on free tiers: shared cPanel + MySQL, Cloudflare
(R2, Workers/Durable Objects, Turnstile, cache). **No Firebase.**

Docs: [`docs/AUDIT.md`](docs/AUDIT.md) (Phase 1 audit + target
architecture), [`docs/UPGRADE_GAPS.md`](docs/UPGRADE_GAPS.md) (upgrade gap
analysis + re-audit loop log), [`docs/DEPLOY_CPANEL.md`](docs/DEPLOY_CPANEL.md)
(deploy/update/rollback/backup runbook), [`CHANGELOG.md`](CHANGELOG.md).

## Architecture

```
Browser ──► Cloudflare (DNS, cache: hashed assets + public catalog only)
              │
              ▼
        shared cPanel, docroot = backend/public
          ├─ index.html + assets/   React SPA (built dist, gitignored copies)
          └─ /api/* → Laravel 13 JSON API ──► MySQL/MariaDB (source of truth)
                          │  session-cookie auth (database sessions) + CSRF
                          ├─► Cloudflare R2 (private uploads, presigned URLs;
                          │    encrypted DB backups)
                          ├─► Durable Objects chat relay (support text chat;
                          │    fan-out only, MySQL holds history, polling
                          │    fallback when the relay is unset/down)
                          └─► cron every minute → schedule:run (queue bursts,
                               attempt expiry, prune, daily backup, notices)
```

Scoring, pricing, permissions and answer keys are server-side only; the SPA
never receives correct answers before submit. Roles: student / admin
(permission-gated) / root, all manageable from the admin+root console.

## Features

- Catalog: tracks → levels → subjects → chapters (school, ICAB, ICMAB,
  admission), Bangla + English throughout.
- Exams: practice / ad-hoc / scheduled / model tests, timed runner with
  autosave, negative marking, question types (single/multi/numeric/…),
  leaderboards, wrong-question drills, question bank, favourites, reports.
- Commerce: plans/subscriptions, manual bKash/Nagad-style payments with
  TxID + admin approval, vouchers (access/discount), orders, refunds.
- Support: text chat (realtime relay + polling fallback), canned replies,
  contact form/inbox, announcements, notifications, email center.
- Control plane: site settings/branding, feature flags, policies with
  re-acceptance, maintenance mode, content blocks, CSV exports, analytics.
- Security/ops: permission presets, IP restrictions, security events,
  session management, audit logs, ops health, encrypted backups,
  AI question import (feature-flagged), Turnstile bot checks.

## Layout

- `backend/` — Laravel API ([README](backend/README.md))
- `frontend/` — React + TypeScript SPA ([README](frontend/README.md))
- `cloudflare/` — Durable Objects chat relay ([README](cloudflare/README.md))
- `docs/` — audit, upgrade gaps, deployment runbook
- `scripts/smoke.sh` — end-to-end API smoke test (throwaway SQLite)

## Local development

Needs PHP 8.4+ (host runs 8.5) with mbstring/xml/curl/zip/sqlite3/intl/
bcmath/gd, Composer, Node 22+.

```bash
# Backend (SQLite is fine locally; production is MySQL)
cd backend
composer install
cp .env.example .env        # set DB_CONNECTION=sqlite for local, or MySQL creds
php artisan key:generate
php artisan migrate --seed  # set SEED_ROOT_EMAIL/PASSWORD in .env for a root login
php artisan serve           # http://localhost:8000

# Frontend (separate terminal)
cd frontend
npm ci
npm run dev                 # Vite dev server; VITE_API_BASE=/api default,
                            # see frontend/.env.example for split-origin dev

# Chat relay (optional locally; support falls back to polling)
cd cloudflare
npm ci
npm test
npx wrangler dev            # secrets in .dev.vars, see .dev.vars.example
```

## Tests

```bash
cd backend    && php artisan test          # feature/unit (SQLite in-memory)
cd frontend   && npm test && npm run typecheck && npm run build
cd cloudflare && npm test && npm run typecheck
bash scripts/smoke.sh                      # full HTTP flow on throwaway SQLite
```

CI (`.github/workflows/ci.yml`, actions pinned by SHA) runs all of the
above plus: backend on PHP 8.4 + 8.5, migrations + tests against MySQL 8,
`composer audit`, `npm audit --audit-level=high` (frontend + cloudflare),
and a secret scan over tracked files.

## Environment keys

Full production guidance per key is in
[`docs/DEPLOY_CPANEL.md`](docs/DEPLOY_CPANEL.md#environment-variables-production-checklist);
names/defaults live in `backend/.env.example` (never commit a real `.env`).

| Group | Keys |
|---|---|
| App | `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`, `FRONTEND_URL`, `APP_LOCALE` |
| Database | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Session/auth | `SESSION_DRIVER` (must be `database` in production), `SESSION_LIFETIME`, `SESSION_ABSOLUTE_LIFETIME`, `SESSION_ADMIN_ABSOLUTE_LIFETIME`, `SESSION_SECURE_COOKIE`, `SESSION_DOMAIN`, `HASH_DRIVER` |
| Queue/cache/log | `QUEUE_CONNECTION`, `CACHE_STORE`, `LOG_CHANNEL`, `LOG_LEVEL` |
| Mail | `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` |
| Google login | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` |
| R2 storage | `R2_ACCOUNT_ID`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT` |
| Bot/proxy | `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`, `TRUSTED_PROXIES` |
| Chat relay | `CHAT_RELAY_URL`, `CHAT_TOKEN_SECRET`, `CHAT_INTERNAL_SECRET` (Worker secrets of the same names) |
| Optional | `GEMINI_API_KEY`, `GEMINI_MODEL`, `UPSTASH_REDIS_REST_URL`, `UPSTASH_REDIS_REST_TOKEN` |
| First seed only | `SEED_ROOT_NAME`, `SEED_ROOT_EMAIL`, `SEED_ROOT_PASSWORD`, `SEED_ROOT_ALLOW` |
| Frontend (build-time) | `VITE_API_BASE` (`frontend/.env.example`) |

## Deployment

Shared cPanel, docroot `backend/public`, SPA dist copied in, one cron line,
deploy by git tag. The full runbook — first install, update sequence,
rollback, staging→production, domain move, backup/restore, monitoring,
secrets rotation — is [`docs/DEPLOY_CPANEL.md`](docs/DEPLOY_CPANEL.md).
