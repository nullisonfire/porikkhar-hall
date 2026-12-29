// Question import defaults + editor cascade prefill (pure helpers).
// Regression: picked track/level used to be dropped from the import
// request, and the editor opened with track/level unselected.
import { describe, expect, it } from 'vitest';
import {
  buildQuestionImportBody, cascadeFromQuestion, questionImportDefaults,
  questionImportErrors,
} from './question-import';
import { ApiError } from './api';

describe('buildQuestionImportBody', () => {
  it('sends picked track/level/subject/chapter as defaults, items untouched', () => {
    const items = [{ subject_id: 9, chapter_id: 12, body_en: 'Q?' }];
    const body = buildQuestionImportBody(
      { track_id: '2', level_id: '5', subject_id: '9', chapter_id: '12' }, items);
    expect(body).toEqual({
      questions: items,
      defaults: { track_id: 2, level_id: 5, subject_id: 9, chapter_id: 12 },
    });
    // Items are not mutated client-side; the server applies defaults.
    expect(items).toEqual([{ subject_id: 9, chapter_id: 12, body_en: 'Q?' }]);
  });

  it('omits unpicked fields; track/level-only selection still travels', () => {
    expect(buildQuestionImportBody(
      { track_id: '2', level_id: '5', subject_id: '', chapter_id: '' },
      [{ subject_id: 9 }],
    )).toEqual({
      questions: [{ subject_id: 9 }],
      defaults: { track_id: 2, level_id: 5 },
    });
    expect(questionImportDefaults(
      { track_id: '', level_id: '', subject_id: '', chapter_id: '' },
    )).toEqual({});
  });

  it('keeps pasted defaults as base, picker selection wins per field', () => {
    expect(buildQuestionImportBody(
      { track_id: '3', level_id: '', subject_id: '', chapter_id: '' },
      [],
      { track_id: 1, level_id: 4, subject_id: 9 },
    ).defaults).toEqual({ track_id: 3, level_id: 4, subject_id: 9 });
  });
});

describe('cascadeFromQuestion', () => {
  const subjects = [{ id: 9, level_id: 5 }, { id: 10, level_id: 6 }];
  const levels = [{ id: 5, track_id: 2 }, { id: 6, track_id: 3 }];

  it('prefills from serializer track_id/level_id', () => {
    expect(cascadeFromQuestion(
      { track_id: 2, level_id: 5, subject_id: 9, chapter_id: 12 },
      subjects, levels,
    )).toEqual({
      track_id: '2', level_id: '5', subject_id: '9', chapter_id: '12',
    });
  });

  it('derives level from subject and track from level when absent', () => {
    expect(cascadeFromQuestion(
      { subject_id: 10, chapter_id: null }, subjects, levels,
    )).toEqual({
      track_id: '3', level_id: '6', subject_id: '10', chapter_id: '',
    });
  });

  it('async options: blank before load, filled on re-run', () => {
    const row = { subject_id: 9, chapter_id: 12 };
    expect(cascadeFromQuestion(row, [], [])).toEqual({
      track_id: '', level_id: '', subject_id: '9', chapter_id: '12',
    });
    expect(cascadeFromQuestion(row, subjects, levels).track_id).toBe('2');
    expect(cascadeFromQuestion(null, subjects, levels)).toEqual({
      track_id: '', level_id: '', subject_id: '', chapter_id: '',
    });
  });
});

describe('questionImportErrors', () => {
  it('reads preview errors [{index, field, message}]', () => {
    expect(questionImportErrors({
      errors: [
        { index: 1, field: 'subject_id', message: 'outside level' },
        { index: -1, field: 'defaults', message: 'bad defaults' },
      ],
    })).toEqual([
      { index: 1, field: 'subject_id', message: 'outside level' },
      { index: null, field: 'defaults', message: 'bad defaults' },
    ]);
  });

  it('reads commit ApiError fields bag with per-index keys', () => {
    const err = new ApiError('validation_failed', 'error.validation', 422,
      undefined,
      { 'questions.2.chapter_id': ['mismatch'], 'defaults.level_id': ['required'] });
    expect(questionImportErrors(err)).toEqual([
      { index: 2, field: 'chapter_id', message: 'mismatch' },
      { index: null, field: 'defaults.level_id', message: 'required' },
    ]);
  });

  it('reads ApiError data payload; empty for unrelated shapes', () => {
    const err = new ApiError('validation_failed', 'error.validation', 422,
      undefined, undefined,
      { errors: [{ index: 0, field: 'body_en', message: 'required' }] });
    expect(questionImportErrors(err)).toEqual([
      { index: 0, field: 'body_en', message: 'required' },
    ]);
    expect(questionImportErrors(null)).toEqual([]);
    expect(questionImportErrors({})).toEqual([]);
  });
});
