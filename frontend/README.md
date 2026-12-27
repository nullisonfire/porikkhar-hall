# Porikkhar Hall — Frontend

React + TypeScript + Vite SPA. Bangla-first, mobile-first, built for low-end
phones and slow networks. Implements the frontend slice of `docs/AUDIT.md`
§11 (target architecture) and §8 (UI findings).

## Run

```bash
cd frontend
npm install
npm run dev        # http://localhost:5173, /api proxied to 127.0.0.1:8000 (Laravel)
npm test           # vitest unit tests
npm run typecheck  # tsc strict
npm run build      # dist/ — static, serve behind Cloudflare, /api same-origin
```

No backend handy? `/exam/demo` and `/results/demo` render a clearly-labelled
demo exam/result with local data only. Everywhere else the UI shows honest
loading/empty/error states — never silent seed-data fallback (audit §7.2).

## Why no Tailwind

Hand-rolled design tokens (`src/styles.css`, CSS variables) instead of a
utility framework: the whole stylesheet is ~8.7 kB raw / 2.7 kB gzip, there
is no build-time class scanning to keep in sync, tokens are the single
source for light/dark + WCAG AA contrast pairs, and pages cannot hard-code
palette classes (the old codebase's rebrand trap, audit §8.1). Runtime deps
are only `react` + `react-dom`.

## What's here

- **i18n** (`src/i18n/messages.ts`): keyed bn/en catalogues, Bangla default,
  English typed as `Record<MessageKey, string>` so missing keys fail
  compilation. Toggle persisted, `document.lang` always set, `Intl` number
  formatting (Bangla digits). No string-matching dictionary, no
  MutationObserver.
- **Design tokens / themes**: light + dark (`prefers-color-scheme` +
  persisted toggle, pre-paint init in `index.html`), 44px+ touch targets,
  visible focus rings, skip link, `prefers-reduced-motion` disables all
  animation. Animations are transform/opacity only: page fade/slide, timer
  urgency pulse, result reveal + score count-up.
- **API client** (`src/lib/api.ts`): `credentials: 'include'`, bootstraps
  `GET /api/csrf-cookie` and sends the raw token as `X-CSRF-TOKEN`
  (one refresh-and-retry on 419), 15s timeout,
  retry-with-backoff for idempotent GETs only, `Idempotency-Key` support,
  typed `ApiError` (code → Bangla/English message key, correlation id,
  field errors). Raw server text is never shown to users.
- **Pages** (route-level code splitting): landing, catalog (tracks/levels),
  login/register (email+password + Google redirect to `/api/auth/google`),
  exam setup, exam screen, results, support chat, admin shell.
- **Exam screen**: question palette with text legend (not colour-alone),
  flag-for-review, keyboard 1–4 / arrows / M, fieldset+legend with radio
  roles, server-deadline countdown corrected by server-clock offset
  (refresh grants no time), aria-live 5-min/1-min warnings, debounced
  autosave with saved/saving/offline status, local draft + resync on
  reconnect, leave guard, focus (distraction-free) mode, large-text toggle,
  idempotent submit. **The attempt payload type has no correct-answer or
  explanation field** — leaking answers pre-submission is a compile error.
- **Support chat**: text only. WebSocket client for the Cloudflare Durable
  Objects relay with automatic `since_id` polling fallback (backoff).
  Messages are always persisted via the API/MySQL first.
- **Admin shell**: modules shown per permission from `GET /api/auth/me`
  (cosmetic gating; server re-checks every endpoint).
- Skeletons, empty states, error boundary, offline banner throughout.

## API contract (aligned with backend, 2026-12-27)

Base `VITE_API_BASE` (default `/api`, same origin in production). Errors:
`{ "error": { "code", "message_en", "message_bn", "request_id", "errors"? } }`
plus `X-Request-Id` header (client also accepts legacy `correlation_id` /
`X-Correlation-Id`). Auth: httpOnly session cookie + CSRF. All shape
translation lives in `src/lib/contract.ts` (unit-tested); ids are integers.

| Endpoint | Used for |
|---|---|
| `GET /api/csrf-cookie` | `{csrf_token}`; send it as `X-CSRF-TOKEN` on mutations |
| `GET /api/auth/me` | `{user: {..., permissions?[]}}` or 401 |
| `POST /api/auth/login` / `register` / `logout` | Register needs `password_confirmation`, password ≥10 |
| `GET /api/auth/google/redirect` | Full-page OAuth redirect |
| `GET /api/catalog/tracks` + `/levels` + `/subjects` | Paginated `{data, meta}` (per_page ≤50); client assembles nesting |
| `GET /api/catalog/plans` / `announcements` | Available; not yet used by UI |
| `POST /api/exams/attempts` | `{mode: practice\|adhoc\|scheduled\|model_test, level_id, subject_id, question_count, duration_minutes, difficulty}` or `{exam_id}` → `201 {attempt}` |
| `GET /api/exams/attempts/{id}` | `{attempt}` + questions (**no answers** pre-grading), `deadline_at`, `server_now`, saved `selected_option_ids`/`flagged` per question; graded ⇒ score + review fields |
| `POST /api/exams/attempts/{id}/autosave` | `{answers: [{question_id, selected_option_ids[], flagged}]}` → `{attempt, saved_at, server_now}` |
| `POST /api/exams/attempts/{id}/submit` | `{idempotency_key}` (+ header); exactly-once grading → `{attempt}` |
| `POST /api/exams/attempts/{id}/retry-incorrect` | New attempt from wrong questions → `201 {attempt}` |
| `GET /api/exams/available` | Active scheduled/model exams, `is_open`, `attempts_remaining` (not yet in UI) |
| `GET /api/exams/{id}/leaderboard` | Best graded attempt per student, display name only; 403 if disabled (not yet in UI) |
| `GET/POST /api/admin/exams`, `GET/PUT/PATCH/DELETE /api/admin/exams/{id}` | Admin exam CRUD, `permission:manage_exams` (not yet in UI) |
| `POST /api/orders`, `GET /api/orders[/{code}]`, `POST /api/orders/{code}/payments`, `POST /api/vouchers/redeem` | Commerce; not yet used by UI |
| `GET /api/support/conversations` | Own conversations `{data, meta}`; UI reuses newest non-closed |
| `POST /api/support/conversations` | `{subject, body?}` → `201 {conversation}` |
| `GET /api/support/conversations/{id}` | `{conversation, messages[]}` (`sender_id`, client maps to user/staff) |
| `GET /api/support/conversations/{id}/messages?since_id=` | Polling fallback → `{data, meta.last_id}` (`after_id` alias accepted) |
| `POST /api/support/conversations/{id}/messages` | `{body}` → `201 {message}` (persist first) |
| `POST /api/support/chat-token` | `{conversation_id}` → `{token, websocket_url\|null, expires_at}`; token is relay-format `v1.…` (cloudflare/src/token.ts); null URL / 501 ⇒ polling-only |

## Bundle (measured 2026-12-27)

Initial: `index.js` 250 kB raw / 78 kB gzip (React + both i18n catalogues),
CSS 8.7 kB / 2.7 kB gzip. Route chunks: exam 7.3 kB, results 3.2 kB,
setup 3.3 kB, support 2.7 kB, auth 2.6 kB, catalog/landing 2.0 kB,
admin 1.2 kB (all raw; ~0.5–2.8 kB gzip each). Guests download none of
the exam/admin code. Next optimisation if needed: lazy-load the `en`
catalogue.

## Completion slice (2026-12-27)

**Bangla + English everywhere.** Every component string — admin, forms,
toasts, tables, statuses, placeholders, aria-labels, empty/loading/error
states — is an i18n key. Catalogues: `src/i18n/messages.ts` (base) +
`src/i18n/extra.ts` (admin/commerce/student/permission keys, ~285 keys);
English is typed `Record<MessageKey, string>` so a missing translation is a
compile error. `src/i18n/hardcoded.test.ts` scans all `.tsx` sources for
hardcoded JSX text / literal placeholder/aria-label/title/alt and fails the
suite (with a negative control proving the scanner catches violations).
Record content (plan/question/announcement names) renders `*_bn`/`*_en`
by locale with cross-language fallback (`src/lib/adapters.ts`).

**New pages** (route-split): admin console (`/admin`: dashboard stats,
taxonomy CRUD, questions CRUD + JSON import, exams CRUD, users
status/role/permissions, plans, orders + payment approve/reject, vouchers
with code-shown-once, announcements, question reports, support inbox
reply/close, settings, audit logs — sections hidden without the matching
permission, root/admin see dashboard), plans + voucher redeem (`/plans`),
my orders/subscriptions + manual payment (`/my-orders`), scheduled exams +
leaderboard (`/scheduled`), history (`/history`), favourites with notes
(`/favourites`), analytics CSS bars (`/analytics`), notifications with
unread badge in nav (`/notifications`), announcements (`/announcements`),
profile/password/sessions (`/profile`). Skeletons, empty and typed-error
states, confirm dialogs and toasts throughout; dark/light and
reduced-motion preserved.

**Contract assumptions** (aligned to backend routes present 2026-12-27;
adapters tolerate `{data,meta}` / `{items}` / bare arrays): notifications
`GET /notifications`, `POST /notifications/{id}/read|read-all`;
subscriptions `GET /subscriptions`; analytics `GET /analytics/summary`
(`total_attempts`, `avg_score_percent`, `by_subject[]`, `recent_scores[]`);
profile `PATCH /profile`; password `POST /auth/password/change`; sessions
`GET/DELETE /auth/sessions[/{id}]`; admin dashboard `GET /admin/dashboard`
(`{stats:{users_total,questions_active,attempts_total,orders_pending,
payments_pending,support_open,revenue_approved}}`); admin CRUD under
`/admin/{tracks,levels,subjects,chapters,questions,exams,users,plans,
orders,payments,vouchers,announcements,question-reports,
support/conversations,settings,audit-logs}`; user permissions
`PUT /admin/users/{id}/permissions`; support close
`POST /admin/support/conversations/{id}/close`; settings update
`PUT /admin/settings/{key}`.

**Honest gaps:** settings create uses the generic POST (backend exposes
PUT-by-key; editing existing keys works, creating may 405 until a POST
alias lands); question-report status edit uses generic PUT (backend has
`POST /admin/question-reports/{id}/resolve` — wire-up pending); analytics
best-score/accuracy cards render 0 if the summary omits those keys;
payment-account selection in the pay form is method-only (accounts list
endpoint exists, not yet rendered); option labels in the question form do
not yet interpolate the option number. Initial bundle grew to ~286 kB raw /
87 kB gzip (both catalogues); admin chunk 22.6/5.8 kB, student chunk
16.6/4.3 kB gzip — guests download neither.
