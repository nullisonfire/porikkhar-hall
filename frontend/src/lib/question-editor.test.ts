// Question editor draft model: all five types, passage child sync
// ids, type switching, payload shape and bn/en-keyed validation.
import { describe, expect, it } from 'vitest';
import {
  blankDraft, draftFromRecord, draftToPayload, draftTotalMarks,
  switchAnswerableType, switchQuestionType, validateDraft,
} from './question-editor';
import type { Rec } from './adapters';

const passageRecord: Rec = {
  id: 10, type: 'passage', difficulty: 'medium', access_scope: 'subscription',
  status: 'published', subject_id: 3, chapter_id: 4, marks: 0,
  body_en: 'Read and answer.', body_bn: 'পড়ে উত্তর দিন।',
  passage_title_en: 'River', passage_title_bn: 'নদী',
  passage_en: 'Text.', passage_bn: 'লেখা।',
  child_count: 2, total_marks: 3,
  children: [
    {
      id: 11, parent_id: 10, type: 'single_choice', body_en: 'How much?',
      body_bn: 'কত?', marks: 1, negative_marks: 0, difficulty: 'easy',
      explanation_en: '3m.', options: [
        { id: 111, body_en: '3', body_bn: '৩', is_correct: true },
        { id: 112, body_en: '2', body_bn: '২', is_correct: false },
      ],
    },
    {
      id: 12, parent_id: 10, type: 'numeric', body_en: 'Days?', body_bn: 'দিন?',
      marks: 2, negative_marks: 0.5, difficulty: 'hard',
      numeric_answer: 2, numeric_tolerance: 0, numeric_unit: 'days',
      options: [],
    },
  ],
};

describe('draftFromRecord', () => {
  it('loads an existing passage with child ids for sync', () => {
    const draft = draftFromRecord(passageRecord);
    expect(draft.type).toBe('passage');
    expect(draft.passage_en).toBe('Text.');
    expect(draft.body_bn).toBe('পড়ে উত্তর দিন।');
    expect(draft.children.map((c) => c.id)).toEqual([11, 12]);
    expect(draft.children[1].numeric_answer).toBe('2');
    expect(draft.children[1].numeric_unit).toBe('days');
    expect(draftTotalMarks(draft)).toBe(3);
  });
  it('normalises true_false to the fixed pair keeping the correct side', () => {
    const draft = draftFromRecord({
      id: 5, type: 'true_false', body_en: 'Sky is green.', options: [
        { body_en: 'True', body_bn: 'সত্য', is_correct: false },
        { body_en: 'False', body_bn: 'মিথ্যা', is_correct: true },
      ],
    });
    expect(draft.options).toEqual([
      { body_bn: 'সত্য', body_en: 'True', is_correct: false },
      { body_bn: 'মিথ্যা', body_en: 'False', is_correct: true },
    ]);
  });
});

describe('draftToPayload', () => {
  it('passage payload nests children with ids + explicit sort_order', () => {
    const draft = draftFromRecord(passageRecord);
    // Reorder: numeric child first — sort_order must follow position.
    draft.children = [draft.children[1], draft.children[0]];
    const payload = draftToPayload(draft, '3', '4');
    expect(payload.type).toBe('passage');
    expect(payload.passage_bn).toBe('লেখা।');
    expect(payload.options).toBeUndefined();
    const kids = payload.questions as Rec[];
    expect(kids.map((k) => [k.id, k.sort_order])).toEqual([[12, 0], [11, 1]]);
    expect(kids[0].numeric_answer).toBe(2);
    expect(kids[0].options).toEqual([]);
    expect((kids[1].options as Rec[])[0].is_correct).toBe(true);
  });
  it('numeric payload has no options; choice payload clears numeric fields', () => {
    const numeric = draftFromRecord({
      type: 'numeric', body_en: '2+2?', numeric_answer: 4,
      numeric_tolerance: 0.1, numeric_unit: 'units',
    });
    const np = draftToPayload(numeric, '3', '');
    expect(np.numeric_answer).toBe(4);
    expect(np.options).toEqual([]);
    expect(np.chapter_id).toBeNull();

    const single = blankDraft();
    single.body_en = 'Q?';
    single.options[0].body_en = 'A';
    single.options[1].body_en = 'B';
    const sp = draftToPayload(single, '3', '4');
    expect(sp.numeric_answer).toBeNull();
    expect((sp.options as Rec[])).toHaveLength(4);
    expect(sp.id).toBeUndefined();
  });
});

describe('type switching', () => {
  it('single -> multiple -> single keeps exactly one correct', () => {
    const draft = blankDraft();
    draft.options[1].is_correct = true;
    const multi = switchQuestionType(draft, 'multiple_choice');
    expect(multi.options.filter((o) => o.is_correct)).toHaveLength(2);
    const single = switchQuestionType(multi, 'single_choice');
    expect(single.options.filter((o) => o.is_correct)).toHaveLength(1);
    expect(single.options[0].is_correct).toBe(true);
  });
  it('into passage seeds first child from the current question', () => {
    const draft = blankDraft();
    draft.body_en = 'Seed?';
    draft.options[0].body_en = 'A';
    const passage = switchQuestionType(draft, 'passage');
    expect(passage.type).toBe('passage');
    expect(passage.children).toHaveLength(1);
    expect(passage.children[0].body_en).toBe('Seed?');
    const back = switchQuestionType(passage, 'numeric');
    expect(back.type).toBe('numeric');
    expect(back.body_en).toBe('Seed?');
  });
  it('child switch to true_false/numeric normalises fields', () => {
    const child = draftFromRecord(passageRecord).children[0];
    const tf = switchAnswerableType(child, 'true_false');
    expect(tf.options.map((o) => o.body_en)).toEqual(['True', 'False']);
    const numeric = switchAnswerableType(child, 'numeric');
    expect(numeric.type).toBe('numeric');
  });
});

describe('validateDraft', () => {
  it('valid passage passes; broken children report per-child keys', () => {
    const draft = draftFromRecord(passageRecord);
    expect(validateDraft(draft, '3')).toEqual([]);
    draft.passage_bn = '';
    draft.passage_en = '';
    draft.children[0].options.forEach((o) => { o.is_correct = false; });
    draft.children[1].numeric_answer = '';
    const keys = validateDraft(draft, '3').map((e) => e.key);
    expect(keys).toContain('adm.q.err.passageText');
    expect(keys).toContain('adm.q.err.childCorrectOne');
    expect(keys).toContain('adm.q.err.childNumericAnswer');
  });
  it('standalone rules: body, options, correct count, numeric answer', () => {
    const draft = blankDraft();
    const keys = validateDraft(draft, '').map((e) => e.key);
    expect(keys).toContain('adm.q.err.subject');
    expect(keys).toContain('adm.q.err.body');
    expect(keys).toContain('adm.q.err.optionText');
    const numeric = switchQuestionType(draft, 'numeric');
    numeric.body_en = 'Q?';
    expect(validateDraft(numeric, '3').map((e) => e.key))
      .toContain('adm.q.err.numericAnswer');
    numeric.numeric_answer = '4';
    numeric.numeric_tolerance = '-1';
    expect(validateDraft(numeric, '3').map((e) => e.key))
      .toContain('adm.q.err.numericTolerance');
  });
});
