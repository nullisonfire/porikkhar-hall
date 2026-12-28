# Responsive QA — 2026-12-28

Method: 4 parallel static/computed audits (core shells, public/auth/student,
exam/results/support, admin/root) + responsive critique, CSS box-model width
computation per breakpoint, regression tests
(`frontend/src/components/responsive.test.ts`). Headless screenshot QC was not
available in the build environment; final visual verdict is on-device
(360px Android + iOS Safari recommended), bn+en, light+dark.

Breakpoint system: 480 / 640 / 768 / 1024 / 1280 (+1240 header collapse,
1600 large-width caps) + `pointer:coarse` + `max-height:500px` landscape +
container queries on panels. `--bottom-nav-h` token drives nav height,
content padding, toasts and sticky composers.

## Per-breakpoint verdict (after fixes)

| Width | Public | Student | Exam | Admin/root |
|---|---|---|---|---|
| 360 | 1-col, drawer nav, hero CTAs full-width, footer 1-col | bottom-nav 4+More, content clear of nav, tables = labelled cards | compact 2-row sticky top, sticky Prev/Flag/Next, palette bottom sheet w/ sticky submit | drawer full labels, tables = labelled cards (actions visible), modals = sheets |
| 390 | same, more breathing room | same | same | same |
| 768 | header CTA visible, grids 2-col (cols-3 → 2) | bottom-nav, cols-2-wide still 1-col, stat panel 2×2 | palette sheet, sticky actions | bottom-nav queue items + badges, toolbar fields flex |
| 1024 | nav collapses ≤1240 (no overflow), hero 2-col | sidebar returns, wide pairs stay 1-col until 1100 (no 720px squeeze) | centred 760, inline palette | sidebar, tables scroll w/ focusable region, card CSS off |
| 1280 | full nav fits incl. admin/root | cols-3 = 3, wide pairs = 2 | 820 cap | dense tables, sticky modal head |
| 1440 | caps 1120 | caps 1200 | 820 | caps 1200 |
| 1920 | caps 1240 (≥1600) | caps 1440 (≥1600) | 820 | caps 1440, tables fit better |
| Landscape ≤500h | compact hero/sections | bottom-nav labels hidden, 50px nav | compact chrome, sheet max-height | dialogs scroll, never clip |
| 200% zoom | maps into 640–960 band: drawer nav, 1–2 col grids, wrapping buttons | same | same | card tables/sheets at effective ≤640 |

## P0s fixed

1. Student bottom-nav 6-in-5 two rows occluding content → 4+More, token padding.
2. Public header overflow 861–1080 + admin/root every width → 1360 rail,
   collapse ≤1240, admin/root links drawer-only ≤1240, CTA visible ≥641.
3. Nested grid collapse 640–1024 → minmax(0,1fr), cols-3 2→3 steps,
   cols-2-wide, stat-grid, container queries.
4. Support composer 41–105px + buried thread → thread first ≤1099,
   320px+1fr ≥1100, sticky composer above bottom-nav, icon-only send ≤480,
   `interactive-widget=resizes-content`.
5. Admin table actions screens away → ≤640 labelled card list (data-label
   on every td), focusable scroll region ≥641, tighter cells ≤768.
6. Confirm dialog clipping landscape/zoom → max-height + scroll + sheet ≤640.
7. Row overflow (order/chapter/scheduled) → wrap rows, row-main flex-basis,
   overflow-wrap anywhere sweep, buttons wrap.
8. Collapsed sidebar clipping logout + poisoning drawer → rail-only collapse,
   drawer always full, logout stacked/centred, badge absolute on rail.

## Polish

Pointer-coarse 44px targets + 16px inputs (no iOS zoom) at every width;
safe-area insets (header/drawer/content/footer/toast/dialog); fluid type
(clamp h1–h3, stat values, score) and padding; sidebar internal nav scroll;
charts reflow (fixed-height line chart, ring ≤40vw, bar container query);
images aspect-ratio/max-height; print forces light theme; scrollbars,
selection, focus rings; exam font-size small step fixed; admin bottom-nav
queue-first with pending badges; qbank icon distinct from classes.

## Gates

- Frontend: 59/59 tests (6 new responsive regression tests), typecheck clean.
- Build clean; initial JS 98.0 kB gzip (index 29.9 + vendor 68.0), CSS 15.2 kB.
- Backend untouched (0-line diff).
- Remaining honest gaps: no screenshot QC in this environment; admin toolbar
  still wraps (fields flex, no overflow) rather than collapsing into a
  Filters sheet; tablet 768–1023 keeps bottom-nav instead of a 64px rail;
  menu flip/clamp is CSS-capped, not portal-positioned.
