#!/usr/bin/env node
// Places API regression test (places.php): a list whose module has a place part. What's saved, places inside
// places (yours, someone else's; no loops, a depth limit; an outer place that goes), who gets the GM's text,
// what's listed on a place's page, browsing, versions, copies. Runs on a throwaway database.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, resetRateLimits } = startCharacterApi("places");

async function run() {
  const [ada, bodie, cass] = [await signup("ada@example.com"), await signup("bodie@example.com"), await signup("cass@example.com")];
  const [A, B, C, guest] = [ada.client, bodie.client, cass.client, new Client()];
  for (const [c, displayName] of [[A, "Ada"], [B, "Bodie"], [C, "Cass"]]) assert.equal((await c.req("PUT", "/account/display-name", { json: { displayName } })).status, 200);
  const put = (c, id, place, rest = {}) => c.req("PUT", `/npc-lists/${id}/module`, { json: { sections: [], ...rest, place } });
  const make = async (c, name, place, { visibility = "public", ...rest } = {}) => {
    const { list } = (await c.req("POST", "/npc-lists", { json: { name, visibility } })).data;
    const saved = await put(c, list.id, place, rest);
    assert.equal(saved.status, 200, JSON.stringify(saved.data));
    return saved.data.list;
  };
  const page = async (c, id) => (await c.req("GET", `/community/lists/${id}/place`)).data;

  // What's saved.
  const system = await make(A, "Kepler System", { kind: "whisperspace", about: " Six worlds. ", listOthers: true, junk: 1 });
  assert.deepEqual(system.module.place, { kind: "whisperspace", about: "Six worlds." });
  assert.equal((await put(A, system.id, { kind: "castle" })).status, 400);
  assert.equal((await put(A, system.id, "station")).status, 400);
  const station = await make(A, "Kepler Station", {
    kind: "station", parent: system.id, about: "A ring past its best.",
    merchants: [{ id: "m1", name: "Maro's", notes: "Fence.", shown: true, shop: { mode: "buy" } }, { id: "m2", name: "Back room", shown: false, shop: {} }, { name: "" }],
  }, {
    synopsis: "The dockmaster is the traitor.", blurb: "A worn station.",
    sections: [{ id: "s", title: "Dock 9", blocks: [{ id: "b", type: "text", text: "The body is here." }] }],
    lore: [{ id: "l1", name: "The Ring", text: "Old.", shown: true }, { id: "l2", name: "Marn", text: "Runs it all.", shown: false }],
  });
  assert.deepEqual([station.module.place.parent, station.module.place.parentName, station.module.place.merchants.length], [system.id, "Kepler System", 2]);

  // Who gets the GM's text: its author; anyone else only when they ask.
  for (const c of [B, guest]) {
    const got = await c.req("GET", `/community/lists/${station.id}`);
    const { list } = got.data;
    assert.equal(list.gmHidden, true);
    assert.deepEqual(list.module, { blurb: "A worn station.", place: { kind: "station", parent: system.id, about: "A ring past its best.", parentName: "Kepler System", merchants: [station.module.place.merchants[0]] }, lore: [{ id: "l1", name: "The Ring", shown: true, text: "Old." }], tools: [], sections: [] });
    assert.doesNotMatch(JSON.stringify(got.data), /traitor|body|Marn|Back room|Dock 9/, "none of it is sent");
    const asked = (await c.req("GET", `/community/lists/${station.id}?gm=1`)).data.list;
    assert.deepEqual([asked.gmHidden, asked.module.synopsis, asked.module.sections.length], [undefined, "The dockmaster is the traitor.", 1]);
  }
  assert.equal((await A.req("GET", `/community/lists/${station.id}`)).data.list.module.synopsis, "The dockmaster is the traitor.", "the author has it all");
  assert.equal((await A.req("GET", `/community/lists/${station.id}?gm=0`)).data.list.module.synopsis, undefined, "or can look at it as players do");
  const followed = await B.req("PUT", `/community/lists/${station.id}/follow`, { json: {} });
  assert.doesNotMatch(JSON.stringify(followed.data), /traitor/, "following doesn't show it either");
  assert.doesNotMatch(JSON.stringify((await B.req("GET", "/npc-lists")).data), /traitor/, "nor does the list of what you follow");
  assert.match(JSON.stringify((await B.req("GET", "/npc-lists?gm=1")).data), /traitor/, "a GM's tools ask");

  // Inside: the author's, others', and a switch to leave others' out.
  const bar = await make(B, "The Brine Bar", { kind: "site", parent: station.id }, { blurb: "Wet." });
  const secret = await make(A, "Vault", { kind: "site", parent: station.id }, { visibility: "private" });
  assert.deepEqual((await page(guest, bar.id)).path.map((p) => [p.name, p.kind, !!p.id]), [["Kepler System", "whisperspace", true], ["Kepler Station", "station", true]], "outermost first");
  assert.deepEqual((await page(guest, station.id)).inside, [{ id: bar.id, name: "The Brine Bar", kind: "site", author: "Bodie", byAuthor: false, blurb: "Wet." }]);
  assert.deepEqual((await page(A, station.id)).inside.map((p) => [p.name, p.byAuthor]), [["Vault", true], ["The Brine Bar", false]], "your own private ones too, first");
  assert.equal((await put(A, station.id, { ...station.module.place, listOthers: false }, { ...station.module, place: undefined })).status, 200);
  assert.deepEqual((await page(guest, station.id)).inside, []);
  assert.equal((await page(guest, bar.id)).path.length, 2, "it still says where it is");

  // No loops, no other people's private places, not too deep.
  assert.equal((await put(A, system.id, { kind: "whisperspace", parent: system.id })).status, 400, "not in itself");
  const loop = await put(A, system.id, { kind: "whisperspace", parent: bar.id });
  assert.equal(loop.status, 400, "not in what's inside it, whoever made it");
  assert.match(loop.data.details.message, /The Brine Bar is inside this place/);
  assert.equal((await put(B, bar.id, { kind: "site", parent: secret.id })).status, 400, "someone else's private place");
  const plain = (await A.req("POST", "/npc-lists", { json: { name: "Not a place", visibility: "public" } })).data.list;
  assert.equal((await put(B, bar.id, { kind: "site", parent: plain.id })).status, 400, "a plain list");
  let inner = station;
  for (let depth = 3; depth <= 6; depth++) inner = await make(A, `Level ${depth}`, { kind: "site", parent: inner.id });
  const tooDeep = (await A.req("POST", "/npc-lists", { json: { name: "Level 7" } })).data.list;
  assert.equal((await put(A, tooDeep.id, { kind: "site", parent: inner.id })).status, 400, "six deep at most");
  assert.equal((await page(A, inner.id)).path.length, 5);

  // The outer place goes private, then goes: the inner one stays, with its name.
  resetRateLimits();
  assert.equal((await A.req("PUT", `/npc-lists/${station.id}`, { json: { visibility: "private" } })).status, 200);
  assert.deepEqual((await page(guest, bar.id)).path, [{ id: null, name: "Kepler Station" }]);
  assert.equal((await put(B, bar.id, { kind: "site", parent: station.id, about: "Open late." })).status, 200, "it can still be edited where it is");
  assert.equal((await A.req("DELETE", `/npc-lists/${station.id}`)).status, 200);
  assert.deepEqual((await page(guest, bar.id)).path, [{ id: null, name: "Kepler Station" }]);

  // Browsing: places apart from modules, by kind; a place of writing alone is worth showing.
  const adventure = (await A.req("POST", "/npc-lists", { json: { name: "Dock Job", visibility: "public" } })).data.list;
  await A.req("PUT", `/npc-lists/${adventure.id}/module`, { json: { sections: [] } });
  const browse = async (query) => (await guest.req("GET", `/community/lists?${query}`)).data.items;
  const places = await browse("type=place&sort=new");
  assert.ok(places.some((l) => l.name === "Kepler System") && !places.some((l) => ["Dock Job", "Not a place"].includes(l.name)));
  assert.deepEqual((({ isModule, isPlace, card }) => [isModule, isPlace, card.place])(places.find((l) => l.id === bar.id)), [false, true, { kind: "site", parentName: "Kepler Station" }]);
  assert.ok((await browse("type=place&kind=whisperspace")).every((l) => l.card.place.kind === "whisperspace"));
  assert.equal((await guest.req("GET", "/community/lists?type=place&kind=castle")).status, 400);
  assert.ok((await browse("type=module")).every((l) => !l.isPlace));

  // Versions: others see the published one, where it was then; a copy is a place too.
  assert.equal((await B.req("POST", `/npc-lists/${bar.id}/versions`, { json: { changelog: "Open." } })).status, 201, "writing alone can be published");
  await put(B, bar.id, { kind: "town", parent: system.id, about: "Moved." });
  const seen = (await C.req("GET", `/community/lists/${bar.id}`)).data.list;
  assert.deepEqual([seen.module.place.kind, seen.module.place.about, seen.version.label], ["site", "Open late.", "1"]);
  assert.deepEqual((await page(guest, system.id)).inside.map((p) => p.name), [], "not moved until it's published");
  await B.req("POST", `/npc-lists/${bar.id}/versions`, { json: { changelog: "Moved." } });
  assert.deepEqual((await page(guest, system.id)).inside.map((p) => p.name), ["The Brine Bar"]);
  const copy = (await B.req("POST", `/npc-lists/${bar.id}/duplicate`, { json: {} })).data.list;
  assert.equal(copy.module.place.kind, "town");
  assert.ok((await page(B, system.id)).inside.some((p) => p.id === copy.id));
  assert.equal((await guest.req("GET", `/community/lists/${adventure.id}/place`)).status, 404, "a module isn't a place");
}

finish(run, "Places API regression test passed");
