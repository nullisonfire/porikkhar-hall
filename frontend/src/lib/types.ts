// API contract types (see frontend/README.md). SECURITY INVARIANT: the
// pre-submission exam payload has NO correct-answer or explanation field —
// the type system makes leaking answers a compile error (audit T1).

export interface User { id: number | string; name: string; email: string; role: string; locale?: string; avatar_url?: string | null; avatar_attachment_id?: number | null }
export interface Me { user: User; permissions: string[] }

export interface Level { id: number | string; track_id?: number; name_bn: string; name_en: string; is_free?: boolean }
export interface Track {
  id: number | string; name_bn: string; name_en: string; levels: Level[];
  subjects?: { id: number | string; name_bn: string; name_en: string }[];
}

export interface ExamOption { id: number | string; text: string; image_url?: string | null }
export interface ExamQuestion {
  id: number | string; position: number; text: string; image_url?: string | null;
  marks: number; options: ExamOption[];
  // Deliberately absent: correct_option_id, explanation.
}
export interface Attempt {
  id: number | string; mode: 'practice' | 'exam' | 'scheduled' | 'model_test';
  status: 'in_progress' | 'submitted' | 'graded' | 'expired' | 'abandoned';
  started_at: string; deadline_at: string; server_now: string;
  current_index?: number;
  questions: ExamQuestion[];
  answers?: Record<string, string | null>; // question_id -> option_id
  flagged?: string[];
}
export interface ReviewItem {
  question_id: number | string; text: string; options: ExamOption[];
  selected_option_id: number | string | null; correct_option_id: number | string;
  explanation?: string | null; marks_awarded: number;
}
export interface ExamResult {
  attempt_id: number | string; score: number; total_marks: number;
  correct: number; wrong: number; skipped: number; review: ReviewItem[];
}
export interface SupportMessage {
  id: number | string; conversation_id: number | string; sender: 'user' | 'staff';
  body: string; created_at: string;
}
