// Universal admin bulk import (JSON paste/upload + sample template +
// dry-run preview + commit) and AI import (text -> editable JSON proposal
// -> confirm through the bulk endpoint), shared by every importable
// admin section. Contract:
//   GET  /admin/bulk-import/templates/{kind}
//   POST /admin/bulk-import/{kind}/preview   (dry-run, saves nothing)
//   POST /admin/bulk-import/{kind}           (commit)
//   POST /admin/ai-import/{kind} {text} -> 202 {import_id, import_batch,
//        status_url}; poll GET /admin/imports/{id} until pending (proposal
//        ready) / failed / cancelled; POST .../cancel and .../retry.
//        A typed ai_not_configured error may still answer the submit
//        (JSON import still works).
// Questions keep their existing endpoints (/admin/questions/import and
// /admin/questions/import/preview, accepting {questions, defaults});
// only the sample button is shared there. Unsafe sections (payments, orders,
// subscriptions, audit) deliberately get no import UI.
// Response parsing is tolerant (counts/errors may sit at the top level or
// under data/result/summary) so a backend envelope tweak cannot blank
// the result summary. Every string goes through t() (bn/en).
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { str } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { questionImportErrors } from '../lib/question-import';
import { formatNumber } from '../i18n/messages';
import type { MessageKey } from '../i18n/messages';
import { Icon } from './icons';
import {
  Button, Field, Modal, ProgressBar, Skeleton, TabPanel, Tabs,
} from './ui';

export type BulkImportKind =
  | 'taxonomy' | 'tracks' | 'levels' | 'subjects' | 'chapters'
  | 'questions' | 'exams' | 'plans' | 'payment-accounts' | 'vouchers'
  | 'announcements' | 'canned-replies' | 'email-templates' | 'policies'
  | 'users';

export const BULK_IMPORT_KINDS: BulkImportKind[] = [
  'taxonomy', 'tracks', 'levels', 'subjects', 'chapters', 'questions',
  'exams', 'plans', 'payment-accounts', 'vouchers', 'announcements',
  'canned-replies', 'email-templates', 'policies', 'users',
];

/** AI import is never offered for credentials/money-adjacent kinds. */
const AI_EXCLUDED: ReadonlySet<BulkImportKind> = new Set(
  ['users', 'vouchers', 'payment-accounts']);
export const aiImportSupported = (kind: BulkImportKind): boolean =>
  !AI_EXCLUDED.has(kind);
/** Kinds that get the extra "check every item" note (same set as AI-off). */
export const isSensitiveImportKind = (kind: BulkImportKind): boolean =>
  AI_EXCLUDED.has(kind);

export type BulkImportApiFn = (
  path: string, opts?: { method?: string; body?: unknown; timeoutMs?: number }) => Promise<unknown>;
type ApiFn = BulkImportApiFn;

// --- Built-in fallback templates (server template wins when reachable) ---
const taxItem = (extra: Rec = {}): Rec => ({
  name_bn: 'নাম (বাংলা)', name_en: 'Name (English)', slug: 'example-slug',
  sort_order: 1, is_active: true, ...extra,
});
export function fallbackTemplate(kind: BulkImportKind): unknown {
  switch (kind) {
    case 'taxonomy': return { tracks: [{ ...taxItem(), levels: [{
      ...taxItem({ is_free: false }), subjects: [{ ...taxItem(), chapters: [taxItem()] }],
    }] }] };
    case 'tracks': return { items: [taxItem()] };
    case 'levels': return { items: [taxItem({ track_id: 1, track_slug: null, is_free: false })] };
    case 'subjects': return { items: [taxItem({ level_id: 1, level_slug: null })] };
    case 'chapters': return { items: [taxItem({ subject_id: 1, subject_slug: null })] };
    // Mirrors the server template: one example per canonical type,
    // including a passage with mixed-type sub-questions.
    case 'questions': return {
      defaults: { track_id: 1, level_id: 1, subject_id: 1, chapter_id: null },
      questions: [
        {
subject_id: 1, chapter_id: 1, subject_slug: null, chapter_slug: null,
          track_id: 1, level_id: 1,
          source: 'Example source (optional)', tags: ['example', 'chapter-1'],
          image_url: null, image_attachment_id: null, sort_order: 1,
                    body_bn: 'উদাহরণ একক-পছন্দ প্রশ্ন?', body_en: 'Example single-choice question?',
          type: 'single_choice', difficulty: 'medium',
          access_scope: 'subscription', status: 'published',
          explanation_bn: 'উদাহরণ ব্যাখ্যা।', explanation_en: 'Example explanation.',
          marks: 1, negative_marks: 0,
          options: [
            { body_bn: 'সঠিক অপশন', body_en: 'Correct option', is_correct: true, sort_order: 1 },
            { body_bn: 'ভুল অপশন', body_en: 'Wrong option', is_correct: false, sort_order: 2 },
          ],
        },
        {
subject_id: 1, chapter_id: 2, subject_slug: null, chapter_slug: null,
          track_id: 1, level_id: 1,
          source: 'Example source (optional)', tags: ['example', 'chapter-1'],
          image_url: null, image_attachment_id: null, sort_order: 1,
                    body_bn: 'উদাহরণ বহু-পছন্দ প্রশ্ন (প্রযোজ্য সবগুলো বাছুন)?',
          body_en: 'Example multiple-choice question (select all that apply)?',
          type: 'multiple_choice', difficulty: 'medium',
          access_scope: 'subscription', status: 'published',
          explanation_bn: 'চিহ্নিত দুটি অপশনই সঠিক।',
          explanation_en: 'Both marked options are correct.',
          marks: 2, negative_marks: 0,
          options: [
            { body_bn: 'সঠিক অপশন ক', body_en: 'Correct option A', is_correct: true },
            { body_bn: 'সঠিক অপশন খ', body_en: 'Correct option B', is_correct: true },
            { body_bn: 'ভুল অপশন', body_en: 'Wrong option', is_correct: false },
          ],
        },
        {
subject_id: 1, chapter_id: 1, subject_slug: null, chapter_slug: null,
          track_id: 1, level_id: 1,
          source: 'Example source (optional)', tags: ['example', 'chapter-1'],
          image_url: null, image_attachment_id: null, sort_order: 1,
                    body_bn: 'উদাহরণ সত্য/মিথ্যা বক্তব্য।',
          body_en: 'Example true/false statement.',
          type: 'true_false', difficulty: 'easy',
          access_scope: 'free', status: 'published',
          explanation_bn: 'বক্তব্যটি সত্য।', explanation_en: 'The statement is true.',
          marks: 1, negative_marks: 0,
          options: [
            { body_bn: 'সত্য', body_en: 'True', is_correct: true },
            { body_bn: 'মিথ্যা', body_en: 'False', is_correct: false },
          ],
        },
        {
subject_id: 1, chapter_id: 2, subject_slug: null, chapter_slug: null,
          track_id: 1, level_id: 1,
          source: 'Example source (optional)', tags: ['example', 'chapter-1'],
          image_url: null, image_attachment_id: null, sort_order: 1,
                    body_bn: 'উদাহরণ সংখ্যাগত প্রশ্ন: ১২.৫ + ১২.৫ = কত?',
          body_en: 'Example numeric question: what is 12.5 + 12.5?',
          type: 'numeric', difficulty: 'easy',
          access_scope: 'free', status: 'published',
          explanation_bn: '১২.৫ + ১২.৫ = ২৫।', explanation_en: '12.5 + 12.5 = 25.',
          marks: 1, negative_marks: 0,
          numeric_answer: 25, numeric_tolerance: 0.5, numeric_unit: 'units',
        },
        {
          subject_id: 1, chapter_id: 1, subject_slug: null, chapter_slug: null,
          track_id: 1, level_id: 1,
          source: 'Example source (optional)', tags: ['example', 'chapter-1'],
          image_url: null, image_attachment_id: null, sort_order: 1,
          type: 'passage', difficulty: 'medium',
          access_scope: 'subscription', status: 'published',
          passage_title_bn: 'উদাহরণ উদ্দীপকের শিরোনাম',
          passage_title_en: 'Example passage title',
          passage_bn: 'উদাহরণ উদ্দীপকের লেখা। মন দিয়ে পড়ুন: বৃষ্টির পর নদীর পানি ৩ মিটার বেড়েছিল এবং গ্রামের স্কুল দুই দিন বন্ধ ছিল।',
          passage_en: 'Example passage text. Read it carefully: the river rose by 3 metres after the rain, and the village school closed for two days.',
          body_bn: 'উদ্দীপকটি পড়ে প্রশ্নগুলোর উত্তর দিন।',
          body_en: 'Read the passage and answer the questions.',
          questions: [
            {
              difficulty: 'medium', access_scope: 'subscription', status: 'published',
              source: 'Example source (optional)', tags: ['example'],
              image_url: null, sort_order: 1,
              body_bn: 'নদীর পানি কতটুকু বেড়েছিল?',
              body_en: 'By how much did the river rise?',
              type: 'single_choice', marks: 1, negative_marks: 0,
              explanation_bn: 'উদ্দীপকে ৩ মিটার বলা হয়েছে।',
              explanation_en: 'The passage says 3 metres.',
              options: [
                { body_bn: '৩ মিটার', body_en: '3 metres', is_correct: true },
                { body_bn: '২ মিটার', body_en: '2 metres', is_correct: false },
              ],
            },
            {
              body_bn: 'বৃষ্টির পর কোনগুলো ঘটেছিল?',
              body_en: 'Which of these happened after the rain?',
              type: 'multiple_choice', marks: 2, negative_marks: 0,
              options: [
                { body_bn: 'নদীর পানি বেড়েছিল', body_en: 'The river rose', is_correct: true },
                { body_bn: 'স্কুল বন্ধ ছিল', body_en: 'The school closed', is_correct: true },
                { body_bn: 'সেতু ভেঙে পড়েছিল', body_en: 'The bridge fell', is_correct: false },
              ],
            },
            {
              body_bn: 'স্কুল দুই দিন বন্ধ ছিল।',
              body_en: 'The school closed for two days.',
              type: 'true_false', marks: 1, negative_marks: 0,
              options: [
                { body_bn: 'সত্য', body_en: 'True', is_correct: true },
                { body_bn: 'মিথ্যা', body_en: 'False', is_correct: false },
              ],
            },
            {
              body_bn: 'স্কুল কত দিন বন্ধ ছিল?',
              body_en: 'For how many days was the school closed?',
              type: 'numeric', marks: 1, negative_marks: 0,
              numeric_answer: 2, numeric_tolerance: 0, numeric_unit: 'days',
            },
          ],
        },
      ],
    };
    case 'exams': return { items: [{
      title_bn: 'পরীক্ষার নাম', title_en: 'Exam title', mode: 'scheduled',
      track_id: 1, track_slug: null, level_id: 1, level_slug: null,
      starts_at: '2027-01-01T10:00:00Z', ends_at: '2027-01-01T12:00:00Z',
      duration_minutes: 60, question_count: 25, attempt_limit: 1,
      negative_marking: false, leaderboard_enabled: true, status: 'draft', question_ids: [],
    }] };
    case 'plans': return { items: [{
      name_bn: 'প্ল্যানের নাম', name_en: 'Plan name', slug: 'example-plan',
      price: 500, promo_price: null, duration_days: 30,
      scope_type: 'levels', track_id: null, track_slug: null, level_ids: [1, 2], level_slugs: [], level_id: null, level_slug: null,
      description_bn: 'বিবরণ', description_en: 'Description',
      sort_order: 1, is_active: true,
    }] };
    case 'payment-accounts': return { items: [{
      method: 'bkash', name_bn: 'বিকাশ', name_en: 'bKash',
      account_number: '01XXXXXXXXX', account_name: 'Account holder',
      bank_name: null, branch_name: null, branch: null, routing_number: null,
      instructions_bn: 'নির্দেশনা', instructions_en: 'Instructions',
      sort_order: 1, is_active: true,
    }] };
    case 'vouchers': return { items: [{
      code: 'EXAMPLE-CODE', type: 'discount', discount_type: 'percent',
      discount_value: 10, plan_id: null,
      scope_type: 'all', track_id: null, track_slug: null, level_ids: [], level_slugs: [], level_id: null, level_slug: null,
      max_redemptions: 100, per_user_limit: 1,
      min_order_amount: null, max_discount_amount: null,
      allowed_email: null, starts_at: null, expires_at: null, is_active: true,
    }] };
    case 'announcements': return { items: [{
      title_bn: 'ঘোষণার শিরোনাম', title_en: 'Announcement title',
      body_bn: 'ঘোষণার বিবরণ', body_en: 'Announcement body',
      target_type: 'all', target_role: null, target_level_id: null,
      display_type: 'banner', is_important: false,
      published_at: null, ends_at: null, is_active: true,
    }] };
    case 'canned-replies': return { items: [{
      title: 'Reply title', body_bn: 'উত্তর (বাংলা)',
      body_en: 'Reply (English)', is_active: true,
    }] };
    case 'email-templates': return { items: [{
      key: 'example_key', name_bn: 'টেমপ্লেটের নাম', name_en: 'Template name',
      subject_bn: 'বিষয়', subject_en: 'Subject',
      body_bn: 'ইমেইলের বিবরণ', body_en: 'Email body', is_active: true,
    }] };
    case 'policies': return { items: [{
      kind: 'terms', version: null, title_bn: 'নীতিমালার শিরোনাম', title_en: 'Policy title',
      body_bn: 'নীতিমালার বিবরণ', body_en: 'Policy body',
      status: 'draft', requires_acceptance: false,
    }] };
    case 'users': return { items: [{
      name: 'Student Name', email: 'student@example.com',
      phone: null, locale: 'bn', role: 'student',
    }] };
  }
}

// --- Payload / response normalisation (pure, unit-tested) -----------------
export type ParsedImport =
  | { ok: true; value: unknown }
  | { ok: false; reason: 'empty' | 'invalid' };

export function parseImportText(text: string): ParsedImport {
  if (!text.trim()) return { ok: false, reason: 'empty' };
  try {
    const value = JSON.parse(text) as unknown;
    if (value === null || typeof value !== 'object') return { ok: false, reason: 'invalid' };
    return { ok: true, value };
  } catch { return { ok: false, reason: 'invalid' }; }
}

/** Wrap a bare array as {items:[...]} ({questions:[...]} for the existing
 *  questions endpoint); objects (nested taxonomy, {items}, {questions})
 *  travel as written. Questions also accept the generic {items:[...]}
 *  shape: it is converted to {questions:[...]} with any `defaults`
 *  (track/level/subject/chapter) preserved for the server to apply.
 *  Unknown top-level fields are rejected server-side, so only the
 *  step-up current_password may ride along. */
export function buildImportBody(
  kind: BulkImportKind, value: unknown, password?: string,
): Rec {
  let body: Rec;
  if (Array.isArray(value)) {
    body = { [kind === 'questions' ? 'questions' : 'items']: value };
  } else if (kind === 'questions') {
    const { items, ...rest } = value as Rec;
    body = Array.isArray(rest.questions) || !Array.isArray(items)
      ? { ...rest }
      : { ...rest, questions: items };
  } else {
    body = { ...(value as Rec) };
  }
  if (password) body.current_password = password;
  return body;
}

export const bulkImportPath = (kind: BulkImportKind, preview = false): string =>
  kind === 'questions'
    ? `/admin/questions/import${preview ? '/preview' : ''}`
    : `/admin/bulk-import/${kind}${preview ? '/preview' : ''}`;

export interface ImportItemError { index: number | null; message: string }
export interface ImportSummary {
  counts: { key: string; labelKey: MessageKey; value: number }[];
  errors: ImportItemError[];
  /** Commit/preview answered 422 with this summary: zero writes happened,
   *  counts are the plan that was rejected, not what landed. */
  rejected?: boolean;
}

const COUNT_LABELS: [string, MessageKey][] = [
  ['created', 'adm.import.created'],
  ['updated', 'adm.import.updated'],
  ['skipped', 'adm.import.skipped'],
  ['imported', 'adm.import.imported'],
  ['valid', 'adm.import.valid'],
  ['invalid', 'adm.import.invalid'],
  ['total', 'adm.import.total'],
];

function summaryBag(res: unknown): Rec {
  const outer = (res ?? {}) as Rec;
  const merged: Rec = { ...outer };
  for (const key of ['data', 'result', 'summary', 'counts']) {
    const nested = outer[key];
    if (nested && typeof nested === 'object' && !Array.isArray(nested)) {
      Object.assign(merged, nested as Rec);
      const inner = (nested as Rec).summary;
      if (inner && typeof inner === 'object' && !Array.isArray(inner)) {
        Object.assign(merged, inner as Rec);
      }
    }
  }
  return merged;
}

function errorMessageOf(entry: unknown): string {
  if (typeof entry === 'string') return entry;
  const rec = (entry ?? {}) as Rec;
  const direct = str(rec.message ?? rec.error ?? rec.reason);
  if (direct) return rec.field ? `${str(rec.field)}: ${direct}` : direct;
  const fields = rec.errors ?? rec.fields;
  if (fields && typeof fields === 'object') {
    return Object.entries(fields as Rec)
      .map(([field, msgs]) => `${field}: ${Array.isArray(msgs) ? msgs.map(str).join(', ') : str(msgs)}`)
      .join('; ');
  }
  return '';
}

export function summarizeImportResult(res: unknown): ImportSummary {
  const bag = summaryBag(res);
  const counts: ImportSummary['counts'] = [];
  for (const [key, labelKey] of COUNT_LABELS) {
    const raw = bag[key] ?? bag[`${key}_count`];
    if (raw === undefined || raw === null || typeof raw === 'object') continue;
    const value = Number(raw);
    if (Number.isFinite(value)) counts.push({ key, labelKey, value });
  }
  const errors: ImportItemError[] = [];
  const rawErrors = bag.errors;
  if (Array.isArray(rawErrors)) {
    rawErrors.forEach((entry, i) => {
      const rec = (entry ?? {}) as Rec;
      const idx = rec.index ?? rec.row ?? rec.position;
      const message = errorMessageOf(entry);
      if (message) {
        const n = idx === undefined || idx === null ? i : Number(idx);
        // Envelope errors carry index -1: show the message, no item number.
        errors.push({ index: Number.isFinite(n) && n >= 0 ? n : null, message });
      }
    });
  } else if (rawErrors && typeof rawErrors === 'object') {
    for (const [key, msgs] of Object.entries(rawErrors as Rec)) {
      const numeric = Number(key.replace(/^items?\./, ''));
      const message = Array.isArray(msgs) ? msgs.map(str).join(', ') : errorMessageOf(msgs) || str(msgs);
      if (message) errors.push({ index: Number.isFinite(numeric) ? numeric : null, message });
    }
  }
  // A bare error count with no detail still surfaces in the counts row.
  if (typeof bag.errors === 'number' && Number.isFinite(bag.errors)) {
    counts.push({ key: 'errors', labelKey: 'adm.import.errors', value: bag.errors });
  } else if (errors.length > 0 && !counts.some((c) => c.key === 'invalid')) {
    counts.push({ key: 'errors', labelKey: 'adm.import.errors', value: errors.length });
  }
  return { counts, errors };
}

/** Template endpoint may return the sample raw or wrapped. */
export function extractTemplate(res: unknown): unknown {
  const rec = (res ?? {}) as Rec;
  for (const key of ['template', 'sample', 'example', 'data']) {
    const v = rec[key];
    if (v && typeof v === 'object') return v;
    if (typeof v === 'string' && v.trim()) {
      const parsed = parseImportText(v);
      if (parsed.ok) return parsed.value;
    }
  }
  return res && typeof res === 'object' ? res : null;
}

export interface SampleTemplate {
  text: string; source: 'server' | 'fallback';
  notesBn?: string; notesEn?: string;
}

/** Fetch the server template; any failure falls back to the built-in one
 *  so the sample modal always opens with usable JSON. */
export async function fetchSampleTemplate(
  kind: BulkImportKind, apiFn: ApiFn = api as ApiFn,
): Promise<SampleTemplate> {
  try {
    const res = await apiFn(`/admin/bulk-import/templates/${kind}`);
    const template = extractTemplate(res);
    if (template && typeof template === 'object'
      && Object.keys(template as Rec).length > 0) {
      const rec = (res ?? {}) as Rec;
      return {
        text: JSON.stringify(template, null, 2), source: 'server',
        notesBn: str(rec.notes_bn) || undefined,
        notesEn: str(rec.notes_en) || undefined,
      };
    }
  } catch { /* fallback below */ }
  return { text: JSON.stringify(fallbackTemplate(kind), null, 2), source: 'fallback' };
}

export async function runBulkImport(
  kind: BulkImportKind, text: string, preview: boolean,
  apiFn: ApiFn = api as ApiFn, password?: string,
): Promise<ImportSummary> {
  const parsed = parseImportText(text);
  if (!parsed.ok) {
    throw new ApiError(
      parsed.reason === 'empty' ? 'import_empty' : 'import_invalid_json',
      parsed.reason === 'empty' ? 'adm.import.empty' : 'adm.site.invalidJson', 0);
  }
  try {
    const res = await apiFn(bulkImportPath(kind, preview), {
      method: 'POST',
      body: buildImportBody(kind, parsed.value, preview ? undefined : password),
    });
    return summarizeImportResult(res);
  } catch (e) {
    // Commit (and malformed-envelope preview) answer 422 with the same
    // summary shape and zero writes — surface it, don't flatten to a toast.
    if (e instanceof ApiError && e.status === 422 && e.data
      && typeof e.data === 'object' && Array.isArray((e.data as Rec).errors)) {
      return { ...summarizeImportResult(e.data), rejected: true };
    }
    // Questions commit may answer 422 with a Laravel fields bag instead
    // (questions.{i}.subject_id) — surface it per item, zero writes.
    if (e instanceof ApiError && e.status === 422) {
      const errors = questionImportErrors(e);
      if (errors.length) {
        return {
          counts: [{ key: 'errors', labelKey: 'adm.import.errors', value: errors.length }],
          errors: errors.map((err) => ({
            index: err.index,
            message: err.field ? `${err.field}: ${err.message}` : err.message,
          })),
          rejected: true,
        };
      }
    }
    throw e;
  }
}

export const isAiNotConfigured = (e: unknown): boolean =>
  e instanceof ApiError && (e.code === 'ai_not_configured' || e.status === 501);

type Translate = (key: MessageKey, params?: Record<string, string | number>) => string;

/** Typed AI failure -> localized guidance. ai_input_too_large carries
 *  max_chars/received_chars in error.* (split guidance with numbers);
 *  a client-side abort maps to the timeout text, never a raw code. */
export function aiErrorText(
  t: Translate, locale: 'bn' | 'en', e: unknown, sentChars = 0,
): string {
  if (e instanceof ApiError) {
    if (e.code === 'ai_input_too_large') {
      const err = ((e.data as Rec | undefined)?.error ?? {}) as Rec;
      const max = Number(err.max_chars) || 0;
      const received = Number(err.received_chars) || sentChars;
      return t('adm.import.aiTooLarge', {
        max: formatNumber(locale, max), received: formatNumber(locale, received),
      });
    }
    if (e.code === 'network.timeout') return t('adm.import.aiTimeout');
    // Async failure: meta.message_bn/message_en from the batch is the
    // typed, localized reason (error_code is e.code).
    const data = asRec(e.data);
    const meta = asRec(asRec(data.import_batch).meta);
    const serverText = str(locale === 'bn'
      ? data.message_bn ?? meta.message_bn
      : data.message_en ?? meta.message_en)
      || str(data.message_en ?? meta.message_en)
      || str(data.message_bn ?? meta.message_bn);
    if (serverText) return serverText;
    return t(e.messageKey);
  }
  return t('adm.import.aiFailed');
}

export interface AiProposal {
  importId: string | number | null; proposalText: string;
  /** Server-side validation counts/errors for the proposal, when sent. */
  summary: ImportSummary;
}

// --- Async AI import (submit -> poll) ---------------------------------------
// POST /admin/ai-import/{kind} and POST /admin/questions/ai-import answer
// 202 {import_id, import_batch:{id,status:'queued',progress}, status_url};
// the AI work runs in the background. GET /admin/imports/{id} reports
// {import_batch:{id,status,progress,error,meta:{error_code,message_en,
// message_bn,counts,errors},proposal|draft_questions}} until the batch is
// pending/pending_review (ready), failed, or cancelled. POST
// /admin/imports/{id}/cancel and /retry (202 queued again) complete it.
// A synchronous proposal response (no queued status) is still accepted so
// an older backend cannot break the panel.
export type AiImportStatus =
  | 'queued' | 'processing' | 'pending' | 'pending_review'
  | 'failed' | 'cancelled';

export interface AiImportProgress {
  importId: string | number | null;
  status: AiImportStatus | string;
  /** 0-100. */
  progress: number;
  batch: Rec;
}

export interface AiPollOptions {
  onProgress?: (progress: AiImportProgress) => void;
  pollIntervalMs?: number;
  maxWaitMs?: number;
  /** Injectable for tests; defaults to an abort-aware timer. */
  sleep?: (ms: number) => Promise<void>;
  /** Aborting stops polling locally (after a successful cancel call). */
  signal?: AbortSignal;
}

export const AI_POLL_INTERVAL_MS = 2_500;
export const AI_POLL_MAX_MS = 5 * 60_000;

interface AiImportState extends AiImportProgress {
  meta: Rec; raw: Rec; statusUrl: string | null; hasProposal: boolean;
}

const asRec = (v: unknown): Rec =>
  (v && typeof v === 'object' && !Array.isArray(v) ? v as Rec : {});

function parseAiImportState(res: unknown): AiImportState {
  const raw = asRec(res);
  const data = asRec(raw.data);
  const batch = Object.keys(asRec(raw.import_batch)).length
    ? asRec(raw.import_batch) : asRec(data.import_batch);
  const meta = asRec(batch.meta);
  const status = str(batch.status ?? raw.status);
  const rawId = raw.import_id ?? batch.id ?? data.import_id ?? raw.id;
  const importId = typeof rawId === 'string' || typeof rawId === 'number'
    ? rawId : null;
  const ready = status === 'pending' || status === 'pending_review';
  const rawProgress = Number(batch.progress ?? raw.progress);
  const progress = Number.isFinite(rawProgress)
    ? Math.max(0, Math.min(100, Math.round(rawProgress)))
    : ready ? 100 : 0;
  const hasProposal = [batch.proposal, meta.proposal, raw.proposal,
    batch.draft_questions, meta.draft_questions, raw.draft_questions]
    .some((v) => v !== undefined && v !== null);
  return {
    importId, status, progress, batch, meta, raw, hasProposal,
    statusUrl: str(raw.status_url ?? batch.status_url) || null,
  };
}

const isReadyState = (s: AiImportState): boolean =>
  s.status === 'pending' || s.status === 'pending_review'
  || (!s.status && s.hasProposal);

const AI_ERROR_KEYS: Record<string, MessageKey> = {
  ai_not_configured: 'adm.import.aiNotConfigured',
  ai_timeout: 'adm.import.aiTimeout',
  ai_rate_limited: 'adm.import.aiRateLimited',
  ai_unavailable: 'adm.import.aiUnavailable',
  ai_invalid_response: 'adm.import.aiInvalid',
  ai_input_too_large: 'adm.import.aiTooLarge',
};

function terminalAiError(state: AiImportState): ApiError {
  if (state.status === 'cancelled') {
    return new ApiError('ai_import_cancelled', 'adm.import.aiCancelled', 0,
      undefined, undefined,
      { import_id: state.importId, import_batch: state.batch });
  }
  const code = str(state.meta.error_code) || 'ai_import_failed';
  return new ApiError(code, AI_ERROR_KEYS[code] ?? 'adm.import.aiFailedRetry',
    0, undefined, undefined, {
      import_id: state.importId,
      import_batch: state.batch,
      message_bn: str(state.meta.message_bn) || undefined,
      message_en: str(state.meta.message_en) || undefined,
    });
}

const cancelledError = (importId: string | number | null): ApiError =>
  new ApiError('ai_import_cancelled', 'adm.import.aiCancelled', 0,
    undefined, undefined, { import_id: importId });

export const isAiImportCancelled = (e: unknown): boolean =>
  e instanceof ApiError && e.code === 'ai_import_cancelled';
export const isAiImportStale = (e: unknown): boolean =>
  e instanceof ApiError && e.code === 'ai_import_stale';
/** Import id carried by a failed/cancelled/stale polling error (retry). */
export function aiImportIdOf(e: unknown): string | number | null {
  if (!(e instanceof ApiError)) return null;
  const data = asRec(e.data);
  const id = data.import_id ?? asRec(data.import_batch).id;
  return typeof id === 'string' || typeof id === 'number' ? id : null;
}

/** status_url may be absolute or carry the /api prefix api() adds itself. */
function statusPath(
  importId: string | number | null, statusUrl: string | null,
): string {
  const fallback = `/admin/imports/${encodeURIComponent(String(importId))}`;
  if (!statusUrl) return fallback;
  let path = statusUrl;
  try { path = new URL(path).pathname; } catch { /* already a path */ }
  if (path.startsWith('/api/')) path = path.slice(4);
  return path.startsWith('/') ? path : fallback;
}

function waitPoll(
  ms: number, opts: AiPollOptions, importId: string | number | null,
): Promise<void> {
  if (opts.signal?.aborted) return Promise.reject(cancelledError(importId));
  if (opts.sleep) {
    return opts.sleep(ms).then(() => {
      if (opts.signal?.aborted) throw cancelledError(importId);
    });
  }
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => {
      opts.signal?.removeEventListener('abort', onAbort);
      resolve();
    }, ms);
    const onAbort = () => {
      clearTimeout(timer);
      reject(cancelledError(importId));
    };
    opts.signal?.addEventListener('abort', onAbort, { once: true });
  });
}

/** Poll GET /admin/imports/{id} every 2.5s for up to ~5 minutes. Resolves
 *  when the batch is ready; rejects with a typed ApiError on failed
 *  (meta message_bn/message_en + error_code), cancelled, or stale
 *  (still running after the wait budget — resume by polling again).
 *  Transient poll failures (offline/429/5xx) keep polling. */
export async function pollAiImport(
  importId: string | number, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {}, statusUrl?: string | null,
): Promise<AiImportProgress> {
  const interval = opts.pollIntervalMs ?? AI_POLL_INTERVAL_MS;
  const maxWait = opts.maxWaitMs ?? AI_POLL_MAX_MS;
  const path = statusPath(importId, statusUrl ?? null);
  const deadline = Date.now() + maxWait;
  let waited = 0;
  for (;;) {
    if (opts.signal?.aborted) throw cancelledError(importId);
    if (waited >= maxWait || Date.now() >= deadline) {
      throw new ApiError('ai_import_stale', 'adm.import.aiStale', 0,
        undefined, undefined, { import_id: importId });
    }
    await waitPoll(interval, opts, importId);
    waited += interval;
    let state: AiImportState;
    try {
      state = parseAiImportState(await apiFn(path));
    } catch (e) {
      if (e instanceof ApiError
        && (e.status === 0 || e.status === 429 || e.status >= 500)
        && !isAiImportCancelled(e)) continue;
      throw e;
    }
    if (state.importId === null) state.importId = importId;
    opts.onProgress?.(state);
    if (isReadyState(state)) return state;
    if (state.status === 'failed' || state.status === 'cancelled') {
      throw terminalAiError(state);
    }
  }
}

/** Resume polling an import that outlived the wait budget (no new job). */
export const resumeAiImport = pollAiImport;

async function settleAiImport(
  state: AiImportState, apiFn: ApiFn, opts: AiPollOptions,
): Promise<AiImportProgress> {
  opts.onProgress?.(state);
  if (isReadyState(state)) return state;
  if (state.status === 'failed' || state.status === 'cancelled') {
    throw terminalAiError(state);
  }
  if (state.importId === null) {
    throw new ApiError('ai_invalid_response', 'adm.import.aiInvalid', 0);
  }
  return pollAiImport(state.importId, apiFn, opts, state.statusUrl);
}

/** Submit an AI import (normal request timeout — the 202 returns at once,
 *  so no AI_TIMEOUT_MS) and poll until ready/failed/cancelled. */
export async function submitAiImport(
  path: string, body: unknown, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<AiImportProgress> {
  const res = await apiFn(path, { method: 'POST', body });
  return settleAiImport(parseAiImportState(res), apiFn, opts);
}

export async function cancelAiImport(
  importId: string | number, apiFn: ApiFn = api as ApiFn,
): Promise<AiImportProgress> {
  const res = await apiFn(
    `/admin/imports/${encodeURIComponent(String(importId))}/cancel`,
    { method: 'POST', body: {} });
  const state = parseAiImportState(res);
  if (state.importId === null) state.importId = importId;
  return state;
}

/** POST /admin/imports/{id}/retry (202 queued) then poll to ready. */
export async function retryAiImport(
  importId: string | number, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<AiImportProgress> {
  const res = await apiFn(
    `/admin/imports/${encodeURIComponent(String(importId))}/retry`,
    { method: 'POST', body: {} });
  const state = parseAiImportState(res);
  if (state.importId === null) state.importId = importId;
  return settleAiImport(state, apiFn, opts);
}

function proposalFromState(progress: AiImportProgress): AiProposal {
  const state = progress as AiImportState;
  const batch = state.batch ?? {};
  const meta = state.meta ?? asRec(batch.meta);
  const raw = state.raw ?? {};
  const draft = batch.draft_questions ?? meta.draft_questions
    ?? raw.draft_questions;
  const proposal = batch.proposal ?? meta.proposal ?? raw.proposal
    ?? (draft !== undefined && draft !== null ? { questions: draft } : undefined)
    ?? batch.items ?? raw.items ?? batch;
  const proposalText = typeof proposal === 'string'
    ? (() => {
      const parsed = parseImportText(proposal);
      return parsed.ok ? JSON.stringify(parsed.value, null, 2) : proposal;
    })()
    : JSON.stringify(proposal, null, 2);
  return {
    importId: state.importId,
    proposalText,
    summary: summarizeImportResult({
      ...meta, ...batch,
      counts: meta.counts ?? batch.counts,
      errors: meta.errors ?? batch.errors,
    }),
  };
}

const batchFromState = (progress: AiImportProgress): Rec => ({
  ...progress.batch,
  ...(progress.batch.id === undefined && progress.importId !== null
    ? { id: progress.importId } : {}),
});

/** POST /admin/ai-import/{kind} {text}, poll, and return the proposal as
 *  editable pretty JSON (object, array, or JSON string from the server). */
export async function runAiProposal(
  kind: BulkImportKind, text: string, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<AiProposal> {
  return proposalFromState(
    await submitAiImport(`/admin/ai-import/${kind}`, { text }, apiFn, opts));
}

export async function retryAiProposal(
  importId: string | number, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<AiProposal> {
  return proposalFromState(await retryAiImport(importId, apiFn, opts));
}

export async function resumeAiProposal(
  importId: string | number, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<AiProposal> {
  return proposalFromState(await pollAiImport(importId, apiFn, opts));
}

/** Questions AI import: submit + poll, resolving with the ready batch
 *  (draft_questions inside) for the review modal. */
export async function runAiImportBatch(
  path: string, body: unknown, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<Rec> {
  return batchFromState(await submitAiImport(path, body, apiFn, opts));
}

export async function retryAiImportBatch(
  importId: string | number, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<Rec> {
  return batchFromState(await retryAiImport(importId, apiFn, opts));
}

export async function resumeAiImportBatch(
  importId: string | number, apiFn: ApiFn = api as ApiFn,
  opts: AiPollOptions = {},
): Promise<Rec> {
  return batchFromState(await pollAiImport(importId, apiFn, opts));
}

/** Queued/processing status + percent + bar, with an optional Cancel
 *  button (shown once the import id is known). Shared by both AI panels. */
export function AiImportProgressView({ progress, onCancel, cancelling = false }: {
  progress: AiImportProgress;
  onCancel?: () => void;
  cancelling?: boolean;
}) {
  const { t, locale } = useApp();
  const percent = formatNumber(locale, progress.progress);
  const label = t(
    progress.status === 'queued'
      ? 'adm.import.aiQueued' : 'adm.import.aiProcessing',
    { percent });
  return (
    <div className="alert warn u-mt-3" role="status" aria-live="polite">
      <div className="u-grow u-min-w-0">
        <p><Icon name="sparkles" size={18} />{label}</p>
        <div className="u-mt-2">
          <ProgressBar value={progress.progress} ariaLabel={label} />
        </div>
        {onCancel && progress.importId !== null && (
          <div className="row-actions u-mt-3">
            <Button variant="secondary" size="sm" icon="x" loading={cancelling}
              disabled={cancelling} onClick={onCancel}>
              {t(cancelling ? 'adm.import.aiCancelling' : 'adm.import.aiCancel')}
            </Button>
          </div>
        )}
      </div>
    </div>
  );
}

// --- Copy / download --------------------------------------------------------
export async function copyText(
  text: string,
  writer?: (text: string) => Promise<void>,
): Promise<boolean> {
  try {
    if (writer) { await writer(text); return true; }
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text);
      return true;
    }
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    const ok = document.execCommand('copy');
    ta.remove();
    return ok;
  } catch { return false; }
}

export function downloadJson(filename: string, text: string): void {
  const url = URL.createObjectURL(
    new Blob([text], { type: 'application/json;charset=utf-8' }));
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(url);
}

// --- Sample JSON modal + button ---------------------------------------------
export function SampleJsonModal({ kind, open, onClose, onUse, apiFn = api as ApiFn }: {
  kind: BulkImportKind; open: boolean; onClose: () => void;
  onUse?: (text: string) => void; apiFn?: ApiFn;
}) {
  const { t, locale } = useApp();
  const [sample, setSample] = useState<SampleTemplate | null>(null);
  const [copied, setCopied] = useState<'ok' | 'fail' | null>(null);
  useEffect(() => {
    if (!open) return;
    let live = true;
    setSample(null);
    setCopied(null);
    fetchSampleTemplate(kind, apiFn)
      .then((s) => { if (live) setSample(s); })
      .catch(() => undefined);
    return () => { live = false; };
  }, [open, kind, apiFn]);
  if (!open) return null;
  return (
    <Modal open={open} onClose={onClose} titleKey="adm.import.sampleTitle" wide>
      <p className="u-text-2 u-small u-mb-4">{t('adm.import.sampleHint')}</p>
      {sample && (locale === 'bn' ? sample.notesBn : sample.notesEn) && (
        <p className="u-text-2 u-small u-mb-4">
          {locale === 'bn' ? sample.notesBn : sample.notesEn}
        </p>
      )}
      {sample?.source === 'fallback' && (
        <div className="alert warn u-mb-4" role="status">
          <Icon name="alert" size={18} />{t('adm.import.sampleFallback')}
        </div>
      )}
      {sample === null ? <Skeleton rows={6} />
        : (
          <pre className="mono u-scroll-x u-break-anywhere"
            style={{ maxHeight: 420, overflowY: 'auto', whiteSpace: 'pre-wrap', margin: 0 }}
            tabIndex={0} aria-label={t('adm.import.sampleTitle')}>
            {sample.text}
          </pre>
        )}
      {copied && (
        <div className={`alert ${copied === 'ok' ? 'ok' : 'error'} u-mt-3`} role="status">
          {t(copied === 'ok' ? 'adm.import.copied' : 'adm.import.copyFailed')}
        </div>
      )}
      <div className="u-row u-mt-4">
        <Button variant="secondary" icon="copy" disabled={!sample}
          onClick={() => {
            if (sample) void copyText(sample.text).then((ok) => setCopied(ok ? 'ok' : 'fail'));
          }}>
          {t('adm.import.copy')}
        </Button>
        <Button variant="secondary" icon="download" disabled={!sample}
          onClick={() => sample && downloadJson(`${kind}-sample.json`, sample.text)}>
          {t('adm.import.download')}
        </Button>
        {onUse && (
          <Button variant="secondary" icon="fileCheck" disabled={!sample}
            onClick={() => { if (sample) { onUse(sample.text); onClose(); } }}>
            {t('adm.import.useSample')}
          </Button>
        )}
        <Button variant="ghost" onClick={onClose}>{t('common.close')}</Button>
      </div>
    </Modal>
  );
}

/** Standalone sample button (Questions JSON/AI tabs, import panel). */
export function SampleJsonButton({ kind, onUse, size = 'sm' }: {
  kind: BulkImportKind; onUse?: (text: string) => void; size?: 'sm' | 'md';
}) {
  const { t } = useApp();
  const [open, setOpen] = useState(false);
  return (
    <>
      <Button variant="secondary" size={size} icon="file" onClick={() => setOpen(true)}>
        {t('adm.import.sample')}
      </Button>
      <SampleJsonModal kind={kind} open={open} onClose={() => setOpen(false)} onUse={onUse} />
    </>
  );
}

// --- Result summary -----------------------------------------------------------
function SummaryView({ titleKey, summary }: {
  titleKey: MessageKey; summary: ImportSummary;
}) {
  const { t, locale } = useApp();
  const shown = summary.errors.slice(0, 50);
  const hasErrors = summary.errors.length > 0;
  return (
    <div className={`alert ${summary.rejected ? 'error' : hasErrors ? 'warn' : 'ok'} u-mt-3`}
      role="status" aria-live="polite">
      <div className="u-grow u-min-w-0">
        <strong>{t(titleKey)}</strong>
        {summary.rejected && <p className="u-mt-2">{t('adm.import.rejectedNote')}</p>}
        {summary.counts.length > 0 && (
          <p className="u-mt-2">
            {summary.counts.map((c) => (
              <span key={c.key} style={{ marginInlineEnd: '1em' }}>
                {t(c.labelKey)}{': '}
                <span className="num">{formatNumber(locale, c.value)}</span>
              </span>
            ))}
          </p>
        )}
        {shown.length > 0 && (
          <ul className="u-mt-2" style={{ margin: 0, paddingInlineStart: '1.2em' }}>
            {shown.map((e, i) => (
              <li key={i} className="u-break-anywhere">
                {e.index === null
                  ? e.message
                  : t('adm.import.itemError', {
                    n: formatNumber(locale, e.index + 1), error: e.message,
                  })}
              </li>
            ))}
          </ul>
        )}
        {summary.errors.length > shown.length && (
          <p className="u-mt-2">
            {t('adm.import.errorMore', {
              count: formatNumber(locale, summary.errors.length - shown.length),
            })}
          </p>
        )}
      </div>
    </div>
  );
}

// --- Main panel ---------------------------------------------------------------
const MAX_FILE_BYTES = 2 * 1024 * 1024;

export function BulkImportPanel({ kind, onImported, apiFn = api as ApiFn }: {
  kind: BulkImportKind;
  onImported?: (summary: ImportSummary) => void;
  apiFn?: ApiFn;
}) {
  const { t, locale } = useApp();
  const hintId = useId();
  const aiSupported = aiImportSupported(kind);
  const [tab, setTab] = useState<'json' | 'ai'>('json');
  const [text, setText] = useState('');
  const [busy, setBusy] = useState<'preview' | 'import' | 'ai' | null>(null);
  const [error, setError] = useState<string>('');
  const [preview, setPreview] = useState<{ forText: string; summary: ImportSummary } | null>(null);
  const [result, setResult] = useState<ImportSummary | null>(null);
  const [password, setPassword] = useState('');
  const [stepUpNeeded, setStepUpNeeded] = useState(
    kind === 'payment-accounts' || kind === 'vouchers');
  const [aiText, setAiText] = useState('');
  const [aiDisabled, setAiDisabled] = useState(false);
  const [proposal, setProposal] = useState<AiProposal | null>(null);
  const [aiProgress, setAiProgress] = useState<AiImportProgress | null>(null);
  const [aiFailed, setAiFailed] = useState<
    { id: string | number; stale: boolean } | null>(null);
  const [aiCancelling, setAiCancelling] = useState(false);
  const aiAbortRef = useRef<AbortController | null>(null);
  const aiRunRef = useRef(false);
  // Leaving the panel stops local polling (the server job is untouched;
  // it stays visible in import history).
  useEffect(() => () => aiAbortRef.current?.abort(), []);
  const fileRef = useRef<HTMLInputElement>(null);

  const fail = useCallback((e: unknown) => {
    setError(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
  }, [t]);

  const doPreview = async (source: string) => {
    setBusy('preview'); setError(''); setResult(null);
    try {
      const summary = await runBulkImport(kind, source, true, apiFn);
      setPreview({ forText: source, summary });
    } catch (e) { fail(e); } finally { setBusy(null); }
  };

  const doImport = async (source: string) => {
    setBusy('import'); setError('');
    try {
      const summary = await runBulkImport(
        kind, source, false, apiFn, password || undefined);
      setResult(summary);
      setPassword('');
      if (!summary.rejected) onImported?.(summary);
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') {
        setStepUpNeeded(true);
        setError(t('error.stepUpRequired'));
      } else fail(e);
    } finally { setBusy(null); }
  };

  const passwordField = stepUpNeeded ? (
    <Field labelKey="auth.password" hintKey="adm.import.passwordHint">
      <input type="password" autoComplete="current-password" value={password}
        onChange={(e) => setPassword(e.target.value)} />
    </Field>
  ) : null;

  // One AI run at a time: submit/retry/resume all funnel through here,
  // so a double click can never start a second job.
  const runAiFlow = async (
    action: (opts: AiPollOptions) => Promise<AiProposal>,
    fallbackFailedId?: string | number,
  ) => {
    if (aiRunRef.current) return;
    aiRunRef.current = true;
    const controller = new AbortController();
    aiAbortRef.current = controller;
    setBusy('ai'); setError(''); setAiFailed(null); setAiProgress(null);
    try {
      setProposal(await action({
        signal: controller.signal, onProgress: setAiProgress,
      }));
      setPreview(null); setResult(null);
    } catch (e) {
      if (isAiNotConfigured(e)) setAiDisabled(true);
      else setError(aiErrorText(t, locale, e, aiText.length));
      const id = aiImportIdOf(e) ?? fallbackFailedId ?? null;
      if (id !== null && !isAiImportCancelled(e) && !isAiNotConfigured(e)) {
        setAiFailed({ id, stale: isAiImportStale(e) });
      }
    } finally {
      aiRunRef.current = false;
      aiAbortRef.current = null;
      setAiProgress(null); setAiCancelling(false); setBusy(null);
    }
  };

  const doAi = () => {
    if (busy !== null) return;
    void runAiFlow((opts) => runAiProposal(kind, aiText, apiFn, opts));
  };

  const retryAi = () => {
    if (!aiFailed || busy !== null) return;
    const { id, stale } = aiFailed;
    // Stale = still running server-side: resume polling, no new job.
    void runAiFlow(
      (opts) => (stale
        ? resumeAiProposal(id, apiFn, opts)
        : retryAiProposal(id, apiFn, opts)),
      id);
  };

  const cancelAi = async () => {
    const id = aiProgress?.importId;
    if (id === null || id === undefined || aiCancelling) return;
    setAiCancelling(true);
    try {
      await cancelAiImport(id, apiFn);
      aiAbortRef.current?.abort();
    } catch (e) {
      setError(aiErrorText(t, locale, e, aiText.length));
      setAiCancelling(false);
    }
  };

  const onFile = async (file: File | undefined) => {
    if (!file) return;
    if (file.size > MAX_FILE_BYTES) { setError(t('adm.import.fileTooLarge')); return; }
    try {
      setText(await file.text());
      setPreview(null); setResult(null); setError('');
    } catch { setError(t('adm.import.fileError')); }
  };

  const jsonPanel = (
    <div>
      <Field labelKey="adm.import.pasteLabel" hintKey="adm.import.pasteHint">
        <textarea value={text} rows={10} className="mono" spellCheck={false}
          aria-describedby={hintId}
          onChange={(e) => { setText(e.target.value); setResult(null); }} />
      </Field>
      <p id={hintId} className="u-text-2 u-small">{t('adm.import.hint')}</p>
      <div className="row-actions u-mt-3">
        <SampleJsonButton kind={kind} onUse={(sample) => {
          setText(sample); setPreview(null); setResult(null); setError('');
        }} />
        <label className="btn secondary small">
          <Icon name="upload" size={16} />{t('adm.import.file')}
          <input ref={fileRef} type="file" accept=".json,application/json" hidden
            aria-label={t('adm.import.file')}
            onChange={(e) => {
              void onFile(e.target.files?.[0]);
              e.target.value = '';
            }} />
        </label>
        <Button variant="secondary" size="sm" icon="eye" loading={busy === 'preview'}
          disabled={!text.trim() || busy !== null}
          onClick={() => void doPreview(text)}>
          {t('adm.import.preview')}
        </Button>
        <Button size="sm" icon="upload" loading={busy === 'import'}
          disabled={!text.trim() || busy !== null}
          onClick={() => void doImport(text)}>
          {t('adm.import.commit')}
        </Button>
      </div>
      {passwordField}
      {preview && preview.forText !== text && (
        <p className="u-text-2 u-small u-mt-3" role="status">{t('adm.import.stalePreview')}</p>
      )}
      {preview && preview.forText === text && (
        <SummaryView titleKey="adm.import.previewTitle" summary={preview.summary} />
      )}
    </div>
  );

  const aiPanel = (
    <div>
      <p className="u-text-2 u-small u-mb-4">{t('adm.import.aiHint')}</p>
      {aiDisabled && (
        <div className="alert warn u-mb-4" role="alert">
          <Icon name="alert" size={18} />{t('adm.import.aiNotConfigured')}
        </div>
      )}
      <Field labelKey="adm.import.aiTextLabel">
        <textarea value={aiText} rows={6} disabled={aiDisabled || busy === 'ai'}
          onChange={(e) => setAiText(e.target.value)} />
      </Field>
      <p className="u-text-2 u-small">
        {t('adm.import.aiChars', { count: formatNumber(locale, aiText.length) })}
      </p>
      {busy === 'ai' && (aiProgress ? (
        <AiImportProgressView progress={aiProgress} cancelling={aiCancelling}
          onCancel={() => void cancelAi()} />
      ) : (
        <div className="alert warn u-mt-3" role="status" aria-live="polite">
          <Icon name="sparkles" size={18} />{t('adm.import.aiWorking')}
        </div>
      ))}
      <div className="row-actions u-mt-3">
        <Button variant="secondary" size="sm" icon="sparkles" loading={busy === 'ai'}
          disabled={aiDisabled || !aiText.trim() || busy !== null}
          onClick={doAi}>
          {t('adm.import.aiGenerate')}
        </Button>
        {aiFailed && busy === null && (
          <Button variant="secondary" size="sm" icon="refresh"
            onClick={retryAi}>
            {t(aiFailed.stale
              ? 'adm.import.aiCheckAgain' : 'adm.import.aiRetry')}
          </Button>
        )}
      </div>
      {proposal && (
        <div className="u-mt-4">
          {proposal.importId !== null && (
            <p className="u-text-2 u-small">
              {t('adm.import.aiImportId')}{': '}
              <span className="mono">{String(proposal.importId)}</span>
            </p>
          )}
          <Field labelKey="adm.import.aiProposalLabel" hintKey="adm.import.aiProposalHint">
            <textarea value={proposal.proposalText} rows={10} className="mono"
              spellCheck={false}
              onChange={(e) => setProposal({ ...proposal, proposalText: e.target.value })} />
          </Field>
          <div className="row-actions u-mt-3">
            <Button variant="secondary" size="sm" icon="eye" loading={busy === 'preview'}
              disabled={!proposal.proposalText.trim() || busy !== null}
              onClick={() => void doPreview(proposal.proposalText)}>
              {t('adm.import.preview')}
            </Button>
            <Button size="sm" icon="check" loading={busy === 'import'}
              disabled={!proposal.proposalText.trim() || busy !== null}
              onClick={() => void doImport(proposal.proposalText)}>
              {t('adm.import.aiConfirm')}
            </Button>
          </div>
          {passwordField}
          {(proposal.summary.counts.length > 0 || proposal.summary.errors.length > 0) && (
            <SummaryView titleKey="adm.import.previewTitle" summary={proposal.summary} />
          )}
          {preview && preview.forText === proposal.proposalText && (
            <SummaryView titleKey="adm.import.previewTitle" summary={preview.summary} />
          )}
        </div>
      )}
    </div>
  );

  return (
    <div>
      {isSensitiveImportKind(kind) && (
        <div className="alert warn u-mb-4" role="status">
          <Icon name="alert" size={18} />{t('adm.import.sensitiveHint')}
        </div>
      )}
      {error && (
        <div className="alert error u-mb-4" role="alert">
          <Icon name="alert" size={18} />{error}
        </div>
      )}
      {aiSupported ? (
        <>
          <Tabs idPrefix={`adm-import-${kind}`} value={tab} onChange={setTab}
            ariaLabel={t('adm.import.title')}
            options={[
              { value: 'json' as const, label: t('adm.import.jsonTab'), icon: 'upload' as const },
              { value: 'ai' as const, label: t('adm.import.aiTab'), icon: 'sparkles' as const },
            ]} />
          <TabPanel idPrefix={`adm-import-${kind}`} value={tab} className="u-mt-4">
            {tab === 'json' ? jsonPanel : aiPanel}
          </TabPanel>
        </>
      ) : jsonPanel}
      {result && <SummaryView titleKey="adm.import.resultTitle" summary={result} />}
    </div>
  );
}

/** Import button + wide modal. Render only behind the section's manage
 *  permission (callers gate with can(...), same as the section itself). */
export function BulkImportButton({ kind, titleKey, onImported }: {
  kind: BulkImportKind; titleKey: MessageKey;
  onImported?: (summary: ImportSummary) => void;
}) {
  const { t } = useApp();
  const [open, setOpen] = useState(false);
  return (
    <>
      <Button variant="secondary" size="sm" icon="upload" onClick={() => setOpen(true)}>
        {t('adm.import.button')}
      </Button>
      <Modal open={open} onClose={() => setOpen(false)} titleKey={titleKey} wide>
        <h3 className="ds-panel-title u-mb-4">{t('adm.import.title')}</h3>
        {open && <BulkImportPanel kind={kind} onImported={onImported} />}
        <div className="u-row u-mt-4">
          <Button variant="ghost" onClick={() => setOpen(false)}>{t('common.close')}</Button>
        </div>
      </Modal>
    </>
  );
}
