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
let csrfInFlight: Promise<void> | null = null;

async function ensureCsrf(force = false): Promise<void> {
  if (cachedCsrfToken && !force) return;
  // Dedupe concurrent bootstrap calls: parallel /csrf-cookie fetches
  // race session creation and can rotate the token under a mutation
  // that already read the older one (419 on Start exam).
  if (csrfInFlight && !force) return csrfInFlight;
  csrfInFlight = (async () => {
    try {
      const res = await fetch(`${BASE}/csrf-cookie`, {
        credentials: 'include', headers: { Accept: 'application/json' },
      });
      const data = (await res.json().catch(() => null)) as { csrf_token?: string } | null;
      if (data?.csrf_token) cachedCsrfToken = data.csrf_token;
    } catch { /* mutation will surface a typed error if this truly failed */ }
  })();
  try { await csrfInFlight; } finally { csrfInFlight = null; }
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
  ai_timeout: 'adm.import.aiTimeout',
  ai_rate_limited: 'adm.import.aiRateLimited',
  ai_unavailable: 'adm.import.aiUnavailable',
  ai_invalid_response: 'adm.import.aiInvalid',
  ai_input_too_large: 'adm.import.aiTooLarge',
  maintenance_mode: 'error.maintenance',
  session_hijack_detected: 'error.sessionHijack',
  no_questions_available: 'setup.eligibleNone',
  conversation_closed: 'support.closedNote',
  font_active: 'adm.app.fontActiveProtected',
  font_limit_reached: 'adm.app.fontLimit',
  review_not_available: 'scheduled.reviewLocked',
  review_participant_only: 'scheduled.participantOnly',
  device_limit_reached: 'auth.deviceLimit.title',
  pending_login_expired: 'auth.deviceLimit.expired',
};

/** Global signals the shell listens for: a 503 maintenance_mode anywhere
 *  swaps the whole UI to the maintenance screen; a hijack 401 shows the
 *  security banner. Detail carries the server maintenance payload. */
export const MAINTENANCE_EVENT = 'ph:maintenance';
export const HIJACK_EVENT = 'ph:session-hijack';
/** Any authed call answered 401 unauthenticated: shell must drop the
 *  signed-in UI immediately instead of looking logged in while every
 *  action says "log in again" (QA session bug). Login/register
 *  credential failures do not fire it. */
export const UNAUTHENTICATED_EVENT = 'ph:unauthenticated';
export const AI_TIMEOUT_MS = 90_000;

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

interface Options {
  method?: string; body?: unknown; idempotencyKey?: string; retries?: number; timeoutMs?: number;
  /** Set false only for flows that collect the password themselves up
   *  front (their body already carries current_password, which also
   *  opts out automatically — see api()). */
  stepUp?: boolean;
}

// --- Global step-up (password confirmation) interceptor ---------------------
// Sensitive admin actions answer 403 step_up_required when the session
// has not confirmed its password within 15 minutes (backend
// Support/ConfirmPassword). Most call sites have no password field, so
// without this the user only saw a "confirm your password" toast with
// nowhere to type it (maintenance toggle dead-end). The shell registers
// a handler that shows a password modal; api() retries the original
// request with current_password injected. The retry callback resolves
// true on success, false on a wrong password (modal stays open and
// re-prompts), and throws any other error. The handler resolves false
// when the user cancels.
export type StepUpRetry = (password: string) => Promise<boolean>;
export type StepUpHandler = (retry: StepUpRetry) => Promise<boolean>;

let stepUpHandler: StepUpHandler | null = null;

export function registerStepUpHandler(handler: StepUpHandler): () => void {
  stepUpHandler = handler;
  return () => { if (stepUpHandler === handler) stepUpHandler = null; };
}

function isFormData(body: unknown): body is FormData {
  return typeof FormData !== 'undefined' && body instanceof FormData;
}

function isPlainObject(body: unknown): body is Record<string, unknown> {
  return typeof body === 'object' && body !== null && !Array.isArray(body) && !isFormData(body);
}

/** True when the caller already collected a password (force-delete,
 *  voucher mint, …): those flows handle step_up_required locally, so
 *  the global modal must not double-prompt on top of theirs. */
export function bodyHasCurrentPassword(body: unknown): boolean {
  if (isFormData(body)) return String(body.get('current_password') ?? '') !== '';
  if (isPlainObject(body)) return String(body.current_password ?? '') !== '';
  return false;
}

/** Original body + current_password, or null when the body shape cannot
 *  carry it (primitive/array). FormData is cloned, never mutated. */
export function withCurrentPassword(body: unknown, password: string): unknown | null {
  if (body === undefined) return { current_password: password };
  if (isFormData(body)) {
    const clone = new FormData();
    body.forEach((value, key) => { if (key !== 'current_password') clone.append(key, value); });
    clone.append('current_password', password);
    return clone;
  }
  if (isPlainObject(body)) return { ...body, current_password: password };
  return null;
}

export async function api<T>(path: string, opts: Options = {}): Promise<T> {
  try {
    return await apiRequest<T>(path, opts);
  } catch (e) {
    const method = opts.method ?? 'GET';
    const eligible = e instanceof ApiError && e.code === 'step_up_required'
      && stepUpHandler !== null && opts.stepUp !== false
      && method !== 'GET' && method !== 'HEAD'
      && !bodyHasCurrentPassword(opts.body)
      && withCurrentPassword(opts.body, '') !== null;
    if (!eligible) throw e;
    let result: T;
    const completed = await stepUpHandler!(async (password) => {
      try {
        result = await apiRequest<T>(path,
          { ...opts, body: withCurrentPassword(opts.body, password) });
        return true;
      } catch (retryError) {
        if (retryError instanceof ApiError && retryError.code === 'step_up_required') {
          return false; // wrong password: modal re-prompts
        }
        throw retryError;
      }
    });
    if (!completed) {
      throw new ApiError('step_up_cancelled', 'adm.stepUp.cancelled', 403,
        (e as ApiError).correlationId);
    }
    return result!;
  }
}

async function apiRequest<T>(path: string, opts: Options = {}): Promise<T> {
  const method = opts.method ?? 'GET';
  const idempotent = method === 'GET' || method === 'HEAD';
  const maxRetries = opts.retries ?? (idempotent ? 2 : 1); // +1 = CSRF-refresh retry
  if (!idempotent) await ensureCsrf();

  let lastError: ApiError | null = null;
  for (let attempt = 0; attempt <= maxRetries; attempt++) {
    if (attempt > 0) await new Promise((r) => setTimeout(r, backoffMs(attempt - 1)));
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), opts.timeoutMs ?? TIMEOUT_MS);
    try {
      const headers: Record<string, string> = { Accept: 'application/json' };
      const isForm = typeof FormData !== 'undefined' && opts.body instanceof FormData;
      if (opts.body !== undefined && !isForm) headers['Content-Type'] = 'application/json';
      if (!idempotent && cachedCsrfToken) headers['X-CSRF-TOKEN'] = cachedCsrfToken;
      if (opts.idempotencyKey) headers['Idempotency-Key'] = opts.idempotencyKey;
      const res = await fetch(`${BASE}${path}`, {
        method, credentials: 'include', signal: ctrl.signal, headers,
        body: opts.body === undefined ? undefined
          : isForm ? opts.body as FormData : JSON.stringify(opts.body),
      });
      const correlationId = res.headers.get('X-Request-Id')
        ?? res.headers.get('X-Correlation-Id') ?? undefined;
      if (res.status === 204) return undefined as T;
      interface ErrorBody {
        code?: string; request_id?: string; correlation_id?: string;
        errors?: Record<string, string[]>; fields?: Record<string, string[]>;
        maintenance?: unknown; max_chars?: number; received_chars?: number;
      }
      const data = (await res.json().catch(() => null)) as { error?: ErrorBody } | T | null;
      if (!res.ok) {
        const err = (data as { error?: ErrorBody } | null)?.error;
        const code = err?.code ?? `http.${res.status}`;
        // Stale CSRF token (e.g. after login/logout rotation): refresh once.
        if (res.status === 419 && !idempotent && attempt < maxRetries) {
          await ensureCsrf(true);
          continue;
        }
        if (code === 'maintenance_mode' && typeof window !== 'undefined') {
          window.dispatchEvent(new CustomEvent(MAINTENANCE_EVENT,
            { detail: err?.maintenance ?? null }));
        }
        if (code === 'session_hijack_detected' && typeof window !== 'undefined') {
          window.dispatchEvent(new CustomEvent(HIJACK_EVENT));
        }
        if (res.status === 401 && code === 'unauthenticated'
          && !path.startsWith('/auth/login') && !path.startsWith('/auth/register')
          && typeof window !== 'undefined') {
          window.dispatchEvent(new CustomEvent(UNAUTHENTICATED_EVENT));
        }
        lastError = new ApiError(code, keyFor(res.status, code), res.status,
          err?.request_id ?? err?.correlation_id ?? correlationId,
          err?.errors ?? err?.fields, data);
        if (idempotent && res.status >= 500 && code !== 'maintenance_mode' && attempt < maxRetries) continue;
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
