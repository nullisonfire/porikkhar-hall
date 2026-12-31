import { describe, expect, it } from 'vitest';
import { mergeDeviceLimit, parseDeviceLimit } from './device-limit';

const payload = {
  pending_token: 'tok123', max_devices: 2, active_devices: 2, seat_available: false,
  sessions: [{
    fingerprint: 'fp1', device_label: 'Chrome on Windows', ip_address: '203.0.113.10',
    user_agent: 'UA', last_activity: '2026-12-31T08:00:00+06:00',
    is_current: false, session_count: 1,
  }],
};

describe('device-limit payload', () => {
  it('parses the 409 error envelope', () => {
    const parsed = parseDeviceLimit({ error: { code: 'device_limit_reached', device_limit: payload } });
    expect(parsed?.pending_token).toBe('tok123');
    expect(parsed?.seat_available).toBe(false);
    expect(parsed?.sessions[0].device_label).toBe('Chrome on Windows');
  });

  it('parses success body and keeps fallback token on refresh', () => {
    const { pending_token: _drop, ...rest } = payload;
    const parsed = parseDeviceLimit({ device_limit: { ...rest, seat_available: true } }, 'tok123');
    expect(parsed?.pending_token).toBe('tok123');
    expect(parsed?.seat_available).toBe(true);
  });

  it('rejects payloads without a token', () => {
    expect(parseDeviceLimit({ device_limit: { sessions: [] } })).toBeNull();
    expect(parseDeviceLimit(null)).toBeNull();
    expect(parseDeviceLimit({ error: { code: 'invalid_credentials' } })).toBeNull();
  });

  it('merge keeps token and updates seat state', () => {
    const current = parseDeviceLimit({ device_limit: payload })!;
    const next = parseDeviceLimit(
      { device_limit: { ...payload, pending_token: '', seat_available: true, active_devices: 1 } },
      current.pending_token,
    );
    const merged = mergeDeviceLimit(current, next);
    expect(merged.pending_token).toBe('tok123');
    expect(merged.seat_available).toBe(true);
    expect(mergeDeviceLimit(current, null)).toBe(current);
  });
});
