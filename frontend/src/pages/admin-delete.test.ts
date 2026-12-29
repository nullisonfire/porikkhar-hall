// Delete-result toast mapping (AdminShared): an in-use row the server
// archives/deactivates ({archived:true, deleted:false}) must NEVER toast
// "Deleted" — it toasts the localized deactivated-in-use message + counts.
import { describe, expect, it } from 'vitest';
import {
  UNARCHIVE_STATUS, bulkDeleteSummary, canForceDelete, deleteErrorMessage,
  deleteResultToast, formatUsage, hasUsage, hasUsageData, isArchivedRow,
  unarchivePayload, usageEntries,
} from './AdminShared';
import { ApiError } from '../lib/api';
import { bnCore } from '../i18n/messages';
import { enCore } from '../i18n/en-core';
import { bnAdmin } from '../i18n/slice-admin';
import { enAdmin } from '../i18n/slice-admin-en';
import type { Locale, MessageKey } from '../i18n/messages';

const dicts: Record<Locale, Record<string, string>> = {
  bn: { ...bnCore, ...bnAdmin },
  en: { ...enCore, ...enAdmin },
};
const tFor = (locale: Locale) => (
  key: MessageKey, params: Record<string, string | number> = {},
): string => (dicts[locale][key] ?? key).replace(
  /\{(\w+)\}/g, (_, name: string) => (name in params ? String(params[name]) : `{${name}}`),
);

const ARCHIVED = {
  status: 'ok', archived: true, deleted: false,
  message_en: 'In use, so it was deactivated instead of deleted.',
  message_bn: 'ব্যবহৃত হওয়ায় মুছে না ফেলে নিষ্ক্রিয় করা হয়েছে।',
  usage: { levels: 2, subjects: 0, chapters: 3, questions: 14, attempted_questions: 5 },
};

describe('deleteResultToast: archived is never "deleted"', () => {
  it('bn: warning toast with the Bangla server message + counts', () => {
    const out = deleteResultToast(ARCHIVED, 'bn', tFor('bn'));
    expect(out.archived).toBe(true);
    expect(out.tone).toBe('warning');
    expect(out.message).toContain(ARCHIVED.message_bn);
    expect(out.message).not.toBe(bnCore['common.deletedOk']);
    // Counts appended, localized label + Bangla numerals, zeros omitted.
    expect(out.message).toContain('১৪');
    expect(out.message).not.toContain('Subjects');
    expect(out.usage.find((e) => e.key === 'questions')?.count).toBe(14);
  });

  it('en: warning toast with the English server message + counts', () => {
    const out = deleteResultToast(ARCHIVED, 'en', tFor('en'));
    expect(out.archived).toBe(true);
    expect(out.tone).toBe('warning');
    expect(out.message).toContain(ARCHIVED.message_en);
    expect(out.message).toContain('Questions: 14');
    expect(out.message).toContain('Attempted questions: 5');
    expect(out.message).not.toContain('Subjects: 0');
    expect(out.message).not.toMatch(/^Deleted/);
  });

  it('archived without a server message falls back to deactivated-in-use (bn+en)', () => {
    for (const locale of ['bn', 'en'] as Locale[]) {
      const out = deleteResultToast(
        { archived: true, deleted: false, usage: { exams: 1 } }, locale, tFor(locale));
      expect(out.tone).toBe('warning');
      expect(out.message).toContain(bnAdmin['adm.delete.deactivatedInUse'] && locale === 'bn'
        ? bnAdmin['adm.delete.deactivatedInUse'] : enAdmin['adm.delete.deactivatedInUse']);
      expect(out.message).not.toBe(dicts[locale]['common.deletedOk']);
    }
  });

  it('archived with a lying "Deleted" server message still toasts deactivated', () => {
    const en = deleteResultToast(
      { archived: true, deleted: false, message_en: 'Deleted.' }, 'en', tFor('en'));
    expect(en.message).toBe(enAdmin['adm.delete.deactivatedInUse']);
    const bn = deleteResultToast(
      { archived: true, deleted: false, message_bn: bnCore['common.deletedOk'] },
      'bn', tFor('bn'));
    expect(bn.message).toBe(bnAdmin['adm.delete.deactivatedInUse']);
  });

  it('deleted:false alone (no archived flag) is still archived', () => {
    const out = deleteResultToast({ deleted: false }, 'en', tFor('en'));
    expect(out.archived).toBe(true);
    expect(out.tone).toBe('warning');
  });

  it('nested data payload and raw-JSON message are handled, never raw JSON', () => {
    const nested = deleteResultToast({ data: ARCHIVED }, 'en', tFor('en'));
    expect(nested.archived).toBe(true);
    expect(nested.message).toContain('Questions: 14');
    const raw = deleteResultToast(
      { archived: true, deleted: false, message_en: '{"archived":true}' },
      'en', tFor('en'));
    expect(raw.message).toBe(enAdmin['adm.delete.deactivatedInUse']);
    expect(raw.message).not.toContain('{');
  });
});

describe('deleteResultToast: actually deleted', () => {
  it('deleted:true -> success with localized server message', () => {
    const out = deleteResultToast(
      { deleted: true, message_en: 'Exam deleted.', message_bn: 'পরীক্ষা মুছে ফেলা হয়েছে।' },
      'bn', tFor('bn'));
    expect(out).toMatchObject({ archived: false, tone: 'success' });
    expect(out.message).toBe('পরীক্ষা মুছে ফেলা হয়েছে।');
  });

  it('no flags / empty body (204) -> success Deleted fallback', () => {
    expect(deleteResultToast(undefined, 'en', tFor('en')).message)
      .toBe(enCore['common.deletedOk']);
    expect(deleteResultToast({ status: 'ok' }, 'bn', tFor('bn')).tone).toBe('success');
  });

  it('explicit success key wins (force delete / session revoke)', () => {
    const out = deleteResultToast(
      { deleted: true, message_en: 'Deleted.' }, 'en', tFor('en'),
      'adm.delete.forceDone');
    expect(out.message).toBe(enAdmin['adm.delete.forceDone']);
  });
});

describe('bulkDeleteSummary', () => {
  it('mixed deleted + archived reports both, warning tone', () => {
    const out = bulkDeleteSummary({ deleted: 2, archived: 3, failed: 0 }, tFor('en'));
    expect(out.tone).toBe('warning');
    expect(out.message).toContain('2 deleted');
    expect(out.message).toContain('3 deactivated/archived');
  });
  it('all archived never claims deleted; failures turn danger', () => {
    const out = bulkDeleteSummary({ deleted: 0, archived: 2, failed: 1 }, tFor('bn'));
    expect(out.tone).toBe('danger');
    expect(out.message).toContain('নিষ্ক্রিয়/আর্কাইভ');
    expect(out.message).toContain('ব্যর্থ');
  });
  it('all deleted is a plain success', () => {
    expect(bulkDeleteSummary({ deleted: 4, archived: 0, failed: 0 }, tFor('en')))
      .toEqual({ message: '4 deleted', tone: 'success' });
  });
});

describe('usage counts', () => {
  it('reads usage/counts bags and flat *_count, known keys only', () => {
    expect(usageEntries({ counts: { subjects: 2, bogus: 9 } }))
      .toEqual([{ key: 'subjects', labelKey: 'admin.subjects', count: 2 }]);
    expect(usageEntries({ questions_count: 7 })[0].count).toBe(7);
    expect(hasUsage({ usage: { questions: 0 } })).toBe(false);
    expect(hasUsage({ usage: { questions: 1 } })).toBe(true);
    expect(formatUsage({ usage: { levels: 0, exams: 2 } }, 'en', tFor('en')))
      .toBe(`${enAdmin['adm.usage.exams']}: 2`);
  });
});

describe('deleteErrorMessage', () => {
  it('force-delete codes and step-up localize (bn+en), never raw', () => {
    const blocked = new ApiError('force_delete_blocked_attempted', 'error.unknown', 409);
    expect(deleteErrorMessage(blocked, tFor('en')))
      .toBe(enAdmin['adm.delete.forceBlockedAttempted']);
    expect(deleteErrorMessage(blocked, tFor('bn')))
      .toBe(bnAdmin['adm.delete.forceBlockedAttempted']);
    expect(deleteErrorMessage(
      new ApiError('force_delete_forbidden', 'error.forbidden', 403), tFor('en')))
      .toBe(enAdmin['adm.delete.forceForbidden']);
    expect(deleteErrorMessage(
      new ApiError('step_up_required', 'error.stepUpRequired', 403), tFor('en')))
      .toBe(enAdmin['error.stepUpRequired']);
    expect(deleteErrorMessage(new Error('boom {json}'), tFor('en')))
      .toBe(enCore['common.error.body']);
  });

  it('new delete keys exist in both admin catalogues', () => {
    for (const key of [
      'adm.delete.deactivatedInUse', 'adm.delete.force', 'adm.delete.forceWarning',
      'adm.delete.forceBlockedAttempted', 'adm.delete.forceForbidden',
      'adm.delete.reactivated', 'adm.tax.deleteInUseConfirm', 'adm.tax.usage',
    ] as const) {
      expect(bnAdmin[key].trim(), `bn ${key}`).not.toBe('');
      expect(enAdmin[key].trim(), `en ${key}`).not.toBe('');
    }
  });
});

describe('question force-delete gating + unarchive', () => {
  it('force delete is root-only: non-root never sees it', () => {
    expect(canForceDelete(true)).toBe(true);
    expect(canForceDelete(false)).toBe(false);
  });

  it('only archived questions get Unarchive; it republishes', () => {
    expect(isArchivedRow({ status: 'archived' })).toBe(true);
    for (const status of ['draft', 'published', 'active', 'inactive', undefined]) {
      expect(isArchivedRow({ status })).toBe(false);
    }
    expect(isArchivedRow(null)).toBe(false);
    expect(UNARCHIVE_STATUS).toBe('published');
    expect(unarchivePayload()).toEqual({ status: 'published' });
  });

  it('question usage: usage/counts bags, *_count and flat attempts', () => {
    expect(usageEntries({ usage: { attempts: 12, exams: 3 } })
      .map((e) => [e.key, e.count])).toEqual([['exams', 3], ['attempts', 12]]);
    expect(usageEntries({ counts: { attempt_questions: 4 } })[0])
      .toMatchObject({ key: 'attempt_questions', count: 4 });
    expect(usageEntries({ attempts_count: 7 })[0].count).toBe(7);
    expect(usageEntries({ attempts: 9 })[0].count).toBe(9);
    expect(formatUsage({ attempts: 9, exams_count: 2 }, 'en', tFor('en')))
      .toContain('9');
    // No usage fields on the row -> nothing shown, never invented zeros;
    // a relation array named like a usage key is not a count.
    expect(hasUsageData({ status: 'archived' })).toBe(false);
    expect(hasUsageData({ exams: [{ id: 1 }] })).toBe(false);
    expect(hasUsage({ attempts: 0 })).toBe(false);
  });

  it('archived question delete result toasts warning + attempt count', () => {
    const out = deleteResultToast({
      archived: true, deleted: false,
      message_en: 'Question was attempted, so it was archived instead of deleted.',
      message_bn: 'প্রশ্নটি ব্যবহৃত হওয়ায় মুছে না ফেলে আর্কাইভ করা হয়েছে।',
      usage: { attempts: 12, exams: 3 },
    }, 'en', tFor('en'));
    expect(out).toMatchObject({ archived: true, tone: 'warning' });
    expect(out.message).toContain('archived instead of deleted');
    expect(out.message).toContain('12');
    expect(out.message).not.toMatch(/^Deleted/);
  });

  it('new question keys exist in both admin catalogues', () => {
    for (const key of [
      'adm.q.unarchive', 'adm.q.unarchived', 'adm.q.deleteInUseConfirm',
      'adm.delete.usageUnknown',
    ] as const) {
      expect(bnAdmin[key].trim(), `bn ${key}`).not.toBe('');
      expect(enAdmin[key].trim(), `en ${key}`).not.toBe('');
    }
    expect(enAdmin['adm.q.deleteInUseConfirm']).toContain('{usage}');
    expect(bnAdmin['adm.q.deleteInUseConfirm']).toContain('{usage}');
  });
});
