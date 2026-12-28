/**
 * Pure routing / framing / rate-limit logic for the support-chat relay.
 * No Workers APIs here: everything in this file is unit tested with
 * `node --test` (see test/). Keep the syntax erasable TypeScript.
 */
import { isValidConversationId } from "./token.ts";
import type { ChatClaims } from "./token.ts";

/**
 * WebSocket close codes used by the relay. 4xxx codes are application
 * defined; the client contract for each is documented in README.md.
 */
export const CloseCode = {
  Normal: 1000,
  PolicyViolation: 1008,
  InternalError: 1011,
  /** Token expired (at connect or mid-connection): fetch a fresh token. */
  TokenExpired: 4001,
  /** Token does not authorize this room: do not retry with the same token. */
  ForbiddenRoom: 4003,
  /** Per-connection rate limit exceeded: back off, then polling fallback. */
  RateLimited: 4008,
} as const;

/** Client -> relay frames are tiny control frames only (never messages). */
export const MAX_CLIENT_FRAME_BYTES = 1024;
/** Laravel -> relay broadcast bodies (a persisted message event). */
export const MAX_BROADCAST_BYTES = 16 * 1024;

export type ChatRoute =
  | { kind: "conversation"; conversationId: string }
  | { kind: "inbox" };

/**
 * Parse the public WebSocket path:
 *   /chat/<conversationId>   one Durable Object room per conversation
 *   /chat/inbox              staff-only new-message signal channel
 * Returns null for anything else (the Worker answers 404).
 */
export function parseChatRoute(pathname: string): ChatRoute | null {
  const match = /^\/chat\/([^/]+)$/.exec(pathname);
  if (!match) return null;
  let id: string;
  try {
    id = decodeURIComponent(match[1] as string);
  } catch {
    return null;
  }
  if (id === "inbox") return { kind: "inbox" };
  if (!isValidConversationId(id)) return null;
  return { kind: "conversation", conversationId: id };
}

/**
 * A token authorizes exactly one room: the conversation named in its `cid`
 * claim, or the staff inbox (cid "inbox", staff role only). There is no
 * wildcard and no way to widen scope client-side.
 */
export function authorizeRoom(claims: ChatClaims, route: ChatRoute): boolean {
  if (route.kind === "inbox") {
    return claims.cid === "inbox" && claims.role === "staff";
  }
  return claims.cid === route.conversationId;
}

/** Durable Object name for a route. One object per conversation. */
export function roomNameFor(route: ChatRoute): string {
  return route.kind === "inbox"
    ? "inbox:staff"
    : `conversation:${route.conversationId}`;
}

/** Parse the internal broadcast path: /internal/broadcast/<id|inbox>. */
export function parseBroadcastRoute(pathname: string): ChatRoute | null {
  const match = /^\/internal\/broadcast\/([^/]+)$/.exec(pathname);
  if (!match) return null;
  return parseChatRoute(`/chat/${match[1]}`);
}

export type ClientFrame =
  | { type: "ping" }
  | { type: "typing"; isTyping: boolean };

export type FrameResult =
  | { ok: true; frame: ClientFrame }
  | { ok: false; reason: string };

/**
 * Validate a client -> relay frame.
 *
 * Deliberately, clients CANNOT send chat messages over the socket. A message
 * is persisted first via the Laravel API (MySQL is the source of truth,
 * authorization re-checked there), then Laravel asks the relay to fan the
 * persisted event out. Accepting message bodies from sockets would let a
 * client spoof sender ids and broadcast unpersisted text. The socket only
 * carries ephemeral control frames: ping and typing.
 */
export function parseClientFrame(raw: string): FrameResult {
  if (new TextEncoder().encode(raw).length > MAX_CLIENT_FRAME_BYTES) {
    return { ok: false, reason: "frame_too_large" };
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    return { ok: false, reason: "invalid_json" };
  }
  if (typeof parsed !== "object" || parsed === null) {
    return { ok: false, reason: "not_an_object" };
  }
  const frame = parsed as Record<string, unknown>;
  switch (frame.type) {
    case "ping":
      return { ok: true, frame: { type: "ping" } };
    case "typing":
      if (typeof frame.isTyping !== "boolean") {
        return { ok: false, reason: "typing_requires_boolean" };
      }
      return { ok: true, frame: { type: "typing", isTyping: frame.isTyping } };
    default:
      return { ok: false, reason: "unknown_frame_type" };
  }
}

/** Event types Laravel may ask the relay to fan out. */
export const BROADCAST_EVENT_TYPES = [
  "message.created",
  "conversation.updated",
  "conversation.assigned",
  "conversation.closed",
  "inbox.new_message",
] as const;

export type BroadcastResult =
  | { ok: true; event: Record<string, unknown> }
  | { ok: false; reason: string };

/**
 * Validate a Laravel -> relay broadcast body. The event is relayed verbatim
 * to the room; it is never stored by the Worker/DO. `conversationId` must
 * match the room it is broadcast to (except inbox signals, which carry the
 * conversation id they refer to and go to the staff inbox room).
 */
export function parseBroadcastEvent(
  raw: string,
  route: ChatRoute,
): BroadcastResult {
  if (new TextEncoder().encode(raw).length > MAX_BROADCAST_BYTES) {
    return { ok: false, reason: "broadcast_too_large" };
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    return { ok: false, reason: "invalid_json" };
  }
  if (typeof parsed !== "object" || parsed === null) {
    return { ok: false, reason: "not_an_object" };
  }
  const event = parsed as Record<string, unknown>;
  if (
    typeof event.type !== "string" ||
    !(BROADCAST_EVENT_TYPES as readonly string[]).includes(event.type)
  ) {
    return { ok: false, reason: "unknown_event_type" };
  }
  if (route.kind === "conversation") {
    if (String(event.conversationId) !== route.conversationId) {
      return { ok: false, reason: "conversation_mismatch" };
    }
  } else if (!isValidConversationId(String(event.conversationId))) {
    return { ok: false, reason: "conversation_mismatch" };
  }
  if (event.type === "message.created" || event.type === "inbox.new_message") {
    const message = event.message;
    if (typeof message !== "object" || message === null) {
      return { ok: false, reason: "message_missing" };
    }
    const m = message as Record<string, unknown>;
    // The persisted MySQL id is the ordering/dedup key for clients.
    if (m.id === undefined || m.senderId === undefined) {
      return { ok: false, reason: "message_missing_id_or_sender" };
    }
  }
  return { ok: true, event };
}

/**
 * Fixed-window per-connection rate limiter. State is a plain serializable
 * object so the Durable Object can keep it in the socket attachment and it
 * survives hibernation.
 */
export interface RateLimitState {
  windowStartMs: number;
  count: number;
}

export const RATE_LIMIT = {
  /** Control frames (ping/typing) allowed per window, per connection. */
  maxFrames: 30,
  windowMs: 10_000,
} as const;

export function checkRateLimit(
  state: RateLimitState | undefined,
  nowMs: number,
  maxFrames: number = RATE_LIMIT.maxFrames,
  windowMs: number = RATE_LIMIT.windowMs,
): { allowed: boolean; state: RateLimitState } {
  if (!state || nowMs - state.windowStartMs >= windowMs) {
    return { allowed: true, state: { windowStartMs: nowMs, count: 1 } };
  }
  if (state.count >= maxFrames) {
    return { allowed: false, state };
  }
  return {
    allowed: true,
    state: { windowStartMs: state.windowStartMs, count: state.count + 1 },
  };
}

/**
 * Connection caps per room (one Durable Object per conversation, plus the
 * staff inbox). A conversation room only ever needs the student plus a few
 * staff tabs; the inbox aggregates all staff. Caps bound fan-out cost and
 * stop one leaked/looping client from holding unbounded sockets. Excess
 * connects are rejected before upgrade with 429 too_many_connections; the
 * client falls back to polling and retries later with a fresh token.
 */
export const CONNECTION_CAPS = {
  /** Sockets per conversation room. */
  conversationTotal: 20,
  /** Sockets in the shared staff inbox room. */
  inboxTotal: 100,
  /** Sockets one user may hold in a single room (tabs/devices). */
  perUser: 5,
} as const;

export function checkConnectionCaps(input: {
  /** Sockets currently connected to the room. */
  total: number;
  /** Sockets currently connected for this user in the room. */
  perUser: number;
  isInbox: boolean;
}): { allowed: boolean; reason?: "room_full" | "user_limit" } {
  const totalCap = input.isInbox
    ? CONNECTION_CAPS.inboxTotal
    : CONNECTION_CAPS.conversationTotal;
  if (input.total >= totalCap) return { allowed: false, reason: "room_full" };
  if (input.perUser >= CONNECTION_CAPS.perUser) {
    return { allowed: false, reason: "user_limit" };
  }
  return { allowed: true };
}
