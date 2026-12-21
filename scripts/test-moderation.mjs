#!/usr/bin/env node
// Moderation API regression test: reporting shared entries (NPCs, homebrew, public lists), the admin
// queue grouped by entry, hide (private, can't be shared again until restored), restore, promote to
// official, dismiss; reporters stay anonymous to owners.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish } = startCharacterApi("moderation");
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
const blaster = { kind: "weapon", entry: { name: "Ion Blaster", damage: 4, cost: 2400 } };

async function run() {
  const anon = new Client();
  const gm = await signup("gm@example.com");
  const fan = await signup("fan@example.com");
  const troll = await signup("troll@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  await gm.client.req("PUT", "/account/display-name", { json: { displayName: "Sela Vance" } });
  await fan.client.req("PUT", "/account/display-name", { json: { displayName: "Ceres Fan" } });

  const item = (await gm.client.req("POST", "/homebrew?visibility=public", { json: blaster })).data.item;
  const secret = (await gm.client.req("POST", "/homebrew", { json: { kind: "item", entry: { name: "Secret Kit" } } })).data.item;
  const npc = (await gm.client.req("POST", "/npcs?visibility=public", { json: { ...guard, id: undefined, name: "Dock Boss" } })).data.record;
  const list = (await gm.client.req("POST", "/npc-lists", { json: { name: "Ceres Gangs", visibility: "public" } })).data.list;
  await gm.client.req("POST", `/npc-lists/${list.id}/npcs`, { json: { add: [npc.id] } });

  // Reporting: signed in, shared entries only, not your own, a known reason.
  const report = (who, body) => who.client.req("POST", "/reports", { json: body });
  assert.equal((await anon.req("POST", "/reports", { json: { type: "homebrew", id: item.id, reason: "spam" } })).status, 401);
  assert.equal((await report(fan, { type: "starship", id: item.id, reason: "spam" })).status, 400);
  assert.equal((await report(fan, { type: "homebrew", id: item.id, reason: "boring" })).data.error, "invalid_reason");
  assert.equal((await report(fan, { type: "homebrew", id: secret.id, reason: "spam" })).status, 404, "private entries look missing");
  assert.equal((await report(gm, { type: "homebrew", id: item.id, reason: "spam" })).data.error, "own_content");
  assert.equal((await report(fan, { type: "homebrew", id: item.id, reason: "broken", note: "Damage 4 for 2400 is far too cheap." })).status, 201);
  assert.equal((await report(fan, { type: "homebrew", id: item.id, reason: "broken", note: "Way too cheap." })).status, 200, "reporting again updates your report");
  assert.equal((await report(troll, { type: "homebrew", id: item.id, reason: "attack" })).status, 201);
  assert.equal((await report(fan, { type: "npc", id: npc.id, reason: "stolen" })).status, 201);
  assert.equal((await report(fan, { type: "list", id: list.id, reason: "spam" })).status, 201);
  assert.equal((await report(troll, { type: "npc", id: npc.id, reason: "ai", note: "The portrait is AI-made but not labelled." })).status, 201, "breaks the AI policy is a reason");
  assert.equal((await report(troll, { type: "list", id: list.id, reason: "offensive" })).status, 201, "a retired reason is filed as other"); // wording-check: allow

  // The queue: admins only, one entry per reported thing, reporters by display name (never email).
  assert.equal((await fan.client.req("GET", "/admin/reports")).status, 403);
  const queue = await admin.client.req("GET", "/admin/reports");
  assert.equal(queue.status, 200, JSON.stringify(queue.data));
  assert.equal(queue.data.openCount, 3);
  const entry = queue.data.items.find((e) => e.type === "homebrew");
  assert.deepEqual([entry.target.name, entry.target.author, entry.target.kind, entry.target.hidden], ["Ion Blaster", "Sela Vance", "weapon", false]);
  assert.deepEqual(entry.reports.map((r) => [r.reason, r.reporter]).sort(), [["attack", null], ["broken", "Ceres Fan"]]);
  assert.deepEqual(queue.data.items.find((e) => e.type === "list").reports.map((r) => r.reason).sort(), ["other", "spam"], "the retired reason was stored as other");
  assert.equal(entry.reports.find((r) => r.reason === "broken").note, "Way too cheap.");
  assert.ok(!JSON.stringify(queue.data).includes("@example.com"), "no emails in the queue");

  // Hide: private again, out of the community, and the owner can't share it until it's restored.
  const resolve = (body) => admin.client.req("POST", "/admin/reports/resolve", { json: body });
  assert.equal((await fan.client.req("POST", "/admin/reports/resolve", { json: { type: "homebrew", id: item.id, action: "hide" } })).status, 403);
  assert.equal((await resolve({ type: "homebrew", id: item.id, action: "nuke" })).status, 400);
  const hidden = await resolve({ type: "homebrew", id: item.id, action: "hide" });
  assert.equal(hidden.status, 200, JSON.stringify(hidden.data));
  assert.deepEqual([hidden.data.target.visibility, hidden.data.target.hidden], ["private", true]);
  assert.equal((await anon.req("GET", `/homebrew/${item.id}`)).status, 404);
  assert.equal((await anon.req("GET", "/homebrew?scope=public")).data.items.length, 0);
  const own = (await gm.client.req("GET", `/homebrew/${item.id}`)).data.item;
  assert.deepEqual([own.visibility, own.hidden], ["private", true], "the owner still has it, marked hidden");
  const reshare = await gm.client.req("PUT", `/homebrew/${item.id}`, { json: { ...blaster, visibility: "public" } });
  assert.deepEqual([reshare.status, reshare.data.error], [403, "hidden_by_moderator"]);
  assert.equal((await gm.client.req("PUT", `/homebrew/${item.id}`, { json: { ...blaster, entry: { ...blaster.entry, cost: 9000 } } })).status, 200, "still editable privately");
  assert.equal((await report(fan, { type: "homebrew", id: item.id, reason: "spam" })).status, 404, "hidden entries can't be reported");

  const afterHide = (await admin.client.req("GET", "/admin/reports")).data;
  assert.equal(afterHide.openCount, 2);
  const closed = (await admin.client.req("GET", "/admin/reports?status=closed")).data.items;
  assert.deepEqual(closed.map((e) => [e.type, e.reports.map((r) => r.resolution)]), [["homebrew", ["hidden", "hidden"]]]);

  // Restore: public again and sharable; promote: official, no longer the owner's to edit.
  assert.equal((await resolve({ type: "homebrew", id: item.id, action: "restore" })).data.target.visibility, "public");
  assert.equal((await anon.req("GET", `/homebrew/${item.id}`)).data.item.hidden, false);
  assert.equal((await resolve({ type: "list", id: list.id, action: "promote" })).data.error, "not_promotable");
  const promoted = await resolve({ type: "npc", id: npc.id, action: "promote" });
  assert.equal(promoted.data.target.visibility, "official");
  assert.equal((await gm.client.req("PUT", `/npcs/${npc.id}`, { json: { ...guard, id: npc.id, name: "Dock Boss" } })).status, 403);
  assert.equal((await resolve({ type: "npc", id: npc.id, action: "hide" })).data.error, "official");

  // Hidden lists drop out of browsing and following; the owner can't republish; dismiss changes nothing.
  await fan.client.req("PUT", `/community/lists/${list.id}/follow`, { json: {} });
  assert.equal((await resolve({ type: "list", id: list.id, action: "hide" })).status, 200);
  assert.equal((await anon.req("GET", "/community/lists")).data.items.length, 0);
  assert.equal((await fan.client.req("GET", "/npc-lists")).data.following.length, 0);
  const mine = (await gm.client.req("GET", "/npc-lists")).data.items.find((l) => l.id === list.id);
  assert.deepEqual([mine.visibility, mine.hidden], ["private", true]);
  assert.equal((await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "public" } })).data.error, "hidden_by_moderator");
  // Admins read any list, hidden or private, and what's in it; others still get a 404.
  const asAdmin = await admin.client.req("GET", `/community/lists/${list.id}`);
  assert.deepEqual([asAdmin.status, asAdmin.data.list.hidden, asAdmin.data.list.owned], [200, true, false]);
  assert.equal((await admin.client.req("GET", `/npcs?list=${list.id}`)).status, 200);
  assert.equal((await fan.client.req("GET", `/community/lists/${list.id}`)).status, 404);
  assert.equal((await fan.client.req("GET", `/npcs?list=${list.id}`)).status, 404);
  assert.equal((await gm.client.req("GET", `/community/lists/${list.id}`)).data.list.hidden, true);

  assert.equal((await report(troll, { type: "homebrew", id: item.id, reason: "spam" })).status, 201);
  assert.equal((await resolve({ type: "homebrew", id: item.id, action: "dismiss" })).data.target.visibility, "public");
  assert.equal((await admin.client.req("GET", "/admin/reports")).data.openCount, 0);
  assert.equal((await resolve({ type: "homebrew", id: "missing", action: "hide" })).status, 404);
}

finish(run, "Moderation API regression test passed");
