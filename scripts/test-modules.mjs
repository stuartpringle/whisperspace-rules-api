#!/usr/bin/env node
// Module API regression test: a list with module details and sections, published versions
// (snapshots), followers pinned to a version, what changed between versions, copying from a version,
// moderation reaching into snapshots, and media kept while a version refers to it.
import assert from "node:assert/strict";
import { existsSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish, php, work, mediaDir } = startCharacterApi("modules");
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));

async function run() {
  const anon = new Client();
  const author = await signup("author@example.com");
  await author.client.req("PUT", "/account/display-name", { json: { displayName: "Sela" } });
  const gm = await signup("gm@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  const A = author.client;
  const G = gm.client;

  const npc = async (name, visibility) => (await A.req("POST", `/npcs?visibility=${visibility}`, { json: { ...guard, id: undefined, name } })).data.record.id;
  const brew = async (entry, visibility = "public", kind = "handout") => (await A.req("POST", `/homebrew?visibility=${visibility}`, { json: { kind, entry } })).data.item;
  const boss = await npc("Dock Boss", "public");
  const draft = await npc("Secret Twist", "private");
  const letter = await brew({ name: "Letter", text: "Meet me at dock 9." });
  const crate = await brew({ name: "Crate", cost: 5, effect: "A crate." }, "public", "item");

  const list = (await A.req("POST", "/npc-lists", { json: { name: "Dock Job", visibility: "public" } })).data.list;
  for (const id of [boss, draft]) assert.equal((await A.req("PUT", `/npc-lists/${list.id}/npcs/${id}`)).status, 200);
  for (const item of [letter, crate]) assert.equal((await A.req("PUT", `/npc-lists/${list.id}/homebrew/${item.id}`)).status, 200);

  // The module object: details and sections pointing at members (others are dropped).
  const png = join(work, "cover.png");
  php('$i=imagecreatetruecolor(800,500); imagefill($i,0,0,imagecolorallocate($i,10,60,120)); imagepng($i,$argv[1]);', png);
  const cover = (await A.req("POST", "/homebrew/media", { body: readFileSync(png), contentType: "image/png" })).data.url;
  assert.equal((await G.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [] } })).status, 404, "owner only");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { cover: "https://evil.example/x.png", sections: [] } })).status, 400);
  const set = await A.req("PUT", `/npc-lists/${list.id}/module`, { json: {
    cover, blurb: "A heist at the docks.", tierMin: 3, tierMax: 1, playersMin: 3, playersMax: 5,
    sections: [
      { id: "act1", title: "Act 1: The letter", notes: "Hand it over at the bar.", items: [{ type: "homebrew", id: letter.id }, { type: "npc", id: "not-a-member" }] },
      { title: "Act 2: The docks", items: [{ type: "npc", id: boss }, { type: "npc", id: draft }, { type: "homebrew", id: crate.id }] },
    ],
  } });
  assert.equal(set.status, 200, JSON.stringify(set.data));
  const mod = set.data.list.module;
  assert.deepEqual([mod.tierMin, mod.tierMax, mod.playersMin, mod.playersMax], [1, 3, 3, 5], "ranges ordered");
  assert.deepEqual(mod.sections[0].items, [{ type: "homebrew", id: letter.id }], "non-members dropped");
  assert.equal(mod.sections[1].items.length, 3);
  assert.equal(set.data.list.latestVersion, null);

  // No versions yet: others see the live list (as before).
  assert.deepEqual((await anon.req("GET", `/npcs?list=${list.id}`)).data.items.map((n) => n.name), ["Dock Boss"]);

  // Publish v1: only what others can see goes in; the private NPC is skipped.
  assert.equal((await G.req("POST", `/npc-lists/${list.id}/versions`, { json: {} })).status, 404);
  const v1 = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { label: "1.0", changelog: "First release." } });
  assert.equal(v1.status, 201, JSON.stringify(v1.data));
  assert.equal(v1.data.skipped, 1);
  assert.equal(v1.data.version.label, "1.0");

  // A follower is pinned to v1.
  const followed = await G.req("PUT", `/community/lists/${list.id}/follow`, { json: {} });
  assert.equal(followed.status, 200);
  assert.equal(followed.data.list.version.id, v1.data.version.id);
  assert.deepEqual(followed.data.list.module.sections[1].items.map((i) => i.id), [boss, crate.id], "the version's sections, without the private NPC");

  // The author keeps working: edits the letter, deletes the crate, adds a new handout. The follower still sees v1.
  await A.req("PUT", `/homebrew/${letter.id}`, { json: { kind: "handout", visibility: "public", entry: { name: "Letter", text: "Meet me at dock 12." } } });
  assert.equal((await A.req("DELETE", `/homebrew/${crate.id}`)).status, 200);
  const map = await brew({ name: "Dock map", text: "A map." });
  await A.req("PUT", `/npc-lists/${list.id}/homebrew/${map.id}`);
  const v1Items = async (client, query = `list=${list.id}`) => (await client.req("GET", `/homebrew?${query}`)).data.items;
  let seen = await v1Items(G);
  assert.deepEqual(seen.map((i) => i.name).sort(), ["Crate", "Letter"], "v1 keeps the deleted crate, not the new map");
  assert.equal(seen.find((i) => i.name === "Letter").entry.text, "Meet me at dock 9.");
  const viaLists = await v1Items(G, "scope=lists");
  assert.deepEqual(viaLists.map((i) => i.name).sort(), ["Crate", "Letter"]);
  assert.deepEqual(viaLists[0].lists, [{ id: list.id, name: "Dock Job" }]);
  assert.equal((await v1Items(G, "scope=lists&kind=item")).length, 1, "filters apply to version rows");
  // The owner sees the live list.
  assert.deepEqual((await v1Items(A)).map((i) => i.name).sort(), ["Dock map", "Letter"]);

  // Copy from the version: the crate (deleted live) and the letter as v1 has it.
  const crateCopy = await G.req("POST", `/homebrew/${crate.id}/copy?list=${list.id}`);
  assert.equal(crateCopy.status, 201, JSON.stringify(crateCopy.data));
  assert.equal(crateCopy.data.item.sourceId, crate.id);
  const letterCopy = await G.req("POST", `/homebrew/${letter.id}/copy?list=${list.id}`);
  assert.equal(letterCopy.data.item.entry.text, "Meet me at dock 9.");
  assert.equal((await G.req("POST", `/homebrew/${crate.id}/copy`)).status, 404, "without ?list the deleted crate is gone");
  const bossCopy = await G.req("POST", `/npcs/${boss}/copy?list=${list.id}`);
  assert.equal(bossCopy.status, 201);
  assert.equal(bossCopy.data.record.name, "Dock Boss");

  // Publish v2; others who don't follow see the latest; the follower stays on v1 until they switch.
  const v2 = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { changelog: "New map, fixed letter." } });
  assert.equal(v2.data.version.label, "2", "default label: the number");
  assert.deepEqual((await v1Items(anon)).map((i) => i.name).sort(), ["Dock map", "Letter"]);
  assert.deepEqual((await v1Items(G)).map((i) => i.name).sort(), ["Crate", "Letter"]);
  const versions = await G.req("GET", `/community/lists/${list.id}/versions`);
  assert.deepEqual(versions.data.items.map((v) => v.label), ["2", "1.0"]);
  assert.equal(versions.data.current, v1.data.version.id);
  const changes = await G.req("GET", `/community/lists/${list.id}/changes?from=${v1.data.version.id}`);
  assert.equal(changes.status, 200, JSON.stringify(changes.data));
  assert.deepEqual(changes.data.added.map((i) => i.name), ["Dock map"]);
  assert.deepEqual(changes.data.removed.map((i) => i.name), ["Crate"]);
  assert.deepEqual(changes.data.changed.map((i) => i.name), ["Letter"]);
  assert.equal(changes.data.sectionsChanged, true);
  assert.equal((await G.req("GET", `/community/lists/${list.id}/changes?from=nope`)).status, 404);
  const switched = await G.req("PUT", `/community/lists/${list.id}/follow`, { json: { versionId: v2.data.version.id } });
  assert.equal(switched.data.list.version.label, "2");
  assert.equal((await v1Items(G)).find((i) => i.name === "Letter").entry.text, "Meet me at dock 12.");
  assert.equal((await G.req("PUT", `/community/lists/${list.id}/follow`, { json: { versionId: "other" } })).status, 404);

  // Moderation reaches into versions: a hidden entry drops out of every snapshot.
  const hide = await admin.client.req("POST", "/admin/reports/resolve", { json: { type: "homebrew", id: map.id, action: "hide" } });
  assert.equal(hide.status, 200, JSON.stringify(hide.data));
  assert.deepEqual((await v1Items(G)).map((i) => i.name), ["Letter"]);

  // Media: the cover is kept while the module uses it; a version keeps the handout's picture.
  const coverFile = join(mediaDir, cover.split("/").pop());
  assert.ok(existsSync(coverFile));
  const png2 = join(work, "pic.png");
  php('$i=imagecreatetruecolor(300,300); imagefill($i,0,0,imagecolorallocate($i,200,60,20)); imagepng($i,$argv[1]);', png2);
  const picUrl = (await A.req("POST", "/homebrew/media", { body: readFileSync(png2), contentType: "image/png" })).data.url;
  const poster = await brew({ name: "Poster", image: picUrl });
  await A.req("PUT", `/npc-lists/${list.id}/homebrew/${poster.id}`);
  await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { changelog: "Poster." } });
  await A.req("DELETE", `/homebrew/${poster.id}`);
  assert.ok(existsSync(join(mediaDir, picUrl.split("/").pop())), "a version still shows the poster");

  // Back to a plain list: the module goes, versions stay listed.
  const plain = await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { module: null } });
  assert.equal(plain.data.list.module, null);
  // Deleting the list removes its versions and the cover.
  assert.equal((await A.req("DELETE", `/npc-lists/${list.id}`)).status, 200);
  assert.ok(!existsSync(coverFile), "the cover went with the module");
  assert.equal((await G.req("GET", `/community/lists/${list.id}/versions`)).status, 404);
}

finish(run, "Module API regression test passed");
