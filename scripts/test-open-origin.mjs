#!/usr/bin/env node
// Open-origin regression test (index.php apply_cors_headers, session-link.php): a page at an
// address we don't list (a Foundry VTT server on someone's own network) may call the API, but
// never with credentials: its requests ignore the session cookie, and only the X-WS-Session header
// a session link gave it signs it in. Session links record where they were made, and the builder
// can check that before the person confirms. Listed origins work as before; "null" origins don't.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, sql, finish } = startCharacterApi("open-origin");
const FOUNDRY = "http://192.168.0.60:30000";
const at = (origin, extra = {}) => ({ ...extra, headers: { Origin: origin, ...(extra.headers ?? {}) } });

async function run() {
  const user = await signup("gm@example.com");
  const foundry = new Client({ Origin: FOUNDRY });

  // CORS: echoed for any web origin, credentials only for listed ones.
  const pre = await foundry.req("OPTIONS", "/auth/session", { headers: { "Access-Control-Request-Method": "POST", "Access-Control-Request-Headers": "content-type, x-ws-session" } });
  assert.equal(pre.status, 204);
  assert.equal(pre.headers.get("access-control-allow-origin"), FOUNDRY);
  assert.equal(pre.headers.get("access-control-allow-credentials"), null, "no credentials for unlisted origins");
  assert.match(pre.headers.get("access-control-allow-headers"), /X-Ws-Session|X-WS-Session/i);
  const listed = await new Client().req("GET", "/auth/session", at("https://builder.whisperspace.com"));
  assert.equal(listed.headers.get("access-control-allow-credentials"), "true");
  // A browser asks first which methods it may use: every one the API answers to (Apache's answer on live has to match).
  for (const origin of [FOUNDRY, "https://builder.whisperspace.com"]) {
    const ask = await new Client().req("OPTIONS", "/account/preferences", at(origin, { headers: { "Access-Control-Request-Method": "PATCH" } }));
    assert.deepEqual(ask.headers.get("access-control-allow-methods").split(/,\s*/).sort(), ["DELETE", "GET", "OPTIONS", "PATCH", "POST", "PUT"], origin);
  }
  for (const bad of ["null", "chrome-extension://abc", "javascript:alert(1)"]) {
    assert.equal((await new Client().req("GET", "/auth/session", at(bad))).status, 403, bad);
  }

  // The builder's cookie session means nothing from an unlisted origin, even with its CSRF token.
  assert.equal((await user.client.req("GET", "/auth/session")).data.user.email, "gm@example.com");
  assert.equal((await user.client.req("GET", "/auth/session", at(FOUNDRY))).data.user, null, "cookie ignored");
  assert.ok([401, 403].includes((await user.client.req("POST", "/npc-lists", at(FOUNDRY, { json: { name: "x" } }))).status), "refused: no cookie there");

  // A session link made there says so; the builder checks it before confirming.
  const start = await foundry.req("POST", "/auth/link/start", { json: { app: "foundry" } });
  assert.equal(start.status, 201, JSON.stringify(start.data));
  assert.equal(start.headers.get("access-control-allow-origin"), FOUNDRY);
  const { code, pollToken } = start.data;
  assert.equal((await new Client().req("POST", "/auth/link/check", { json: { code } })).status, 403, "check needs the builder session (CSRF)");
  const checked = await user.client.req("POST", "/auth/link/check", { json: { code } });
  assert.equal(checked.status, 200, JSON.stringify(checked.data));
  assert.deepEqual(checked.data, { origin: FOUNDRY, app: "foundry" });
  assert.equal((await user.client.req("POST", "/auth/link/check", { json: { code: "AAAA-AAAA" } })).status, 404);
  // Only an unlisted origin can call itself Foundry; ours are named by origin.
  const owl = (await new Client({ Origin: "https://obr.whisperspace.com" }).req("POST", "/auth/link/start", { json: { app: "foundry" } })).data;
  assert.deepEqual((await user.client.req("POST", "/auth/link/check", { json: { code: owl.code } })).data, { origin: "https://obr.whisperspace.com", app: "owlbear" });
  const plain = (await new Client().req("POST", "/auth/link/start", { json: { app: "foundry" } })).data;
  assert.deepEqual((await user.client.req("POST", "/auth/link/check", { json: { code: plain.code } })).data, { origin: null, app: "other" });

  assert.equal((await user.client.req("POST", "/auth/link/approve", { json: { code } })).status, 200);
  const got = await foundry.req("POST", "/auth/link/poll", { json: { pollToken } });
  assert.equal(got.data.status, "approved", JSON.stringify(got.data));
  const H = { headers: { "X-WS-Session": got.data.token } };
  // The session is labelled by the app that asked (it isn't an Owlbear session).
  assert.deepEqual(sql("SELECT user_agent FROM user_sessions WHERE user_agent LIKE '% link: %'").map((r) => r.user_agent.split(":")[0]), ["Foundry VTT link"]);

  // The header session works from there: reads and writes, no CSRF.
  assert.equal((await foundry.req("GET", "/auth/session", H)).data.user.email, "gm@example.com");
  const made = await foundry.req("POST", "/npc-lists", { ...H, json: { name: "From Foundry" } });
  assert.equal(made.status, 201, JSON.stringify(made.data));
  assert.equal((await foundry.req("GET", "/characters", H)).status, 200);
  // Signing out there ends that session only.
  assert.equal((await foundry.req("POST", "/auth/logout", H)).status, 200);
  assert.equal((await foundry.req("GET", "/auth/session", H)).data.user, null);
  assert.equal((await user.client.req("GET", "/auth/session")).data.user.email, "gm@example.com");
}

finish(run, "Open-origin API regression test passed");
