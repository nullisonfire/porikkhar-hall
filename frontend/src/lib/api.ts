import type { MessageKey } from '../i18n/messages';
import { backoffMs } from './logic';

// Typed API client (audit §11.12): cookie auth + CSRF header, timeout,
// retry-with-backoff for idempotent GETs only, typed errors carrying a
// message key + correlation id — never raw server text to the user.
const BASE = (import.meta.env.VITE_API_BASE as string | undefined) ?? '/api';
const TIMEOUT_MS = 15_000;

export class ApiError extends Error {
  constructor(
    public code: string,
    public messageKey: MessageKey,
    public status: number,
    public correlationId?: string,
    public fields?: Record<string, string[]>,
    /** Raw parsed body for endpoints whose error status still carries a
     *  structured result (bulk-import commit 422 summary). */
    public data?: unknown,
  ) { super(code); this.name = 'ApiError'; }
}

// Backend contract: GET /api/csrf-cookie -> { csrf_token } (+ XSRF-TOKEN
// cookie); mutations send the raw token as X-CSRF-TOKEN.
let cachedCsrfToken: string | null = null;

async function ensureCsrf(force = false): Promise<void> {
  if (cachedCsrfToken && !force) return;
  try {
    const res = await fetch(`${BASE}/csrf-cookie`, {
      credentials: 'include', headers: { Accept: 'application/json' },
    });
    const data = (await res.json().catch(() => null)) as { csrf_token?: string } | null;
    if (data?.csrf_token) cachedCsrfToken = data.csrf_token;
  } catch { /* mutation will surface a typed error if this truly failed */ }
}

const CODE_KEYS: Record<string, MessageKey> = {
  unauthenticated: 'error.unauthorized',
  invalid_credentials: 'error.unauthorized',
  forbidden: 'error.forbidden',
  account_restricted: 'error.forbidden',
  email_not_verified: 'auth.verify.notVerified',
  validation_failed: 'error.validation',
  captcha_failed: 'error.captcha',
  not_found: 'error.notFound',
  too_many_requests: 'error.rateLimited',
  csrf_mismatch: 'error.server',
  step_up_required: 'error.stepUpRequired',
  force_delete_blocked_attempted: 'adm.delete.forceBlockedAttempted',
  force_delete_forbidden: 'adm.delete.forceForbidden',
  self_approval_forbidden: 'error.selfApprovalForbidden',
  payment_already_reviewed: 'error.paymentAlreadyReviewed',
  root_permissions_fixed: 'error.rootPermissionsFixed',
  self_change_forbidden: 'error.selfChangeForbidden',
  unknown_preset: 'error.unknownPreset',
  unknown_permission: 'error.unknownPermission',
  target_not_admin: 'error.targetNotAdmin',
  subscription_horizon_cap: 'error.subscriptionHorizonCap',
  zero_total_already_claimed: 'error.zeroTotalAlreadyClaimed',
  ai_not_configured: 'adm.import.aiNotConfigured',
};

function keyFor(status: number, code: string): MessageKey {
  if (CODE_KEYS[code]) return CODE_KEYS[code];
  if (status === 401) return 'error.unauthorized';
  if (status === 403) return 'error.forbidden';
  if (status === 404) return 'error.notFound';
  if (status === 422) return 'error.validation';
  if (status === 429) return 'error.rateLimited';
  if (status >= 500) return 'error.server';
  return 'error.unknown';
}

interface Options { method?: string; body?: unknown; idempotencyKey?: string; retries?: number }

export async function api<T>(path: string, opts: Options = {}): Promise<T> {
  const method = opts.method ?? 'GET';
  const idempotent = method === 'GET' || method === 'HEAD';
  const maxRetries = opts.retries ?? (idempotent ? 2 : 1); // +1 = CSRF-refresh retry
  if (!idempotent) await ensureCsrf();

  let lastError: ApiError | null = null;
  for (let attempt = 0; attempt <= maxRetries; attempt++) {
    if (attempt > 0) await new Promise((r) => setTimeout(r, backoffMs(attempt - 1)));
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), TIMEOUT_MS);
    try {
      const headers: Record<string, string> = { Accept: 'application/json' };
      if (opts.body !== undefined) headers['Content-Type'] = 'application/json';
      if (!idempotent && cachedCsrfToken) headers['X-CSRF-TOKEN'] = cachedCsrfToken;
      if (opts.idempotencyKey) headers['Idempotency-Key'] = opts.idempotencyKey;
      const res = await fetch(`${BASE}${path}`, {
        method, credentials: 'include', signal: ctrl.signal, headers,
        body: opts.body !== undefined ? JSON.stringify(opts.body) : undefined,
      });
      const correlationId = res.headers.get('X-Request-Id')
        ?? res.headers.get('X-Correlation-Id') ?? undefined;
      if (res.status === 204) return undefined as T;
      interface ErrorBody {
        code?: string; request_id?: string; correlation_id?: string;
        errors?: Record<string, string[]>; fields?: Record<string, string[]>;
      }
      const data = (await res.json().catch(() => null)) as { error?: ErrorBody } | T | null;
      if (!res.ok) {
        const err = (data as { error?: ErrorBody } | null)?.error;
        const code = err?.code ?? `http.${res.status}`;
        // Stale CSRF token (e.g. after login/logout rotation): refresh once.
        if (res.status === 419 && !idempotent && attempt === 0) {
          await ensureCsrf(true);
          continue;
        }
        lastError = new ApiError(code, keyFor(res.status, code), res.status,
          err?.request_id ?? err?.correlation_id ?? correlationId,
          err?.errors ?? err?.fields, data);
        if (idempotent && res.status >= 500 && attempt < maxRetries) continue;
        throw lastError;
      }
      // Auth mutations rotate the session; drop the cached CSRF token.
      if (path.startsWith('/auth/')) cachedCsrfToken = null;
      return data as T;
    } catch (e) {
      if (e instanceof ApiError) throw e;
      const timedOut = e instanceof DOMException && e.name === 'AbortError';
      lastError = new ApiError(
        timedOut ? 'network.timeout' : 'network.offline',
        timedOut ? 'error.timeout' : 'error.network', 0);
      if (!idempotent || attempt >= maxRetries) throw lastError; // mutations: CSRF retry only, never blind replay
    } finally { clearTimeout(timer); }
  }
  throw lastError ?? new ApiError('unknown', 'error.unknown', 0);
}

export const apiBase = BASE;
