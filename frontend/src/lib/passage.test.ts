// Passage grouping/flattening against the backend payload shapes.
import { describe, expect, it } from 'vitest';
import {
  childrenOf, flattenAnswerable, groupQuestions, groupTotalMarks,
  normalizeQuestionType, passageOf, passageText, questionSearchText,
  revealIdsFor,
} from './passage';
import type { Rec } from './adapters';

const passageParent: Rec = {
  id: 10, type: 'passage', difficulty: 'medium', marks: 0,
  body_en: 'Read and answer.', body_bn: 'পড়ে উত্তর দিন।',
  passage_title_en: 'The river', passage_title_bn: 'নদী',
  passage_en: 'The river rose.', passage_bn: 'নদীর পানি বেড়েছিল।',
  child_count: 2, total_marks: 3,
  questions: [
    { id: 11, parent_id: 10, type: 'single_choice', body_en: 'How much?', marks: 1, options: [] },
    { id: 12, parent_id: 10, type: 'numeric', body_en: 'Days?', marks: 2, options: [] },
  ],
  children: undefined,
};
const flatChild = (id: number, parentId: number): Rec => ({
  id, parent_id: parentId, type: 'single_choice', body_en: `Q${id}`, marks: 1,
  passage: {
    parent_id: parentId, title_en: 'Stimulus', title_bn: 'উদ্দীপক',
    passage_en: 'Text.', passage_bn: 'লেখা।',
    body_en: 'Intro.', body_bn: 'ভূমিকা।',
  },
  passage_en: 'Text.', passage_bn: 'লেখা।',
  options: [],
});
const standalone: Rec = {
  id: 1, parent_id: null, type: 'single_choice', body_en: 'Capital?',
  passage: null, passage_en: null, options: [],
};

describe('normalizeQuestionType', () => {
  it('canonicalises aliases and unknowns', () => {
    expect(normalizeQuestionType('passage')).toBe('passage');
    expect(normalizeQuestionType('mcq')).toBe('single_choice');
    expect(normalizeQuestionType('multiple')).toBe('multiple_choice');
    expect(normalizeQuestionType('')).toBe('single_choice');
    expect(normalizeQuestionType(undefined)).toBe('single_choice');
  });
});

describe('passageOf / childrenOf', () => {
  it('reads a nested parent (own body is the intro)', () => {
    const p = passageOf(passageParent);
    expect(p?.parentId).toBe('10');
    expect(passageText(p!, 'bn')).toBe('নদীর পানি বেড়েছিল।');
    expect(p?.introEn).toBe('Read and answer.');
    expect(childrenOf(passageParent).map((c) => c.id)).toEqual([11, 12]);
  });
  it('reads a flat child passage object', () => {
    const p = passageOf(flatChild(21, 20));
    expect(p?.parentId).toBe('20');
    expect(p?.titleBn).toBe('উদ্দীপক');
    expect(p?.introEn).toBe('Intro.');
  });
  it('standalone rows have no passage', () => {
    expect(passageOf(standalone)).toBeNull();
    expect(childrenOf(standalone)).toEqual([]);
  });
});

describe('groupQuestions', () => {
  it('groups nested parents and merges flat children by parent', () => {
    const groups = groupQuestions([
      standalone, flatChild(21, 20), passageParent, flatChild(22, 20),
      { ...standalone, id: 2 },
    ]);
    expect(groups).toHaveLength(4);
    expect(groups[0].passage).toBeNull();
    expect(groups[1].items.map((q) => q.id)).toEqual([21, 22]);
    expect(groups[1].indexes).toEqual([1, 3]);
    expect(groups[2].parent?.id).toBe(10);
    expect(groups[2].items.map((q) => q.id)).toEqual([11, 12]);
    expect(groupTotalMarks(groups[2])).toBe(3);
    expect(groupTotalMarks(groups[1])).toBe(2);
  });
});

describe('flatten / reveal ids / search', () => {
  it('expands parents for answerable lists but reveals by parent id', () => {
    const items = [standalone, passageParent];
    expect(flattenAnswerable(items).map((q) => q.id)).toEqual([1, 11, 12]);
    // Reveal endpoint expands a passage parent id to its children.
    expect(revealIdsFor(items)).toEqual(['1', '10']);
  });
  it('search text covers stimulus and children', () => {
    const hay = questionSearchText(passageParent, 'en');
    expect(hay).toContain('the river rose');
    expect(hay).toContain('how much?');
  });
});
