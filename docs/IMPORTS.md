# Bulk JSON + AI Import

Every importable admin section has an **Import** button with a **Sample JSON**
template (Copy / Download / Use sample), paste-or-upload JSON, **Preview**
(dry-run counts + per-index errors, zero writes) and **Import** (all-or-nothing
transaction; any error aborts with zero writes). Caps: 200 items, 1000 taxonomy
nodes, 2 MB. Each commit writes an import-history entry and audit log.

Endpoints: `POST /api/admin/bulk-import/{kind}` (+`/preview`),
`GET /api/admin/bulk-import/templates[/{kind}]`,
`POST /api/admin/ai-import/{kind}` (proposal only, never auto-commits;
approve via `POST /api/admin/imports/{id}/approve` or confirm in UI).

Kinds: `taxonomy` (nested tracks>levels>subjects>chapters, idempotent upsert
by slug/name within parent), `tracks`, `levels`, `subjects`, `chapters`
(flat, parent by id or `*_slug`), `questions`
(`/admin/questions/import` + `/preview`), `exams` (optional `question_ids`),
`plans`, `payment-accounts`, `vouchers` (codes stored hashed only),
`announcements`, `canned-replies`, `email-templates`, `policies`, `users`
(no passwords in JSON — random password + reset/invite; admin role root-only).

AI import (feature flag `ai_import` + `GEMINI_API_KEY`): paste text/syllabus,
AI proposes JSON in the same format, you preview/edit, then confirm. Disabled
with a clear message when unconfigured; JSON import always works. AI is not
offered for users/vouchers/payment-accounts (sensitive data).

Not importable by design: payments, orders, subscriptions, audit logs
(financial/evidence records must come through their real flows).

Plan/voucher scope: `scope_type: all|track|levels` — `track` needs
`track_slug` or `track_id` (dynamic: future levels of the track included),
`levels` needs `level_slugs[]` or `level_ids[]` (one or many levels, e.g.
SSC General + Science); `all` ignores track/levels. Legacy
`level_id`/`level_slug` still works (single level; null = all). Vouchers
with `plan_id` and no scope fields follow the plan's scope. The plans
template ships one example of each scope type.

Step-up password: payment-accounts and vouchers always; plans with promo and
users with admin items when applicable. Permissions match each section's
manage permission (taxonomy needs all four manage_tracks/levels/subjects/chapters).

Question import cascade: the track/level/subject/chapter picked in the import
UI travel as `defaults:{track_id,level_id,subject_id,chapter_id}` in both
preview and commit. Defaults fill `subject_id`/`chapter_id` only where an item
omits them; an item whose own subject/chapter does not belong to the selected
track/level is rejected with a per-index error (never silently re-homed).
`subject_slug`/`chapter_slug` resolve within the selected ancestry. Question
rows derive `track_id`/`level_id` (+ bn/en names) from subject ancestry, so
the editor and bank filters always show the real track/level. Statuses
`published` and `active` are both live for exam pools, catalog counts and
entitlement.
