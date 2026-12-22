#!/usr/bin/env node
// The Transcribinator's recaps in a campaign (transcribinator.php), against a stand-in
// Transcribinator: its read key given over the integration token (sealed, never returned),
// the GM linking one of their Transcribinator campaigns, members reading recaps (cleaned, cached),
// and what happens when the key is refused, revoked or the server has no secrets key.
import assert from "node:assert/strict";
import { createServer } from "node:http";
import { randomBytes } from "node:crypto";
import { startCharacterApi } from "./lib/character-api-test.mjs";

// The stand-in: a key per linked token, each covering its campaigns (as players see them).
const READ_KEY = "tvk_" + randomBytes(12).toString("hex");
const SECOND_KEY = "tvk_" + randomBytes(12).toString("hex");
let calls = 0;
let refuse = false;
const fake = createServer((req, res) => {
  calls++;
  const send = (code, body) => {
    res.writeHead(code, { "Content-Type": "application/json" });
    res.end(JSON.stringify(body));
  };
  if (!refuse && req.headers.authorization === `Bearer ${SECOND_KEY}`) {
    if (req.url === "/api/v1/campaigns") return send(200, { campaigns: [{ id: "c-two", name: "Second Table" }] });
    if (req.url === "/api/v1/campaigns/c-two/sessions") return send(200, { sessions: [{ id: "t1", date: "2026-12-21", n: 1, title: "Cold Open", synopsis: "Snow." }] });
    return send(401, { error: "not in this key's scope" });
  }
  if (refuse || req.headers.authorization !== `Bearer ${READ_KEY}`) return send(401, { error: "bad key" });
  if (req.url === "/api/v1/campaigns") {
    return send(200, { campaigns: [{ id: "c-ash", name: "Ashfall", url: "https://transcribinator.example/c/ash" }, { id: 7, name: "Other", url: "javascript:alert(1)" }] });
  }
  if (req.url === "/api/v1/campaigns/c-ash/sessions") {
    return send(200, {
      sessions: [
        { id: "s2", date: "2026-12-20", n: 2, title: "The Brine Docks", synopsis: "The crew met Old Marn.", has_notes: true, thumb: "https://transcribinator.example/t/2.png", url: "https://transcribinator.example/s/2" },
        { id: "s1", date: "2026-12-13", n: 1, title: "Landfall", synopsis: "", has_notes: false, url: "http://insecure.example/s/1" },
        { title: "no id: dropped" },
      ],
    });
  }
  send(404, { error: "not found" });
});
await new Promise((resolve) => fake.listen(0, "127.0.0.1", resolve));
const fakeUrl = `http://127.0.0.1:${fake.address().port}`;

const { Client, signup, finish, sql } = startCharacterApi("transcribinator", {
  WS_TRANSCRIBINATOR_API_URL: fakeUrl,
  WS_SECRETS_KEY: randomBytes(32).toString("base64"),
});
const bearer = (token) => new Client({ Authorization: `Bearer ${token}` });

async function run() {
  const gm = await signup("gm@example.com");
  const player = await signup("player@example.com");
  const outsider = await signup("outsider@example.com");
  const G = gm.client;

  const campaign = (await G.req("POST", "/campaigns", { json: { name: "Ashfall Run" } })).data.campaign;
  const code = (await G.req("POST", `/campaigns/${campaign.id}/invite`)).data.code;
  assert.equal((await player.client.req("POST", "/campaigns/join", { json: { code } })).status, 200);

  // Not linked yet: nothing to read; the GM hasn't connected the Transcribinator.
  assert.deepEqual((await player.client.req("GET", `/campaigns/${campaign.id}/recaps`)).data, { linked: false, sessions: [], status: "ok" });
  assert.deepEqual((await G.req("GET", `/campaigns/${campaign.id}/transcribinator`)).data, { connected: false, linked: null });
  assert.equal((await player.client.req("GET", `/campaigns/${campaign.id}/transcribinator`)).status, 403, "GMs only");
  assert.equal((await G.req("PUT", `/campaigns/${campaign.id}/transcribinator`, { json: { campaignId: "c-ash" } })).status, 409, "not connected");

  // The Transcribinator gives us the account's read key over its integration token.
  const token = (await G.req("POST", "/integration-tokens", { json: { name: "The Transcribinator" } })).data.token;
  const bot = bearer(token);
  assert.equal((await bot.req("PUT", "/integrations/transcribinator", { json: { readKey: "has space" } })).status, 400);
  assert.equal((await bot.req("PUT", "/integrations/transcribinator", { json: {} })).status, 400);
  assert.equal((await bot.req("PUT", "/integrations/transcribinator", { json: { readKey: READ_KEY } })).status, 200);
  const stored = JSON.stringify(sql("SELECT key_sealed FROM integration_partner_keys"));
  assert.equal(stored.includes(READ_KEY), false, "the key is sealed, not stored as given");
  assert.match(stored, /v1\./);

  // The GM picks one of their Transcribinator campaigns (only ones their key lists).
  const offer = await G.req("GET", `/campaigns/${campaign.id}/transcribinator`);
  assert.equal(offer.data.connected, true);
  assert.deepEqual(offer.data.campaigns, [{ id: "c-ash", name: "Ashfall", url: "https://transcribinator.example/c/ash" }, { id: "7", name: "Other" }], "ids as strings, non-https links dropped");
  assert.equal(JSON.stringify(offer.data).includes(READ_KEY), false);
  assert.equal((await G.req("PUT", `/campaigns/${campaign.id}/transcribinator`, { json: { campaignId: "someone-elses" } })).status, 404);
  const linked = await G.req("PUT", `/campaigns/${campaign.id}/transcribinator`, { json: { campaignId: "c-ash" } });
  assert.equal(linked.status, 200, JSON.stringify(linked.data));
  assert.deepEqual(linked.data.linked, { campaignId: "c-ash", name: "Ashfall", url: "https://transcribinator.example/c/ash" });

  // Members read the recaps, cleaned; the second read comes from the cache.
  const before = calls;
  const recaps = await player.client.req("GET", `/campaigns/${campaign.id}/recaps`);
  assert.equal(recaps.status, 200);
  assert.equal(recaps.data.status, "ok");
  assert.deepEqual(recaps.data.campaign, { name: "Ashfall", url: "https://transcribinator.example/c/ash" });
  assert.deepEqual(recaps.data.sessions, [
    { id: "s2", date: "2026-12-20", title: "The Brine Docks", summary: "The crew met Old Marn.", hasNotes: true, n: 2, url: "https://transcribinator.example/s/2", thumb: "https://transcribinator.example/t/2.png" },
    { id: "s1", date: "2026-12-13", title: "Landfall", summary: "Landfall", hasNotes: false, n: 1 },
  ]);
  assert.equal(JSON.stringify(recaps.data).includes(READ_KEY), false);
  await player.client.req("GET", `/campaigns/${campaign.id}/recaps`);
  assert.equal(calls, before + 1, "cached");
  assert.equal((await outsider.client.req("GET", `/campaigns/${campaign.id}/recaps`)).status, 404, "members only");

  // A second linked Transcribinator campaign brings its own token and key: both keys' campaigns are offered.
  const token2 = (await G.req("POST", "/integration-tokens", { json: { name: "The Transcribinator" } })).data.token;
  assert.equal((await bearer(token2).req("PUT", "/integrations/transcribinator", { json: { readKey: SECOND_KEY } })).status, 200);
  const both = await G.req("GET", `/campaigns/${campaign.id}/transcribinator`);
  assert.deepEqual(both.data.campaigns.map((c) => c.id).sort(), ["7", "c-ash", "c-two"]);
  assert.equal(JSON.stringify(both.data).includes("tokenId"), false);
  const other = (await G.req("POST", "/campaigns", { json: { name: "Second" } })).data.campaign;
  assert.equal((await G.req("PUT", `/campaigns/${other.id}/transcribinator`, { json: { campaignId: "c-two" } })).status, 200);
  const second = await G.req("GET", `/campaigns/${other.id}/recaps`);
  assert.equal(second.data.status, "ok");
  assert.deepEqual(second.data.sessions.map((x) => x.title), ["Cold Open"], "read with the key that covers it");
  assert.equal((await player.client.req("GET", `/campaigns/${campaign.id}`)).data.campaign.state.transcribinator, undefined, "players don't see the link's details");

  // The GM saving the whole campaign (the builder's editor) keeps the link.
  const full = (await G.req("GET", `/campaigns/${campaign.id}`)).data.campaign;
  assert.equal(full.state.transcribinator.campaignId, "c-ash");
  const { transcribinator: _drop, ...without } = full.state;
  assert.equal((await G.req("PUT", `/campaigns/${campaign.id}`, { json: { state: without } })).status, 200);
  assert.equal((await G.req("GET", `/campaigns/${campaign.id}`)).data.campaign.state.transcribinator.campaignId, "c-ash", "its own route only");

  // They refuse the key (revoked on their side): "relink", and it isn't cached.
  refuse = true;
  await G.req("PUT", `/campaigns/${campaign.id}/transcribinator`, { json: { campaignId: null } });
  sql("DELETE FROM integration_partner_cache");
  assert.equal((await G.req("GET", `/campaigns/${campaign.id}/transcribinator`)).data.connected, false);
  refuse = false;
  assert.equal((await G.req("PUT", `/campaigns/${campaign.id}/transcribinator`, { json: { campaignId: "c-ash" } })).status, 200);

  // Revoking the wsi_ token ends our use of the key: players see "relink".
  for (const item of (await G.req("GET", "/integration-tokens")).data.items) {
    assert.equal((await G.req("DELETE", `/integration-tokens/${item.id}`)).status, 200);
  }
  sql("DELETE FROM integration_partner_cache");
  const gone = await player.client.req("GET", `/campaigns/${campaign.id}/recaps`);
  assert.equal(gone.data.status, "relink");
  assert.deepEqual(gone.data.sessions, []);

  // Unlinking.
  assert.deepEqual((await G.req("PUT", `/campaigns/${campaign.id}/transcribinator`, { json: { campaignId: null } })).data, { linked: null });
  assert.equal((await player.client.req("GET", `/campaigns/${campaign.id}/recaps`)).data.linked, false);
}

finish(async () => {
  try {
    await run();
  } finally {
    fake.close();
  }
}, "[test-transcribinator] ok");
