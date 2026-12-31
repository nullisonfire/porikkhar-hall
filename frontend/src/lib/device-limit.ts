// Max-device pending-login payload (backend DeviceLimitService).
// The Continue button is enabled only when the server says a seat is
// free; the server re-counts on continue regardless, so removing the
// disabled attribute in devtools cannot force entry.
export interface DeviceSession {
  fingerprint: string;
  device_label: string;
  ip_address: string;
  user_agent: string;
  last_activity: string;
  is_current: boolean;
  session_count: number;
}

export interface DeviceLimitPayload {
  pending_token: string;
  max_devices: number;
  active_devices: number;
  seat_available: boolean;
  sessions: DeviceSession[];
}

function isRecord(v: unknown): v is Record<string, unknown> {
  return typeof v === 'object' && v !== null && !Array.isArray(v);
}

/** Parse a device_limit object from a success body or error envelope. */
export function parseDeviceLimit(raw: unknown, fallbackToken = ''): DeviceLimitPayload | null {
  const root = isRecord(raw) ? raw : null;
  const err = root && isRecord(root.error) ? root.error : null;
  const dl = (root && isRecord(root.device_limit) ? root.device_limit : null)
    ?? (err && isRecord(err.device_limit) ? err.device_limit : null);
  if (!dl) return null;
  const token = typeof dl.pending_token === 'string' && dl.pending_token
    ? dl.pending_token : fallbackToken;
  if (!token) return null;
  const sessions = Array.isArray(dl.sessions) ? dl.sessions.filter(isRecord).map((s) => ({
    fingerprint: String(s.fingerprint ?? ''),
    device_label: String(s.device_label ?? ''),
    ip_address: String(s.ip_address ?? ''),
    user_agent: String(s.user_agent ?? ''),
    last_activity: String(s.last_activity ?? ''),
    is_current: s.is_current === true,
    session_count: Number(s.session_count ?? 1) || 1,
  })).filter((s) => s.fingerprint !== '') : [];
  return {
    pending_token: token,
    max_devices: Number(dl.max_devices ?? 0) || 0,
    active_devices: Number(dl.active_devices ?? sessions.length) || 0,
    seat_available: dl.seat_available === true,
    sessions,
  };
}

/** Merge a refreshed payload, keeping the pending token. */
export function mergeDeviceLimit(
  current: DeviceLimitPayload, next: DeviceLimitPayload | null,
): DeviceLimitPayload {
  if (!next) return current;
  return { ...next, pending_token: next.pending_token || current.pending_token };
}
