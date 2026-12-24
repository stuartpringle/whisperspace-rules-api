#!/usr/bin/env node
// What must never leak or get lost with places and "modules only" entries: what a moderator hid, drafts, names of
// what players weren't shown, a suspended account's sharing, an author's blocks; and requests that stay a sane
// size. Each case is one that once went wrong. Throwaway database.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, resetRateLimits, makeAdmin } = startCharacterApi("places-safety");
const npc = (name) => ({ id: crypto.randomUUID(), version: 1, name, tier: 1, type: "human", competencies: {}, attacks: [], armour: [], specials: [], createdAt: "2026-12-24T00:00:00Z", updatedAt: "2026-12-24T00:00:00Z" });

async function run() {
  const [ada, bodie, cass, mod] = [await signup("ada@example.com"), await signup("bodie@example.com"), await signup("cass@example.com"), await signup("mod@example.com")];
  makeAdmin(mod.id);
  const [A, B, C, M, guest] = [ada.client, bodie.client, cass.client, mod.client, new Client()];
  for (const [c, displayName] of [[A, "Ada"], [B, "Bodie"], [C, "Cass"], [M, "Mods"]]) assert.equal((await c.req("PUT", "/account/display-name", { json: { displayName } })).status, 200);
  const ok = (r, status = 200) => (assert.equal(r.status, status, JSON.stringify(r.data).slice(0, 400)), r.data);
  const list = async (c, name, visibility = "public") => ok(await c.req("POST", "/npc-lists", { json: { name, visibility } }), 201).list.id;
  const put = (c, id, module) => c.req("PUT", `/npc-lists/${id}/module`, { json: { sections: [], ...module } });
  const publish = async (c, id, changelog = "New.") => ok(await c.req("POST", `/npc-lists/${id}/versions`, { json: { changelog } }), 201).version;
  const mkNpc = async (c, name, visibility) => ok(await c.req("POST", `/npcs?visibility=${visibility}`, { json: npc(name) }), 201).record;
  const mkBrew = async (c, name, visibility, text = "x") => ok(await c.req("POST", "/homebrew", { json: { kind: "handout", entry: { name, text }, visibility } }), 201).item;
  const add = async (c, l, type, id) => ok(await c.req("PUT", `/npc-lists/${l}/${type}/${id}`));
  const resolve = async (type, id, action) => ok(await M.req("POST", "/admin/reports/resolve", { json: { type, id, action } }));
  const place = (extra = {}, more = {}) => ({ place: { kind: "station", ...extra }, ...more });
  const campaign = async (gm, player, name) => {
    const { campaign: c } = ok(await gm.req("POST", "/campaigns", { json: { name } }), 201);
    ok(await player.req("POST", "/campaigns/join", { json: { code: ok(await gm.req("POST", `/campaigns/${c.id}/invite`)).code } }));
    const get = async (who) => ok(await who.req("GET", `/campaigns/${c.id}`)).campaign;
    return { id: c.id, get, run: async (listId) => ok(await gm.req("POST", `/campaigns/${c.id}/progress`, { json: { listId } })),
      places: async (places) => { const now = await get(gm); return gm.req("PUT", `/campaigns/${c.id}`, { json: { state: { ...now.state, places }, revision: now.revision } }); } };
  };

  // ---- hidden by a moderator: nowhere, by content or by name ----
  const bad = await list(A, "BADNAME Station"), inn = await list(B, "Inn"), user = await list(B, "Uses it"), hers = await list(A, "BADNAME Job");
  ok(await put(A, bad, place({ about: "BADTEXT" }, { lore: [{ id: "l", name: "BADLORE", text: "x", shown: true }] })));
  ok(await put(B, inn, place({ parent: bad })));
  ok(await put(B, user, { places: [{ id: bad }] }));
  await publish(B, user);
  ok(await put(A, hers, { lore: [{ id: "l", name: "BADLORE", text: "x", shown: true }], places: [{ id: bad }] }));
  const game = await campaign(A, C, "Hidden");
  await game.run(hers);
  ok(await game.places([{ listId: bad, added: true, shown: true }]));
  assert.match(JSON.stringify(await game.get(C)), /BADNAME Station.*/, "shown before");
  for (const id of [bad, hers]) await resolve("list", id, "hide");
  const everywhere = async (who) => JSON.stringify([
    (await who.req("GET", "/community/lists")).data, (await who.req("GET", `/community/lists/${inn}`)).data, (await who.req("GET", `/community/lists/${inn}/place`)).data,
    (await who.req("GET", `/community/lists/${user}?gm=1`)).data, (await who.req("GET", `/community/lists/${user}/setting?gm=1`)).data,
  ]);
  assert.doesNotMatch(JSON.stringify(await game.get(C)), /BAD/, "not in a campaign its author runs");
  assert.match(JSON.stringify(await game.get(A)), /BADTEXT/, "its author still has it");
  for (const who of [C, guest]) assert.doesNotMatch(await everywhere(who), /BAD/, "nor by name, in browsing or in the places inside it");
  assert.equal(ok(await B.req("GET", `/npc-lists/${inn}`)).list.module.place.parent, bad, "the author of a place inside it keeps where it is");
  await resolve("list", bad, "restore");
  assert.match(await everywhere(guest), /BADNAME Station/, "restored: back everywhere");
  ok(await A.req("PUT", `/npc-lists/${bad}`, { json: { visibility: "private" } }));
  assert.doesNotMatch(JSON.stringify((await guest.req("GET", "/community/lists?type=module")).data), /BADNAME/, "made private: not named among a module's places");

  // ---- drafts of "modules only" entries ----
  resetRateLimits();
  const job = await list(A, "Job");
  const [spy, letter] = [await mkNpc(A, "Spy", "module"), await mkBrew(A, "Letter", "module", "PUBLISHED")];
  await add(A, job, "npcs", spy.id); await add(A, job, "homebrew", letter.id);
  ok(await put(A, job, { synopsis: "x" }));
  await publish(A, job);
  ok(await B.req("PUT", `/community/lists/${job}/follow`, { json: {} }));
  ok(await A.req("PUT", `/npcs/${spy.id}`, { json: { ...spy, name: "DRAFT" } }));
  ok(await A.req("PUT", `/homebrew/${letter.id}`, { json: { kind: "handout", entry: { name: "Letter", text: "DRAFT" }, visibility: "module" } }));
  const late = await mkNpc(A, "DRAFT too", "module");
  await add(A, job, "npcs", late.id);
  for (const [who, q] of [[guest, `?list=${job}`], [B, `?list=${job}`], [B, ""]]) {
    assert.equal(ok(await who.req("GET", `/npcs/${spy.id}${q}`)).record.name, "Spy");
    assert.equal(ok(await who.req("GET", `/homebrew/${letter.id}${q}`)).item.entry.text, "PUBLISHED");
    assert.equal((await who.req("GET", `/npcs/${late.id}${q}`)).status, 404, "in no version yet");
  }
  assert.equal(ok(await B.req("POST", `/npcs/${spy.id}/copy`), 201).record.name, "Spy", "a copy is of the version too");
  assert.equal(ok(await B.req("POST", `/homebrew/${letter.id}/copy`), 201).item.entry.text, "PUBLISHED");
  assert.equal(ok(await A.req("GET", `/npcs/${spy.id}`)).record.name, "DRAFT", "its owner has it as it is");
  // In a plain list too, and what changed: only named when GM content is asked for.
  const plain = await list(A, "Plain");
  await add(A, plain, "homebrew", letter.id);
  assert.equal((await guest.req("GET", `/homebrew?list=${plain}&gm=1`)).data.items.length, 0, "a plain list doesn't share it, wherever else it is");
  ok(await B.req("PUT", `/community/lists/${plain}/follow`, { json: {} }));
  assert.deepEqual(ok(await B.req("GET", "/homebrew?scope=lists&gm=1")).items.map((i) => [i.name, i.lists.map((l) => l.name)]), [["Letter", ["Job"]]]);
  const from = ok(await guest.req("GET", `/community/lists/${job}/versions`)).items[0].id;
  await publish(A, job);
  const quiet = ok(await guest.req("GET", `/community/lists/${job}/changes?from=${from}`));
  assert.deepEqual([quiet.added, quiet.changed, quiet.gmHidden], [[], [], 3]);
  assert.equal(ok(await guest.req("GET", `/community/lists/${job}/changes?from=${from}&gm=1`)).changed.length, 2);

  // ---- sharing more needs leave to share; restoring gives back no more than there was ----
  resetRateLimits();
  const [held, heldBrew] = [await mkNpc(C, "Held", "module"), await mkBrew(C, "Held", "module")];
  ok(await M.req("POST", "/admin/users/suspend", { json: { userId: cass.id, days: 5 } }));
  assert.equal((await C.req("PUT", `/npcs/${held.id}?visibility=public`, { json: held })).status, 403);
  assert.equal((await C.req("PUT", `/homebrew/${heldBrew.id}`, { json: { kind: "handout", entry: { name: "Held", text: "x" }, visibility: "public" } })).status, 403);
  ok(await C.req("PUT", `/npcs/${held.id}`, { json: { ...held, name: "Held, edited" } }));
  ok(await C.req("PUT", `/npcs/${held.id}?visibility=private`, { json: held }));
  ok(await M.req("POST", "/admin/users/unsuspend", { json: { userId: cass.id } }));
  await resolve("npc", held.id, "hide"); await resolve("npc", held.id, "hide"); await resolve("npc", held.id, "restore");
  assert.equal(ok(await C.req("GET", `/npcs/${held.id}`)).meta.visibility, "private", "it was private when it was hidden");
  await resolve("homebrew", heldBrew.id, "hide"); await resolve("homebrew", heldBrew.id, "hide"); await resolve("homebrew", heldBrew.id, "restore");
  assert.equal(ok(await C.req("GET", `/homebrew/${heldBrew.id}`)).item.visibility, "module");

  // ---- an author's save loses nothing; others can't break a place ----
  const port = await list(A, "Port"), guard = await mkNpc(A, "Guard", "public"), heist = await list(B, "Heist");
  await add(A, port, "npcs", guard.id);
  ok(await put(A, port, place()));
  const block = { id: "b", type: "member", member: { type: "npc", id: guard.id }, place: port };
  ok(await put(B, heist, { places: [{ id: port }], sections: [{ id: "s", title: "S", blocks: [block] }] }));
  await resolve("npc", guard.id, "hide");
  const open = ok(await B.req("GET", `/npc-lists/${heist}`)).list.module;
  ok(await put(B, heist, { ...open, blurb: "Changed." }));
  await resolve("npc", guard.id, "restore");
  assert.deepEqual(ok(await guest.req("GET", `/community/lists/${heist}`)).list.module.sections[0].blocks.map((b) => b.id), ["b"], "kept through a save while it was hidden");
  assert.equal(ok(await put(B, heist, { places: [{ id: port }], sections: [{ id: "s", title: "S", blocks: [{ ...block, member: { type: "npc", id: "nobody" } }] }] })).list.module.sections[0].blocks.length, 0, "a new one still has to be there");
  // Depth and loops made by someone moving the places around it.
  const chain = [];
  for (let i = 0; i < 5; i++) { chain.push(await list(B, `Deep ${i}`)); ok(await put(B, chain[i], place(i ? { parent: chain[i - 1] } : {}))); }
  const deep = await list(A, "Deep inn"), over = await list(B, "Over");
  ok(await put(A, deep, place({ parent: chain[4] })));
  ok(await put(B, over, place())); ok(await put(B, chain[0], place({ parent: over })));
  assert.equal((await put(A, deep, place({ parent: chain[4], about: "Still mine." }))).status, 200, "where it already was can always be saved");
  const [la, lb] = [await list(A, "Loop A"), await list(B, "Loop B")];
  ok(await put(A, la, place())); ok(await put(B, lb, place()));
  await publish(A, la);
  ok(await put(A, la, place({ parent: lb })));
  ok(await put(B, lb, place({ parent: la })));
  const looped = await A.req("POST", `/npc-lists/${la}/versions`, { json: { changelog: "x" } });
  assert.deepEqual([looped.status, looped.data.error], [400, "invalid_place"], "publishing can't close a circle");
  // The author's own places come first, and others' don't count when they're not listed.
  resetRateLimits();
  const hub = await list(A, "Hub"), bar = await list(A, "Zed's bar"), other = await list(B, "0 first by name");
  ok(await put(A, hub, place())); ok(await put(A, bar, place({ parent: hub }))); ok(await put(B, other, place({ parent: hub })));
  const inside = async () => ok(await guest.req("GET", `/community/lists/${hub}/place`)).inside.map((p) => p.name);
  assert.deepEqual(await inside(), ["Zed's bar", "0 first by name"]);
  ok(await put(A, hub, place({ listOthers: false })));
  assert.deepEqual(await inside(), ["Zed's bar"]);

  // ---- players learn nothing of what they weren't shown ----
  const outer = await list(A, "SECRET OUTER", "private"), inner = await list(A, "Inner", "private"), secret = await list(A, "SECRET MODULE", "private");
  ok(await put(A, outer, place())); ok(await put(A, inner, place({ parent: outer }))); ok(await put(A, secret, { places: [{ id: inner }] }));
  const table = await campaign(A, C, "Quiet");
  await table.run(secret);
  ok(await table.places([{ listId: inner, shown: true }]));
  const player = await table.get(C);
  assert.deepEqual(player.places.map((p) => p.name), ["Inner"]);
  assert.doesNotMatch(JSON.stringify([player.places, player.moduleLore]), new RegExp(`SECRET|${outer}`));
  assert.equal((await table.get(A)).places[0].from, "SECRET MODULE", "the GM is told");
  ok(await table.places([{ listId: inner, shown: true }, { listId: outer, shown: true }]));
  assert.equal((await table.get(C)).places.find((p) => p.name === "Inner").place.parentName, "SECRET OUTER", "shown both: how they fit together");
  // More than fits is refused, not dropped.
  assert.equal((await table.places(Array.from({ length: 31 }, (_, i) => ({ listId: `p${i}`, added: true })))).status, 400);
  ok(await table.places(Array.from({ length: 60 }, (_, i) => ({ listId: `p${i}`, shown: true }))));
  assert.equal((await table.get(A)).state.places.length, 60);

  // ---- turning updates off, or staying on a version, moves nothing ----
  resetRateLimits();
  const dock = await list(A, "Dock"), run2 = await list(A, "Run");
  ok(await put(A, dock, place({}, { synopsis: "ONE" }))); await publish(A, dock);
  ok(await put(A, run2, { places: [{ id: dock }] })); await publish(A, run2);
  ok(await put(A, dock, place({}, { synopsis: "TWO" }))); await publish(A, dock);
  const seen = async (c) => ok(await c.req("GET", `/community/lists/${run2}/setting?gm=1`)).places[0].module.synopsis;
  for (const c of [B, C]) ok(await c.req("PUT", `/community/lists/${run2}/follow`, { json: {} }));
  assert.equal(await seen(C), "TWO");
  ok(await C.req("PATCH", "/account/preferences", { json: { preferences: { autoUpdate: false } } }));
  ok(await B.req("PUT", `/community/lists/${run2}/follow`, { json: { stay: true } }));
  assert.deepEqual([await seen(C), await seen(B)], ["TWO", "TWO"], "as it was when they stopped");
  ok(await put(A, dock, place({}, { synopsis: "THREE" }))); await publish(A, dock);
  assert.deepEqual([await seen(C), await seen(B), await seen(guest)], ["TWO", "TWO", "THREE"], "and there it stays");
  ok(await C.req("PUT", `/community/lists/${run2}/follow`, { json: {} }));
  assert.equal(await seen(C), "THREE", "Update takes the places along");

  // ---- a request stays a sane size ----
  resetRateLimits();
  const big = Array.from({ length: 200 }, (_, i) => ({ id: `l${i}`, name: `Entry ${i}`, text: "x".repeat(3900), shown: true }));
  const ends = [];
  for (let i = 0; i < 4; i++) {
    let parent;
    for (let d = 0; d < 3; d++) { const id = await list(A, `Big ${i}.${d}`); ok(await put(A, id, place(parent ? { parent } : {}, { lore: big }))); parent = id; }
    ends.push(parent);
  }
  const heavy = await list(A, "Heavy");
  ok(await put(A, heavy, { places: ends.map((id) => ({ id })) }));
  const setting = ok(await guest.req("GET", `/community/lists/${heavy}/setting?gm=1`));
  assert.ok(setting.places.filter((p) => p.used).length === 4 && setting.left > 0, "the ones it uses, and what's further out while there's room");
  assert.ok(JSON.stringify(setting).length < 6_000_000, "bounded");
  const wide = await campaign(B, C, "Wide");
  await wide.run(heavy);
  const all = await wide.get(B);
  assert.equal(all.places.length, 12, "every place is there");
  assert.ok(JSON.stringify(all.places).length < 5_000_000);
}

finish(run, "Places safety API regression test passed");
