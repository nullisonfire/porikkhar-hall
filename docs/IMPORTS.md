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

Question import cascade: the track/level/subject picked in the import
UI travel as `defaults:{track_id,level_id,subject_id}` in both preview
and commit (`defaults.chapter_id` optional). Track/level/subject
defaults constrain items; the chapter default is fallback-only — set
`chapter_id` (or `chapter_slug`) on each question to import many
chapters of the default subject in one file:

```json
{"defaults":{"track_id":1,"level_id":1,"subject_id":1,"chapter_id":null},
 "questions":[{"chapter_id":11,"body_en":"...","type":"single_choice","options":[...]},
              {"chapter_id":12,"body_en":"...","type":"single_choice","options":[...]}]}
```

A question chapter that does not belong to the default subject is
rejected with a per-index error (never silently re-homed). Preview
returns `resolved[]` (chapter per question, with names) and
`chapters[]` counts per chapter. AI import follows the same rule.
`subject_slug`/`chapter_slug` resolve within the selected ancestry. Question
rows derive `track_id`/`level_id` (+ bn/en names) from subject ancestry, so
the editor and bank filters always show the real track/level. Statuses
`published` and `active` are both live for exam pools, catalog counts and
entitlement.

Single-language items: one language is enough everywhere. A
Bangla-only question (`body_bn` filled, `body_en: ""` or omitted) and
an English-only question (ICAB style) both import; the blank side
stays blank and students see the filled language. Same for options,
explanations and passage text/children. Both sides blank is a
per-index validation error in preview/commit (422), never a server
error. The other kinds (taxonomy, exams, plans, payment-accounts,
announcements, canned-replies, email-templates, policies) likewise
accept a blank English or Bangla side for every bilingual pair
(name/title/body/subject); a blank English side is stored from the
Bangla text for those kinds (it is their natural key), a blank
Bangla side stays empty. AI proposals follow the same rule.

Question template completeness: the Sample JSON (server template and
frontend fallback, root + admin) carries every supported key —
`defaults{track_id,level_id,subject_id,chapter_id}` and per question
`subject_id/chapter_id` or `subject_slug/chapter_slug`,
`track_id/level_id`, `type`, `difficulty`, `access_scope`, `status`,
`body_en/body_bn`, `explanation_en/bn`, `marks`, `negative_marks`,
`source`, `tags[]`, `image_url`, `image_attachment_id`, `sort_order`,
options with `sort_order`, numeric fields, and passage fields with
complete child keys. Other kinds likewise show their slug/scope
alternatives (`track_slug`, `level_slugs[]`, `version`, `branch`, …).
Optional keys carry example values (or `null`/`[]`); delete what you
do not need.
