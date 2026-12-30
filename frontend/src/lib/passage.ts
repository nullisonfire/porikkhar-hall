// Passage (stimulus) question shapes shared by admin, exam runner and
// student review surfaces. Backend contract (HEAD 16049b8):
//  - canonical types single_choice/multiple_choice/true_false/numeric/passage
//  - admin + bank/favourites: a passage parent nests answerable children
//    under questions[] (alias children[]), with child_count/total_marks
//  - attempt/scheduled/wrong: flat children carrying parent_id and a
//    passage{parent_id,title_en/bn,passage_en/bn,body_en/bn} object;
//    attempt also carries passages[] groups
//  - reveal: a passage parent id expands to its children server-side
import { localized, num, str } from './adapters';
import type { Rec } from './adapters';

export const QUESTION_TYPES = [
  'single_choice', 'multiple_choice', 'true_false', 'numeric', 'passage',
] as const;
export type QuestionType = (typeof QUESTION_TYPES)[number];
export const CHILD_TYPES = [
  'single_choice', 'multiple_choice', 'true_false', 'numeric',
] as const;
export type ChildType = (typeof CHILD_TYPES)[number];

const TYPE_ALIASES: Record<string, QuestionType> = {
  mcq: 'single_choice', single: 'single_choice', multiple: 'multiple_choice',
};

export function normalizeQuestionType(value: unknown): QuestionType {
  const raw = str(value).trim().toLowerCase();
  if ((QUESTION_TYPES as readonly string[]).includes(raw)) return raw as QuestionType;
  return TYPE_ALIASES[raw] ?? 'single_choice';
}

export const isPassage = (q: Rec): boolean =>
  normalizeQuestionType(q.type) === 'passage';

/** Nested answerable children of a passage parent (questions[]/children[]). */
export function childrenOf(q: Rec): Rec[] {
  const kids = Array.isArray(q.children) ? q.children
    : Array.isArray(q.questions) ? q.questions : [];
  return (kids as Rec[]).filter((c) => c && typeof c === 'object');
}

export interface PassageInfo {
  parentId: string;
  titleBn: string; titleEn: string;
  textBn: string; textEn: string;
  introBn: string; introEn: string;
}

/** Passage stimulus for a parent row, a flat child, or null. Flat
 *  passage_* fields and the nested passage{} object are both accepted;
 *  a parent's own body_* is the intro/instruction line. */
export function passageOf(q: Rec): PassageInfo | null {
  const nested = (q.passage && typeof q.passage === 'object')
    ? q.passage as Rec : null;
  const parent = isPassage(q);
  const textBn = str(nested?.passage_bn ?? q.passage_bn);
  const textEn = str(nested?.passage_en ?? q.passage_en);
  const titleBn = str(nested?.title_bn ?? nested?.passage_title_bn ?? q.passage_title_bn);
  const titleEn = str(nested?.title_en ?? nested?.passage_title_en ?? q.passage_title_en);
  const hasParent = q.parent_id !== null && q.parent_id !== undefined
    && str(q.parent_id) !== '';
  // Standalone rows (no parent, no stimulus) return null; a bare
  // parent_id still groups defensively even if text is missing.
  if (!parent && !nested && !hasParent && !textBn && !textEn
    && !titleBn && !titleEn) return null;
  return {
    parentId: str(nested?.parent_id ?? q.parent_id ?? (parent ? q.id : '')),
    titleBn, titleEn, textBn, textEn,
    introBn: str(nested?.body_bn ?? (parent ? q.body_bn : '')),
    introEn: str(nested?.body_en ?? (parent ? q.body_en : '')),
  };
}

export const passageTitle = (p: PassageInfo, locale: 'bn' | 'en'): string =>
  (locale === 'bn' ? p.titleBn || p.titleEn : p.titleEn || p.titleBn);
export const passageText = (p: PassageInfo, locale: 'bn' | 'en'): string =>
  (locale === 'bn' ? p.textBn || p.textEn : p.textEn || p.textBn);
export const passageIntro = (p: PassageInfo, locale: 'bn' | 'en'): string =>
  (locale === 'bn' ? p.introBn || p.introEn : p.introEn || p.introBn);

/** Answerable rows behind a list that may contain passage parents:
 *  parents expand to their children, everything else passes through. */
export function flattenAnswerable(items: Rec[]): Rec[] {
  const out: Rec[] = [];
  for (const q of items) {
    if (isPassage(q)) out.push(...childrenOf(q));
    else out.push(q);
  }
  return out;
}

/** Ids to send to POST /question-bank/reveal for a list: passage parent
 *  ids travel as-is (the endpoint expands them to children), standalone
 *  and child ids travel directly. */
export function revealIdsFor(items: Rec[]): string[] {
  return items.map((q) => str(q.id)).filter(Boolean);
}

export interface QuestionGroup {
  key: string;
  /** Passage stimulus, or null for a standalone question. */
  passage: PassageInfo | null;
  /** Parent row when the source nested children; null for flat groups. */
  parent: Rec | null;
  /** Answerable children (or the single standalone question). */
  items: Rec[];
  /** Original list index per item, for stable numbering. */
  indexes: number[];
}

/** Group a mixed list for display: nested passage parents become one
 *  group, flat children sharing a parent_id merge into one group at
 *  their first appearance, standalone questions stay single. */
export function groupQuestions(items: Rec[]): QuestionGroup[] {
  const groups: QuestionGroup[] = [];
  const byParent = new Map<string, QuestionGroup>();
  items.forEach((q, index) => {
    if (isPassage(q)) {
      groups.push({
        key: `passage-${str(q.id)}`, passage: passageOf(q), parent: q,
        items: childrenOf(q), indexes: childrenOf(q).map(() => index),
      });
      return;
    }
    const passage = passageOf(q);
    const parentId = passage?.parentId || str(q.parent_id);
    if (passage && parentId) {
      const existing = byParent.get(parentId);
      if (existing) {
        existing.items.push(q);
        existing.indexes.push(index);
        // Keep the richest stimulus seen for the group.
        if (!passageText(existing.passage!, 'en') && passageText(passage, 'en')) {
          existing.passage = passage;
        }
        return;
      }
      const group: QuestionGroup = {
        key: `passage-${parentId}`, passage, parent: null,
        items: [q], indexes: [index],
      };
      byParent.set(parentId, group);
      groups.push(group);
      return;
    }
    groups.push({
      key: `q-${str(q.id) || index}`, passage: null, parent: null,
      items: [q], indexes: [index],
    });
  });
  return groups;
}

export const groupTotalMarks = (group: QuestionGroup): number =>
  group.parent && group.parent.total_marks !== undefined
    ? num(group.parent.total_marks)
    : Math.round(group.items.reduce((sum, q) => sum + num(q.marks), 0) * 100) / 100;

/** Search haystack covering passage text/title/intro and child bodies,
 *  so bank/favourites filtering finds stimulus content too. */
export function questionSearchText(q: Rec, locale: 'bn' | 'en'): string {
  const parts = [localized(q, 'body', locale)];
  const passage = passageOf(q);
  if (passage) {
    parts.push(passageTitle(passage, locale), passageText(passage, locale),
      passageIntro(passage, locale));
  }
  for (const child of childrenOf(q)) parts.push(localized(child, 'body', locale));
  return parts.join(' ').toLowerCase();
}
