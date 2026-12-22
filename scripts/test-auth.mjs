#!/usr/bin/env node
// Accounts regression test: password rules, email confirmation, per-account login limit, and
// Google sign-in (against a fake Google): proven addresses only, an unconfirmed account with the
// same email loses its password and sessions, the state nonce, and where it may send you back.
import http from "node:http";
import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { startCharacterApi } from "./lib/character-api-test.mjs";

// Fake Google: the code names the profile to return.
const profiles = {
  victim: { sub: "g-victim", email: "victim@example.com", email_verified: true },
  unproven: { sub: "g-unproven", email: "unproven@example.com", email_verified: false },
  fresh: { sub: "g-fresh", email: "fresh@example.com", email_verified: true },
  confirmed: { sub: "g-confirmed", email: "confirmed@example.com", email_verified: true },
};
const google = http.createServer((req, res) => {
  let body = "";
  req.on("data", (d) => { body += d; });
  req.on("end", () => {
    res.setHeader("Content-Type", "application/json");
    if (req.url === "/token") return res.end(JSON.stringify({ access_token: new URLSearchParams(body).get("code") }));
    const who = (req.headers.authorization || "").replace("Bearer ", "");
    res.end(JSON.stringify(profiles[who] ?? {}));
  });
});
await new Promise((r) => google.listen(0, "127.0.0.1", r));
const g = `http://127.0.0.1:${google.address().port}`;

const BUILDER = "https://builder.example.test";
const { Client, signup, sql, finish } = startCharacterApi("auth", {
  WS_BUILDER_URL: BUILDER,
  WS_OAUTH_GOOGLE_CLIENT_ID: "test-client",
  WS_OAUTH_GOOGLE_CLIENT_SECRET: "test-secret",
  WS_OAUTH_GOOGLE_REDIRECT_URI: "http://127.0.0.1/callback",
  WS_OAUTH_GOOGLE_TOKEN_URL: `${g}/token`,
  WS_OAUTH_GOOGLE_USERINFO_URL: `${g}/userinfo`,
});

/** An emailed token of that kind for the user, stored the way the API stores it. */
function plantToken(userId, kind, token, expiresIn = 3600) {
  sql("INSERT INTO password_resets (id, user_id, token_hash, kind, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)",
    `t-${token}`, userId, createHash("sha256").update(token).digest("hex"), kind, new Date().toISOString(), new Date(Date.now() + expiresIn * 1000).toISOString());
}

/** Signs in with the fake Google as `who`, starting from `returnTo`; returns the final response. */
async function googleSignIn(client, who, returnTo = `${BUILDER}/bestiary`) {
  const start = await client.req("GET", `/auth/oauth/google?state=${encodeURIComponent(returnTo)}`, { redirect: "manual" });
  assert.equal(start.status, 302);
  const state = new URL(start.headers.get("location")).searchParams.get("state");
  assert.equal(new URL(start.headers.get("location")).searchParams.get("prompt"), "select_account", "Google shows its account picker");
  return client.req("GET", `/auth/oauth/google?code=${who}&state=${encodeURIComponent(state)}`, { redirect: "manual" });
}

const session = async (c) => (await c.req("GET", "/auth/session")).data.user;

async function run() {
  // Passwords: 8+ characters.
  const short = await new Client().req("POST", "/auth/signup", { json: { email: "short@example.com", password: "1234567" } });
  assert.equal(short.status, 400);
  assert.equal(short.data.error, "password_too_short");
  assert.equal((await new Client().req("POST", "/auth/signup", { json: { email: "a@example.com", password: ["x"] } })).status, 400, "password must be a string");

  // Sign-up: usable at once, not yet confirmed.
  const user = await signup("player@example.com");
  assert.equal((await session(user.client)).emailVerified, false);
  assert.equal((await user.client.req("POST", "/auth/email/resend")).status, 500, "no mail configured in tests: says so");

  // Confirming: a wrong or reset-kind token fails; the right one works once, in any browser.
  plantToken(user.id, "reset", "reset-not-verify");
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: "reset-not-verify" } })).status, 400, "a reset token doesn't confirm");
  plantToken(user.id, "verify", "old-link", -60);
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: "old-link" } })).status, 400, "expired");
  plantToken(user.id, "verify", "good-link");
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: "good-link" } })).status, 200);
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: "good-link" } })).status, 400, "one use");
  assert.equal((await session(user.client)).emailVerified, true);
  assert.equal((await user.client.req("POST", "/auth/email/resend")).status, 409, "already confirmed");

  // A verify token can't reset a password.
  plantToken(user.id, "verify", "verify-not-reset");
  assert.equal((await new Client().req("POST", "/auth/password/reset", { json: { token: "verify-not-reset", newPassword: "Another-pass-1" } })).status, 400);

  // Password reset: the new one must be long enough (and the token survives a refusal); finishing confirms the email.
  const resetter = await signup("resetter@example.com");
  plantToken(resetter.id, "reset", "reset-1");
  assert.equal((await new Client().req("POST", "/auth/password/reset", { json: { token: "reset-1", newPassword: "short" } })).data.error, "password_too_short");
  assert.equal((await new Client().req("POST", "/auth/password/reset", { json: { token: "reset-1", newPassword: "Long-enough-1" } })).status, 200);
  const relogin = await new Client().req("POST", "/auth/login", { json: { email: "resetter@example.com", password: "Long-enough-1" } });
  assert.equal(relogin.status, 200);
  assert.equal(relogin.data.user.emailVerified, true, "a finished reset proves the address");

  // Wrong-typed fields are the caller's mistake: 400, not 500.
  for (const route of ["/auth/signup", "/auth/login", "/auth/password/request"]) {
    const r = await new Client().req("POST", route, { json: { email: [], password: { x: 1 } } });
    assert.equal(r.status, 400, `${route} with an array email: ${JSON.stringify(r.data)}`);
  }
  // The same answer for an address with no account.
  const noAccount = await new Client().req("POST", "/auth/password/request", { json: { email: "nobody-here@example.com" } });
  assert.deepEqual([noAccount.status, noAccount.data], [200, { ok: true }]);

  // Login: at most 10 tries per account per 15 minutes, whatever the address. (X-Forwarded-For
  // is ignored now: Apache's mod_remoteip sets the address. It shows that the header can't reset
  // the limit.)
  for (let i = 0; i < 10; i++) {
    assert.equal((await new Client({ "X-Forwarded-For": `10.0.0.${i}` }).req("POST", "/auth/login", { json: { email: "player@example.com", password: "wrong-password" } })).status, 401);
  }
  assert.equal((await new Client({ "X-Forwarded-For": "10.0.1.1" }).req("POST", "/auth/login", { json: { email: "player@example.com", password: "Passw0rd!123" } })).status, 429, "11th try on the account is refused");

  // Google: the attacker signs up first with the victim's address and stays logged in.
  const attacker = await signup("victim@example.com");
  assert.equal((await session(attacker.client)).email, "victim@example.com");
  const victim = new Client();
  const back = await googleSignIn(victim, "victim");
  assert.equal(back.status, 302);
  assert.equal(back.headers.get("location"), `${BUILDER}/bestiary`);
  const me = await session(victim);
  assert.equal(me.id, attacker.id, "same account (and anything in it)");
  assert.equal(me.emailVerified, true);
  assert.equal(await session(attacker.client), null, "the attacker's session is gone");
  assert.equal((await new Client().req("POST", "/auth/login", { json: { email: "victim@example.com", password: "Passw0rd!123" } })).status, 401, "and so is their password");
  assert.equal((await googleSignIn(new Client(), "victim")).status, 302, "the owner can sign in again");

  // A confirmed account keeps its password when Google joins it.
  const confirmed = await signup("confirmed@example.com");
  sql("UPDATE users SET email_verified_at = ? WHERE id = ?", new Date().toISOString(), confirmed.id);
  assert.equal((await googleSignIn(new Client(), "confirmed")).status, 302);
  assert.ok(await session(confirmed.client), "still signed in");
  assert.equal((await new Client().req("POST", "/auth/login", { json: { email: "confirmed@example.com", password: "Passw0rd!123" } })).status, 200);

  // A new Google account starts confirmed; an address Google hasn't confirmed is refused.
  const fresh = new Client();
  await googleSignIn(fresh, "fresh");
  assert.equal((await session(fresh)).emailVerified, true);
  const unproven = await googleSignIn(new Client(), "unproven");
  assert.equal(unproven.status, 403);
  assert.equal(unproven.data.error, "oauth_email_unverified");

  // The state: a callback without this browser's nonce is refused.
  const starter = new Client();
  const start = await starter.req("GET", `/auth/oauth/google?state=${encodeURIComponent(BUILDER)}`, { redirect: "manual" });
  const state = new URL(start.headers.get("location")).searchParams.get("state");
  assert.equal((await new Client().req("GET", `/auth/oauth/google?code=fresh&state=${encodeURIComponent(state)}`, { redirect: "manual" })).data.error, "oauth_state_mismatch", "someone else's browser");
  assert.equal((await starter.req("GET", `/auth/oauth/google?code=fresh&state=forged.${Buffer.from(BUILDER).toString("base64url")}`, { redirect: "manual" })).data.error, "oauth_state_mismatch", "a made-up nonce");

  // Where it sends you back: only the builder's own origin.
  for (const evil of [`${BUILDER}\\@evil.example/`, `${BUILDER}@evil.example/`, `${BUILDER}.evil.example/`, "https://evil.example/", `${BUILDER}/ok\tx`, "javascript:alert(1)"]) {
    assert.equal((await googleSignIn(new Client(), "fresh", evil)).headers.get("location"), BUILDER, `refused: ${JSON.stringify(evil)}`);
  }
  assert.equal((await googleSignIn(new Client(), "fresh", `${BUILDER}/character/abc?x=1#top`)).headers.get("location"), `${BUILDER}/character/abc?x=1#top`);
}

finish(() => run().finally(() => google.close()), "auth API regression test passed");
