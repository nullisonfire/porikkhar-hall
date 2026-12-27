// Pure, testable logic: timer display, count-up, backoff, deadline math.

/** Remaining ms from a server deadline, corrected by the server-clock offset
 *  measured at attempt start/autosave (audit §11.6: refresh grants no time). */
export function remainingMs(deadlineAt: number, serverOffsetMs: number, now = Date.now()): number {
  return Math.max(0, deadlineAt - (now + serverOffsetMs));
}

export function formatDuration(totalSeconds: number): string {
  const s = Math.max(0, Math.floor(totalSeconds));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  const mm = h > 0 ? String(m).padStart(2, '0') : String(m);
  return `${h > 0 ? `${h}:` : ''}${mm}:${String(sec).padStart(2, '0')}`;
}

export type TimerTone = 'normal' | 'warning' | 'urgent';
export function timerTone(remainingSeconds: number): TimerTone {
  if (remainingSeconds <= 60) return 'urgent';
  if (remainingSeconds <= 300) return 'warning';
  return 'normal';
}

/** Ease-out count-up value at progress 0..1. Reduced motion => jump to target. */
export function countUpValue(target: number, progress: number, reducedMotion = false): number {
  if (reducedMotion || progress >= 1) return target;
  const p = Math.min(1, Math.max(0, progress));
  return target * (1 - Math.pow(1 - p, 3));
}

/** Exponential backoff with cap; attempt starts at 0. */
export function backoffMs(attempt: number, base = 400, cap = 8000): number {
  return Math.min(cap, base * 2 ** attempt);
}

export function prefersReducedMotion(): boolean {
  return typeof window !== 'undefined'
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}
