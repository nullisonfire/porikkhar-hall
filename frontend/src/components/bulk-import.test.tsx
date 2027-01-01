// Universal bulk/AI import: pure payload+summary logic, mock-API flows
// (template fetch/fallback, preview, commit, AI proposal, ai_not_configured),
// sample copy/download, and SSR first-paint (bn/en, AI tab gating).
// No jsdom/testing-library in the toolchain — same approach as
// gates-exam.test.tsx: effects don't run, interactive paths are covered
// through the exported async helpers the panel calls.
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactNode } from 'react';
import { AppProvider } from '../context/AppContext';
import { loadCatalogues } from '../i18n/messages';
import { ApiError } from '../lib/api';
import {
  BULK_IMPORT_KINDS, BulkImportPanel, SampleJsonModal, aiErrorText,
  aiImportIdOf, aiImportSupported, buildImportBody, bulkImportPath,
  cancelAiImport, copyText, downloadJson, extractTemplate,
  fallbackTemplate, fetchSampleTemplate, isAiImportCancelled,
  isAiImportStale, isAiNotConfigured, parseImportText, pollAiImport,
  resumeAiProposal, retryAiImportBatch, retryAiProposal, runAiImportBatch,
  runAiProposal, runBulkImport, summarizeImportResult,
} from './bulk-import';
import type { AiImportProgress } from './bulk-import';
import type { BulkImportKind } from './bulk-import';

const store = new Map<string, string>();
function stubBrowser(lang = 'bn') {
  store.set('ph-lang', lang);
  const g = globalThis as Record<string, unknown>;
  g.localStorage = {
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => { store.set(k, v); },
    removeItem: (k: string) => { store.delete(k); },
  };
  g.sessionStorage = g.localStorage;
  g.window = {
    location: { pathname: '/admin', search: '' },
    matchMedia: () => ({ matches: false, addEventListener() {}, removeEventListener() {} }),
    addEventListener() {}, removeEventListener() {},
    history: { pushState() {} }, scrollTo() {},
    setTimeout, clearTimeout, setInterval, clearInterval,
  };
  Object.defineProperty(globalThis, 'navigator', {
    value: { onLine: true, hardwareConcurrency: 8 }, configurable: true,
  });
  g.document = { documentElement: { dataset: {}, lang }, title: '' };
}
const render = (node: ReactNode) =>
  renderToStaticMarkup(<AppProvider>{node}</AppProvider>);

beforeAll(async () => {
  stubBrowser();
  await loadCatalogues(['admin'], 'bn');
  await loadCatalogues(['admin'], 'en');
});

describe('kinds + AI gating', () => {
  it('covers every contract kind; AI excludes users/vouchers/payment-accounts', () => {
    expect(BULK_IMPORT_KINDS).toEqual([
      'taxonomy', 'tracks', 'levels', 'subjects', 'chapters', 'questions',
      'exams', 'plans', 'payment-accounts', 'vouchers', 'announcements',
      'canned-replies', 'email-templates', 'policies', 'users',
    ]);
    for (const kind of BULK_IMPORT_KINDS) {
      const excluded = ['users', 'vouchers', 'payment-accounts'].includes(kind);
      expect(aiImportSupported(kind)).toBe(!excluded);
    }
  });

  it('every kind has a parseable built-in fallback template', () => {
    for (const kind of BULK_IMPORT_KINDS) {
      const text = JSON.stringify(fallbackTemplate(kind));
      expect(parseImportText(text).ok).toBe(true);
    }
    // Questions fallback mirrors the server template: all five
    // canonical types, passage with mixed-type sub-questions.
    const questions = (fallbackTemplate('questions') as {
      questions: { type: string; questions?: { type: string }[] }[];
    }).questions;
    expect(questions.map((q) => q.type)).toEqual([
      'single_choice', 'multiple_choice', 'true_false', 'numeric', 'passage',
    ]);
    expect(questions[4].questions?.map((c) => c.type)).toEqual([
      'single_choice', 'multiple_choice', 'true_false', 'numeric',
    ]);
    // Complete keys: every supported question key is in the sample
    // (source/tags/image/sort/cascade), not just the body fields.
    const full = fallbackTemplate('questions') as {
      defaults: Record<string, unknown>;
      questions: Record<string, unknown>[];
    };
    expect(Object.keys(full.defaults)).toEqual(
      ['track_id', 'level_id', 'subject_id', 'chapter_id']);
    // Multi-chapter shape: no chapter default, chapter_id per
    // question spanning more than one chapter.
    expect(full.defaults.chapter_id).toBeNull();
    expect(new Set(full.questions.map((q) => q.chapter_id)).size).toBeGreaterThan(1);
    for (const q of full.questions) {
      for (const key of ['subject_id', 'chapter_id', 'subject_slug', 'chapter_slug',
        'track_id', 'level_id', 'source', 'tags', 'image_url',
        'image_attachment_id', 'sort_order']) {
        expect(q).toHaveProperty(key);
      }
    }
    const tax = fallbackTemplate('taxonomy') as {
      tracks: { levels: { subjects: { chapters: unknown[] }[] }[] }[];
    };
    expect(tax.tracks[0].levels[0].subjects[0].chapters).toHaveLength(1);
  });
});

describe('payload building', () => {
  it('wraps bare arrays, passes objects through, questions keep their key', () => {
    expect(buildImportBody('exams', [{ a: 1 }])).toEqual({ items: [{ a: 1 }] });
    expect(buildImportBody('questions', [{ a: 1 }])).toEqual({ questions: [{ a: 1 }] });
    expect(buildImportBody('taxonomy', { tracks: [] })).toEqual({ tracks: [] });
    expect(buildImportBody('plans', { items: [] }, 'secret'))
      .toEqual({ items: [], current_password: 'secret' });
    expect(bulkImportPath('questions')).toBe('/admin/questions/import');
    expect(bulkImportPath('questions', true)).toBe('/admin/questions/import/preview');
    expect(bulkImportPath('vouchers')).toBe('/admin/bulk-import/vouchers');
    expect(bulkImportPath('vouchers', true)).toBe('/admin/bulk-import/vouchers/preview');
  });

  it('questions: {items} converts to {questions}, defaults preserved', () => {
    const defaults = { track_id: 2, level_id: 5, subject_id: 9, chapter_id: 12 };
    expect(buildImportBody('questions', {
      items: [{ subject_id: 9 }], defaults,
    })).toEqual({ questions: [{ subject_id: 9 }], defaults });
    expect(buildImportBody('questions', {
      questions: [{ subject_id: 9 }], defaults,
    })).toEqual({ questions: [{ subject_id: 9 }], defaults });
    // Other kinds keep {items} as written.
    expect(buildImportBody('exams', { items: [{ a: 1 }] }))
      .toEqual({ items: [{ a: 1 }] });
  });

  it('questions preview/commit hit the question endpoints with defaults', async () => {
    const calls: [string, unknown][] = [];
    const apiFn = vi.fn(async (path: string, opts?: { body?: unknown }) => {
      calls.push([path, opts?.body]);
      return path.endsWith('/preview')
        ? { preview: true, total: 1, valid: 0, invalid: 1,
          errors: [{ index: 0, field: 'subject_id', message: 'outside level' }] }
        : { imported: 1, ids: [42] };
    });
    const text = JSON.stringify({
      items: [{ subject_id: 9, body_en: 'Q?' }],
      defaults: { track_id: 2, level_id: 5 },
    });
    const preview = await runBulkImport('questions', text, true, apiFn);
    const result = await runBulkImport('questions', text, false, apiFn);
    expect(calls.map((c) => c[0])).toEqual([
      '/admin/questions/import/preview', '/admin/questions/import',
    ]);
    expect(calls[0][1]).toEqual({
      questions: [{ subject_id: 9, body_en: 'Q?' }],
      defaults: { track_id: 2, level_id: 5 },
    });
    expect(calls[1][1]).toEqual(calls[0][1]);
    expect(preview.errors).toEqual([
      { index: 0, message: 'subject_id: outside level' }]);
    expect(result.counts.find((c) => c.key === 'imported')?.value).toBe(1);
  });

  it('rejects empty / invalid / scalar JSON before any request', async () => {
    const apiFn = vi.fn(async () => ({}));
    await expect(runBulkImport('exams', '  ', true, apiFn))
      .rejects.toMatchObject({ code: 'import_empty' });
    await expect(runBulkImport('exams', '{nope', false, apiFn))
      .rejects.toMatchObject({ code: 'import_invalid_json' });
    await expect(runBulkImport('exams', '42', false, apiFn))
      .rejects.toMatchObject({ code: 'import_invalid_json' });
    expect(apiFn).not.toHaveBeenCalled();
  });
});

describe('summary normalisation', () => {
  it('reads counts + per-index errors from nested envelopes', () => {
    const s = summarizeImportResult({
      data: {
        created: 3, updated: 1, skipped: 2,
        errors: [
          { index: 4, message: 'slug taken' },
          { index: 5, errors: { name_en: ['required'] } },
        ],
      },
    });
    expect(s.counts.map((c) => [c.key, c.value])).toEqual([
      ['created', 3], ['updated', 1], ['skipped', 2], ['errors', 2],
    ]);
    expect(s.errors).toEqual([
      { index: 4, message: 'slug taken' },
      { index: 5, message: 'name_en: required' },
    ]);
  });

  it('reads preview counts and index-keyed error maps', () => {
    const s = summarizeImportResult({
      summary: { total: 5, valid: 4, invalid: 1 },
      errors: { 'items.2': ['bad mode'] },
    });
    expect(s.counts.map((c) => c.key)).toEqual(['valid', 'invalid', 'total']);
    expect(s.errors).toEqual([{ index: 2, message: 'bad mode' }]);
  });
});

describe('mock-API flows', () => {
  it('preview then commit hit the contract endpoints with the same body', async () => {
    const calls: [string, unknown][] = [];
    const apiFn = vi.fn(async (path: string, opts?: { body?: unknown }) => {
      calls.push([path, opts?.body]);
      return path.endsWith('/preview')
        ? { total: 2, valid: 2, invalid: 0 }
        : { created: 2, updated: 0, skipped: 0, errors: [] };
    });
    const text = '[{"title_en":"A"},{"title_en":"B"}]';
    const preview = await runBulkImport('exams', text, true, apiFn);
    const result = await runBulkImport('exams', text, false, apiFn);
    expect(calls.map((c) => c[0])).toEqual([
      '/admin/bulk-import/exams/preview', '/admin/bulk-import/exams',
    ]);
    expect(calls[0][1]).toEqual({ items: [{ title_en: 'A' }, { title_en: 'B' }] });
    expect(preview.counts.find((c) => c.key === 'valid')?.value).toBe(2);
    expect(result.counts.find((c) => c.key === 'created')?.value).toBe(2);
  });

  it('sample template: server wins, failure/empty falls back to built-in', async () => {
    const server = await fetchSampleTemplate('plans', async () => ({
      template: { items: [{ name_en: 'From server' }] },
      notes_en: 'Upsert by slug.', notes_bn: 'slug দিয়ে আপসার্ট।',
    }));
    expect(server.source).toBe('server');
    expect(server.text).toContain('From server');
    expect(server.notesEn).toBe('Upsert by slug.');

    const down = await fetchSampleTemplate('plans', async () => {
      throw new ApiError('not_found', 'error.notFound', 404);
    });
    expect(down.source).toBe('fallback');
    expect(JSON.parse(down.text)).toEqual(fallbackTemplate('plans'));

    const empty = await fetchSampleTemplate('users', async () => ({}));
    expect(empty.source).toBe('fallback');
    expect(extractTemplate({ data: '{"items":[]}' })).toEqual({ items: [] });
  });

  it('AI proposal: object and JSON-string proposals become editable JSON', async () => {
    const seen: [string, unknown][] = [];
    const apiFn = vi.fn(async (path: string, opts?: { body?: unknown }) => {
      seen.push([path, opts?.body]);
      return { import_id: 7, proposal: { items: [{ title_en: 'Draft' }] } };
    });
    const p = await runAiProposal('exams', 'make an exam', apiFn);
    expect(seen).toEqual([['/admin/ai-import/exams', { text: 'make an exam' }]]);
    expect(p.importId).toBe(7);
    expect(JSON.parse(p.proposalText)).toEqual({ items: [{ title_en: 'Draft' }] });

    const strung = await runAiProposal('announcements', 'hi', async () => ({
      import_id: 'abc', proposal: '[{"title_en":"X"}]',
    }));
    expect(JSON.parse(strung.proposalText)).toEqual([{ title_en: 'X' }]);

    // Confirming the proposal commits through the bulk endpoint as-is
    // (unknown top-level fields like import_id are rejected server-side).
    const commit = vi.fn(async () => ({ created: 1 }));
    await runBulkImport('exams', p.proposalText, false, commit);
    expect(commit).toHaveBeenCalledWith('/admin/bulk-import/exams', {
      method: 'POST',
      body: { items: [{ title_en: 'Draft' }] },
    });
  });

  it('commit 422 summary surfaces as rejected (zero writes), step-up password rides along', async () => {
    const body = {
      kind: 'vouchers', preview: false, created: 1, updated: 0, skipped: 0,
      errors: [{ index: 0, field: 'code', message: 'Unknown field.' }],
      ids: [], import_batch_id: null,
    };
    const apiFn = vi.fn(async () => {
      throw new ApiError('validation_failed', 'error.validation', 422,
        undefined, undefined, body);
    });
    const s = await runBulkImport('vouchers', '{"items":[{}]}', false, apiFn, 'pw');
    expect(s.rejected).toBe(true);
    expect(s.errors).toEqual([{ index: 0, message: 'code: Unknown field.' }]);
    expect(apiFn).toHaveBeenCalledWith('/admin/bulk-import/vouchers', {
      method: 'POST', body: { items: [{}], current_password: 'pw' },
    });
    // Envelope errors (index -1) render without an item number.
    expect(summarizeImportResult({
      errors: [{ index: -1, field: 'items', message: 'Provide items.' }],
    }).errors).toEqual([{ index: null, message: 'items: Provide items.' }]);
  });

  it('ai_not_configured is typed and recognised (JSON path unaffected)', async () => {
    const err = new ApiError('ai_not_configured', 'adm.import.aiNotConfigured', 503);
    await expect(runAiProposal('exams', 'x', async () => { throw err; }))
      .rejects.toBe(err);
    expect(isAiNotConfigured(err)).toBe(true);
    expect(isAiNotConfigured(new ApiError('forbidden', 'error.forbidden', 403)))
      .toBe(false);
  });
});

describe('async AI import polling', () => {
  const instant = async () => undefined;
  const batch = (status: string, extra: Record<string, unknown> = {}) => ({
    import_batch: { id: 9, status, progress: 0, ...extra },
  });

  it('submit 202 queued -> processing -> pending, progress reported, no AI timeout', async () => {
    const calls: [string, unknown][] = [];
    const queue = [
      { import_id: 9, status_url: '/api/admin/imports/9',
        import_batch: { id: 9, status: 'queued', progress: 0 } },
      batch('processing', { progress: 40 }),
      batch('pending', {
        progress: 100,
        proposal: { items: [{ title_en: 'Draft' }] },
        meta: { counts: { valid: 1, invalid: 0 }, errors: [] },
      }),
    ];
    const apiFn = vi.fn(async (path: string, opts?: unknown) => {
      calls.push([path, opts]);
      return queue.shift();
    });
    const seen: [string, number][] = [];
    const sleeps: number[] = [];
    const p = await runAiProposal('exams', 'make an exam', apiFn, {
      sleep: async (ms) => { sleeps.push(ms); },
      onProgress: (pr: AiImportProgress) => seen.push([pr.status, pr.progress]),
    });
    expect(calls.map((c) => c[0])).toEqual([
      '/admin/ai-import/exams', '/admin/imports/9', '/admin/imports/9',
    ]);
    // Normal submit timeout: no timeoutMs override rides along.
    expect(calls[0][1]).toEqual({
      method: 'POST', body: { text: 'make an exam' },
    });
    expect(sleeps).toEqual([2500, 2500]);
    expect(seen).toEqual([['queued', 0], ['processing', 40], ['pending', 100]]);
    expect(p.importId).toBe(9);
    expect(JSON.parse(p.proposalText)).toEqual({ items: [{ title_en: 'Draft' }] });
    expect(p.summary.counts.find((c) => c.key === 'valid')?.value).toBe(1);
  });

  it('failed batch -> typed error with bn/en meta message; retry re-queues to ready', async () => {
    const failed = batch('failed', {
      progress: 60,
      meta: {
        error_code: 'ai_rate_limited',
        message_bn: 'সীমা শেষ।', message_en: 'Limit reached.',
        counts: {}, errors: [],
      },
    });
    const apiFn = vi.fn(async (path: string) =>
      path.endsWith('/ai-import/exams')
        ? { import_id: 9, import_batch: { id: 9, status: 'queued', progress: 0 } }
        : failed);
    const err = await runAiProposal('exams', 'x', apiFn, { sleep: instant })
      .catch((e: unknown) => e);
    expect(err).toBeInstanceOf(ApiError);
    expect((err as ApiError).code).toBe('ai_rate_limited');
    expect(aiImportIdOf(err)).toBe(9);
    const t = (key: string) => key;
    expect(aiErrorText(t as never, 'bn', err)).toBe('সীমা শেষ।');
    expect(aiErrorText(t as never, 'en', err)).toBe('Limit reached.');

    const retryCalls: string[] = [];
    const retryQueue = [
      { import_id: 9, import_batch: { id: 9, status: 'queued', progress: 0 } },
      batch('pending_review', { progress: 100, proposal: { items: [] } }),
    ];
    const retryFn = vi.fn(async (path: string) => {
      retryCalls.push(path);
      return retryQueue.shift();
    });
    const p = await retryAiProposal(9, retryFn, { sleep: instant });
    expect(retryCalls).toEqual(['/admin/imports/9/retry', '/admin/imports/9']);
    expect(JSON.parse(p.proposalText)).toEqual({ items: [] });
  });

  it('cancel posts to the cancel endpoint; cancelled poll + local abort reject typed', async () => {
    const calls: [string, unknown][] = [];
    const cancelFn = vi.fn(async (path: string, opts?: unknown) => {
      calls.push([path, opts]);
      return batch('cancelled');
    });
    const cancelled = await cancelAiImport(9, cancelFn);
    expect(calls).toEqual([['/admin/imports/9/cancel',
      { method: 'POST', body: {} }]]);
    expect(cancelled.status).toBe('cancelled');

    const pollFn = vi.fn(async () => batch('cancelled'));
    const err = await pollAiImport(9, pollFn, { sleep: instant })
      .catch((e: unknown) => e);
    expect(isAiImportCancelled(err)).toBe(true);
    expect(aiImportIdOf(err)).toBe(9);

    const controller = new AbortController();
    controller.abort();
    await expect(pollAiImport(9, pollFn,
      { sleep: instant, signal: controller.signal }))
      .rejects.toMatchObject({ code: 'ai_import_cancelled' });
    expect(pollFn).toHaveBeenCalledTimes(1);
  });

  it('stale after the wait budget; resume polls again without a new job', async () => {
    const apiFn = vi.fn(async () => batch('processing', { progress: 10 }));
    const err = await pollAiImport(9, apiFn, { sleep: instant, maxWaitMs: 0 })
      .catch((e: unknown) => e);
    expect(isAiImportStale(err)).toBe(true);
    expect(aiImportIdOf(err)).toBe(9);
    expect(apiFn).not.toHaveBeenCalled();

    const readyFn = vi.fn(async () => batch('pending', {
      progress: 100, proposal: '{"items":[{"title_en":"Late"}]}',
    }));
    const p = await resumeAiProposal(9, readyFn, { sleep: instant });
    expect(JSON.parse(p.proposalText)).toEqual({ items: [{ title_en: 'Late' }] });
  });

  it('transient poll failures keep polling until ready', async () => {
    let polls = 0;
    const apiFn = vi.fn(async (path: string) => {
      if (path.endsWith('/ai-import/exams')) {
        return { import_id: 9, import_batch: { id: 9, status: 'queued', progress: 0 } };
      }
      polls += 1;
      if (polls === 1) throw new ApiError('http.503', 'error.server', 503);
      return batch('pending', { progress: 100, proposal: { items: [] } });
    });
    const p = await runAiProposal('exams', 'x', apiFn, { sleep: instant });
    expect(p.importId).toBe(9);
    expect(polls).toBe(2);
  });

  it('questions batch: queued -> pending_review carries draft_questions; retry works', async () => {
    const queue = [
      { import_id: 9, import_batch: { id: 9, status: 'queued', progress: 0 } },
      batch('processing', { progress: 55 }),
      batch('pending_review', {
        progress: 100, draft_questions: [{ body_en: 'Q?' }],
      }),
    ];
    const apiFn = vi.fn(async () => queue.shift());
    const seen: string[] = [];
    const ready = await runAiImportBatch('/admin/questions/ai-import',
      { subject_id: 3, text: 'notes', count: 5 }, apiFn, {
        sleep: instant,
        onProgress: (pr) => seen.push(pr.status),
      });
    expect(seen).toEqual(['queued', 'processing', 'pending_review']);
    expect(ready.id).toBe(9);
    expect(ready.draft_questions).toEqual([{ body_en: 'Q?' }]);

    const retryQueue = [
      { import_id: 9, import_batch: { id: 9, status: 'queued', progress: 0 } },
      batch('pending_review', { progress: 100, draft_questions: [] }),
    ];
    const retried = await retryAiImportBatch(9,
      vi.fn(async () => retryQueue.shift()), { sleep: instant });
    expect(retried.status).toBe('pending_review');
  });
});

describe('sample copy / download', () => {
  it('copyText uses the injected writer and reports failure honestly', async () => {
    const written: string[] = [];
    await expect(copyText('{"a":1}', async (t) => { written.push(t); }))
      .resolves.toBe(true);
    expect(written).toEqual(['{"a":1}']);
    await expect(copyText('x', async () => { throw new Error('denied'); }))
      .resolves.toBe(false);
  });

  it('downloadJson saves a .json blob under the given filename', () => {
    const clicks: { href: string; download: string }[] = [];
    const g = globalThis as Record<string, unknown>;
    const prevDocument = g.document;
    const prevCreate = URL.createObjectURL;
    const prevRevoke = URL.revokeObjectURL;
    URL.createObjectURL = vi.fn(() => 'blob:sample');
    URL.revokeObjectURL = vi.fn();
    g.document = {
      createElement: () => ({
        href: '', download: '',
        click(this: { href: string; download: string }) {
          clicks.push({ href: this.href, download: this.download });
        },
      }),
    };
    try {
      downloadJson('exams-sample.json', '{"items":[]}');
    } finally {
      g.document = prevDocument;
      URL.createObjectURL = prevCreate;
      URL.revokeObjectURL = prevRevoke;
    }
    expect(clicks).toEqual([{ href: 'blob:sample', download: 'exams-sample.json' }]);
  });
});

describe('first paint (SSR, bn/en)', () => {
  it('AI-supported kind shows JSON + AI tabs, sample, preview, import (bn)', () => {
    stubBrowser('bn');
    const html = render(<BulkImportPanel kind="exams" />);
    expect(html).toContain('role="tablist"');
    expect(html).toContain('JSON আমদানি');
    expect(html).toContain('AI আমদানি');
    expect(html).toContain('নমুনা JSON');
    expect(html).toContain('প্রিভিউ (ড্রাই-রান)');
    expect(html).toContain('আমদানি সম্পন্ন করুন');
    expect(html).toContain('accept=".json,application/json"');
  });

  it('sensitive kind has no AI tab and shows the caution note (en)', () => {
    stubBrowser('en');
    const html = render(<BulkImportPanel kind="users" />);
    expect(html).not.toContain('role="tablist"');
    expect(html).not.toContain('Generate AI proposal');
    expect(html).toContain('Sensitive data');
    expect(html).toContain('Sample JSON');
    expect(html).toContain('Preview (dry-run)');
    stubBrowser('bn');
  });

  it('sample modal renders formatted JSON region + copy/download actions', () => {
    stubBrowser('en');
    const html = render(
      <SampleJsonModal kind={'plans' as BulkImportKind} open onClose={() => undefined} />);
    expect(html).toContain('role="dialog"');
    expect(html).toContain('Sample JSON');
    expect(html).toContain('Copy');
    expect(html).toContain('Download JSON');
    stubBrowser('bn');
  });
});
