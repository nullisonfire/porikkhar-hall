// Pure helpers for question JSON import defaults + editor cascade
// prefill. The server applies `defaults` to items that omit a field and
// rejects per-index mismatches (e.g. an item subject outside the chosen
// level); the client never mutates pasted items.
import { str } from './adapters';
import type { Rec } from './adapters';

export interface CascadeLike {
  track_id?: string | number | null;
  level_id?: string | number | null;
  subject_id?: string | number | null;
  chapter_id?: string | number | null;
}

export interface CascadeIds {
  track_id: string; level_id: string; subject_id: string; chapter_id: string;
}

const CASCADE_FIELDS = ['track_id', 'level_id', 'subject_id', 'chapter_id'] as const;

/** Selected cascade -> numeric defaults bag (empty fields omitted).
 *  Defaults pasted inside the JSON are kept as the base; an explicit
 *  picker selection wins field-by-field. */
export function questionImportDefaults(
  cascade: CascadeLike, pasted?: Rec | null,
): Rec {
  const defaults: Rec = {};
  for (const field of CASCADE_FIELDS) {
    const pastedValue = pasted?.[field];
    if (pastedValue !== undefined && pastedValue !== null && pastedValue !== '') {
      const n = Number(pastedValue);
      defaults[field] = Number.isFinite(n) ? n : pastedValue;
    }
    const selected = cascade[field];
    if (selected !== undefined && selected !== null && selected !== '') {
      defaults[field] = Number(selected);
    }
  }
  return defaults;
}

/** POST body for /admin/questions/import[/preview]: items travel exactly
 *  as pasted; the chosen track/level/subject/chapter ride as `defaults`
 *  for the server to apply/validate. */
export function buildQuestionImportBody(
  cascade: CascadeLike, items: unknown[], pastedDefaults?: Rec | null,
): Rec {
  return {
    questions: items,
    defaults: questionImportDefaults(cascade, pastedDefaults),
  };
}

/** Editor cascade for an existing question: serializer track/level win;
 *  when absent (older payload), derive level from the subject option and
 *  track from the level option. Safe to re-run when options arrive
 *  asynchronously — empty option lists just leave fields blank. */
export function cascadeFromQuestion(
  row: Rec | null | undefined,
  subjects: Rec[] = [],
  levels: Rec[] = [],
): CascadeIds {
  const r = row ?? {};
  const subjectId = str(r.subject_id);
  const subject = subjects.find((s) => str(s.id) === subjectId);
  const nestedSubject = (r.subject && typeof r.subject === 'object')
    ? r.subject as Rec : null;
  const levelId = str(r.level_id) || str(subject?.level_id)
    || str(nestedSubject?.level_id);
  const level = levels.find((l) => str(l.id) === levelId);
  const nestedLevel = (r.level && typeof r.level === 'object')
    ? r.level as Rec : null;
  const trackId = str(r.track_id) || str(level?.track_id)
    || str(nestedLevel?.track_id);
  return {
    track_id: trackId,
    level_id: levelId,
    subject_id: subjectId,
    chapter_id: str(r.chapter_id),
  };
}

export interface QuestionImportError {
  index: number | null;
  field?: string;
  message: string;
}

function errorsFromArray(raw: unknown[]): QuestionImportError[] {
  const out: QuestionImportError[] = [];
  raw.forEach((entry, i) => {
    if (typeof entry === 'string') {
      if (entry) out.push({ index: i, message: entry });
      return;
    }
    const rec = (entry ?? {}) as Rec;
    const message = str(rec.message ?? rec.error ?? rec.reason);
    if (!message) return;
    const idx = rec.index ?? rec.row ?? rec.position;
    const n = idx === undefined || idx === null ? i : Number(idx);
    out.push({
      index: Number.isFinite(n) && n >= 0 ? n : null,
      field: str(rec.field) || undefined,
      message,
    });
  });
  return out;
}

/** Laravel-style fields bag: {"questions.2.subject_id": ["..."],
 *  "defaults.level_id": ["..."]} -> per-index errors. */
function errorsFromFields(fields: Rec): QuestionImportError[] {
  const out: QuestionImportError[] = [];
  for (const [key, msgs] of Object.entries(fields)) {
    const parts = key.split('.');
    const numericAt = parts.findIndex((p) => /^\d+$/.test(p));
    const index = numericAt >= 0 ? Number(parts[numericAt]) : null;
    const field = parts.filter((p, i) => i !== numericAt && p !== 'questions'
      && p !== 'items').join('.') || undefined;
    const list = Array.isArray(msgs) ? msgs : [msgs];
    for (const m of list) {
      const message = typeof m === 'string' ? m : str((m as Rec)?.message ?? m);
      if (message) out.push({ index, field, message });
    }
  }
  return out;
}

/** Normalise server import errors from every shape the contract uses:
 *  preview/commit `errors: [{index, field, message}]`, an ApiError
 *  `fields` bag, or an ApiError whose `data` carries either. */
export function questionImportErrors(source: unknown): QuestionImportError[] {
  if (Array.isArray(source)) return errorsFromArray(source);
  const rec = (source ?? {}) as Rec;
  if (Array.isArray(rec.errors)) return errorsFromArray(rec.errors);
  const fields = rec.fields;
  if (fields && typeof fields === 'object' && !Array.isArray(fields)) {
    const fromFields = errorsFromFields(fields as Rec);
    if (fromFields.length) return fromFields;
  }
  if (rec.errors && typeof rec.errors === 'object') {
    return errorsFromFields(rec.errors as Rec);
  }
  // ApiError.data may wrap the payload (possibly under `error`).
  for (const nested of [rec.data, rec.error]) {
    if (nested && typeof nested === 'object') {
      const found = questionImportErrors(nested);
      if (found.length) return found;
    }
  }
  return [];
}
