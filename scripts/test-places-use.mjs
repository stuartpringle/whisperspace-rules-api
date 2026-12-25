#!/usr/bin/env node
// Places in use, and "modules only" entries (places.php, content.php): a module that uses places (sections with
// their NPCs, files and merchants; the setting; publishing), a campaign's places, and NPCs and homebrew that
// are only in their owner's modules: who gets them, and only when GM content is asked for. Throwaway database.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, resetRateLimits, sql } = startCharacterApi("places-use");
const npc = (name) => ({ id: crypto.randomUUID(), version: 1, name, tier: 1, type: "human", competencies: {}, attacks: [], armour: [], specials: [], createdAt: "2026-12-24T00:00:00Z", updatedAt: "2026-12-24T00:00:00Z" });
const names = (r) => r.data.items.map((i) => i.name).sort();

async function run() {
  const [ada, bodie, cass] = [await signup("ada@example.com"), await signup("bodie@example.com"), await signup("cass@example.com")];
  const [A, B, C, guest] = [ada.client, bodie.client, cass.client, new Client()];
  for (const [c, displayName] of [[A, "Ada"], [B, "Bodie"], [C, "Cass"]]) assert.equal((await c.req("PUT", "/account/display-name", { json: { displayName } })).status, 200);
  const ok = (r, status = 200) => (assert.equal(r.status, status, JSON.stringify(r.data)), r.data);
  const makeNpc = async (c, name, visibility) => ok(await c.req("POST", `/npcs?visibility=${visibility}`, { json: npc(name) }), 201).record.id;
  const makeHomebrew = async (c, name, visibility) => ok(await c.req("POST", "/homebrew", { json: { kind: "handout", entry: { name, text: "Read me." }, visibility } }), 201).item.id;
  const makeList = async (c, name, visibility = "public") => ok(await c.req("POST", "/npc-lists", { json: { name, visibility } }), 201).list.id;
  const put = (c, id, module) => c.req("PUT", `/npc-lists/${id}/module`, { json: { sections: [], ...module } });
  const add = async (c, list, type, id) => ok(await c.req("PUT", `/npc-lists/${list}/${type}/${id}`));

  // ---- modules only ----
  const [open, spoiler, mine] = [await makeNpc(A, "Guard", "public"), await makeNpc(A, "The Traitor", "module"), await makeNpc(A, "Draft", "private")];
  const letter = await makeHomebrew(A, "Confession", "module");
  assert.deepEqual(names(await B.req("GET", "/npcs?scope=public")), ["Guard"], "not in the community");
  assert.equal((await B.req("GET", "/homebrew?scope=public")).data.items.length, 0);
  assert.equal((await B.req("GET", `/npcs/${spoiler}`)).status, 404, "not by its link either");
  const list = await makeList(A, "Dock Job");
  for (const id of [open, spoiler, mine]) await add(A, list, "npcs", id);
  await add(A, list, "homebrew", letter);
  assert.deepEqual(names(await B.req("GET", `/npcs?list=${list}&gm=1`)), ["Guard"], "a plain list doesn't share it");
  assert.equal(ok(await A.req("GET", `/npc-lists/${list}`)).list.hiddenCount, 3);

  const blocks = [spoiler, open].map((id, i) => ({ id: `n${i}`, type: "member", member: { type: "npc", id } }));
  ok(await put(A, list, { sections: [{ id: "s", title: "Dock", blocks }] }));
  assert.equal(ok(await A.req("GET", `/npc-lists/${list}`)).list.hiddenCount, 1, "a module does");
  const check = async (when) => {
    for (const c of [B, guest]) {
      const without = await c.req("GET", `/npcs?list=${list}`);
      assert.deepEqual([names(without), without.data.gmHidden], [["Guard"], 1], `${when}: left out until asked, and said so`);
      const asked = await c.req("GET", `/npcs?list=${list}&gm=1`);
      assert.deepEqual([names(asked), asked.data.gmHidden], [["Guard", "The Traitor"], undefined], when);
      assert.equal(asked.data.items.find((n) => n.id === spoiler).author, "Ada", "credited");
      assert.equal((await c.req("GET", `/homebrew?list=${list}`)).data.gmHidden, 1);
      assert.deepEqual(names(await c.req("GET", `/homebrew?list=${list}&gm=1`)), ["Confession"]);
      assert.equal((await c.req("GET", `/npcs/${spoiler}?list=${list}`)).status, 200);
    }
  };
  await check("live");
  assert.equal(ok(await A.req("POST", `/npc-lists/${list}/versions`, { json: { changelog: "First." } }), 201).skipped, 1, "only the private one is left out of a version");
  await check("published");
  assert.equal((await B.req("GET", `/npcs/${spoiler}`)).status, 404, "still not on its own");
  ok(await B.req("PUT", `/community/lists/${list}/follow`, { json: {} }));
  assert.equal((await B.req("GET", `/npcs/${spoiler}`)).status, 200, "a follower has it (an encounter opens it by id)");
  assert.ok([403, 404].includes((await B.req("PUT", `/npcs/${spoiler}`, { json: npc("Mine now") })).status), "but can't change it");
  assert.ok([403, 404].includes((await B.req("DELETE", `/npcs/${spoiler}`)).status));
  assert.equal((await B.req("PUT", `/npc-lists/${await makeList(B, "Bodie's")}/npcs/${spoiler}`)).status, 404, "or put it in a list of their own");
  ok(await B.req("POST", `/npcs/${spoiler}/copy?list=${list}`), 201);
  assert.deepEqual([names(await B.req("GET", "/homebrew?scope=lists")), names(await B.req("GET", "/homebrew?scope=lists&gm=1"))], [[], ["Confession"]]);

  // Reported, hidden, and restored as it was: not made public.
  resetRateLimits();
  ok(await C.req("POST", "/reports", { json: { type: "npc", id: spoiler, reason: "other" } }), 201);
  sql(`UPDATE users SET is_admin = 1 WHERE email = 'cass@example.com'`);
  ok(await C.req("POST", "/admin/reports/resolve", { json: { type: "npc", id: spoiler, action: "hide" } }));
  assert.deepEqual(names(await B.req("GET", `/npcs?list=${list}&gm=1`)), ["Guard"], "hidden goes from versions too");
  assert.equal((await A.req("PUT", `/npcs/${spoiler}?visibility=module`, { json: { ...npc("The Traitor"), id: spoiler } })).status, 403, "its owner can't share it again");
  ok(await C.req("POST", "/admin/reports/resolve", { json: { type: "npc", id: spoiler, action: "restore" } }));
  assert.equal(ok(await A.req("GET", `/npcs/${spoiler}`)).meta.visibility, "module");
  sql(`UPDATE users SET is_admin = 0 WHERE email = 'cass@example.com'`);

  // ---- a module that uses places ----
  resetRateLimits();
  const [system, station, hideout] = [await makeList(A, "Kepler System"), await makeList(A, "Kepler Station"), await makeList(A, "Hideout", "private")];
  ok(await put(A, system, { place: { kind: "planet" }, lore: [{ id: "k", name: "The Belt", text: "Rocks.", shown: true }] }));
  const boss = await makeNpc(A, "Dock Boss", "module");
  await add(A, station, "npcs", boss);
  const merchants = [{ id: "m1", name: "Maro's", shown: true, shop: {} }, { id: "m2", name: "Back room", shown: false, shop: {} }];
  ok(await put(A, station, { synopsis: "It's sinking.", place: { kind: "station", parent: system, about: "A ring.", merchants }, lore: [{ id: "l1", name: "The Ring", shown: true }, { id: "l2", name: "Marn", shown: false }], sections: [{ id: "p", title: "Deck", blocks: [{ id: "own", type: "merchant", merchantId: "m1" }, { id: "no", type: "merchant", merchantId: "zz" }] }] }));
  assert.deepEqual(ok(await A.req("GET", `/npc-lists/${station}`)).list.module.sections[0].blocks.map((b) => b.id), ["own"], "a place's section can hold its own merchants");
  ok(await put(A, hideout, { place: { kind: "site" } }));
  const heist = await makeList(B, "Heist");
  const uses = {
    places: [{ id: station }],
    sections: [{ id: "s", title: "Deck", blocks: [
      { id: "b1", type: "member", member: { type: "npc", id: boss }, place: station },
      { id: "b2", type: "merchant", merchantId: "m2", place: station },
      { id: "b3", type: "member", member: { type: "npc", id: open }, place: station },
      { id: "b4", type: "merchant", merchantId: "m1", place: system },
      { id: "b5", type: "text", text: "Go." },
    ] }],
  };
  assert.equal((await put(B, heist, { places: [{ id: hideout }] })).status, 400, "someone else's private place");
  assert.equal((await put(B, heist, { places: [{ id: list }] })).status, 400, "a module isn't a place");
  const saved = ok(await put(B, heist, uses)).list.module;
  assert.deepEqual([saved.places, saved.sections[0].blocks.map((b) => b.id)], [[{ id: station, name: "Kepler Station" }], ["b1", "b2", "b5"]], "only what the places it uses have");
  const setting = async (c, id, q = "?gm=1") => ok(await c.req("GET", `/community/lists/${id}/setting${q}`)).places;
  assert.deepEqual((await setting(C, heist)).map((p) => [p.name, p.kind, p.used, p.module.synopsis]), [["Kepler Station", "station", true, "It's sinking."], ["Kepler System", "planet", false, undefined]]);
  assert.doesNotMatch(JSON.stringify(await setting(C, heist, "")), /sinking|Marn|Back room/, "the GM's text waits to be asked for");
  assert.deepEqual((await setting(C, station)).map((p) => [p.name, p.used]), [["Kepler System", false]], "a place's setting is what it's inside");
  assert.equal((await C.req("GET", `/npcs/${boss}`)).status, 404);
  ok(await C.req("PUT", `/community/lists/${heist}/follow`, { json: {} }));
  assert.equal((await C.req("GET", `/npcs/${boss}`)).status, 200, "a follower of the module has the NPCs of its places");
  assert.deepEqual((await guest.req("GET", "/community/lists?type=module&q=Heist")).data.items[0].card.places, ["Kepler Station"]);

  // Publishing, and a place that goes private.
  ok(await B.req("POST", `/npc-lists/${heist}/versions`, { json: {} }), 201);
  assert.equal(ok(await B.req("GET", `/npc-lists/${heist}/changes`)).sectionsChanged, false);
  ok(await A.req("PUT", `/npc-lists/${station}`, { json: { visibility: "private" } }));
  const seen = ok(await C.req("GET", `/community/lists/${heist}`)).list.module;
  assert.deepEqual([seen.places, seen.sections[0].blocks.map((b) => b.id)], [[], ["b5"]], "readers lose what they can't open");
  const kept = ok(await B.req("GET", `/npc-lists/${heist}`)).list.module;
  assert.deepEqual([kept.places[0].name, kept.sections[0].blocks.length], ["Kepler Station", 3], "its author doesn't");
  assert.equal(ok(await put(B, heist, kept)).list.module.sections[0].blocks.length, 3, "nor by saving");
  const refused = await B.req("POST", `/npc-lists/${heist}/versions`, { json: {} });
  assert.deepEqual([refused.status, refused.data.error, refused.data.details.names], [400, "private_places", ["Kepler Station"]]);
  assert.equal((await guest.req("GET", "/community/lists?type=module&q=Heist")).data.items.length, 0, "with nothing left that others can see, it isn't listed");
  ok(await A.req("PUT", `/npc-lists/${station}`, { json: { visibility: "public" } }));
  ok(await put(A, station, { ...(ok(await A.req("GET", `/npc-lists/${station}`)).list.module), aiUse: "some" }));
  assert.equal((await put(B, heist, { ...kept, aiUse: "none" })).data.error, "ai_content");

  // ---- a campaign's places ----
  resetRateLimits();
  ok(await put(A, hideout, { synopsis: "Bugged.", place: { kind: "site", about: "A cellar." }, lore: [{ id: "h", name: "The Door", shown: true }, { id: "h2", name: "The Bug", shown: false }] }));
  const { campaign } = ok(await A.req("POST", "/campaigns", { json: { name: "Neon Tide" } }), 201);
  const { code } = ok(await A.req("POST", `/campaigns/${campaign.id}/invite`));
  ok(await C.req("POST", "/campaigns/join", { json: { code } }));
  ok(await A.req("POST", `/campaigns/${campaign.id}/progress`, { json: { listId: heist } }));
  let now = ok(await A.req("GET", `/campaigns/${campaign.id}`)).campaign;
  assert.deepEqual(now.places.map((p) => [p.name, p.from, p.added, p.shown]), [["Kepler Station", "Heist", false, false], ["Kepler System", undefined, false, false]]);
  const state = { ...now.state, places: [{ listId: hideout, added: true, shown: true }, { listId: system, shown: false }] };
  now = ok(await A.req("PUT", `/campaigns/${campaign.id}`, { json: { state, revision: now.revision } })).campaign;
  assert.deepEqual([now.places.map((p) => p.name), now.state.places.length], [["Hideout", "Kepler Station", "Kepler System"], 1]);
  assert.equal(now.places[0].synopsis, "Bugged.");
  const player = ok(await C.req("GET", `/campaigns/${campaign.id}`));
  assert.deepEqual(player.campaign.places.map((p) => [p.name, p.place.about, p.lore.map((l) => l.name)]), [["Hideout", "A cellar.", ["The Door"]]], "a GM's private place, shown: what players may read of it");
  assert.doesNotMatch(JSON.stringify(player), /Bugged|The Bug|Marn|Kepler/, "nothing else");
}

finish(run, "Places in use API regression test passed");
