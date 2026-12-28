import { test } from "node:test";
import assert from "node:assert/strict";
import {
  CONNECTION_CAPS,
  authorizeRoom,
  checkConnectionCaps,
  checkRateLimit,
  parseBroadcastEvent,
  parseBroadcastRoute,
  parseChatRoute,
  parseClientFrame,
  roomNameFor,
} from "../src/protocol.ts";

const NOW = 1_800_000_000;
const studentClaims = {
  typ: "support-chat",
  sub: "42",
  cid: "conv-123",
  role: "student",
  iat: NOW,
  exp: NOW + 300,
};
const staffInboxClaims = { ...studentClaims, sub: "7", cid: "inbox", role: "staff" };

// --- Room routing ---

test("conversation and inbox routes parse", () => {
  assert.deepEqual(parseChatRoute("/chat/conv-123"), {
    kind: "conversation",
    conversationId: "conv-123",
  });
  assert.deepEqual(parseChatRoute("/chat/987"), {
    kind: "conversation",
    conversationId: "987",
  });
  assert.deepEqual(parseChatRoute("/chat/inbox"), { kind: "inbox" });
});

test("invalid routes do not parse", () => {
  for (const path of [
    "/chat",
    "/chat/",
    "/chat/a/b",
    "/chat/has space",
    "/chat/%2e%2e",
    "/chat/" + "x".repeat(65),
    "/support/conv-123",
    "/",
  ]) {
    assert.equal(parseChatRoute(path), null, path);
  }
});

test("room names are stable and distinct per conversation", () => {
  assert.equal(roomNameFor({ kind: "inbox" }), "inbox:staff");
  assert.equal(
    roomNameFor({ kind: "conversation", conversationId: "conv-123" }),
    "conversation:conv-123",
  );
  assert.notEqual(
    roomNameFor({ kind: "conversation", conversationId: "a" }),
    roomNameFor({ kind: "conversation", conversationId: "b" }),
  );
});

test("a token authorizes only its own conversation", () => {
  assert.equal(
    authorizeRoom(studentClaims, { kind: "conversation", conversationId: "conv-123" }),
    true,
  );
  assert.equal(
    authorizeRoom(studentClaims, { kind: "conversation", conversationId: "conv-999" }),
    false,
  );
  assert.equal(authorizeRoom(studentClaims, { kind: "inbox" }), false);
});

test("inbox requires staff role and an inbox-scoped token", () => {
  assert.equal(authorizeRoom(staffInboxClaims, { kind: "inbox" }), true);
  // Staff token scoped to one conversation cannot open the inbox.
  assert.equal(
    authorizeRoom({ ...staffInboxClaims, cid: "conv-123" }, { kind: "inbox" }),
    false,
  );
  // A student can never get an inbox token past authorizeRoom.
  assert.equal(
    authorizeRoom({ ...studentClaims, cid: "inbox" }, { kind: "inbox" }),
    false,
  );
  // Inbox token does not double as a conversation token.
  assert.equal(
    authorizeRoom(staffInboxClaims, {
      kind: "conversation",
      conversationId: "conv-123",
    }),
    false,
  );
});

test("broadcast routes parse like chat routes", () => {
  assert.deepEqual(parseBroadcastRoute("/internal/broadcast/conv-123"), {
    kind: "conversation",
    conversationId: "conv-123",
  });
  assert.deepEqual(parseBroadcastRoute("/internal/broadcast/inbox"), {
    kind: "inbox",
  });
  assert.equal(parseBroadcastRoute("/internal/broadcast/a/b"), null);
  assert.equal(parseBroadcastRoute("/chat/conv-123"), null);
});

// --- Client frames: control only, never messages ---

test("ping and typing frames are accepted", () => {
  assert.deepEqual(parseClientFrame('{"type":"ping"}'), {
    ok: true,
    frame: { type: "ping" },
  });
  assert.deepEqual(parseClientFrame('{"type":"typing","isTyping":true}'), {
    ok: true,
    frame: { type: "typing", isTyping: true },
  });
});

test("clients cannot send chat messages over the socket", () => {
  const result = parseClientFrame(
    JSON.stringify({ type: "message.created", message: { id: 1, body: "hi" } }),
  );
  assert.equal(result.ok, false);
  assert.equal(parseClientFrame('{"type":"typing","isTyping":"yes"}').ok, false);
  assert.equal(parseClientFrame("not json").ok, false);
  assert.equal(parseClientFrame('{"type":"ping","pad":"' + "x".repeat(2000) + '"}').ok, false);
});

// --- Broadcast events from Laravel ---

test("persisted message event for the right room is accepted", () => {
  const body = JSON.stringify({
    type: "message.created",
    conversationId: "conv-123",
    message: { id: 555, senderId: 42, body: "Assalamu alaikum" },
  });
  const result = parseBroadcastEvent(body, {
    kind: "conversation",
    conversationId: "conv-123",
  });
  assert.equal(result.ok, true);
});

test("broadcast for a different conversation is rejected", () => {
  const body = JSON.stringify({
    type: "message.created",
    conversationId: "conv-999",
    message: { id: 555, senderId: 42, body: "hi" },
  });
  const result = parseBroadcastEvent(body, {
    kind: "conversation",
    conversationId: "conv-123",
  });
  assert.deepEqual(result, { ok: false, reason: "conversation_mismatch" });
});

test("unknown event types and id-less messages are rejected", () => {
  const route = { kind: "conversation", conversationId: "conv-123" };
  assert.equal(
    parseBroadcastEvent(
      JSON.stringify({ type: "exam.answer", conversationId: "conv-123" }),
      route,
    ).ok,
    false,
  );
  assert.equal(
    parseBroadcastEvent(
      JSON.stringify({
        type: "message.created",
        conversationId: "conv-123",
        message: { body: "no id, not persisted" },
      }),
      route,
    ).ok,
    false,
  );
});

test("inbox signal carries the conversation it refers to", () => {
  const body = JSON.stringify({
    type: "inbox.new_message",
    conversationId: "conv-123",
    message: { id: 555, senderId: 42 },
  });
  assert.equal(parseBroadcastEvent(body, { kind: "inbox" }).ok, true);
});

// --- Rate limiter ---

test("rate limiter allows up to the cap, then blocks within the window", () => {
  let state;
  for (let i = 0; i < 3; i++) {
    const result = checkRateLimit(state, 1_000 + i, 3, 10_000);
    assert.equal(result.allowed, true);
    state = result.state;
  }
  const blocked = checkRateLimit(state, 1_500, 3, 10_000);
  assert.equal(blocked.allowed, false);
});

test("rate limiter resets after the window", () => {
  let { state } = checkRateLimit(undefined, 1_000, 1, 10_000);
  assert.equal(checkRateLimit(state, 2_000, 1, 10_000).allowed, false);
  const after = checkRateLimit(state, 11_000, 1, 10_000);
  assert.equal(after.allowed, true);
  state = after.state;
  assert.equal(state.count, 1);
});

// --- Connection caps ---

test("connection caps bound room size and per-user sockets", () => {
  assert.equal(
    checkConnectionCaps({ total: 0, perUser: 0, isInbox: false }).allowed,
    true,
  );
  assert.deepEqual(
    checkConnectionCaps({
      total: CONNECTION_CAPS.conversationTotal,
      perUser: 0,
      isInbox: false,
    }),
    { allowed: false, reason: "room_full" },
  );
  // The staff inbox room has a higher total cap than a conversation.
  assert.equal(
    checkConnectionCaps({
      total: CONNECTION_CAPS.conversationTotal,
      perUser: 0,
      isInbox: true,
    }).allowed,
    true,
  );
  assert.deepEqual(
    checkConnectionCaps({
      total: CONNECTION_CAPS.inboxTotal,
      perUser: 0,
      isInbox: true,
    }),
    { allowed: false, reason: "room_full" },
  );
  assert.deepEqual(
    checkConnectionCaps({
      total: 1,
      perUser: CONNECTION_CAPS.perUser,
      isInbox: false,
    }),
    { allowed: false, reason: "user_limit" },
  );
});
