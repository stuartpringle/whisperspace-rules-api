#!/usr/bin/env node
// Module API regression test: a list with module details and sections, published versions
// (snapshots), followers staying on a version (automatic updates: test-updates.mjs), what changed between versions, copying from a version,
// moderation reaching into snapshots, and media kept while a version refers to it.
import assert from "node:assert/strict";
import { existsSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish, php, sql, resetRateLimits, work, mediaDir } = startCharacterApi("modules");
// Sections are served as blocks: what's in them, by type.
const members = (section) => section.blocks.filter((b) => b.type === "member").map((b) => b.member);
const textOf = (section, type) => section.blocks.find((b) => b.type === type)?.text;
const cluesOf = (section) => section.blocks.filter((b) => b.type === "clue");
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
    cover, blurb: "A heist at the docks.", tierMin: 3, tierMax: 1, playersMin: 3, playersMax: 5, length: "short",
    sections: [
      { id: "act1", title: "Act 1: The letter", notes: "Hand it over at the bar.", readAloud: "  The bar smells of engine oil.  ", items: [{ type: "homebrew", id: letter.id }, { type: "npc", id: "not-a-member" }] },
      { title: "Act 2: The docks", items: [{ type: "npc", id: boss }, { type: "npc", id: draft }, { type: "homebrew", id: crate.id }] },
    ],
  } });
  assert.equal(set.status, 200, JSON.stringify(set.data));
  const mod = set.data.list.module;
  assert.deepEqual([mod.tierMin, mod.tierMax, mod.playersMin, mod.playersMax], [1, 3, 3, 5], "ranges ordered");
  assert.deepEqual(members(mod.sections[0]), [{ type: "homebrew", id: letter.id }], "non-members dropped");
  assert.equal(mod.length, "short");
  assert.equal(textOf(mod.sections[0], "readAloud"), "The bar smells of engine oil.", "read-aloud text trimmed");
  assert.equal(textOf(mod.sections[0], "text"), "Hand it over at the bar.", "notes become a text block");
  assert.deepEqual(mod.sections[0].blocks.map((b) => b.type), ["readAloud", "text", "member"], "older shape: read-aloud, notes, clues, then members");
  assert.equal(mod.sections[0].items, undefined, "served as blocks only");
  assert.deepEqual(mod.tools, [], "no clues, leads or clocks: no tools");
  assert.equal(textOf(mod.sections[1], "readAloud"), undefined);
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { length: "forever", sections: [] } })).status, 400, "unknown length");

  // Big modules: well past the 64 KB a MySQL TEXT column holds (the column is MEDIUMTEXT), but not past MODULE_JSON_MAX.
  const bigSections = Array.from({ length: 40 }, (_, i) => ({ id: `b${i}`, title: `Part ${i}`, notes: "n".repeat(4000), readAloud: "r".repeat(4000) }));
  const bigList = (await A.req("POST", "/npc-lists", { json: { name: "Big", visibility: "private" } })).data.list;
  const big = await A.req("PUT", `/npc-lists/${bigList.id}/module`, { json: { sections: bigSections } });
  assert.equal(big.status, 200, "a ~320 KB module saves");
  assert.equal((await A.req("GET", `/npc-lists/${bigList.id}`)).data.list.module.sections[39].blocks[0].text.length, 4000, "and comes back whole");
  const huge = Array.from({ length: 50 }, (_, i) => ({ id: `h${i}`, title: `Part ${i}`, notes: "n".repeat(4000), readAloud: "r".repeat(4000), clues: Array.from({ length: 30 }, () => ({ text: "c".repeat(1000) })) }));
  assert.equal((await A.req("PUT", `/npc-lists/${bigList.id}/module`, { json: { sections: huge } })).status, 413, "past 1 MB is refused");

  // Adventure structure: synopsis, hooks (a handout only if it's a member), clocks, clues and leads between sections.
  const story = (await A.req("POST", "/npc-lists", { json: { name: "Story", visibility: "private" } })).data.list;
  assert.equal((await A.req("PUT", `/npc-lists/${story.id}/homebrew/${letter.id}`)).status, 200);
  const storyPut = (json) => A.req("PUT", `/npc-lists/${story.id}/module`, { json });
  const told = await storyPut({
    synopsis: " The client is the thief. ", background: "Years ago…",
    hooks: [{ id: "h1", text: "A job posting.", handoutId: letter.id }, { text: "A friend asks.", handoutId: crate.id }, { text: "  " }],
    clocks: [{ id: "c1", name: "Alarm", size: 40, whenFull: "Security arrives.", everyRounds: 2 }, { name: "" }],
    sections: [
      { id: "s1", title: "Bar", clues: [{ id: "k1", text: "Oil on the letter.", to: "s2" }, { text: "Nowhere.", to: "nope" }, { text: "" }], leads: [{ to: "s2", if: "they take the job" }, { to: "s2", if: "they take the job" }, { to: "s1" }, { to: "gone" }] },
      { id: "s2", title: "Docks" },
    ],
  });
  assert.equal(told.status, 200, JSON.stringify(told.data));
  const sm = told.data.list.module;
  assert.equal(sm.synopsis, "The client is the thief.");
  assert.equal(sm.background, "Years ago…");
  assert.deepEqual(sm.hooks.map((h) => [h.text, h.handoutId ?? null]), [["A job posting.", letter.id], ["A friend asks.", null]], "empty hooks dropped; non-member handouts dropped");
  assert.equal(sm.hooks[0].id, "h1");
  assert.ok(/^[a-f0-9]{12}$/.test(sm.hooks[1].id), "hooks get ids");
  assert.deepEqual(sm.clocks.map((c) => [c.name, c.size, c.whenFull ?? null, c.everyRounds ?? null]), [["Alarm", 12, "Security arrives.", 2], ["Clock 2", 6, null, null]]);
  assert.deepEqual(cluesOf(sm.sections[0]).map((c) => [c.text, c.to ?? null]), [["Oil on the letter.", "s2"], ["Nowhere.", null]], "clues to unknown sections lose their target");
  assert.deepEqual(sm.sections[0].leads, [{ to: "s2", if: "they take the job" }], "duplicate, self and unknown leads dropped");
  assert.deepEqual(cluesOf(sm.sections[1]), []);
  assert.deepEqual(sm.tools, ["paths", "clocks"], "tools worked out from what it uses");
  assert.equal((await storyPut({ hooks: "x", sections: [] })).status, 400, "hooks must be a list");
  assert.equal((await storyPut({ clocks: Array.from({ length: 21 }, () => ({ name: "c" })), sections: [] })).status, 400, "too many clocks");
  assert.equal((await storyPut({ sections: [{ title: "x", blocks: [1] }] })).status, 400, "blocks must be objects");
  assert.equal((await storyPut({ sections: [{ title: "x", blocks: "x" }] })).status, 400, "blocks must be a list");
  assert.equal((await storyPut({ sections: [{ title: "x", blocks: [{ type: "video" }] }] })).status, 400, "unknown block type");
  assert.equal((await storyPut({ sections: [{ title: "x", blocks: Array.from({ length: 301 }, () => ({ type: "text", text: "t" })) }] })).status, 400, "too many blocks");
  assert.equal((await storyPut({ sections: [{ title: "x", blocks: Array.from({ length: 31 }, () => ({ type: "clue", text: "c" })) }] })).status, 400, "too many clues");
  // Lore: named entries, ids of their own, shown only when said so.
  const lored = await storyPut({ sections: [], lore: [{ id: "l1", name: " Vex ", text: "Works for [[Marn]].", shown: true }, { id: "l1", name: "Marn", shown: "yes" }, { name: "  " }, { name: "The Drift", junk: 1 }] });
  assert.equal(lored.status, 200, JSON.stringify(lored.data));
  const lore = lored.data.list.module.lore;
  assert.deepEqual(lore.map((l) => [l.name, l.text ?? null, l.shown]), [["Vex", "Works for [[Marn]].", true], ["Marn", null, false], ["The Drift", null, false]]);
  assert.equal(new Set(lore.map((l) => l.id)).size, 3, "ids are unique");
  assert.equal(lore[2].junk, undefined);
  assert.equal((await storyPut({ sections: [], lore: Array.from({ length: 201 }, (_, i) => ({ name: `L${i}` })) })).status, 400, "too many entries");
  assert.equal((await storyPut({ sections: [] })).data.list.module.lore, undefined, "none: left out");
  await storyPut({
    synopsis: " The client is the thief. ", background: "Years ago…",
    hooks: [{ id: "h1", text: "A job posting.", handoutId: letter.id }],
    sections: [{ id: "s1", title: "Bar" }],
  });
  // The hook's handout leaves the list: the hook stays, without it.
  assert.equal((await A.req("DELETE", `/npc-lists/${story.id}/homebrew/${letter.id}`)).status, 200);
  const pruned = (await A.req("GET", `/npc-lists/${story.id}`)).data.list.module;
  assert.equal(pruned.hooks[0].handoutId, undefined, "hook handout pruned with the member");
  // A module stored in the older shape is served as blocks, with tools worked out.
  sql("UPDATE npc_lists SET module = ? WHERE id = ?", JSON.stringify({ sections: [{ id: "old", title: "Old", notes: "N.", items: [{ type: "homebrew", id: letter.id }], clues: [{ id: "kk", text: "Clue." }] }] }), story.id);
  const old = (await A.req("GET", `/npc-lists/${story.id}`)).data.list.module;
  assert.deepEqual(old.sections[0].blocks.map((b) => b.type), ["text", "clue"], "members that left the list are pruned from the older shape too");
  assert.equal(old.sections[0].blocks[1].id, "kk", "clue ids kept");
  assert.equal(old.sections[0].blocks[0].id, (await A.req("GET", `/npc-lists/${story.id}`)).data.list.module.sections[0].blocks[0].id, "worked-out ids stay the same");
  assert.deepEqual(old.tools, ["paths"]);
  assert.equal((await A.req("PUT", `/npc-lists/${story.id}/homebrew/${letter.id}`)).status, 200);
  resetRateLimits(); // this test makes more requests than a client may in a minute
  // Blocks keep their order; members are checked and kept once a section; ids are unique across the module.
  const blocked = await storyPut({
    tools: ["clocks", "nonsense"],
    sections: [
      { id: "s1", title: "A", blocks: [
        { id: "t1", type: "text", text: " First. " },
        { id: "m1", type: "member", member: { type: "homebrew", id: letter.id } },
        { id: "k1", type: "clue", text: "Look.", to: "s2" },
        { id: "m2", type: "member", member: { type: "homebrew", id: letter.id } },
        { id: "m3", type: "member", member: { type: "npc", id: "nope" } },
        { id: "r1", type: "readAloud", text: "Later." },
        { id: "e", type: "text", text: "  " },
      ] },
      { id: "s2", title: "B", blocks: [{ id: "t1", type: "text", text: "Same id." }] },
    ],
  });
  assert.equal(blocked.status, 200, JSON.stringify(blocked.data));
  const bm = blocked.data.list.module;
  assert.deepEqual(bm.sections[0].blocks.map((b) => [b.id, b.type]), [["t1", "text"], ["m1", "member"], ["k1", "clue"], ["r1", "readAloud"]], "order kept; repeats, non-members and empty text dropped");
  assert.equal(bm.sections[0].blocks[0].text, "First.");
  assert.notEqual(bm.sections[1].blocks[0].id, "t1", "a repeated block id gets a new one");
  assert.deepEqual(bm.tools, ["clocks"], "tools as sent (unknown ones dropped), even with clues in it");
  assert.equal((await A.req("DELETE", `/npc-lists/${story.id}`)).status, 200);
  assert.equal(members(mod.sections[1]).length, 3);
  assert.equal(set.data.list.latestVersion, null);

  // No versions yet: others see the live list (as before).
  assert.deepEqual((await anon.req("GET", `/npcs?list=${list.id}`)).data.items.map((n) => n.name), ["Dock Boss"]);

  // Publish v1: only what others can see goes in; the private NPC is skipped.
  assert.equal((await G.req("POST", `/npc-lists/${list.id}/versions`, { json: {} })).status, 404);
  const v1 = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { label: "1.0", changelog: "First release." } });
  assert.equal(v1.status, 201, JSON.stringify(v1.data));
  assert.equal(v1.data.skipped, 1);
  assert.equal(v1.data.version.label, "1.0");

  // A follower who updates by hand stays on v1.
  assert.equal((await G.req("PATCH", "/account/preferences", { json: { preferences: { autoUpdate: false } } })).status, 200);
  const followed = await G.req("PUT", `/community/lists/${list.id}/follow`, { json: {} });
  assert.equal(followed.status, 200);
  assert.equal(followed.data.list.version.id, v1.data.version.id);
  assert.deepEqual(members(followed.data.list.module.sections[1]).map((i) => i.id), [boss, crate.id], "the version's sections, without the private NPC");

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

  // Unpublished changes (owner only): the live module against v1; the private NPC counts as skipped.
  assert.equal((await G.req("GET", `/npc-lists/${list.id}/changes`)).status, 404, "owner only");
  const pending = (await A.req("GET", `/npc-lists/${list.id}/changes`)).data;
  assert.deepEqual(pending.added.map((i) => i.name), ["Dock map"]);
  assert.deepEqual(pending.removed.map((i) => i.name), ["Crate"]);
  assert.deepEqual(pending.changed.map((i) => i.name), ["Letter"]);
  assert.equal(pending.skipped, 1);
  assert.equal(pending.any, true);
  assert.equal(pending.since.label, "1.0");

  // Reading an NPC through the list: the follower gets v1's copy; the author edits it live.
  await A.req("PUT", `/npcs/${boss}`, { json: { ...(await A.req("GET", `/npcs/${boss}`)).data.record, name: "Dock Boss (revised)" } });
  assert.equal((await G.req("GET", `/npcs/${boss}?list=${list.id}`)).data.record.name, "Dock Boss", "the follower's version");
  assert.equal((await G.req("GET", `/npcs/${boss}`)).data.record.name, "Dock Boss (revised)", "without ?list: live");
  assert.equal((await A.req("GET", `/npcs/${boss}?list=${list.id}`)).data.record.name, "Dock Boss (revised)", "the owner reads live");
  assert.ok((await A.req("GET", `/npcs?scope=mine`)).data.items[0].createdAt, "summaries carry createdAt");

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
  assert.equal(bossCopy.data.meta.sourceNpcId, boss);

  // Publish v2; others who don't follow see the latest; the follower stays on v1 until they switch.
  const v2 = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { changelog: "New map, fixed letter." } });
  assert.equal(v2.data.version.label, "2", "default label: the number");
  const none = (await A.req("GET", `/npc-lists/${list.id}/changes`)).data;
  assert.equal(none.any, false, JSON.stringify(none));
  // Re-saving without changing anything isn't a change.
  await A.req("PUT", `/homebrew/${letter.id}`, { json: { kind: "handout", visibility: "public", entry: { name: "Letter", text: "Meet me at dock 12." } } });
  assert.equal((await A.req("GET", `/npc-lists/${list.id}/changes`)).data.any, false, "a re-save isn't a change");
  assert.deepEqual((await v1Items(anon)).map((i) => i.name).sort(), ["Dock map", "Letter"]);
  assert.deepEqual((await v1Items(G)).map((i) => i.name).sort(), ["Crate", "Letter"]);
  const versions = await G.req("GET", `/community/lists/${list.id}/versions`);
  assert.deepEqual(versions.data.items.map((v) => v.label), ["2", "1.0"]);
  assert.equal(versions.data.current, v1.data.version.id);
  const changes = await G.req("GET", `/community/lists/${list.id}/changes?from=${v1.data.version.id}`);
  assert.equal(changes.status, 200, JSON.stringify(changes.data));
  assert.deepEqual(changes.data.added.map((i) => i.name), ["Dock map"]);
  assert.deepEqual(changes.data.removed.map((i) => i.name), ["Crate"]);
  assert.deepEqual(changes.data.changed.map((i) => i.name), ["Dock Boss (revised)", "Letter"]);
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
  const v3 = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { changelog: "Poster." } });
  await A.req("DELETE", `/homebrew/${poster.id}`);
  assert.ok(existsSync(join(mediaDir, picUrl.split("/").pop())), "a version still shows the poster");

  // Versions: relabel, and withdraw (followers move to the latest; the only one stays).
  const vpath = (v) => `/npc-lists/${list.id}/versions/${v.data.version.id}`;
  const relabel = await A.req("PATCH", vpath(v2), { json: { label: "2.0", changelog: "New map." } });
  assert.deepEqual(relabel.data.items.map((v) => v.label), ["3", "2.0", "1.0"]);
  assert.equal(relabel.data.items[1].changelog, "New map.");
  assert.equal((await A.req("PATCH", vpath(v2), { json: { label: " " } })).status, 400, "a label can't be blank");
  assert.notEqual((await G.req("PATCH", vpath(v2), { json: { label: "mine" } })).status, 200, "only the owner");
  assert.notEqual((await G.req("DELETE", vpath(v2))).status, 200, "only the owner");
  assert.equal((await A.req("DELETE", vpath(v2))).status, 200);
  assert.equal((await G.req("GET", `/community/lists/${list.id}/versions`)).data.current, v3.data.version.id, "G (on 2.0) moved to the latest");
  assert.equal((await A.req("DELETE", vpath(v3))).status, 200);
  assert.equal((await G.req("GET", `/community/lists/${list.id}/versions`)).data.current, v1.data.version.id, "then to 1.0, the latest left");
  assert.ok(!existsSync(join(mediaDir, picUrl.split("/").pop())), "the poster went with the only version showing it");
  const last = await A.req("DELETE", vpath(v1));
  assert.deepEqual([last.status, last.data.error], [409, "last_version"]);

  // Browsing: type=module finds it, type=list doesn't.
  const ids = async (type) => (await anon.req("GET", `/community/lists?type=${type}`)).data.items.map((l) => l.id);
  assert.ok((await ids("module")).includes(list.id), "found among modules");
  assert.ok(!(await ids("list")).includes(list.id), "not among plain lists");
  assert.equal((await anon.req("GET", "/community/lists?type=other")).status, 400);
  // Browsing shows each module's card (the latest version's details, without sections) and finds by length;
  // the author's unpublished edits don't show until they publish.
  const browse = async (query) => (await anon.req("GET", `/community/lists?${query}`)).data.items;
  const found = (await browse("type=module")).find((l) => l.id === list.id);
  assert.deepEqual(found.card, { cover, blurb: "A heist at the docks.", tierMin: 1, tierMax: 3, playersMin: 3, playersMax: 5, length: "short" });
  assert.equal(found.module, undefined, "no sections when browsing");
  const live = (await A.req("GET", `/npc-lists/${list.id}`)).data.list.module;
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { ...live, length: "campaign", blurb: "Unpublished." } })).status, 200);
  assert.ok((await browse("length=short")).some((l) => l.id === list.id), "still the published length");
  assert.ok(!(await browse("length=campaign")).some((l) => l.id === list.id));
  assert.equal((await anon.req("GET", "/community/lists?length=forever")).status, 400);
  const vCard = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { label: "card" } });
  assert.equal(vCard.status, 201, JSON.stringify(vCard.data));
  const published = (await browse("type=module&length=campaign")).find((l) => l.id === list.id);
  assert.equal(published?.card.blurb, "Unpublished.", "publishing updates the card");
  assert.equal((await A.req("DELETE", vpath(vCard))).status, 200);
  assert.ok((await browse("length=short")).some((l) => l.id === list.id), "withdrawing goes back to the previous card");

  // Back to a plain list: the module goes, versions stay listed, and the follower sees the live list.
  const plain = await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { module: null } });
  assert.equal(plain.data.list.module, null);
  assert.ok((await ids("list")).includes(list.id), "a plain list again");
  assert.deepEqual((await v1Items(G)).map((i) => i.name).sort(), ["Letter"], "live members (the poster was deleted, the map hidden)");
  assert.equal((await G.req("GET", `/npcs/${boss}?list=${list.id}`)).data.record.name, "Dock Boss (revised)");
  assert.equal((await G.req("GET", `/community/lists/${list.id}`)).data.list.version, null);

  // Encounters: a private NPC's notes stay with the encounter's owner.
  const secretRecord = (await A.req("GET", `/npcs/${draft}`)).data.record;
  await A.req("PUT", `/npcs/${draft}`, { json: { ...secretRecord, notes: "Secretly the mayor." } });
  const bossRecord = (await A.req("GET", `/npcs/${boss}`)).data.record;
  await A.req("PUT", `/npcs/${boss}`, { json: { ...bossRecord, notes: "Loud." } });
  const withNotes = async (id) => (await A.req("GET", `/npcs/${id}`)).data.record;
  const enc = await brew({ name: "Ambush", groups: [{ npc: { id: draft, record: await withNotes(draft) }, count: 1 }, { npc: { id: boss, record: await withNotes(boss) }, count: 2 }] }, "public", "encounter");
  const notesOf = (item) => item.entry.groups.map((g) => g.npc.record.notes ?? null);
  assert.deepEqual(notesOf(enc), ["Secretly the mayor.", "Loud."], "the owner sees every note");
  assert.deepEqual(notesOf((await G.req("GET", `/homebrew/${enc.id}`)).data.item), [null, "Loud."], "others: not the private NPC's notes");
  assert.deepEqual(notesOf((await anon.req("GET", `/homebrew?scope=public&kind=encounter`)).data.items.find((i) => i.id === enc.id)), [null, "Loud."]);
  assert.deepEqual(notesOf((await G.req("POST", `/homebrew/${enc.id}/copy`)).data.item), [null, "Loud."], "nor in a copy");
  // Deleting the list removes its versions and the cover.
  assert.equal((await A.req("DELETE", `/npc-lists/${list.id}`)).status, 200);
  assert.ok(!existsSync(coverFile), "the cover went with the module");
  assert.equal((await G.req("GET", `/community/lists/${list.id}/versions`)).status, 404);
}

finish(run, "Module API regression test passed");
