#!/usr/bin/env node
// Homebrew gear API regression test: per-kind validation (catalog shape, unknown fields refused),
// private by default, sharing needs a display name, community browsing with authors (never emails),
// only owners edit, copies are private, official is admin-only.
import { existsSync, readFileSync } from "node:fs";
import { join } from "node:path";
import assert from "node:assert/strict";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish, php, work, mediaDir } = startCharacterApi("homebrew");

const blaster = {
  kind: "weapon",
  entry: { name: "  Ion Blaster ", skillId: "weapons_medium", useDC: 8, damage: 4, range: "Med", ammo: 6, bulk: 2, cost: 2400, damageType: "Energy", keywords: ["Stun (1)", " ", "Two-Handed"], req: "" },
  description: "Riot police sidearm.",
};

async function run() {
  const anon = new Client();
  const gm = await signup("gm@example.com");
  const fan = await signup("fan@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);

  // Validation: kind, entry shape, field types and bounds; text is trimmed, blanks dropped.
  const bad = [
    { kind: "starship", entry: { name: "X" } },
    { kind: "weapon", entry: ["Pistol"] },
    { kind: "weapon", entry: { name: "  " } },
    { kind: "weapon", entry: { name: "Gun", damage: "lots" } },
    { kind: "weapon", entry: { name: "Gun", damage: -1 } },
    { kind: "weapon", entry: { name: "Gun", protection: 3 } },
    { kind: "armour", entry: { name: "Plate", keywords: "Flimsy" } },
    { kind: "item", entry: { name: "x".repeat(81) } },
    { kind: "item", entry: { name: "Kit" }, description: 7 },
  ];
  for (const body of bad) {
    const res = await gm.client.req("POST", "/homebrew", { json: body });
    assert.equal(res.status, 400, `rejects ${JSON.stringify(body).slice(0, 80)}`);
    assert.equal(res.data.error, "validation_failed");
  }
  assert.equal((await anon.req("POST", "/homebrew", { json: blaster })).status, 403, "guests: no session, no CSRF token");

  const made = await gm.client.req("POST", "/homebrew", { json: blaster });
  assert.equal(made.status, 201, JSON.stringify(made.data));
  const item = made.data.item;
  assert.deepEqual([item.kind, item.name, item.visibility, item.owned, item.editable, item.author], ["weapon", "Ion Blaster", "private", true, true, null]);
  assert.deepEqual(item.entry.keywords, ["Stun (1)", "Two-Handed"]);
  assert.equal(item.entry.req, undefined, "blank text dropped");
  assert.equal(item.description, "Riot police sidearm.");

  // Private: others and guests can't see it, list it or change it.
  assert.equal((await fan.client.req("GET", `/homebrew/${item.id}`)).status, 404);
  assert.equal((await anon.req("GET", `/homebrew/${item.id}`)).status, 404);
  assert.equal((await fan.client.req("PUT", `/homebrew/${item.id}`, { json: blaster })).status, 404);
  assert.equal((await anon.req("GET", "/homebrew?scope=public")).data.items.length, 0);
  assert.equal((await anon.req("GET", "/homebrew?scope=mine")).status, 401);
  assert.deepEqual((await gm.client.req("GET", "/homebrew?scope=mine")).data.items.map((i) => i.name), ["Ion Blaster"]);

  // Sharing needs a display name; then it's browsable with the author's name, never an email.
  const share = (who, id, body = blaster) => who.client.req("PUT", `/homebrew/${id}`, { json: { ...body, visibility: "public" } });
  assert.equal((await share(gm, item.id)).data.error, "display_name_required");
  await gm.client.req("PUT", "/account/display-name", { json: { displayName: "Sela Vance" } });
  const shared = await share(gm, item.id);
  assert.equal(shared.status, 200, JSON.stringify(shared.data));
  assert.deepEqual([shared.data.item.visibility, shared.data.item.author], ["public", "Sela Vance"]);
  assert.ok(shared.data.item.publishedAt);
  await gm.client.req("POST", "/homebrew?visibility=public", { json: { kind: "armour", entry: { name: "Riot Shield Vest", protection: 2, durability: 6, keywords: ["Resist (Blade 1, Ballistic 1)"] } } });
  await gm.client.req("POST", "/homebrew", { json: { kind: "rig", entry: { name: "Hidden Deck", systemTierAccess: 2 } } });

  const community = await anon.req("GET", "/homebrew?scope=public");
  assert.deepEqual(community.data.items.map((i) => [i.name, i.author, i.owned]), [["Ion Blaster", "Sela Vance", false], ["Riot Shield Vest", "Sela Vance", false]]);
  assert.ok(!JSON.stringify(community.data).includes("@example.com"), "no emails anywhere");
  assert.deepEqual((await anon.req("GET", "/homebrew?scope=public&kind=armour")).data.items.map((i) => i.name), ["Riot Shield Vest"]);
  assert.deepEqual((await anon.req("GET", "/homebrew?scope=public&q=ion%20bl")).data.items.map((i) => i.name), ["Ion Blaster"]);
  assert.equal((await anon.req("GET", "/homebrew?scope=public&q=100%25")).data.items.length, 0, "LIKE wildcards are literal");
  assert.equal((await anon.req("GET", "/homebrew?kind=starship")).status, 400);
  assert.equal((await anon.req("GET", `/homebrew/${item.id}`)).data.item.entry.damage, 4);

  // Only the owner edits; anyone signed in can copy a public entry (a private copy of their own).
  assert.equal((await fan.client.req("PUT", `/homebrew/${item.id}`, { json: blaster })).status, 403);
  assert.equal((await fan.client.req("DELETE", `/homebrew/${item.id}`)).status, 403);
  assert.equal((await anon.req("POST", `/homebrew/${item.id}/copy`)).status, 403);
  const copy = await fan.client.req("POST", `/homebrew/${item.id}/copy`);
  assert.equal(copy.status, 201, JSON.stringify(copy.data));
  assert.deepEqual([copy.data.item.visibility, copy.data.item.owned, copy.data.item.sourceId, copy.data.item.entry.damage], ["private", true, item.id, 4]);
  const tuned = await fan.client.req("PUT", `/homebrew/${copy.data.item.id}`, { json: { ...blaster, entry: { ...blaster.entry, damage: 5 } } });
  assert.equal(tuned.data.item.entry.damage, 5);
  assert.equal((await anon.req("GET", `/homebrew/${item.id}`)).data.item.entry.damage, 4, "the original is untouched");

  // Official gear is admin-only.
  assert.equal((await gm.client.req("POST", "/homebrew?visibility=official", { json: blaster })).status, 403);
  const official = await admin.client.req("POST", "/homebrew?visibility=official", { json: { kind: "software", entry: { name: "Ghostkey", tier: 2, notes: "Opens doors." } } });
  assert.equal(official.status, 201, JSON.stringify(official.data));
  assert.deepEqual((await anon.req("GET", "/homebrew")).data.items.map((i) => i.name), ["Ghostkey"], "default scope: official only for guests");
  assert.deepEqual((await gm.client.req("GET", "/homebrew")).data.items.map((i) => i.name), ["Ghostkey", "Hidden Deck", "Ion Blaster", "Riot Shield Vest"], "default: official + mine");
  assert.equal((await gm.client.req("PUT", `/homebrew/${official.data.item.id}`, { json: { kind: "software", entry: { name: "Mine now" } } })).status, 403);

  // Feats: the rules' feat table shape plus gameplay effects.
  const feat = await gm.client.req("POST", "/homebrew?visibility=public", { json: { kind: "feat", entry: { name: "Dock Rat", category: "Skill", requirement: "REF 2", description: "Advantage on Ceres docks.", gameplayEffects: ["athletics+1"] } } });
  assert.equal(feat.status, 201, JSON.stringify(feat.data));
  assert.deepEqual(feat.data.item.entry, { name: "Dock Rat", category: "Skill", requirement: "REF 2", description: "Advantage on Ceres docks.", gameplayEffects: ["athletics+1"] });
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "feat", entry: { name: "Bad", damage: 3 } } })).status, 400);
  assert.deepEqual((await anon.req("GET", "/homebrew?scope=public&kind=feat")).data.items.map((i) => i.name), ["Dock Rat"]);

  // Nanomantic effects (field required, one of the three) and empathic abilities (path required, lowercased).
  const nano = await gm.client.req("POST", "/homebrew", { json: { kind: "nanomancy", entry: { name: "Ember Lattice", field: "burner", dc: "9-nd", range: "Near", stressBase: 1, stressPerAction: 1, actionMin: 1, actionMax: 2, actionLabel: "1 to 2", summary: "Sparks." } } });
  assert.equal(nano.status, 201, JSON.stringify(nano.data));
  assert.equal(nano.data.item.entry.dc, "9-nd");
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "nanomancy", entry: { name: "No field" } } })).status, 400);
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "nanomancy", entry: { name: "Odd", field: "psychic" } } })).status, 400);
  const empathy = await gm.client.req("POST", "/homebrew", { json: { kind: "empathy", entry: { name: "Shadow Step", path: "Shade", dc: "10", range: "Near", actionMin: 1, actionMax: 1, actionLabel: "1", text: "Slip from notice." } } });
  assert.equal(empathy.status, 201, JSON.stringify(empathy.data));
  assert.equal(empathy.data.item.entry.path, "shade");
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "empathy", entry: { name: "Pathless" } } })).status, 400);

  // Pregens: a character snapshot, checked against the character schema; others copy it.
  const now = new Date().toISOString();
  const character = { id: "c-1", name: "Vey Toran", attributes: { phys: 1, ref: 2, soc: 0, ment: 1 }, skills: { firearms: 2 }, nanomancy: { knownEffects: [], customEffects: [{ id: "hb-x", name: "Ember", field: "burner", dc: "9-nd" }] }, createdAt: now, updatedAt: now, version: 1 };
  const pregen = await gm.client.req("POST", "/homebrew?visibility=public", { json: { kind: "pregen", entry: { name: "Vey Toran", role: "Scout", summary: "Fast and quiet.", character } } });
  assert.equal(pregen.status, 201, JSON.stringify(pregen.data));
  assert.equal(pregen.data.item.entry.character.attributes.ref, 2);
  const badCharacter = await gm.client.req("POST", "/homebrew", { json: { kind: "pregen", entry: { name: "Broken", character: { ...character, attributes: { phys: 1 } } } } });
  assert.equal(badCharacter.status, 400);
  assert.match(badCharacter.data.details.join(" "), /entry\.character\.attributes\.ref is required/);
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "pregen", entry: { name: "Nobody" } } })).status, 400);
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "pregen", entry: { name: "Huge", character: { ...character, notes: "x".repeat(300000) } } } })).status, 400);
  // Loot tables: weighted rows of official gear (ref), homebrew (carried whole) or credits.
  const lootTable = { kind: "loottable", entry: { name: "Dock crate", rolls: 2, rows: [
    { type: "item", item: { kind: "weapon", ref: "pistol", name: "Pistol" }, weight: 2, min: 1, max: 1 },
    { type: "item", item: { kind: "gear", gearType: "item", name: "Ion Cell", homebrew: { id: "x1", kind: "item", entry: { name: "Ion Cell", cost: 40 } } }, weight: 1, min: 1, max: 3 },
    { type: "credits", weight: 1, min: 50, max: 200 },
  ] } };
  const table = await gm.client.req("POST", "/homebrew", { json: lootTable });
  assert.equal(table.status, 201, JSON.stringify(table.data));
  assert.equal(table.data.item.entry.rows[1].item.homebrew.entry.cost, 40);
  const badRows = [
    [{ type: "item", item: { kind: "weapon", name: "No ref" }, weight: 1, min: 1, max: 1 }, /needs a ref/],
    [{ type: "credits", weight: 1, min: 5, max: 1 }, /min must not be more than max/],
    [{ type: "dice", weight: 1, min: 1, max: 1 }, /type must be item or credits/],
    [{ type: "item", item: { kind: "gear", gearType: "snacks", ref: "x", name: "x" }, weight: 1, min: 1, max: 1 }, /gearType/],
  ];
  for (const [row, why] of badRows) {
    const r = await gm.client.req("POST", "/homebrew", { json: { kind: "loottable", entry: { name: "Bad", rows: [row] } } });
    assert.equal(r.status, 400, JSON.stringify(row));
    assert.match(r.data.details.join(" "), why);
  }
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "loottable", entry: { name: "Bad", rolls: 21, rows: [] } } })).status, 400);
  // Roll tables: weighted rows of text.
  const rumours = await gm.client.req("POST", "/homebrew", { json: { kind: "rolltable", entry: { name: "Dock rumours", description: "Overheard at the bar.", rows: [{ weight: 3, text: "  The harbourmaster takes bribes.  " }, { weight: 1, text: "A ship came in with no crew." }] } } });
  assert.equal(rumours.status, 201, JSON.stringify(rumours.data));
  assert.equal(rumours.data.item.entry.rows[0].text, "The harbourmaster takes bribes.");
  const badRollRows = [
    [[], /1 to 100 rows/],
    [[{ weight: 0, text: "x" }], /weight must be a whole number from 1 to 1000/],
    [[{ weight: 1.5, text: "x" }], /weight must be a whole number/],
    [[{ weight: 1, text: "  " }], /text must be 1 to 1000 characters/],
    [[{ weight: 1, text: "x".repeat(1001) }], /text must be 1 to 1000 characters/],
  ];
  for (const [rows, why] of badRollRows) {
    const r = await gm.client.req("POST", "/homebrew", { json: { kind: "rolltable", entry: { name: "Bad", rows } } });
    assert.equal(r.status, 400, JSON.stringify(rows));
    assert.match(r.data.details.join(" "), why);
  }
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "rolltable", entry: { name: "No rows" } } })).status, 400);
  // Encounters: NPC groups (record snapshots, checked), an embedded loot table, an ambush preset.
  const guardRecord = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
  const encounter = { kind: "encounter", entry: {
    name: "Dock ambush", description: "Smugglers wait in the crates.",
    groups: [{ npc: { id: guardRecord.id, record: guardRecord }, count: 3, hidden: true }, { npc: { id: "npc-2", record: { ...guardRecord, id: "npc-2", name: "Boss" } }, count: 1 }],
    loot: { name: "Dock crate", rolls: 2, rows: lootTable.entry.rows, sourceId: "hb-table-1" },
    ambush: { ambushers: "npc", severity: 3 },
  } };
  const enc = await gm.client.req("POST", "/homebrew", { json: encounter });
  assert.equal(enc.status, 201, JSON.stringify(enc.data));
  assert.equal(enc.data.item.entry.groups[0].count, 3);
  assert.equal(enc.data.item.entry.groups[0].hidden, true);
  assert.equal(enc.data.item.entry.groups[1].hidden, undefined);
  assert.equal(enc.data.item.entry.loot.rows.length, 3);
  assert.equal(enc.data.item.entry.loot.sourceId, "hb-table-1"); // the table it came from, kept
  assert.deepEqual(enc.data.item.entry.ambush, { ambushers: "npc", severity: 3 });
  const badEncounters = [
    [{ groups: [] }, /1 to 12 groups/],
    [{ groups: [{ npc: { id: "x", record: { ...guardRecord, tier: 9 } }, count: 1 }] }, /npc\.record/],
    [{ groups: [{ npc: { id: "x", record: guardRecord }, count: 17 }] }, /count/],
    [{ groups: encounter.entry.groups, ambush: { ambushers: "gm" } }, /ambush/],
    [{ groups: encounter.entry.groups, loot: { name: "Empty", rolls: 1, rows: [] } }, /loot/],
  ];
  for (const [entry, why] of badEncounters) {
    const r = await gm.client.req("POST", "/homebrew", { json: { kind: "encounter", entry: { name: "Bad", ...entry } } });
    assert.equal(r.status, 400, JSON.stringify(entry).slice(0, 80));
    assert.match(r.data.details.join(" "), why);
  }

  // Handouts: text and/or an uploaded picture (only our own media URLs); unused pictures are deleted.
  const pngPath = join(work, "handout.png");
  php('$i=imagecreatetruecolor(3000,1000); imagefill($i,0,0,imagecolorallocate($i,20,90,200)); imagepng($i,$argv[1]);', pngPath);
  assert.ok([401, 403].includes((await anon.req("POST", "/homebrew/media", { body: readFileSync(pngPath), contentType: "image/png" })).status), "uploads need an account");
  const upload = await gm.client.req("POST", "/homebrew/media", { body: readFileSync(pngPath), contentType: "image/png" });
  assert.equal(upload.status, 201, JSON.stringify(upload.data));
  assert.match(upload.data.url, /\/npc-media\/[a-f0-9]{32}\.webp$/);
  const mediaFile = join(mediaDir, upload.data.url.split("/").pop());
  assert.ok(existsSync(mediaFile));
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Letter", image: "https://evil.example/x.png" } } })).status, 400, "only our media");
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Empty" } } })).status, 400, "text or an image");
  const handout = await gm.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Letter", text: "Meet me at dock 9.\n\n— V", image: upload.data.url } } });
  assert.equal(handout.status, 201, JSON.stringify(handout.data));
  assert.equal(handout.data.item.entry.text, "Meet me at dock 9.\n\n— V");
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Long", text: "x".repeat(8001) } } })).status, 400);
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Font", text: "x", font: "comic" } } })).status, 400, "unknown font");
  const typed = await gm.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Dossier", text: "# Subject\n**Wanted**", font: "typewriter" } } });
  assert.equal(typed.data.item.entry.font, "typewriter");
  const handoutCopy = await gm.client.req("POST", `/homebrew/${handout.data.item.id}/copy`);
  assert.equal(handoutCopy.status, 201);
  // The copy shares the picture: deleting the original keeps the file; deleting the copy too removes it.
  assert.equal((await gm.client.req("DELETE", `/homebrew/${handout.data.item.id}`)).status, 200);
  assert.ok(existsSync(mediaFile), "still used by the copy");
  await gm.client.req("PUT", `/homebrew/${handoutCopy.data.item.id}`, { json: { kind: "handout", entry: { name: "Letter", text: "No picture now." } } });
  assert.ok(!existsSync(mediaFile), "dropped from the last entry that used it");

  const pregenCopy = await fan.client.req("POST", `/homebrew/${pregen.data.item.id}/copy`);
  assert.equal(pregenCopy.status, 201, JSON.stringify(pregenCopy.data));
  assert.equal(pregenCopy.data.item.entry.character.name, "Vey Toran");

  // Going private again hides it; deleting removes it.
  await gm.client.req("PUT", `/homebrew/${item.id}`, { json: { ...blaster, visibility: "private" } });
  assert.equal((await anon.req("GET", `/homebrew/${item.id}`)).status, 404);
  assert.equal((await gm.client.req("DELETE", `/homebrew/${item.id}`)).status, 200);
  assert.equal((await gm.client.req("GET", `/homebrew/${item.id}`)).status, 404);
  assert.equal((await fan.client.req("GET", `/homebrew/${copy.data.item.id}`)).status, 200, "copies outlive their source");
}

finish(run, "Homebrew API regression test passed");
