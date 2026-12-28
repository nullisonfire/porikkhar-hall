# Porikkhar Hall — Design System (2026 foundation)

Restraint + precision, not decoration. One accent, neutral grays, hairline
borders, precise type, motion you barely notice. Benchmark *principles*
(Linear/Stripe/Vercel/Raycast) — no copied assets or layouts.

Source of truth: `frontend/src/styles.css` (tokens at top), primitives in
`frontend/src/components/ui.tsx`, shells in `shells.tsx` / `app-shell.tsx`.

## Principles

1. **One accent.** Indigo for student, admin and root alike. Root is marked by
   a small amber dot (`.root-dot`) only — never a separate theme.
2. **Neutrals do 95% of the work.** Warm-neutral ramp (not blue-gray slate).
3. **No template set-pieces.** No gradient fills/text/bands, no glass, no blur
   blobs, no stock photos in marketing. One exception: a faint radial accent
   wash behind the hero (`.hero` background).
4. **Hairlines, not shadows.** Cards = 1px border, no shadow at rest.
   Shadows only for popovers/modals/toasts and the hero product panel.
5. **Weights 400/500/600 only.** 600 = headings/emphasis, 500 = buttons/nav/
   labels, 400 = body. Never 700/800 (grep gate).
6. **Real data or nothing.** No fake stats, user counts or testimonials.
   Illustrative UI (hero product panel) uses a generic example question.
7. **Bangla-first.** Every string via `t()` bn+en; Bangla never gets
   letter-spacing or uppercase transforms.

## Tokens

### Color — light

| Token | Value | Use |
|---|---|---|
| `--bg` | `#fafafa` | page canvas |
| `--surface` | `#ffffff` | cards, header, sidebar (dark) |
| `--surface-2` | `#f4f4f5` | sidebar (light), hover, segmented track |
| `--surface-3` | `#ececee` | active nav, disabled, progress track |
| `--border` | `#e4e4e7` | hairlines everywhere |
| `--border-strong` | `#d4d4d8` | secondary-button / hover borders |
| `--border-input` | `#8b8b96` | input borders (≥3:1) |
| `--text` | `#18181b` | primary text |
| `--text-2` | `#52525b` | secondary text |
| `--text-3` | `#6b6b74` | muted/meta text |
| `--accent` | `#4f46e5` | primary buttons, active indicators |
| `--accent-hover` | `#4338ca` | hover |
| `--accent-soft` | `#eef0fe` | soft fills, selected option, badges |
| `--accent-text` | `#4338ca` | accent-colored text/links |
| `--on-accent` | `#ffffff` | text on accent |
| `--success` / `--success-bg` | `#177245` / `#e6f4ec` | semantic |
| `--warning` / `--warning-bg` | `#92580a` / `#faf0dc` | semantic |
| `--danger` / `--danger-bg` | `#c62f3b` / `#fdecec` | semantic |
| `--info` | = `--accent-text` | info is the accent |
| `--root-dot` | `#b45309` | root marker dot only |

### Color — dark (`html[data-theme="dark"]`, intentionally designed)

| Token | Value |
|---|---|
| `--bg` / `--surface` / `--bg-elevated` | `#0a0a0b` / `#131316` / `#1a1a1e` |
| `--surface-2` / `--surface-3` | `#1a1a1e` / `#232329` |
| `--border` / `--border-strong` / `--border-input` | `#26262c` / `#3a3a42` / `#666670` |
| `--text` / `--text-2` / `--text-3` | `#f4f4f5` / `#b8b8c0` / `#8b8b96` |
| `--accent` / `--accent-hover` | `#7c74f0` / `#8f88f5` |
| `--accent-soft` / `--accent-text` / `--on-accent` | `rgb(124 116 240/.14)` / `#a5a0f5` / `#14102e` |
| `--success` / `--warning` / `--danger` | `#4ade80` / `#e3b341` / `#f27d72` (bgs `#12291c`/`#2c2210`/`#331714`) |

Elevation in dark = surface lightness steps + border; shadows ≈ none.
Legacy aliases (`--bg-canvas`, `--muted`, `--brand-*`, `--teal-*`, `--grad-*`,
`--accent-student/admin/root*`) still resolve — to the neutral system — so
unmigrated pages inherit it. Do not use them in new code.

### Contrast (WCAG 2.1, computed)

All body-text pairs ≥ 4.5:1 (AA); input borders / large UI ≥ 3:1.

| Pair | Ratio |
|---|---|
| Light `--text` on `--bg` | 16.97 |
| Light `--text-2` on `--surface` / `--bg` | 7.73 / 7.41 |
| Light `--text-3` on `--bg` / `--surface-2` | 5.05 / 4.80 |
| White on `--accent` / `--accent-hover` | 6.29 / 7.90 |
| `--accent-text` on `--accent-soft` | 6.97 |
| `--success` on `--success-bg`; white on `--success-solid` | 5.25; 5.95 |
| `--warning` on `--warning-bg` | 5.12 |
| `--danger` on `--danger-bg`; white on `--danger-solid` | 4.75; 5.43 |
| `--border-input` on `--bg` | 3.23 |
| Dark `--text` on `--bg` / `--surface` | 18.00 / 16.87 |
| Dark `--text-2` / `--text-3` on `--surface` | 9.41 / 5.50 |
| Dark `--accent` on `--surface`; `--on-accent` on `--accent` | 4.96; 4.91 |
| Dark `--accent-text` on accent-soft blend | 6.67 |
| Dark `--success`/`--warning`/`--danger` on their bgs | 8.86 / 8.03 / 6.24 |
| Dark `--border-input` on `--surface` | 3.27 |

### Typography

- Latin/UI: **Inter** variable (self-hosted latin subset, 400–600).
- Bengali: **Hind Siliguri** 400/500/600 (bengali + latin subsets).
  `unicode-range` keeps Bangla glyphs in Hind automatically.
- Mono: `ui-monospace` stack only (codes/IDs) — no webfont.
- Numbers: `font-variant-numeric: tabular-nums` (`.num`, timers, stats).

| Role | Size | Weight | Line-height | Tracking |
|---|---|---|---|---|
| Display (hero) | clamp 40–56px (bn 36–48) | 600 | 1.08 (bn 1.3) | −0.03em (bn 0) |
| H1 | 36px (page-head 24px) | 600 | 1.15 (bn 1.35) | −0.02em |
| H2 | 28px | 600 | 1.2 | −0.015em |
| H3 | 20px | 600 | 1.3 | −0.01em |
| Card title | 15px | 600 | 1.4 | 0 |
| Body (app) | 15px (bn 16px) | 400 | 1.6 (bn 1.75) | 0 |
| Marketing body | 17–18px | 400 | 1.65 | 0 |
| Small | 13.5px | 400/500 | 1.55 | 0 |
| Meta/caption | 12.5px | 500 | 1.5 | 0 |
| Button / nav | 14px | 500 | 1.35 | 0 |
| Label | 13px | 500 | 1.4 | 0 |
| Table | 13.5px, th 12px 500 normal-case | | row 44px | 0 |
| Eyebrow | 12.5px accent-text, sentence case | 600 | | .04em (bn 0) |

### Spacing / radius / shadow / motion

- Spacing 4pt: `--s1..--s24` = 4/8/12/16/20/24/32/40/48/64/96.
  Marketing container 1120px, section 96px (64 mobile); app content 1200px,
  padding 32 (16 mobile); grid gap 16 app / 24 marketing.
- Radius: `--radius-sm` 6 (badges, nav, keys), `--radius` 8 (buttons,
  inputs, cards), `--radius-lg` 12 (modals, hero panel), `--radius-xl` 16
  (marketing panels). Pills only: status dot badges, avatar, switch, progress.
- Shadows: `--shadow-sm` 0 1px 2px /.04; `--shadow` + 0 4px 16px /.06;
  `--shadow-lg` + 0 16px 40px /.12 (modals/popovers only).
- Motion: 120/160/200ms, `--ease-standard` / `--ease-out-expo`.
  Page enter = opacity only. Reveal = translateY 8px/320ms once.
  Hover = color/border 120ms; press scale .99. No animation in the exam
  runner except progress. `prefers-reduced-motion` and
  `html[data-motion="reduced"]` (saveData/low-end, set in App) disable
  animation, transitions and backdrop blur.
- Focus: `:focus-visible` 2px accent outline, offset 2; inputs get accent
  border + 3px `--accent-ring`. Targets: primary actions ≥44px (buttons
  40px desktop → 44px ≤640px, large 48px, drawer links 48px, bottom nav 56px).

## Components (`components/ui.tsx`)

Existing exports/signatures are stable. Inventory:

- `Button` — variants primary/secondary/ghost/danger (legacy
  admin/root/brand/success render as primary), sizes sm/md/lg, `icon`,
  `iconEnd`, `loading` (spinner + label stays, `aria-busy`).
- `Input`, `Select` (custom chevron), `Textarea`, `SearchInput`, `Checkbox`,
  `Field` (label + aria-invalid/describedby wiring), `Switch` (40×24 track,
  44px hit area), `SegmentedControl` (view toggles), `Tabs` (underline,
  roving tabindex, arrow keys; pair with `TabPanel` via shared `idPrefix`
  so `aria-controls` resolves to a labelled `role="tabpanel"`).
- `Badge` (22px, radius 6, soft semantic), `StatusBadge`, `StatusIndicator`,
  `Avatar` (neutral initials), `PageHeader`, `StatCard` (label-above,
  28px tabular value, no icon tile).
- `ProgressBar` (4px), charts in `charts.tsx`: `ProgressRing` (8px stroke),
  `LineChart` (2px accent, 10% area), `BarChart` (6px bars, semantic tones),
  `Sparkline`.
- `Modal` / `BottomSheet` / `SlideDrawer` (focus trap, Esc, scroll lock,
  backdrop blur 4), `ConfirmDialog`, `DropdownMenu` (menu roles, Esc,
  outside-click), `Tooltip` (hover+focus), `Toast`/`useToast`,
  `ToastStack`/`useToasts` (elevated surface, semantic icon, no color bar).
- `Skeleton` (lines/cards/table), `EmptyState`, `ErrorState`, `ListState`,
  `Pagination`, `DataTable` (quiet dense table), `Reveal`, `MathText`,
  `SafeImage`, `useFetch`, `ErrorBoundary`/`BoundaryFallback`.

## Shells

- **Public header** 60px, bg/82 blur 12, hairline appears on scroll
  (`.header.scrolled`). Nav: হোম / কোর্সসমূহ / পরীক্ষা দিন / নির্ধারিত
  পরীক্ষা / প্ল্যান / সাহায্য, 14px 500 text-2, active = text + 2px accent
  underline. Language + theme switchers, লগইন ghost + primary CTA.
  Collapses ≤860px to a 300px drawer (48px links).
- **Footer**: brand + blurb + language/theme, Product / Courses / Support /
  Legal columns (real routes only), hairline top, 13.5px.
- **Student/admin/root**: one neutral shell. Sidebar 240px (collapsed 64),
  surface-2 light / surface dark — admin is *not* navy in light mode.
  Group titles 11.5px 600 text-3; links 36px, 14px 500, radius 6, active =
  surface-3 bg + 600 + accent icon (never solid fill). Topbar 56px.
  Bottom nav ≤1023px, 11px labels, safe-area padding.
- **Admin double-navigation fix (shell side done):** `ADMIN_NAV`/`ROOT_NAV`
  in `app-shell.tsx` now list *all* console sections grouped, mirroring
  `AdminPages` SECTIONS ids/labels, permission-filtered via `can()` +
  `rootOnly` (hidden sections are never revealed). The admin slice should
  now delete the in-page 30-tab wall so the sidebar is the one nav model.

## Homepage

Editorial hero (headline, sub, ফ্রি পরীক্ষা শুরু করুন + কোর্স দেখুন, trust
line, quiet real-catalog proof counts) → interactive product panel (exam
question card with selectable options, palette, timer, result — illustrative
generic question, no invented numbers) → 6 benefits as editorial list
(small line icons, hairline tops) → real catalog tracks → 3-step
how-it-works (01/02/03 mono) → real plans → FAQ (hairline rows) → CTA on
accent-soft panel. CMS hero override (`/site`) still wins when present.

## Class guide for other slices

All pre-existing class names still work and are restyled (`.card`, `.btn`,
`.badge`, `.field`, `.input`, `.table`, `.option`, `.palette`, `.side-link`,
`.track-card`, `.price-card`, `.faq`, …). Legacy gradient classes
(`.grad-*`, `.glass`, `.features-band`, `.hero-mock` photo parts) render
neutral now — stop using them.

New classes to prefer:

- Layout: `.u-row`, `.u-row-between`, `.u-stack-2/3/4/6`, `.u-mt-2/3/4/6/8`,
  `.u-mb-4/6`, `.u-full`, `.u-grow`, `.u-center`, `.u-scroll-x`, `.u-rel`,
  `.u-ms-auto`, `.u-pt-0`, `.u-mt-0`, `.u-justify-center`,
  `.u-basis-0/auto/full/1-2/1-3/2-3`, `.u-shrink-0`, `.u-min-w-0`,
  `.u-break-anywhere`, `.u-object-cover/contain`, `.u-aspect-16-10`,
  `.u-h-auto`, `.u-max-w-full`
- Text: `.u-text-2`, `.u-text-3`, `.u-small`, `.u-meta`, `.num`, `.mono`;
  `strong`/`b` reset to weight 600
- Panels: `.ds-panel`, `.ds-panel-danger`, `.ds-panel-warning`,
  `.ds-panel-head`, `.ds-panel-title`, `.ds-section-title` (20px section
  heading inside app pages),
  `.ds-stat-panel` (+`.cols-3`; divided stats — use instead of 4 stat cards),
  `.ds-stat-label/-value/-hint`, `.ds-list`, `.ds-list-row`, `.ds-divider`,
  `.ds-toolbar` (search 280 + actions), `.ds-empty`
- Controls: `.ds-tabs`/`.ds-tab`, `.ds-menu`/`.ds-menu-item`/`-sep`,
  `.ds-tooltip`, `.ds-search`, `.ds-check`, `.ds-kbd`, `.ds-num` (right-align
  numeric table cells)

## Do / Don't

- Do: tokens for every color (no raw hex outside `:root`/dark token blocks —
  grep gate), 4pt spacing, hairline dividers, divided panels for stats,
  editorial lists for features, tabular numerals for money/scores.
- Do: keep exam/payment/auth handlers untouched when restyling (see QA
  audit §7); keep `aria-checked` options, palette labels, focus traps.
- Don't: add hues, gradients, glass, stock photos, icon-tile rainbows,
  weight 700/800, radius >16, card-everything, inline layout styles
  (use `.u-*`; dynamic values like transforms/widths are fine).
- Don't: fake stats/testimonials/user counts; don't reveal
  permission-hidden admin sections in nav.

## Gates

```bash
cd frontend && npm test && npm run build   # tests + bundle
grep -rnE 'font-weight:\s*(700|800)' src/styles.css        # expect none
grep -nE '#[0-9a-fA-F]{3,8}' src/styles.css | grep -vE ':\s*--'  # print block only
grep -rc 'style={{' src/pages/PublicPages.tsx src/components/shells.tsx \
  src/components/app-shell.tsx src/components/ui.tsx       # dynamic only, <40 total
```

Initial bundle budget: JS gzip ≤110kB (index + vendor + runtime);
JS+CSS also tracked in the delivery report.
