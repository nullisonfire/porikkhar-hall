/**
 * Short-lived HMAC chat tokens, issued by the Laravel API and verified here.
 *
 * Format:  v1.<base64url(JSON claims)>.<base64url(HMAC-SHA256)>
 * The MAC is computed over the ASCII string "v1.<base64url(JSON claims)>"
 * with CHAT_TOKEN_SECRET. Laravel mints the identical token with
 * hash_hmac('sha256', $signingInput, $secret, true) — see README.md.
 *
 * This module is pure (WebCrypto only, no Workers APIs) so it can be unit
 * tested with plain `node --test`. Keep the syntax erasable TypeScript so
 * Node's type stripping can load it directly.
 */

export type ChatRole = "student" | "staff";

export interface ChatClaims {
  /** Token type; must be exactly this string. */
  typ: "support-chat";
  /** User id in MySQL (string form; Laravel ids may exceed JS safe ints). */
  sub: string;
  /** Conversation id, or the literal "inbox" for the staff inbox channel. */
  cid: string;
  role: ChatRole;
  /** Issued-at, unix seconds. */
  iat: number;
  /** Expiry, unix seconds. Connections are closed at expiry (code 4001). */
  exp: number;
  /**
   * Unique token id. Laravel always mints one; the relay requires it and
   * enforces single use (the Durable Object remembers spent jtis until
   * exp), so a leaked connect token cannot be replayed.
   */
  jti?: string;
}

export type TokenErrorCode =
  | "malformed"
  | "bad_signature"
  | "expired"
  | "not_yet_valid"
  | "ttl_too_long"
  | "bad_claims";

export class TokenError extends Error {
  code: TokenErrorCode;
  constructor(code: TokenErrorCode, message: string) {
    super(message);
    this.name = "TokenError";
    this.code = code;
  }
}

/** Tokens are connect tickets, not sessions: cap the lifetime hard. */
export const MAX_TOKEN_TTL_SECONDS = 900; // 15 minutes
const CLOCK_SKEW_SECONDS = 60;
const CONVERSATION_ID_RE = /^[A-Za-z0-9_-]{1,64}$/;

export function isValidConversationId(id: unknown): id is string {
  return typeof id === "string" && CONVERSATION_ID_RE.test(id);
}

function base64UrlEncode(bytes: Uint8Array): string {
  let binary = "";
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

function base64UrlDecode(value: string): Uint8Array {
  if (!/^[A-Za-z0-9_-]+$/.test(value)) {
    throw new TokenError("malformed", "Token segment is not base64url.");
  }
  const padded = value.replace(/-/g, "+").replace(/_/g, "/") +
    "=".repeat((4 - (value.length % 4)) % 4);
  let binary: string;
  try {
    binary = atob(padded);
  } catch {
    throw new TokenError("malformed", "Token segment is not valid base64url.");
  }
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return bytes;
}

async function hmacSha256(secret: string, data: string): Promise<Uint8Array> {
  const key = await crypto.subtle.importKey(
    "raw",
    new TextEncoder().encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"],
  );
  const signature = await crypto.subtle.sign(
    "HMAC",
    key,
    new TextEncoder().encode(data),
  );
  return new Uint8Array(signature);
}

/** Length-checked constant-time comparison. */
export function timingSafeEqual(a: Uint8Array, b: Uint8Array): boolean {
  if (a.length !== b.length) return false;
  let diff = 0;
  for (let i = 0; i < a.length; i++) diff |= (a[i] ?? 0) ^ (b[i] ?? 0);
  return diff === 0;
}

/**
 * Mint a token. Production tokens are minted by Laravel; this exists so the
 * tests (and only the tests) can produce tokens without a PHP runtime.
 */
export async function signChatToken(
  claims: ChatClaims,
  secret: string,
): Promise<string> {
  const payload = base64UrlEncode(
    new TextEncoder().encode(JSON.stringify(claims)),
  );
  const signingInput = `v1.${payload}`;
  const signature = await hmacSha256(secret, signingInput);
  return `${signingInput}.${base64UrlEncode(signature)}`;
}

function validateClaims(raw: unknown, nowSeconds: number): ChatClaims {
  if (typeof raw !== "object" || raw === null) {
    throw new TokenError("bad_claims", "Token claims are not an object.");
  }
  const c = raw as Record<string, unknown>;
  if (c.typ !== "support-chat") {
    throw new TokenError("bad_claims", "Token type is not support-chat.");
  }
  if (typeof c.sub !== "string" || c.sub.length === 0 || c.sub.length > 64) {
    throw new TokenError("bad_claims", "Token subject is invalid.");
  }
  if (!isValidConversationId(c.cid)) {
    throw new TokenError("bad_claims", "Token conversation id is invalid.");
  }
  if (c.role !== "student" && c.role !== "staff") {
    throw new TokenError("bad_claims", "Token role is invalid.");
  }
  if (!Number.isInteger(c.iat) || !Number.isInteger(c.exp)) {
    throw new TokenError("bad_claims", "Token timestamps are invalid.");
  }
  const iat = c.iat as number;
  const exp = c.exp as number;
  if (exp <= iat) {
    throw new TokenError("bad_claims", "Token expiry is not after issue time.");
  }
  if (exp - iat > MAX_TOKEN_TTL_SECONDS) {
    throw new TokenError("ttl_too_long", "Token lifetime exceeds the maximum.");
  }
  if (iat > nowSeconds + CLOCK_SKEW_SECONDS) {
    throw new TokenError("not_yet_valid", "Token is not yet valid.");
  }
  if (exp <= nowSeconds) {
    throw new TokenError("expired", "Token has expired.");
  }
  if (
    c.jti !== undefined &&
    (typeof c.jti !== "string" || !/^[A-Za-z0-9_-]{8,128}$/.test(c.jti))
  ) {
    throw new TokenError("bad_claims", "Token id is invalid.");
  }
  return {
    typ: "support-chat",
    sub: c.sub as string,
    cid: c.cid as string,
    role: c.role as ChatRole,
    iat,
    exp,
    ...(typeof c.jti === "string" ? { jti: c.jti } : {}),
  };
}

/**
 * Verify a token's signature and claims. Throws TokenError on any problem;
 * callers must not distinguish failure reasons to the client beyond the
 * close/status mapping documented in README.md.
 */
export async function verifyChatToken(
  token: string,
  secret: string,
  nowSeconds: number = Math.floor(Date.now() / 1000),
): Promise<ChatClaims> {
  if (typeof token !== "string" || token.length === 0 || token.length > 2048) {
    throw new TokenError("malformed", "Token is missing or oversized.");
  }
  if (!secret) {
    // A missing secret is a deployment error, never a reason to let anyone in.
    throw new TokenError("bad_signature", "Chat token secret is not configured.");
  }
  const parts = token.split(".");
  if (parts.length !== 3 || parts[0] !== "v1") {
    throw new TokenError("malformed", "Token format is not v1.<payload>.<mac>.");
  }
  const payload = parts[1] as string;
  const mac = parts[2] as string;
  const payloadBytes = base64UrlDecode(payload); // malformed, not bad_signature
  const expected = await hmacSha256(secret, `v1.${payload}`);
  const presented = base64UrlDecode(mac);
  if (!timingSafeEqual(expected, presented)) {
    throw new TokenError("bad_signature", "Token signature does not verify.");
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(new TextDecoder().decode(payloadBytes));
  } catch (err) {
    if (err instanceof TokenError) throw err;
    throw new TokenError("malformed", "Token payload is not JSON.");
  }
  return validateClaims(parsed, nowSeconds);
}

/**
 * Verify the Laravel -> Worker internal broadcast signature.
 * Laravel sends:  X-PH-Timestamp: <unix seconds>
 *                 X-PH-Signature: base64url(HMAC-SHA256(secret,
 *                                   "<timestamp>.<raw request body>"))
 * Replays outside a 5-minute window are rejected.
 */
export async function verifyInternalSignature(
  rawBody: string,
  timestampHeader: string | null,
  signatureHeader: string | null,
  secret: string,
  nowSeconds: number = Math.floor(Date.now() / 1000),
): Promise<boolean> {
  if (!secret || !timestampHeader || !signatureHeader) return false;
  if (!/^\d{1,12}$/.test(timestampHeader)) return false;
  const timestamp = Number(timestampHeader);
  if (Math.abs(nowSeconds - timestamp) > 300) return false;
  let presented: Uint8Array;
  try {
    presented = base64UrlDecode(signatureHeader);
  } catch {
    return false;
  }
  const expected = await hmacSha256(secret, `${timestampHeader}.${rawBody}`);
  return timingSafeEqual(expected, presented);
}
