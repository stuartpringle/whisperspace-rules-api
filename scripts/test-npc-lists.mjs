#!/usr/bin/env node
// NPC list API regression test: a user's own groupings of NPCs (one per campaign, say). Lists
// are private, can hold official/community NPCs, survive NPC deletion cleanly, take AI drafts
// (listId on a generate request) and are what The Transcribinator reads a campaign's NPCs from.
import assert from "node:assert/strict";
import { existsSync, readFileSync, readdirSync, utimesSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish, workerKey, sql, php, work, mediaDir } = startCharacterApi("npc-lists");
const makePng = (w, h) => {
  const path = join(work, `p-${w}x${h}.png`);
  php('$i=imagecreatetruecolor((int)$argv[2],(int)$argv[3]); imagefill($i,0,0,imagecolorallocate($i,90,120,200)); imagepng($i,$argv[1]);', path, String(w), String(h));
  return readFileSync(path);
};
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
const bearer = (token) => new Client({ Authorization: `Bearer ${token}` });

async function run() {
  const anon = new Client();
  const gm = await signup("gm@example.com");
  const other = await signup("other@example.com");
  await other.client.req("PUT", "/account/display-name", { json: { displayName: "Other Player" } }); // needed to share an NPC
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  const npc = async (who, name, visibility = "") =>
    (await who.client.req("POST", `/npcs${visibility ? `?visibility=${visibility}` : ""}`, { json: { ...guard, id: undefined, name } })).data.record.id;

  const sela = await npc(gm, "Warden Sela");
  const marn = await npc(gm, "Old Marn");
  const thug = await npc(admin, "Official Thug", "official");
  const secret = await npc(other, "Someone Else's");
  const shared = await npc(other, "Community Pick", "public");

  // Creating and listing needs a session; lists are per user.
  assert.equal((await anon.req("GET", "/npc-lists")).status, 401);
  assert.equal((await gm.client.req("POST", "/npc-lists", { json: { name: "  " } })).status, 400, "name required");
  const made = await gm.client.req("POST", "/npc-lists", { json: { name: "Ashfall campaign", description: "Session 1 on" } });
  assert.equal(made.status, 201, JSON.stringify(made.data));
  const list = made.data.list;
  assert.deepEqual([list.name, list.description, list.count], ["Ashfall campaign", "Session 1 on", 0]);
  const noCsrf = new Client(); noCsrf.cookies = new Map([...gm.client.cookies].filter(([k]) => k !== "ws_csrf"));
  assert.equal((await noCsrf.req("POST", "/npc-lists", { json: { name: "x" } })).status, 403, "csrf required");
  assert.equal((await other.client.req("GET", "/npc-lists")).data.items.length, 0);
  assert.equal((await other.client.req("GET", `/npc-lists/${list.id}`)).status, 404, "other users' lists look missing");
  assert.equal((await other.client.req("PUT", `/npc-lists/${list.id}/npcs/${shared}`)).status, 404);

  // Members: own, official and community NPCs; not someone else's private one.
  for (const id of [sela, thug, shared]) {
    const added = await gm.client.req("PUT", `/npc-lists/${list.id}/npcs/${id}`);
    assert.equal(added.status, 200, JSON.stringify(added.data));
  }
  assert.equal((await gm.client.req("PUT", `/npc-lists/${list.id}/npcs/${sela}`)).data.list.count, 3, "adding twice is fine");
  assert.equal((await gm.client.req("PUT", `/npc-lists/${list.id}/npcs/${secret}`)).status, 404);
  assert.equal((await gm.client.req("PUT", `/npc-lists/${list.id}/npcs/missing`)).status, 404);
  const members = await gm.client.req("GET", `/npcs?list=${list.id}`);
  assert.equal(members.status, 200);
  assert.deepEqual(members.data.items.map((n) => n.name).sort(), ["Community Pick", "Official Thug", "Warden Sela"]);
  assert.equal(members.data.items.find((n) => n.id === sela).owned, true);
  assert.equal((await other.client.req("GET", `/npcs?list=${list.id}`)).status, 404);
  assert.equal((await anon.req("GET", `/npcs?list=${list.id}`)).status, 401);

  // ?npc= says which lists hold an NPC.
  const second = (await gm.client.req("POST", "/npc-lists", { json: { name: "Brine Docks" } })).data.list;
  const withNpc = await gm.client.req("GET", `/npc-lists?npc=${sela}`);
  assert.deepEqual(withNpc.data.items.map((l) => [l.name, l.contains]), [["Ashfall campaign", true], ["Brine Docks", false]]);

  // A community NPC that goes private drops out of the list (and its count).
  await other.client.req("PUT", `/npcs/${shared}?visibility=private`, { json: { ...guard, id: shared, name: "Community Pick" } });
  assert.equal((await gm.client.req("GET", `/npc-lists/${list.id}`)).data.list.count, 2);
  assert.equal((await gm.client.req("GET", `/npcs?list=${list.id}`)).data.items.length, 2);

  // Removing, renaming; deleting an NPC takes it out of every list.
  assert.equal((await gm.client.req("DELETE", `/npc-lists/${list.id}/npcs/${thug}`)).data.list.count, 1);
  const renamed = await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { name: "Ashfall", description: "" } });
  assert.deepEqual([renamed.data.list.name, renamed.data.list.description], ["Ashfall", null]);
  assert.equal((await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { name: "" } })).status, 400);
  await gm.client.req("PUT", `/npc-lists/${second.id}/npcs/${marn}`);
  await gm.client.req("DELETE", `/npcs/${marn}`);
  assert.equal(sql("SELECT COUNT(*) AS n FROM npc_list_items WHERE npc_id = ?", marn)[0].n, 0);

  // Deleting a list leaves its NPCs alone.
  assert.equal((await gm.client.req("DELETE", `/npc-lists/${second.id}`)).status, 200);
  assert.equal((await gm.client.req("GET", `/npc-lists/${second.id}`)).status, 404);
  assert.equal(sql("SELECT COUNT(*) AS n FROM npc_list_items WHERE list_id = ?", second.id)[0].n, 0);

  // AI drafts can go straight into a list (only the requester's own).
  const adminList = (await admin.client.req("POST", "/npc-lists", { json: { name: "Admin's" } })).data.list;
  assert.equal((await admin.client.req("POST", "/npcs/generate", { json: { input: { type: "robot", listId: list.id } } })).status, 404, "not their list");
  const queued = await admin.client.req("POST", "/npcs/generate", { json: { input: { type: "robot", tiers: [1], listId: adminList.id } } });
  assert.equal(queued.status, 202, JSON.stringify(queued.data));
  const worker = new Client({ Authorization: `Bearer ${workerKey}` });
  const claimed = await worker.req("POST", "/npc-generate-jobs/claim");
  assert.equal(claimed.data.job.id, queued.data.job.id);
  const done = await worker.req("POST", `/npc-generate-jobs/${claimed.data.job.id}/result`, {
    json: { kind: "npcs", npcs: [{ record: { ...guard, name: "Unit 7", tier: 1 }, notes: [] }], notes: [] },
  });
  assert.equal(done.status, 200, JSON.stringify(done.data));
  assert.deepEqual((await admin.client.req("GET", `/npcs?list=${adminList.id}`)).data.items.map((n) => n.name), ["Unit 7"]);

  // Bulk: add and remove many at once; NPCs the user can't see are skipped. No size cap.
  const bulk = (await gm.client.req("POST", "/npc-lists", { json: { name: "Bulk" } })).data.list;
  const many = [];
  for (let i = 0; i < 3; i++) many.push(await npc(gm, `Extra ${i}`));
  const added = await gm.client.req("POST", `/npc-lists/${bulk.id}/npcs`, { json: { add: [...many, thug, secret, "missing"] } });
  assert.equal(added.status, 200, JSON.stringify(added.data));
  assert.deepEqual([added.data.added, added.data.list.count, added.data.skipped.sort()], [4, 4, ["missing", secret].sort()]);
  const again = await gm.client.req("POST", `/npc-lists/${bulk.id}/npcs`, { json: { add: many, remove: [thug, many[0]] } });
  assert.deepEqual([again.data.added, again.data.removed, again.data.list.count], [0, 2, 2]);
  assert.equal((await gm.client.req("POST", `/npc-lists/${bulk.id}/npcs`, { json: { add: "x" } })).status, 400);
  assert.equal((await gm.client.req("POST", `/npc-lists/${bulk.id}/npcs`, { json: { add: Array.from({ length: 501 }, (_, i) => `id${i}`) } })).status, 400);
  assert.equal((await other.client.req("POST", `/npc-lists/${bulk.id}/npcs`, { json: { add: [shared] } })).status, 404);

  // The Transcribinator: lists, a list's NPCs, drafts into a list.
  const token = (await gm.client.req("POST", "/integration-tokens", { json: {} })).data.token;
  const bot = bearer(token);
  const lists = await bot.req("GET", "/integrations/lists");
  assert.equal(lists.status, 200);
  assert.deepEqual(lists.data.items.map((l) => [l.id, l.name, l.count]), [[list.id, "Ashfall", 1], [bulk.id, "Bulk", 2]]);
  const listNpcs = await bot.req("GET", `/integrations/npcs?list=${list.id}`);
  assert.deepEqual(listNpcs.data.items.map((n) => [n.name, n.owned]), [["Warden Sela", true]]);
  assert.equal((await bot.req("GET", `/integrations/npcs?list=${adminList.id}`)).status, 404);
  const draft = await bot.req("POST", "/integrations/npcs/drafts", { json: { name: "Ferryman", listId: list.id } });
  assert.equal(draft.status, 201, JSON.stringify(draft.data));
  assert.deepEqual((await bot.req("GET", `/integrations/npcs?list=${list.id}`)).data.items.map((n) => n.name).sort(), ["Ferryman", "Warden Sela"]);
  assert.equal((await bot.req("POST", "/integrations/npcs/drafts", { json: { name: "X", listId: adminList.id } })).status, 404, "only the owner's lists");
  // Official NPCs in a list are listed for the bot too, marked not owned.
  await gm.client.req("PUT", `/npc-lists/${list.id}/npcs/${thug}`);
  const withOfficial = (await bot.req("GET", `/integrations/npcs?list=${list.id}`)).data.items;
  assert.equal(withOfficial.find((n) => n.name === "Official Thug").owned, false);

  // Missing pictures (admin): none → portrait then token; a portrait only → a token from it.
  const bare = await npc(admin, "Bare");
  assert.equal((await gm.client.req("POST", `/npcs/${sela}/images/missing/generate`, { json: { prompt: "x" } })).status, 403);
  const queuedPictures = await admin.client.req("POST", `/npcs/${bare}/images/missing/generate`, { json: { prompt: "A bare robot." } });
  assert.equal(queuedPictures.status, 202, JSON.stringify(queuedPictures.data));
  assert.deepEqual(queuedPictures.data.jobs.map((j) => j.kind), ["portrait"]);
  const half = await npc(admin, "Half");
  await admin.client.req("POST", `/npcs/${half}/images/portrait`, { body: makePng(300, 400), contentType: "image/png" });
  assert.deepEqual((await admin.client.req("POST", `/npcs/${half}/images/missing/generate`, { json: { prompt: "Half." } })).data.jobs.map((j) => j.kind), ["token"]);
  await admin.client.req("POST", `/npcs/${half}/images/token`, { body: makePng(200, 200), contentType: "image/png" });
  sql("UPDATE npc_image_jobs SET status = 'done' WHERE npc_id = ?", half);
  assert.equal((await admin.client.req("POST", `/npcs/${half}/images/missing/generate`, { json: { prompt: "Half." } })).status, 409, "nothing missing");

  // Unused media files older than a day are swept (from the worker's polling, every few hours).
  const used = readdirSync(mediaDir);
  const old = (Date.now() - 2 * 86400 * 1000) / 1000;
  for (const f of used) utimesSync(join(mediaDir, f), old, old);
  const orphan = join(mediaDir, `${"a".repeat(32)}.webp`);
  const young = join(mediaDir, `${"b".repeat(32)}.webp`);
  writeFileSync(orphan, "x");
  utimesSync(orphan, old, old);
  writeFileSync(young, "x");
  sql("DELETE FROM app_settings WHERE setting_key = 'npc_media_swept_at'");
  await worker.req("POST", "/npc-image-jobs/claim");
  assert.equal(existsSync(orphan), false, "old unused file swept");
  assert.equal(existsSync(young), true, "young file kept");
  for (const f of used) assert.equal(existsSync(join(mediaDir, f)), true, `used file kept: ${f}`);
}

finish(run, "NPC list API regression test passed");
