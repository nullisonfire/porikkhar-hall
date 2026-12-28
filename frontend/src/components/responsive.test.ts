// Responsive regression gates: the CSS contract that keeps every
// breakpoint (360-1920, landscape, coarse pointers) overflow-free.
// @ts-expect-error -- node builtin, types not bundled for the browser build
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const css = readFileSync(new URL('../styles.css', import.meta.url), 'utf8');

describe('responsive system', () => {
  it('has coherent breakpoints + pointer/landscape/container queries', () => {
    for (const q of ['max-width: 480px', 'max-width: 640px', 'max-width: 1023px',
      'max-width: 1240px', 'pointer: coarse', 'max-height: 500px', '@container']) {
      expect(css).toContain(q);
    }
  });
  it('bottom-nav token drives content padding and toasts', () => {
    expect(css).toContain('--bottom-nav-h');
    expect(css).toContain('padding-bottom: calc(var(--bottom-nav-h) + 24px)');
    expect(css).toContain('bottom: calc(var(--bottom-nav-h) + 12px)');
  });
  it('grids use minmax(0,1fr) with intermediate steps', () => {
    expect(css).toContain('repeat(3, minmax(0, 1fr))');
    expect(css).toContain('.grid.cols-2-wide');
    expect(css).toContain('overflow-x: clip');
  });
  it('tables become labelled cards on phones; dialogs become sheets', () => {
    expect(css).toContain('content: attr(data-label)');
    expect(css).toContain('.dialog.modal.wide');
    expect(css).toContain('max-height: calc(100dvh - 32px)');
  });
  it('inputs are 16px on touch (no iOS zoom) and targets are 44px coarse', () => {
    expect(css).toMatch(/pointer: coarse[\s\S]*font-size: 16px/);
    expect(css).toMatch(/pointer: coarse[\s\S]*min-height: 44px/);
  });
  it('exam/support sticky bars and safe-area insets exist', () => {
    expect(css).toContain('.exam-actions-main.sticky-mobile');
    expect(css).toContain('.chat-composer');
    expect(css).toContain('env(safe-area-inset-bottom');
    expect(css).toContain('env(safe-area-inset-left');
  });
});
