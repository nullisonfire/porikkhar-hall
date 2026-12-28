/**
 * Porikkhar Hall — support TEXT chat relay (Cloudflare Worker + Durable
 * Objects). Audit §11.10. No audio/video, no RealtimeKit.
 *
 * The relay is fan-out only. MySQL (via the Laravel API on cPanel) is the
 * source of truth:
 *   1. Client persists a message:  POST /api/support/conversations/{id}/messages
 *   2. Laravel authorizes + inserts into support_messages, then calls
 *      POST /internal/broadcast/<conversationId> on this Worker (HMAC signed).
 *   3. The conversation's Durable Object broadcasts the persisted event to
 *      connected participants. No message history is stored here; a
 *      recreated DO loses nothing. Reconnecting clients fetch missed
 *      messages from Laravel with ?after_id=<last seen id>, and poll the
 *      same endpoint if this relay is unreachable (polling fallback
 *      contract in README.md).
 *
 * Clients connect with a short-lived, single-use HMAC token minted by
 * Laravel (src/token.ts); the DO remembers each spent token id (jti)
 * until its expiry to reject replays, and caps sockets per room/user.
 * Over the socket clients may only send ping/typing frames.
 */
import {
  TokenError,
  verifyChatToken,
  verifyInternalSignature,
} from "./token";
import type { ChatClaims } from "./token";
import {
  CloseCode,
  authorizeRoom,
  checkConnectionCaps,
  checkRateLimit,
  parseBroadcastEvent,
  parseBroadcastRoute,
  parseChatRoute,
  parseClientFrame,
  roomNameFor,
} from "./protocol";
import type { ChatRoute, RateLimitState } from "./protocol";

export interface Env {
  SUPPORT_ROOMS: DurableObjectNamespace;
  /** Secret: shared with Laravel, mints/verifies chat connect tokens. */
  CHAT_TOKEN_SECRET: string;
  /** Secret: shared with Laravel, signs internal broadcast requests. */
  CHAT_INTERNAL_SECRET: string;
  /** Comma-separated browser origins allowed to open sockets. */
  ALLOWED_ORIGINS?: string;
  ENVIRONMENT?: string;
}

interface SocketAttachment {
  userId: string;
  role: ChatClaims["role"];
  conversationId: string;
  /** Unix seconds; the socket is closed with 4001 at this time. */
  exp: number;
  rate: RateLimitState | undefined;
}

function json(status: number, body: Record<string, unknown>): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "content-type": "application/json", "cache-control": "no-store" },
  });
}

function originAllowed(request: Request, env: Env): boolean {
  const configured = (env.ALLOWED_ORIGINS ?? "")
    .split(",")
    .map((origin) => origin.trim())
    .filter(Boolean);
  if (configured.length === 0) return true; // rely on token auth alone
  const origin = request.headers.get("origin");
  // Browsers always send Origin on WebSocket handshakes. A missing Origin
  // with an allowlist configured means a non-browser client: reject.
  return origin !== null && configured.includes(origin);
}

/**
 * Token transport: the Sec-WebSocket-Protocol header ("ph-chat, <token>")
 * so the token never lands in URLs/logs. The ?token= query parameter is
 * still accepted as a deprecated fallback until the frontend switches to
 * the subprotocol form (`new WebSocket(url, ["ph-chat", token])`); remove
 * the fallback once it has. Tokens live <= 5 minutes as minted, authorize
 * one conversation only, and are single-use (jti), which bounds the
 * exposure either way.
 */
function extractToken(request: Request, url: URL): string | null {
  const protocols = request.headers.get("sec-websocket-protocol");
  if (protocols) {
    const parts = protocols.split(",").map((part) => part.trim());
    const marker = parts.indexOf("ph-chat");
    const candidate = marker >= 0 ? parts[marker + 1] : undefined;
    if (candidate) return candidate;
  }
  return null; // query-string tokens removed: they leak into logs/history
}

async function handleChatUpgrade(
  request: Request,
  env: Env,
  route: ChatRoute,
  url: URL,
): Promise<Response> {
  if (request.headers.get("upgrade")?.toLowerCase() !== "websocket") {
    return json(426, { error: { code: "upgrade_required" } });
  }
  if (!originAllowed(request, env)) {
    return json(403, { error: { code: "origin_forbidden" } });
  }
  const token = extractToken(request, url);
  if (!token) {
    return json(401, { error: { code: "chat_token_missing" } });
  }
  let claims: ChatClaims;
  try {
    claims = await verifyChatToken(token, env.CHAT_TOKEN_SECRET);
  } catch (err) {
    const expired = err instanceof TokenError && err.code === "expired";
    return json(401, {
      error: { code: expired ? "chat_token_expired" : "chat_token_invalid" },
    });
  }
  if (!authorizeRoom(claims, route)) {
    return json(403, { error: { code: "chat_room_forbidden" } });
  }
  if (!claims.jti) {
    // Laravel always mints a jti; without one single use cannot be
    // enforced, so the token is not acceptable as a connect ticket.
    return json(401, { error: { code: "chat_token_invalid" } });
  }
  const room = env.SUPPORT_ROOMS.get(
    env.SUPPORT_ROOMS.idFromName(roomNameFor(route)),
  );
  // Hand the verified claims to the DO over the internal stub request.
  // This request never leaves Cloudflare; clients cannot reach the DO
  // except through this Worker.
  const internal = new Request("https://do/connect", {
    headers: {
      upgrade: "websocket",
      "x-ph-user-id": claims.sub,
      "x-ph-role": claims.role,
      "x-ph-conversation-id": claims.cid,
      "x-ph-exp": String(claims.exp),
      "x-ph-jti": claims.jti,
    },
  });
  return room.fetch(internal);
}

async function handleInternalBroadcast(
  request: Request,
  env: Env,
  route: ChatRoute,
): Promise<Response> {
  const rawBody = await request.text();
  const verified = await verifyInternalSignature(
    rawBody,
    request.headers.get("x-ph-timestamp"),
    request.headers.get("x-ph-signature"),
    env.CHAT_INTERNAL_SECRET,
  );
  if (!verified) {
    return json(401, { error: { code: "internal_signature_invalid" } });
  }
  const parsed = parseBroadcastEvent(rawBody, route);
  if (!parsed.ok) {
    return json(422, { error: { code: "broadcast_invalid", reason: parsed.reason } });
  }
  const room = env.SUPPORT_ROOMS.get(
    env.SUPPORT_ROOMS.idFromName(roomNameFor(route)),
  );
  return room.fetch(
    new Request("https://do/broadcast", {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify(parsed.event),
    }),
  );
}

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const url = new URL(request.url);
    if (url.pathname === "/health" && request.method === "GET") {
      return json(200, { ok: true, service: "porikkhar-hall-chat-relay" });
    }
    const chatRoute = parseChatRoute(url.pathname);
    if (chatRoute && request.method === "GET") {
      return handleChatUpgrade(request, env, chatRoute, url);
    }
    const broadcastRoute = parseBroadcastRoute(url.pathname);
    if (broadcastRoute && request.method === "POST") {
      return handleInternalBroadcast(request, env, broadcastRoute);
    }
    return json(404, { error: { code: "not_found" } });
  },
};

/**
 * One Durable Object per conversation (plus one staff inbox object).
 * Uses the WebSocket hibernation API: idle sockets are evicted from memory
 * and cost ~nothing against the Workers Free tier. All per-socket state
 * lives in the serialized attachment, never in instance fields, so it
 * survives hibernation. Message history is never stored here.
 */
export class SupportRoom {
  private ctx: DurableObjectState;

  constructor(ctx: DurableObjectState, _env: Env) {
    this.ctx = ctx;
  }

  async fetch(request: Request): Promise<Response> {
    const url = new URL(request.url);
    if (url.pathname === "/connect") return this.handleConnect(request);
    if (url.pathname === "/broadcast" && request.method === "POST") {
      return this.handleBroadcast(request);
    }
    return json(404, { error: { code: "not_found" } });
  }

  private async handleConnect(request: Request): Promise<Response> {
    if (request.headers.get("upgrade")?.toLowerCase() !== "websocket") {
      return json(426, { error: { code: "upgrade_required" } });
    }
    const attachment: SocketAttachment = {
      userId: request.headers.get("x-ph-user-id") ?? "",
      role: request.headers.get("x-ph-role") === "staff" ? "staff" : "student",
      conversationId: request.headers.get("x-ph-conversation-id") ?? "",
      exp: Number(request.headers.get("x-ph-exp") ?? "0"),
      rate: undefined,
    };
    const jti = request.headers.get("x-ph-jti") ?? "";
    if (!attachment.userId || !attachment.conversationId || !attachment.exp || !jti) {
      return json(401, { error: { code: "chat_token_invalid" } });
    }

    // Connection caps first, so a connect rejected for capacity does not
    // burn its single-use token; the client can retry the same token once
    // a slot frees (still inside its short lifetime).
    const caps = checkConnectionCaps({
      total: this.ctx.getWebSockets().length,
      perUser: this.ctx.getWebSockets(`user:${attachment.userId}`).length,
      isInbox: attachment.conversationId === "inbox",
    });
    if (!caps.allowed) {
      return json(429, {
        error: { code: "too_many_connections", reason: caps.reason },
      });
    }

    // Single use: remember the spent jti until the token would have
    // expired anyway, then the alarm prunes it. Awaited storage operations
    // engage the DO input gate, so two simultaneous connects presenting
    // the same token cannot both pass the check-then-store sequence.
    const jtiKey = `jti:${jti}`;
    if ((await this.ctx.storage.get<number>(jtiKey)) !== undefined) {
      return json(401, { error: { code: "chat_token_replayed" } });
    }
    await this.ctx.storage.put(jtiKey, attachment.exp);

    const pair = new WebSocketPair();
    const client = pair[0] as WebSocket;
    const server = pair[1] as WebSocket;
    // Tags let us find a user's sockets after hibernation without state.
    this.ctx.acceptWebSocket(server, [`user:${attachment.userId}`]);
    server.serializeAttachment(attachment);

    server.send(
      JSON.stringify({
        type: "presence.snapshot",
        conversationId: attachment.conversationId,
        online: this.onlineUsers(),
      }),
    );
    this.broadcast(
      {
        type: "presence.join",
        conversationId: attachment.conversationId,
        userId: attachment.userId,
        role: attachment.role,
      },
      server,
    );
    void this.scheduleExpiryAlarm();
    return new Response(null, {
      status: 101,
      webSocket: client,
      headers: { "sec-websocket-protocol": "ph-chat" },
    });
  }

  private async handleBroadcast(request: Request): Promise<Response> {
    // Body was signature- and shape-verified by the Worker. Fan out only.
    const event = await request.text();
    let delivered = 0;
    for (const socket of this.ctx.getWebSockets()) {
      try {
        socket.send(event);
        delivered++;
      } catch {
        // Socket died between listing and sending; close handler cleans up.
      }
    }
    return json(200, { ok: true, delivered });
  }

  async webSocketMessage(socket: WebSocket, message: string | ArrayBuffer): Promise<void> {
    const attachment = socket.deserializeAttachment() as SocketAttachment | null;
    if (!attachment) {
      socket.close(CloseCode.PolicyViolation, "unknown connection");
      return;
    }
    if (attachment.exp <= Math.floor(Date.now() / 1000)) {
      socket.close(CloseCode.TokenExpired, "token expired");
      return;
    }
    const { allowed, state } = checkRateLimit(attachment.rate, Date.now());
    attachment.rate = state;
    socket.serializeAttachment(attachment);
    if (!allowed) {
      socket.close(CloseCode.RateLimited, "rate limit exceeded");
      return;
    }
    if (typeof message !== "string") {
      socket.close(CloseCode.PolicyViolation, "text frames only");
      return;
    }
    const parsed = parseClientFrame(message);
    if (!parsed.ok) {
      // Includes attempts to send chat messages over the socket: messages
      // are persisted via Laravel first, never relayed from clients.
      socket.close(CloseCode.PolicyViolation, parsed.reason);
      return;
    }
    if (parsed.frame.type === "ping") {
      socket.send(JSON.stringify({ type: "pong" }));
      return;
    }
    // Typing is ephemeral: fan out to everyone except the sender.
    this.broadcast(
      {
        type: "typing",
        conversationId: attachment.conversationId,
        userId: attachment.userId,
        role: attachment.role,
        isTyping: parsed.frame.isTyping,
      },
      socket,
    );
  }

  async webSocketClose(socket: WebSocket): Promise<void> {
    this.announceLeaveIfLastSocket(socket);
  }

  async webSocketError(socket: WebSocket): Promise<void> {
    this.announceLeaveIfLastSocket(socket);
  }

  /**
   * Close sockets whose connect token has expired, prune spent jtis whose
   * tokens have expired, and reschedule for whatever remains.
   */
  async alarm(): Promise<void> {
    const now = Math.floor(Date.now() / 1000);
    for (const socket of this.ctx.getWebSockets()) {
      const attachment = socket.deserializeAttachment() as SocketAttachment | null;
      if (attachment && attachment.exp <= now) {
        try {
          socket.close(CloseCode.TokenExpired, "token expired");
        } catch {
          // Already gone.
        }
      }
    }
    const spent = await this.ctx.storage.list<number>({ prefix: "jti:" });
    const expiredKeys = [...spent.entries()]
      .filter(([, exp]) => exp <= now)
      .map(([key]) => key);
    if (expiredKeys.length > 0) {
      await this.ctx.storage.delete(expiredKeys);
    }
    await this.scheduleExpiryAlarm();
  }

  private async scheduleExpiryAlarm(): Promise<void> {
    let earliest: number | null = null;
    const consider = (exp: number): void => {
      if (earliest === null || exp < earliest) earliest = exp;
    };
    for (const socket of this.ctx.getWebSockets()) {
      const attachment = socket.deserializeAttachment() as SocketAttachment | null;
      if (attachment) consider(attachment.exp);
    }
    // Spent jtis also need a wakeup so they are pruned at exp even when
    // every socket has already disconnected.
    const spent = await this.ctx.storage.list<number>({ prefix: "jti:" });
    for (const exp of spent.values()) consider(exp);
    if (earliest !== null) {
      await this.ctx.storage.setAlarm(earliest * 1000);
    }
  }

  private onlineUsers(): Array<{ userId: string; role: string }> {
    const seen = new Map<string, string>();
    for (const socket of this.ctx.getWebSockets()) {
      const attachment = socket.deserializeAttachment() as SocketAttachment | null;
      if (attachment) seen.set(attachment.userId, attachment.role);
    }
    return [...seen.entries()].map(([userId, role]) => ({ userId, role }));
  }

  private announceLeaveIfLastSocket(closing: WebSocket): void {
    const attachment = closing.deserializeAttachment() as SocketAttachment | null;
    if (!attachment) return;
    const remaining = this.ctx
      .getWebSockets(`user:${attachment.userId}`)
      .filter((socket) => socket !== closing);
    if (remaining.length === 0) {
      this.broadcast(
        {
          type: "presence.leave",
          conversationId: attachment.conversationId,
          userId: attachment.userId,
          role: attachment.role,
        },
        closing,
      );
    }
  }

  private broadcast(event: Record<string, unknown>, except?: WebSocket): void {
    const payload = JSON.stringify(event);
    for (const socket of this.ctx.getWebSockets()) {
      if (socket === except) continue;
      try {
        socket.send(payload);
      } catch {
        // Dead socket; its close/error handler announces the leave.
      }
    }
  }
}
