// Frontend client-error reporting -> POST /client-errors (admin viewer in
// Security centre). Privacy: no PII leaves the browser — emails, tokens and
// long digit runs are redacted, the URL is origin+pathname only (query/hash
// can carry verification/reset tokens), and stacks are truncated.
// Throttling: identical messages dedupe for 60s, at most 5 reports per page
// load, and reporting failures are swallowed (never a feedback loop).
import { api } from './api';

const MAX_PER_LOAD = 5;
const DEDUPE_MS = 60_000;
let sent = 0;
let reporting = false;
const lastSentAt = new Map<string, number>();

export function redact(text: string): string {
  return text
    .replace(/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g, '[email]')
    .replace(/(token|password|secret|authorization)[=:]\s*[^\s&,;]+/gi, '$1=[redacted]')
    .replace(/\b\d{7,}\b/g, '[number]')
    .replace(/([?&][^=\s&]+)=[^\s&]*/g, '$1=[redacted]');
}

function report(kind: string, rawMessage: string, rawStack?: string): void {
  if (reporting || sent >= MAX_PER_LOAD) return;
  const message = redact(rawMessage).slice(0, 500) || kind;
  if (message.includes('/client-errors')) return;
  const now = Date.now();
  if (now - (lastSentAt.get(message) ?? 0) < DEDUPE_MS) return;
  lastSentAt.set(message, now);
  sent += 1;
  reporting = true;
  void api('/client-errors', {
    method: 'POST',
    body: {
      message,
      stack: rawStack ? redact(rawStack).slice(0, 2000) : undefined,
      url: `${window.location.origin}${window.location.pathname}`,
      meta: { kind, online: navigator.onLine },
    },
  }).catch(() => undefined).finally(() => { reporting = false; });
}

export function installClientErrorReporting(): void {
  window.addEventListener('error', (e) => {
    report('error', e.message || 'window error',
      e.error instanceof Error ? e.error.stack : undefined);
  });
  window.addEventListener('unhandledrejection', (e) => {
    const reason: unknown = e.reason;
    report('unhandledrejection',
      reason instanceof Error ? reason.message : String(reason ?? 'unhandled rejection'),
      reason instanceof Error ? reason.stack : undefined);
  });
}
