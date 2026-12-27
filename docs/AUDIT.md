# Porikkhar Hall — Phase 1 Audit

| | |
|---|---|
| Repository | `nullisonfire/apexmcq` |
| Branch audited | `feat/porikkha-ghor-experience` (HEAD `0208295` at audit time) |
| Base | `main` (`fbac9ff`) |
| Date | 2026-12-27 |
| Scope | Audit only. **No app code was changed.** Phase 2 build starts only after approval of this document. |
| Target | "Porikkhar Hall" (PorikkharHall.com): MCQ exam platform for school classes through ICAB, ICMAB and university admission tests. Full functional parity first; better UI, animations, security and error handling. |
| Hard constraints | Everything free. Shared cPanel hosting (Node.js via Passenger, Python, or PHP/Laravel; no root, no daemons, limited RAM). **Firebase removed fully.** cPanel MySQL/MariaDB is the core database. Cloudflare R2 for storage, Cloudflare for live-support text chat and caching, free Redis-like service (e.g. Upstash) only if it stays optional. Bangla-first UI plus English. Fast on low-end phones and slow networks. Live support is **text chat only — no audio/video calls, ever, in scope.** |

> **How to read this document.** §1 is the decision summary. §2–§9 are evidence
> (branch, stack, parity baseline, security, exam integrity, error handling,
> UI/UX/perf, dependencies/secrets) with `file:line` references into the audited
> branch. §10–§14 are the proposal: chosen stack, target architecture, cPanel
> limits, phased roadmap, and the numbered decisions needed for approval.
> Secret values are never reproduced; they are described by type and location
> only.

---

## 1. Executive summary

### 1.1 Verdict: rebuild, do not refactor

The current system is a feature-rich React SPA (~29.7k lines) whose real
database and real API is **Firestore, accessed directly from the browser**.
The Express server is a security/validation sidecar that never reads
Firestore and mostly validates payloads the client itself supplied
(`server/appFactory.ts:7-8,287-290,1185-1199,1270-1283,1403-1413`). Almost all
authorization therefore lives in 1,341 lines of Firestore rules
(`firestore.rules`), and those rules have critical holes (§5): any signed-in
user can read the whole active question bank **with answers**, and can forge
an access-voucher redemption to grant themselves a full subscription.

Because the target removes Firebase entirely and moves to cPanel + MySQL,
there is no incremental refactor path that preserves the data layer: the
rules logic, the client-direct CRUD, the auth system, the realtime chat
transport and the file paths all have to be re-implemented server-side
anyway. What *is* worth keeping is the **product surface** — routes, flows,
exam-screen behaviour, permission model, voucher/payment workflows — and
selected ideas (atomic discount vouchers, order price authority, magic-byte
upload checks, device-risk signals). §4 is that parity baseline.

**Recommendation in one line:** keep a React + TypeScript SPA (rebuilt in
small components, statically served and Cloudflare-cached) talking to a
**Laravel API on cPanel PHP with MySQL/MariaDB** as the single authority;
Cloudflare R2 for files, a Cloudflare Durable Objects WebSocket relay for
support text chat (MySQL remains the message store, polling as fallback),
Cloudflare CDN caching, and Upstash Redis only as an optional, degradable
cache. Full justification in §10.

### 1.2 The five facts that drive everything

1. **No server-side question confidentiality exists today.** Question
   documents contain `correctIndex` + `explanation`
   (`firestore.rules:143-166`) and are readable by any signed-in user when
   active (`firestore.rules:883-884`). Paid content and answer keys can be
   harvested with the public Firebase config. Monetization and exam
   integrity are both cosmetic at the data layer.
2. **Access can be forged.** Subscription creation trusts a
   `voucher_redemptions` document whose access-type creation validates
   nothing about the voucher (`firestore.rules:943-958,1051-1061`). One
   batch write grants full-platform access for years.
3. **Exam integrity is client-authoritative end to end** (§6): answers ship
   to the browser, the grading snapshot is built from client-supplied
   questions/marks, the timer is a client interval, results are written by
   the client, and there is no single-active-attempt constraint.
4. **Live security state was committed to git history**
   (`.security-state.json`, added on `main`, deleted on this branch —
   deletion does not purge history). It contained session records, device
   records, IPs and an exam snapshot with answers (values redacted here).
   The new project must not carry this history (§9).
5. **The branch is not the platform.** `main` already contains nearly the
   whole product in two commits. The branch (133 commits, 39 files,
   +2,623/−700) adds Bangla i18n + rebrand, live support chat, the R2
   attachment Worker, device-security fixes and voucher hardening (§2).

### 1.3 What is genuinely good and must not regress

- Exam runner: question palette (desktop + mobile sheet) with text legend,
  flag-for-review, keyboard answering (1–4, arrows, M), timer urgency
  tones, submit confirmation with counts, practice-mode explanations
  (`src/pages/ExamEnginePages.tsx:742-764,788-803,861-925,980-993`).
- Route-level lazy loading + skeletons, dark mode with pre-paint init,
  reduced-motion + low-end/data-saver detection, offline banner, skip
  link, focus-visible rings (`src/App.tsx:16-92`, `src/lib/motion.ts:36-85`).
- Discount-voucher atomicity and order price authority in rules
  (`firestore.rules:234-248,379-558,972-984`) — the *invariant* is right;
  it moves into a MySQL transaction.
- Server error hygiene: generic 500 + correlation id, no stack traces
  (`server/appFactory.ts:2652-2659`), security headers, body-size limits,
  prototype-pollution guard (`server/appFactory.ts:319-341,385-416`).
- Manual Bangladesh MFS payment workflow (bKash/Nagad/Rocket/Upay/bank +
  transaction ID + admin approval) — matches how users actually pay; parity
  keeps it, hardened (§11.8).

### 1.4 Decisions: already made, and still needed (detail in §14)

Already decided by the user: Firebase removed fully (cPanel + MySQL core,
Cloudflare R2/caching, optional Upstash); support is text chat only, no
audio/video calls ever (RealtimeKit not used); auth = email + password
plus Google OAuth without Firebase (§11.4); flexibility kept — all exam
types can be done (practice/ad-hoc/scheduled/model test, school/ICAB/
ICMAB/admission tracks, extensible question types, batches/groups,
toggleable leaderboards, configurable marking — §11.15); upgrade UI,
animation, security and maintainability, close all exploit/stealing
loopholes (§11.14), deliver in shippable phases (§13).

Still needed for approval:

1. Stack: Laravel API + React SPA (recommended) vs Node/Passenger vs Python.
2. Support chat transport: Durable Objects WebSocket relay (recommended)
   vs polling-only (§11.10).
3. Payments: stay manual-verification only at launch, or add a gateway later?
4. Existing Firestore data/users: migrate, or start fresh? (Passwords
   cannot migrate from Google-only auth — §13.4.)
5. Voice notes as support attachments: keep (parity) or drop?
6. AI question import: keep feature-flagged, or defer?
7. Contact form / announcement targeting / maintenance scheduling:
   implement properly or drop?
8. cPanel specifics of the actual host: PHP version/extensions, MySQL
   version, RAM/process limits, cron, SSH/Composer.
9. Clean new repo (recommended, per C1) vs purging history in place.

**Nothing in Phase 2 starts until these are answered and this audit is
approved.**

---

## 2. Branch analysis: `feat/porikkha-ghor-experience` vs `main`

### 2.1 Raw numbers

- `git log --oneline main..HEAD`: **133 commits**, 2026-12-25 → 2026-12-27.
- `git diff main --stat`: **39 files changed, +2,623 / −700**.
- `main` has only 2 commits (`0e3aee4` Initial, `fbac9ff`
  "feat(config): initialize project environment, build, and configuration
  files") and is the merge-base. **Almost the entire platform already
  exists on `main`** inside that one giant commit; the branch does not add
  the core exam/admin/monetization product.
- Largest diffs: `src/lib/i18n.ts` +636 (new), `firestore.rules` ~+290,
  `src/pages/LiveSupportPage.tsx` +259 (new),
  `src/pages/AdminConsolePages.tsx` +233/−199,
  `cloudflare/worker/src/index.ts` +163 (new),
  `src/services/firestoreService.ts` +144/−1,
  `src/pages/MonetizationPages.tsx` +100/−62, `src/lib/deviceSecurity.ts`
  +71/−38. New files: CI workflow, `SECURITY_DEPLOYMENT.md`,
  `cloudflare/worker/{README.md,wrangler.toml,src/index.ts}`,
  `src/components/LocalizedText.tsx`, `src/pages/LiveSupportPage.tsx`,
  `src/pages/PorikkhaLanding.tsx`, `src/lib/i18n.ts`. Deleted:
  `.security-state.json` (1 line — see §9.2). `server/appFactory.ts`
  shrinks net (+22/−69) because a voucher endpoint was removed (below).

### 2.2 Thematic grouping (oldest → newest)

1. **Porikkha Ghor rebrand + bilingual UI (~55 commits).** Bilingual
   experience (`fb6c3ec`), design extension + security hardening
   (`bfd7cf6`), console/branding unification (`13c5116`, `45ca4bd`),
   metadata/document language (`4dd7fa7`), CI with typecheck/build/security
   tests (`8d9fba5`). Then a long i18n tail: shared Bangla dictionary
   (`6dd154f`), reactive `LocalizedText` (`0fd82c5`), DOM-attribute
   localization (`88bae09`, `9eb2e86`), per-area label translation
   (public/student/admin/root/security/payments/tools), language
   persistence and whitespace fixes. **Churn:** 15 commits with the
   identical subject "Fix malformed JSX localization closing tags", 2×
   "Fix malformed localized span closing tag", several one-off
   JSX/duplicate-declaration repairs, and 4× each of several
   "translate …" subjects. This is incremental same-subject history, not
   squashable, reviewable units — a process lesson for Phase 2 (§13.1).
2. **Live support chat (~20 commits).** Real-time chat with media/voice
   attachments (`60706f8`), route + student nav (`c32498c`, `ef87c52`),
   dedicated `manage_support` permission (`cbd9942`, `dd415ed`), Firestore
   rules for conversations/messages (`3532df6`, `4966622`), admin/root
   inbox navigation (`b7980f1`, `82f8651`, `4879a56`), office-document
   attachments (`ea22600`, `340a15b`), voice MIME normalization
   (`63aff61`, `b2d5754`). Transport is Firestore `onSnapshot`
   (`src/pages/LiveSupportPage.tsx:97-115`) — the app's only realtime use.
3. **Cloudflare R2 support-attachment Worker (~12 commits).** Private R2
   Worker (`6a1b9ca`), Wrangler config (`ff0a763`), attachment migration
   Firebase Storage → R2 (`6007d57`), token/size hardening (`194873c`),
   origin configuration (`a812a9d`), deployment docs (`8b30978`), legacy
   link preservation (`3891e34`), Secure Token JWK verification
   (`0b15613`). This is R2-via-Worker for files — **not** Cloudflare
   Realtime; chat itself is still Firestore.
4. **Device/session security fixes (~6 commits).** Unfamiliar-device
   step-up (`6070b61`, `62e8f8a`), durable cross-tab device identity
   (`41b8773`, `40a3216`), proxy/IP documentation (`85bc3e3`), session
   response-shape test fix (`2001b11`), esbuild/Vite peer alignment
   (`02643b3`).
5. **Order discount-voucher hardening (~35 commits, newest; direction
   reverses mid-way).** First a trusted server endpoint (UI `5bcc6ad`,
   server apply `14a6bde`/`0cf8b5e`, lookup fix `11009c2`), then
   **abandoned in favour of client-side Firestore transactions**
   (5× "Move discount voucher application to secure client Firestore
   transaction", atomic rules `d89bb66`, 3× "Close client-side
   order-creation voucher bypass", 3× "Use unique redemption IDs…",
   4× "Tighten discount rounding and voucher order linkage", rules
   rebuilds `f28526c`/`bcaa9b2`, endpoint removal `e25b515` — hence the
   `appFactory.ts` shrink), then price-authority fixes (`14a75dd`,
   `30c646a` Firestore plan catalog as price authority, `4abc270`
   recheck inside transaction, duplicate regression-check commits
   `e859635`/`cfc9cba`, `0208295` apply-after-order-creation).

### 2.3 Interpretation

The branch adds (a) Bangla-first i18n + rebrand/landing, (b) live support
chat + R2 attachments, (c) the `manage_support` permission, (d)
voucher-transaction/Firestore-rules hardening, (e) CI + deployment docs,
(f) small device-security fixes. It does **not** add scheduled exams,
question types, a payment gateway, or any ICAB/ICMAB/admission taxonomy.
The parity baseline in §4 is therefore mostly `main`'s feature set plus
these additions. The voucher saga is also instructive: ~35 commits were
spent making a client-side transaction safe inside Firestore rules — work
that a server-side MySQL transaction does in a few lines. That is the
rebuild in miniature.

---

## 3. Current stack, folders, dependencies, routes, APIs, schema, auth, env

### 3.1 Runtime shape: three deployables, loosely coupled

1. **SPA + Express server.** React 19 + TypeScript, Vite 8, Tailwind CSS 4
   (`@tailwindcss/vite`), `motion`, `lucide-react` (`package.json`).
   `server.ts:1-52` loads dotenv, builds the app from
   `server/appFactory.ts`, optionally syncs security state to
   Upstash/Redis, serves Vite middleware in dev and static `dist/` + SPA
   fallback in prod, listens on `PORT` (default 3000). Scripts:
   `dev=tsx server.ts`, `start=node server.ts`, `build=vite build`,
   `lint=tsc --noEmit`. **No test script** despite three test files; CI
   runs them (`.github/workflows/ci.yml`, branch-new). Package name is
   still `react-example`, version `0.0.0` — a scaffold leftover.
2. **Firebase (to be removed fully).** Client SDK `firebase` (Google Auth
   popup, Firestore, Storage) in `src/lib/firebase.ts:56-60`;
   `firebase-admin` on the server for token verification only. Config from
   committed `firebase-applet-config.json` / `firebase-blueprint.json`;
   rules in `firestore.rules` (1,341 lines) and `storage.rules`;
   `security_spec.md` documents the model. This is today's primary
   database and auth system.
3. **Cloudflare Worker + R2 (branch-new, keep the idea).**
   `cloudflare/worker/src/index.ts` (163 lines):
   `PUT /upload/:conversationId/:uploaderId/:fileId` and `GET /file/...`
   against a private R2 bucket binding `SUPPORT_FILES`
   (`cloudflare/worker/wrangler.toml`); CORS origin allowlist; verifies
   the Firebase ID token via Google Secure Token JWKs (`index.ts:69-102`)
   and conversation access via a Firestore REST read with the caller's
   token (`index.ts:45-67`); 30 MB cap, MIME allowlist
   (image/video/audio/pdf/zip/docx/xlsx/txt) (`index.ts:20-21,135-147`);
   `Cache-Control: private, no-store` + `nosniff` on download. Client base
   URL via `VITE_SUPPORT_FILES_URL`.

Other dependencies: `express` 4, `dotenv`, `nodemailer` (SMTP email
center), `@google/genai` (Gemini question import), `eslint` +
`@firebase/eslint-plugin-security-rules`, `tsx`, `esbuild`,
`autoprefixer`. `bun.lock` is present but scripts are npm-style and there
is no `package-lock.json` (§9.1). Several build-only tools (`eslint`,
`vite`, `@vitejs/plugin-react`, `@tailwindcss/vite`, `@types/nodemailer`)
sit in `dependencies`, enlarging any production install; `motion` is
declared but never imported in `src/`.

`vite.config.ts`: React + Tailwind plugins, `@` alias to repo root, manual
chunks `vendor-firebase`/`vendor-icons`/`vendor-react`, a custom plugin
copying `src/assets` into `dist/src/assets` so raw `/src/assets/images/...`
URLs resolve in prod, HMR disable via `DISABLE_HMR` (AI-Studio heritage).

### 3.2 Folders and size (~29.7k LOC in `src` + `server` + `cloudflare`)

| Area | Contents |
|---|---|
| `src/App.tsx` (400) | Hand-rolled router (no react-router), global gates |
| `src/context/PlatformContext.tsx` (737) | Single global store: auth/role/permissions, catalog, student data, admin datasets, active exam, toasts/confirm, theme, navigation (`:99-173` interface) |
| `src/pages/` | `PublicPages` 679, `PorikkhaLanding` 59, `StudentAcademicPages` 901, `StudentToolsPages` 781, `ExamEnginePages` 1,515, `MonetizationPages` 999, `LiveSupportPage` 259, `SecurityPages` 790, `AdminConsolePages` **4,118**, `RootConsolePages` 1,830, `SecurityConsolePages` 1,264 |
| `src/components/` | `AppShells` 732, `CommonUI` 515 (ErrorBoundary, MathText, toasts, charts), `DesignSystem` 543, `ConsoleOperationsPanels` 1,134, `LocalizedText` 60 |
| `src/services/` | `firestoreService.ts` 1,391 (all Firestore CRUD/loaders/transactions), `securityApi.ts` 444 (Express security client) |
| `src/lib/` | `firebase.ts` 113, `i18n.ts` 636 (dictionary), `deviceSecurity.ts` 385 (WebCrypto device identity), `motion.ts` 141 |
| `src/types/platform.ts` (524) | All domain types |
| `src/utils/platformLogic.ts` (548) | Permissions, access, voucher math, exam selection/grading, import validation |
| `src/data/seedData.ts` (777) | Seed catalog (see §4.8) |
| `server/` | `appFactory.ts` 2,662 (all Express routes), `securityEngine.ts` 1,812, `securityStore.ts` 273, `securityTypes.ts` 292, `rateLimiter.ts` 248, `security.test.ts` 1,438 |
| Root | `index.html`, `metadata.json`, `eslint.config.mjs`, `tsconfig.json`, `.env.example`, `SECURITY_DEPLOYMENT.md`, `security_spec.md`, `favicon.ico` (~654 KB, duplicated in `public/`) |

Monolith page files are a recurring theme: one 196 KB admin file, exam
setup+runner+results in one chunk, etc. (§8.4).

### 3.3 Routes and navigation shells

Hand-rolled router (`src/App.tsx:166-386`): strips query/hash/trailing
slash, string/regex matching. Global gates in order: maintenance mode
(root + `/login` + `/root*` bypass, `:174-183`), banned-account screen
(except `/contact`, `:186-188`), compromised-session interstitial
(`:151-159,388-399`), ErrorBoundary + OfflineBanner + SkipToContent.
Route-level `lazy()` for student/exam/monetization/admin/root/security/
support (`:17-84`); public pages eager. Unknown path → 404. **No
deep-linkable exam resume:** the active exam lives in context memory only.

| Route | Page | Access |
|---|---|---|
| `/` | PorikkhaLandingPage (branch) | public |
| `/login` | LoginPage (Google only) | public |
| `/terms`, `/privacy` | PolicyPage | public |
| `/contact` | ContactPage (stub, §4.9) | public |
| `/maintenance` | MaintenancePage | public |
| `/classes` | ClassesPage | public/guest |
| `/classes/:classId` (incl. `/classes/free-exam`) | ClassDetailPage | guest; paid gated in-page |
| `/subjects/:subjectId[/chapters]` | SubjectChaptersPage | guest; gated in-page |
| `/exam/setup` | ExamSetupPage | guest (free) / student |
| `/exam/:examId` | ExamRunnerPage | needs in-memory active exam |
| `/results/:attemptId` | ExamResultsPage | in-memory review or own attempt |
| `/plans` | PlansPage | public |
| `/redeem-voucher` | RedeemVoucherPage | prompts sign-in |
| `/order/:orderNo` | OrderPaymentPage | auth |
| `/dashboard` `/history` `/wrong-questions` `/favourites` `/analytics` `/notifications` `/subscriptions` `/profile` `/security` | student pages | auth |
| `/support`, `/support/inbox` | LiveSupportPage (branch) | auth; staff if root or `manage_support` |
| `/admin[/...]` | AdminConsoleRouter | admin/root + per-section permission |
| `/root[/...]` | RootConsoleRouter | root |

Admin sub-routes (`src/pages/AdminConsolePages.tsx:103-131,214-287`):
overview, `users`, `classes`, `subjects`, `chapters`, `questions`,
`import/json`, `import/ai`, `import/history`, `reports`, `payments`,
`payment-accounts`, `plans`, `subscriptions`, `vouchers`, `announcements`,
`emails`, `audit-logs`, `system-health`, `maintenance`, `cache`,
`backups`, `policies`, `security/session-hijack-reports`, plus a nav link
to `/support/inbox` — 24 sections, each permission-gated in the UI.

Root sub-routes (`src/pages/RootConsolePages.tsx:89-115,298-337`):
executive dashboard, `security`, `admins`, `permissions`, `settings`,
`payments`, `system-health`, `maintenance`, `cache`, `backups`/`restore`,
`policies`, `users`, `hijack-reports`, `payment-verification`,
`announcements`, `emails`, `audit-logs`, support inbox — 18 sections,
many reusing admin sections and shared ops panels.

Shells (`src/components/AppShells.tsx`): PublicHeader/Footer (brand,
Classes/Free Exam/Plans/Support, language + theme toggles, mobile menu);
StudentShell (collapsible sidebar, grouped nav incl. Live Support + unread
badge, mobile drawer + bottom quick-nav, announcement banner slot);
bespoke admin/root shells; exam runner has its own distraction-reduced
shell.

### 3.4 API surface

**Express: 35 routes** (`server/appFactory.ts:727-2653`). There is **no
CRUD API** for classes/questions/orders/etc. — the browser does that
directly against Firestore. No payment webhook, no cron/queue endpoint.

| Method + path | Line | Auth | Purpose |
|---|---|---|---|
| GET `/api/health` | 727 | public | Health/config presence |
| POST `/api/auth/verify` | 820 | token | Verify token, root-bootstrap status |
| POST `/api/security/session/establish` | 832 | token | Device-bound session |
| GET `/api/security/me` | 938 | token | Own sessions/devices/incidents |
| POST `/api/security/sessions/:id/revoke` | 1010 | token | Revoke one session |
| POST `/api/security/sessions/revoke-others` | 1040 | token | Revoke other sessions |
| DELETE `/api/security/sessions/:id` | 1064 | token | Delete session record |
| DELETE `/api/security/sessions` | 1091 | token | Delete all session records |
| POST `/api/security/incidents/:id/acknowledge` | 1117 | token | Acknowledge hijack incident |
| POST `/api/security/incidents/:id/report` | 1137 | optional / report token | Hijack report |
| POST `/api/questions/query` | 1185 | token | Anti-scraping slice over **client-supplied** questions (no client caller) |
| POST `/api/exams/session` | 1270 | optional (guest free) | Create tracked exam session from client questions |
| POST `/api/exams/grade` | 1403 | optional (guest free) | Grade vs session snapshot or client payload |
| POST `/api/orders/calculate` | 1493 | token | Price calc from client prices; HMAC never verified |
| POST `/api/payments/validate` | 1538 | token | Payment/TxID validation |
| POST `/api/vouchers/redeem-check` | 1613 | token | Voucher pre-check vs client record |
| POST `/api/ai/extract-questions` | 1671 | perm `use_ai_question_import` | Gemini MCQ extraction |
| POST `/api/uploads/file` | 1783 | token (admin for `questions`) | Base64 upload → Firebase Storage |
| POST `/api/emails/verify` | 1913 | perm `send_emails` | Verify SMTP |
| POST `/api/emails/send` | 1955 | perm `send_emails` | Send via nodemailer, inline |
| GET `/api/cache/status` | 2064 | perm `clear_cache` | Synthetic in-memory counters |
| POST `/api/cache/clear` | 2074 | perm `clear_cache` | Clear/bump namespaces |
| POST `/api/backups/verify` | 2108 | perm `manage_backups` | Verify backup JSON shape |
| GET `/api/admin/security/hijack-reports` | 2145 | perm `manage_security` | List reports |
| GET `/api/admin/security/hijack-reports/:id` | 2194 | perm `manage_security` | Report detail |
| POST `.../hijack-reports/:id/dismiss` | 2254 | perm `manage_security` | Dismiss |
| POST `.../hijack-reports/:id/block` | 2277 | perm `manage_security` | Block IP/device/account |
| POST `/api/root/roles/sync` | 2326 | root | Sync role directory into server store |
| GET `/api/root/security/overview` | 2363 | root | Security metrics |
| POST `/api/root/security/ip-restrictions` | 2415 | root | Create IP restriction |
| DELETE `/api/root/security/ip-restrictions/:id` | 2461 | root | Delete IP restriction |
| PUT `/api/root/security/config` | 2488 | root | Rate-limit/security config |
| POST `/api/root/security/recover-account` | 2574 | root | Account recovery |
| POST `/api/root/security/users/:uid/revoke-sessions` | 2590 | root | Revoke user sessions |
| POST `/api/root/platform/reset` | 2616 | root | Authorize reset (wipe is client-side) |

**Cloudflare Worker** (`cloudflare/worker/src/index.ts:105-163`):
`OPTIONS /*` CORS preflight; `PUT /upload/{conversationId}/{uploaderId}/{fileId}`
and `GET /file/{...}` — Firebase Bearer + conversation access via Firestore
REST; R2 objects are never public (client fetches with token → blob URL).

Client bootstrap loads the public catalog, then on auth loads personal
data and, for staff, **21 whole collections** into browser memory
(`src/context/PlatformContext.tsx:288,308,340,378,412,422`;
`src/services/firestoreService.ts:766-822,831-923,925-1020`, admin loader
`:945-967`). No pagination; sorting/filtering is client-side. This is the
single biggest scaling liability to fix (§8.4).

### 3.5 Database schema: 33 Firestore collections + 1 subcollection

Sources agree closely: `src/types/platform.ts` (~30 interfaces),
`firebase-blueprint.json` (31 entities), rules match blocks
(`firestore.rules:779-1341`). Gaps: blueprint lacks `voucher_user_usage`
and support chat; `payment_attachments` has no TS type (shape inline at
`firestoreService.ts:452-460`). IDs are client-generated strings
(`makeId`, `firestoreService.ts:76-79`) duplicated inside the document
body. Timestamps mix `serverTimestamp()` writes with ISO strings in types.
Several documents denormalize `userEmail`, `planName`, `orderNo`,
class/subject/chapter IDs for display.

| Collection | Key fields | Notes |
|---|---|---|
| `users/{uid}` | profile, status, streak + aggregate counters, email preference, admin notes (`platform.ts:53-68`) | Counters incremented client-side on submit |
| `user_roles/{uid}` | role root/admin/student, suspended, assignedBy (`:70-78`) | Self-created at registration |
| `admin_permissions/{uid}` | 30 permission keys (`:14-45,80-87`) | Root-managed |
| `classes` | name, category (Primary & Junior/SSC/HSC/Free Exam), isFree, active, order, denorm counts (`:89-102`) | Public if active; **no ICAB/ICMAB/admission category** |
| `subjects` / `chapters` | class/subject FKs, order, active (`:104-132`) | Public if active |
| `questions` | FKs, text, imageUrl, **options[] + correctIndex**, explanation, difficulty, tags[], marks, negativeMarks, accessScope free/class/full, status (`:134-152`) | Readable by any signed-in user if active (§5 C2) |
| `question_imports` / `question_reports` | import counts / reason, status (`:154-178`) | Append-only / owner+admin |
| `subscription_plans` | scope class/full, classId?, months, price, promo price (`:180-194`) | Public if active |
| `subscriptions` | user, plan snapshot, scope, status, start/expiry, orderId (`:196-211`) | Forgeable (§5 C3) |
| `orders` | orderNo, plan snapshot, amounts, voucher fields, status (`:213-233`) | Price bounds in rules |
| `payments` | order, method (bKash/Nagad/Rocket/Upay/Bank), account numbers, transactionId, amount, receiptUrl, status (`:235-254`) | Sensitive: account numbers + TxIDs |
| `payment_accounts` | holder, number, methods[], bank/branch/routing, instructions (`:256-269`) | Public if active |
| `vouchers` | code, type access/discount, scope, discount params, caps, usage, validity window (+epoch dupes), allowedEmail (`:271-295`) | Enumerable (§5 H1) |
| `voucher_redemptions` | voucher, user, order?, number (`:297-306`) | Append-only |
| `voucher_user_usage/{voucherId}_{uid}` | voucher, user, count | Per-user cap doc; no TS type |
| `exam_sessions` | user, class/subject, title, mode, duration, questionIds[], status (`:321-334`) | Written **only at submit**, already `submitted` — no in-progress record |
| `exam_attempts` / `exam_answers` | counts, score, accuracy, time / per-question selection + correctness (`:336-365`) | Client-computed, client-written |
| `favourites` | user, question + denorm fields, personal note (`:367-379`) | Owner only |
| `user_question_history/{uid}_{questionId}` | last selection, correct/wrong counts, mastered (`:381-396`) | Drives wrong-only/mastered filters |
| `announcements` | target scope, display type, window (`:398-412`) | Public if active, even if targeted |
| `notifications` | user, title/message, category, read (`:414-424`) | Created client-side by other users' actions |
| `email_logs` / `email_templates` | recipients, subject, full body, status / templates (`:426-444`) | Append-only admin |
| `system_settings/global` | platform name, support email, maintenance, mode toggles, cacheVersion (`:446-459`) | Singleton |
| `audit_logs` | actor, action, target, details, `ipMetadata` (= userAgent, misnamed) (`:461-470`) | Client-written, best-effort |
| `backups` | label, size, collections, **payloadJson = whole-DB snapshot in one string field** (`:472-482`) | Backup inside the DB it backs up |
| `policy_versions/current` / `policy_acceptances/{uid}` | version, terms/privacy, re-accept flag / acceptance (`:484-503`) | No version history kept |
| `payment_attachments` | user, folder, contentType, **base64 dataUrl in Firestore**, size | Fallback file path |
| `support_conversations` + `messages` subcollection | owner, status, last-message preview / sender, text ≤5,000, attachment metadata | Only realtime (`onSnapshot`) use |

Server-side state is separate: the whole security state (sessions,
devices, incidents, hijack reports, IP restrictions, security events,
rate windows, used TxIDs, exam sessions with answer snapshots, role
directory, metrics) is **one JSON document** (`server/securityStore.ts:74-99`),
persisted to a file (`SECURITY_STATE_PATH` or a `/tmp/...` default,
`:135-145`) with optional whole-state Redis REST sync, last-writer-wins
(`:207-268`). On shared cPanel this must become MySQL tables (§5 H6).

### 3.6 Auth flow and roles

- **Identity: Firebase Auth, Google popup only.** No email/password,
  phone, registration form or password reset
  (`src/lib/firebase.ts:57-60`, `src/context/PlatformContext.tsx:447-483`).
  Sign-out revokes the bound session best-effort, then signs out
  (`:485-498`).
- **Two authorization planes that do not agree.** (1) Firestore/Storage
  rules read `user_roles/{uid}` + `admin_permissions/{uid}`
  (`firestore.rules:30-51`) — where almost all data lives, written
  directly from the browser. (2) Express verifies the Firebase ID token
  (`server/appFactory.ts:290`, no revocation check), requires verified
  email (`:566`), then resolves role/permissions from its **own**
  `roleDirectory` (`:574-593`) — it never reads Firestore. That directory
  is populated only by session establishment and by Root manually calling
  `POST /api/root/roles/sync`. Consequence: a newly promoted admin's first
  server session is `student`; a demoted admin keeps server-side admin
  until Root re-syncs. Revocation is eventually consistent by manual
  client action, not authoritative.
- **Bootstrap Root is a hard-coded personal email** (redacted here) in
  four places: `server/appFactory.ts:257` (fallback when
  `INITIAL_ROOT_EMAILS` is unset), `firestore.rules:26-28`,
  `storage.rules:67`, `src/services/firestoreService.ts:195`; also in
  `.env.example` and `security_spec.md`. It bypasses suspension and
  cannot be rotated without a code + rules redeploy. Compromise of that
  one Google account = permanent Root.
- **Roles:** `root` (all), `admin` + 30 granular permission keys
  (`src/types/platform.ts:14-45`, `hasPermission` in
  `src/utils/platformLogic.ts:47-55`), `student`, plus unauthenticated
  guest for the free exam. Account status
  `active|suspended|banned|revoked` (`platform.ts:2`). Granular
  permissions are enforced in UI and Express, but in Firestore **only**
  for live support (`manage_support`); everywhere else `isAdmin()` alone
  suffices (§5 H2).
- **Device/session layer:** WebCrypto ECDSA P-256 non-extractable key in
  IndexedDB (`src/lib/deviceSecurity.ts:15-23,170-210`), in-memory session
  id, per-request signature, server risk scoring, max 5 sessions, 12 h
  TTL (`server/securityStore.ts:54-67`). Well built — but optional in
  practice (§5 H3).
- **No own cookies/JWT:** Bearer Firebase ID token in `Authorization`
  header, so classic CSRF is largely moot today; CORS allowlist 403s
  cross-origin `/api` calls carrying an `Origin` header
  (`server/appFactory.ts:350-383`). The rebuild's cookie sessions must add
  CSRF protection (§11.4).
- **App Check** initializes only if a reCAPTCHA Enterprise site key is in
  the committed config (`src/lib/firebase.ts:44-55`); console enforcement
  is unverifiable from the repo. Turnstile is effectively unused (§5 M6).

### 3.7 Environment variables (names only) and drift

`.env.example` lists 31 names: `GEMINI_API_KEY`, `APP_URL`, `NODE_ENV`,
`INITIAL_ROOT_EMAILS`, `FIREBASE_PROJECT_ID`, `FIREBASE_DATABASE_ID`,
`FIREBASE_STORAGE_BUCKET`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`,
`SMTP_USER`, `SMTP_PASS`, `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME`,
`SESSION_SIGNING_SECRET`, `ALLOWED_ORIGINS`, `TRUSTED_PROXY_HOPS`,
`TRUSTED_PROXY_CIDRS`, `TRUSTED_CF_PROXY`, `REDIS_REST_URL`,
`REDIS_REST_TOKEN`, `SECURITY_STATE_PATH`, `RATE_LIMIT_WINDOW_MS`,
`RATE_LIMIT_MAX_REQUESTS`, `TURNSTILE_SECRET_KEY`,
`VITE_TURNSTILE_SITE_KEY`, `VITE_RECAPTCHA_ENTERPRISE_SITE_KEY`,
`BACKUP_ENCRYPTION_ENABLED`, `BACKUP_RETENTION_DAYS`, `CACHE_TTL_SECONDS`.

Drift found:

- **Used in code, missing from example:** `PORT` (`server.ts:9`),
  `VITE_SUPPORT_FILES_URL` (`src/pages/LiveSupportPage.tsx:40`),
  `SMTP_FROM` (`server/appFactory.ts:145` — the example's
  `SMTP_FROM_EMAIL` is never read: a config bug), `SMTP_REQUIRE_TLS`
  (`:170`), `SMTP_REJECT_UNAUTHORIZED` (`:147`), `DISABLE_HMR` (dev).
- **In example, never read:** `FIREBASE_PROJECT_ID`,
  `FIREBASE_DATABASE_ID` (Worker uses `FIRESTORE_DATABASE_ID`),
  `RATE_LIMIT_WINDOW_MS`, `RATE_LIMIT_MAX_REQUESTS`,
  `VITE_TURNSTILE_SITE_KEY`, `BACKUP_ENCRYPTION_ENABLED`,
  `BACKUP_RETENTION_DAYS`, `CACHE_TTL_SECONDS`.
- Firebase client config comes from committed
  `firebase-applet-config.json` (`src/lib/firebase.ts:6,56-58`), not env.
- Worker env: `SUPPORT_FILES` (R2 binding), `FIREBASE_PROJECT_ID`,
  `FIRESTORE_DATABASE_ID`, `ALLOWED_ORIGINS`
  (`cloudflare/worker/wrangler.toml`).
- Hard-coded fallbacks to remove: default Root email, localhost origins
  always allowlisted (`server/appFactory.ts:267-270`).

Rebuild rule: `.env.example` with placeholders only, validated at boot,
fail-closed in production when a required secret is missing (§11.12).

### 3.8 External services today

Firebase Auth/Firestore/Storage/App Check; Google Gemini
(`@google/genai`, AI question import, `server/appFactory.ts:1671`); SMTP
via nodemailer, sent inline with no queue (`:1913-2063`); Cloudflare
Turnstile (unused in practice); Cloudflare Worker + R2 (support files
only); optional Upstash/Redis REST (security-state sync); Google Fonts.
**Payments: no gateway at all** — fully manual MFS/bank verification
(§4.5). No Cloudflare Realtime yet; chat is Firestore `onSnapshot`.

### 3.9 Tests present

No `test` script; CI runs typecheck, build, and
`node --import tsx --test server/security.test.ts firestore.rules.test.ts`
(`.github/workflows/ci.yml`). `src/utils/platformLogic.test.ts` exists but
is **not** run in CI.

- `server/security.test.ts` (1,438 lines, 10 suites): real HTTP-level
  tests with a fake token verifier — auth/RBAC/IDOR, rate limiting,
  anti-scraping, financial tampering, CSP/CORS, session hijacking,
  uploads, reset. Good, but server-plane only.
- `firestore.rules.test.ts` (16 tests): **string-`includes` assertions on
  rule text**, not emulator tests. It "passes" the voucher-enumeration
  hole and misses the question-bank and subscription-forgery holes
  entirely (§5 M8).
- `src/utils/platformLogic.test.ts` (8 tests): permissions, access/expiry,
  voucher math, exam selection/grading, bulk-import validation.
- No coverage of `firestoreService`, PlatformContext, the Worker, email
  or AI endpoints. No dependency audit or secret scanning in CI.

---

## 4. Feature inventory — the parity baseline

Status tags: **[impl]** implemented against Firestore/Express/Worker;
**[local]** browser/local-only state; **[seed/demo]** seeded or fallback
data; **[stub]** UI present, no persistence/effect; **[partial]**;
**[dead]** exported but unrouted/unused; **[absent]** does not exist.
Phase 2 parity means every **[impl]** row works in the rebuild; every
other tag needs an explicit keep/fix/drop decision (§14).

### 4.1 Public / guest

- **Landing [impl]** (branch): Bangla-default hero, live counts (active
  classes, free MCQ count), class-path cards, feature cards, plan cards,
  CTAs to free exam/classes/plans, own language toggle
  (`src/pages/PorikkhaLanding.tsx:18-59`).
- **Catalog browsing [impl]:** Classes page with category grouping/filter
  and free vs paid lock state; Class detail with subjects grid and
  paid-access gate; Subject chapters with counts, All-Chapters Exam and
  per-chapter Exam launch (`src/pages/StudentAcademicPages.tsx:489-901`).
- **Free exam as guest [impl]:** setup/runner/results without auth for
  free scope; guest attempt not persisted; favourites/reports prompt
  sign-in.
- **Plans [impl]:** public listing, all/full/class filter, promo price
  display, create order (auth) (§4.5).
- **Login [impl]:** Google popup only
  (`src/pages/PublicPages.tsx:384-446`). No email/password, registration
  or reset. Firebase-config warning when unconfigured; free-exam link;
  terms/privacy links.
- **Terms/Privacy [impl]:** rendered from Firestore policy version (seed
  fallback), cross-linked (`:447-489`).
- **Contact [stub]:** form validates and shows a success toast but
  **persists/sends nothing** (`:497-505`). The page also publicly shows a
  "setup guide" describing Firebase/root-bootstrap/storage architecture
  (`:612-640`) — internal deployment detail that must not be republished.
- **Maintenance page [impl]:** message/ETA from settings, root shortcut
  (`:645-679`).
- **i18n [impl, branch]:** Bangla default, English toggle, dictionary +
  DOM-attribute translation, preference in localStorage. String-matching
  based; untranslated strings silently stay English (§8.2).
- **Theme [impl]:** light/dark persisted, respects `prefers-color-scheme`
  initially; reduced-motion handling; offline banner.

### 4.2 Student — exam engine (core)

- **Exam creation is student-configured, not admin-scheduled.** There is
  **no admin exam/test entity**: no scheduled exams, batches, cohorts,
  leaderboards or exam windows anywhere in types/routes. An "exam" is an
  ad-hoc generated set from the question bank; admins control only the
  bank plus `practiceModeEnabled`/`examModeEnabled` flags. **This is the
  biggest product gap vs ICAB/ICMAB/admission model-test expectations**
  (flexibility decision, §11.15).
- **Setup [impl]** (`src/pages/ExamEnginePages.tsx:46-557`): class (only
  accessible classes listed), subject, multi-select chapters (empty =
  all), practice/exam mode, question-count presets + custom quantity +
  ALL, duration minutes (free numeric, default 15), difficulty
  All/Easy/Medium/Hard, toggles for randomize questions/options,
  only-wrong, only-unanswered, exclude-mastered, include-answered; live
  eligible/planned count; validation. `ExamConfig`
  (`src/types/platform.ts:309-325`) also supports `customQuestionIds`
  (retry-incorrect, wrong/favourite drills) and title.
- **Question selection [impl]** (`src/utils/platformLogic.ts:205-304`):
  active only, class/subject/chapter or custom-ID pool, difficulty +
  history filters, dedupe, Fisher-Yates shuffle of questions/options with
  option-index remapping. Practice mode embeds correct answer +
  explanation in the prepared question; exam mode strips them from the
  prepared copy (`:291-297`) — but full source questions with answers
  remain in client memory (§6).
- **Session start [impl]:** tries `POST /api/exams/session`, falls back to
  a local session id on failure; active exam stored in context only.
- **Runner [impl]** (`ExamEnginePages.tsx:558-1289`): one question at a
  time; MathText rendering (Bangla + `x^2`, `H_2SO_4`, `\sqrt{}`, `\log{}`
  style notation); optional question image; difficulty/marks/negative
  marks/source/tags display; option select/change; prev/next; **question
  palette** bottom-sheet (answered/flagged/current, jump-to, submit);
  **flag for review** (in-memory only, not in autosave); progress
  bar/counts; keyboard navigation; favourite toggle; report-question
  modal (reason enum + suggestion → `question_reports`).
- **Practice mode [impl]:** instant correct/wrong reveal + explanation;
  exam mode reveals nothing until results (in the UI — see §6).
- **Timer [impl, client-side]:** countdown, urgency tones under 5 min /
  1 min, auto-submit at zero. No server-enforced deadline, no pause, no
  per-question timer, no time-per-question capture. Refresh loses the
  active exam. **No resume-after-reload, no single-active-attempt rule.**
- **Autosave [local]:** answers + current index to `sessionStorage`,
  restored on mount, cleared on submit; flags/timer not saved; not synced
  to server; offline is banner-only, submit requires network.
- **Submit/grading [impl]:** confirm dialog with answered/unanswered
  counts, submit lock, `POST /api/exams/grade` with source questions +
  option order + answers + time spent; grading math
  (`platformLogic.ts:334-416`): +marks correct, −negative marks wrong, 0
  unanswered, score/maxScore, accuracy %, average seconds/question,
  chapter breakdown, per-question review. Signed-in results persist via
  client writes (`persistExamResult`, `firestoreService.ts:1013+`);
  guest = review only.
- **Question types: single-correct MCQ only** (`options: string[]`, one
  `correctIndex`, editor enforces ≥2 options, default 4;
  `platform.ts:130-150`). No multi-select, true/false type, written,
  numeric, matching, passage/stimulus sets, per-option images or
  per-option explanations (flexibility decision, §11.15).
- **Results [impl]** (`ExamEnginePages.tsx:1290-1515`): accuracy ring,
  score/correct/incorrect/unanswered/time cards, chapter-wise chart,
  question-by-question review with all/incorrect/correct/skipped filter,
  explanations, **Retry Incorrect** drill. Detailed review only from
  in-memory state; revisiting an old attempt from History shows summary
  without per-question review **[partial]**. No share/print/export/
  certificate/rank/percentile.
- **History [impl]:** search by title, attempt list (exam, class/subject,
  mode, score, accuracy, date) → results. No delete/export/filters.
- **Wrong questions [impl]:** unmastered/all toggle, subject filter, list
  with correct answer, launch drill. Mastery from
  `user_question_history`.
- **Favourites [impl]:** class + difficulty filters, personal note per
  favourite, remove, practice launch.
- **Analytics [impl, client-computed]:** mastered count/ratio, study
  streak, accuracy trend (last 5/10/20 attempts labelled
  daily/weekly/monthly — window sizes, not calendar buckets), subject
  mastery, strongest/weakest chapters. No server analytics, no cohort
  comparison.
- **Dashboard [impl]:** welcome, first active announcement, focus card,
  stats, accuracy chart, quick counts, subscription status + CTAs,
  subjects needing focus, free-exam diagnostic, recent attempts.
- **Notifications [impl]:** list, unread count, mark one/all read.
  Created on payment approval/rejection, subscription grant, voucher
  redemption, announcements, policy/system events. **No push/email/SMS
  delivery; no realtime listener** — loaded on refresh/login.
- **Profile [impl]:** display-name edit, email-notification preference,
  theme toggle, role/status, policy acceptance record, security link.
  No avatar upload UI, account deletion/export, or class/level fields.
- **Policy re-acceptance [impl]:** acceptance record; editor can require
  re-acceptance.
- **Student security [impl]** (`src/pages/SecurityPages.tsx:223-790`):
  bound-device status, bind/re-bind, active/recent sessions (device,
  browser, IP, risk, status), revoke one/others, delete/clear sessions,
  registered devices, incident acknowledge (Google re-auth) / report
  hijack, own hijack reports; compromised-session interstitial
  (`:34-222`). Backed by the Express security API.

### 4.3 Access control / subscriptions (student view)

Access scopes: question `free|class|full`; plan `class|full`; class
`isFree` flag. `hasClassAccess` (`platformLogic.ts:66-87`): free class,
root/admin, active full subscription, or active class subscription.
Locked class/subject → upsell to plans/redeem; setup lists only
accessible classes. **Subscriptions page [impl]:** active/past
subscriptions with expiry, order history, Pay Now/Details → order page
(`src/pages/MonetizationPages.tsx:815-999`). All of this is enforced
client-side today; the rebuild enforces it in SQL (§11.5).

### 4.4 Payments and vouchers (manual, Bangladesh MFS)

- **Plans → order [impl]** (`MonetizationPages.tsx:45-230`): filter, plan
  cards, create order via `POST /api/orders/calculate`, order persisted
  to Firestore, redirect to `/order/:orderNo`. On branch HEAD a discount
  voucher **cannot** be applied at creation — only afterwards on the
  payment page (`0208295`).
- **Order payment page [impl]** (`:231-711`): summary
  (original/discount/final), apply discount voucher (atomic Firestore
  transaction, only before payment submitted), choose receiving payment
  account (instructions, account number, methods), submit manual payment:
  method (bKash/Nagad/Rocket/Upay/Bank Transfer), sender number,
  transaction ID (duplicate check client-side + server validate call),
  bank name if transfer, amount, receipt image upload (Firebase Storage;
  legacy URL resolution), submission history; states pending_payment /
  pending_verification / rejected-with-reason (resubmit) / paid.
  **No payment gateway** (open decision §14.3).
- **Access voucher redeem [impl]** (`:712-814`): code → server
  redeem-check + Firestore redemption → instant subscription activation +
  notification. (Forgeable today — §5 C3.)
- **Voucher model [impl]** (`platform.ts:269-308`): access vs discount;
  percentage/fixed, max discount cap, min order, max redemptions, max
  per user, start/expiry, allowed-email restriction, class/full scope,
  duration; redemption records + per-user usage docs.

### 4.5 Admin console (permission-gated; root passes all)

30 permission keys; nav + section gated in UI; admin datasets bulk-loaded
(21 collections, §3.4).

- **Overview [impl]:** counts (users, active subs, pending payments,
  question bank), quick tiles, pending payment queue, recent audit
  activity.
- **Users & Access [impl]:** search, status filter, inspector (stats,
  subscriptions, orders, internal notes), status changes
  active/suspended/revoked/banned (revoke also revokes subscriptions),
  manual subscription grant. No user creation/invite, impersonation, or
  per-user attempt drill-down.
- **Classes/Subjects/Chapters CRUD [impl]:** create/edit, category,
  description, display order, active toggle, delete, parent selectors,
  counts. (Cascade behaviour on delete is unspecified — rebuild must
  define it: restrict vs soft-delete.)
- **Question Bank [impl]:** manual MCQ editor — cascade selectors,
  Bangla/math text, 4 option fields (≥2 non-empty saved), correct-option
  radio, explanation, difficulty, access scope, status
  active/draft/archived, marks, negative marks, diagram image upload,
  live student preview; bank table with search + filters, **renders first
  60 only**, edit, archive/restore, permanent delete. Tags/source exist
  in type/import but have **no editor fields**.
- **JSON bulk import [impl]:** target taxonomy/scope, paste or drop file,
  validation (shape, options, correctIndex, duplicates vs bank/within
  batch), validation report, commit valid items, import record.
- **Gemini AI import [impl, external dependency]:** paste raw MCQ text +
  instructions → `POST /api/ai/extract-questions` → extracted list with
  ambiguity/duplicate flags → per-item edit/approve → import approved
  only; import record. Requires `GEMINI_API_KEY`; human approval before
  import is the right pattern (§12 on cost).
- **Import history [impl]; Reported questions [impl]:** status filter,
  quick-fix editor, resolve/dismiss.
- **Payments & Orders [impl]:** tabs, status filter, search
  (order/email/sender/TxID), receipt preview, internal notes,
  approve (activate/extend subscription, order paid, notification, audit)
  / reject with reason; order list.
- **Payment accounts [impl]:** CRUD receiving accounts — holder, number,
  type, methods, bank/branch/routing, instructions, active.
- **Subscription plans CRUD [impl]; Subscriptions [impl]:** search,
  filter, extend, revoke/cancel, reactivate.
- **Vouchers [impl]:** create single/batch access/discount vouchers (all
  model fields), list with usage, activate/deactivate/delete, redemption
  history. Includes a one-off legacy date migration run on mount
  **[migration-in-UI]** — rebuild does migrations properly.
- **Announcements [impl CRUD / partial consumption]:** target scope
  global/class/subscription/user, display banner/modal/notification,
  important flag, window. Student side shows only the first active
  announcement on the dashboard; modal/notification types and target
  scoping are not visibly enforced **[partial]**.
- **Email Center [impl, SMTP-dependent]:** verify SMTP, send individual
  or bulk (all/active/subscribed) via nodemailer, templates CRUD, logs.
  No scheduling; no unsubscribe handling beyond the profile flag.
- **Audit logs [impl]:** searchable list. Entries are **client-written**
  (actor from auth) — trust model fixed in rebuild (server-written only).
- **Hijack reports [impl]:** stats, filters, forensic detail, dismiss,
  block/restrict source (IP/CIDR, device).
- **Live Support Inbox [impl, branch]:** §4.6.
- **Ops panels (shared admin/root)**
  (`src/components/ConsoleOperationsPanels.tsx`): System Health
  (`/api/health` + Firestore ping, copyable diagnostic); Maintenance
  toggle/message/ETA (scheduled-maintenance fields exist but **no
  scheduler exists in the repo [partial]**); Cache Control (Express
  in-memory counters **[local]**); Backups & Restore (snapshot collections
  into a Firestore document's `payloadJson`, verify, download, restore —
  **backup stored in the same DB it backs up**, document-size limits
  apply); Policies Editor (terms/privacy, version bump, re-acceptance).

### 4.6 Live support chat [impl, branch] — text only

Student gets their own conversation (created on first send); staff (root
or `manage_support`) get an inbox of all conversations sorted by update.
Firestore `support_conversations` + `messages` with `onSnapshot` realtime
(`src/pages/LiveSupportPage.tsx:77-259,97-115`); text messages (5,000
chars); attachments (image/video/audio/pdf/zip/docx/xlsx/txt, 30 MB) to
private R2 via the Worker with legacy Firebase Storage fallback; voice
recording via MediaRecorder; rendering by attachment kind; last-message
preview/unread metadata; mobile list↔thread navigation; denied screen
for admins without the permission.

**Scope clarification (binding for Phase 2):** live support is **text
chat only — no audio/video calls, ever.** Voice *notes* (recorded audio
attachments) exist today; whether they survive is a parity detail, but
they are file attachments, not calls, and need no realtime-media
infrastructure. **Not present today:** typing indicators, read receipts,
assignment/claim, close/resolve workflow, canned replies, search,
new-message notifications, guest support. Behaviour parity for the
rebuild = realtime text delivery + staff inbox + attachments; transport
changes from Firestore listeners to Cloudflare (§11.10).

### 4.7 Root console (superset)

- **Executive dashboard [impl]:** KPIs, revenue/payment-method breakdown,
  approved-payments trend, question bank by class, governance activity —
  client-computed from bulk-loaded datasets.
- **Admin management [impl]:** assign admin/root by email/UID lookup,
  promote/demote/remove (final-root protection), role sync to the
  security server so sessions revoke on demotion.
- **Permission matrix [impl]:** per-admin 30-permission toggles, presets
  (Content Moderator / Finance Admin / Support Admin / Full Admin /
  Clear All), save + sync + audit.
- **Platform settings [impl]:** platform name, support email, maintenance
  fields, practice/exam toggles, infrastructure summary, verify-&-seed
  utility, **danger zone: reset whole platform** (typed confirmation,
  optional reseed; client-side wipe of Firestore collections + server
  reset, preserving root + audit).
- **Security Center [impl]:** overview stats, top rate-limited endpoints,
  IP/CIDR allow/block CRUD, security event log, per-category rate-limit
  policy editor, emergency account recovery, revoke user sessions,
  platform security reset. Backed by the Express security engine/store
  **[server-local state]**.
- Plus reused admin sections: users, payment verification, payment
  accounts, announcements, emails, audit logs, hijack reports,
  health/maintenance/cache/backups/policies, support inbox.

### 4.8 Seed / demo baseline [seed/demo]

`src/data/seedData.ts` (777 lines): 13 classes (Free Exam + Class 1–12),
14 subjects (classes 1–7 are empty shells), 15 chapters, 22 questions
(12 free + 10 paid), 6 plans, 3 payment accounts, 2 vouchers,
1 announcement, 2 email templates, settings (platform name still
"ApexMCQ Academy"), 1 policy version. Context initializes from seed, then
overwrites from Firestore; the public catalog **silently falls back to
seed** if Firestore is empty/unreachable
(`firestoreService.ts:786-813,900-922`); root sign-in seeds Firestore if
empty (`:268-276`). A fresh deploy therefore *looks* populated before any
real content exists, and users can be shown fake classes/plans/prices
with no banner (§7). Parity tests must not mistake seed counts for a real
catalog. Seed voucher codes and payment accounts ship in the client
bundle (§5 C5 — values redacted). Old `LandingPage`
(`src/pages/PublicPages.tsx:26`) is **[dead]** but still bundled.

### 4.9 Stub / partial / absent — explicit parity decisions

1. Contact form: **[stub]** — no persistence/send.
2. Announcement modal/notification + targeting: **[partial]** consumption.
3. Maintenance scheduling: **[partial]** — fields/UI, no scheduler.
4. Exam resume after reload / cross-device: **[absent]**.
5. Server-enforced timer, single active attempt, anti-cheat
   (tab-switch/fullscreen/copy block): **[absent]**.
6. Admin-scheduled exams/model tests, batches, leaderboard/rank,
   certificates: **[absent]** entirely.
7. Question types beyond single-correct MCQ; passage sets: **[absent]**.
8. Old-attempt review rehydration; share/print/export: **[absent/partial]**.
9. Push notifications, email verification, password auth, phone/OTP:
   **[absent]** (Google only).
10. Payment gateway: **[absent]** — manual TxID verification only.
11. Support assignment/close/typing/read-receipts/search: **[absent]**.
12. Cache/backup/health: **[server-local]** in-memory cache, backup JSON
    inside Firestore, health = self-report + ping.
13. Analytics: **[local]** browser-computed from fully loaded datasets.
14. Old LandingPage, avatar upload path: **[dead]**.
15. **ICAB/ICMAB/university-admission taxonomy: [absent].** Category enum
    is school-only (`Primary & Junior|SSC|HSC|Free Exam`,
    `platform.ts:3`); the class→subject→chapter model must stretch or
    extend (track → level/paper → chapter/topic) for professional and
    admission content. This is a schema decision, not just data entry
    (§11.3).
16. i18n: **[partial by design]** — dictionary string-matching; dynamic
    and user content (questions, announcements) is not translated; Bangla
    covers UI chrome only, and not all of it (§8.2).

### 4.10 Parity count

5 public + 3 catalog + 3 exam + 3 monetization + 9 student + 2 support
routes; 24 admin sections; 18 root sections (many shared); gates for
maintenance/banned/compromised/404. Student flows: dashboard, catalog,
setup, runner (practice/exam), results+retry, history, wrong,
favourites+notes, analytics, notifications, plans, order+manual payment,
voucher redeem, subscriptions, profile, security/sessions, live support.
Admin flows: overview, users, taxonomy CRUD, question CRUD, JSON import,
AI import, import history, reports, payments/orders, payment accounts,
plans, subscriptions, vouchers, announcements, email center+templates,
audit logs, hijack reports, support inbox, health/maintenance/cache/
backups/policies. Root adds: executive analytics, admin/role management,
permission matrix+presets, platform settings, seed utility, whole-
platform reset, security center.

---

## 5. Security audit (severity-ranked)

Static code/rules/history audit of branch HEAD. No live Firebase or
Cloudflare project was probed; deployed rules/console settings may differ
from the repo. Findings C2/C3/H1 are rule-semantics conclusions from the
committed rules text — they should be confirmed with the Firestore
emulator before being quoted as exploited in production, but the rules as
written permit them. Secret values are described by type/location only.

### 5.1 Critical

**C1. Committed live security state in git history
(`.security-state.json`).** Added in `fbac9ff` (still on `main`), deleted
on this branch in `bfd7cf6`; deletion does not purge history. Content by
type/count: 13 session records (8 active at commit time, 10 root-role)
with plaintext session ids, user ids/emails, IPs, UA history, device
hashes; 3 device records with public-key JWKs and IPs; 1 unsubmitted exam
session with 10 question snapshots including answers; role directory; 14
security events. Session ids are bearer-equivalent for the bound-session
layer (replay still needs a Firebase token + device signature, and the
12 h TTL means these specific sessions are long expired), but the file
proves the state store was committed once and could be again.
`.gitignore` now covers it. **Rebuild requirement:** purge history
(`git filter-repo`/BFG) or start the Porikkhar Hall repo clean, rotate
`SESSION_SIGNING_SECRET`, treat all identifiers in it as disclosed. Do
not carry this history forward.

**C2. Any signed-in user can read the entire active question bank, with
answers, regardless of payment.** `firestore.rules:883-884` allows
get/list if `accessScope == 'free'` (even unauthenticated) **or**
`isSignedIn() && status == 'active'`. Question documents necessarily
contain `correctIndex` + `explanation` (`firestore.rules:143-166`). No
subscription/entitlement check exists in rules. The client's
entitlement-scoped loading (`firestoreService.ts:862-906`) is cosmetic: a
free student with the public Firebase config can list active questions
directly and harvest paid content + answer keys, defeating monetization
and exam integrity. **The current system has no server-side question
confidentiality at all.**

**C3. Access-voucher → subscription forgery (free full-platform
access).** Subscription creation (`firestore.rules:943-958`) allows a
student to create an `active` subscription of any scope/class/expiry if a
matching `voucher_redemptions` document exists-after with their uid and
`voucherType == 'access'`. But access-type redemption creation
(`:1051-1061`) validates **nothing** about the voucher: no existence,
active flag, dates, `maxRedemptions`, `maxPerUser`, `allowedEmail`,
scope or duration linkage (contrast the discount path, `:379-558`, which
is elaborately cross-checked). One batch — fake redemption + full scope,
expiry years out — grants full access. The honest client flow
(`firestoreService.ts:666-728`) also relies on client-side validation and
a stale-read `currentUsage + 1` batch update (not a transaction, despite
the name `redeemAccessVoucherAtomic`), so honest-path over-redemption
races exist; `POST /api/vouchers/redeem-check`
(`server/appFactory.ts:1613-1668`) trusts a fully client-supplied voucher
record and authorizes nothing in Firestore.

**C4. Exam integrity is client-authoritative end to end.** Detailed in
§6. In short: answers load into browser memory, the grading snapshot is
built from client-supplied questions/marks, fallback grading needs no
session at all, the timer and time-spent are client-computed, results are
client-written with no score recomputation in rules, and there is no
single-active-attempt constraint.

**C5. Seed vouchers and paid seed content ship in the client bundle.**
`src/data/seedData.ts:650` contains live-looking voucher codes (one
discount, one access; values redacted) and `:611` seed payment accounts;
seeded into Firestore on first root sign-in
(`firestoreService.ts:276-337`). Anyone can extract the codes from the
public JS bundle and redeem them — and per C3 they don't even need them.
Rebuild: seed server-side with codes generated at deploy time, never in
client code.

### 5.2 High

**H1. Voucher enumeration via the `limit <= 1` list rule.**
`firestore.rules:1033-1035`: any signed-in user may `get` any voucher by
id, and `list` active vouchers if `request.query.limit <= 1`. Repeated
`limit(1)` queries with `orderBy`/`startAfter` cursors walk the whole
active voucher collection one document at a time, harvesting every code,
discount and `allowedEmail`. Voucher ids are deterministic from the code
(`src/pages/AdminConsolePages.tsx:3340`), so `get` by guessed code
confirms existence/value. The rules test asserts the string exists, not
the semantics (§5.4 M8).

**H2. Granular admin permissions are not enforced in Firestore — any
admin is effectively full admin for data.** `isAdmin()`
(`firestore.rules:39-47`) gates create/update/delete for taxonomy,
questions, plans, payment accounts, vouchers, announcements, email,
settings, audit logs and backups, and read of users/orders/payments/
subscriptions/exam data. An admin granted only e.g. `view_dashboard`
can, via direct SDK calls: approve payments / create subscriptions for
anyone (including self-grant, bypassing the payment self-approval block
at `:1006-1013`), edit prices, create vouchers, read/download backups
containing voucher codes + answers (`:1259-1267`; payload built in
`src/components/ConsoleOperationsPanels.tsx:732-779`, unencrypted despite
`BACKUP_ENCRYPTION_ENABLED` in `.env.example` being read nowhere), read
audit logs, change maintenance mode. Admin order update has no
`affectedKeys` restriction (`:985-993`). UI permission gating is not a
boundary.

**H3. Device-bound session is bypassable; step-up never enforced;
`isReauth` client-trusted.** `authenticate()` verifies the bound session
only **if** `X-Apex-Session-Id` is present; `requireSessionBinding` is
never set `true` on any route (check at `server/appFactory.ts:650-655`).
A stolen Firebase ID token works from anywhere with no device proof, and
direct Firestore access bypasses the layer entirely. `requiresStepUp` is
set (`server/securityEngine.ts:771,792,1125`) and toasted
(`PlatformContext.tsx:404-406`) but never gates an operation. Session
establishment trusts body `isReauth` (`server/appFactory.ts:886`) with no
`auth_time` freshness check, so a token holder registers a new device as
"verified". Establishment also **overwrites the stored public key** for
an existing `deviceId` with no proof of possession of the old key
(`securityEngine.ts:725-734`), and the signature covers only
`ts.method.path.sessionId` — no body hash/nonce — so a captured header
set replays for 5 minutes with a tampered body. `verifyIdToken` without
revocation check (`server/appFactory.ts:290`) means disabled/deleted
users' tokens work until expiry (~1 h).

**H4. Banned/suspended status and maintenance mode are client-only.**
`users.status` is enforced only by a React screen for `banned`
(`src/App.tsx:190-194`); Firestore `isSignedIn()`
(`firestore.rules:10-12`) and Express `authenticate()` never check it. A
banned student retains full direct-SDK and API access. Maintenance mode
likewise (`src/App.tsx:180-189`).

**H5. Payment integrity gaps around a good order-pricing core.** Keep:
order-creation price validated against the plan catalog in rules
(`firestore.rules:234-248,972-984`, no voucher fields at create) and
discount-voucher application as a genuinely atomic cross-document
transaction (`:379-558`). But: payment creation (`:997-1005`) has no
linkage to an owned order, amount, receiving account or TxID uniqueness —
arbitrary pending payments can be planted (queue spam / approval social
engineering). Global TxID dedupe exists only in the optional server call
(`server/appFactory.ts:1538-1610`), which trusts client
`amountPaid`/`expectedAmount` (both set to `finalAmount` by the client,
`MonetizationPages.tsx:340-345`), **burns the TxID before any
order/payment exists** (griefing: pre-burn someone else's TxID), and is
not required by rules. `POST /api/orders/calculate`
(`server/appFactory.ts:1493-1535`) trusts client prices; its HMAC
`orderSignature` is never verified anywhere. Admin approval is a
non-atomic 3-write client sequence (`AdminConsolePages.tsx:2698-2747`) —
partial failure leaves paid-but-no-subscription or approved-twice states;
no idempotency key.

**H6. Security-state store: whole-state JSON, plaintext session ids,
racy multi-instance semantics.** `server/securityStore.ts`: default path
under `/tmp` (predictable, shared-hosting hostile, `:134-137`), whole
state (sessions keyed by plaintext id, exam snapshots with answers, IPs,
role directory, used TxIDs) as one JSON blob, temp-file mode `0600` +
rename (`:178-195`), persist errors swallowed. Optional Redis REST sync
is whole-blob last-writer-wins with fire-and-forget push (`:197-224`) and
boot-only pull — concurrent instances lose revocations, rate-limit and
TxID records. No file locking. `SESSION_SIGNING_SECRET` falls back to a
per-process random value (`server/securityEngine.ts:18-19`) — silently
invalidating hashes across restarts instead of failing closed. **This
design must not be carried to cPanel; MySQL rows with unique constraints
are the fix.**

### 5.3 Medium

**M1. Rate limiting is IP-only in practice and absent on the data
plane.** Every route runs `applyRateLimit` **before** `authenticate()`,
so per-user buckets (`server/rateLimiter.ts:121-130`) never engage;
shared school NATs share one bucket and can be temp-banned collectively.
Firestore, Storage and the R2 Worker have no rate limiting/quota:
support spam, 30 MB uploads, question-bank scraping (C2) and voucher
probing (H1) are unthrottled except by Firebase billing. The
anti-scraping tracker only sees the unused `/api/questions/query` and
exam-session endpoints. Policies themselves are sane (fail-closed for
auth/financial/admin/infra, fail-open student).

**M2. Uploads: three paths, inconsistent validation, bearer download
URLs, no quotas.** (a) Express `/api/uploads/file`
(`server/appFactory.ts:1783-1910`): good magic-byte sniffing
(PNG/JPEG/WebP/PDF) with per-folder caps, but returns a **download-token
URL** (`:1872-1885`) — a permanent bearer capability stored in Firestore;
anyone with the link reads the receipt. No per-user quota; base64-in-JSON
inflates payloads. (b) Direct Storage rules (`storage.rules:31-61`):
`questions/{uid}/` upload allowed for **any signed-in user** (server
admin check bypassed via SDK), read for any signed-in; only
client-declared `contentType` checked, no magic bytes; overwrite allowed.
(c) Firestore fallback attachments (`firestoreService.ts:424-465`):
base64 `dataUrl` in Firestore; rules check folder/type/size fields but
not that `dataUrl` matches the claimed type — arbitrary `data:` payloads
storable; question/avatar attachments readable by any signed-in user.

**M3. R2 support Worker: sound auth core, weak file handling.**
`cloudflare/worker/src/index.ts`: exact-origin CORS allowlist (note:
`Origin` is spoofable by non-browsers, so it is not an auth control),
conversation authorization via Firestore REST so rules decide, plus
independent RS256 ID-token verification with aud/iss/exp/iat checks — but
no `email_verified`, revocation or `auth_time` check. Upload trusts the
`Content-Type` header, **no magic-byte validation**, allowlist includes
zip/Office/text/gif; whole 30 MB body buffered via `arrayBuffer()`
(memory/DoS); no rate limit/quota; client-chosen `fileId` with PUT
**overwrite** — an attachment already referenced by a message can be
silently replaced (evidence tampering). Download served `inline` with
attacker-chosen content type + `nosniff` but no
`Content-Security-Policy: sandbox`. Support message rules accept an
arbitrary attachment `url` string (`firestore.rules:1336`) and the client
renders non-Worker URLs directly as `href`/`src` — external/tracking/
`data:` URL injection into staff browsers. A sender holding only
`manage_support` can label themselves `root` (`firestore.rules:1336`),
and can post to closed conversations (no status check).

**M4. XSS: clean core, URL-based residual.** No
`dangerouslySetInnerHTML`/`innerHTML`/`eval` anywhere (grep-verified);
React escaping + the `MathText` token renderer
(`src/components/CommonUI.tsx:59-84`) are safe. Residual injection is
URL-based: user/admin-controlled `imageUrl`, `photoURL`, `receiptUrl`,
support attachment URLs and settings `mailto:` rendered without scheme
allowlisting. CSP (`server/appFactory.ts:322-341`) has
`script-src 'unsafe-inline'` and broad Google hosts, and notably does
**not** include the R2 Worker origin in `connect-src`, so support
upload/download fetches are CSP-blocked unless same-origin (functional
break, or pressure to weaken CSP). `Permissions-Policy: microphone=()`
(`:319`) blocks the voice-note feature it ships. Good: `nosniff`,
`X-Frame-Options: DENY` + `frame-ancestors 'none'`, HSTS in prod,
`Referrer-Policy`, no `x-powered-by`, API `Cache-Control: no-store`.

**M5. Information disclosure / privacy.** Public `GET /api/health`
(`server/appFactory.ts:727-817`) discloses Firebase project/database/
bucket names, SMTP host and which integrations are configured. Public
Firestore reads: active payment accounts including account/routing
numbers (`firestore.rules:1017-1019`, intended for checkout but
scrapeable), announcements regardless of `targetScope` — user/class-
targeted announcements are world-readable if active (`:1173-1175`),
system settings + policy (`:1233-1235,1269-1271`). Admin load pulls
**entire collections** into the browser (`firestoreService.ts:910-1011`)
for any admin. Audit logs record actor email + UA and are admin-readable;
server security events store IPs/UA history (C1). Error boundary renders
raw `error.message` (`CommonUI.tsx:25-45`); Firestore errors are rethrown
as JSON including uid/email/path (`src/lib/firebase.ts:69-93`). Server 500
handler is clean (`server/appFactory.ts:2653-2660`); some endpoints leak
upstream error text (SMTP, storage).

**M6. Bot/App-Check controls are opt-in and bypassable.** Turnstile is
verified only `if (body.turnstileToken)` is present
(`server/appFactory.ts:855-871`) — omitting the token skips it even when
configured; the client never sends one. App Check depends on unverifiable
console enforcement. Google-only auth limits credential stuffing, but
account creation is open to any Google account with no invite/approval,
feeding C2/H1 abuse. (The rebuild adds email/password, so this must be
fixed properly: mandatory Turnstile on auth/voucher/support-abuse
surfaces, §11.4.)

**M7. Validation is hand-rolled per endpoint; no schema library.** No
zod/joi/ajv. Bodies are type-asserted and spot-checked; several numeric
fields unbounded (exam marks/negative marks, attempt scores, user
stats). Prototype-pollution guard and body-size limits are good.
Firestore validators are thorough on shape/`hasOnly`/timestamps but miss
cross-document semantics (C3, H5) and numeric ranges. Email endpoint:
`send_emails` admin can mail arbitrary 500 recipients arbitrary text from
platform SMTP (`server/appFactory.ts:1955-2061`) — phishing/spam from a
trusted sender (header injection is mitigated). AI extraction is
permission-gated, output schema-validated, human-approved — acceptable;
cost bounded only by IP rate limit. Backup restore upserts **any
collection/doc id** from a payload
(`ConsoleOperationsPanels.tsx:842-850`); verify checks only JSON shape
and requires `manage_backups`, not `restore_backups`. CSV exports lack
formula-injection escaping.

**M8. Rules tests give false assurance.** `firestore.rules.test.ts` (16
tests) is string-`includes` assertions, not emulator tests; it passes H1
and misses C2/C3. `server/security.test.ts` (10 suites) is real
HTTP-level testing but covers the server plane only. CI runs typecheck,
build, both test files; no dependency audit, secret scanning or rules
emulator job. Actions pinned by major tag only; `permissions:
contents: read` is good.

### 5.4 Low / notes

- **L1. Dependency CVEs unverified** — §9.1.
- **L2. Firebase web config committed** (`firebase-applet-config.json`:
  apiKey/appId/project/db/bucket/OAuth client id/reCAPTCHA site key —
  values not reproduced). These are public identifiers, not secrets;
  safety depended entirely on rules (C2/H1) + console restrictions
  (unverifiable). `.env.example` contains real project/db/bucket
  identifiers and Root/support emails (redacted) with empty secret
  values. History pattern scan found no private keys/AWS/GitHub tokens/
  JWTs or filled secret env values; test-file token literals are
  fixtures.
- **L3. IDs:** `makeId` uses `Math.random` + timestamp
  (`firestoreService.ts:86-89`) for orders/payments/attempts/redemptions
  — predictable-ish. Server ids use `crypto.randomBytes`. Order numbers
  are 4 hex bytes (`server/appFactory.ts:1522-1523`) — enumerable, though
  rules owner-check reads.
- **L4. `storage.rules:67`** hard-codes the Firestore database id and
  Root email; `canManageSupport()` does `firestore.get(...)` without
  `exists()` guards — missing role/permission docs error the rule (deny),
  which can break legitimate support-file access. Legacy Firebase-Storage
  support path coexists with R2; both retire in the rebuild.
- **L5. Dead/duplicate security endpoints** (`/api/questions/query` with
  no client caller and entitlement from client flags
  `server/appFactory.ts:1209-1214`; `/api/orders/calculate` signature
  unused; `/api/vouchers/redeem-check` reserves in the side store only)
  create audit surface and false confidence. The branch already removed
  the old admin voucher endpoint — continue that direction.

### 5.5 IDOR / injection posture

On the Express plane, IDOR posture is generally good (owner checks in the
engine, session-owner mismatch guard, exam tracked-session ownership
except the guest case in §6). Ownership failures concentrate in Firestore
rules semantics (C2, C3, H1, H2) and client-trusted fields, not Express
parameter handling. No SQL today, so no SQLi; Firestore queries are
parameterized by the SDK. Injection risk is NoSQL-shape (mitigated by
`hasOnly` validators), admin-only prompt injection, CSV formula (M7) and
URL injection (M4). **In the rebuild, SQL injection becomes a real class
again** — parameterized queries/ORM bindings everywhere, no string-built
SQL (§11.4).

### 5.6 Security requirements carried into the rebuild

Keep the ideas, not the mechanisms: discount-voucher atomicity, order
price authority, magic-byte upload checks, device-risk signals, one-time
report tokens, security headers, fail-closed rate limits, audit logging,
human-approved AI import. Non-negotiables are specified in §11.4–§11.9;
the four regression tests that would have caught C2/C3/H1 — *a student
cannot read a paid question or any answer before submission; cannot forge
a subscription/voucher/attempt; cannot enumerate vouchers; cannot grade
or resubmit outside a server-owned attempt* — are Phase 2 gate tests
(§13.1).

---

## 6. Exam integrity deep-dive

This deserves its own section because it is the product's core promise.

**Where answers live today.** Source questions **with `correctIndex` and
`explanation`** load into browser memory
(`firestoreService.ts:875-906`; seed fallback questions, including
class/full-scope, are compiled into the JS bundle,
`src/data/seedData.ts:68` ff.), are selected locally
(`ExamEnginePages.tsx:187-195`), and stay in `activeExam` state during the
exam (`:239-246`). Exam mode strips answers from the *prepared* copy only
(`platformLogic.ts:291-297`). Combined with C2 (direct Firestore reads),
answers are available in exam mode to anyone who looks.

**Session creation trusts the client.** `POST /api/exams/session`
(`server/appFactory.ts:1270-1400`) accepts the client-supplied question
array including `correctIndex`, `marks`, `negativeMarks` and snapshots it
as grading truth (`:1355-1376`). No Firestore lookup; no entitlement check
beyond "signed in if not free-exam" (`:1298-1300`). A student can
fabricate questions/marks or flip correct answers before launch.

**Grading paths.** Tracked-session grading is idempotent per session id
(`:1443-1445`) and checks ownership — **except guest sessions are
gradeable/replayable by anyone who knows the session id** (`:1430`). The
fallback path (`:1466-1489`) grades arbitrary client-supplied
questions/answers with no session at all: unlimited resubmission. Session
`expiresAt` is a fixed 4 hours (`:1374`), unrelated to `durationMinutes`,
and grading never checks it.

**Timer.** Client `setInterval` decrement (`ExamEnginePages.tsx:726-738`):
drifts, throttles in background tabs, and re-initializes to full duration
on refresh (draft restores answers but not remaining time, current index
or flags — §8.3). `timeSpentSeconds` is client-computed (`:613`) and
trusted. **No single-active-attempt constraint; unlimited parallel
sessions.**

**Results.** Written by the client to Firestore
(`firestoreService.ts:1013-1245`). Rules accept arbitrary attempt/answer
documents: creation checks only ownership + field types
(`firestore.rules:1107-1127,576-608`) — no session linkage, no score
recomputation, no uniqueness. A student can write a perfect-score attempt
directly, inflate aggregate stats (owner update allows arbitrary numbers,
`firestore.rules:787-794`), and repeat. Any leaderboard/analytics built
on this data is untrustworthy — relevant to the toggleable leaderboards in §11.15.

**Practice mode** intentionally reveals answers after answering
(`platformLogic.ts:296-298`) — legitimate, and preserved in the rebuild,
but the reveal must come from the server per answered question, not from
a bundle that also serves exam mode.

**Rebuild invariant (§11.6):** the server selects questions by ID from
MySQL, stores the attempt + deadline server-side, never ships
`correctIndex`/explanation before submission (practice reveal excepted,
per-question, after answering), autosaves answers server-side, enforces
one active attempt, grades server-side exactly once (idempotent submit),
and writes results itself. Client timer is display-only, derived from the
server deadline.

---

## 7. Error-handling audit

Quantified snapshot (grep, `src` + `server`): try 144, catch 139, finally
65, throw 46, `console.*` 23, `err/error.message` surfaced at ~62 sites,
~15 empty/comment-only catches.

### 7.1 High: raw Firestore error JSON shown to users

`handleFirestoreError()` (`src/lib/firebase.ts:70-93`) builds
`{error, authInfo:{userId, email, emailVerified, isAnonymous, tenantId,
providerInfo[]}, operationType, path}`, logs it, then throws it as a JSON
string. Callers routinely toast `err.message` (e.g.
`ConsoleOperationsPanels.tsx:116,366,639,782,856,1043`,
`RootConsolePages.tsx:939,979`, `AdminConsolePages.tsx:3327,3832`,
`MonetizationPages.tsx:314`), and toasts render the raw string
(`src/components/CommonUI.tsx:121`). A permission/offline failure can dump
raw JSON — including the user's own email/uid and internal collection
path — into a 5-second toast. Not a stack trace, but worse UX, an
information leak, and untranslatable. **This is the single most important
error-handling fix:** typed errors, safe Bangla/English messages,
correlation id shown to the user, details only in server logs (§11.12).
The server side is by contrast good: generic 500 + correlation id
(`server/appFactory.ts:2652-2659`, `X-Request-Id` at `:310-315`) — but the
client never displays the id, so users can't quote it to support.

### 7.2 High: silent fallbacks — users act on fake or empty data

- Public catalog silently falls back to **seed catalog** on failure
  (`firestoreService.ts:813-826`): fake/stale classes, plans and prices
  with no banner — dangerous around payments.
- Admin collections fall back to `[]` per collection
  (`firestoreService.ts:930-941`): admin sees "empty", not "failed".
- Admin refresh failure is console-only (`PlatformContext.tsx:331`):
  stale admin data, no toast/retry. `refreshPublicCatalog` (`:297-310`)
  has try/finally but no catch; `refreshAllData` (`:337-355`) has no
  try/catch and callers mostly `void` it.
- Audit-log write skipped (`firestoreService.ts:154`), notification write
  warning (`:177`), seed warning (`:332`), profile-stats update skipped
  (`:1243`), reset skips (`:1306-1336`).
- Device-bound session setup failure is a console warning
  (`PlatformContext.tsx:409`) — security-relevant and silent.
- Exam autosave ignores quota errors (`ExamEnginePages.tsx:598-602`) —
  the student believes answers are saved; draft parse failure returns
  `{}` silently (`:577-582`); post-submit refresh warning (`:691`) can
  leave results/history stale.
- Role sync, App Check, support attachment load failures: console only
  (`securityApi.ts:421`, `firebase.ts:52`, `LiveSupportPage.tsx:53`).

Pattern to fix: distinguish "optional telemetry" (log + continue) from
"data the user is looking at" (must surface + offer retry). Today both
look identical.

### 7.3 Medium: no timeout, retry, backoff or offline queue

No `AbortController`, fetch timeout or retry-with-backoff anywhere in
`src/` (15 `fetch(` sites; `secureApiFetch`, `securityApi.ts:159-180`,
has no timeout and parses non-JSON bodies into `{error: text}`, which can
surface raw HTML/proxy error pages in toasts). On slow Bangladeshi mobile
networks a hung request is a spinner forever. Exam submission
(`ExamEnginePages.tsx:621-631`) has no timeout, no client idempotency
key, and on failure only a toast (`:703-705`) — no "retry submission"
affordance or queued resync. Offline is *detected* (banner +
`useOnlineStatus`, `src/lib/motion.ts:124-141`) but not *tolerated*:
nothing queues mutations; no service worker/PWA; no Firestore offline
persistence. The banner itself says "reconnect before submitting".

### 7.4 Medium: validation ad-hoc and silent; errors toast-only

No schema library (`package.json`). Hand-rolled `trim()`/early-return
validation, including silent no-feedback returns — clicking Save does
nothing (`AdminConsolePages.tsx:1031,1206,1373,3044,3840`; root/security
equivalents). Only 16/118 inputs carry `required`, 2 `maxLength`, 0
`pattern`; numeric inputs coerce with `Number(...) || 1`, silently
rewriting invalid/empty values to defaults; marks/negative marks have no
min/max. Good exceptions: bulk JSON import validation, question save
≥2 options, exam setup bounds, payment sender/TxID checks, support
attachment type/size. Client and server rules are duplicated by hand.
Errors are never inline or field-associated (`aria-describedby` ≈ 0
uses) — see also §8.3.

### 7.5 Loading/empty states: good coverage, inconsistent wiring

Strengths: `PageSkeleton` variants (student/admin/root/exam,
`src/components/DesignSystem.tsx:477-543`), `SkeletonRows`, `EmptyState`
(used ~28–34×), route Suspense fallbacks everywhere. Gaps:
`catalogLoading` is exposed by context but **no page consumes it** — the
catalog renders seed data instantly, then swaps (flash of wrong content,
layout shift, seed prices). Auth-gated routes render the lazy page during
`authLoading`; admin/root self-guard, student pages rely on empty data.
Admin skeleton only on the dashboard subroute. Toasts auto-dismiss in 5 s,
max ~4, no pause on hover/focus — long errors are unreadable.

### 7.6 Error boundary

Single app-global boundary (`src/components/CommonUI.tsx:10-56`,
`src/App.tsx:390-399`): renders raw `errorMessage` in a `<pre>`, reload-
only (no reset/retry), reload button untranslated, `componentDidCatch`
only logs — no reporting endpoint, no request id. One widget crash kills
an in-progress exam screen. Its "saved progress remains intact" claim is
only true for sessionStorage answers. Rebuild: route/section-level
boundaries, safe message + correlation id, retry without losing exam
state (§11.12).

---

## 8. UI/UX, accessibility and performance audit

Headline: the branch already has lazy routes (22 in
`src/App.tsx:16-92`), skeletons, dark mode, reduced-motion handling and a
strong exam screen. The rebuild risk is fragile implementation, not
missing features. Counts: ~29,564 LOC; aria-* 101, role= 20, `<button`
278, `<input` 118 (16 `required`), `<label` 103 (20 `htmlFor`), responsive
prefixes 466, `dark:` variants 1,666, text-xs 557, 10–11px text 84,
`React.memo` 0, `limit()` used twice in all Firestore code.

### 8.1 Design system and responsiveness

Tokens exist (`src/index.css:10-71`: canvas/surface/subtle/elevated,
borders, three role accents — student sky, admin indigo, root amber —
with dark counterparts, motion tokens 120/180/220 ms). Tailwind v4,
class-strategy dark mode, persisted theme, pre-paint init. But most
components hard-code slate/sky/rose classes instead of tokens (453
`text-slate-400/500`; landing hard-codes gradients,
`PorikkhaLanding.tsx:31-58`), so rebranding to Porikkhar Hall means
editing thousands of classes, not tokens. `DesignSystem.tsx` primitives
exist but monolith pages hand-roll buttons/inputs (278 raw `<button`,
118 raw `<input`). Responsive: mobile-first-ish, student bottom nav,
drawer/sheet patterns; admin tables horizontal-scroll
(`overflow-x-auto` 24×) rather than card-ifying — painful on low-end
phones. Touch targets: `.touch-target` promises 44px
(`index.css:157-160`) but small buttons are 38/34px, icon buttons 36px,
palette cells 40px, mark/favourite/report buttons 36px.

Animations are appropriately restrained: CSS-only, transform/opacity
(`index.css:163-245`), `prefers-reduced-motion` in CSS (`:247-269`) and a
JS profile that also treats save-data / ≤2 GB device memory / ≤2 cores as
reduced (`src/lib/motion.ts:36-85`). Gaps: `animate-pulse` skeletons and
`animate-spin` are not disabled under reduced motion; landing hover
translates ungated; no page-transition, timer-urgency, result-reveal or
score count-up animation yet (Phase 2 adds, compositor-only). The
`motion` package is unused dead weight.

### 8.2 i18n: Bangla-first in intent, fragile in mechanism (High)

- English source string **is** the key: `src/lib/i18n.ts` (636 lines,
  ~598 entries), exact-match lookup after normalization
  (`:631-636`); miss = English silently. Default Bangla
  (`i18n.ts:5-8`, `<html lang="bn">`).
- `<L>` (`src/components/LocalizedText.tsx:4-11`, ~489 uses) translates
  only plain-string children; interpolation/JSX inside stays English.
  Dynamic strings — toasts, confirm dialogs, score/payment messages
  (76 `notify('error', …)` sites) — are **never translated**. In Bangla
  mode the most important feedback is English.
- `LocalizedDomAttributes` (`LocalizedText.tsx:13-60`) is a global
  `MutationObserver` translating placeholder/title/aria-label/alt
  attributes document-wide: perf cost on every mutation, feedback-loop
  risk, breaks on React re-render, untestable.
- Three parallel language states (dictionary, landing-page copy object,
  AppShells) synced via custom events + localStorage; `document.lang`
  not set centrally (screen-reader pronunciation risk). Coverage holes:
  LiveSupport (0 `<L>`), 404/banned screens, policy gate — all English.
  At least one mojibake entry in the dictionary. Bangla numerals are
  hand-written in strings; no `Intl.NumberFormat`.

Rebuild: keyed message catalogues with interpolation/pluralization from
day one (§11.11). Retrofitting keys later is the expensive path — this
branch's ~55 i18n commits are the evidence.

### 8.3 Exam screen: strong baseline, specific holes

Present (preserve): sticky header + timer with tone change (<300 s amber,
<60 s rose + "Low" label), progress bar, palette (desktop sticky + mobile
sheet) with text legend (not colour-alone), flag-for-review, keyboard
1–4/arrows/M, radiogroup/radio roles, practice explanations, submit
confirm with counts, submit lock, sessionStorage autosave
(`ExamEnginePages.tsx:575-603,725-764,788-803,861-925,938-945,980-993`).

Holes:

1. Draft restores answers but **not current index** (saved, never read —
   always Q1), not flags, not remaining time (refresh = free extra time).
   Interval timer drifts and throttles in background tabs; client timer
   ≠ wall clock.
2. `sessionStorage` is tab-scoped: tab close, crash or phone tab-kill
   loses the draft. No server autosave, no resync queue.
3. No `beforeunload`/route-leave guard; direct reload of `/exam/:id`
   shows "No Active Examination Session".
4. Timer has an aria-label but no aria-live milestones (5 min / 1 min
   warnings for screen readers). No distraction-free/fullscreen, no
   font-size/contrast exam settings.
5. Options are `<button role="radio">` without roving tabindex/arrow-key
   radio behaviour (arrows change question) or fieldset/legend; keyboard
   shortcuts are barely discoverable.

### 8.4 Performance

**Bundle/loading.** Route lazy-loading is real, but boundaries are per
monolith file, not per page: all student pages in one chunk, admin in
one 196 KB chunk, exam setup+runner+results together (63 KB). Eager
initial bundle includes App + shells + public pages + landing +
PlatformContext + `firestoreService` (47 KB) + **seedData 36 KB** +
**i18n dictionary 53 KB** (both languages, all admin strings, shipped to
every guest) + Firebase auth/firestore/**storage** (storage only needed
for uploads). No bundle budget/analyser; no build was run for this audit,
so dist sizes are unverified — Phase 2 must measure on a throttled
low-end profile. Fonts: **4 Google font families** in one render-blocking
stylesheet (`index.html:14-16`), no self-hosting/subsetting for Bangla.
Images: 2.2 MB of JPGs via raw `/src/assets/...` URLs, copied unhashed/
unoptimized by a custom Vite plugin — no WebP/AVIF, srcset, dimensions
(CLS risk) or hero preload. Favicon 654 KB, duplicated.
`testConnection()` fires at import and again from context — duplicate
read every load. The i18n MutationObserver runs on every DOM mutation.

**Data/queries.** `fetchCollection` has an optional limit almost no
caller passes (`limit()` twice total). Unbounded full-collection reads:
public catalog = all active taxonomy/plans/payment accounts/
announcements + **all free questions** every load
(`firestoreService.ts:777-787`); student = 8 personal collections + **all
entitled active questions** (`:851-886`); admin = **21 full collections**
including users, questions, audit/email logs, backups (`:964-988`).
Support listeners unbounded (entire conversations collection; full
message history, `LiveSupportPage.tsx:97-115`). No pagination/cursor;
sorting/filtering/searching in memory. **Porting this pattern to MySQL
would mean full table scans shipped to phones** — server pagination,
aggregate counts, per-exam question delivery (§11.3, §11.7). No caching
layer; submit triggers a full data refresh.

**Re-renders.** Single mega-context (~70 fields, one `useMemo` value,
`PlatformContext.tsx:90-172,542-663`): any change (toast, theme, path,
one admin dataset) re-renders every consumer; no selectors/split
contexts; `React.memo` used 0 times. Exam answers re-render the whole
runner including the palette grid. Admin pages filter/sort large arrays
inline during render; no list virtualization. Backdrop-blur (12×) and
large gradient blobs are GPU-expensive on low-end phones.

### 8.5 Accessibility

Good: skip-to-content, global focus-visible ring with per-console accent,
`aria-current`/`aria-expanded`, dialog role + aria-modal + Escape,
aria-live toasts, labelled progress/img roles, alt on all images,
SafeImage lazy+fallback, semantic landmarks (~63).

Gaps, severity-ordered:

- **Dialog focus management missing:** BottomSheet/SlideDrawer/
  ConfirmModal/policy gate have no initial focus, no focus trap, no
  focus restore; `aria-modal` without trapping lets keyboard users tab
  into the background (`DesignSystem.tsx:316-471`).
- **Labels:** 103 `<label>` vs 20 `htmlFor`; placeholder-only labelling in
  admin forms; no `aria-describedby`/`aria-invalid` (errors are toasts)
  — fails WCAG 3.3.1/1.3.1 in practice.
- **Contrast:** slate-400 on white = **2.56:1** (fails AA; used for 11px
  group labels, placeholders, icons); slate-500/white 4.76:1 (barely
  passes); dark muted token pair ≈4.05:1 (fails 4.5 for small text);
  role accents pass (5.93 / 5.02). 84 instances of 10–11px text + 557
  text-xs — Bangla script at 10–11px is a legibility problem regardless
  of contrast. Disabled `opacity-50` further reduces readability.
- **Keyboard:** SegmentedControl uses tablist/tab roles without arrow-key
  handling; chart data points need keyboard access check; globally
  hidden scrollbars (`index.css:271-280`) remove scroll affordance.
- Colour-alone mostly avoided; unread dots rely on aria-label on a span
  (verify announcement).

Target: WCAG AA, verified with automated checks + manual keyboard/
screen-reader passes on exam, auth, payment and support flows (§11.11).

---

## 9. Dependencies, CVEs and secrets in history

### 9.1 Dependency/CVE status: unverified, not clean

`npm audit --json` fails with `ENOLOCK` — the repo has only `bun.lock`,
no `package-lock.json`. `bun audit` returned a registry `403` in the
audit environment. **No install was performed** (audit constraint), so
CVE status is unknown, not clean. Pinned versions in `bun.lock` are very
recent (express 4.22.3, firebase 13.4.0, firebase-admin 14.5.1, react
19.3.1, vite 8.3.8, nodemailer 10.6.1, dotenv 17.4.2, @google/genai
3.6.1) with caret ranges in `package.json`. `composer audit` / `pip-audit`
do not apply to the current stack (no PHP/Python), but will apply to the
rebuild depending on §10's choice. Rebuild requirements: one lockfile the
cPanel host can audit, dependency audit + secret scanning in CI, build
tools out of runtime dependencies, unused deps (`motion`) removed.

### 9.2 Secrets in working tree and history

- **C1 (§5.1)** is the material finding: `.security-state.json` with live
  session/device/exam state, still in history via `main`. Purge or start
  clean; rotate `SESSION_SIGNING_SECRET`; treat identifiers as disclosed.
- Firebase web config committed — public identifiers, not secrets (§5.4
  L2); irrelevant once Firebase is removed, but the project itself should
  be decommissioned/locked after migration so old rules (C2/H1) don't
  leave data exposed.
- `.env.example` contains real project/db/bucket identifiers and
  Root/support emails (redacted) with empty secret values; placeholders
  otherwise clean.
- History pattern scan (`git log -p --all`) found **no** private keys,
  AWS/GitHub tokens, JWTs or filled secret env values. Test-file token
  literals are fixtures.
- Seed voucher codes in the client bundle are effectively published
  secrets (§5 C5).
- Hard-coded Root email in code/rules (§3.6) is an identity secret of a
  different kind: unrotatable without redeploy.

### 9.3 Audit limits

Static audit of branch HEAD. Not inspected: deployed Firestore/Storage
rules vs repo, Firebase console (App Check enforcement, API-key
restrictions, Auth providers), Cloudflare Worker env/origins, production
env vars, actual cPanel host capabilities, dist bundle sizes (no build),
CVE database status (§9.1). Findings should be re-verified against
production before any public claim.

---

## 10. Chosen stack, justified against shared-cPanel limits

### 10.1 The cPanel reality that decides this

Shared cPanel means: no root, no daemons, no long-lived processes you
control, limited RAM and process counts, request/idle timeouts, cron as
the only scheduler, MySQL/MariaDB provided, PHP always present, Node and
Python available only via Passenger with host-chosen versions and app
limits. **WebSockets cannot be served reliably from cPanel** under any of
the three stacks (Passenger/PHP workers are request-scoped and recycled;
idle connections are killed). Anything realtime, queued or scheduled must
be designed around that (§11.10, §12).

### 10.2 Options compared

| Criterion | **Laravel API + React SPA** | Node (Fastify/Express) via Passenger + React SPA | Python (Django/FastAPI) via Passenger + React SPA |
|---|---|---|---|
| Fit with shared hosting | **Native.** PHP per-request model is what shared hosting is built for; process pool managed by host; idle cost ~zero | Passenger keeps Node processes resident; idle-kill/restart, process and RAM caps bite; cold starts | Passenger WSGI; often the least-supported option on BD shared hosts; version/extension surprises |
| RAM | Per-request, bounded; OPcache shared | Whole app + deps resident per process; current `node_modules` tree is large | Resident workers similar to Node |
| Existing code reuse | React UI concepts/components rebuilt; TS domain logic (voucher math, grading) re-implemented + tested in PHP — it needs rewriting for security anyway (§5–§6) | Most reuse (TS logic, Express patterns) — but the security-critical logic is precisely what must not be reused as-is | Least reuse |
| Auth | Built-in: session cookies, CSRF, password hashing (argon2id where PHP is compiled with it, bcrypt fallback), email verification/reset, Socialite for Google OAuth | Hand-assembled (sessions, CSRF, OAuth, hashing libs with native builds on Passenger) | Django auth strong; FastAPI hand-assembled |
| DB / transactions | Eloquent + migrations, `SELECT … FOR UPDATE`, unique constraints — voucher/payment/exam invariants in real transactions | ORM/query builder of choice; migrations hand-managed | Django ORM/migrations strong |
| Queues / scheduler | Database queue + `schedule:run` from one cPanel cron line; jobs chunked to fit timeouts | No daemon → cron-triggered scripts; hand-rolled | Celery needs a daemon (impossible); cron scripts hand-rolled |
| R2 uploads | S3-compatible filesystem driver; presigned URLs via AWS SDK | AWS SDK JS, presigned URLs | boto3, presigned URLs |
| Mail | Built-in mailables/queue, SMTP from cPanel | nodemailer (current), hand-queued | Django mail; FastAPI hand-rolled |
| Validation / RBAC | Form requests, policies/gates — maps directly to the 30-permission model | Hand-rolled middleware (current code shows the failure mode) | Django permissions; FastAPI hand-rolled |
| Build/deploy on cPanel | Build SPA + `composer install` locally/CI, upload `vendor/` + static assets; no build step on server; `.htaccess` → `public/` | `npm install`/build on server is slow/RAM-heavy or upload huge `node_modules`; Passenger app config per host | venv upload/pip on server; Passenger config |
| Hiring/maintenance (BD) | PHP/Laravel is the most common, cheapest-to-maintain stack locally; cPanel hosts document it | JS devs common, but Passenger quirks are niche | Smallest local pool for this product type |
| WebSockets | Impossible on cPanel (all three) → Cloudflare Durable Objects (§11.10) | Same | Same |

**Inertia vs separate SPA:** Inertia (Laravel + React, server-driven)
reduces API surface but couples page loads to PHP, complicates
Cloudflare static caching of the shell, and makes the offline-tolerant
exam client harder. A **separate React SPA + JSON API** keeps the shell
static/cacheable, the exam client resilient, and the API contract typed
and testable. The cost — maintaining an API contract — is paid back in
maintainability (§11.13).

### 10.3 Recommendation (one, clear)

> **Laravel (current supported release for the host's PHP version) as a
> JSON API on cPanel + MySQL/MariaDB (InnoDB), React + TypeScript + Vite
> SPA served as static files behind Cloudflare, R2 for files, Durable
> Objects WebSocket relay for support text chat, Cloudflare CDN caching,
> Upstash Redis optional-only.**

Conditions to verify with the actual host before Phase 2 (§14 open decision 8): PHP
≥ 8.2 with required extensions (mbstring, openssl, pdo_mysql, tokenizer,
xml, ctype, json, bcmath, fileinfo; argon2id support preferred), MySQL/
MariaDB version, cron availability (1-minute granularity preferred),
SSH/Composer (nice-to-have; upload-`vendor/` works without), RAM/process/
entry-process limits, max execution time, outgoing SMTP. If PHP is too
old for a supported Laravel, the fallback is Node/Passenger — decided by
host facts, not preference.

### 10.4 Free-tier budget (checked 2026-12-27; limits change — re-verify before launch)

| Service | Free tier (checked 2026-12-27) | Role in design | If exceeded |
|---|---|---|---|
| Cloudflare R2 | 10 GB-month storage, 1M Class A ops, 10M Class B ops/month, **free egress** | All files: question images, receipts, support attachments, backups/exports | Presigned direct upload/download keeps ops low; monitor; oldest backups pruned by cron |
| Cloudflare Workers | 100k requests/day, 10 ms CPU/request | Support-chat relay + R2 signing helper if needed | Polling fallback (§11.10); chat is low-volume text |
| Cloudflare Durable Objects | 100k requests/day, 13k GB-s/day; WebSocket hibernation | One DO per support conversation (or inbox shard) holding sockets | Hibernation makes idle sockets ~free; polling fallback |
| Cloudflare KV | 100k reads/day, 1k writes/day, 1 GB | Optional: public catalog/settings cache snapshots | Writes are the constraint — cache-aside with long TTL only; MySQL remains truth |
| Cloudflare CDN cache | Included with proxied DNS | Static SPA assets, public catalog GETs (careful rules, §11.7) | — |
| Upstash Redis | 250 MB, 500k commands/month, 10 GB bandwidth, 1 DB | **Optional only:** rate-limit counters, hot cache | Design must degrade to MySQL tables with identical semantics; never a correctness dependency |
| Cloudflare RealtimeKit | WebRTC audio/video, 10k free participant-minutes/month, then per-minute billing | **Not used.** Support is text-only; RealtimeKit solves A/V, which is out of scope forever. Mentioned only to close the question | — |
| Gemini (AI import) | Free quota exists but is quota/terms-bound | Optional admin import assist, human-approved | Feature-flagged off if no key/quota; JSON import is the parity path (§12) |
| SMTP (cPanel) | Included with hosting | Verification/reset/notification email | Deliverability limits §12; queue + throttle |

Everything above stays free at plausible early scale; the design must
alert (admin health panel) before a free tier is exhausted, not fail
silently.

---

## 11. Target architecture

### 11.1 Diagram

```mermaid
flowchart LR
    subgraph Client["Student / Admin browser (low-end phone first)"]
        SPA["React + TS SPA<br/>Bangla-first, keyed i18n<br/>exam client: server deadline,<br/>offline-tolerant autosave"]
    end
    subgraph CF["Cloudflare (free tier)"]
        CDN["CDN cache<br/>static assets + public GETs"]
        DO["Durable Objects<br/>WebSocket relay (text chat)<br/>hibernation"]
        R2["R2 private bucket<br/>presigned PUT/GET"]
        KV["KV (optional)<br/>catalog/settings snapshots"]
    end
    subgraph Host["Shared cPanel"]
        API["Laravel JSON API<br/>auth, RBAC, exams, scoring,<br/>orders, vouchers, support store"]
        DB[("MySQL / MariaDB<br/>single source of truth")]
        CRON["cPanel cron<br/>scheduler + queue worker<br/>(short, chunked runs)"]
        SMTP["SMTP mail"]
    end
    UP["Upstash Redis (optional)<br/>rate limits / hot cache<br/>degrades to MySQL"]
    SPA -->|HTTPS JSON, httpOnly cookie + CSRF| CDN --> API
    SPA -->|WSS text chat| DO
    DO -->|persist + authorize via API| API
    SPA -->|presigned direct upload/download| R2
    API --> DB
    API -->|sign URLs, verify objects| R2
    API -.-> KV
    API -.-> UP
    CRON --> API
    API --> SMTP
```

Rules of the diagram: **MySQL is the only source of truth.** Cloudflare
and Upstash are accelerators/relays; losing any of them degrades speed or
realtime-ness, never correctness or data. The browser never talks to the
database, never holds answers, never decides price/entitlement/score.

### 11.2 Request/data flow principles

- Every mutation goes through the Laravel API: authenticate → authorize
  (permission + ownership) → validate (typed form request) → transact →
  audit-log → respond with a typed resource or typed error (§11.12).
- Lists are server-paginated/filtered/sorted with aggregate counts;
  nothing ships whole tables to phones (fixing §8.4). Admin screens get
  the same treatment as student screens.
- Money is `DECIMAL`, scores are server-computed decimals, timestamps are
  UTC `DATETIME(3)`, displayed in Asia/Dhaka.
- IDs are server-generated (ULID/UUID or auto-increment with unguessable
  public codes where enumeration matters: orders, vouchers, attempts).

### 11.3 MySQL schema outline (core tables)

Taxonomy must cover school → ICAB/ICMAB → admission without contortion:
a **track** (School / SSC / HSC / ICAB / ICMAB / University Admission…)
contains **levels** (today's "classes": Class 9, CA Certificate Level,
admission unit…), each with subjects/papers and chapters/topics. Parity
maps class→level; the extra track layer is data, not code branches.

| Group | Tables (key constraints) |
|---|---|
| Identity | `users` (email unique, password hash nullable for Google-only, status, locale, `legacy_uid` nullable), `oauth_accounts` (provider+provider_user_id unique, user FK), `sessions` (server-side, revocable), `password_resets`, `email_verifications`, `devices`, `security_events`, `ip_restrictions`, `account_restrictions`, `hijack_reports` |
| RBAC | `roles` / `users.role`, `permissions` (30 keys), `admin_permission_grants` (user+permission PK) |
| Taxonomy | `tracks`, `levels` (is_free, active, order), `subjects`, `chapters` (FKs, soft-delete/restrict on delete) |
| Questions | `questions` (FKs, text, difficulty, access_scope, status, marks, negative_marks, explanation, source, image attachment FK), `question_options` (question FK, position, text, is_correct — **never serialized pre-submission**), `question_tags`/`tags`, `question_imports`, `question_reports` |
| Exams | `exam_attempts` (user, config snapshot, mode, status state machine §11.6, started_at, **deadline_at**, submitted_at, score, idempotency key unique), `attempt_questions` (attempt+question PK, position, option order snapshot, selected option, flagged, answered_at), `user_question_history` (user+question PK, counts, mastered), `favourites` (user+question unique, note) |
| Commerce | `subscription_plans`, `subscriptions` (user, scope, level FK nullable, starts/expires, status, source order/voucher), `orders` (public code unique, plan snapshot, amounts DECIMAL, status), `payments` (**transaction_id unique** per method, order FK, amount, receipt attachment FK, status, reviewer), `payment_accounts`, `payment_account_methods` |
| Vouchers | `vouchers` (**code stored hashed**, type, scope, caps, window, allowed email), `voucher_redemptions` (voucher+user+order, unique constraints enforcing caps), `voucher_user_usage` (voucher+user PK, count) |
| Comms | `announcements` (target scope enforced in queries), `notifications` (user, category, read_at), `email_templates`, `email_logs`, `support_conversations` (owner, status, assigned_to, last_message_at), `support_messages` (conversation FK, sender, body, attachment FK, created_at; index conversation+created_at) |
| Files | `attachments` (owner, purpose, R2 key unique, content type, size, checksum, status pending/verified/rejected) |
| Ops | `system_settings` (key/value), `policy_versions` (history rows), `policy_acceptances` (user+version PK), `audit_logs` (server-written, append-only), `backups` (metadata; payload in R2), `jobs`/`failed_jobs` (database queue), `rate_limit_counters` (fallback when Upstash absent), `cache_versions` |

Denormalized counters from Firestore (subject/question counts, user
aggregates, voucher usage, last-message preview) become either computed
queries or transactionally maintained columns — decided per counter, with
snapshot semantics kept where history matters (order/plan/payment names
and prices).

### 11.4 Auth, sessions, RBAC (decision already made)

**Auth = email + password PLUS Google login via direct OAuth 2.0/OIDC —
no Firebase.** (Decided by the user; not an open question.)

- Passwords hashed with **argon2id** where the host PHP supports it,
  bcrypt otherwise (Laravel `Hash` driver configured per host; rehash on
  login when parameters change). Minimum length + breached-password
  check policy, rate-limited login/reset, generic error messages (no
  account enumeration).
- Email verification and password reset via queued SMTP mail with
  single-use, expiring, hashed tokens.
- Google OAuth via Socialite (or hand-rolled OIDC): authorization-code
  flow, state + PKCE, verified-email requirement. **Account linking by
  verified email:** a Google sign-in whose verified email matches an
  existing password account links to it (with explicit confirmation when
  the existing account is unverified); one user row, multiple credentials
  (`oauth_accounts`). No duplicate accounts for the same person.
- Sessions: server-side session records, **httpOnly + Secure +
  SameSite=Lax cookies**, CSRF tokens on all mutations (SPA cookie-auth
  pattern), session regeneration on login/privilege change, idle +
  absolute expiry, per-user session list/revoke (parity with the security
  pages), banned/suspended/maintenance enforced **server-side** on every
  request (fixing H4).
- Optional device-risk signals (new device/IP → step-up re-auth for
  sensitive actions: email/password change, payment-account edits, role
  changes, platform reset) — enforced, not toasted (fixing H3). The
  WebCrypto device key may return as a signal, never as the only gate.
- **One RBAC source in MySQL.** Root is a seeded, revocable role — no
  hard-coded email anywhere (fixing §3.6). Every admin endpoint checks
  its specific permission + ownership server-side (fixing H2); UI gating
  is cosmetic. Final-root protection, demotion revokes sessions.
- Turnstile mandatory (server-verified, fail-closed) on register, login
  after failures, password reset, voucher redemption and support first
  message (fixing M6).
- Security headers + strict CSP (no `unsafe-inline` scripts; nonces/
  hashes as needed; R2/DO origins explicitly allowed; microphone policy
  matching the voice-note decision), CORS allowlist for the SPA origin
  only, parameterized queries everywhere, output encoding by framework,
  URL scheme allowlist (`https:`/`mailto:`) for every user-controlled
  link/image (fixing M4).

### 11.5 Entitlement

Every question/exam/order/voucher query carries entitlement in SQL:
active subscription (full or level-scoped, unexpired) or free scope or
staff permission. Question list/detail endpoints for students **never**
serialize `is_correct`/explanation outside the practice-reveal and
post-submission review paths. There is no endpoint that returns the bank
in bulk to a student; exam delivery is per-attempt (§11.6), catalog
counts are aggregates.

### 11.6 Exam attempt state machine (server-enforced)

```
created ──start──► in_progress ──submit (idempotent)──► submitted ──grade──► graded
                      │  ▲                                    (same transaction)
                      │  └── autosave (answers/flags/index)
                      └── deadline passes ──► expired ──auto-grade──► graded
                      └── abandon (explicit) ──► abandoned
```

- **Creation:** server selects questions from MySQL by config (taxonomy,
  difficulty, history filters, randomization with stored option order),
  checks entitlement, snapshots marks/negative marks, sets
  `deadline_at = started_at + duration` (server clock). Response contains
  question text/options/images only — **no answers, no explanations**
  (exam mode). Practice mode reveals per question only after that
  question is answered, via a dedicated endpoint.
- **Single active attempt:** unique constraint / transactional check —
  one `in_progress` attempt per user (per exam config scope); starting a
  new one requires submitting/abandoning the old. Guest free-exam
  attempts are server-issued, rate-limited, short-lived, and gradeable
  only with their unguessable attempt token (fixing the guest replay in
  §6).
- **Autosave:** debounced answer/flag/index saves to
  `attempt_questions`; client also keeps an encrypted-at-rest-free local
  draft (IndexedDB) and resyncs with last-write-wins per question +
  server timestamp; conflicts resolve to the latest server-acknowledged
  state and are shown honestly ("saved ✓ / saving… / offline — will
  sync"). Resume after reload/crash/cross-device is just re-fetching the
  attempt. Leave guard + beforeunload when unsynced answers exist.
- **Timer:** display derived from server `deadline_at` minus server-time
  offset (synced at start/autosave); urgency tones + aria-live milestones
  at 5 min/1 min; at zero the client submits, and the server auto-grades
  expired attempts on next touch/cron sweep regardless of the client.
  Late answers after deadline are rejected (small grace window for
  in-flight autosave, decided and documented).
- **Submit/grade:** one transaction, idempotency key, exactly-once
  grading from stored answers + stored correct options; results,
  history, mastery and counters updated atomically; review payload
  (with explanations) available only after grading, and rehydratable for
  old attempts (fixing §4.2 partial). Retry-incorrect builds a new
  attempt from wrong question IDs, entitlement re-checked.

### 11.7 Caching layers

1. **Cloudflare CDN:** hashed static assets (immutable, long TTL); SPA
   shell short TTL; public catalog GETs (tracks/levels/subjects/plans/
   announcements) cacheable with explicit rules + purge/version bump on
   admin change. **Never cache** authenticated, exam, order, payment,
   support or admin responses — cache rules are allowlist-based.
2. **KV (optional):** public catalog/settings snapshots, long TTL,
   write-on-change only (1k writes/day limit). MySQL fallback on miss.
3. **Upstash Redis (optional):** rate-limit counters, hot aggregate
   cache. Identical semantics on MySQL fallback tables; feature-detected
   at boot; absence is invisible to users.
4. **Laravel cache:** file/array driver on cPanel (no daemon); config/
   route/view caches built at deploy time and uploaded.
5. **Client:** HTTP cache headers + in-memory query cache with explicit
   invalidation; no seed-data fallback ever (§7.2) — loading skeletons
   and honest error states instead.

### 11.8 Payments and vouchers (transactional)

- Order creation: server reads plan price from MySQL (price authority),
  snapshots it, generates an unguessable order code. Client-sent prices
  are ignored (fixing H5).
- Discount voucher application and access-voucher redemption: single DB
  transactions with `SELECT … FOR UPDATE` on voucher + usage rows,
  unique constraints for global/per-user caps, window/allowed-email/
  scope checks server-side, codes **hashed at rest**, constant-shape
  error responses, rate-limited attempts, no list/get-by-code endpoint
  (fixing C3, H1). Discount cannot apply after payment submission
  (parity with branch HEAD).
- Manual payment submission: order ownership + amount + receiving account
  validated; `transaction_id` unique constraint (per method) replaces
  TxID burning — a duplicate is rejected at insert, nothing is
  pre-burned; receipt via R2 presigned upload (§11.9).
- Admin approve/reject: one transaction (payment status + order status +
  subscription create/extend + notification + audit), idempotency key,
  self-approval forbidden, specific permissions (`approve_payments` /
  `reject_payments`) enforced server-side.

### 11.9 R2 presigned uploads

- API issues short-lived presigned PUT URLs with **server-chosen keys**
  (`purpose/owner/uuid.ext`), content-type + size constraints in the
  signature where supported; client uploads directly to R2 (cPanel never
  proxies bytes). Completion callback → API verifies object exists, size,
  and magic bytes (via range GET / Worker check), then marks the
  `attachments` row verified; unverified objects are swept by cron.
- Private bucket; downloads via short-lived presigned GET after an
  authorization check (owner / conversation participant / staff
  permission). No permanent bearer URLs (fixing M2), no overwrite of
  referenced objects (fixing M3), per-user/purpose quotas, MIME allowlist
  per purpose (receipts: image/PDF; question images: image; support:
  text-chat attachments as today minus anything the product decides to
  drop), `Content-Disposition` + `nosniff` + CSP sandbox on download.
- Support attachments are referenced by attachment ID in messages, never
  by arbitrary URL (fixing M3). Legacy Firebase/`attachment://` paths do
  not exist in the rebuild.

### 11.10 Support text chat: why React alone cannot do WebSockets, and the design

**Precisely:** React is only the client. A WebSocket needs a long-lived
server endpoint that holds each connection open and pushes messages.
Shared cPanel cannot reliably provide that: PHP workers are
request-scoped, Passenger processes are capped, recycled and idle-killed,
and there are no daemons. A socket held by a recycled worker dies; a
socket per student exhausts entry processes. So the socket must live
somewhere built for it — Cloudflare — or not exist (polling).

**Recommended: Durable Objects WebSocket relay + MySQL store + polling
fallback.**

- Browser opens WSS to a Worker; the Worker authenticates a short-lived
  signed chat token issued by Laravel (user, conversation scope, expiry),
  then routes to a Durable Object per conversation (hibernation API, so
  idle sockets cost ~nothing against the free tier).
- Sending: client → DO → Laravel API persists to `support_messages`
  (authorization re-checked) → DO broadcasts to participants. Or
  client → Laravel API persists → API notifies DO → broadcast. Either
  way **MySQL is the store**; the DO holds no durable truth and can be
  recreated. Ordering by server message ID; reconnect fetches missed
  messages by `after_id`.
- Staff inbox: conversation list from MySQL (paginated, unread counts);
  a staff "inbox" DO channel signals new-message events; presence/typing
  are optional DO-ephemeral features, not parity requirements.
- **Fallback:** if the Worker/DO is unreachable or free-tier exhausted,
  the client polls `GET /support/conversations/{id}/messages?after_id=`
  with backoff (2–5 s while open). Chat still works, seconds slower.
  This fallback is also the **polling-only alternative**: zero external
  dependency, cPanel-only, simpler to operate, at the cost of latency
  and request volume. Decision §14.2; the API supports both from day
  one, so switching is a client transport flag.
- Text only. Attachments (including voice notes if kept) are R2 files
  referenced by ID (§11.9). **No audio/video calls; RealtimeKit is not
  used** — it is a WebRTC A/V product with per-minute billing beyond a
  small free allowance, solving a problem this platform does not have.
- Abuse controls: rate limits per user/conversation, message length cap,
  attachment quotas, staff close/resolve + assignment (parity-plus,
  fixing §4.6 gaps), block/report, audit trail.

### 11.11 i18n, design tokens, animation

- **i18n:** keyed message catalogues (`bn` default, `en`), interpolation,
  plural rules, `Intl.NumberFormat`/`DateTimeFormat` with Bangla digits
  where appropriate, per-user locale persisted server-side + local,
  `lang` attribute always correct, missing-key reporting in CI (no
  silent English). User content (questions, announcements) is authored
  content, shown as-is; UI chrome is fully keyed, including toasts,
  confirms, errors, support and 404.
- **Design tokens:** one token source (colour, spacing, radius, type
  scale ≥12px for Bangla body text, motion durations/easings) compiled to
  CSS variables + Tailwind theme; light/dark from tokens; role accents
  retained; components consume tokens only — no hard-coded palette
  classes in pages. WCAG AA contrast verified per token pair in both
  themes (fixing §8.5).
- **Animation:** purposeful, compositor-only (transform/opacity), 60fps
  budget on low-end devices: page transitions, palette/sheet motion,
  timer urgency, result reveal, score count-up. All gated by
  `prefers-reduced-motion` and the low-end/data-saver profile; skeleton
  pulse/spin also gated. No animation library unless it earns its bytes;
  CSS + small hooks first.
- **Exam screen:** parity-plus — palette, flag, keyboard with roving
  tabindex radio behaviour + fieldset/legend, focus-trapped sheets,
  autosave status, distraction-free mode, font-size setting, aria-live
  timer milestones.

### 11.12 Error model, logging, observability

- **Typed errors everywhere:** API returns
  `{ error: { code, message_key, params, correlation_id, fields? } }`
  with stable codes (`exam.deadline_passed`, `voucher.invalid`,
  `payment.duplicate_txid`, …); client maps codes to Bangla/English
  messages; field errors render inline with `aria-describedby`/
  `aria-invalid`. No stack traces, SQL, paths, emails or uids in user
  messages (fixing §7.1). Correlation ID shown in the UI and quotable to
  support.
- **Client:** route/section error boundaries with retry, global handler
  reporting (code + correlation id + route, no PII) to an API endpoint;
  fetch wrapper with timeout, retry-with-backoff for idempotent GETs and
  autosave, idempotency keys for mutations; offline queue for autosave
  and support sends with visible sync state.
- **Server:** structured logs (JSON lines: correlation id, user id,
  route, status, duration; never passwords/tokens/voucher codes/TxIDs in
  full), log rotation within cPanel limits, admin health panel (DB, R2,
  DO relay, SMTP, cron last-run, queue depth, free-tier usage counters),
  audit log server-written for every privileged/money/access action.
- **Graceful degradation:** R2 down → uploads queue with honest state,
  text flows continue; DO down → polling; Upstash/KV down → MySQL;
  SMTP down → mail queues and retries; Gemini down/absent → AI import
  disabled with explanation, JSON import unaffected.

### 11.13 Maintainability standards (binding for Phase 2)

The current codebase's failure mode is monoliths + duplicated hand-rolled
rules + stringly-typed everything. The rebuild is held to:

- **Modular structure:** Laravel domains (Identity, Taxonomy, Questions,
  Exams, Commerce, Support, Ops) with controllers → form requests →
  services/actions → models; no business logic in controllers or Blade/
  React components. React feature folders (exam, catalog, commerce,
  support, admin…) with small components; no file over ~400 lines without
  justification; shared UI primitives from the design system only.
- **Typed contracts:** API resources + OpenAPI (or equivalent) generated/
  checked in CI; TypeScript strict mode; shared enums (statuses,
  permissions, error codes) defined once and mirrored by codegen or
  contract tests — never re-typed by hand on both sides.
- **Tests before commit (§13.1):** PHPUnit/Pest feature tests for scoring,
  auth, permissions/ownership, voucher/payment transactions, attempt
  state machine; Vitest + Testing Library for exam client logic
  (autosave/resync, timer display, i18n); Playwright smoke flows (guest
  free exam, register→login→exam→result, order→pay→approve, support
  chat) run in CI. Coverage gates on the security-critical domains.
- **CI:** lint (Pint/ESLint), typecheck (PHPStan/Laravel + `tsc`),
  tests, dependency audit (`composer audit`, `npm audit`), secret
  scanning, bundle-size budget, i18n missing-key check, accessibility
  checks on key pages. Actions pinned by SHA.
- **Docs/ADRs:** `docs/DEPLOY_CPANEL.md`, seed script, architecture
  decision records for stack/chat/caching/auth choices, runbook for
  backups/restore/incidents, `.env.example` complete and validated.
- **Process:** small logical commits on the branch, conventional
  subjects, no same-subject repair churn (§2.2); migrations for every
  schema change; feature flags for optional externals (AI import,
  Upstash, DO chat).

### 11.14 Threat model: exploit/stealing loopholes and their closure

Assets worth stealing: **answer keys / paid question bank, free access
(subscriptions/vouchers), money (payment fraud), accounts (takeover),
other users' files/data, exam results/reputation, platform control
(root).** Attackers: curious student, paying-student-turned-scraper,
voucher farmer, credential stuffer, malicious/compromised admin,
external scraper. Every loophole found in §5–§6 maps to a closure that
Phase 2 must implement **and test**; "close all loopholes" means this
checklist is green, not that any system is provably perfect.

| # | Threat (finding) | Closure in target design | Proof (test) |
|---|---|---|---|
| T1 | Answer theft / paid-bank harvest (C2, §6) | Answers never serialized pre-submission; entitlement in SQL; per-attempt delivery only; no bulk student endpoint; rate limits + scraping detection on catalog/exam starts | Student token cannot fetch paid question, correct option or explanation via any endpoint; response-schema tests assert absence |
| T2 | Fabricated exam / flipped answers / inflated marks (§6) | Server selects questions, snapshots marks, grades from DB; client sends only attempt id + selections | Tampered payloads (extra fields, foreign question ids) rejected/ignored; grade equals server computation |
| T3 | Resubmission / replay / parallel attempts (§6) | Single active attempt constraint; idempotent exactly-once submit; guest attempt tokens unguessable + expiring | Double-submit, replayed submit, second concurrent attempt all fail safely |
| T4 | Timer tampering / refresh-for-time (§6, §8.3) | Server deadline; late answers rejected; auto-grade on expiry | Answers after deadline rejected; refresh/resume shows true remaining time |
| T5 | Forged results / inflated stats (§6) | Results/counters written only by server grading transaction; no client write path | Direct API attempts to create attempts/scores/counters are 403/404 |
| T6 | Access-voucher forgery (C3) | Server transaction, hashed codes, caps via unique constraints, scope/window/email checks | Forged/expired/over-cap/wrong-email redemptions fail; concurrent redemption race yields exactly cap-many successes |
| T7 | Voucher enumeration / code guessing (H1, C5) | No list/get endpoint; hashed at rest; high-entropy codes; rate limit + Turnstile; generic errors | Enumeration attempts throttled; DB dump reveals no usable codes; seed contains no codes |
| T8 | Discount/price tampering (H5) | Server price authority; transactional discount; amounts DECIMAL server-computed | Client-sent prices/discounts ignored; order totals match catalog |
| T9 | Payment fraud: fake/duplicate TxID, queue spam, self-approval (H5) | TxID unique constraint; order-linked payments; approval transaction + idempotency; self-approval banned; receipt verification | Duplicate TxID rejected; approve-twice is no-op; own payment cannot be self-approved |
| T10 | Privilege escalation: any-admin-is-root (H2), hard-coded root (§3.6), role-sync lag (§3.6) | Per-permission server checks; seeded revocable root; one RBAC source; demotion revokes sessions | Each permission tested allow/deny per endpoint; demoted admin loses access immediately |
| T11 | Account takeover: credential stuffing, token theft, session hijack (H3, M6) | Argon2id/bcrypt, rate limits, Turnstile, httpOnly SameSite cookies, CSRF, session revocation, step-up re-auth, verified-email linking | Stuffing throttled; stolen cookie without CSRF cannot mutate; revoked session dies; Google link requires verified email |
| T12 | Banned/suspended/maintenance bypass (H4) | Server-side status checks on every request | Banned user API access denied; maintenance blocks non-root API, not just UI |
| T13 | File theft / evidence tampering: bearer URLs, overwrite, arbitrary URLs (M2, M3) | Private R2, presigned short-lived URLs after authz, server-chosen keys, no overwrite, attachment IDs only, magic-byte verification, quotas | Other user's receipt/support file unreachable; replaced-object attack impossible; `data:`/external URL injection rejected |
| T14 | Scraping / quota exhaustion (M1, §8.4) | Per-user+IP rate limits after auth, pagination caps, catalog aggregates, upload/support quotas, CDN caching of public GETs | Bulk extraction throttled; limits degrade gracefully for shared NATs (per-user buckets primary) |
| T15 | Injection: SQLi (new), XSS, URL/CSV/prompt injection (M4, M7) | Parameterized queries, framework escaping, scheme allowlist, CSV formula escaping, AI output schema + human approval | Injection test suite on search/import/export; stored-XSS payloads render inert |
| T16 | Secrets/state leakage (C1, H6, M5) | No state files in git; history purged/clean repo; secrets only in cPanel env; minimal health endpoint; typed errors without internals | Secret scan in CI; health response contains no config; error responses contain no stack/SQL/PII |
| T17 | Support-chat abuse: impersonation, closed-thread posting, staff URL injection (M3) | Server-derived sender identity/role, conversation state checks, attachment IDs, rate limits, audit | Student cannot post as staff/root or into others'/closed conversations |
| T18 | Backup/restore abuse (H2, M7) | Backups encrypted, stored in R2 (not the DB), restore root-only + typed confirmation + audit, payload schema-validated | Non-root restore denied; tampered backup rejected |

Residual risks accepted and monitored (not "closed"): a legitimate
student photographing questions; shared accounts (mitigated by session
limits/device signals, not eliminated); cPanel host compromise (mitigated
by least-privilege DB user, backups off-host in R2); free-tier exhaustion
(alerts + fallbacks, §10.4).

---

### 11.15 Flexible platform model (decision: keep flexibility — all types can be done)

Parity core ships first, but the **schema and domain model are flexible
from day one** so ICAB/ICMAB/admission features need configuration and UI,
not rework. Nothing below delays parity; it only forbids hard-coding
today's limits into tables, enums or code paths.

- **Configurable exam modes.** One `exams`/`exam_templates` concept with
  `mode ∈ {practice, ad_hoc, scheduled, model_test}`:
  - *Practice:* student-configured, instant per-question reveal (parity).
  - *Ad-hoc:* student-configured, no reveal until graded (parity exam
    mode).
  - *Scheduled / live window:* admin-created, `opens_at`/`closes_at`,
    fixed question set or blueprint (taxonomy + counts + difficulty mix,
    drawn per attempt or same-for-all), attempt limit, late-join policy.
  - *Model test:* scheduled + fixed set + published result time,
    leaderboard/rank/percentile when enabled.
  Attempts (§11.6) reference an exam/template + config snapshot, so all
  modes share the state machine, autosave, deadline and grading.
- **Flexible taxonomy/tracks.** `tracks → levels → subjects/papers →
  chapters/topics` (§11.3) with admin-defined tracks: school classes,
  SSC, HSC, ICAB (Certificate/Professional/Advanced levels, papers),
  ICMAB, university admission (units), or custom. Labels are data with
  Bangla/English names; no category enum in code. Access scopes attach
  to track/level, so plans/vouchers work uniformly.
- **Extensible question types.** `questions.type ∈ {single_mcq,
  multiple_mcq, true_false, numeric, matching, short_answer, …}` with
  type-specific payload in child tables/validated JSON
  (`question_options` generalizes: correct set, pairs, numeric
  value+tolerance, accepted answers) and a **grader registry** — one
  server-side grader per type behind a common interface. UI ships
  single-correct MCQ first (parity); schema, import format and grading
  contract already accommodate the rest. Passage/stimulus sets via
  optional `question_groups` (shared stem, ordered children). Per-option
  images/explanations fit the options table.
- **Batches/groups.** `groups` + `group_members` (class batch, coaching
  batch, ICAB study group…): exams, announcements and leaderboards can
  target a group; subscriptions can be granted per group; membership is
  admin-managed or join-code based (hashed codes, rate-limited — same
  rules as vouchers, T7).
- **Leaderboard toggleable per exam.** `leaderboard_enabled`,
  `results_publish_at`, anonymity/display-name policy per exam; ranks
  computed server-side from graded attempts only (trustworthy because
  of T5), cached, never from client data.
- **Configurable marking schemes.** Per exam/template (with per-question
  override): marks per question, negative marking (fixed or fractional),
  partial credit for multiple-correct, pass mark, rounding. Scheme is
  snapshotted into the attempt at start; changing a template never
  rewrites history.
- **Configurable everything else that varies by audience:** duration,
  question count, randomization (questions/options), review visibility
  (immediate / after window / never), explanation visibility, attempt
  limits, device/session policy per exam if ever needed — as validated
  config, not code branches.

Roadmap consequence (§13): Phase 2 builds the flexible schema + parity
modes; scheduled/model-test/group/leaderboard UIs and extra question
types arrive as later shippable phases without migrations that rewrite
core tables.

---

## 12. What is impossible or risky on shared cPanel — closest free alternative

| Want | cPanel reality | Closest free alternative (chosen) |
|---|---|---|
| WebSocket server for chat | **Impossible reliably:** request-scoped PHP, Passenger process/idle limits, no daemons | Cloudflare Durable Objects relay + MySQL store + polling fallback (§11.10); polling-only if zero external dependency is preferred |
| Audio/video calls | Out of scope forever (user decision); also impossible on cPanel | None needed. RealtimeKit not used (§10.4) |
| Daemon queue worker | No daemons; long-running processes killed | Database queue drained by cPanel cron every minute, short chunked runs with time budgets; idempotent jobs |
| Scheduler | No system cron control beyond cPanel cron UI | One cron line → Laravel scheduler; all periodic work (expiry sweeps, backup, cleanup, auto-grade) as scheduled commands |
| Redis server | Not provided on shared hosting | Upstash Redis free tier, optional-only, MySQL fallback with identical semantics (§11.7) |
| Long jobs (bulk import, export, backup, bulk email) | Execution-time + RAM caps; request timeouts | Chunked queue jobs + progress state; streaming exports to R2; resumable imports with per-row results |
| OCR / AI question import | No local ML; Gemini free quota/terms-bound, cost risk | Feature-flagged Gemini assist with human approval (parity), JSON import as the always-available path; never a launch dependency |
| Email deliverability | Shared-hosting SMTP: shared IP reputation, sending limits, SPF/DKIM depend on host + Cloudflare DNS setup | Queued, throttled sending; SPF/DKIM/DMARC records in Cloudflare DNS; verification/reset mail prioritized over bulk; bounce handling via logs; bulk email capped and permission-gated |
| Backups | Host backups vary; storing backup in the same DB (today) is not a backup | Nightly cron: `mysqldump` (or PHP chunked export) → gzip → encrypted → R2, retention pruning, restore runbook + tested restore; host backup as second copy if offered |
| File storage on host | Disk quota, no presigned access, PHP proxying bytes burns RAM/time | R2 private bucket + presigned direct transfer (§11.9) |
| Image processing | GD/Imagick may exist; heavy transforms risky | Client-side resize/compress before upload + R2 originals; server verifies type/size only; responsive variants generated lazily in queue if needed |
| Full-text search | MySQL FULLTEXT available; no Elasticsearch | Indexed columns + FULLTEXT for question/admin search; paginated results |
| High concurrency (exam start rush) | Entry-process/connection caps; MySQL connection limits | CDN-cached shell/catalog, lean API responses, indexed queries, connection discipline, autosave debouncing; load-test the actual host before a scheduled-exam launch |
| Custom domains/SSL | cPanel AutoSSL + Cloudflare proxy both free | Cloudflare DNS + proxy for PorikkharHall.com, Full (Strict) TLS to origin |
| Observability | No APM daemon | Structured file logs + admin health panel + correlation IDs (§11.12); free external uptime ping if desired |

Anything not in this table that turns out impossible on the actual host
is raised before scope/cost changes — per the working rules, no silent
substitutions.

---

## 13. Phased roadmap (each phase shippable)

Working rules for every phase: small logical commits on the branch;
**tests for scoring, auth and permissions before each commit** (the
relevant suite green, §11.13); ask before any scope or cost change;
deliverables include `docs/DEPLOY_CPANEL.md` and a seed script (Phase 2);
if something proves impossible on shared cPanel, say so and propose the
closest free alternative (§12).

### 13.1 Phase 2 — Parity core on the new stack (the rebuild)

Shippable outcome: Porikkhar Hall running on cPanel + MySQL + R2 with
every **[impl]** flow from §4, Firebase fully removed, threat checklist
T1–T18 green.

1. **Foundation:** repo hygiene (clean history per C1, secret scanning,
   CI), Laravel API skeleton, migrations for the flexible schema
   (§11.3, §11.15), seed script (taxonomy/plans/settings; **no voucher
   codes or payment accounts in code** — generated/entered at deploy),
   `.env.example` + boot validation, design tokens + i18n catalogues,
   typed error model, audit logging.
2. **Identity:** email+password (argon2id/bcrypt), Google OAuth with
   verified-email linking, verification/reset mail, cookie sessions +
   CSRF, RBAC (30 permissions), root seeding, banned/maintenance
   enforcement, Turnstile. *Gate tests: auth + permission matrix.*
3. **Catalog + questions:** tracks/levels/subjects/chapters CRUD, question
   bank CRUD + JSON import + reports, entitlement-scoped catalog APIs,
   R2 presigned image uploads. *Gate tests: T1, T13, T15.*
4. **Exam engine:** attempt state machine, server selection/deadline/
   autosave/resume, practice reveal, idempotent grading, results +
   review rehydration, history/wrong/favourites/analytics, dashboard.
   *Gate tests: T2–T5, scoring suite.*
5. **Commerce:** plans, orders (price authority), manual payments (TxID
   unique), vouchers (hashed, transactional), subscriptions,
   announcements, notifications. *Gate tests: T6–T9.*
6. **Admin/root/ops:** users, payments verification, plans/vouchers,
   email center (queued), audit logs, health/maintenance/cache/backups
   (R2), policies, security center (sessions/IP/rate limits), platform
   reset (server-side, root-only, audited).
7. **Support text chat:** MySQL conversations/messages + staff inbox,
   Durable Objects relay with polling fallback, R2 attachments.
   *Gate tests: T17.*
8. **Hardening + launch:** CSP/headers, rate limits, scraping controls,
   bundle/perf budget on low-end profile, WCAG AA pass, Bangla
   completeness check, `docs/DEPLOY_CPANEL.md`, backup/restore drill,
   data migration if approved (§13.4), cutover + Firebase decommission.

Parity checklist mapping: §4.1–§4.7 rows are the acceptance list;
§4.9 stub/partial/absent rows are explicitly decided in §14 (contact
form becomes a real persisted form or is dropped; announcement targeting
enforced; maintenance scheduling via cron; old-attempt review fixed).

### 13.2 Phase 3 — Flexibility surfaces (schema already supports them)

Scheduled/live-window exams + model tests, batches/groups, per-exam
leaderboards, marking-scheme editor, additional question types UI
(multiple-correct, true/false, numeric, matching, passage sets),
ICAB/ICMAB/admission track content tooling. Each item shippable
independently behind feature flags.

### 13.3 Phase 4 — Growth (only if wanted, each optional)

Payment gateway integration (if a free/acceptable-fee route exists),
push notifications, certificates, public model-test events, richer
analytics/cohort comparison, AI import expansion. No item here may
introduce cost without explicit approval.

### 13.4 Migration plan for existing Firestore data/users

Depends on open decision §14.4 (migrate vs fresh start). If migrating:

- **Content/commerce data** (taxonomy, questions, plans, orders,
  payments, subscriptions, vouchers, attempts): one-off export from
  Firestore (Admin SDK script run locally, not on cPanel) → transform →
  import via Laravel seeders/commands with `legacy_id` mapping,
  `DECIMAL` money conversion, option extraction into `question_options`,
  voucher codes re-hashed (existing codes keep working once, then
  rotate), files copied Firebase Storage/Firestore-base64/R2 → R2 with
  `attachments` rows. Validate counts + spot-check entitlements before
  cutover; keep the export encrypted and delete after verification.
- **Users:** auth today is **Google-only — there are no passwords to
  migrate.** (Firebase password hashes, had they existed, are scrypt
  with a project salt and would need a custom verifier; not applicable
  here.) Migrated users sign in with Google (matched by verified email
  to the migrated row, `legacy_uid` retained) or set a password via the
  reset flow. Roles/permissions migrate to RBAC tables; the hard-coded
  root becomes a normal seeded root. Sessions/devices/security state do
  **not** migrate (C1: treat as disclosed; everyone re-authenticates).
- **Trust caveat:** historical attempts/scores were client-written (§6)
  and must be labelled as legacy/unverified if shown; leaderboards, if
  enabled, start from server-graded attempts only.
- **Cutover:** freeze writes → final export/import → smoke tests →
  DNS/Cloudflare switch → monitor → lock down/decommission the Firebase
  project so C2/H1 rules expose nothing further.

### 13.5 Risks

| Risk | Mitigation |
|---|---|
| Actual cPanel host weaker than assumed (PHP version, cron granularity, process caps) | Verify §14 host-fact before Phase 2; fallback stack decision point (§10.3); load test |
| Free-tier exhaustion (Workers/DO/KV/Upstash/R2 ops) | Usage counters + admin alerts; polling/MySQL fallbacks; presigned transfers minimize ops |
| Scope creep from flexibility (§11.15) delaying parity | Schema flexible, UI parity-first; Phase 3 items feature-flagged and separately approved |
| Bangla translation completeness | Keyed catalogues + CI missing-key gate from day one; native-speaker review pass |
| Email deliverability on shared SMTP | SPF/DKIM/DMARC, throttling, priority queue; Google login reduces dependence on mail |
| Data migration surprises (denormalized/inconsistent Firestore docs) | Dry-run import with validation report; legacy labelling; fresh-start option kept open (§14.4) |
| Single-maintainer bus factor | Maintainability standards §11.13, ADRs, runbook, deploy doc |

---

## 14. Decisions for approval

**Already decided (recorded, not open):**

- Firebase removed fully; cPanel + MySQL core; Cloudflare R2 storage,
  Cloudflare caching, optional free Redis-like (Upstash) only if
  degradable.
- Live support is **text chat only — no audio/video calls ever**;
  RealtimeKit is not used.
- Auth = **email + password plus Google login** (direct OAuth, no
  Firebase), account linking by verified email (§11.4).
- **Flexibility kept:** configurable exam modes (practice, ad-hoc,
  scheduled/live window, model test), flexible tracks (school, ICAB,
  ICMAB, university admission, custom), extensible question types,
  batches/groups, toggleable leaderboards, configurable marking schemes
  — schema from day one, parity core first (§11.15).
- Upgrade UI, animation, security and maintainability with best
  practices at each stage; close all exploit/stealing loopholes
  (§11.14 checklist); deliver the whole platform in shippable phases
  (§13). Phase 2 starts only after this audit is approved.

**Open decisions (numbered, with recommendation):**

1. **Stack:** Laravel API + React SPA (recommended, §10.3) vs
   Node/Passenger vs Python. *Recommendation: Laravel, subject to host
   PHP verification (§14 open decision 8).*
2. **Support chat transport:** Durable Objects WebSocket relay with
   polling fallback (recommended, §11.10) vs polling-only
   (cPanel-only, simpler, seconds of latency). API supports both;
   switching later is a client flag.
3. **Payments:** stay manual-verification only for launch (recommended;
   parity, zero fees) vs pursue a gateway in Phase 4.
4. **Existing data:** migrate Firestore content/users (§13.4) vs fresh
   start with seed + re-entry. *Recommendation: migrate content and
   users if real students/payments exist; fresh-start if the current
   data is only seed/demo — confirm which.*
5. **Voice notes in support chat:** keep as R2 audio attachments
   (parity) or drop for text+files only. *Recommendation: keep;
   it is an attachment, not a call, and costs nothing extra.*
6. **AI question import:** keep feature-flagged Gemini assist
   (human-approved) vs drop until Phase 4. *Recommendation: keep
   flagged off by default; JSON import is the parity path.*
7. **Contact form + announcement targeting + maintenance scheduling**
   (§4.9 partials): implement properly (recommended) vs drop.
8. **cPanel host facts (partially confirmed 2026-12-27):** PHP 8.5,
   cron available, SSH limited to the user account (no root),
   Node.js available. This confirms the Laravel-on-PHP recommendation
   (§10.3) is viable and cron-driven queues/scheduler (§11) will work;
   Node remains available but is not needed as the API runtime.
   Still to verify on the host before Phase 2 deploy: PHP extensions
   (argon2id, gd/imagick, intl, zip), MySQL/MariaDB version,
   RAM/process/entry limits, execution-time cap, SMTP limits,
   disk quota, Composer availability over SSH.
9. **Repo/history:** start Porikkhar Hall in a clean repo (recommended,
   per C1) vs purge history in place with `git filter-repo`.

---

*End of Phase 1 audit. No app code was changed. Awaiting approval and
answers to §14 before Phase 2.*
