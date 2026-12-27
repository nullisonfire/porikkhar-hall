import { describe, expect, it } from 'vitest';
import {
  assembleCatalog, autosavePayload, mapAttempt, mapMe, mapResult, parseRelayFrame,
} from './contract';
import type { RawAttempt } from './contract';

const rawAttempt: RawAttempt = {
  id: 7, mode: 'adhoc', status: 'in_progress',
  started_at: '2026-12-27T10:00:00Z', deadline_at: '2026-12-27T10:20:00Z',
  server_now: '2026-12-27T10:01:00Z',
  questions: [{
    id: 11, position: 1, marks: 1, body_bn: 'প্রশ্ন?', body_en: 'Question?',
    options: [
      { id: 101, body_bn: 'ক', body_en: 'A' },
      { id: 102, body_bn: 'খ', body_en: 'B' },
    ],
    selected_option_ids: [102], flagged: true,
  }],
};

describe('contract adapters', () => {
  it('maps /auth/me permissions out of the user object', () => {
    const me = mapMe({ user: { id: 1, name: 'A', email: 'a@b.c', role: 'admin', permissions: ['manage_exams'] } });
    expect(me.permissions).toEqual(['manage_exams']);
    expect(me.user.name).toBe('A');
    expect(mapMe({ user: { id: 2, name: 'S', email: 's@b.c', role: 'student' } }).permissions).toEqual([]);
  });

  it('assembles nested catalog from flat listings', () => {
    const tracks = assembleCatalog(
      [{ id: 1, name_bn: 'স্কুল', name_en: 'School' }],
      [{ id: 5, track_id: 1, name_bn: 'নবম', name_en: 'Class 9', is_free: true }],
      [{ id: 9, level_id: 5, name_bn: 'গণিত', name_en: 'Math' },
       { id: 10, level_id: 99, name_bn: 'অন্য', name_en: 'Other' }],
    );
    expect(tracks[0].levels.map((l) => l.id)).toEqual([5]);
    expect(tracks[0].subjects?.map((s) => s.id)).toEqual([9]);
  });

  it('maps attempt: adhoc->exam, bn text, answers and flags restored', () => {
    const attempt = mapAttempt(rawAttempt, 'bn');
    expect(attempt.mode).toBe('exam');
    expect(attempt.questions[0].text).toBe('প্রশ্ন?');
    expect(attempt.questions[0].options[0].text).toBe('ক');
    expect(attempt.answers).toEqual({ '11': '102' });
    expect(attempt.flagged).toEqual(['11']);
    expect(mapAttempt(rawAttempt, 'en').questions[0].text).toBe('Question?');
  });

  it('maps graded attempt to result with review', () => {
    const graded: RawAttempt = {
      ...rawAttempt, status: 'graded', score: 0, max_score: 1,
      correct_count: 0, wrong_count: 1, skipped_count: 0,
      questions: [{
        ...rawAttempt.questions[0], correct_option_ids: [101],
        explanation_bn: 'কারণ', awarded_marks: 0,
      }],
    };
    const result = mapResult(graded, 'bn');
    expect(result).toMatchObject({ attempt_id: 7, score: 0, total_marks: 1, wrong: 1 });
    expect(result.review[0].correct_option_id).toBe(101);
    expect(result.review[0].selected_option_id).toBe(102);
    expect(result.review[0].explanation).toBe('কারণ');
  });

  it('builds autosave answer array', () => {
    expect(autosavePayload([11, 12], { '11': '102' }, new Set(['12']))).toEqual({
      answers: [
        { question_id: 11, selected_option_ids: [102], flagged: false },
        { question_id: 12, selected_option_ids: [], flagged: true },
      ],
    });
  });

  it('parses relay message.created frames and ignores presence frames', () => {
    const msg = parseRelayFrame(
      { type: 'message.created', message: { id: 3, conversation_id: 2, sender_id: 9, body: 'hi', created_at: 'x' } },
      1,
    );
    expect(msg).toMatchObject({ id: 3, sender: 'staff', body: 'hi' });
    expect(parseRelayFrame({ type: 'presence.snapshot' }, 1)).toBeNull();
  });
});
