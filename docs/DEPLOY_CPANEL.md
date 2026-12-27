# Deploying Porikkhar Hall on shared cPanel

Host facts confirmed 2026-12-27: PHP 8.5, cron available, SSH limited to the
user account (no root), Node.js available. Everything below uses only the
user account. No daemons.

## Layout on the host
- `~/porikkhar-hall/backend` — Laravel app (outside `public_html`)
- `~/public_html` — built frontend static files + `api` entry that forwards
  to Laravel `public/index.php` (or point the domain document root at
  `backend/public` and serve the SPA from there — preferred if allowed)
- MySQL/MariaDB database + user created in cPanel → MySQL Databases

## First deploy
1. SSH in, clone/upload the repo to `~/porikkhar-hall`.
2. `cd backend && composer install --no-dev --optimize-autoloader`
   (if Composer is absent, upload `vendor/` built locally with the same PHP
   minor version; never upload `.env` from a dev machine).
3. Create MySQL DB/user in cPanel; copy `.env.example` to `.env` and fill:
   `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://porikkharhall.com`,
   `DB_*`, `SESSION_SECURE_COOKIE=true`, mail SMTP, Google OAuth, R2 keys,
   `CHAT_RELAY_SECRET`, Turnstile keys. `php artisan key:generate`.
4. `php artisan migrate --force && php artisan db:seed --force`
   (set `SEED_ROOT_EMAIL`/`SEED_ROOT_PASSWORD` in `.env` for the first root
   account, then remove the password from `.env` after first login).
5. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
6. Build frontend locally/CI (`cd frontend && npm ci && npm run build`) and
   upload `frontend/dist/` to the document root. Node on the host is not
   needed at runtime.
7. Permissions: `storage/` and `bootstrap/cache/` writable by the PHP user
   (755/775 as the host requires); `.env` 600.

## Cron (cPanel → Cron Jobs)
```
* * * * * cd ~/porikkhar-hall/backend && php artisan schedule:run >> /dev/null 2>&1
```
The scheduler runs short queue-worker bursts (`queue:work --stop-when-empty`),
expires overdue exam attempts, and prunes tokens. No long-running daemon.

## Cloudflare
- DNS proxied; cache rules: cache hashed static assets + public catalog GETs
  only. Never cache `/api/*` authenticated, exam, order, payment, support or
  admin responses.
- R2 private bucket for uploads (presigned URLs from Laravel); set bucket
  CORS to the site origin, PUT/GET only.
- Durable Objects chat relay: deploy `cloudflare/` with Wrangler from a dev
  machine; set `CHAT_RELAY_SECRET` to match backend `.env`.
- Turnstile site/secret keys in `.env`.

## Updates
```
cd ~/porikkhar-hall && git pull
cd backend && composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache
```
Upload new `frontend/dist/`. Take a cPanel backup (files + MySQL) before
migrations. Rollback = restore backup + previous dist.

## Verify after deploy
- `https://porikkharhall.com/api/health` returns ok
- Register/login, start a free exam, submit, check score
- Admin login, create a question, approve a test payment
- Support chat message round-trip; R2 attachment upload/download
- `APP_DEBUG=false` confirmed (no stack traces on error pages)
