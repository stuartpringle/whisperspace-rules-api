#!/usr/bin/env node
// Community API regression test: display names (unique, required to share, never an email), public
// NPC lists anyone can read (only their public/official NPCs), browsing and following lists, and
// authors credited on community NPCs.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish } = startCharacterApi("community");
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));

async function run() {
  const anon = new Client();
  const gm = await signup("gm@example.com");
  const fan = await signup("fan@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  const name = (who, displayName) => who.client.req("PUT", "/account/display-name", { json: { displayName } });
  const npc = async (who, n, visibility = "") =>
    (await who.client.req("POST", `/npcs${visibility ? `?visibility=${visibility}` : ""}`, { json: { ...guard, id: undefined, name: n } }));

  // Display names: none at first; sharing needs one.
  assert.equal((await gm.client.req("GET", "/auth/session")).data.user.displayName, null);
  const early = await npc(gm, "Too Soon", "public");
  assert.equal(early.status, 409);
  assert.equal(early.data.error, "display_name_required");
  for (const bad of ["ab", "x".repeat(25), " -lead", "admin", "The Whisperspace Team", "a!b!c", 42]) {
    assert.equal((await name(gm, bad)).status, 400, `rejects ${JSON.stringify(bad)}`);
  }
  assert.equal((await anon.req("PUT", "/account/display-name", { json: { displayName: "Nobody" } })).status, 401);
  const set = await name(gm, "  Sela   Vance ");
  assert.equal(set.status, 200, JSON.stringify(set.data));
  assert.equal(set.data.displayName, "Sela Vance");
  assert.equal((await gm.client.req("GET", "/auth/session")).data.user.displayName, "Sela Vance");
  assert.equal((await name(fan, "sela_vance")).status, 409, "unique ignoring case and separators");
  assert.equal((await name(gm, "Sela.Vance")).status, 200, "renaming to your own key is fine");
  assert.equal((await name(fan, "Ceres Fan")).status, 200);

  // Community NPCs credit the author's display name, never the email.
  const pub = await npc(gm, "Dock Boss", "public");
  assert.equal(pub.status, 201, JSON.stringify(pub.data));
  assert.equal(pub.data.meta.author, "Sela.Vance");
  const priv = (await npc(gm, "Secret Informant")).data.record.id;
  const official = (await npc(admin, "Official Thug", "official")).data.record.id;
  const community = await anon.req("GET", "/npcs?scope=public");
  const boss = community.data.items.find((n) => n.name === "Dock Boss");
  assert.equal(boss.author, "Sela.Vance");
  assert.ok(!JSON.stringify(community.data).includes("@example.com"), "no emails anywhere");
  assert.equal((await anon.req("GET", `/npcs/${official}`)).data.meta.author, null, "official NPCs have no author");

  // A list: private by default; public needs a display name; others see only public/official NPCs.
  const nameless = await signup("nameless@example.com");
  const theirs = (await nameless.client.req("POST", "/npc-lists", { json: { name: "Mine" } })).data.list;
  assert.equal(theirs.visibility, "private");
  assert.equal((await nameless.client.req("PUT", `/npc-lists/${theirs.id}`, { json: { visibility: "public" } })).data.error, "display_name_required");
  assert.equal((await nameless.client.req("POST", "/npc-lists", { json: { name: "Pub", visibility: "public" } })).status, 409);
  assert.equal((await gm.client.req("PUT", `/npc-lists/${theirs.id}`, { json: { visibility: "public" } })).status, 404);

  const list = (await gm.client.req("POST", "/npc-lists", { json: { name: "Ceres Dock Gangs", description: "Smugglers" } })).data.list;
  await gm.client.req("POST", `/npc-lists/${list.id}/npcs`, { json: { add: [pub.data.record.id, priv, official] } });
  assert.equal((await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "nope" } })).status, 400);
  assert.equal((await anon.req("GET", `/npcs?list=${list.id}`)).status, 401, "private list: guests must log in");
  assert.equal((await fan.client.req("GET", `/npcs?list=${list.id}`)).status, 404, "private list: others see nothing");
  assert.equal((await fan.client.req("PUT", `/community/lists/${list.id}/follow`)).status, 404, "can't follow a private list");

  const published = await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "public" } });
  assert.equal(published.status, 200, JSON.stringify(published.data));
  assert.deepEqual([published.data.list.visibility, published.data.list.count, published.data.list.hiddenCount], ["public", 3, 1]);
  const seen = await anon.req("GET", `/npcs?list=${list.id}`);
  assert.equal(seen.status, 200);
  assert.deepEqual(seen.data.items.map((n) => n.name).sort(), ["Dock Boss", "Official Thug"], "private NPC hidden from others");
  assert.equal((await gm.client.req("GET", `/npcs?list=${list.id}`)).data.items.length, 3, "owner sees all");
  const detail = await anon.req("GET", `/community/lists/${list.id}`);
  assert.deepEqual([detail.data.list.author, detail.data.list.count, detail.data.list.owned], ["Sela.Vance", 2, false]);

  // Browsing: search by name/description/author; empty lists hidden; no CSRF-free writes.
  const empty = (await gm.client.req("POST", "/npc-lists", { json: { name: "Empty", visibility: "public" } })).data.list;
  assert.equal(empty.visibility, "public");
  const browse = await anon.req("GET", "/community/lists");
  assert.deepEqual(browse.data.items.map((l) => l.name), ["Ceres Dock Gangs"]);
  assert.equal((await anon.req("GET", "/community/lists?q=smuggl")).data.items.length, 1);
  assert.equal((await anon.req("GET", "/community/lists?q=sela")).data.items.length, 1, "by author");
  assert.equal((await anon.req("GET", "/community/lists?q=100%25")).data.items.length, 0, "LIKE wildcards escaped");

  // Following.
  assert.equal((await anon.req("PUT", `/community/lists/${list.id}/follow`)).status, 401);
  assert.equal((await gm.client.req("PUT", `/community/lists/${list.id}/follow`)).status, 400, "not your own");
  const noCsrf = new Client(); noCsrf.cookies = new Map([...fan.client.cookies].filter(([k]) => k !== "ws_csrf"));
  assert.equal((await noCsrf.req("PUT", `/community/lists/${list.id}/follow`)).status, 403);
  const followed = await fan.client.req("PUT", `/community/lists/${list.id}/follow`);
  assert.equal(followed.status, 200, JSON.stringify(followed.data));
  assert.deepEqual([followed.data.list.following, followed.data.list.followers], [true, 1]);
  assert.equal((await fan.client.req("PUT", `/community/lists/${list.id}/follow`)).data.list.followers, 1, "following twice is fine");
  const mine = await fan.client.req("GET", "/npc-lists");
  assert.deepEqual(mine.data.items, []);
  assert.deepEqual(mine.data.following.map((l) => [l.name, l.author, l.count]), [["Ceres Dock Gangs", "Sela.Vance", 2]]);
  assert.equal((await gm.client.req("GET", "/npc-lists")).data.items.find((l) => l.id === list.id).followers, 1);

  // Made private again: drops out of browsing and following (the follow is kept for later).
  await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "private" } });
  assert.equal((await anon.req("GET", "/community/lists")).data.items.length, 0);
  assert.equal((await fan.client.req("GET", "/npc-lists")).data.following.length, 0);
  assert.equal((await fan.client.req("GET", `/npcs?list=${list.id}`)).status, 404);
  await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "public" } });
  assert.equal((await fan.client.req("GET", "/npc-lists")).data.following.length, 1, "republished: followed again");
  assert.equal((await fan.client.req("DELETE", `/community/lists/${list.id}/follow`)).data.list.following, false);
  await fan.client.req("PUT", `/community/lists/${list.id}/follow`);

  // Deleting the list removes its follows.
  assert.equal((await gm.client.req("DELETE", `/npc-lists/${list.id}`)).status, 200);
  assert.equal((await fan.client.req("GET", "/npc-lists")).data.following.length, 0);
  assert.equal((await anon.req("GET", `/community/lists/${list.id}`)).status, 401);
}

finish(run, "Community API regression test passed");
