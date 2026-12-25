#!/usr/bin/env node
// Codes that open a locked module (product-codes.php): single-use batches, one shared code, a shop's key. Throwaway database.
import assert from "node:assert/strict";
import { randomBytes } from "node:crypto";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, base, signup, finish, resetRateLimits, makeAdmin, sql } = startCharacterApi("module-codes", {
  WS_SECRETS_KEY: randomBytes(32).toString("base64"),
  // On MySQL (test-on-mysql.sh, as live), requests really at once, as on a launch day. SQLite has one writer at a time.
  ...(process.env.WS_TEST_DB_DRIVER === "mysql" ? { PHP_CLI_SERVER_WORKERS: "6" } : {}),
});

async function run() {
  const people = {};
  for (const name of ["Ada", "Bodie", "Cass", "Dee", "Eve", "Fay"]) {
    people[name] = await signup(`${name.toLowerCase()}@example.com`);
    assert.equal((await people[name].client.req("PUT", "/account/display-name", { json: { displayName: name } })).status, 200);
  }
  makeAdmin(people.Ada.id);
  const [A, B, C, D, E, F, guest] = [...Object.values(people).map((p) => p.client), new Client()];
  const ok = (r, status = 200) => (assert.equal(r.status, status, JSON.stringify(r.data).slice(0, 400)), r.data);
  const refused = (r, status, error) => (assert.deepEqual([r.status, r.data?.error], [status, error], JSON.stringify(r.data).slice(0, 300)), r.data.details?.message ?? "");

  const npc = ok(await A.req("POST", "/npcs?visibility=public", { json: { id: crypto.randomUUID(), version: 1, name: "Barkeep", tier: 1, type: "human", competencies: {}, attacks: [], armour: [], specials: [], createdAt: "2026-12-25T00:00:00Z", updatedAt: "2026-12-25T00:00:00Z" } }), 201).record;
  const makeModule = async (name) => {
    const id = ok(await A.req("POST", "/npc-lists", { json: { name, visibility: "public" } }), 201).list.id;
    ok(await A.req("PUT", `/npc-lists/${id}/npcs/${npc.id}`));
    ok(await A.req("PUT", `/npc-lists/${id}/module`, { json: { blurb: "A quiet station.", synopsis: "SECRET", sections: [{ id: "s1", title: "Docking", blocks: [] }] } }));
    ok(await A.req("POST", `/npc-lists/${id}/versions`, { json: { changelog: "First" } }), 201);
    return id;
  };
  const id = await makeModule("The Long Dark");
  const make = (json, list = id) => A.req("POST", `/npc-lists/${list}/codes`, { json });
  const check = (who, code) => who.req("POST", "/codes/check", { json: { code } });
  const redeem = (who, code) => who.req("POST", "/codes/redeem", { json: { code } });
  const batch = async (batchId) => ok(await A.req("GET", `/npc-lists/${id}/product`)).codes.find((b) => b.id === batchId);
  const opens = async (who) => ok(await who.req("GET", `/community/lists/${id}`)).list.module.synopsis === "SECRET";

  // ---- making them: only for a locked, shared module of your own ----
  refused(await make({ kind: "single", count: 3 }), 409, "not_locked");
  ok(await A.req("PUT", `/npc-lists/${id}/product`, { json: {} }));
  refused(await B.req("POST", `/npc-lists/${id}/codes`, { json: { kind: "single", count: 3 } }), 404, "list_not_found");
  for (const bad of [{}, { kind: "single" }, { kind: "single", count: 0 }, { kind: "single", count: 2001 }, { kind: "single", count: "3" }, { kind: "other", count: 1 }]) refused(await make(bad), 400, "invalid_codes");
  const first = ok(await make({ kind: "single", count: 3, label: "Backers" }));
  const [one, two, three] = first.made.codes;
  assert.equal(new Set(first.made.codes).size, 3);
  for (const c of first.made.codes) assert.match(c, /^([BCDFGHJKLMNPQRSTVWXZ2-9]{4}-){3}[BCDFGHJKLMNPQRSTVWXZ2-9]{4}$/);
  assert.deepEqual(first.codes.map((b) => [b.kind, b.label, b.key, b.total, b.used, b.cancelled, "code" in b]), [["single", "Backers", false, 3, 0, 0, false]]);
  const stored = JSON.stringify(sql("SELECT * FROM product_codes"));
  for (const c of first.made.codes) assert.ok(!stored.includes(c) && !stored.includes(c.replaceAll("-", "")), "never kept as they are");

  // ---- looking one up spends nothing and shows only the outside ----
  assert.deepEqual(ok(await check(guest, one)), { module: { id, name: "The Long Dark", author: "Ada", blurb: "A quiet station.", cover: null }, yours: "new" });
  refused(await check(guest, "BBBB-BBBB-BBBB-BBBB"), 404, "invalid_code");
  for (const bad of ["", null, 7, ["x"]]) refused(await check(guest, bad), 404, "invalid_code");
  refused(await redeem(guest, one), 401, "unauthenticated");
  assert.equal((await fetch(`${base}/codes/redeem`, { method: "POST", headers: { Cookie: [...B.cookies].map(([k, v]) => `${k}=${v}`).join("; ") }, body: JSON.stringify({ code: one }) })).status, 403, "not without the site's own token");
  assert.equal(await opens(B), false);

  // ---- using one: once, however it's typed ----
  assert.equal(ok(await redeem(B, ` ${one.toLowerCase().replaceAll("-", " ")} `)).yours, "have");
  assert.equal(await opens(B), true);
  assert.deepEqual(ok(await B.req("GET", `/community/lists/${id}`)).list.product.have.how, "code");
  assert.ok(ok(await B.req("GET", "/npc-lists")).following.some((l) => l.id === id), "it's in their Modules");
  refused(await redeem(C, one), 409, "code_used");
  refused(await check(guest, one), 409, "code_used");
  assert.equal(ok(await check(B, one)).yours, "have", "whoever used it sees what it opened");
  assert.match(refused(await redeem(B, two), 409, "already_have"), /isn't used up/);
  assert.match(refused(await redeem(A, two), 409, "own_list"), /isn't used up/);
  assert.equal(ok(await check(guest, two)).yours, "new", "still unused");
  assert.equal((await batch(first.made.batchId)).used, 1);

  // Two people at once: one gets it. One person with two codes at once: one is spent.
  const race = await Promise.all([redeem(C, two), redeem(D, two)]);
  assert.deepEqual(race.map((r) => r.status).sort(), [200, 409]);
  const [loser, name] = race[0].status === 200 ? [D, "Cass"] : [C, "Dee"];
  assert.equal(await opens(loser), false);
  const more = ok(await make({ kind: "single", count: 2 })).made;
  assert.deepEqual((await Promise.all(more.codes.map((c) => redeem(loser, c)))).map((r) => r.status).sort(), [200, 409]);
  assert.equal((await batch(more.batchId)).used, 1);

  // A crowd at once, on a module nobody has yet: everyone with a code of their own gets in.
  const busy = await makeModule("Launch day");
  ok(await A.req("PUT", `/npc-lists/${busy}/product`, { json: {} }));
  const crowd = [];
  for (let i = 0; i < 12; i++) {
    if (i % 4 === 0) resetRateLimits();
    crowd.push((await signup(`crowd${i}@example.com`)).client);
  }
  resetRateLimits();
  const tickets = ok(await make({ kind: "single", count: 6 }, busy)).made.codes;
  const poster = ok(await make({ kind: "shared" }, busy)).made.codes[0];
  assert.deepEqual((await Promise.all(crowd.map((c, i) => redeem(c, tickets[i] ?? poster)))).map((r) => r.status), crowd.map(() => 200));
  // One person with several codes at once spends only one of them, whichever order the requests land in.
  for (const c of crowd.slice(0, 8)) {
    ok(await A.req("DELETE", `/npc-lists/${busy}/holders/${ok(await c.req("GET", "/auth/session")).user.id}`));
    const { batchId, codes } = ok(await make({ kind: "single", count: 5 }, busy)).made;
    assert.deepEqual((await Promise.all(codes.map((code) => redeem(c, code)))).map((r) => r.status).sort(), [200, 409, 409, 409, 409]);
    assert.equal(ok(await A.req("GET", `/npc-lists/${busy}/codes/${batchId}`)).codes.filter((x) => x.status === "used").length, 1);
    resetRateLimits();
  }

  // ---- the export, and cancelling what's left ----
  const exported = ok(await A.req("GET", `/npc-lists/${id}/codes/${first.made.batchId}`)).codes;
  assert.deepEqual(exported.map((c) => c.code).sort(), [one, two, three].sort());
  assert.deepEqual(Object.fromEntries(exported.map((c) => [c.code, [c.status, c.usedBy]])), { [one]: ["used", "Bodie"], [two]: ["used", name], [three]: ["unused", null] });
  refused(await A.req("GET", `/npc-lists/${id}/codes/nope`), 404, "batch_not_found");
  const other = await makeModule("Another");
  ok(await A.req("PUT", `/npc-lists/${other}/product`, { json: {} }));
  for (const m of ["GET", "DELETE"]) refused(await A.req(m, `/npc-lists/${other}/codes/${first.made.batchId}`), 404, "batch_not_found");
  const after = ok(await A.req("DELETE", `/npc-lists/${id}/codes/${first.made.batchId}`)).codes.find((b) => b.id === first.made.batchId);
  assert.deepEqual([after.used, after.cancelled], [2, 1]);
  refused(await redeem(E, three), 410, "code_cancelled");
  assert.equal(await opens(B), true, "cancelling takes nothing from those who used theirs");
  resetRateLimits();

  // ---- one shared code: many people, replaced by the next ----
  const shared = ok(await make({ kind: "shared", label: "In the PDF" }));
  const open = shared.made.codes[0];
  assert.equal(shared.codes.find((b) => b.kind === "shared").code, open, "its owner can read it again");
  ok(await redeem(E, open));
  ok(await redeem(F, open));
  assert.equal((await batch(shared.made.batchId)).used, 2);
  // Someone it was taken back from (a refund) can't use the shared code again; a code of their own works.
  ok(await A.req("DELETE", `/npc-lists/${id}/holders/${people.Eve.id}`));
  assert.equal(await opens(E), false);
  refused(await redeem(E, open), 403, "taken_back");
  ok(await redeem(E, ok(await make({ kind: "single", count: 1 })).made.codes[0]));
  assert.equal(await opens(E), true);
  ok(await A.req("DELETE", `/npc-lists/${id}/holders/${people.Eve.id}`));
  assert.ok(ok(await A.req("POST", `/npc-lists/${id}/holders`, { json: { displayName: "Eve" } })).holders.some((h) => h.name === "Eve" && h.how === "gift"), "or its owner lets them in again");
  const next = ok(await make({ kind: "shared" }));
  assert.deepEqual(next.codes.filter((b) => b.kind === "shared").map((b) => [b.id === next.made.batchId, b.code ?? null]).sort(), [[false, null], [true, next.made.codes[0]]].sort());
  refused(await check(guest, open), 410, "code_cancelled");

  // ---- no longer listed: codes given out still work; a hidden or private module spends none ----
  ok(await A.req("PUT", `/npc-lists/${id}/product`, { json: { offered: false } }));
  assert.equal(ok(await check(guest, next.made.codes[0])).yours, "new");
  sql("UPDATE npc_lists SET visibility = 'private' WHERE id = ?", id);
  refused(await check(guest, next.made.codes[0]), 409, "module_unavailable");
  refused(await make({ kind: "single", count: 1 }), 409, "not_shared");
  sql("UPDATE npc_lists SET visibility = 'public' WHERE id = ?", id);

  // ---- a module with codes out there can't be pulled from under them ----
  const waiting = ok(await make({ kind: "single", count: 2 }, other)).made;
  for (const r of [await A.req("DELETE", `/npc-lists/${other}`), await A.req("PUT", `/npc-lists/${other}`, { json: { visibility: "private" } })]) assert.match(refused(r, 409, "module_held"), /2 codes/);
  ok(await A.req("DELETE", `/npc-lists/${other}/codes/${waiting.batchId}`));
  ok(await A.req("DELETE", `/npc-lists/${other}`));
  assert.equal(sql("SELECT COUNT(*) AS n FROM product_codes WHERE list_id = ?", other)[0].n * 1, 0);
  resetRateLimits();

  // ---- a shop's key: makes codes, and nothing else ----
  refused(await B.req("POST", "/integration-tokens", { json: { name: "Shop", use: "codes" } }), 403, "admin_required");
  const keyOf = async (json, who = A) => new Client({ Authorization: `Bearer ${ok(await who.req("POST", "/integration-tokens", { json }), 201).token}` });
  const shop = await keyOf({ name: "BackerKit", use: "codes" });
  const notes = await keyOf({ name: "Notes" });
  assert.deepEqual(ok(await shop.req("GET", "/integrations/me")).scopes, ["codes:write"]);
  for (const path of ["npcs", "lists"]) refused(await shop.req("GET", `/integrations/${path}`), 403, "scope_required");
  refused(await shop.req("POST", "/integrations/npcs/drafts", { json: { name: "x" } }), 403, "scope_required");
  refused(await shop.req("PUT", "/integrations/transcribinator", { json: { readKey: "x" } }), 403, "scope_required");
  refused(await notes.req("GET", "/integrations/modules"), 403, "scope_required");
  refused(await notes.req("POST", `/integrations/modules/${id}/codes`, { json: { reference: "1" } }), 403, "scope_required");
  assert.deepEqual(ok(await shop.req("GET", "/integrations/modules")).items.map((m) => [m.id, m.name]), [[busy, "Launch day"], [id, "The Long Dark"]]);
  const order = (json, list = id) => shop.req("POST", `/integrations/modules/${list}/codes`, { json });
  refused(await order({}), 400, "reference_required");
  refused(await order({ reference: "1", count: 101 }), 400, "invalid_codes");
  const theirs = ok(await B.req("POST", "/npc-lists", { json: { name: "Bodie's", visibility: "public" } }), 201).list.id;
  refused(await order({ reference: "1" }, theirs), 404, "list_not_found");
  // The same order twice at once, and again later: the same codes.
  const twice = await Promise.all([order({ reference: "1001", count: 2 }), order({ reference: "1001", count: 2 })]);
  assert.deepEqual(twice.map((r) => r.status).sort(), [200, 201]);
  assert.deepEqual(twice[0].data, twice[1].data);
  const sold = twice[0].data.codes;
  assert.deepEqual([sold.length, sold[0].reference, sold[0].status, sold[0].url.endsWith(`/redeem#${sold[0].code}`)], [2, "1001", "unused", true]);
  refused(await order({ reference: "1001", count: 3 }), 409, "reference_used");
  const second = ok(await order({ reference: "1002" }), 201).codes;
  assert.ok(!sold.some((c) => c.code === second[0].code));
  const G = (await signup("gil@example.com")).client;
  ok(await redeem(G, sold[0].code));
  assert.deepEqual(ok(await A.req("GET", `/npc-lists/${id}/product`)).holders.filter((h) => !h.name).map((h) => [h.how, h.code, h.reference]), [["code", sold[0].code, "1001"]], "someone with no display name is known by their code and order");
  const cancelled = ok(await shop.req("DELETE", `/integrations/modules/${id}/codes?reference=1001`));
  assert.deepEqual([cancelled.cancelled, cancelled.codes.map((c) => c.status).sort()], [1, ["cancelled", "used"]]);
  assert.doesNotMatch(JSON.stringify(cancelled), /usedBy/, "a shop isn't told who");
  assert.deepEqual(ok(await shop.req("GET", `/integrations/modules/${id}/codes?reference=1002`)).codes.map((c) => c.status), ["unused"]);
  const second2 = await keyOf({ name: "Other shop", use: "codes" });
  assert.deepEqual(ok(await second2.req("GET", `/integrations/modules/${id}/codes?reference=1002`)).codes, [], "a key sees only its own");
  assert.deepEqual(ok(await A.req("GET", `/npc-lists/${id}/product`)).codes.filter((b) => b.key).map((b) => [b.label, b.total, b.used, b.cancelled]), [["BackerKit", 3, 1, 1]]);
  sql("UPDATE users SET is_admin = 0 WHERE id = ?", people.Ada.id);
  refused(await order({ reference: "1003" }), 403, "admin_required");
  makeAdmin(people.Ada.id);

  // ---- a deleted account's code stays spent ----
  ok(await B.req("DELETE", "/auth/account", { json: { password: "Passw0rd!123" } }));
  refused(await redeem(new Client(), one), 401, "unauthenticated");
  refused(await check(guest, one), 409, "code_used");
  assert.equal(sql("SELECT COUNT(*) AS n FROM product_codes WHERE used_by = ?", people.Bodie.id)[0].n * 1, 0);
}

finish(run, "[module-codes] ok");
