#!/usr/bin/env node
// Locked modules (products.php): nothing inside one reaches anyone who doesn't have it, by any way in; those who have
// it keep it. Everything inside the module here says SECRET, so a new way in that forgets to ask shows up. Throwaway database.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { sql, Client, signup, finish, resetRateLimits, makeAdmin } = startCharacterApi("module-lock");
const npc = (name) => ({ id: crypto.randomUUID(), version: 1, name, tier: 1, type: "human", competencies: {}, attacks: [], armour: [], specials: [], createdAt: "2026-12-25T00:00:00Z", updatedAt: "2026-12-25T00:00:00Z" });
const PDF = Buffer.from("%PDF-1.4\nSECRET pdf\n%%EOF");

async function run() {
  const [ada, bodie, cass, dee, mod] = [await signup("ada@example.com"), await signup("bodie@example.com"), await signup("cass@example.com"), await signup("dee@example.com"), await signup("mod@example.com")];
  makeAdmin(ada.id); makeAdmin(mod.id);
  const [A, B, C, D, M, guest] = [ada.client, bodie.client, cass.client, dee.client, mod.client, new Client()];
  for (const [c, displayName] of [[A, "Ada"], [B, "Bodie"], [C, "Cass"], [D, "Dee"], [M, "Mods"]]) assert.equal((await c.req("PUT", "/account/display-name", { json: { displayName } })).status, 200);
  const ok = (r, status = 200) => (assert.equal(r.status, status, JSON.stringify(r.data).slice(0, 400)), r.data);
  const refused = (r, status, error) => (assert.deepEqual([r.status, r.data?.error], [status, error], JSON.stringify(r.data).slice(0, 300)), r.data);

  // ---- a module with everything in it ----
  const id = ok(await A.req("POST", "/npc-lists", { json: { name: "The Long Dark", visibility: "public" } }), 201).list.id;
  const killer = ok(await A.req("POST", "/npcs?visibility=module", { json: npc("SECRET killer") }), 201).record;
  const note = ok(await A.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "SECRET note", text: "SECRET" }, visibility: "module" } }), 201).item;
  const barkeep = ok(await A.req("POST", "/npcs?visibility=public", { json: npc("Barkeep") }), 201).record;
  for (const [type, item] of [["npcs", killer], ["homebrew", note], ["npcs", barkeep]]) ok(await A.req("PUT", `/npc-lists/${id}/${type}/${item.id}`));
  ok(await A.req("PUT", `/npc-lists/${id}/official/${encodeURIComponent("weapon:secret_gun")}`));
  const started = ok(await A.req("POST", `/npc-lists/${id}/files`, { json: { name: "SECRET.pdf", mime: "application/pdf", bytes: PDF.length } }), 201);
  const fileId = started.file.id;
  ok(await A.req("PUT", `/npc-lists/${id}/files/${fileId}?offset=0`, { body: PDF, contentType: "application/octet-stream" }));
  ok(await A.req("POST", `/npc-lists/${id}/files/${fileId}/complete`));
  const inside = {
    blurb: "A quiet station.", tierMin: 1, tierMax: 2, synopsis: "SECRET synopsis", background: "SECRET background",
    hooks: [{ id: "h", text: "SECRET hook", handoutId: note.id }], clocks: [{ id: "c", name: "SECRET clock", size: 6 }], lore: [{ id: "l", name: "SECRET lore", text: "SECRET", shown: true }],
    files: [{ id: fileId, kind: "pdf", title: "SECRET title" }],
    sections: [
      { id: "s1", title: "Docking", blocks: [{ id: "b1", type: "readAloud", text: "The airlock sighs." }, { id: "b2", type: "clue", text: "SECRET clue" }, { id: "b3", type: "member", member: { type: "npc", id: killer.id } }], leads: [{ to: "s2", if: "SECRET lead" }] },
      { id: "s2", title: "The bar", blocks: [{ id: "b4", type: "text", text: "SECRET who did it" }, { id: "b5", type: "file", fileId }, { id: "b6", type: "member", member: { type: "homebrew", id: note.id } }] },
    ],
  };
  const save = (c = A, more = {}) => c.req("PUT", `/npc-lists/${id}/module`, { json: { ...inside, ...more } });
  ok(await save());
  const v1 = ok(await A.req("POST", `/npc-lists/${id}/versions`, { json: { changelog: "SECRET first" } }), 201).version;
  const v2 = ok(await A.req("POST", `/npc-lists/${id}/versions`, { json: { changelog: "SECRET second" } }), 201).version;

  // ---- free until locked; those who have it then keep it ----
  ok(await D.req("PUT", `/community/lists/${id}/follow`, { json: {} }));
  const { campaign } = ok(await C.req("POST", "/campaigns", { json: { name: "Cass's game" } }), 201);
  ok(await C.req("POST", `/campaigns/${campaign.id}/progress`, { json: { listId: id } }));
  refused(await B.req("PUT", `/npc-lists/${id}/product`, { json: {} }), 404, "list_not_found");
  const own = ok(await B.req("POST", "/npc-lists", { json: { name: "Bodie's", visibility: "private" } }), 201).list.id;
  refused(await B.req("PUT", `/npc-lists/${own}/product`, { json: {} }), 403, "admin_required");
  const plain = ok(await A.req("POST", "/npc-lists", { json: { name: "Plain", visibility: "public" } }), 201).list.id;
  refused(await A.req("PUT", `/npc-lists/${plain}/product`, { json: {} }), 400, "not_a_module");
  const locked = ok(await A.req("PUT", `/npc-lists/${id}/product`, { json: { sample: ["s1", "nope"] } }));
  assert.deepEqual([locked.product, locked.holders.map((h) => [h.name, h.how]).sort(), locked.public.map((p) => p.name)], [{ offered: true, sample: ["s1"], price: null }, [["Cass", "had"], ["Dee", "had"]], ["Barkeep"]]);

  // ---- every way in ----
  const ways = [
    `/community/lists`, `/community/lists?type=module&q=long`, `/community/lists/${id}`, `/community/lists/${id}?gm=1`, `/community/lists/${id}/versions`, `/community/lists/${id}/changes?from=${v1.id}&to=${v2.id}&gm=1`,
    `/community/lists/${id}/setting?gm=1`, `/community/lists/${id}/place?gm=1`, `/community/lists/${id}/files/${fileId}/link`, `/community/lists/${id}/files/${fileId}/link?lasting=1`,
    `/npcs?list=${id}&gm=1`, `/npcs/${killer.id}?list=${id}&gm=1`, `/npcs/${killer.id}`, `/npcs?scope=public`, `/npcs?scope=lists`, `/homebrew?list=${id}&gm=1`, `/homebrew?scope=lists&gm=1`, `/homebrew?scope=public`, `/homebrew/${note.id}?list=${id}&gm=1`, `/homebrew/${note.id}`,
    `/npc-lists`, `/npc-lists/${id}`, `/npc-lists/${id}/versions`, `/npc-lists/${id}/changes`, `/npc-lists/${id}/files`, `/npc-lists/${id}/product`, `/module-files/${fileId}`, `/module-files/${fileId}?exp=0&sig=x`, `/campaigns`, `/campaigns/${campaign.id}`,
  ];
  const seen = async (who) => {
    const found = [];
    for (const path of ways) {
      const r = await who.req("GET", path);
      assert.ok(r.status < 500, `${path}: ${r.status}`);
      if (/SECRET|secret_gun/.test(Buffer.isBuffer(r.data) ? r.data.toString() : JSON.stringify(r.data))) found.push(path);
    }
    resetRateLimits();
    return found;
  };
  const doors = async (who) => [
    (await who.req("POST", `/npcs/${killer.id}/copy?list=${id}`)).status, (await who.req("POST", `/npcs/${killer.id}/copy`)).status, (await who.req("POST", `/homebrew/${note.id}/copy?list=${id}`)).status,
    (await who.req("PUT", `/community/lists/${id}/follow`, { json: {} })).status, (await who.req("PUT", `/community/lists/${id}/follow`, { json: { versionId: v1.id } })).status, (await who.req("POST", `/npc-lists/${id}/duplicate`)).status,
  ];
  assert.deepEqual([await seen(guest), await seen(B)], [[], []], "neither a guest nor someone signed in finds anything inside");
  assert.deepEqual(await doors(B), [404, 404, 404, 403, 403, 404], "nor copies, follows or duplicates it");
  // Someone's own campaign or list naming it doesn't open it.
  const { campaign: his } = ok(await B.req("POST", "/campaigns", { json: { name: "Bodie's game" } }), 201);
  await B.req("POST", `/campaigns/${his.id}/progress`, { json: { listId: id } });
  assert.doesNotMatch(JSON.stringify(ok(await B.req("GET", `/campaigns/${his.id}`))), /SECRET/);
  for (const [type, item] of [["npcs", killer], ["homebrew", note]]) assert.equal((await B.req("PUT", `/npc-lists/${own}/${type}/${item.id}`)).status, 404);
  assert.deepEqual(ok(await B.req("POST", `/npc-lists/${own}/npcs`, { json: { add: [killer.id] } })).skipped, [killer.id]);

  // ---- what they do see ----
  const outside = ok(await guest.req("GET", `/community/lists/${id}`)).list;
  assert.deepEqual(outside.module, { blurb: "A quiet station.", tierMin: 1, tierMax: 2, tools: [], sections: [{ id: "s1", title: "Docking", blocks: [{ id: "b1", type: "readAloud", text: "The airlock sighs." }] }, { id: "s2", title: "The bar", blocks: [] }] });
  assert.deepEqual([outside.locked, outside.product, outside.latestVersion.number, outside.latestVersion.changelog, outside.official], [{ counts: { npcs: 2, homebrew: 1, official: 1, maps: 0, pdfs: 1, pictures: 0 }, sample: ["s1"] }, { offered: true }, 2, null, []]);
  const card = ok(await guest.req("GET", "/community/lists?type=module")).items.find((i) => i.id === id);
  assert.deepEqual([card.product, card.card.blurb], [{ offered: true }, "A quiet station."]);

  // ---- those who have it: all of it, at their table too ----
  const dees = ok(await D.req("GET", `/community/lists/${id}`)).list;
  assert.deepEqual([dees.locked, dees.product.have.how, dees.module.synopsis, dees.following], [undefined, "had", "SECRET synopsis", true]);
  ok(await D.req("GET", `/community/lists/${id}/files/${fileId}/link`));
  const player = ok(await C.req("POST", `/campaigns/${campaign.id}/invite`)).code;
  ok(await B.req("POST", "/campaigns/join", { json: { code: player } }));
  assert.match(JSON.stringify(ok(await B.req("GET", `/campaigns/${campaign.id}`)).campaign.moduleLore), /SECRET lore/, "a GM's licence covers their table: players hear what the GM shows");
  assert.deepEqual((await seen(B)).filter((p) => p !== `/campaigns/${campaign.id}`), [], "and nothing else");
  assert.ok((await seen(M)).length > 8, "moderators read everything");

  // ---- letting someone in, and out again ----
  refused(await A.req("POST", `/npc-lists/${id}/holders`, { json: { displayName: "Nobody" } }), 404, "user_not_found");
  refused(await A.req("POST", `/npc-lists/${id}/holders`, { json: { email: "bodie@example.com" } }), 409, "email_unconfirmed");
  sql("UPDATE users SET email_verified_at = '2026-01-01T00:00:00+00:00' WHERE email = ?", "bodie@example.com");
  const gift = ok(await A.req("POST", `/npc-lists/${id}/holders`, { json: { email: "BODIE@example.com" } }));
  assert.ok(gift.holders.some((h) => h.name === "Bodie" && h.how === "gift"));
  assert.doesNotMatch(JSON.stringify(gift), /example\.com/, "addresses aren't shown back");
  assert.ok(ok(await B.req("GET", "/npc-lists")).following.some((l) => l.id === id && l.module.synopsis), "it's in their Modules");
  const copy = ok(await B.req("POST", `/npcs/${killer.id}/copy?list=${id}`), 201).record;
  const copy2 = ok(await B.req("POST", `/npcs/${copy.id}/copy`), 201).record;
  const copy3 = ok(await B.req("POST", `/homebrew/${note.id}/copy`), 201).item;
  for (const c of [copy, copy2]) {
    ok(await B.req("PUT", `/npcs/${c.id}`, { json: { ...c, name: "Mine now" } }));
    for (const v of ["public", "module"]) refused(await B.req("PUT", `/npcs/${c.id}?visibility=${v}`, { json: c }), 403, "licensed_copy");
  }
  refused(await B.req("PUT", `/homebrew/${copy3.id}`, { json: { kind: "handout", entry: copy3.entry, visibility: "public" } }), 403, "licensed_copy");
  const free = ok(await B.req("POST", `/npcs/${barkeep.id}/copy?list=${id}`), 201).record;
  ok(await B.req("PUT", `/npcs/${free.id}?visibility=public`, { json: free }));
  ok(await B.req("DELETE", `/community/lists/${id}/follow`));
  assert.equal(ok(await B.req("GET", `/community/lists/${id}`)).list.product.have.how, "gift", "not following it doesn't lose it");
  ok(await A.req("DELETE", `/npc-lists/${id}/holders/${bodie.id}`));
  assert.deepEqual((await seen(B)).filter((p) => p !== `/campaigns/${campaign.id}`), [], "taken back");

  // ---- what people have stays theirs ----
  for (const r of [await A.req("DELETE", `/npc-lists/${id}`), await A.req("PUT", `/npc-lists/${id}`, { json: { visibility: "private" } }), await A.req("PUT", `/npc-lists/${id}/module`, { json: { module: null } })]) refused(r, 409, "module_held");
  ok(await A.req("PUT", `/npc-lists/${id}/product`, { json: { offered: false } }));
  assert.ok(!ok(await guest.req("GET", "/community/lists")).items.some((i) => i.id === id), "not offered: gone from browsing");
  assert.equal(ok(await D.req("GET", `/community/lists/${id}`)).list.module.synopsis, "SECRET synopsis", "those who have it keep it");
  ok(await save(A, { synopsis: "SECRET new" }));
  ok(await A.req("POST", `/npc-lists/${id}/versions`, { json: { changelog: "SECRET third" } }), 201);
  assert.equal(ok(await D.req("GET", `/community/lists/${id}`)).list.module.synopsis, "SECRET new", "and its updates");

  // ---- open to everyone again ----
  ok(await A.req("DELETE", `/npc-lists/${id}/product`));
  assert.ok((await seen(guest)).length >= 6);
  ok(await B.req("PUT", `/npcs/${copy.id}?visibility=public`, { json: copy }));
}

finish(run, "[module-lock] ok");
