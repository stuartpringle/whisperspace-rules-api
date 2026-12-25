#!/usr/bin/env node
// Keeping followed modules and places up to date (follows.php): the latest version unless the account turned that
// off or the reader stays on one, "updated" until it's read, withdrawn versions, places that come with a module,
// campaigns, and follows made before all this. Throwaway database.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, resetRateLimits, sql } = startCharacterApi("updates");

async function run() {
  const [ada, bodie, cass] = [await signup("ada@example.com"), await signup("bodie@example.com"), await signup("cass@example.com")];
  const [A, B, C, guest] = [ada.client, bodie.client, cass.client, new Client()];
  for (const [c, displayName] of [[A, "Ada"], [B, "Bodie"], [C, "Cass"]]) assert.equal((await c.req("PUT", "/account/display-name", { json: { displayName } })).status, 200);
  const ok = (r, status = 200) => (assert.equal(r.status, status, JSON.stringify(r.data)), r.data);
  const makeList = async (name) => ok(await A.req("POST", "/npc-lists", { json: { name, visibility: "public" } }), 201).list.id;
  const put = async (id, module) => ok(await A.req("PUT", `/npc-lists/${id}/module`, { json: { sections: [], ...module } }));
  const publish = async (id, changelog) => ok(await A.req("POST", `/npc-lists/${id}/versions`, { json: { changelog } }), 201).version;
  const follow = async (c, id, json = {}) => ok(await c.req("PUT", `/community/lists/${id}/follow`, { json })).list;
  const seen = async (c, id, json = {}) => ok(await c.req("PUT", `/community/lists/${id}/seen`, { json })).list;
  const get = async (c, id) => ok(await c.req("GET", `/community/lists/${id}?gm=1`)).list;
  const auto = async (c, on) => ok(await c.req("PATCH", "/account/preferences", { json: { preferences: { autoUpdate: on } } }));
  /** What a reader has: the text, the version, what's new, whether they stay. */
  const has = (l) => [l.module.synopsis, l.version?.label, (l.updated ?? []).map((v) => v.changelog), l.stay];

  // ---- on: the latest, with what changed until it's read ----
  const job = await makeList("Dock Job");
  await put(job, { synopsis: "Zero.", sections: [{ id: "s", title: "Dock", blocks: [{ id: "c", type: "clue", text: "A key." }] }] });
  // Followed before its first version: nothing new to tell yet.
  assert.deepEqual(has(await follow(C, job)), ["Zero.", undefined, [], false]);
  const words = { files: [], places: [] };
  const station = await makeList("Kepler Station");
  await put(station, { synopsis: "Station 1.", place: { kind: "station", about: "Rust." } });
  const p1 = await publish(station, "Station first.");
  await put(job, { ...words, synopsis: "One.", places: [{ id: station }], sections: [] });
  const v1 = await publish(job, "First.");
  assert.deepEqual(has(await get(C, job)), ["One.", "1", ["First."], false], "its first version is news to who followed it before");
  assert.deepEqual(has(await follow(B, job)), ["One.", "1", [], false], "not to who follows it now");
  await seen(C, job);
  await put(job, { synopsis: "Two.", places: [{ id: station }] });
  const v2 = await publish(job, "Second.");
  await put(job, { synopsis: "Three.", places: [{ id: station }] });
  const v3 = await publish(job, "Third.");
  const now = await get(B, job);
  assert.deepEqual([has(now), now.updatedFrom.id], [["Three.", "3", ["Third.", "Second."], false], v1.id], "up to date by itself, newest first");
  assert.deepEqual(has(ok(await B.req("GET", "/npc-lists")).following.find((l) => l.id === job)), has(now), "in your lists too");
  const others = await get(guest, job);
  assert.deepEqual([others.updated, others.stay], [undefined, undefined], "nothing for who doesn't follow it");
  assert.deepEqual(has(await seen(B, job, { versionId: v2.id })), ["Three.", "3", ["Third."], false], "read up to the one they were shown");
  assert.deepEqual(has(await seen(B, job)), ["Three.", "3", [], false]);
  assert.deepEqual(has(await seen(B, job, { versionId: v1.id })), ["Three.", "3", [], false], "reading an old one un-reads nothing");
  assert.equal((await B.req("PUT", `/community/lists/${job}/seen`, { json: { versionId: "nope" } })).status, 404);
  assert.equal((await B.req("DELETE", `/community/lists/${job}/seen`)).status, 405);
  assert.equal((await guest.req("PUT", `/community/lists/${job}/seen`)).status, 401);
  assert.equal((await B.req("PUT", `/community/lists/${station}/seen`, { json: {} })).data.error, "not_following");

  // ---- staying on one version ----
  assert.deepEqual(has(await follow(B, job, { versionId: v2.id })), ["Two.", "2", [], true], "picking an older one stays on it");
  await put(job, { synopsis: "Four.", places: [{ id: station }] });
  const v4 = await publish(job, "Fourth.");
  let mine = await get(B, job);
  assert.deepEqual([has(mine), mine.latestVersion.id], [["Two.", "2", [], true], v4.id]);
  assert.deepEqual(has(await follow(B, job)), ["Four.", "4", [], false], "updating reads it, and follows on");
  assert.deepEqual(has(await follow(B, job, { versionId: v4.id, stay: true })), ["Four.", "4", [], true], "or stay on the latest");
  await follow(B, job, { versionId: v4.id });

  // ---- off: each stays where it is until updated ----
  resetRateLimits();
  assert.deepEqual(has(await get(C, job)), ["Four.", "4", ["Fourth.", "Third.", "Second."], false]);
  await auto(C, false);
  assert.deepEqual(has(await get(C, job)), ["Four.", "4", ["Fourth.", "Third.", "Second."], false], "turning it off changes nothing, and what's unread stays");
  await put(job, { synopsis: "Five.", places: [{ id: station }] });
  const v5 = await publish(job, "Fifth.");
  assert.deepEqual(has(await get(C, job)), ["Four.", "4", ["Fourth.", "Third.", "Second."], false]);
  assert.equal(has(await get(B, job))[0], "Five.");
  await seen(C, job);

  // Places that come with it are kept back too, at the version it was published against.
  const about = async (c) => ok(await c.req("GET", `/community/lists/${job}/setting?gm=1`)).places.map((p) => p.module.synopsis);
  await put(station, { synopsis: "Station 2.", place: { kind: "station" } });
  await publish(station, "Station second.");
  assert.deepEqual([await about(C), await about(B), await about(guest)], [["Station 1."], ["Station 2."], ["Station 2."]]);
  await put(job, { synopsis: "Six.", places: [{ id: station }] });
  const v6 = await publish(job, "Sixth.");
  assert.deepEqual(await about(C), ["Station 1."]);
  assert.deepEqual(has(await follow(C, job)), ["Six.", "6", [], false]);
  assert.deepEqual(await about(C), ["Station 2."], "updating the module brings its places along");
  await follow(C, station, { versionId: p1.id });
  assert.deepEqual(has(await get(C, station)), ["Station 1.", "1", [], true]);
  assert.deepEqual(await about(C), ["Station 1."], "following the place itself decides");
  await C.req("DELETE", `/community/lists/${station}/follow`);
  // Kept back by one module, but another that's up to date uses it: up to date.
  await follow(B, job, { versionId: v4.id });
  assert.deepEqual(await about(B), ["Station 1."], "staying on a version keeps its places with it");
  const second = await makeList("Second Job");
  await put(second, { synopsis: "Hi.", places: [{ id: station }] });
  await publish(second, "Out.");
  await follow(B, second);
  assert.deepEqual(await about(B), ["Station 2."]);
  await follow(B, job);

  // A place inside another, both kept back.
  resetRateLimits();
  const system = await makeList("Kepler System");
  await put(system, { synopsis: "System 1.", place: { kind: "planet" } });
  await publish(system, "Sys.");
  await put(station, { synopsis: "Station 3.", place: { kind: "station", parent: system } });
  await publish(station, "Moved.");
  await put(job, { synopsis: "Seven.", places: [{ id: station }] });
  const v7 = await publish(job, "Seventh.");
  await follow(C, job);
  // B stays on this version too, but their second module, up to date, uses the station: what that's inside keeps up as well.
  await follow(B, job, { versionId: v7.id, stay: true });
  await put(system, { synopsis: "System 2.", place: { kind: "planet" } });
  await publish(system, "Sys 2.");
  assert.deepEqual([await about(C), await about(B)], [["Station 3.", "System 1."], ["Station 3.", "System 2."]]);
  assert.deepEqual(ok(await B.req("GET", `/community/lists/${second}/setting?gm=1`)).places.map((p) => p.module.synopsis), ["Station 3.", "System 2."]);
  await follow(B, job);

  // Back on: up to date again, with what's new since they last read.
  await put(job, { synopsis: "Eight.", places: [{ id: station }] });
  const v8 = await publish(job, "Eighth.");
  assert.deepEqual(has(await get(C, job)), ["Seven.", "7", [], false]);
  await auto(C, null);
  assert.deepEqual(has(await get(C, job)), ["Eight.", "8", ["Eighth."], false]);
  assert.deepEqual(await about(C), ["Station 3.", "System 2."]);

  // ---- a campaign reads it as its GM has it; what happened there stays ----
  const { campaign } = ok(await C.req("POST", "/campaigns", { json: { name: "Neon Tide" } }), 201);
  ok(await C.req("POST", `/campaigns/${campaign.id}/progress`, { json: { listId: job, found: { add: ["c"] }, sectionsDone: { add: ["s"] } } }));
  const before = ok(await C.req("GET", `/campaigns/${campaign.id}`)).campaign.state.modules;
  await put(job, { synopsis: "Nine.", places: [{ id: station }], lore: [{ id: "l", name: "Rust", text: "It spreads.", shown: true }] });
  const v9 = await publish(job, "Ninth.");
  const after = ok(await C.req("GET", `/campaigns/${campaign.id}`)).campaign;
  assert.deepEqual([after.state.modules, after.moduleLore.map((m) => m.lore[0].name)], [before, ["Rust"]]);

  // ---- withdrawn versions ----
  resetRateLimits();
  const withdraw = async (v) => ok(await A.req("DELETE", `/npc-lists/${job}/versions/${v.id}`));
  await follow(B, job, { versionId: v7.id });
  await withdraw(v7);
  mine = await get(B, job);
  assert.deepEqual([mine.version.id, mine.stay], [v9.id, false], "the one they stayed on is gone: the latest, and on from there");
  assert.deepEqual(has(await get(C, job))[2], ["Ninth.", "Eighth."], "C had read up to 7: still those");
  await seen(C, job);
  await withdraw(v9);
  assert.deepEqual(has(await get(C, job)), ["Eight.", "8", [], false], "nothing new in going back");

  // ---- follows from before: the version they were on is the one they'd read ----
  sql(`UPDATE npc_list_follows SET version_id = '${v2.id}', seen_version_id = '${v2.id}', stay = 0 WHERE list_id = '${job}' AND user_id = '${cass.user?.id ?? ok(await C.req("GET", "/auth/session")).user.id}'`);
  const old = await get(C, job);
  assert.deepEqual([old.version.id, old.updated.map((v) => v.label), old.updatedFrom.id], [v8.id, ["8", "6", "5", "4", "3"], v2.id]);
  assert.ok(v3 && v5 && v6);

  // A list turned back into a plain one has nothing to update.
  ok(await A.req("PUT", `/npc-lists/${job}/module`, { json: { module: null } }));
  assert.equal((await get(C, job)).updated, undefined);
}

finish(run, "Updates API regression test passed");
