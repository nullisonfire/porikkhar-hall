import { beforeAll, describe, expect, it } from 'vitest';
import { backoffMs, countUpValue, formatDuration, remainingMs, timerTone } from './logic';
import { bn, en, loadCatalogues, translate } from '../i18n/messages';

describe('i18n', () => {
  // English core is a lazy chunk now (perf P0-1): load it before asserting.
  beforeAll(async () => { await loadCatalogues([], 'en'); });
  it('translates Bangla by default key with interpolation', () => {
    expect(translate('bn', 'exam.question', { n: 3 })).toContain('3');
    expect(translate('en', 'exam.question', { n: 3 })).toBe('Question 3');
  });
  it('keeps unknown params visible instead of crashing', () => {
    expect(translate('en', 'common.requestId')).toContain('{id}');
  });
  it('en catalogue has exactly the bn keys (no silent fallback)', () => {
    expect(Object.keys(en).sort()).toEqual(Object.keys(bn).sort());
  });
});

describe('timer', () => {
  it('formats durations', () => {
    expect(formatDuration(0)).toBe('0:00');
    expect(formatDuration(65)).toBe('1:05');
    expect(formatDuration(3661)).toBe('1:01:01');
    expect(formatDuration(-5)).toBe('0:00');
  });
  it('server offset correction grants no extra time on refresh', () => {
    const deadline = 1_000_000;
    // Client clock 60s behind server: offset +60_000 must shrink remaining.
    expect(remainingMs(deadline, 60_000, deadline - 120_000)).toBe(60_000);
    expect(remainingMs(deadline, 0, deadline + 5_000)).toBe(0);
  });
  it('tones at 5min / 1min boundaries', () => {
    expect(timerTone(301)).toBe('normal');
    expect(timerTone(300)).toBe('warning');
    expect(timerTone(61)).toBe('warning');
    expect(timerTone(60)).toBe('urgent');
  });
});

describe('count-up', () => {
  it('eases out and lands exactly on target', () => {
    expect(countUpValue(100, 0)).toBe(0);
    expect(countUpValue(100, 1)).toBe(100);
    expect(countUpValue(100, 0.5)).toBeGreaterThan(50);
    expect(countUpValue(100, 0.5)).toBeLessThan(100);
  });
  it('reduced motion jumps straight to target', () => {
    expect(countUpValue(42, 0, true)).toBe(42);
  });
});

describe('backoff', () => {
  it('doubles and caps', () => {
    expect(backoffMs(0)).toBe(400);
    expect(backoffMs(2)).toBe(1600);
    expect(backoffMs(99)).toBe(8000);
  });
});
