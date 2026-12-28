# Changelog

All notable changes to Porikkhar Hall. Format follows
[Keep a Changelog](https://keepachangelog.com/); versions are semver git
tags (`vX.Y.Z`). Production deploys check out a tag — see
`docs/DEPLOY_CPANEL.md`. Add entries under **Unreleased** as work lands;
move them under the version heading when tagging.

## [Unreleased]

### Added
- Upgrade build: original-UI port (landing, catalog drill-down, student
  dashboard/exam/results/support, admin/root/security consoles), control
  plane (site settings, feature flags, policies, maintenance, email center,
  ops health/backups/exports, AI import), security hardening (database
  sessions, IP restrictions, security events, session management).
- Ops: production `backend/public/.htaccess` (SPA + API routing, immutable
  hashed assets, no-cache `index.html`, HSTS/CSP), gitignored dist copies,
  CI jobs for Cloudflare/smoke/MySQL/secret-scan with SHA-pinned actions,
  rewritten deploy runbook.

### Security
- Six audit→fix→re-audit loops closed (verify6 verdict: CLOSED, code):
  S-01..S-57 hardening, then variant-bypass fixes V-1..V-8 (free-plan
  ledger, promo-price minting, upload sniff/ETag), W-1..W-5 (voucher-editor
  self-dealing, epsilon plans, cumulative subscription horizon), X-1/X-2
  (voucher minting bounds + step-up + full-economics audit, root session
  protection), Y-1/Y-2 (voucher laundering via merged-voucher bounds +
  sticky provenance, epsilon-total orders claim the zero-total ledger,
  non-root percent cap 99). Details: `docs/UPGRADE_GAPS.md` §15,
  `backend/SECURITY_LOOP2..5.md`. Remaining items are external-only
  (production secrets/deploy/cron/migration, live R2/relay checks).
- Frontend polish: non-root voucher percent input capped at 99 with bn/en
  hint; `zero_total_already_claimed` checkout error surfaced bn/en.

### Changed
- Chat relay secrets split into `CHAT_TOKEN_SECRET` + `CHAT_INTERNAL_SECRET`
  (`CHAT_RELAY_SECRET` kept as legacy fallback); `SESSION_DRIVER=database`
  is required in production.

## [0.1.0] - 2026-12-27

### Added
- First full build: Laravel API + MySQL, React Bangla-first SPA,
  Cloudflare Durable Objects chat relay, R2 uploads, smoke script.
  Deployed to the staging/test environment.
