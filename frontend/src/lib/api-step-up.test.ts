// Global step-up interceptor: a 403 step_up_required on any mutation
// (maintenance toggle was the reported dead-end) must prompt for the
// password and retry the original request with current_password —
// JSON, FormData and DELETE bodies — instead of surfacing a toast with
// nowhere to type. Wrong password re-prompts; cancel rejects; flows
// that already collected a password are never double-prompted.
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  api, ApiError, bodyHasCurrentPassword, registerStepUpHandler, withCurrentPassword,
} from './api';
import type { StepUpHandler } from './api';

const stepUp403 = () => new Response(
  JSON.stringify({ error: { code: 'step_up_required' } }), { status: 403 });
const ok = (data: unknown = { ok: true }) => new Response(
  JSON.stringify(data), { status: 200 });

interface Sent { url: string; method: string; body: unknown }

/** Queue responses for the mutation calls; CSRF bootstrap always succeeds. */
function mockFetch(responses: Response[]): Sent[] {
  const sent: Sent[] = [];
  let i = 0;
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit = {}) => {
    if (String(url).endsWith('/csrf-cookie')) {
      return new Response(JSON.stringify({ csrf_token: 'tok' }), { status: 200 });
    }
    sent.push({ url: String(url), method: init.method ?? 'GET', body: init.body });
    return responses[Math.min(i++, responses.length - 1)];
  }));
  return sent;
}

let unregister: (() => void) | null = null;
function handler(h: StepUpHandler) { unregister = registerStepUpHandler(h); }
afterEach(() => { unregister?.(); unregister = null; vi.unstubAllGlobals(); });

/** Modal stand-in: submits each password in turn until one is accepted. */
const submitPasswords = (...passwords: string[]): StepUpHandler =>
  async (retry) => {
    for (const pw of passwords) if (await retry(pw)) return true;
    return false;
  };

describe('step-up interceptor', () => {
  it('maintenance toggle: prompts and retries PUT with current_password', async () => {
    const sent = mockFetch([stepUp403(), ok({ maintenance: { enabled: true } })]);
    handler(submitPasswords('secret'));
    const res = await api<{ maintenance: { enabled: boolean } }>('/admin/maintenance', {
      method: 'PUT', body: { enabled: true, message_bn: null },
    });
    expect(res.maintenance.enabled).toBe(true);
    expect(sent).toHaveLength(2);
    expect(JSON.parse(sent[0].body as string)).toEqual({ enabled: true, message_bn: null });
    expect(JSON.parse(sent[1].body as string))
      .toEqual({ enabled: true, message_bn: null, current_password: 'secret' });
  });

  it('wrong password re-prompts, then succeeds', async () => {
    const sent = mockFetch([stepUp403(), stepUp403(), ok()]);
    handler(submitPasswords('wrong', 'right'));
    await expect(api('/admin/site-settings', { method: 'PUT', body: { settings: {} } }))
      .resolves.toEqual({ ok: true });
    expect(sent.map((s) => JSON.parse(s.body as string).current_password))
      .toEqual([undefined, 'wrong', 'right']);
  });

  it('cancel rejects with step_up_cancelled and does not retry', async () => {
    const sent = mockFetch([stepUp403()]);
    handler(async () => false);
    const err = await api('/admin/maintenance', { method: 'PUT', body: { enabled: true } })
      .catch((e: unknown) => e);
    expect(err).toBeInstanceOf(ApiError);
    expect((err as ApiError).code).toBe('step_up_cancelled');
    expect((err as ApiError).messageKey).toBe('adm.stepUp.cancelled');
    expect(sent).toHaveLength(1);
  });

  it('FormData upload: clones the form and appends current_password', async () => {
    const sent = mockFetch([stepUp403(), ok()]);
    handler(submitPasswords('secret'));
    const form = new FormData();
    form.append('name', 'Hind');
    form.append('file', new Blob(['font']), 'hind.ttf');
    await api('/admin/root/fonts', { method: 'POST', body: form });
    const retried = sent[1].body as FormData;
    expect(retried).not.toBe(form);
    expect(retried.get('name')).toBe('Hind');
    expect(retried.get('current_password')).toBe('secret');
    expect((retried.get('file') as File).name).toBe('hind.ttf');
    expect(form.get('current_password')).toBeNull(); // caller's form untouched
  });

  it('DELETE with no body retries with a current_password body', async () => {
    const sent = mockFetch([stepUp403(), ok()]);
    handler(submitPasswords('secret'));
    await api('/admin/root/fonts/7', { method: 'DELETE' });
    expect(sent[1].method).toBe('DELETE');
    expect(JSON.parse(sent[1].body as string)).toEqual({ current_password: 'secret' });
  });

  it('DELETE with a body keeps its fields', async () => {
    const sent = mockFetch([stepUp403(), ok()]);
    handler(submitPasswords('secret'));
    await api('/admin/questions/9', { method: 'DELETE', body: { force: true } });
    expect(JSON.parse(sent[1].body as string))
      .toEqual({ force: true, current_password: 'secret' });
  });

  it('does not double-prompt when the flow already collected a password', async () => {
    mockFetch([stepUp403()]);
    const prompt = vi.fn(submitPasswords('other'));
    handler(prompt);
    // e.g. force-delete modal sent a wrong password: its own local
    // handler must see step_up_required and re-prompt in place.
    const err = await api('/admin/questions/9', {
      method: 'DELETE', body: { force: true, current_password: 'wrong' },
    }).catch((e: unknown) => e);
    expect((err as ApiError).code).toBe('step_up_required');
    expect(prompt).not.toHaveBeenCalled();
  });

  it('no handler registered: original error surfaces unchanged', async () => {
    mockFetch([stepUp403()]);
    const err = await api('/admin/maintenance', { method: 'PUT', body: { enabled: true } })
      .catch((e: unknown) => e);
    expect((err as ApiError).code).toBe('step_up_required');
    expect((err as ApiError).messageKey).toBe('error.stepUpRequired');
  });

  it('non-step-up retry failure propagates the real error', async () => {
    mockFetch([stepUp403(), new Response(
      JSON.stringify({ error: { code: 'validation_failed' } }), { status: 422 })]);
    handler(async (retry) => retry('secret'));
    const err = await api('/admin/maintenance', { method: 'PUT', body: { enabled: true } })
      .catch((e: unknown) => e);
    expect((err as ApiError).code).toBe('validation_failed');
  });

  it('stepUp: false opts out', async () => {
    mockFetch([stepUp403()]);
    const prompt = vi.fn(submitPasswords('secret'));
    handler(prompt);
    const err = await api('/admin/maintenance',
      { method: 'PUT', body: { enabled: true }, stepUp: false }).catch((e: unknown) => e);
    expect((err as ApiError).code).toBe('step_up_required');
    expect(prompt).not.toHaveBeenCalled();
  });
});

describe('body helpers', () => {
  it('detects pre-collected passwords in JSON and FormData', () => {
    expect(bodyHasCurrentPassword({ current_password: 'x' })).toBe(true);
    expect(bodyHasCurrentPassword({ current_password: '' })).toBe(false);
    expect(bodyHasCurrentPassword({})).toBe(false);
    expect(bodyHasCurrentPassword(undefined)).toBe(false);
    const form = new FormData(); form.append('current_password', 'x');
    expect(bodyHasCurrentPassword(form)).toBe(true);
  });

  it('withCurrentPassword replaces an empty password and rejects primitives', () => {
    expect(withCurrentPassword({ current_password: '', a: 1 }, 'pw'))
      .toEqual({ current_password: 'pw', a: 1 });
    expect(withCurrentPassword(undefined, 'pw')).toEqual({ current_password: 'pw' });
    expect(withCurrentPassword('raw', 'pw')).toBeNull();
    expect(withCurrentPassword([1, 2], 'pw')).toBeNull();
  });
});
