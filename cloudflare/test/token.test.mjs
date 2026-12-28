import { test } from "node:test";
import assert from "node:assert/strict";
import {
  TokenError,
  signChatToken,
  verifyChatToken,
  verifyInternalSignature,
} from "../src/token.ts";

const SECRET = "test-secret-do-not-use-in-production";
const NOW = 1_800_000_000;

function claims(overrides = {}) {
  return {
    typ: "support-chat",
    sub: "42",
    cid: "conv-123",
    role: "student",
    iat: NOW - 10,
    exp: NOW + 300,
    jti: "test-jti",
    ...overrides,
  };
}

async function expectTokenError(promise, code) {
  await assert.rejects(promise, (err) => {
    assert.ok(err instanceof TokenError, `expected TokenError, got ${err}`);
    assert.equal(err.code, code);
    return true;
  });
}

test("valid token verifies and returns claims", async () => {
  const token = await signChatToken(claims(), SECRET);
  const verified = await verifyChatToken(token, SECRET, NOW);
  assert.equal(verified.sub, "42");
  assert.equal(verified.cid, "conv-123");
  assert.equal(verified.role, "student");
  assert.equal(verified.jti, "test-jti");
});

test("expired token is rejected", async () => {
  const token = await signChatToken(
    claims({ iat: NOW - 600, exp: NOW - 1 }),
    SECRET,
  );
  await expectTokenError(verifyChatToken(token, SECRET, NOW), "expired");
});

test("token signed with the wrong secret is rejected", async () => {
  const token = await signChatToken(claims(), "some-other-secret");
  await expectTokenError(verifyChatToken(token, SECRET, NOW), "bad_signature");
});

test("tampered payload is rejected", async () => {
  const token = await signChatToken(claims(), SECRET);
  const [version, payload, mac] = token.split(".");
  const forgedPayload = Buffer.from(
    JSON.stringify(claims({ sub: "1", role: "staff", cid: "inbox" })),
  ).toString("base64url");
  assert.notEqual(forgedPayload, payload);
  await expectTokenError(
    verifyChatToken(`${version}.${forgedPayload}.${mac}`, SECRET, NOW),
    "bad_signature",
  );
});

test("over-long TTL is rejected even with a valid signature", async () => {
  const token = await signChatToken(
    claims({ iat: NOW, exp: NOW + 86_400 }),
    SECRET,
  );
  await expectTokenError(verifyChatToken(token, SECRET, NOW), "ttl_too_long");
});

test("wrong token type and bad role are rejected", async () => {
  const wrongType = await signChatToken(claims({ typ: "session" }), SECRET);
  await expectTokenError(verifyChatToken(wrongType, SECRET, NOW), "bad_claims");
  const badRole = await signChatToken(claims({ role: "root" }), SECRET);
  await expectTokenError(verifyChatToken(badRole, SECRET, NOW), "bad_claims");
});

test("malformed tokens are rejected", async () => {
  await expectTokenError(verifyChatToken("", SECRET, NOW), "malformed");
  await expectTokenError(verifyChatToken("not-a-token", SECRET, NOW), "malformed");
  await expectTokenError(verifyChatToken("v2.abc.def", SECRET, NOW), "malformed");
  await expectTokenError(verifyChatToken("v1.!!!.abc", SECRET, NOW), "malformed");
});

test("missing server secret never verifies", async () => {
  const token = await signChatToken(claims(), SECRET);
  await expectTokenError(verifyChatToken(token, "", NOW), "bad_signature");
});

test("future-issued token beyond clock skew is rejected", async () => {
  const token = await signChatToken(
    claims({ iat: NOW + 3600, exp: NOW + 3900 }),
    SECRET,
  );
  await expectTokenError(verifyChatToken(token, SECRET, NOW), "not_yet_valid");
});

// --- Internal broadcast signature (Laravel -> Worker) ---

async function signInternal(body, timestamp, secret = SECRET) {
  const key = await crypto.subtle.importKey(
    "raw",
    new TextEncoder().encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"],
  );
  const mac = await crypto.subtle.sign(
    "HMAC",
    key,
    new TextEncoder().encode(`${timestamp}.${body}`),
  );
  return Buffer.from(mac).toString("base64url");
}

test("internal signature verifies for the exact body and timestamp", async () => {
  const body = JSON.stringify({ type: "message.created", conversationId: "7" });
  const signature = await signInternal(body, NOW);
  assert.equal(
    await verifyInternalSignature(body, String(NOW), signature, SECRET, NOW),
    true,
  );
});

test("internal signature rejects tampered body, stale timestamp, bad secret", async () => {
  const body = JSON.stringify({ type: "message.created", conversationId: "7" });
  const signature = await signInternal(body, NOW);
  assert.equal(
    await verifyInternalSignature(body + " ", String(NOW), signature, SECRET, NOW),
    false,
  );
  assert.equal(
    await verifyInternalSignature(body, String(NOW - 3600), signature, SECRET, NOW),
    false,
  );
  assert.equal(
    await verifyInternalSignature(body, String(NOW), signature, "wrong", NOW),
    false,
  );
  assert.equal(
    await verifyInternalSignature(body, null, signature, SECRET, NOW),
    false,
  );
  assert.equal(
    await verifyInternalSignature(body, String(NOW), null, SECRET, NOW),
    false,
  );
});

test("malformed jti is rejected (single-use enforcement needs a real id)", async () => {
  for (const jti of ["", "short", "has space in it", "x".repeat(129), 42]) {
    const token = await signChatToken(claims({ jti }), SECRET);
    await expectTokenError(verifyChatToken(token, SECRET, NOW), "bad_claims");
  }
});
