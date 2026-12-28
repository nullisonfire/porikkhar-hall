# Porikkhar Hall — Overnight Upgrade Gap Analysis

> Compared 2026-12-27. Original (read-only):
> `~/workspace/projects/original-ref/apexmcq-feat-porikkha-ghor-experience/`
> (paths below as `orig:src/…`). Rebuild: `~/workspace/projects/porikkhar-hall/`
> (paths below as `reb:frontend/src/…`, `reb:backend/…`). Cross-checked against
> `~/workspace/projects/audit-notes/01-stack-features.md`.
> This file is analysis only — no code was changed to produce it.

## 0. Verdict and scale

The rebuild is a **functionally broad but visually and experientially thin**
re-implementation. The Laravel API covers most CRUD/commerce/exam/support
operations, and the SPA has a route for most student flows, but almost every
screen is a generic card/table/form where the original had a purpose-built,
icon-rich, animated surface. Entire original surfaces have no rebuild
counterpart: **student dashboard, wrong-questions, terms/privacy, contact,
maintenance page, root console, security center, hijack reports, student
security page, email center, AI import, import history, admin subscriptions,
and all five operations panels except payment accounts.**

| Measure | Original | Rebuild |
|---|---|---|
| Frontend source (ts/tsx/css, excl. tests) | 29 files, ~22,565 lines (`orig:src/`) | 21 files, ~4,127 lines (`reb:frontend/src/`) |
| Page files | 11 (`orig:src/pages/`, 59–4,118 lines each) | 8 (`reb:frontend/src/pages/`, 81–799 lines each) |
| Component files | `AppShells` 732 + `DesignSystem` 543 + `CommonUI` 515 + `ConsoleOperationsPanels` 1,134 + `LocalizedText` 60 | `components/ui.tsx` 204 only |
| Icons | `lucide-react`, 91 distinct icons imported in 16 files | none — text/unicode glyphs (`☀ ☾ ⚑ ● ■ □ ◎`) |
| CSS | Tailwind 4 utilities + token layer (`orig:src/index.css`, 280 lines) | hand-written CSS, 219 lines (`reb:frontend/src/styles.css`), no Tailwind |
| Images | 3 generated JPGs (~2.2 MB) + 639 KB favicon | none (no `frontend/public/`, no favicon, no `<img>` except exam question image) |
| Fonts | Plus Jakarta Sans + DM Sans + Hind Siliguri + IBM Plex Mono (Google Fonts) | system stack naming Noto Sans Bengali/Hind Siliguri, **no font actually loaded** |
| Routes | ~25 top-level + 25 admin + 18 root sub-routes | 17 top-level, 1 admin route with 14 in-page tabs, 0 root |
| Backend | Express `server/appFactory.ts` (2,662) + security engine (1,812) + Firestore + R2 worker | Laravel `backend/routes/api.php` (294 lines, ~136 route registrations) + 12 controllers |

**Status legend** (used in every table):
`present-in-rebuild` = comparable feature exists (notes may say rebuild exceeds
original) · `simplified` = exists but materially reduced in depth, fidelity, or
UX · `missing` = no rebuild counterpart (backend-only existence is called out
explicitly where it applies).

### Route map at a glance

| Original route | Rebuild route | Status |
|---|---|---|
| `/` PorikkhaLanding | `/` LandingPage | simplified |
| `/login` (Google only) | `/login`, `/register` (email+password+Google) | present-in-rebuild (exceeds; forgot-password UI missing) |
| `/terms`, `/privacy` | — | missing |
| `/contact` | — | missing |
| `/maintenance` (+ global gate) | — | missing |
| `/classes`, `/classes/:id`, `/subjects/:id[/chapters]` | `/catalog` (single page) | simplified |
| `/dashboard` | — (lands on `/catalog` after login) | missing |
| `/exam/setup`, `/exam/:id`, `/results/:id` | same shapes | simplified (runner closest to parity) |
| `/history`, `/favourites`, `/analytics`, `/notifications`, `/profile` | same names | simplified |
| `/wrong-questions` | — | missing |
| `/plans`, `/redeem-voucher`, `/order/:orderNo`, `/subscriptions` | `/plans` (redeem merged in), `/my-orders` (order+subscriptions merged) | simplified |
| `/security` | sessions block inside `/profile` | simplified |
| `/support`, `/support/inbox` | `/support`, admin tab `support` | simplified (text-only) |
| `/admin/*` (25 sections, deep-linkable) | `/admin` (14 tabs, not deep-linkable) | simplified |
| `/root/*` (18 sections) | — (role/permissions edited inside admin Users tab) | missing |
| — (original had none) | `/scheduled` + leaderboard, `/announcements` | present-in-rebuild (rebuild-only additions) |
| 404, banned screen, compromised-session interstitial | 404 only | simplified |

---

## 1. Original design language (concrete tokens) vs rebuild

Sources: `orig:src/index.css`, `orig:src/components/DesignSystem.tsx`,
`orig:src/components/AppShells.tsx`, `orig:src/lib/motion.ts`,
`orig:src/pages/PorikkhaLanding.tsx`, `orig:index.html`.
Rebuild comparison: `reb:frontend/src/styles.css`, `reb:frontend/index.html`.

### 1.1 Colour tokens

Original runs a **60-30-10 neutral discipline with three product identities**
(student sky / admin indigo / root amber), switched by `data-console`:

| Token | Light | Dark |
|---|---|---|
| `--bg-canvas` | `#f8fafc` | `#090e1a` |
| `--bg-surface` / `--bg-elevated` | `#ffffff` / `#ffffff` | `#0f172a` / `#111c32` |
| `--bg-subtle` | `#f1f5f9` | `#162033` |
| `--border-hairline` / `--border-strong` | `#e2e8f0` / `#cbd5e1` | `#1e293b` / `#334155` |
| `--text-primary/secondary/muted` | `#0f172a` / `#475569` / `#64748b` | `#f1f5f9` / `#cbd5e1` / `#94a3b8` |
| `--accent-student` (+hover/soft) | `#0369a1` / `#075985` / `#e0f2fe` | `#38bdf8` / `#0ea5e9` / `rgba(14,165,233,.14)` |
| `--accent-admin` (+hover/soft) | `#4338ca` / `#3730a3` / `#eef2ff` | `#818cf8` / `#6366f1` / `rgba(99,102,241,.14)` |
| `--accent-root` (+hover/soft) | `#b45309` / `#92400e` / `#fef3c7` | `#f59e0b` / `#d97706` / `rgba(245,158,11,.15)` |

Brand navy (landing/shells, hardcoded, not in token layer): `#142b52`
(headings, logo gradient start; 12 uses), `#1d3c70` (primary CTA bg, hover
`blue-700`; 9 uses), `#2563eb` (logo gradient end), hero panel
`#10264b → #173b70 → #0d6a75`, CTA band `#142b52 → #1d3c70 → #0f766e`,
dark header `bg-[#09142a]/90`, features band solid `#10264b`.
Semantic: success emerald/teal, warning amber, danger rose-600
(`DesignSystem.tsx:45-57` button variants: primary `sky-700→800`, danger
`rose-600→700`, admin `indigo-600→700`, root `amber-700→800`).
Focus ring: 2px solid console accent, 2px offset (`index.css` base layer).
Selection: `selection:bg-sky-600 selection:text-white` (`orig:index.html`).

**Rebuild delta:** single accent `#0b5cad`/`#084a8a` (dark `#5ea9e6`), bg
`#f6f8fb`, surface `#fff`, surface-2 `#eef3f9`, text `#14202e`, muted
`#475569`, border `#cbd5e1`; dark bg `#0f172a`, surface `#182338`. **No
student/admin/root identity split, no brand navy, no gradients anywhere**
(0 `gradient` occurrences vs 11 gradient utilities + 4 landing path gradients
in original), focus ring is amber `#b45309` 3px for everything.

### 1.2 Gradients and decorative colour (original only)

- Logo tile: `bg-gradient-to-br from-[#142b52] via-[#1d3c70] to-[#2563eb]`,
  `rounded-2xl`, `shadow-lg shadow-blue-950/20`, white "PG" + teal
  GraduationCap glyph (`AppShells.tsx:35`, `PorikkhaLanding.tsx:38`).
- Hero dashboard mock: `rounded-[2rem]`, gradient `#10264b→#173b70→#0d6a75`,
  `border-white/70`, `shadow-2xl shadow-blue-950/20`, inner glass cards
  `bg-white/10 border-white/15 backdrop-blur rounded-2xl`, white study-flow
  card, teal pill `bg-teal-300/15 text-teal-100`, blurred halo behind:
  `-inset-4 rounded-[2.5rem] bg-gradient-to-br from-blue-500/20 via-teal-400/10
  to-violet-500/20 blur-2xl`; page blobs `bg-blue-400/15` / `bg-teal-300/15`
  `blur-3xl` 520px/380px circles.
- Learning-path icon tiles (h-14 w-14, `rounded-2xl`, white icon, `shadow-lg`):
  free `teal-500→cyan-500`, school `blue-600→indigo-500`, SSC
  `violet-600→fuchsia-500`, HSC `amber-500→orange-500`.
- Shell accents: student sidebar header `from-[#142b52]/[0.04] to-teal-500/[0.04]`;
  admin sidebar header `from-blue-500/10 to-teal-400/5` on dark slate; root
  `from-teal-500/10 to-blue-500/5`. Admin/root sidebars are dark
  (`slate-300` text, active `bg-indigo-600` admin) even in light mode.
- Image overlay (dead landing): `bg-gradient-to-t from-slate-950/90
  via-slate-950/45 to-transparent`.

### 1.3 Typography

| Role | Original | Rebuild |
|---|---|---|
| Display/headings | `'Plus Jakarta Sans','Hind Siliguri',system-ui`, `letter-spacing:-0.015em` | same body stack, weight only |
| Body | `'DM Sans','Hind Siliguri','Plus Jakarta Sans',system-ui` | `"Noto Sans Bengali","Hind Siliguri",system-ui` (not loaded) |
| Mono/numerals | `'IBM Plex Mono'`, `tabular-nums` (timers, badges, counts) | `tabular-nums` on timer only |
| Loading | Google Fonts: DM Sans 400–700 ital, Hind Siliguri 400–700, IBM Plex Mono 400–600, Plus Jakarta 500–800; `lang="bn"`, OG/Twitter meta, dual `theme-color` `#f5f8fd`/`#0b1120` | no font link, no OG meta, single `theme-color #0b5cad`, pre-paint theme/lang script (rebuild-only, keep) |
| Hero H1 | `text-4xl sm:text-5xl lg:text-[3.65rem] font-black leading-[1.13] tracking-tight text-[#142b52]` | `clamp(1.9rem,6vw,3rem)` weight 800 |
| Section H2 | `text-3xl sm:text-4xl font-black tracking-tight`, eyebrow `text-xs font-extrabold uppercase tracking-[.2em] text-teal-600` | plain `h2`, no eyebrow pattern |
| Body copy | `text-sm sm:text-base leading-7/8 text-slate-600` | 16px/1.6, muted `#475569` |
| Dense UI | `text-xs` ×557, `text-sm` ×243, `text-[11px]` ×72, `text-[10px]` ×12 across src — consoles are deliberately dense | uniform ~16px everywhere; admin tables 14–16px |
| Math/Bangla reading | `.math-readable` line-height 1.65, sup/sub at 0.72em offset −0.42em/−0.22em | no math typography |

### 1.4 Shape, elevation, layout, shells

- Radii (original frequency): `rounded-lg` ×343 (controls/nav), `rounded-xl`
  ×187 (cards), `rounded-2xl` ×38 (modals/hero tiles), `rounded-full` ×24
  (pills/avatars), `rounded-3xl` ×3 (landing cards), hero `rounded-[2rem]`.
  Elevation is restrained: `shadow-sm` ×9, `shadow-lg` ×6, `shadow-2xl` ×7
  (modals/hero only), most surfaces flat with hairline border.
  **Rebuild:** `--radius:14px`, `--radius-sm:9px`, one shadow
  `0 2px 10px rgb(15 35 60/.08)` on every `.card`.
- Container: `max-w-7xl mx-auto px-4 sm:px-6 lg:px-8` (landing/public/student
  content); section rhythm `py-20 lg:py-24`, `gap-5` card grids.
  **Rebuild:** `--maxw:1080px`, 16px gutters, `main` padding 24/64px.
- Public header: sticky, `h-[72px]`, `bg-white/90 backdrop-blur-xl`
  (dark `#09142a/90`), hairline border, `shadow-sm shadow-slate-900/[0.02]`.
  **Rebuild:** sticky plain surface header, `min-height:60px`, wraps nav.
- Student shell: desktop sidebar `w-64` collapsible to `w-[72px]` (persisted
  `apexmcq_sidebar_collapsed`), 72px gradient brand header, grouped nav
  (Learning / Practice & Review / Access & Account), 38px/34px nav rows
  `rounded-lg text-xs`, unread dot/badge, admin/root cross-links, sign-out
  block; top bar `h-[64px]` sticky blur; mobile `SlideDrawer` 288px +
  fixed bottom quick-nav (5 cols, `h-14`, `bg-white/95 backdrop-blur-md
  pb-safe`, content `pb-22 lg:pb-8`). **Rebuild:** one wrapping top nav for
  everyone, no sidebar, no drawer, no bottom nav, no grouping.
- Admin/root shells: bespoke dark collapsible sidebars, grouped nav
  (admin: Core/Academic/Monetization/Communications/Operations; root:
  Governance/Operations & Compliance/Platform Oversight), pending-payment /
  pending-report amber badges, mobile drawer, sign-in and access-denied
  full-screen cards with console accent. **Rebuild:** tab row of buttons
  inside the student chrome; no badges, no grouping, no deep links.
- Exam shell: distraction-reduced, no student sidebar, palette as
  `BottomSheet`. **Rebuild:** header/footer hidden on `/exam/:id` (good),
  palette inline card below question.
- Touch/safe-area: `.touch-target` 44×44, `.pb-safe`
  `max(0.5rem, env(safe-area-inset-bottom))`, buttons sm 38/34px, md 44/40px,
  lg 48px. **Rebuild:** 44px nav, 48px buttons/inputs, 52px options — equal
  or better; keep.

### 1.5 Motion

Original tokens: `--ease-out-expo:cubic-bezier(0.22,1,0.36,1)`,
`--ease-standard:cubic-bezier(0.2,0,0,1)`, `--dur-micro:120ms`,
`--dur-fast:180ms`, `--dur-page:220ms`. Compositor-only keyframes:
`ui-fade-in` (opacity), `ui-fade-up` (+8px), `ui-sheet-up` (+24px),
`ui-drawer-left` (−20px), `ui-toast-in` (+10px, scale .98); utility classes
`animate-fade-in/fade-up/sheet-up/drawer-left/toast-in` (used ×11/9/5/4/5),
plus `animate-pulse` ×14 (skeletons), `animate-spin` ×9 (loaders).
`.press-subtle`: 120ms transitions, `:active scale(0.985)`. Hover lifts on
landing cards `hover:-translate-y-2 hover:shadow-xl duration-300`, CTA
`hover:-translate-y-1`, arrow `group-hover:translate-x-1`, hero stagger
`[animation-delay:100ms]`. `orig:src/lib/motion.ts` (141 lines):
`initThemeEarly` (FOUC-free theme), `detectReducedMotionPreference`
(prefers-reduced-motion **or** `saveData` **or** `deviceMemory<=2` **or**
`hardwareConcurrency<=2` → `data-motion="reduced"` kills animations),
`useInViewReveal` (IntersectionObserver, threshold 0.08, rootMargin −24px,
fires once), `useOnlineStatus`. Note: `motion` package is a dependency but
no `motion.*`/`AnimatePresence` usage exists in src — all motion is CSS.
Scrollbars hidden globally; smooth scroll (auto under reduced motion).

**Rebuild delta:** `--motion-fast:120ms`, `--motion:200ms`,
`--ease:cubic-bezier(.2,.7,.3,1)`; one `page-in` keyframe (opacity+8px,
200ms; result reveal 320ms), skeleton `pulse` 1.4s, timer `urgency` pulse,
button `scale(.98)`, progress/bar `scaleX` transitions, score count-up
900ms (`ResultPage.tsx:11`, reduced-motion aware — rebuild-only, keep).
No sheet/drawer/toast entrance variants, no press-subtle system, no
low-end-device motion degradation, no in-view reveal, scrollbars visible.

### 1.6 Icons and images

Original: 91 Lucide icons (LayoutDashboard, GraduationCap, FileCheck2,
RotateCcw, Heart, History, BarChart3, CreditCard, Ticket, Bell, Shield,
Headphones, User, Users, BookOpen, FolderTree, ClipboardList, FileJson,
Sparkles, Flag, Megaphone, Mail, Activity, Wrench, Database, Archive,
FileText, ShieldAlert, UserCog, KeyRound, Settings, Wallet, Zap, Trophy,
BrainCircuit, BookOpenCheck, Target, Languages, Moon/Sun, Menu/X,
PanelLeftClose/Open, Mic, Paperclip, Send, …), typically `w-4 h-4` in nav,
`h-7 w-7` in landing tiles. Images: `hero_academic_stem_….jpg` (762 KB),
`subject_stem_physics_….jpg` (801 KB), `avatar_scholar_mentor_….jpg`
(655 KB) — used only by the dead `LandingPage` (`PublicPages.tsx:22-24`);
live landing is pure CSS/SVG-icon composition. Favicon 639 KB (root +
`public/`). **Rebuild:** zero icons, zero images, zero favicon; unicode
glyphs in header/exam/support. This single gap accounts for much of the
"inferior UI" impression.


---

## 2. App shells, routing, global gates, i18n, theme

| Item | Status | Original | Rebuild / gap |
|---|---|---|---|
| Hand-rolled router, query/hash/trailing-slash normalisation | simplified | `orig:src/App.tsx:171` `AppRouter` | `reb:frontend/src/App.tsx:27` `Shell` — pathname+search only; admin sections not in URL, so no deep-link/back-button per section |
| Route-level `lazy()` splitting | present-in-rebuild | `App.tsx:17-85` (student/exam/monetization/admin/root/security/support lazy, public eager) | `App.tsx:9-25` all pages lazy incl. landing — equal/better |
| Public header (brand tile, Classes/Free Exam/Plans/Support, language+theme toggles, auth-aware CTA, mobile menu incl. Terms/Privacy, admin/root links) | simplified | `orig:src/components/AppShells.tsx:59` `PublicHeader`, `:32` `PorikkhaBrand`, `:44` `LanguageToggle` | `App.tsx:27` single wrapping nav, text brand, unicode theme glyph, no mobile menu, no free-exam/terms/privacy/contact links |
| Public footer (brand, blurb, Classes/Plans/Terms/Privacy/Contact) | simplified | `AppShells.tsx:245` `PublicFooter`; landing has own footer `PorikkhaLanding.tsx:58` | one-line `footer.note` in `App.tsx` |
| Student shell: collapsible sidebar, grouped nav (14 items), unread badge, admin/root cross-links, sign-out | missing | `AppShells.tsx:298` `StudentShell` (nav `:347-362`) | no sidebar; logged-in links appended to public top nav |
| Student mobile drawer + bottom quick-nav (Home/Classes/Exam/Mistakes/Menu) | missing | `AppShells.tsx:298` (drawer via `SlideDrawer`, bottom nav `:689+`) | nav wraps to multiple rows on mobile |
| Announcement banner slot in student shell | missing | `StudentShell` banner slot; dashboard shows first active announcement | announcements only on `/announcements` page; no banner/modal anywhere |
| Admin shell (dark grouped sidebar, badges, drawer, sign-in/denied screens) | simplified | `orig:src/pages/AdminConsolePages.tsx:134` `AdminConsoleRouter` | tab buttons in student chrome (`AdminPages.tsx:547`); denied = one card; no badges/grouping |
| Root shell (dark grouped sidebar, badges, drawer, sign-in/denied screens) | missing | `orig:src/pages/RootConsolePages.tsx:185` `RootConsoleRouter` | no `/root` route at all |
| Exam shell (no sidebar, focused) | present-in-rebuild | `ExamEnginePages.tsx:558` own shell | header/footer suppressed on `/exam/:id` (`App.tsx:31`); focus mode + large-text toggles are rebuild-only |
| Maintenance gate (root + `/login` + `/root*` bypass) | missing | `App.tsx:174-188` | no maintenance flag read, no page |
| Banned-account screen (except `/contact`) | missing | `App.tsx:89` `BannedAccountScreen`, gate `:190` | banned/suspended only fail API calls; no dedicated screen |
| Compromised-session interstitial overlay | missing | `App.tsx:161` `CompromisedGate` + `SecurityPages.tsx:34` | nothing |
| 404 page | simplified | `App.tsx:132` `NotFoundPage` (with header/footer) | inline state card in `App.tsx` |
| Error boundary + offline banner + skip-to-content | simplified | `App.tsx:388-399`; `CommonUI.tsx:11`, `DesignSystem.tsx:10,21` (floating toast-style offline banner) | `ui.tsx:43,49` boundary, skip link + top offline strip in `App.tsx` — present but plain; no error detail/reload affordance parity |
| Toasts + confirm modal (global, via context) | simplified | `CommonUI.tsx:93` `ToastContainer`, `:144` `ConfirmModal` (destructive variant, bottom-sheet on mobile) | `ui.tsx:90,96` single-message toast, `:107` centred confirm dialog; exam submit uses native `window.confirm` |
| Bangla-first i18n, EN toggle, persisted | present-in-rebuild | `orig:src/lib/i18n.ts` (636) dictionary string-matching + `LocalizedText.tsx` DOM translation; untranslated strings silently stay English | `reb:frontend/src/i18n/messages.ts` + `extra.ts` (612) keyed catalogues, hardcoded-string scan test — **rebuild is structurally better**; keep, extend keys for new UI |
| Dark/light theme, persisted, OS-aware, FOUC-free | present-in-rebuild | `PlatformContext.tsx:177-188`, `motion.ts` `initThemeEarly` | `AppContext.tsx:22-52` + pre-paint script in `index.html` — parity |
| Reduced-motion + low-end degradation | simplified | `motion.ts` (saveData/deviceMemory/cores → `data-motion`) | `prefers-reduced-motion` media query only (`styles.css`, `lib/logic.ts`) |
| Online/offline reactivity | present-in-rebuild | `motion.ts` `useOnlineStatus`, offline banner | `AppContext.tsx:35,56`, banner + exam/support resync — parity or better |
| Global store (auth/role/permissions/catalog/student/admin data/active exam/toasts/theme) | simplified | `orig:src/context/PlatformContext.tsx` (737) | `AppContext.tsx` (89) auth/theme/locale/online only; per-page fetching — cleaner, but no shared catalog/cache, no announcement/notification state beyond header count |
| Seed/demo fallback content | simplified | `orig:src/data/seedData.ts` (777): 13 classes, 14 subjects, 15 chapters, 22 questions, 6 plans, 3 payment accounts, 2 vouchers, templates, policy | hardcoded demo attempt/result only (`ExamPage.tsx:13`, `ResultPage.tsx:28`); empty DB = empty site |

## 3. Public / landing / auth / catalog

| Item | Status | Original | Rebuild / gap |
|---|---|---|---|
| Landing hero: eyebrow pill, black headline, sub, dual CTA, trust row with icon avatars | simplified | `PorikkhaLanding.tsx:18` (own header/footer, bn/en copy object) | `PublicPages.tsx:9` `LandingPage`: H1 + paragraph + 2 buttons |
| Hero dashboard mock (gradient panel, glass cards, live class/free-MCQ counts, study-flow card) | missing | `PorikkhaLanding.tsx:48` | — |
| Stats strip (4 icon stats, bordered band) | missing | `PorikkhaLanding.tsx:51` | — |
| Learning-path cards ×4 (gradient icon tile, count eyebrow, hover lift, "Start here" pill) | missing | `PorikkhaLanding.tsx:52` (Free/School/SSC/HSC) | 3 plain feature cards |
| Features band (dark navy `#10264b`, 4 glass cards) | missing | `PorikkhaLanding.tsx:53` | merged into the 3 plain cards |
| Pricing preview (3 live plan cards, ৳ price, scope/duration, empty state) | missing | `PorikkhaLanding.tsx:54` | plans only on `/plans` |
| Final CTA band (gradient, white button) | missing | `PorikkhaLanding.tsx:55` | — |
| Landing live counts from catalog (active classes, free MCQ count) | missing | `PorikkhaLanding.tsx:25-28` | landing fetches nothing |
| Old landing with hero/STEM/mentor photos, announcement banner | missing (was dead) | `PublicPages.tsx:26` `LandingPage` + 3 JPGs | no images at all; decide: port photos into new landing or drop deliberately |
| Login page (Google popup, config warning, free-exam link, terms/privacy links) | present-in-rebuild | `PublicPages.tsx:384` `LoginPage` | `AuthPages.tsx:6` email+password+Google redirect — exceeds; but no free-exam/terms/privacy links, no split-screen/branding |
| Registration | present-in-rebuild (rebuild-only) | none (Google creates account) | `/register` in `AuthPages.tsx` |
| Forgot/reset password UI | missing | n/a (Google only) | backend exists (`api.php` `auth/password/forgot|reset`), **no frontend page or link** — users cannot use it |
| Terms / Privacy pages (from published policy version) | missing | `PublicPages.tsx:447` `PolicyPage` | no route, no endpoint, no policy model |
| Contact page (form stub + support email + setup guide) | missing | `PublicPages.tsx:490` `ContactPage` (form persisted nothing) | no route; rebuild should implement it properly (persist + admin inbox) not copy the stub |
| Maintenance page (message/ETA from settings, root shortcut) | missing | `PublicPages.tsx:645` `MaintenancePage` | — |
| Classes page (category grouping/filter, subject/question counts, free vs locked, CTAs) | simplified | `StudentAcademicPages.tsx:489` `ClassesPage` | `PublicPages.tsx:53` `CatalogPage`: track cards listing level names + free badge; no counts, no lock state, no filter/search |
| Class detail (subjects grid, paid-access gate, plans/voucher CTAs) | missing | `StudentAcademicPages.tsx:606` `ClassDetailPage` | no detail route; subjects not browsable |
| Subject chapters (chapter list + counts, All-Chapters Exam, per-chapter Exam launch) | missing | `StudentAcademicPages.tsx:740` `SubjectChaptersPage` | chapters never shown to students (`/catalog/chapters` endpoint unused by SPA) |
| Free exam as guest (setup/runner/results without auth) | simplified | guest scope, attempt not persisted | setup page reachable, but attempt creation requires auth; only hardcoded `/exam/demo` is guest-usable |
| Catalog model | present-in-rebuild (exceeds) | class→subject→chapter, school-only categories | track→level→subject→chapter (`api.php` catalog + `catalog/tree`) covers ICAB/ICMAB/admission — keep, surface it in UI |

## 4. Student academic + tools

| Item | Status | Original | Rebuild / gap |
|---|---|---|---|
| Dashboard: welcome, announcement, focus/next-action, stat cards (exams/questions/correct/wrong/streak), accuracy chart, quick counts, subscription status + CTAs, subjects-needing-focus, free-exam diagnostic, recently studied, recent attempts | missing | `StudentAcademicPages.tsx:27` `StudentDashboardPage` (462 lines) | **no dashboard route**; login lands on `/catalog`. Biggest single student gap |
| History (search by title, attempt table/cards, click→results) | simplified | `StudentToolsPages.tsx:25` `HistoryPage` | `StudentPages.tsx:291` paginated table + resume/result buttons (resume exceeds original); no search/filter |
| Wrong questions (unmastered/all toggle, subject filter, correct answer shown, drill launch, mastery model) | missing | `StudentToolsPages.tsx:140` `WrongQuestionsPage` | no page, no endpoint, no mastery/history model; only retry-incorrect from a single result |
| Favourites (class+difficulty filters, personal note, remove, practice launch) | simplified | `StudentToolsPages.tsx:280` `FavouritesPage` | `StudentPages.tsx:325` list + note save + delete; no filters, no practice launch, question body/options not shown richly |
| Analytics (mastered ratio, streak, accuracy trend line chart, subject mastery bars, strongest/weakest chapters) | simplified | `StudentToolsPages.tsx:442` `AnalyticsPage` + `CommonUI.tsx:282,433` SVG charts | `StudentPages.tsx:398` stat cards + CSS bars (by-subject, daily) from `/analytics/summary`; no line chart, no mastered/weakest-chapter, no trend window switch |
| Notifications (list, unread badge, mark one/all read) | present-in-rebuild | `StudentToolsPages.tsx:585` | `StudentPages.tsx:456` + header badge — parity; original also had no push/realtime |
| Announcements (student consumption) | simplified | dashboard first-active + shell banner slot (targeting/modal partial in original) | `StudentPages.tsx:500` dedicated list page (exceeds original list-wise) but no banner/modal/targeting |
| Profile (name edit, email-pref toggle, theme, role/status, policy acceptance, security link) | simplified | `StudentToolsPages.tsx:660` `ProfilePage` | `StudentPages.tsx:523` name+phone edit, password change, sessions — exceeds on password/phone; missing email-pref, policy acceptance, avatar |
| Student security page (bound device, sessions table w/ device/IP/risk, revoke, registered devices, incidents, hijack reports) | simplified | `SecurityPages.tsx:223` `StudentSecurityPage` (567 lines) | sessions table + revoke in profile (`StudentPages.tsx:604`); no device binding, risk, incidents, or reports |
| Scheduled/model tests + leaderboard | present-in-rebuild (rebuild-only) | absent entirely | `StudentPages.tsx:215` `ScheduledPage` + leaderboard table — keep, style to match |
| Subscriptions page (active/past, expiry, order history, Pay Now) | simplified | `MonetizationPages.tsx:815` `SubscriptionsPage` | merged into `MyOrdersPage` (`StudentPages.tsx:98`) top section |

## 5. Exam engine

| Item | Status | Original | Rebuild / gap |
|---|---|---|---|
| Setup: accessible-class list, subject, multi-select chapters (empty=all) | simplified | `ExamEnginePages.tsx:46` `ExamSetupPage` (512 lines) | `ExamSetupPage.tsx:10` (95 lines): track/level/subject selects; **no chapter selection** |
| Setup: mode practice/exam gated by settings flags | simplified | settings `practiceModeEnabled`/`examModeEnabled` | mode select always shown; no flag check |
| Setup: count presets + custom + ALL, duration, difficulty | simplified | presets/custom/ALL, free duration | numeric count 5–100, duration 5–240, difficulty — no presets/ALL |
| Setup: toggles randomize Q/options, only-wrong, only-unanswered, exclude-mastered, include-answered | missing | `ExamConfig` in `orig:src/types/platform.ts:309` | none sent to API |
| Setup: live eligible/planned question count + validation | missing | computed from bank+history | no count preview; failure only on submit |
| Setup: pending config from chapter/class launch, retry/wrong/favourite custom-ID drills | simplified | `customQuestionIds` drills | retry-incorrect endpoint wired from results only; no wrong/favourite drill entry |
| Question selection/grading logic | present-in-rebuild (exceeds) | client-side `platformLogic.ts` select/grade; answers in client memory | server-side attempt creation/grading (`ExamController`, `ScoringService`) — keep; verify filters above get API support |
| Runner: one question, option select/change, prev/next | present-in-rebuild | `ExamEnginePages.tsx:558` (732 lines) | `ExamPage.tsx:26` (274 lines) |
| Runner: MathText rendering (sup/sub, √, log), `.math-readable` | missing | `CommonUI.tsx:59` `MathText`, `platformLogic.ts` `formatMathExpression` | raw text only — maths/chemistry questions render literally |
| Runner: question image | present-in-rebuild | optional image + `SafeImage` fallback | `image_url` `<img>`; no fallback/zoom |
| Runner: difficulty/marks/negative/source/tags display | missing | shown per question | marks in payload, not displayed; no difficulty/source/tags |
| Runner: palette (answered/flagged/current, jump, submit) | simplified | bottom-sheet palette | inline palette card + legend; hidden in focus mode |
| Runner: flag for review (persisted) | present-in-rebuild (exceeds) | in-memory only | flagged in autosave + local draft |
| Runner: keyboard nav (arrows/numbers) | present-in-rebuild | arrows/numbers, disabled when modal open | 1–4, arrows, `m` flag — parity |
| Runner: favourite toggle in-exam | missing | Firestore toggle in runner | endpoint exists, no button in `ExamPage.tsx` |
| Runner: report-question modal (reason enum + suggestion) | missing | modal → `question_reports` | endpoint `POST /questions/{id}/report` exists, no UI |
| Practice mode instant reveal + explanation | missing | reveal after answering | practice mode runs identical to exam; no reveal (check API doesn't leak answers either) |
| Timer: countdown, urgency tones, auto-submit | present-in-rebuild (exceeds) | client-side, <5m/<1m tones | server deadline + offset correction, 5m/1m aria announcements, auto-submit |
| Autosave/resume | present-in-rebuild (exceeds) | sessionStorage answers only; refresh loses exam | server autosave (700ms debounce) + localStorage draft merge + history resume |
| Submit confirm (answered/unanswered counts, lock) | simplified | styled confirm modal | native `window.confirm` with answered/flagged counts |
| Abandon attempt | simplified | n/a (no server attempt) | endpoint `POST …/abandon` exists, no UI button |
| Results: accuracy ring, score/correct/incorrect/unanswered/time cards | simplified | `ExamEnginePages.tsx:1290` + `ProgressRing` | count-up score, %, 3 badges; no ring, no time/accuracy/avg-per-question |
| Results: chapter-wise bar chart | missing | chapter breakdown chart | — |
| Results: review list + filter all/incorrect/correct/skipped, explanations | simplified | filterable review | unfiltered review with your/correct answer + explanation; options not rendered as option list |
| Results: retry incorrect | present-in-rebuild | custom-ID drill | `POST …/retry-incorrect` wired |
| Results: old-attempt review rehydration | present-in-rebuild (exceeds) | summary only if not in memory | graded attempt payload from API |
| Question types | simplified | single-correct MCQ only | admin `type` select exists; runner assumes single-correct — verify multi/true-false actually grade/render before claiming |

## 6. Monetization (student) + live support

| Item | Status | Original | Rebuild / gap |
|---|---|---|---|
| Plans page (filter all/full/class, promo price, scope/duration cards) | simplified | `MonetizationPages.tsx:45` `PlansPage` | `StudentPages.tsx:32` card grid; no filter, no promo/strikethrough, no scope badge depth |
| Create order (server pricing/order number) | present-in-rebuild | `POST /api/orders/calculate` + Firestore | `POST /orders` with optional voucher at creation (original applied discount after) |
| Order payment page (summary original/discount/final, apply discount voucher, choose receiving account w/ instructions, submit method/sender/TrxID/bank/amount, receipt upload, submission history, rejected→resubmit) | simplified | `MonetizationPages.tsx:231` `OrderPaymentPage` (481 lines) | merged form in `MyOrdersPage`: method/TrxID/amount + account cards; **no receipt upload UI** (presign API unused), no sender number/bank fields, no per-order detail page, no discount-apply step, rejection reason/resubmit flow unclear |
| Redeem access voucher page | simplified | `MonetizationPages.tsx:712` dedicated page | form merged into Plans page — functional, less discoverable; no `/redeem-voucher` route/nav |
| Voucher model (access/discount, %/fixed, caps, min order, per-user, dates, allowed email, scope) | simplified | `types/platform.ts:269` full model | admin form covers type/discount/plan/level/caps/dates; no min-order/max-discount/allowed-email/scope fields in UI (verify API) |
| Manual MFS verification workflow (bKash/Nagad/Rocket/Upay/bank) | present-in-rebuild | manual only, no gateway | same model — parity; keep |
| Support: student thread, realtime delivery | present-in-rebuild (exceeds transport) | Firestore `onSnapshot`, `LiveSupportPage.tsx:77` | Durable Objects WebSocket relay + polling fallback (`SupportPage.tsx:15`, `cloudflare/src/`) — keep |
| Support: attachments (image/video/audio/pdf/zip/docx/xlsx/txt, 30 MB, private R2) | missing | upload + kind-aware rendering `LiveSupportPage.tsx:25,32` | text only (2000 chars vs original 5000); presign API exists, unused |
| Support: voice recording (MediaRecorder) | missing | mic record/send/play | — |
| Support: staff inbox (all conversations, last-message preview, mobile list↔thread) | simplified | staff view in `LiveSupportPage.tsx` | admin `SupportInbox` (`AdminPages.tsx:466`): table + open thread + reply + close; no realtime in inbox, no unread/preview richness, assign/reopen API exists but no UI |
| Support: typing/read-receipts/search/canned replies | missing (also absent in original) | absent | absent — industry-standard upgrade item, not parity |
| Support: guest/contact fallback | missing | contact page + mailto | login required, no fallback |


## 7. Admin console (original 25 nav sections vs rebuild 14 tabs)

Original nav config `AdminConsolePages.tsx:103-131`, router `:134`, sections
below. Rebuild: `AdminPages.tsx:547` `AdminConsolePage` — tabs: dashboard,
taxonomy (tracks/levels/subjects/chapters), questions, exams, users, plans,
paymentAccounts, orders, vouchers, announcements, reports, support, settings,
audit. Generic `CrudSection` (`:127`) + `GenericForm` (`:41`) drive most tabs:
raw numeric ID fields (no pickers), no search/filter UI, 20/page pagination.

| Section | Status | Original | Rebuild / gap |
|---|---|---|---|
| Overview (counts, quick tiles, pending payment queue, recent audit) | simplified | `AdminConsolePages.tsx:514` | `AdminPages.tsx:217` stat cards from `/admin/dashboard` only |
| Users & Access (search, status filter, inspector modal w/ stats+subs+orders+admin notes, status changes incl. revoke→revoke subs, manual subscription grant) | simplified | `:630` (372 lines) | `AdminPages.tsx:325` table + edit name/role/status + permission checkboxes; no inspector, notes, grant, search UI (API `q` exists) |
| Classes CRUD (category, order, active, counts) | simplified | `:1002` | taxonomy tab: tracks+levels generic CRUD, ID fields, no counts |
| Subjects CRUD (parent selector, counts) | simplified | `:1183` | generic CRUD, `level_id` typed by hand |
| Chapters CRUD (parent selector, counts) | simplified | `:1345` | generic CRUD, `subject_id` typed by hand |
| Question Bank editor (cascade pickers, Bangla/math text, options, correct radio, explanation, difficulty, scope, status, marks/negative, diagram upload, live student preview, search+filters, archive/restore/delete) | simplified | `:1524` (402 lines) | `AdminPages.tsx:251` flat form: bn/en body+options, type/difficulty/scope/status/marks; **no cascade pickers, no preview, no image upload UI, no search/filter** |
| JSON bulk import (target picker, paste/drop file, validation report, dedupe, commit) | simplified | `:1926` | paste-JSON textarea + import button in questions tab (`:304`); no file drop, no pre-commit validation report |
| Gemini AI import (extract → ambiguity/duplicate flags → per-item edit/approve → commit) | missing | `:2132` (334 lines) + `POST /api/ai/extract-questions` | no UI, no endpoint, no Gemini integration |
| Import history | missing | `:2466` | no import-record model/endpoint/UI |
| Reported questions (status filter, quick-fix editor, resolve/dismiss) | simplified | `:2506` | reports tab: resolve w/ status+note; no quick-fix of question text, no filter |
| Payments & Orders (tabs, status filter, search order/email/sender/TrxID, receipt preview, internal notes, approve→activate sub, reject w/ reason) | simplified | `:2644` (365 lines) | `AdminPages.tsx:389` orders+payments tables, approve/reject w/ reason; no search/filter, no receipt preview, no notes |
| Payment accounts panel (holder/number/type/methods/bank/branch/routing/instructions/active) | simplified | `ConsoleOperationsPanels.tsx:32` (302 lines) | generic CRUD: method/name/number/account name/instructions; no bank/branch/routing/methods list |
| Subscription plans CRUD (scope/class/duration months/price/promo/description/active/order) | simplified | `AdminConsolePages.tsx:3009` | generic CRUD: price/duration_days/level; no promo price, scope, sort order in form |
| Subscriptions admin (search, status filter, extend months, revoke/cancel, reactivate) | missing | `:3173` | no section, no admin subscription endpoints (model exists) |
| Vouchers (single/batch, all fields, usage, activate/deactivate/delete, redemption history) | simplified | `:3292` (289 lines) | create+list generic CRUD, edit disabled in UI though API supports PUT/DELETE; no batch, no redemption history, missing fields (see §6) |
| Announcements (target scope, banner/modal/notification display, important, schedule) | simplified | `:3581` | title/body/schedule/active only; no targeting/display-type/important |
| Email Center (SMTP verify, individual/bulk send by group, templates CRUD, logs) | missing | `:3735` (297 lines) | no UI/endpoints/models; only password-reset mail |
| Audit logs (searchable actor/action/target/details/time) | simplified | `:4032` | read-only table; no search/filter/detail view |
| System Health panel (service status/latency, copy diagnostic JSON) | missing | `ConsoleOperationsPanels.tsx:333` | `GET /health` exists, no admin UI |
| Maintenance panel (toggle, message, ETA, schedule fields) | missing | `ConsoleOperationsPanels.tsx:451` | generic settings key/value could store flags; no typed UI, no gate enforcement |
| Cache Control (status, clear by scope, cacheVersion bump) | missing | `ConsoleOperationsPanels.tsx:579` | no endpoints/UI |
| Backups & Restore (snapshot, verify, download, restore, restore-from-file) | missing | `ConsoleOperationsPanels.tsx:694` (311 lines) | no endpoints/UI/models |
| Policies editor (terms/privacy, version bump, require re-acceptance, publish) | missing | `ConsoleOperationsPanels.tsx:1005` | — |
| Hijack reports (stats, IP/user/status filters, forensic detail, dismiss, block source) | missing | `SecurityConsolePages.tsx:43` (488 lines) | — |
| Live Support Inbox | simplified | `/support/inbox` | support tab (see §6) |
| Exams admin (scheduled/model/adhoc/practice, window, attempt limit, leaderboard) | present-in-rebuild (rebuild-only) | absent | exams tab generic CRUD; no question-set builder/assignment UI — verify how questions attach to an exam |

## 8. Root console + security console/pages + operations panels

| Item | Status | Original | Rebuild / gap |
|---|---|---|---|
| Executive dashboard (KPIs, revenue + payment-method breakdown, approved-payments trend, bank by class, governance activity) | missing | `RootConsolePages.tsx:564` | admin dashboard stat cards only; no revenue/trend |
| Admin management (assign admin/root by email/UID, promote/demote, final-root protection, role sync→session revoke) | simplified | `RootConsolePages.tsx:823` (421 lines) | role select in admin Users edit; no dedicated flow, verify final-root + session-revoke behaviour in API |
| Permission matrix (30 permissions grouped, per-admin toggles) | simplified | `RootConsolePages.tsx:1244` | 30 permission checkboxes inside user edit (`AdminPages.tsx:28,359`); ungrouped, no matrix view |
| Permission presets (Content Moderator/Finance/Support/Full/Clear) | missing | `RootConsolePages.tsx:125-183` | — |
| Platform settings (name, support email, maintenance, practice/exam toggles, infra summary) | simplified | `RootConsolePages.tsx:1488` | generic settings key/value CRUD tab; no typed form, values not consumed by SPA (branding/flags inert) |
| Verify-&-seed curriculum utility | missing | in `RootSettingsSection` | seeders exist server-side; no panel control |
| Danger zone: whole-platform reset (typed confirm, optional reseed) | missing | `RootSettingsSection` + `resetWholePlatformFirestore` | — (decide deliberately; if added, root-only + typed confirm + audit) |
| Security Center overview (blocked requests, rate-limit violations, auto-terminated sessions, IP blocks, hijack count, top endpoints) | missing | `SecurityConsolePages.tsx:531` (734 lines), tabs overview/ip/events/policies/recovery | — |
| IP/CIDR allow/block list CRUD | missing | Security Center `ip` tab | — |
| Security event log | missing | Security Center `events` tab | audit logs only |
| Rate-limit & risk policy editor (per-category limits, high-risk threshold, auto-block duration) | missing | Security Center `policies` tab | hardcoded Laravel throttles in `api.php`; not panel-configurable |
| Emergency account recovery, revoke user sessions, security reset | missing | Security Center `recovery` tab | own-session revoke only |
| Student security page + compromised interstitial | simplified/missing | `SecurityPages.tsx:223`, `:34` | see §4/§2 |
| Device-bound sessions (WebCrypto device identity, signed headers, unfamiliar-device step-up) | missing | `orig:src/lib/deviceSecurity.ts` (385) + Express security engine | cookie session + session list only — decide target model explicitly in security loop (§13) |
| Operations panels as reusable console components (accent indigo/amber variants) | missing | `ConsoleOperationsPanels.tsx` (1,134) shared admin/root | none; payment accounts re-implemented as generic CRUD |

## 9. Design-system components

| Component | Status | Original | Rebuild / gap |
|---|---|---|---|
| Button (6 variants incl. admin/root, 3 sizes, loading spinner, fullWidth, press-subtle) | simplified | `DesignSystem.tsx:73` | `.btn/.secondary/.danger/.small` CSS classes; no loading state, no console variants, no ghost |
| Surface card | simplified | `DesignSystem.tsx:103` | `.card` (heavier shadow, larger radius) |
| SegmentedControl (counts, overflow scroll) | missing | `DesignSystem.tsx:125` | tab button rows |
| StatusIndicator (tone dot + label) | simplified | `DesignSystem.tsx:194` | `StatusBadge` pill (`ui.tsx:131`), no tone colours |
| ProgressBar (tone, transform-animated) | simplified | `DesignSystem.tsx:215` | exam-only `.progress` |
| ProgressRing (SVG, animated dashoffset, centre label) | missing | `DesignSystem.tsx:244` | — (results/analytics need it) |
| BottomSheet (grab handle, safe-area, backdrop fade, sheet-up) | missing | `DesignSystem.tsx:316` | centred dialog only; mobile palette/filters have no sheet pattern |
| SlideDrawer (288px, drawer-left, dark variant, footer slot) | missing | `DesignSystem.tsx:385` | — (shells need it) |
| PageSkeleton variants (student/admin/root/exam shells) | simplified | `DesignSystem.tsx:477` | generic row skeleton (`ui.tsx:6`) |
| SkipToContent / OfflineBanner | present-in-rebuild | `DesignSystem.tsx:10,21` | skip link + offline strip in `App.tsx`; banner styling plain |
| ErrorBoundary (detail, reload) | simplified | `CommonUI.tsx:11` | `ui.tsx:43,49` |
| MathText | missing | `CommonUI.tsx:59` | — |
| ToastContainer (typed, stacked, dismiss) | simplified | `CommonUI.tsx:93` | single toast (`ui.tsx:90`) |
| ConfirmModal (bottom-sheet mobile, destructive) | simplified | `CommonUI.tsx:144` | centred `ConfirmDialog` (`ui.tsx:107`) |
| EmptyState (icon, title, description, action) | simplified | `CommonUI.tsx:230` | fixed-text `EmptyState` (`ui.tsx:17`), no icon/action props |
| SkeletonRows | present-in-rebuild | `CommonUI.tsx:269` | `Skeleton` (`ui.tsx:6`) |
| PerformanceLineChart (SVG, grid, points) | missing | `CommonUI.tsx:282` | — |
| SubjectBarChart (tone bars) | simplified | `CommonUI.tsx:433` | `Bars` in `StudentPages.tsx:380`, single accent |
| SafeImage (gradient fallback) | missing | `CommonUI.tsx:479` | raw `<img>` in exam |
| DataTable / Pagination / Field / ListState | present-in-rebuild (rebuild-only) | tables hand-built per section | `ui.tsx:137-204` — keep, restyle to console density |
| LocalizedText / DOM attribute localisation | present-in-rebuild (superseded) | `LocalizedText.tsx` | keyed i18n — better; do not port |
| Icons | missing | 91 Lucide icons | none; add `lucide-react` (tree-shaken) or inline SVG set |

## 10. Whole-platform control surface (admin + root) — manageable today?

Quality bar: **industry-standard SaaS, no compromise — every platform
behaviour controllable from admin/root panel, no code edit or DB access
needed for operations.** "UI today" = rebuild SPA; "API today" =
`reb:backend/routes/api.php` + controllers. Anything not manageable in UI is
a gap even if the API exists.

| Control surface | UI today | API today | Gap / required control |
|---|---|---|---|
| Site settings (name, support email, locale defaults) | simplified | settings CRUD (`/admin/settings`) | typed settings form; SPA must actually consume values (brand, footer, contact) |
| Branding (logo, favicon, colours, hero copy/images, OG meta) | missing | — | branding section: upload logo/favicon/hero (R2), brand colours, landing copy bn/en, meta; applied without redeploy |
| Tracks/taxonomy (track/level/subject/chapter, order, active, free/paid) | simplified | full CRUD | pickers instead of ID fields, counts, drag/order, cascade-delete guardrails, icon/colour per track |
| Questions (CRUD, preview, image, tags/source, bulk JSON, AI import, import history, reports) | simplified | CRUD + JSON import + reports resolve | preview, image upload, search/filter, validation report, AI import, history, tags/source fields |
| Exams (practice/adhoc/scheduled/model, window, duration, attempt limit, negative marking, leaderboard, question-set rules) | simplified | exam CRUD + available/leaderboard | question assignment/selection rules UI, batch/cohort targeting, publish workflow, results/leaderboard admin view |
| Users (search, inspector, status, notes, grant/revoke subscription, sessions) | simplified | list/show/update, permissions get/set | inspector, notes, grant/extend/revoke, force logout, impersonation policy (explicit yes/no) |
| Roles & permissions (admin/root assignment, matrix, presets) | simplified | role via user update; permissions API | root console, grouped matrix, presets, final-root protection proof, audit on every change |
| Plans/pricing (scope, duration, price/promo, order, active) | simplified | plans CRUD | promo price, scope (track/level/full), sort, feature list bn/en |
| Payments (verify queue, receipt view, approve/reject, notes, refunds/void) | simplified | orders list, payments list/approve/reject | receipt preview, search/filter, internal notes, duplicate-TrxID flagging |
| Payment accounts (methods, bank details, instructions bn/en, active/order) | simplified | CRUD | full field set, per-method instructions preview as student sees it |
| Vouchers (access/discount, batch generate, caps, dates, allowed email, redemptions) | simplified | create/list/show/update/delete, redeem | batch, edit in UI, redemption history, min-order/max-discount/allowed-email |
| Subscriptions (list, extend, revoke, reactivate, grant) | missing | student list only | full admin section + endpoints |
| Announcements (targeting, banner/modal/notification, schedule, important) | simplified | CRUD + catalog/student list | targeting + display type + student banner/modal rendering + dismissal tracking |
| Policies (terms/privacy versions, publish, require re-acceptance, acceptance records) | missing | — | policy model/endpoints/editor + public pages + re-acceptance gate |
| Email templates/logs/center (SMTP verify, send individual/bulk/group, templates, logs, unsubscribe) | missing | password-reset mail only | email center section + endpoints + queue/cron sending on cPanel |
| Support (inbox, assign, close/reopen, canned replies, attachments policy, SLA/unread) | simplified | inbox, assign/close/reopen, messages, chat-token | assign/reopen UI, realtime inbox, unread counts, canned replies; attachments per product decision (text-chat-only constraint) |
| Security controls (IP lists, rate limits, risk thresholds, hijack reports, session revoke, recovery, event log) | missing | throttles hardcoded; audit logs; own sessions | root Security Center + endpoints (see §8) |
| Maintenance (toggle, message bn/en, ETA, schedule, bypass roles) | missing | — | typed panel + global gate + public page |
| Backups/restore (create, list, download, verify, restore, retention) | missing | — | panel + endpoints; backups off-DB (R2), restore drill proof |
| Cache control (status, clear by scope) | missing | catalog `Cache-Control` only | status/clear panel + endpoints |
| System health (API/DB/R2/relay/mail checks, latency, diagnostics) | missing | `GET /health` | health panel consuming expanded checks |
| Audit (search/filter/detail/export, retention) | simplified | list endpoint | search/filter/detail/export UI |
| Analytics (revenue, signups, attempts, question stats, funnel, exports) | simplified | `/admin/dashboard`, `/analytics/summary` | root executive analytics + charts + date ranges + CSV export |
| Feature flags (practice/exam modes, registration, Google login, support, leaderboard, AI import, maintenance, guest exam) | missing | — | flag registry in settings, typed toggles in root panel, SPA+API both enforce |
| Content/landing (hero, paths, features, FAQ, footer links) | missing | — | CMS-lite sections bn/en, preview |
| Notifications (templates, broadcast, delivery log) | missing | per-user list/read | admin broadcast + templates |
| Uploads/media library (question images, receipts, branding; virus/type/size policy) | missing | presign/verify generic | media manager UI + attachment linking + orphan cleanup |
| Localisation (UI strings are code; content bn/en completeness report) | simplified | bn/en fields on most models | completeness dashboard: missing bn/en per entity |
| Platform reset / seed / demo data | missing | seeders server-side | root-only guarded controls or explicit documented exclusion |


## 11. Backend endpoints — present vs missing

Present in rebuild (`reb:backend/routes/api.php`, all under `/api`):
health, csrf-cookie; auth register/login/logout/me, password forgot/reset,
Google redirect/callback; catalog tracks/levels/subjects/chapters/plans/
announcements/tree; admin CRUD tracks/levels/subjects/chapters/questions/
exams/plans/payment-accounts/announcements (+ voucher show/update/delete,
settings get/put, audit-logs list, dashboard, users list/show/update,
permissions list/get/set, payments list, question-reports list/resolve,
support inbox/assign/close/reopen); exam attempts create/show/autosave/
submit/abandon/retry-incorrect, history, available, leaderboard; favourites
list/create/delete; question report; orders create/list/show, order payments
create, voucher redeem, admin orders list, payment approve/reject, admin
voucher create/list; support conversations/messages CRUD + chat-token;
uploads presign/verify; notifications list/read/read-all; student
announcements/subscriptions/payment-accounts/analytics/profile/password
change/sessions list/revoke/revoke-others. Controllers:
`AdminExam/AdminOps/AdminQuestion/AdminTaxonomy/Auth/Catalog/Commerce/Exam/
Health/Student/Support/UploadController.php`.

Missing endpoints needed for parity + control surface (§10). Each needs
permission gating, validation (bn/en where content), audit logging, and tests:

| # | Missing endpoint group | Needed by |
|---|---|---|
| B1 | Public site config: `GET /site` (branding, flags, maintenance, support email, landing content) | shells, landing, maintenance gate |
| B2 | Policies: `GET /policies/{kind}`, admin CRUD/publish, `POST /policies/accept`, acceptance status in `/auth/me` | terms/privacy, re-acceptance |
| B3 | Contact: `POST /contact` (persist + notify), admin list/reply/close | contact page |
| B4 | Student dashboard aggregate: `GET /dashboard` (stats, streak, focus subjects, recent, subscription, announcement) | dashboard |
| B5 | Wrong questions/mastery: `GET /wrong-questions` (filters), drill creation from wrong/favourite sets; per-question history model | wrong page, setup filters |
| B6 | Exam setup support: `GET /exams/eligible-count` (chapter/difficulty/history filters), chapter multi-select + randomize/filter params on attempt creation, practice-reveal contract | setup parity |
| B7 | Result enrichment: chapter breakdown, time/accuracy/avg in attempt payload (or `GET /exams/attempts/{id}/result`) | results page |
| B8 | Order detail enrichment: discount apply after creation (if kept), receipt attachment linking, sender/bank fields, payment submission history | order page |
| B9 | Admin subscriptions: list/show/grant/extend/revoke/reactivate | admin subscriptions, user inspector |
| B10 | Admin user inspector: stats/orders/subscriptions/notes (`GET/PUT /admin/users/{id}/notes`), force-logout | users section |
| B11 | Vouchers: batch create, redemption list, full field set (min order, max discount, allowed email, scope) | vouchers section |
| B12 | Email center: SMTP verify, templates CRUD, send individual/bulk/group, logs | email section |
| B13 | AI import: extract endpoint (provider key server-side), approve/commit; import history list (JSON+AI records) | AI import, history |
| B14 | Ops: health detail, cache status/clear, backups create/list/download/verify/restore, maintenance typed settings | ops panels |
| B15 | Root: admins list/assign/promote/demote, permission presets apply, executive analytics (revenue/trend), seed/reset guarded actions | root console |
| B16 | Security: overview stats, IP/CIDR lists CRUD, security events, rate-limit/risk config, hijack reports list/detail/dismiss/block, emergency recovery, admin session revoke | security center |
| B17 | Student security: device/session detail (IP/UA/risk), incident acknowledge/report, own hijack reports | security page |
| B18 | Support: attachment message type + signed download, unread counts, canned replies, inbox realtime/poll contract | support parity |
| B19 | Announcements: targeting/display fields, dismissal/ack, broadcast-to-notification | announcements |
| B20 | Media: attachment list/link/delete, question-image + receipt + branding purposes on presign | uploads UI |
| B21 | Search/filter params parity: admin lists `q`, status/scope/class filters; student history search | every console table |
| B22 | Feature flags + branding + landing content: typed settings groups with validation, not raw key/value only | control surface |

Also verify (present but suspect): exam `type` variants grading/rendering;
voucher edit/delete permission + UI wiring; settings values actually read by
SPA/API; `catalog/tree` used by SPA (currently three list calls); support
assign/reopen used by UI; abandon used by UI; forgot/reset used by UI.

## 12. Prioritised implementation checklist (4 slices)

Order inside each slice is priority order. A slice is done only when its
items pass the loops in §13–§14 and the loop log (§15) is filled.

### Slice A — Design system + public/landing + shells

- [x] A1. Port design tokens (§1.1) into `styles.css`: canvas/surface/subtle/
  hairline/ink, student/admin/root accents light+dark, brand navy, gradients
  as utility classes; keep rebuild contrast-verified pairs where they differ.
- [x] A2. Load fonts (Plus Jakarta Sans, DM Sans, Hind Siliguri, IBM Plex
  Mono) with `display=swap` + preconnect; display/body/mono stacks; dense
  type scale for consoles (11/12/14px), eyebrow pattern, `.math-readable`.
- [x] A3. Add `lucide-react`; replace all unicode glyphs; icon sizes w-4 nav /
  h-7 tiles; tree-shaking verified in bundle report.
- [x] A4. Component library parity (§9): Button variants/sizes/loading,
  Surface, SegmentedControl, StatusIndicator tones, ProgressBar/Ring,
  BottomSheet, SlideDrawer, PageSkeleton variants, MathText, SafeImage,
  typed stacked toasts, confirm modal (sheet on mobile), EmptyState w/
  icon+action, PerformanceLineChart, SubjectBarChart tones.
- [x] A5. Motion system (§1.5): easing/duration tokens, fade/fade-up/sheet/
  drawer/toast keyframes, press-subtle, hover lifts, in-view reveal,
  low-end/reduced degradation (`data-motion`), hidden scrollbars decision.
- [x] A6. Shells: PublicHeader/Footer (72px blur, brand tile, mobile menu),
  StudentShell (collapsible grouped sidebar, drawer, bottom quick-nav,
  unread badge, announcement banner slot), AdminShell + RootShell (dark
  grouped sidebars, badges, deep-linkable sub-routes `/admin/*`, `/root/*`),
  exam shell polish. Console accent via `data-console`.
- [x] A7. Landing rebuild to original composition (§3): hero + dashboard
  mock w/ live counts, stats strip, path cards (extend to ICAB/ICMAB/
  admission tracks), dark features band, pricing preview, CTA band;
  branding/content from site config (B1/B22), not hardcoded.
- [x] A8. Public pages: catalog browse → track/level detail → subject
  chapters (counts, lock state, per-chapter launch); terms/privacy (B2);
  contact (B3); maintenance page + global gate (B1/B14); banned screen;
  404 in shell; favicon + OG/Twitter meta + dual theme-color.
- [x] A9. Auth screens: branded split layout, forgot/reset pages wired to
  existing API, terms/privacy links, free-exam CTA; register/login/Google
  parity in bn+en.

### Slice B — Student + exam + results + support

- [x] B-1. Student dashboard (§4) on B4 aggregate: announcement, focus card,
  stats, accuracy chart, subscription, weak subjects, recent attempts;
  post-login landing = dashboard.
- [x] B-2. Wrong-questions page + mastery model (B5); favourites filters +
  practice launch; history search/filter; analytics line chart + weakest
  chapters + trend windows.
- [x] B-3. Exam setup parity: chapter multi-select, presets/ALL, randomize
  + history-filter toggles, eligible-count preview (B6), settings-flag
  gating, launch presets from catalog/chapter/favourites/wrong.
- [x] B-4. Runner parity: MathText everywhere, difficulty/marks/negative/
  source/tags, favourite + report actions in-exam, practice instant reveal,
  palette bottom-sheet on mobile, styled submit confirm, abandon button,
  option images if supported.
- [x] B-5. Results parity: ProgressRing, time/accuracy/avg cards, chapter
  breakdown chart (B7), review filters, option-level review, favourite/
  report from review.
- [x] B-6. Monetization student flow: plans filter + promo pricing,
  dedicated order page (summary, discount, account instructions, sender/
  bank fields, receipt upload via presign, submission history, rejected
  resubmit), dedicated redeem page + nav, subscriptions page.
- [x] B-7. Support: attachment messages + signed download (subject to
  text-chat-only decision — confirm before building voice), unread counts,
  staff inbox realtime + assign/reopen/canned replies UI, guest fallback
  to contact.
- [x] B-8. Profile/security: email-pref toggle, policy acceptance display,
  avatar, student security page (sessions w/ IP/UA, revoke others,
  incidents) on B17; compromised-session interstitial if device model kept.
- [x] B-9. Announcements banner/modal consumption + dismissal (B19);
  notifications polish (grouping, deep links).

### Slice C — Admin / root / security / monetization UI

- [x] C1. Admin shell sections deep-linked + grouped nav + pending badges;
  replace generic CRUD where original had bespoke UI (questions, payments,
  users, vouchers, announcements, emails).
- [x] C2. Overview + root executive dashboard (revenue, method breakdown,
  trend chart, bank by class) on B15.
- [x] C3. Users inspector (stats/subs/orders/notes/grant/sessions) on
  B9/B10; subscriptions admin section on B9.
- [x] C4. Taxonomy + question bank with cascade pickers, preview, image
  upload, search/filters, tags/source; JSON import validation report;
  AI import + import history on B13.
- [x] C5. Payments queue: search/filter, receipt preview, notes,
  duplicate-TrxID flags; plans promo/scope; payment accounts full fields;
  vouchers batch/redemptions/full fields on B11.
- [x] C6. Announcements targeting/display; email center (verify/templates/
  send/logs) on B12; audit search/filter/detail/export.
- [x] C7. Root console: admin management, grouped permission matrix +
  presets, typed platform settings, feature flags, branding/landing CMS,
  seed/reset guarded actions on B15/B22.
- [x] C8. Ops panels: system health, maintenance, cache, backups/restore,
  policies editor on B14/B2.
- [x] C9. Security Center + hijack reports on B16; support inbox upgrade
  (assign/reopen/unread/canned) — see B-7.
- [x] C10. Control-surface sweep (§10): every row manageable in UI or
  explicitly excluded with reason recorded in loop log.

### Slice D — Backend endpoints missing

- [x] D1. B1 site config + B22 typed settings/flags/branding (foundation
  for A7/A8/C7).
- [x] D2. B2 policies + B3 contact + B19 announcements targeting.
- [x] D3. B4 dashboard aggregate + B5 wrong/mastery + B6 setup filters/
  eligible-count + B7 result enrichment.
- [x] D4. B8 order/receipt enrichment + B9 subscriptions admin + B10 user
  inspector/notes + B11 vouchers batch/redemptions.
- [x] D5. B12 email center + B13 AI import/import history.
- [x] D6. B14 ops (health/cache/backups/maintenance) + B15 root analytics/
  admins/presets + B21 list search/filter params everywhere.
- [x] D7. B16 security center + B17 student security + B18 support
  attachments/unread + B20 media management.
- [x] D8. Every new endpoint: permission gate, validation, audit log,
  bn/en errors, feature tests (happy + forbidden + IDOR), OpenAPI/contract
  note for frontend.


## 13. Security re-audit loop checklist

Loop rule: **audit → fix → re-audit → improve**, repeat until a full pass
finds no loopholes. No item closes on code inspection alone — every closure
needs a **proof test** (automated test, scripted probe, or recorded manual
reproduction) named in the loop log (§15), and the re-audit must re-run that
proof plus attempt a variant bypass. Severity order: auth/RBAC/IDOR/exam/
payment first.

### Auth & session
- [x] Registration/login: credential stuffing throttles, generic errors, no
  user enumeration (incl. forgot-password + Google linking), password policy
  + breached-password check decision, timing-safe compare. Proof: throttle +
  enumeration probe tests.
- [x] Session: cookie flags (HttpOnly/Secure/SameSite), fixation on login/
  privilege change, idle+absolute timeout, revoke one/others actually kills
  sessions, banned/suspended enforcement on every request. Proof: session
  lifecycle tests.
- [x] Google OAuth: state/nonce, verified-email requirement, account-linking
  rules, no open redirect on callback. Proof: callback abuse tests.
- [x] Password reset: hashed single-use expiring tokens, no leak in logs/
  responses, session invalidation after reset/change. Proof: token reuse/
  expiry tests.
- [x] CSRF: token on every mutation, SameSite defence-in-depth, no GET
  mutations. Proof: cross-origin POST probe fails.

### RBAC & IDOR
- [x] Every admin/root endpoint permission-gated server-side (UI hiding is
  not a control); root bypass explicit and audited. Proof: per-endpoint
  forbidden tests for student/no-permission admin.
- [x] IDOR: attempts, orders, payments, favourites, notifications, support
  conversations/messages, uploads, subscriptions — owner or permission only,
  404 (not 403) for foreign IDs where existence is sensitive. Proof: IDOR
  matrix test with two users + admin.
- [x] Role escalation: only root grants root/admin/permissions; final-root
  protection; self-demotion rules; permission change revokes sessions.
  Proof: escalation tests.
- [x] Mass assignment: role/status/permissions/price/score fields never
  client-settable. Proof: payload-injection tests.

### Injection / XSS / output
- [x] SQL injection: parameterised everywhere incl. sort/filter/search
  params, `settings/{key}`, import payloads. Proof: injection probe suite.
- [x] XSS: question/announcement/support/profile content rendered escaped;
  MathText renderer must not become an HTML injection sink; uploaded SVG/
  HTML never served inline. Proof: stored-XSS payload tests in each field.
- [x] CSV/formula injection on exports; log injection via user fields.
- [x] SSRF: AI import, image fetch, webhook/relay URLs — allowlist, no
  internal metadata access. Proof: SSRF probes.

### Rate limiting & abuse
- [x] Per-category limits (auth, voucher redeem, support send, uploads,
  exam submit, email send, AI import) panel-configurable (B16), with
  lockout/backoff and alerting. Proof: limit-trip tests.
- [x] Bot controls on register/contact/forgot (Turnstile decision recorded).
- [x] Enumeration/scraping: catalog pagination caps, question bank never
  listable by students, leaderboard privacy. Proof: scrape probes.

### Uploads & files
- [ ] Presign: purpose-scoped, type/size allowlist, per-user quota, expiry;
  verify step checks actual object (size/type/hash) before linking.
- [x] Receipts/support/branding/question images: private R2, signed
  short-lived download, ownership check, `nosniff`, content-disposition;
  no public bucket listing. Proof: foreign-attachment fetch fails.
- [x] Orphan cleanup + malware-scan decision recorded.

### Exam integrity (stealing loopholes)
- [x] Answers/explanations never in pre-submit payloads (practice reveal is
  the only exception, server-decided per question after answering).
  Proof: payload inspection test.
- [x] Server deadline enforced on autosave/submit; late submit grading
  policy explicit; idempotent submit; single active attempt policy.
- [x] Question selection server-side, randomisation not client-controlled;
  retry-incorrect cannot farm answers; attempt limits on scheduled exams.
- [x] Autosave cannot overwrite graded attempt; flagged/answers validation
  (option belongs to question). Proof: tamper tests.

### Payment & voucher
- [x] Price authority server-side (plan price/promo at order time snapshotted);
  client amount never trusted; discount math rounding defined.
- [x] Duplicate TrxID rejection across orders; payment approve idempotent,
  activates exactly one subscription extension; reject requires reason.
- [x] Voucher: atomic redemption (no race double-spend), per-user/global
  caps, expiry, allowed-email, constant-shape errors (no code oracle).
  Proof: concurrent redeem test.
- [x] Order/payment state machine: no illegal transitions via API replay.

### Headers, secrets, dependencies, infra
- [x] Security headers: CSP (no unsafe-inline/eval or documented exceptions),
  HSTS, X-Content-Type-Options, frame-ancestors, Referrer-Policy,
  Permissions-Policy. Proof: header scan in CI/smoke.
- [x] Secrets: none in repo/bundle/logs; `.env` handling on cPanel; rotation
  runbook; relay/chat tokens short-lived, audience-scoped, single-conversation.
- [x] Dependencies: `composer audit` + `npm audit` clean or risk-accepted in
  loop log; lockfiles committed; update cadence.
- [x] Errors: no stack traces/SQL/paths to clients; correlation IDs; audit
  log tamper-resistance (append-only, no admin delete).
- [x] Backups encrypted/off-DB; restore drill proof; maintenance/root bypass
  cannot be abused by students.

## 14. Code-quality loop checklist

Same loop rule as §13; proof = CI job, test, or measured budget in loop log.

- [ ] Lint/typecheck: frontend `tsc` strict + ESLint, backend Pint/PHPStan
  (or documented level), zero warnings policy or recorded exceptions.
- [x] Tests: backend feature/unit, frontend unit/component, contract tests
  frontend↔API, smoke script; coverage on scoring/auth/permissions/payment/
  voucher paths mandatory before merge.
- [x] Dead code: unused exports/routes/flags/settings removed each pass
  (original had dead landing/avatar path — do not repeat); no commented-out
  blocks; demo attempt/result behind flag or removed for production.
- [x] Error states: every fetch has loading/empty/error/offline/retry;
  form validation bn+en; API error shape consistent; toast/confirm patterns
  uniform; no native `alert/confirm` in final UI.
- [x] Loading/empty/offline: skeletons match shell variants; empty states
  have next action; offline banner + queued autosave/support send resync.
- [x] Accessibility: keyboard paths (exam, palette, drawers, modals focus
  trap + return), aria labels bn/en, contrast ≥4.5:1 both themes, 44px
  targets, reduced-motion, screen-reader announcements for timer/toasts.
  Proof: axe/manual checklist per slice.
- [ ] Performance: low-end Android + slow network budget — route splitting,
  image sizing/lazy, font subsetting/display swap, no layout shift on
  landing/dashboard, API pagination everywhere, N+1 query checks.
  Proof: bundle report + Lighthouse/WebPageTest numbers in loop log.
- [x] Bundle: size budget per route chunk; lucide tree-shaken; no moment/
  lodash-full; dist not committed stale.
- [x] i18n completeness: hardcoded-string scan passes; every new key bn+en;
  numbers/dates/money locale-formatted; content bn/en completeness report.
- [x] Maintainability: section components split by domain (no new 4,000-line
  files), shared table/form/picker primitives, typed API client, ADRs for
  device-security/AI-import/support-attachment decisions.
- [x] Docs: deploy runbook, admin/root operator guide, env var inventory,
  backup/restore + incident runbooks kept current each loop.

## 15. Loop log (fill during work)

One row per audit finding. Status flow: `open → fixed → re-audited → closed`
(or `risk-accepted` with reason + approver). A finding is not closed until
the proof test passes on re-audit and a variant bypass was attempted.

| ID | Date | Loop # | Area (slice/§) | Finding | Severity | Fix (commit/PR) | Proof test (name/command) | Re-audit result | Status |
|---|---|---|---|---|---|---|---|---|---|
| L-OPS-1 | 2026-12-27 | 1 | ops §13/§14 | Repo .htaccess != live; git pull could break SPA/API routing | high | production .htaccess (DirectoryIndex/api/SPA fallback/immutable assets/no-cache index/HSTS/CSP) + dist gitignore | grep DirectoryIndex; deploy verify curls in DEPLOY_CPANEL.md | pending live deploy | fixed |
| L-OPS-2 | 2026-12-27 | 1 | ops §13/§14 | CI: no cloudflare/smoke/MySQL/secret-scan, actions unpinned, no cloudflare lockfile | high | ci.yml rewritten (SHA pins, 6 jobs, PHP 8.4/8.5, MySQL 8, grep secret scan) + cloudflare/package-lock.json | cloudflare npm test 25/25; secret scan clean locally; YAML valid | cloudflare typecheck FAILS (4 errors in src, cloudflare slice); MySQL/smoke CI jobs unproven until first CI run | fixed |
| L-OPS-3 | 2026-12-27 | 1 | ops §14 docs | DEPLOY_CPANEL.md stale/fictional; README 14 lines; no CHANGELOG/tags process | high | DEPLOY rewritten (env table, update/rollback, staging->prod, domain move, backup encryption+restore, monitoring, rotation); README expanded; CHANGELOG.md added | doc review vs .env.example/routes/console.php/BackupService | pending staging deploy drill | fixed |
| L-OPS-4 | 2026-12-27 | 1 | ops | backend/AGENTS.md+CLAUDE.md Laravel Boost scaffold misleading agents | medium | deleted both files | git status D | — | fixed |
| L-OPS-5 | 2026-12-27 | 1 | ops §14 tests | smoke.sh missing upgrade endpoints/authz/header proofs | medium | added public/settings, content-blocks, sessions, admin permissions/ops-cache/backups/analytics/email-templates/maintenance, 401/403, nosniff/X-Frame checks | bash scripts/smoke.sh => SMOKE OK | unauth /auth/me without Accept: application/json returns 500 (backend slice to fix) | fixed |
| L-GAP-1 | 2026-12-27 | 1 | §0–§12 gap/design | Rebuild thin vs original: no dashboard/root/security/email/AI-import/ops surfaces, no icons/fonts/tokens | high | this doc (f57d0a6): gap tables, control matrix §10, slices A–D, loop checklists §13–§14 | doc review vs original + audit-notes/01 | slices A–D built + verified (below) | closed |
| L-UI-1 | 2026-12-27 | 1 | slice A design | Generic card/table UI, unicode glyphs, no fonts/tokens/shells | high | 98daff1 design system, shells (student/admin/root accents), landing, catalog drill-down | frontend tests/typecheck/build; hardcoded-string scan | verify2 PASS | closed |
| L-UI-2 | 2026-12-27 | 1 | slices B+C student/admin | Missing dashboard, wrong-questions, order/redeem/subscriptions pages, root + security consoles | high | cc5da2d student dashboard/exam/results/support + admin/root/security consoles (30 sections) | frontend suites; verify2 route cross-check (208 FE calls vs 268 API routes) | verify2: PASS with small gaps, since fixed | closed |
| L-BE-1 | 2026-12-27 | 1 | slice D backend | Missing control plane: settings/flags/branding, policies, email center, AI import, ops, root analytics | high | 3a52694 control plane + SaaS ops (B1–B22) | SliceDControlPlaneTest + Completion*Test | verify2: all 30 permissions have UI+API | closed |
| L-SEC-S | 2026-12-27 | 1 | §13 security S-01..S-57 | Free-plan repeat, session revocation, permission self-grant, enumeration, harvesting, TxID reuse, upload IDOR, final-root | critical | 3a52694 S-01..S-21+ hardening; cda1201 chat token subprotocol+single-use, API 401 JSON, timezone env | SecurityHardeningTest, QaP0Test (25 tests/889 assertions at verify2) | security-verify2: NOT closed — 17 fixed, 40 partial, variant bypasses V-1..V-8 | fixed |
| L-PERF-1 | 2026-12-27 | 1 | §14 perf/a11y | Eager i18n/shells, webfont loading, contrast, thin component tests | medium | 1904bfc lazy i18n/shells, self-hosted fonts, contrast fixes, component tests | frontend test/typecheck/build; lazy.test.ts | verify2 suites green; Lighthouse numbers not recorded (§14 perf item open) | fixed |
| L-OPS-6 | 2026-12-27 | 1 | ops §13/§14 | CI/deploy gaps (see L-OPS-1..5) | high | f71a21f CI hardening, deploy runbook, .htaccess, CHANGELOG | smoke.sh SMOKE OK; CI jobs defined | first live CI run + staging drill still external | fixed |
| L-SEC-V | 2026-12-27 | 2 | §13 security V-1..V-8 | Variant bypasses: free plan + voucher skips ledger, promo_price=0 free plan, scheduled shuffle, reservation expiry, upload sniff/ETag, permission strip, attachment claims, self-dealing; register oracle | critical | c6c4193 V-1..V-8 + verification-first register; backend/SECURITY_LOOP2.md | SecurityLoop2Test; verify3 probes | verify3: V closed in probed shapes; new W-1/W-2 self-dealing variants | fixed |
| L-SEC-W | 2026-12-27 | 3 | §13 security W-1..W-5 | Voucher-editor self-dealing, epsilon-price plans, cumulative horizon stacking, upload copy swap, force-logout DoS; sender-mismatch UI | critical | 606ad32 W-1..W-5 + sender mismatch UI; backend/SECURITY_LOOP3.md | SecurityLoop3Test; verify4 probes | verify4: W closed; remaining X-1 (minting bounds) + X-2 (root sessions) | fixed |
| L-SEC-X | 2026-12-27 | 4 | §13 security X-1/X-2 | Voucher create/batch: no step-up, thin audit, access/fixed = uncapped 100%; root sessions revocable by manage_security | high | bdfdc9a minting bounds (caps 1–1000/1–10, batch ≤50, step-up, full-economics audit), root session protection; backend/SECURITY_LOOP4.md | SecurityLoop4Test | verify5: X closed; remaining Y-1/Y-2 laundering/epsilon | fixed |
| L-SEC-Y | 2026-12-27 | 5 | §13 security Y-1/Y-2 | Voucher laundering via edit/reactivate one field at a time; epsilon totals (<10 BDT / <1%) repeatable, 99.01–100% gap | high | 3d71c63 merged-voucher mint bounds + sticky provenance (migration 2026_12_28_000006), epsilon orders claim zero-total ledger, non-root percent cap 99; backend/SECURITY_LOOP5.md | SecurityLoop5Test | verify6: CLOSED (below) | closed |
| L-VERIFY-6 | 2026-12-27 | 6 | §13/§15 final re-audit | Fresh-pass variant probes beyond loop-5 proofs (tighten+reactivate, deactivate+widen disguise, X/W/V spot shapes) | — | no code change needed; frontend UX follow-up done in L-POLISH-1 | /tmp Verify6ProbeTest 4 tests/100 assertions + full suites green | **CLOSED (code)** — no new loophole; remaining items external-only | closed |
| L-POLISH-1 | 2026-12-27 | 6 | frontend UX (verify6 §4) | Non-root percent input uncapped in voucher form; zero_total_already_claimed checkout error fell back to generic validation text | low | uncommitted on 3d71c63: conditional max=99 (percent only, root 100) + validateVoucherMint cap + bn/en hint/error; api CODE_KEYS + slice-student bn/en | voucher-mint.test.ts percent-cap cases; frontend test/typecheck/build | pending commit | fixed |

Loop exit criteria (all must hold):
- [x] Full §13 pass with no open critical/high findings; proofs re-run green.
- [ ] Full §14 pass: lint/typecheck/tests/a11y/perf budgets green in CI.
- [x] §10 control surface: every row manageable in UI or risk-accepted above.
- [x] §12 slices A–D checklists complete; parity spot-check vs original
  screens (landing, dashboard, runner, admin, root) recorded.
- [x] Final re-audit by a fresh pass (not the fixer) with variant-bypass
  attempts logged; only then declare industry-standard/no-compromise bar met.

### Remaining — external-only / honestly open (2026-12-27, verify6 §5)

Code loops are closed; these need the live host, secrets, or a decision —
not more code in this repo:

- Production env/secrets: `APP_KEY`, DB, mail, Turnstile keys, Google OAuth,
  R2 keys + bucket CORS, chat relay secrets/`ALLOWED_ORIGINS`,
  `workers_dev` off. Root seeding + granting `manage_results`.
- cPanel deploy + cron (queue bursts, `ph:prune` for epsilon-claim/voucher
  release on expiry); loop-5 migration `2026_12_28_000006` on production
  with provenance backfill; sitemap/SPA precedence on the real host;
  first live CI run (MySQL 8/smoke jobs) + staging deploy/restore drill.
- Live R2 presign/copy + relay WebSocket end-to-end (no live keys in dev);
  MySQL-vs-SQLite behaviour beyond CI.
- Existing unverified users must verify/resend (verification-first register).
- Deploy keys, Firestore migration decision, production domain move.
- Accepted residuals (documented in `backend/SECURITY_LOOP*.md`, not
  loopholes): S-11 slow question harvest, S-14 sender-number soft-binding,
  trusted-within-bounds `manage_vouchers`/`manage_plans`, exactly-10-BDT/1%
  boundary repeats.
- Open §13/§14 items: malware-scan decision for uploads (sniff/allowlist/
  private R2 done); ESLint + PHPStan not yet wired (tsc strict + Pint are);
  Lighthouse/low-end perf numbers not recorded (lazy i18n/shells,
  self-hosted fonts done). Batches/institutions deferred (§16).


## 16. Decisions recorded 2026-12-27 (integration fix loop 2)

### Batches / institutions (multi-tenant orgs) — DEFERRED, do not half-build

Decision: **deferred**. The platform stays single-tenant (one operator,
tracks/levels/subjects/chapters, plans/subscriptions per user) until a real
institution customer needs cohort isolation. Building a partial org layer now
would touch every authorization query (catalog entitlement, orders,
leaderboards, support, admin RBAC) and risk cross-tenant leaks for zero
current users.

When it is built, the schema note to start from:

- `organizations(id, name_bn, name_en, slug, status, created_at, updated_at)`
  and `batches(id, organization_id FK, name_bn, name_en, level_id FK nullable,
  starts_at, ends_at, status)`; `batch_members(batch_id, user_id, role
  [student|teacher|org_admin], unique(batch_id,user_id))`.
- Scope columns (nullable = platform-wide, preserving current behaviour):
  `exams.organization_id/batch_id`, `announcements.organization_id/batch_id`,
  `subscriptions.organization_id` (org-paid seats), `support_conversations.organization_id`.
- Authorization: every student query gains an org/batch scope check next to
  the existing entitlement check; admin RBAC gains org-scoped grants
  (`admin_permission_grants.organization_id nullable`); root stays global.
- Migration path: backfill NULL = platform, ship read-scoping first behind a
  feature flag, then org admin UI. Requires its own audit loop (tenant
  isolation tests: cross-org IDOR on every scoped endpoint).

### Backup restore — CLI-only by design

No web restore endpoint/button: a restore overwrites the whole database, so
it stays an SSH + runbook operation (`docs/DEPLOY_CPANEL.md` § Backups:
encryption + restore runbook). The admin Backups section states this in UI
copy (bn/en) instead of offering an unsafe action.

### Sitemap precedence

The static `frontend/public/sitemap.xml` (relative URLs) was removed; the
only sitemap is Laravel's dynamic `/sitemap.xml` (absolute URLs, catalog
tracks/levels), which `backend/public/.htaccess` routes to the front
controller before the static-file check. Deploy rsync still excludes
`sitemap.xml`/`robots.txt` as belt-and-braces.
