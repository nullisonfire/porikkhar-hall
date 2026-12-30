// Admin/root question editor draft model for all five canonical types.
// Pure helpers (unit-tested): record -> draft, type switching with
// option normalisation, draft -> API payload, client validation that
// mirrors the backend rules with bn/en message keys. The editor modal
// (pages/QuestionEditor.tsx) is a thin shell over these.
import { num, str } from './adapters';
import type { Rec } from './adapters';
import { childrenOf, normalizeQuestionType } from './passage';
import type { ChildType, QuestionType } from './passage';
import type { MessageKey } from '../i18n/messages';

export interface EditorOption { body_bn: string; body_en: string; is_correct: boolean }

/** One answerable question: a standalone question or a passage child. */
export interface AnswerableDraft {
  /** Existing child id (passage sync matches by id); undefined = new. */
  id?: number;
  type: ChildType;
  body_bn: string; body_en: string;
  explanation_bn: string; explanation_en: string;
  difficulty: string; marks: string; negative_marks: string;
  numeric_answer: string; numeric_tolerance: string; numeric_unit: string;
  options: EditorOption[];
}

export interface QuestionDraft extends Omit<AnswerableDraft, 'type'> {
  type: QuestionType;
  access_scope: string; status: string;
  source: string; tags: string; image_url: string;
  passage_title_bn: string; passage_title_en: string;
  passage_bn: string; passage_en: string;
  children: AnswerableDraft[];
}

export const TRUE_FALSE_OPTIONS = (correctIndex = 0): EditorOption[] => [
  { body_bn: 'সত্য', body_en: 'True', is_correct: correctIndex === 0 },
  { body_bn: 'মিথ্যা', body_en: 'False', is_correct: correctIndex === 1 },
];

export const blankOptions = (count = 4): EditorOption[] =>
  Array.from({ length: count }, (_, i) => ({
    body_bn: '', body_en: '', is_correct: i === 0,
  }));

export function blankAnswerable(type: ChildType = 'single_choice'): AnswerableDraft {
  return {
    type, body_bn: '', body_en: '', explanation_bn: '', explanation_en: '',
    difficulty: 'medium', marks: '1', negative_marks: '0',
    numeric_answer: '', numeric_tolerance: '', numeric_unit: '',
    options: type === 'true_false' ? TRUE_FALSE_OPTIONS()
      : type === 'numeric' ? [] : blankOptions(),
  };
}

function optionsFromRecord(r: Rec, type: ChildType): EditorOption[] {
  const opts = Array.isArray(r.options) ? r.options as Rec[] : [];
  const mapped = opts.map((o) => ({
    body_bn: str(o.body_bn ?? o.text_bn), body_en: str(o.body_en ?? o.text_en),
    is_correct: o.is_correct === true || o.is_correct === 1 || o.is_correct === '1',
  }));
  if (type === 'true_false') {
    // Fixed True/False pair; keep which side was correct.
    const correctAt = mapped.findIndex((o) => o.is_correct);
    const falseAt = mapped.findIndex((o) =>
      /false|মিথ্যা/i.test(`${o.body_en} ${o.body_bn}`));
    return TRUE_FALSE_OPTIONS(correctAt >= 0 && correctAt === falseAt ? 1 : 0);
  }
  if (type === 'numeric') return mapped;
  return mapped.length >= 2 ? mapped : blankOptions();
}

function answerableFromRecord(r: Rec): AnswerableDraft {
  const type = normalizeQuestionType(r.type);
  const childType: ChildType = type === 'passage' ? 'single_choice' : type;
  return {
    id: r.id !== null && r.id !== undefined && num(r.id) > 0 ? num(r.id) : undefined,
    type: childType,
    body_bn: str(r.body_bn), body_en: str(r.body_en),
    explanation_bn: str(r.explanation_bn), explanation_en: str(r.explanation_en),
    difficulty: str(r.difficulty) || 'medium',
    marks: r.marks === null || r.marks === undefined ? '1' : str(r.marks),
    negative_marks: str(r.negative_marks) || '0',
    numeric_answer: r.numeric_answer === null || r.numeric_answer === undefined
      ? '' : str(r.numeric_answer),
    numeric_tolerance: r.numeric_tolerance === null || r.numeric_tolerance === undefined
      ? '' : str(r.numeric_tolerance),
    numeric_unit: str(r.numeric_unit),
    options: optionsFromRecord(r, childType),
  };
}

/** Admin record (list row or detail; passage parents carry nested
 *  children[]/questions[] with ids) -> editor draft. */
export function draftFromRecord(r: Rec): QuestionDraft {
  const type = normalizeQuestionType(r.type);
  const base = answerableFromRecord(r);
  const kids = type === 'passage' ? childrenOf(r) : [];
  return {
    ...base,
    type,
    // A passage parent carries no marks of its own (children do).
    marks: type === 'passage' ? '0' : base.marks,
    access_scope: str(r.access_scope) || 'subscription',
    status: str(r.status) || 'draft',
    source: str(r.source),
    tags: Array.isArray(r.tags) ? r.tags.join(', ') : str(r.tags),
    image_url: str(r.image_url),
    passage_title_bn: str(r.passage_title_bn),
    passage_title_en: str(r.passage_title_en),
    passage_bn: str(r.passage_bn), passage_en: str(r.passage_en),
    children: kids.length
      ? kids.map(answerableFromRecord)
      : [blankAnswerable()],
  };
}

export function blankDraft(): QuestionDraft {
  return draftFromRecord({});
}

/** Normalise an answerable draft after its type changes: true_false
 *  gets the fixed pair, single_choice keeps one correct, choice types
 *  always have at least two options, numeric keeps its fields. */
export function switchAnswerableType(
  draft: AnswerableDraft, type: ChildType,
): AnswerableDraft {
  if (draft.type === type) return draft;
  let options = draft.options;
  if (type === 'true_false') {
    const correctAt = options.findIndex((o) => o.is_correct);
    const falseAt = options.findIndex((o) =>
      /false|মিথ্যা/i.test(`${o.body_en} ${o.body_bn}`));
    options = TRUE_FALSE_OPTIONS(correctAt >= 0 && correctAt === falseAt ? 1 : 0);
  } else if (type === 'single_choice' || type === 'multiple_choice') {
    if (draft.type === 'true_false' || options.length < 2) {
      options = blankOptions(Math.max(4, options.length));
    }
    if (type === 'single_choice') {
      const first = options.findIndex((o) => o.is_correct);
      options = options.map((o, i) => ({ ...o, is_correct: i === (first < 0 ? 0 : first) }));
    } else if (!options.some((o) => o.is_correct)) {
      options = options.map((o, i) => ({ ...o, is_correct: i === 0 }));
    }
  }
  return { ...draft, type, options };
}

/** Switch the top-level type. Into passage: the current answerable
 *  question becomes the first sub-question (when it has content).
 *  Out of passage (new drafts only; existing passages are locked):
 *  the first sub-question becomes the standalone question. */
export function switchQuestionType(
  draft: QuestionDraft, type: QuestionType,
): QuestionDraft {
  if (draft.type === type) return draft;
  if (type === 'passage') {
    const current: AnswerableDraft = {
      type: draft.type === 'passage' ? 'single_choice' : draft.type,
      body_bn: draft.body_bn, body_en: draft.body_en,
      explanation_bn: draft.explanation_bn, explanation_en: draft.explanation_en,
      difficulty: draft.difficulty, marks: draft.marks === '0' ? '1' : draft.marks,
      negative_marks: draft.negative_marks,
      numeric_answer: draft.numeric_answer,
      numeric_tolerance: draft.numeric_tolerance, numeric_unit: draft.numeric_unit,
      options: draft.options,
    };
    const hasContent = current.body_bn.trim() || current.body_en.trim()
      || current.options.some((o) => o.body_bn.trim() || o.body_en.trim())
      || current.numeric_answer.trim();
    return {
      ...draft, type, body_bn: '', body_en: '',
      children: hasContent ? [current] : draft.children,
    };
  }
  if (draft.type === 'passage') {
    const first = draft.children[0] ?? blankAnswerable();
    const switched = switchAnswerableType(first, type);
    return {
      ...draft, ...switched, type, id: draft.id,
      access_scope: draft.access_scope, status: draft.status,
      source: draft.source, tags: draft.tags, image_url: draft.image_url,
      passage_title_bn: draft.passage_title_bn,
      passage_title_en: draft.passage_title_en,
      passage_bn: draft.passage_bn, passage_en: draft.passage_en,
      children: draft.children,
    };
  }
  const switched = switchAnswerableType(
    { ...draft, type: draft.type }, type);
  return { ...draft, ...switched, type };
}

const orNull = (v: string): string | null => v.trim() ? v : null;

function answerablePayload(d: AnswerableDraft, sortOrder?: number): Rec {
  const payload: Rec = {
    type: d.type, difficulty: d.difficulty,
    body_bn: orNull(d.body_bn), body_en: orNull(d.body_en),
    explanation_bn: orNull(d.explanation_bn),
    explanation_en: orNull(d.explanation_en),
    marks: Number(d.marks) || 0,
    negative_marks: Number(d.negative_marks) || 0,
  };
  if (d.id) payload.id = d.id;
  if (sortOrder !== undefined) payload.sort_order = sortOrder;
  if (d.type === 'numeric') {
    payload.numeric_answer = d.numeric_answer.trim() === ''
      ? null : Number(d.numeric_answer);
    payload.numeric_tolerance = d.numeric_tolerance.trim() === ''
      ? null : Number(d.numeric_tolerance);
    payload.numeric_unit = orNull(d.numeric_unit);
    // Empty options clear stale choices when converting to numeric.
    payload.options = [];
  } else {
    payload.numeric_answer = null;
    payload.numeric_tolerance = null;
    payload.numeric_unit = null;
    payload.options = d.options.map((o, i) => ({
      body_bn: orNull(o.body_bn), body_en: orNull(o.body_en),
      is_correct: o.is_correct, sort_order: i,
    }));
  }
  return payload;
}

/** Draft -> POST/PUT /admin/questions payload. Passage children keep
 *  their ids (sync by id; omitted children are removed server-side)
 *  and always carry explicit sort_order so reordering sticks. */
export function draftToPayload(
  draft: QuestionDraft, subjectId: string, chapterId: string,
): Rec {
  const common: Rec = {
    subject_id: Number(subjectId),
    chapter_id: chapterId ? Number(chapterId) : null,
    type: draft.type, difficulty: draft.difficulty,
    access_scope: draft.access_scope, status: draft.status,
    source: orNull(draft.source),
    tags: draft.tags.trim()
      ? draft.tags.split(',').map((s) => s.trim()).filter(Boolean) : null,
    image_url: orNull(draft.image_url),
  };
  if (draft.type === 'passage') {
    return {
      ...common,
      body_bn: orNull(draft.body_bn), body_en: orNull(draft.body_en),
      passage_title_bn: orNull(draft.passage_title_bn),
      passage_title_en: orNull(draft.passage_title_en),
      passage_bn: orNull(draft.passage_bn),
      passage_en: orNull(draft.passage_en),
      marks: 0, negative_marks: Number(draft.negative_marks) || 0,
      questions: draft.children.map((child, i) => answerablePayload(child, i)),
    };
  }
  const payload = { ...common, ...answerablePayload({ ...draft, type: draft.type }) };
  delete payload.id; // top-level id travels in the URL, never the body
  return payload;
}

export interface DraftError {
  key: MessageKey; params?: Record<string, string | number>;
}

function validateAnswerable(
  d: AnswerableDraft, childIndex: number | null, errors: DraftError[],
): void {
  const n = childIndex === null ? 0 : childIndex + 1;
  const pick = (plain: MessageKey, child: MessageKey): DraftError =>
    childIndex === null ? { key: plain } : { key: child, params: { n } };
  if (!d.body_bn.trim() && !d.body_en.trim()) {
    errors.push(pick('adm.q.err.body', 'adm.q.err.childBody'));
  }
  if (!(Number(d.marks) >= 0) || !(Number(d.negative_marks) >= 0)
    || d.marks.trim() === '' || d.negative_marks.trim() === '') {
    errors.push(pick('adm.q.err.marks', 'adm.q.err.childMarks'));
  }
  if (d.type === 'numeric') {
    if (d.numeric_answer.trim() === ''
      || !Number.isFinite(Number(d.numeric_answer))) {
      errors.push(pick('adm.q.err.numericAnswer', 'adm.q.err.childNumericAnswer'));
    }
    if (d.numeric_tolerance.trim() !== ''
      && !(Number(d.numeric_tolerance) >= 0)) {
      errors.push(pick(
        'adm.q.err.numericTolerance', 'adm.q.err.childNumericTolerance'));
    }
    return;
  }
  if (d.options.length < 2) {
    errors.push(pick('adm.q.err.options', 'adm.q.err.childOptions'));
  }
  d.options.forEach((o, i) => {
    if (!o.body_bn.trim() && !o.body_en.trim()) {
      errors.push(childIndex === null
        ? { key: 'adm.q.err.optionText', params: { n: i + 1 } }
        : { key: 'adm.q.err.childOptionText', params: { n, m: i + 1 } });
    }
  });
  const correct = d.options.filter((o) => o.is_correct).length;
  if (d.type === 'multiple_choice') {
    if (correct < 1) {
      errors.push(pick('adm.q.err.correctSome', 'adm.q.err.childCorrectSome'));
    }
  } else if (correct !== 1) {
    errors.push(pick('adm.q.err.correctOne', 'adm.q.err.childCorrectOne'));
  }
}

/** Client validation mirroring backend rules; messages are i18n keys
 *  so errors render in Bangla or English. */
export function validateDraft(
  draft: QuestionDraft, subjectId: string,
): DraftError[] {
  const errors: DraftError[] = [];
  if (!subjectId) errors.push({ key: 'adm.q.err.subject' });
  if (draft.type === 'passage') {
    if (!draft.passage_bn.trim() && !draft.passage_en.trim()) {
      errors.push({ key: 'adm.q.err.passageText' });
    }
    if (draft.children.length === 0) {
      errors.push({ key: 'adm.q.err.children' });
    }
    draft.children.forEach((child, i) => validateAnswerable(child, i, errors));
    return errors;
  }
  validateAnswerable({ ...draft, type: draft.type }, null, errors);
  return errors;
}

export const draftTotalMarks = (draft: QuestionDraft): number =>
  draft.type === 'passage'
    ? Math.round(draft.children.reduce(
      (sum, c) => sum + (Number(c.marks) || 0), 0) * 100) / 100
    : Number(draft.marks) || 0;
