// Backend contract adapters (see frontend/README.md contract table).
// The Laravel API is the source of truth for shapes; everything that
// differs from the UI types is translated here, in one tested place.
import type {
  Attempt, ExamResult, Level, Me, SupportMessage, Track, User,
} from './types';

export type Locale = 'bn' | 'en';
const text = (locale: Locale, bn?: string | null, en?: string | null) =>
  (locale === 'bn' ? bn || en : en || bn) ?? '';

// --- Auth: GET /api/auth/me -> { user: {..., permissions? } } -----------
interface RawUser extends Omit<User, 'id'> { id: number; permissions?: string[] }
export function mapMe(raw: { user: RawUser }): Me {
  const { permissions, ...user } = raw.user;
  return { user, permissions: permissions ?? [] };
}

// --- Catalog: three paginated listings -> nested tracks -----------------
interface RawTrack { id: number; name_bn: string; name_en: string }
interface RawLevel extends Level { id: number; track_id: number }
interface RawSubject { id: number; level_id: number; name_bn: string; name_en: string }

export function assembleCatalog(
  tracks: RawTrack[], levels: RawLevel[], subjects: RawSubject[],
): Track[] {
  return tracks.map((track) => {
    const ownLevels = levels.filter((l) => l.track_id === track.id);
    const levelIds = new Set(ownLevels.map((l) => l.id));
    const seen = new Set<number>();
    const ownSubjects = subjects.filter((s) => {
      if (!levelIds.has(s.level_id) || seen.has(s.id)) return false;
      seen.add(s.id);
      return true;
    });
    return { ...track, levels: ownLevels, subjects: ownSubjects };
  });
}

// --- Exam attempts --------------------------------------------------------
export interface RawAttemptQuestion {
  id: number; position: number; marks: number | null;
  body_bn?: string | null; body_en?: string | null;
  options: { id: number; body_bn?: string | null; body_en?: string | null; is_correct?: boolean }[];
  selected_option_ids?: number[];
  flagged?: boolean;
  // Graded-only review fields (absent before submission):
  correct_option_ids?: number[];
  explanation_bn?: string | null; explanation_en?: string | null;
  awarded_marks?: number | null;
}
export interface RawAttempt {
  id: number; mode: string; status: Attempt['status'];
  started_at: string; deadline_at: string; server_now?: string;
  questions: RawAttemptQuestion[];
  score?: number; max_score?: number;
  correct_count?: number; wrong_count?: number; skipped_count?: number;
}

const MODES: Record<string, Attempt['mode']> = {
  practice: 'practice', adhoc: 'exam', scheduled: 'scheduled', model_test: 'model_test',
};

export function mapAttempt(raw: RawAttempt, locale: Locale): Attempt {
  const answers: Record<string, string | null> = {};
  const flagged: string[] = [];
  for (const q of raw.questions) {
    const selected = q.selected_option_ids?.[0];
    if (selected !== undefined) answers[String(q.id)] = String(selected);
    if (q.flagged) flagged.push(String(q.id));
  }
  return {
    id: raw.id,
    mode: MODES[raw.mode] ?? 'exam',
    status: raw.status,
    started_at: raw.started_at,
    deadline_at: raw.deadline_at,
    server_now: raw.server_now ?? new Date().toISOString(),
    questions: raw.questions.map((q) => ({
      id: q.id, position: q.position, marks: q.marks ?? 1,
      text: text(locale, q.body_bn, q.body_en),
      options: q.options.map((o) => ({ id: o.id, text: text(locale, o.body_bn, o.body_en) })),
    })),
    answers,
    flagged,
  };
}

/** Result = graded attempt payload (GET /exams/attempts/{id} after submit). */
export function mapResult(raw: RawAttempt, locale: Locale): ExamResult {
  return {
    attempt_id: raw.id,
    score: raw.score ?? 0,
    total_marks: raw.max_score ?? 0,
    correct: raw.correct_count ?? 0,
    wrong: raw.wrong_count ?? 0,
    skipped: raw.skipped_count ?? 0,
    review: raw.questions.map((q) => ({
      question_id: q.id,
      text: text(locale, q.body_bn, q.body_en),
      options: q.options.map((o) => ({ id: o.id, text: text(locale, o.body_bn, o.body_en) })),
      selected_option_id: q.selected_option_ids?.[0] ?? null,
      correct_option_id: q.correct_option_ids?.[0] ?? '',
      explanation: text(locale, q.explanation_bn, q.explanation_en) || null,
      marks_awarded: q.awarded_marks ?? 0,
    })),
  };
}

/** UI setup mode -> API mode ('exam' is 'adhoc' server-side). */
export const setupModeToApi = (mode: 'practice' | 'exam') =>
  (mode === 'exam' ? 'adhoc' : 'practice');

/** Autosave body: full answer array, as the API validates it. */
export function autosavePayload(
  questionIds: (number | string)[],
  answers: Record<string, string | null>,
  flagged: Set<string>,
) {
  return {
    answers: questionIds.map((qid) => {
      const selected = answers[String(qid)];
      return {
        question_id: Number(qid),
        selected_option_ids: selected ? [Number(selected)] : [],
        flagged: flagged.has(String(qid)),
      };
    }),
  };
}

// --- Support --------------------------------------------------------------
export interface RawSupportMessage {
  id: number; conversation_id: number; sender_id: number;
  body: string; created_at: string;
}
export function mapSupportMessage(raw: RawSupportMessage, myUserId: number | string | undefined): SupportMessage {
  return {
    id: raw.id,
    conversation_id: raw.conversation_id,
    sender: String(raw.sender_id) === String(myUserId) ? 'user' : 'staff',
    body: raw.body,
    created_at: raw.created_at,
  };
}

/** Relay frames: {type:'message.created', message:{...}} or a bare message. */
export function parseRelayFrame(data: unknown, myUserId: number | string | undefined): SupportMessage | null {
  if (typeof data !== 'object' || data === null) return null;
  const frame = data as { type?: string; message?: RawSupportMessage } & Partial<RawSupportMessage>;
  const raw = frame.message ?? (frame.id !== undefined && frame.body !== undefined
    ? (frame as RawSupportMessage) : undefined);
  return raw ? mapSupportMessage(raw, myUserId) : null;
}
