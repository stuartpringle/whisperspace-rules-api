#!/usr/bin/env node
// Lists holding homebrew + usage counts regression test: adding gear/feats to lists (only what the
// owner can see), list counts, ?list= reads (others see only shared entries), scope=lists (own and
// followed lists, each item naming its lists), community browsing of homebrew-only lists, deleted
// entries leaving lists, and "uses" (others who copied or listed it) with sort=popular.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish } = startCharacterApi("list-homebrew");
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));

async function run() {
  const anon = new Client();
  const gm = await signup("gm@example.com");
  const fan = await signup("fan@example.com");
  const other = await signup("other@example.com");
  await gm.client.req("PUT", "/account/display-name", { json: { displayName: "Sela Vance" } });
  await fan.client.req("PUT", "/account/display-name", { json: { displayName: "Ceres Fan" } });

  const make = async (who, entry, visibility = "public", kind = "weapon") =>
    (await who.client.req("POST", `/homebrew?visibility=${visibility}`, { json: { kind, entry } })).data.item;
  const blaster = await make(gm, { name: "Ion Blaster", damage: 4 });
  const vest = await make(gm, { name: "Riot Vest", protection: 2 }, "public", "armour");
  const secret = await make(gm, { name: "Secret Kit" }, "private", "item");
  const feat = await make(gm, { name: "Dock Rat", category: "Skill" }, "public", "feat");
  const fanPrivate = await make(fan, { name: "Fan Private" }, "private", "item");

  // A list (homebrew only, no NPCs) holds anything its owner can see.
  const list = (await gm.client.req("POST", "/npc-lists", { json: { name: "Ceres Armoury" } })).data.list;
  assert.equal(list.homebrewCount, 0);
  const add = (who, listId, id) => who.client.req("PUT", `/npc-lists/${listId}/homebrew/${id}`);
  for (const item of [blaster, vest, secret, feat]) assert.equal((await add(gm, list.id, item.id)).status, 200);
  assert.equal((await add(gm, list.id, blaster.id)).status, 200, "adding twice is fine");
  assert.equal((await add(gm, list.id, fanPrivate.id)).status, 404, "others' private entries can't be added");
  assert.equal((await add(fan, list.id, blaster.id)).status, 404, "only the owner changes a list");
  const mine = (await gm.client.req("GET", "/npc-lists")).data.items.find((l) => l.id === list.id);
  assert.deepEqual([mine.count, mine.homebrewCount, mine.hiddenCount], [0, 4, 1]);
  const marked = (await gm.client.req("GET", `/npc-lists?homebrew=${secret.id}`)).data.items.find((l) => l.id === list.id);
  assert.equal(marked.contains, true);

  // ?list=: the owner sees everything; others (once shared) see only the shared entries.
  const names = (r) => r.data.items.map((i) => i.name);
  assert.deepEqual(names(await gm.client.req("GET", `/homebrew?list=${list.id}`)), ["Dock Rat", "Ion Blaster", "Riot Vest", "Secret Kit"]);
  assert.equal((await fan.client.req("GET", `/homebrew?list=${list.id}`)).status, 404, "private list");
  assert.equal((await anon.req("GET", "/community/lists")).data.items.length, 0);
  await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "public" } });
  assert.deepEqual(names(await anon.req("GET", `/homebrew?list=${list.id}`)), ["Dock Rat", "Ion Blaster", "Riot Vest"]);
  assert.deepEqual(names(await anon.req("GET", `/homebrew?list=${list.id}&kind=feat`)), ["Dock Rat"]);
  const browsed = (await anon.req("GET", "/community/lists")).data.items;
  assert.deepEqual(browsed.map((l) => [l.name, l.count, l.homebrewCount]), [["Ceres Armoury", 0, 3]], "homebrew-only lists are browsable");

  // scope=lists: entries in your own lists and followed lists, each naming its lists.
  assert.equal((await anon.req("GET", "/homebrew?scope=lists")).status, 401);
  assert.deepEqual((await fan.client.req("GET", "/homebrew?scope=lists")).data.items, []);
  await fan.client.req("PUT", `/community/lists/${list.id}/follow`, { json: {} });
  const followed = (await fan.client.req("GET", "/homebrew?scope=lists")).data.items;
  assert.deepEqual(followed.map((i) => [i.name, i.lists.map((l) => l.name)]), [["Dock Rat", ["Ceres Armoury"]], ["Ion Blaster", ["Ceres Armoury"]], ["Riot Vest", ["Ceres Armoury"]]]);
  // An admin sees every entry, so their query has no viewer or list to check against.
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  const all = await admin.client.req("GET", `/homebrew?list=${list.id}`);
  assert.deepEqual([all.status, names(all)], [200, ["Dock Rat", "Ion Blaster", "Riot Vest", "Secret Kit"]], JSON.stringify(all.data));
  await admin.client.req("PUT", `/community/lists/${list.id}/follow`, { json: {} });
  const theirs = await admin.client.req("GET", "/homebrew?scope=lists");
  assert.deepEqual([theirs.status, names(theirs)], [200, ["Dock Rat", "Ion Blaster", "Riot Vest", "Secret Kit"]], JSON.stringify(theirs.data));
  await admin.client.req("DELETE", `/community/lists/${list.id}/follow`);
  const fanList = (await fan.client.req("POST", "/npc-lists", { json: { name: "My Picks" } })).data.list;
  await add(fan, fanList.id, blaster.id);
  await add(fan, fanList.id, fanPrivate.id);
  const both = (await fan.client.req("GET", "/homebrew?scope=lists")).data.items;
  assert.deepEqual(both.find((i) => i.name === "Ion Blaster").lists.map((l) => l.name).sort(), ["Ceres Armoury", "My Picks"]);
  assert.ok(both.some((i) => i.name === "Fan Private"), "your own private entries in your lists");
  await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "private" } });
  assert.deepEqual(names(await fan.client.req("GET", "/homebrew?scope=lists")), ["Fan Private", "Ion Blaster"], "a list made private drops out");
  await gm.client.req("PUT", `/npc-lists/${list.id}`, { json: { visibility: "public" } });

  // Uses: others who copied it or put it in a list (the owner's own lists don't count; each person once).
  await fan.client.req("POST", `/homebrew/${blaster.id}/copy`);
  await other.client.req("POST", `/homebrew/${vest.id}/copy`);
  const uses = Object.fromEntries((await anon.req("GET", "/homebrew?scope=public")).data.items.map((i) => [i.name, i.uses]));
  assert.deepEqual(uses, { "Dock Rat": 0, "Ion Blaster": 1, "Riot Vest": 1 });
  await add(other, (await other.client.req("POST", "/npc-lists", { json: { name: "Loot" } })).data.list.id, blaster.id);
  assert.equal((await anon.req("GET", `/homebrew/${blaster.id}`)).data.item.uses, 2);
  assert.deepEqual(names(await anon.req("GET", "/homebrew?scope=public&sort=popular")), ["Ion Blaster", "Riot Vest", "Dock Rat"]);
  assert.deepEqual(names(await anon.req("GET", "/homebrew?scope=public&sort=popular&limit=1&offset=1")), ["Riot Vest"]);

  // NPCs carry uses too.
  const npc = (await gm.client.req("POST", "/npcs?visibility=public", { json: { ...guard, id: undefined, name: "Dock Boss" } })).data.record;
  await fan.client.req("POST", `/npcs/${npc.id}/copy`);
  await fan.client.req("PUT", `/npc-lists/${fanList.id}/npcs/${npc.id}`);
  assert.equal((await anon.req("GET", "/npcs?scope=public")).data.items.find((n) => n.name === "Dock Boss").uses, 1, "copy + list by one person = 1");

  // Deleting an entry takes it out of every list; deleting a list forgets its entries.
  assert.equal((await gm.client.req("DELETE", `/homebrew/${feat.id}`)).status, 200);
  assert.deepEqual(names(await gm.client.req("GET", `/homebrew?list=${list.id}`)), ["Ion Blaster", "Riot Vest", "Secret Kit"]);
  assert.equal((await gm.client.req("DELETE", `/npc-lists/${list.id}/homebrew/${secret.id}`)).status, 200);
  assert.equal((await gm.client.req("GET", "/npc-lists")).data.items.find((l) => l.id === list.id).homebrewCount, 2);
  assert.equal((await gm.client.req("DELETE", `/npc-lists/${list.id}`)).status, 200);
  assert.deepEqual(names(await fan.client.req("GET", "/homebrew?scope=lists")), ["Fan Private", "Ion Blaster"]);
}

finish(run, "List homebrew API regression test passed");
