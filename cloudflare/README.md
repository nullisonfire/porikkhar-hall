# Cloudflare slice — Porikkhar Hall

Everything Cloudflare for Porikkhar Hall, per `docs/AUDIT.md` §11.7–§11.10.
Text support chat only — **no audio/video calls, no RealtimeKit** (that is a
WebRTC A/V product billed per participant-minute; this platform does not
need it).

| Piece | What it does | Where it runs |
|---|---|---|
| Durable Objects chat relay (this folder's Worker) | WebSocket fan-out for support chat: presence, typing, persisted-message events | Cloudflare Workers Free |
| R2 bucket | Private file storage (receipts, question images, support attachments incl. voice notes) | Cloudflare R2; **Laravel presigns, Worker is not in the path** |
| CDN cache rules | Cache static assets + public catalog only | Cloudflare zone for `porikkharhall.com` |
| KV (optional) | Public catalog/settings snapshots | Cloudflare KV, written by Laravel on change |
| Upstash Redis (optional) | Rate-limit counters / hot aggregates, MySQL fallback | External free tier; not configured here |

**MySQL via the Laravel API is the only source of truth.** The relay stores
no message history and can be deleted/recreated without data loss.

Free-tier figures below were checked 2026-12-27 (audit §10/§11); limits
change — re-check before relying on them, and design so exhaustion degrades
to polling/MySQL, never to data loss or a surprise bill. On Workers Free,
exceeding a limit makes requests fail until the daily reset rather than
billing you.

---

## 1. Support chat relay (Worker + Durable Objects)

Shared cPanel cannot hold WebSocket connections (PHP workers are
request-scoped, Passenger processes are capped/recycled, no daemons), and
React is only the client — so the socket lives in a Durable Object, one per
conversation, using the **hibernation API** (idle sockets are evicted from
memory and cost ~nothing). Workers Free includes 100,000 requests/day and
100,000 Durable Object requests/day with 13,000 GB-s/day duration, which a
support-chat workload should stay far inside; if it ever does not, the
polling fallback (§1.5) keeps chat working.

### 1.1 Persist-first message flow (the contract)

Clients **never send message bodies over the socket**. That is deliberate:
a socket-sent message could spoof its sender and broadcast text that was
never persisted or authorized.

1. Sender persists via Laravel:
   `POST /api/support/conversations/{id}/messages`
   Laravel checks participant/staff permission, inserts into
   `support_messages` (MySQL), and returns the persisted message
   (server id = ordering/dedup key).
2. Laravel notifies the relay:
   `POST https://<worker-host>/internal/broadcast/<conversationId>`
   with the event JSON below, HMAC-signed (§1.3). If this call fails, chat
   still works — clients recover by `after_id` fetch/polling. Laravel
   should log the failure, not fail the send.
3. The conversation's Durable Object broadcasts the event verbatim to all
   connected participants (including the sender, whose client dedups by
   message id). For a new student message, Laravel also posts
   `inbox.new_message` to `/internal/broadcast/inbox` so staff with the
   inbox open see it without joining every conversation.
4. Reconnect: client fetches
   `GET /api/support/conversations/{id}/messages?after_id=<lastSeenId>`
   from Laravel, then resumes the socket. Ordering is always by server
   message id, never by socket arrival.

Broadcast event shape (relayed verbatim, ≤16 KB, never stored):

```json
{
  "type": "message.created",
  "conversationId": "123",
  "message": {
    "id": 555,
    "senderId": 42,
    "senderRole": "student",
    "body": "…",
    "attachmentId": null,
    "createdAt": "2026-12-27T20:50:00+06:00"
  }
}
```

Allowed event types: `message.created`, `conversation.updated`,
`conversation.assigned`, `conversation.closed`, `inbox.new_message`
(the last only to the inbox room, carrying the conversation it refers to).
Attachments are referenced by `attachmentId` only — never by URL
(audit §11.9). Bodies are relayed transiently; the durable copy is MySQL.

### 1.2 Connecting: short-lived HMAC token

1. Client asks Laravel for a connect token, e.g.
   `POST /api/support/conversations/{id}/chat-token`
   (staff inbox: `POST /api/support/inbox/chat-token`, staff permission
   required). Laravel authorizes, then mints a token valid ≤15 minutes,
   scoped to exactly that conversation (or `inbox`).
2. Client opens the socket:
   - `wss://<worker-host>/chat/<conversationId>` or `wss://<worker-host>/chat/inbox`
   - Token transport: subprotocol header
     `Sec-WebSocket-Protocol: ph-chat, <token>`, i.e.
     `new WebSocket(url, ["ph-chat", token])` (keeps the token out of
     URLs/logs). The `?token=<token>` query parameter is a deprecated
     fallback, accepted only until the frontend switches; do not use it
     in new code.
   - `Origin` must be in `ALLOWED_ORIGINS` (see `wrangler.toml`).
3. On connect the relay sends `presence.snapshot`
   (`{type, conversationId, online: [{userId, role}]}`) and broadcasts
   `presence.join` / `presence.leave` as users come and go. Presence is
   ephemeral and best-effort — never render it as a durable "online" fact
   elsewhere.

Token format (minted by Laravel, verified in `src/token.ts`):

```
v1.<base64url(JSON claims)>.<base64url(HMAC-SHA256(secret, "v1." + payload))>
claims: { "typ": "support-chat", "sub": "<user id>", "cid": "<conversation id|inbox>",
          "role": "student|staff", "iat": <unix>, "exp": <unix>, "jti": "<unique id>" }
```

Laravel minting sketch (secret from `.env`, never in code):

```php
$claims = [
    'typ' => 'support-chat',
    'sub' => (string) $user->id,
    'cid' => (string) $conversation->id,   // or 'inbox' for staff inbox
    'role' => $isStaff ? 'staff' : 'student',
    'iat' => time(),
    'exp' => time() + 600,                 // 10 minutes; relay rejects > 15
    'jti' => Str::uuid()->toString(),
];
$payload = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
$mac = hash_hmac('sha256', "v1.$payload", config('services.chat.token_secret'), true);
$token = "v1.$payload." . rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
```

The relay rejects: bad/expired signature, `typ` other than `support-chat`,
unknown role, lifetime >15 min, missing/malformed `jti`, and any token
whose `cid` does not match the room in the URL (inbox additionally
requires `role: "staff"`). There is no wildcard token. Tokens are
**single-use**: the room's Durable Object remembers each spent `jti`
until the token's `exp` (then an alarm prunes it), and a second connect
with the same token gets `401 chat_token_replayed` — fetch a fresh token
for every (re)connect. Connection caps per room: 20 sockets per
conversation, 100 in the staff inbox, 5 per user per room; excess
connects get `429 too_many_connections` (the token is not burned).
Mid-connection, sockets are closed at token expiry (close code 4001) via
a Durable Object alarm; the client fetches a fresh token and reconnects.

### 1.3 Internal broadcast authentication

Laravel signs every `/internal/broadcast/*` request:

```
X-PH-Timestamp: <unix seconds>
X-PH-Signature: base64url(HMAC-SHA256(CHAT_INTERNAL_SECRET,
                                      "<timestamp>.<raw request body>"))
```

The relay rejects signatures outside a ±5-minute window (replay bound) and
compares MACs in constant time. Use a **different secret** from the chat
token secret, so a leaked connect token can never forge broadcasts.

### 1.4 Client frames, rate limits, close codes

Over the socket, clients may send only ephemeral control frames (≤1 KB):

```json
{"type": "ping"}                          -> relay replies {"type": "pong"}
{"type": "typing", "isTyping": true}      -> fanned out as
  {"type": "typing", "conversationId": "…", "userId": "…",
   "role": "student|staff", "isTyping": true}   (to everyone except sender)
```

Anything else — including attempted message frames — closes the socket.
Per-connection rate limit: **30 control frames per 10 seconds**; exceeding
it closes the socket. (Message-send rate limits belong in Laravel, where
messages are persisted; audit §11.10 abuse controls.)

| Close code | Meaning | Client behaviour |
|---|---|---|
| 1000 | Normal close | — |
| 1008 | Policy violation (bad frame, binary frame) | Do not retry as-is; fall back to polling |
| 1011 | Relay internal error | Back off, reconnect; poll meanwhile |
| 4001 | Token expired | Fetch a fresh token from Laravel, reconnect |
| 4003 | Token does not authorize this room | Do not retry with this token; re-authorize via Laravel |
| 4008 | Rate limited | Back off (≥10 s), then reconnect or poll |

HTTP failures before upgrade: `401 chat_token_missing|chat_token_invalid|chat_token_expired|chat_token_replayed`,
`403 chat_room_forbidden|origin_forbidden`, `426 upgrade_required`,
`429 too_many_connections`,
`404 not_found`, `GET /health` → `{"ok": true, …}`. Error bodies are
`{"error": {"code": "…"}}` with `cache-control: no-store`.

### 1.5 Polling fallback contract (frontend + Laravel side)

The relay is an accelerator, never a dependency. The client must work with
it completely down:

- If the socket cannot connect, drops repeatedly, or closes with
  1008/4008, poll
  `GET /api/support/conversations/{id}/messages?after_id=<lastSeenId>`
  every 2–5 s while the conversation is open (back off when the tab is
  hidden), and the staff inbox list endpoint likewise.
- Sending always goes through the Laravel POST in §1.1, socket or not.
- Typing/presence simply disappear in polling mode; nothing else changes.
- This is also the polling-only alternative (audit §14 decision 2): the
  API supports both transports from day one, so disabling the relay is a
  client transport flag, not a rewrite.

### 1.6 Deploy

```bash
cd cloudflare
npm install            # dev only: wrangler, typescript, workers-types
npm test               # node --test; no network, no wrangler needed
npx wrangler secret put CHAT_TOKEN_SECRET
npx wrangler secret put CHAT_INTERNAL_SECRET
npx wrangler deploy
```

Then point Laravel at the deployed host (custom domain route such as
`chat.porikkharhall.com` is nicer than `*.workers.dev`; add it in the
Cloudflare dashboard / `wrangler.toml` routes when the zone is ready, and
keep `ALLOWED_ORIGINS` in sync with the SPA origin).

---

## 2. R2 storage (presigned by Laravel — Worker not involved)

Uploads and downloads go **browser ⇄ R2 directly** via short-lived
presigned URLs issued by Laravel with the S3-compatible API (audit §11.9).
cPanel never proxies file bytes, and this Worker has no R2 binding and no
upload route. That keeps the free-tier request budget for chat and avoids
a second authorization plane for files.

### 2.1 Bucket setup

1. Create **one private bucket**, e.g. `porikkhar-hall-private`.
   No public access, no `r2.dev` public URL, no custom domain serving it
   publicly. Every read is a short-lived presigned GET issued by Laravel
   after an authorization check (owner / conversation participant / staff
   permission).
2. Create an R2 API token scoped to **that bucket only**
   (Object Read & Write). The Access Key ID / Secret Access Key go in
   Laravel's `.env` on cPanel (names in §5) — never in this repo, never in
   the frontend bundle.
3. Server-chosen object keys only: `purpose/owner/uuid.ext`
   (e.g. `support-attachments/42/9f2c….pdf`, `payment-receipts/…`,
   `question-images/…`). Clients never choose keys, so nothing referenced
   can be overwritten. Laravel records the key on the `attachments` row,
   verifies size + magic bytes on the completion callback, and sweeps
   unverified objects by cron.
4. Presigned PUT constraints where supported: content-type and size bound
   into the signature, expiry in minutes. MIME allowlist per purpose
   (receipts: image/PDF; question images: image; support: the attachment
   types the product allows). Downloads get
   `Content-Disposition: attachment` (or inline only for safe image types),
   `X-Content-Type-Options: nosniff`, and a sandboxing CSP — a stored file
   must never execute in the platform origin.

### 2.2 CORS (browser direct upload)

The browser PUTs to the presigned URL cross-origin, so the bucket needs a
CORS policy. Allow only the platform origins, only the methods presigning
uses, and no credentials:

```json
[
  {
    "AllowedOrigins": ["https://mytube.sectester.xyz", "https://porikkharhall.com", "https://www.porikkharhall.com"],
    "AllowedMethods": ["PUT", "GET", "HEAD"],
    "AllowedHeaders": ["content-type"],
    "ExposeHeaders": ["etag"],
    "MaxAgeSeconds": 3600
  }
]
```

Add a staging origin only while staging exists (remove
`https://mytube.sectester.xyz` at production cutover). Never `"*"` — a
wildcard would let any site drive uploads with a leaked presigned URL.
Set this in Cloudflare dashboard → R2 → bucket → Settings → CORS policy
→ Edit → paste JSON. Without it the browser blocks the direct PUT
(`Failed to fetch`) and uploads never reach R2 — the app now surfaces
this as a distinct "check R2 CORS" message. Note: opening a presigned
**PUT** URL in a browser (GET) correctly returns
`SignatureDoesNotMatch` — it is signed for PUT with exact
Content-Type/Content-Length, not for viewing.

### 2.2a Avatar display + `R2_PUBLIC_URL`

Avatars are public-by-design profile pictures. `GET /auth/me` returns
`user.avatar_url` for a **verified** avatar attachment:

- `R2_PUBLIC_URL` set → stable URL `R2_PUBLIC_URL + '/' + object key`.
  Set it only to a public bucket / custom domain (R2 → bucket →
  Settings → Public access → connect custom domain, e.g.
  `https://cdn.porikkharhall.com`). **Warning:** a public domain on the
  same bucket makes *every* object fetchable by anyone who learns its
  key (payment receipts, support files, backups included — keys are
  unguessable UUIDs, but that is obscurity, not authorization).
  Preferred: leave `R2_PUBLIC_URL` empty (below), or use a separate
  public bucket for avatars only.
- `R2_PUBLIC_URL` empty → 1-hour signed GET against the private bucket,
  refreshed on every `/auth/me`. Works with a fully private bucket;
  this is the recommended default.

No other purpose (payment_receipt, support, question_image, branding)
ever receives a public/display URL — those use only the
permission-scoped `GET /uploads/{id}/download-url`. After editing
`.env`, run `php artisan config:cache` (no frontend rebuild).

### 2.3 Lifecycle rules

- **Abort incomplete multipart uploads** after 1 day.
- **Expire `tmp/` prefix** (if Laravel stages uploads there before
  verification) after 1–2 days. Verified attachments live under their
  purpose prefix and are deleted by Laravel when the owning record is
  deleted — lifecycle rules must not silently delete referenced files.
- No lifecycle expiry on receipts/question images/support attachments;
  retention is a product/legal decision enforced in Laravel, with the
  cron sweep for unverified objects as the safety net.

### 2.4 Free-tier limits (checked 2026-12-27)

R2 free tier, per month: **10 GB-month storage, 1M Class A operations**
(writes/lists), **10M Class B operations** (reads), **egress free**.
That is ample for receipts, question images and support attachments at
launch scale; watch storage growth from voice notes first. Beyond the
free tier R2 is pay-as-you-go per GB-month/operation with free egress —
set a Cloudflare billing alert even though the plan is "everything free",
so growth is a decision, not a surprise. Per-user/purpose quotas in
Laravel (audit §11.9) are the real guard against abuse-driven growth.

---

## 3. CDN cache rules (allowlist only)

Cloudflare in front of `porikkharhall.com` caches **only** what is listed
here. Everything else — authenticated, exam, order, payment, support and
admin responses — is **never cached** (audit §11.7). Cache rules are
allowlist-based: if a path is not below, it bypasses cache, and Laravel
also sends `Cache-Control: private, no-store` on those responses as a
second line of defence.

| Rule | Match | Cache behaviour |
|---|---|---|
| Hashed static assets | `/assets/*` (Vite content-hashed filenames) | Cache, long TTL (1 year), `immutable` |
| SPA shell | `/`, `/index.html` and SPA fallback routes | Cache, short TTL (e.g. 60 s) so deploys land quickly |
| Public catalog GETs | `GET /api/public/*` only (tracks/levels/subjects/plans/announcements) | Cache, short TTL (e.g. 60–300 s); purge or version-bump on admin change |
| Everything else | `/api/*` (all non-public), `/chat/*`, `/internal/*`, any request with `Authorization` or session cookie | **Bypass cache, always** |

Notes:

- The public catalog is the only cacheable API surface, and it must be
  genuinely public: no per-user fields, no answers, no entitlement data
  (audit C2 is what happens when question data leaks to the wrong
  audience — a shared cache must never become that leak).
- Never cache by cookie-varying content; if a response differs per user,
  it is not public and does not belong under `/api/public/*`.
- The chat Worker host (`chat.…` / `*.workers.dev`) gets no cache rules;
  WebSocket upgrades and `/internal/*` must reach the Worker every time.

## 4. KV catalog snapshots (optional)

If public-catalog traffic ever justifies it (audit §11.7): Laravel writes
a JSON snapshot of the public catalog/settings to a KV namespace **on
admin change only**, and reads it (via the Cloudflare API) with MySQL
fallback on any miss/error. Workers Free KV limits (checked 2026-12-27):
100,000 reads/day, **1,000 writes/day**, 1 GB stored — the write limit is
why this is write-on-change snapshots, never per-request caching, sessions
or counters. KV is eventually consistent; a stale catalog for a few
seconds after an admin edit is acceptable, stale exam/payment/support data
would not be — those never go in KV. Not bound in `wrangler.toml`: this
Worker does not read KV.

Upstash Redis (free: 250 MB, 500K commands/month, 10 GB bandwidth,
checked 2026-12-27) is likewise optional and Laravel-side only — rate-limit
counters/hot aggregates with identical MySQL fallback semantics, invisible
to users when absent (audit §11.7). Nothing in this folder depends on it.

---

## 5. Environment variables and secrets (names only)

**Worker secrets** — set with `wrangler secret put`, never committed,
never in `wrangler.toml`:

| Name | Purpose |
|---|---|
| `CHAT_TOKEN_SECRET` | HMAC secret for chat connect tokens; shared with Laravel |
| `CHAT_INTERNAL_SECRET` | HMAC secret for Laravel→relay broadcast calls; shared with Laravel; different value from the above |

**Worker vars** — in `wrangler.toml` `[vars]` (not secret):

| Name | Purpose |
|---|---|
| `ALLOWED_ORIGINS` | Comma-separated browser origins allowed to open chat sockets |
| `ENVIRONMENT` | `production` / `staging` label for logs |

**Laravel `.env` on cPanel** (for reference; owned by the backend slice,
listed here so the two sides stay in sync — names only):

| Name | Purpose |
|---|---|
| `CHAT_RELAY_URL` | Base URL of this Worker (e.g. `https://chat.porikkharhall.com`) |
| `CHAT_TOKEN_SECRET` | Same value as the Worker secret of the same name |
| `CHAT_INTERNAL_SECRET` | Same value as the Worker secret of the same name |
| `R2_ACCOUNT_ID` | Cloudflare account id for the S3-compatible endpoint |
| `R2_ACCESS_KEY_ID` | Bucket-scoped R2 API token key id |
| `R2_SECRET_ACCESS_KEY` | Bucket-scoped R2 API token secret |
| `R2_BUCKET` | Private bucket name |
| `R2_ENDPOINT` | `https://<account-id>.r2.cloudflarestorage.com` |
| `CLOUDFLARE_API_TOKEN` | Only if KV snapshots / cache purge are adopted; scope it to those operations on this zone/account |
| `CLOUDFLARE_ZONE_ID` | Only if cache purge from Laravel is adopted |
| `CLOUDFLARE_KV_NAMESPACE_ID` | Only if KV catalog snapshots are adopted |

Generate the two chat secrets independently (e.g. `openssl rand -hex 32`
each), store them only in the Worker secret store and Laravel's `.env`,
and rotate by setting the new value on both sides (tokens live ≤15
minutes, so rotation downtime is one token lifetime at most).

---

## 6. Tests

```bash
cd cloudflare
npm test        # node --test test/*.test.mjs  (Node >= 22; no network, no wrangler)
```

Pure logic is extracted into `src/token.ts` (token + internal-signature
verification) and `src/protocol.ts` (room routing/authorization, frame and
broadcast validation, rate limiter) precisely so it tests under plain
Node; `src/index.ts` is the thin Workers/Durable Objects shell over it.
`npm run typecheck` needs the dev dependencies installed
(`typescript`, `@cloudflare/workers-types`); the tests do not.
