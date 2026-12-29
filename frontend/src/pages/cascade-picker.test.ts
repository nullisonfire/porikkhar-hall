// Cascade picker regression (live 2026-12-29): editor value was
// track 4 / level 6 / subject 7 / chapter 8, but the loaded option
// rows did not contain them (stale cache / filtered parent), so the
// select fell back to the "Select / বাছাই করুন" placeholder and the
// cascade looked unspecified. pickerRows must always render the
// selected value.
import { describe, expect, it } from 'vitest';
import { pickerRows } from './AdminShared';
import { cascadeFromQuestion } from '../lib/question-import';

describe('pickerRows', () => {
  it('keeps selected track/level/subject/chapter visible when rows miss them', () => {
    for (const value of ['4', '6', '7', '8']) {
      const rows = pickerRows([{ id: 1, name_en: 'Other' }], value);
      expect(rows.map((r) => String(r.id))).toContain(value);
    }
  });

  it('does not duplicate a value already present, and ignores empty', () => {
    const rows = [{ id: 4, name_en: 'ICAB' }];
    expect(pickerRows(rows, '4')).toBe(rows);
    expect(pickerRows(rows, '')).toBe(rows);
  });

  it('editor cascade from imported question shape 4/6/7/8', () => {
    expect(cascadeFromQuestion(
      { track_id: 4, level_id: 6, subject_id: 7, chapter_id: 8 },
      [{ id: 7, level_id: 6 }],
      [{ id: 6, track_id: 4 }],
    )).toEqual({
      track_id: '4', level_id: '6', subject_id: '7', chapter_id: '8',
    });
  });
});
