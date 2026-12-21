#!/usr/bin/env node
// Official rules entries in lists and modules: added by key "<kind>:<id>", shown in module
// sections, published in versions (they're everyone's), compared between versions, copied with a
// list, and browsed in the community.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { signup, finish } = startCharacterApi("official-members");

async function run() {
  const author = await signup("author@example.com");
  await author.client.req("PUT", "/account/display-name", { json: { displayName: "Sela" } });
  const gm = await signup("gm@example.com");
  const A = author.client;
  const G = gm.client;

  const list = (await A.req("POST", "/npc-lists", { json: { name: "Dock shop", visibility: "public" } })).data.list;
  const rifle = "weapon:assault-rifle";
  const feat = "feat:quick-draw";
  const add = await A.req("PUT", `/npc-lists/${list.id}/official/${encodeURIComponent(rifle)}`);
  assert.equal(add.status, 200, JSON.stringify(add.data));
  assert.deepEqual(add.data.list.official, [rifle]);
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/official/${encodeURIComponent(rifle)}`)).data.list.official.length, 1, "adding twice is fine");
  await A.req("PUT", `/npc-lists/${list.id}/official/${encodeURIComponent(feat)}`);
  for (const bad of ["pregen:x", "weapon:", "weapon:a b", "weapon"]) {
    assert.equal((await A.req("PUT", `/npc-lists/${list.id}/official/${encodeURIComponent(bad)}`)).status, 400, bad);
  }
  assert.equal((await G.req("PUT", `/npc-lists/${list.id}/official/${encodeURIComponent(rifle)}`)).status, 404, "only the owner");
  const holds = await A.req("GET", `/npc-lists?official=${encodeURIComponent(rifle)}`);
  assert.equal(holds.data.items.find((l) => l.id === list.id).contains, true);

  // The community sees a list of official gear alone.
  const browse = await G.req("GET", "/community/lists?q=Dock");
  assert.ok(browse.data.items.some((l) => l.id === list.id), "a list of official entries is worth browsing");

  // In a module: a section block may name an official member of the list; others are dropped.
  const put = await A.req("PUT", `/npc-lists/${list.id}/module`, {
    json: { sections: [{ id: "s1", title: "The stall", blocks: [
      { id: "b1", type: "member", member: { type: "official", id: rifle } },
      { id: "b2", type: "member", member: { type: "official", id: "weapon:not-in-the-list" } },
    ] }] },
  });
  assert.equal(put.status, 200, JSON.stringify(put.data));
  assert.deepEqual(put.data.list.module.sections[0].blocks.map((b) => b.member.id), [rifle]);

  // Published: a module of official entries alone may be published; followers see its keys.
  const v1 = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { changelog: "First" } });
  assert.equal(v1.status, 201, JSON.stringify(v1.data));
  await G.req("PUT", `/community/lists/${list.id}/follow`, { json: {} });
  const seen = await G.req("GET", `/community/lists/${list.id}`);
  assert.deepEqual([...seen.data.list.official].sort(), [feat, rifle]);
  assert.equal(seen.data.list.module.sections[0].blocks.length, 1);

  // Taken out after publishing: followers keep their version's; the changes say so.
  await A.req("DELETE", `/npc-lists/${list.id}/official/${encodeURIComponent(feat)}`);
  const own = await A.req("GET", "/npc-lists");
  assert.deepEqual(own.data.items.find((l) => l.id === list.id).official, [rifle]);
  assert.deepEqual([...(await G.req("GET", `/community/lists/${list.id}`)).data.list.official].sort(), [feat, rifle], "the follower's version keeps it");
  const changes = await A.req("GET", `/npc-lists/${list.id}/changes`);
  assert.deepEqual(changes.data.removed, [{ type: "official", id: feat, name: feat }]);

  // Taking it out of the list drops its block from the live module.
  await A.req("DELETE", `/npc-lists/${list.id}/official/${encodeURIComponent(rifle)}`);
  assert.equal((await A.req("GET", "/npc-lists")).data.items.find((l) => l.id === list.id).module.sections[0].blocks.length, 0);

  // Duplicated with the list.
  await A.req("PUT", `/npc-lists/${list.id}/official/${encodeURIComponent(rifle)}`);
  const copy = await A.req("POST", `/npc-lists/${list.id}/duplicate`);
  assert.equal(copy.status, 201, JSON.stringify(copy.data));
  assert.deepEqual(copy.data.list.official, [rifle]);

  // Deleting the list takes its official entries with it.
  assert.equal((await A.req("DELETE", `/npc-lists/${copy.data.list.id}`)).status, 200);
}

finish(run, "Official members API regression test passed");
