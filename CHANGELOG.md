# Changelog

All notable changes to Porikkhar Hall. Format follows
[Keep a Changelog](https://keepachangelog.com/); versions are semver git
tags (`vX.Y.Z`). Production deploys check out a tag — see
`docs/DEPLOY_CPANEL.md`. Add entries under **Unreleased** as work lands;
move them under the version heading when tagging.

## [Unreleased]

### Fixed (session hijack binding + active-session count, 2026-12-30)
- Copied-session-cookie-only requests are now always rejected
  (`401 session_hijack_detected`, critical security event + owner
  notification, original browser untouched): a device-bound session
  presented without its `ph_device` cookie no longer gets a fresh
  device cookie re-minted when UA+IP happen to match (same household
  IP, Brave's Chrome-identical UA) — that silently bound the copy
  and locked the original out. Legacy pre-binding sessions force a
  one-time re-login instead of binding to their presenter.
  `/announcements` is no longer exempt from the gate.
- Admin Security overview "Active sessions" and the sessions tab now
  share one definition (authenticated, within session lifetime,
  root sessions root-only); guest/expired rows no longer inflate the
  overview count. Sessions tab device label/bound IP now populate.

### Added (root appearance + scheduled review, 2026-12-29)
- Root console → Appearance & fonts (root only): Bangla/English font
  columns — upload woff2/woff/ttf/otf (extension + mime + magic-byte +
  5 MB validated, random names, R2 public URL or public disk), preview
  sample text, one active per language, delete inactive (active
  protected), step-up on upload/delete. Active fonts apply
  platform-wide via @font-face (font-display: swap) + --font-bn/--font-en;
  defaults Hind Siliguri / Inter. New migration: platform_fonts.
  Deploy note: public-disk fonts need `php artisan storage:link` once
  (or set R2_PUBLIC_URL so fonts live on R2).
- Snowfall toggle + density (light/medium) in the same root section:
  canvas overlay platform-wide, pointer-events none, capped flakes,
  pauses on hidden tab, off under prefers-reduced-motion/Save-Data.
  Persisted in public settings; generic settings writes reject
  appearance.* for non-root.
- Scheduled/model answer review: finished exams stay in the
  participant's /scheduled list; /scheduled/:id detail shows result +
  rank immediately and a live countdown to answer release; after the
  window, participants see correct answers, explanations and their own
  choices (staff anytime, non-participants blocked). Before release no
  answer keys leak anywhere — wrong-questions/mastery/drill now also
  withhold unreleased scheduled answers. Result page shows the
  countdown instead of a misleading review while withheld.

### Fixed (QA + support batch, 2026-12-29)
- Session: two-signal binding — IP rotation / browser UA updates with a
  matching device cookie no longer sign users out (signed-in UI but
  Start exam "log in again", reload signed out); copied sessions without
  the device cookie still reject. Public bootstrap endpoints never nuke
  a session; any 401 clears the signed-in UI; CSRF fetch deduped.
  Device cookie is host-only unless SESSION_DOMAIN matches the host,
  Secure only on real HTTPS requests.
- Support privacy: "My conversations" is caller-scoped for staff too
  (`?scope=all` + manage_support for the inbox view). Realtime: WS +
  always-on polling fallback both directions (student page + admin
  inbox), live thread list/unread, polling marks read. Attachments
  serialize type/name/size + signed URL (image/video/audio preview,
  download always); video uploads allowed. Voice: insecure-context /
  no-device / busy / denied messages bn/en with how-to-enable. Closed
  threads disable the composer for staff too; quick replies staff-only
  on others' threads.
- Exam setup hides zero-question tracks/levels, resets stale eligible
  counts, marks paid levels, validates question count; favourites share
  one optimistic store (exam/result/favourites); submit dialog Total,
  accuracy labelled attempted vs overall, breakdown includes skipped,
  plural grammar (1 mark/question/day) bn/en.
- Analytics answered excludes skipped (same definition as dashboard),
  chart falls back to recent graded days; admin/root count labels match
  definitions; audit auth.login deduped within a minute.
- Catalog search filtered count + empty state; header hamburger hidden
  on desktop (1920 crowding), disabled buttons look disabled, sidebar
  head/foot never clip; Free plan shows Current/disabled; duplicate
  empty states removed; drill count capped to available; admin users
  table header/date/avatar alignment; footer year without grouping;
  contact validation before captcha; Leaderboard in nav (/leaderboard).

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
