#!/usr/bin/env node
// Session link regression test (session-link.php): Owlbear gets a code, the person approves it at
// the builder, the extension polls once for a session of its own and uses it as the X-WS-Session
// header (no cookie, no CSRF); a bad header never falls back to the cookie; codes expire and are single use.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, sql } = startCharacterApi("session-link");

async function run() {
  const owlbear = new Client(); // the extension iframe: no cookies ever reach the API
  const user = await signup("player@example.com");
  const other = await signup("other@example.com");

  const start = await owlbear.req("POST", "/auth/link/start", { json: {} });
  assert.equal(start.status, 201, JSON.stringify(start.data));
  const { code, pollToken } = start.data;
  assert.match(code, /^[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/);
  assert.equal((await owlbear.req("POST", "/auth/link/poll", { json: { pollToken } })).data.status, "pending");
  assert.equal((await owlbear.req("POST", "/auth/link/poll", { json: { pollToken: "nope" } })).status, 404);

  // Approving needs a signed-in builder session (cookie + CSRF).
  assert.equal((await new Client().req("POST", "/auth/link/approve", { json: { code } })).status, 403, "no CSRF");
  assert.equal((await user.client.req("POST", "/auth/link/approve", { json: { code: "AAAA-AAAA" } })).status, 404);
  const approved = await user.client.req("POST", "/auth/link/approve", { json: { code: code.toLowerCase().replace("-", " ") } });
  assert.equal(approved.status, 200, JSON.stringify(approved.data));
  assert.equal((await other.client.req("POST", "/auth/link/approve", { json: { code } })).status, 404, "one approval");

  const got = await owlbear.req("POST", "/auth/link/poll", { json: { pollToken } });
  assert.equal(got.data.status, "approved");
  assert.equal(got.data.user.email, "player@example.com");
  const token = got.data.token;
  assert.equal((await owlbear.req("POST", "/auth/link/poll", { json: { pollToken } })).status, 404, "claimed once");

  // The header session: signed in, writes without CSRF.
  const H = { headers: { "X-WS-Session": token } };
  const session = await owlbear.req("GET", "/auth/session", H);
  assert.equal(session.data.user.email, "player@example.com");
  const made = await owlbear.req("POST", "/npc-lists", { ...H, json: { name: "From Owlbear" } });
  assert.equal(made.status, 201, JSON.stringify(made.data));
  assert.equal((await owlbear.req("POST", "/npc-lists", { json: { name: "No header" } })).status, 401);

  // A bad header never falls back to the cookie, and doesn't skip CSRF for the cookie session.
  const bad = { headers: { "X-WS-Session": "not-a-token" } };
  assert.equal((await user.client.req("GET", "/auth/session", bad)).data.user, null);
  assert.equal((await user.client.req("POST", "/npc-lists", { ...bad, json: { name: "x" } })).status, 401);

  // Logging out from Owlbear ends that session only.
  assert.equal((await owlbear.req("POST", "/auth/logout", H)).status, 200);
  assert.equal((await owlbear.req("GET", "/auth/session", H)).data.user, null);
  assert.equal((await user.client.req("GET", "/auth/session")).data.user.email, "player@example.com", "the builder stays signed in");

  // Expired codes can't be approved, and polling says so.
  const late = (await owlbear.req("POST", "/auth/link/start", { json: {} })).data;
  sql("UPDATE session_links SET expires_at = ? WHERE poll_hash IS NOT NULL AND claimed_at IS NULL AND approved_user_id IS NULL", "2000-01-01T00:00:00+00:00");
  assert.equal((await user.client.req("POST", "/auth/link/approve", { json: { code: late.code } })).status, 404);
  assert.equal((await owlbear.req("POST", "/auth/link/poll", { json: { pollToken: late.pollToken } })).status, 410);
}

finish(run, "Session link API regression test passed");
