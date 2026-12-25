#!/usr/bin/env node
// Campaigns phase 2 regression test: co-GMs (what they may and may not do, their characters as
// pregens, handing a campaign on), the party's stash/credits/ship (any member; merged changes;
// history; too few credits refused; taking items out for a VTT loot pile), downtime (players for
// their own seat while open, the GM answers; players see only their own), journal entries (private
// or shared; who may edit and delete), merchants and lore (shown ones to players), and cleanup on
// campaign and account deletion.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, sql, resetRateLimits } = startCharacterApi("campaigns-phase2");
const now = new Date().toISOString();
const character = (name) => ({ id: `c-${Math.random().toString(36).slice(2)}`, name, attributes: { phys: 1, ref: 1, soc: 1, ment: 1 }, skills: {}, createdAt: now, updatedAt: now, version: 1 });

async function run() {
  const named = async (email, name) => {
    const u = await signup(email);
    await u.client.req("PUT", "/account/display-name", { json: { displayName: name } });
    return u;
  };
  const owner = await named("owner@example.com", "Ada");
  const co = await named("co@example.com", "Cyrus");
  const p1 = await named("p1@example.com", "Bodie");
  const p2 = await named("p2@example.com", "Dee");
  const [O, C, A, B] = [owner.client, co.client, p1.client, p2.client];

  const c = (await O.req("POST", "/campaigns", { json: { name: "Neon Tide" } })).data.campaign;
  assert.deepEqual([c.isOwner, c.gms], [true, [{ userId: owner.id, name: "Ada", owner: true }]]);
  const code = (await O.req("POST", `/campaigns/${c.id}/invite`)).data.code;
  for (const X of [C, A, B]) assert.equal((await X.req("POST", "/campaigns/join", { json: { code } })).status, 200);
  const get = async (X) => (await X.req("GET", `/campaigns/${c.id}`)).data.campaign;

  // ---- co-GMs
  assert.equal((await A.req("PUT", `/campaigns/${c.id}/members/${co.id}`, { json: { role: "gm" } })).status, 403, "players can't make GMs");
  const promoted = await O.req("PUT", `/campaigns/${c.id}/members/${co.id}`, { json: { role: "gm" } });
  assert.equal(promoted.status, 200, JSON.stringify(promoted.data));
  assert.deepEqual(promoted.data.campaign.gms.map((g) => [g.name, g.owner]), [["Ada", true], ["Cyrus", false]]);
  assert.equal(promoted.data.campaign.seats.find((s) => s.name === "Cyrus").userId, null, "a co-GM's seat opens up");
  const asCo = await get(C);
  assert.deepEqual([asCo.role, asCo.isOwner, typeof asCo.inviteCode], ["gm", false, "string"], "co-GMs get the GM's view");
  assert.equal((await C.req("GET", "/campaigns")).data.items[0].role, "gm", "listed as a GM's campaign");
  assert.equal((await C.req("PUT", `/campaigns/${c.id}`, { json: { state: { ...asCo.state, notes: "From Cyrus" }, revision: asCo.revision } })).status, 200, "co-GMs save the campaign");
  assert.equal((await C.req("POST", `/campaigns/${c.id}/progress`, { json: { listId: "list-1", found: { add: ["c1"] } } })).status, 200, "and record progress");
  assert.equal((await C.req("DELETE", `/campaigns/${c.id}`)).status, 403, "only the owner deletes");
  assert.equal((await C.req("PUT", `/campaigns/${c.id}/members/${p1.id}`, { json: { role: "gm" } })).status, 403, "only the owner picks GMs");
  assert.equal((await C.req("POST", `/campaigns/${c.id}/transfer`, { json: { userId: co.id } })).status, 403);
  assert.equal((await A.req("DELETE", `/campaigns/${c.id}/members/${co.id}`)).status, 403, "players can't remove GMs");

  // A co-GM's character counts as the GM's: a pregen players may take.
  const pre = (await C.req("POST", "/characters", { json: character("Cyrus's pregen") })).data.id;
  const withPregen = await get(C);
  const saved = await C.req("PUT", `/campaigns/${c.id}`, { json: { state: { ...withPregen.state, pregens: [pre] }, revision: withPregen.revision } });
  assert.deepEqual(saved.data.campaign.pregens.map((p) => p.name), ["Cyrus's pregen"]);
  const took = await A.req("PUT", `/campaigns/${c.id}/character`, { json: { pregenId: pre } });
  assert.equal(took.status, 200, JSON.stringify(took.data));
  assert.notEqual(took.data.campaign.seats.find((s) => s.id === took.data.campaign.mySeatId).character.id, pre, "copied to the player");
  // A co-GM may hold a character for a seat.
  const cySeat = saved.data.campaign.seats.find((s) => s.name === "Cyrus");
  const held = await C.req("PUT", `/campaigns/${c.id}/seats/${cySeat.id}`, { json: { characterId: pre } });
  assert.equal(held.status, 200, JSON.stringify(held.data));
  assert.equal(held.data.campaign.seats.find((s) => s.id === cySeat.id).character.gmHeld, true);

  // Handing it on: only to a co-GM; the old owner stays on as a co-GM.
  assert.equal((await O.req("POST", `/campaigns/${c.id}/transfer`, { json: { userId: p2.id } })).status, 409, "not a co-GM");
  const handed = await O.req("POST", `/campaigns/${c.id}/transfer`, { json: { userId: co.id } });
  assert.equal(handed.status, 200, JSON.stringify(handed.data));
  assert.deepEqual([handed.data.campaign.isOwner, handed.data.campaign.gm.userId, handed.data.campaign.gms.map((g) => [g.name, g.owner])], [false, co.id, [["Cyrus", true], ["Ada", false]]]);
  assert.equal((await get(C)).isOwner, true);
  assert.equal((await O.req("DELETE", `/campaigns/${c.id}/members/${co.id}`)).status, 403, "a co-GM can't remove the owner");
  assert.equal((await C.req("DELETE", `/campaigns/${c.id}/members/${co.id}`)).status, 409, "the owner can't just leave");
  // Back again, and a GM made a player again gets a new seat.
  assert.equal((await C.req("POST", `/campaigns/${c.id}/transfer`, { json: { userId: owner.id } })).status, 200);
  const demoted = await O.req("PUT", `/campaigns/${c.id}/members/${co.id}`, { json: { role: "player" } });
  assert.equal(demoted.status, 200);
  assert.equal(demoted.data.campaign.gms.length, 1);
  assert.equal(demoted.data.campaign.seats.filter((s) => s.userId === co.id).length, 1, "a new seat");
  assert.equal((await get(C)).role, "player");
  assert.equal((await O.req("PUT", `/campaigns/${c.id}/members/${co.id}`, { json: { role: "gm" } })).status, 200);
  for (let i = 0; i < 4; i++) {
    const extra = await named(`gm${i}@example.com`, `Gina${i}`);
    await extra.client.req("POST", "/campaigns/join", { json: { code } });
    assert.equal((await O.req("PUT", `/campaigns/${c.id}/members/${extra.id}`, { json: { role: "gm" } })).status, 200);
  }
  const sixth = await named("gm9@example.com", "Gina9");
  await sixth.client.req("POST", "/campaigns/join", { json: { code } });
  assert.equal((await O.req("PUT", `/campaigns/${c.id}/members/${sixth.id}`, { json: { role: "gm" } })).status, 409, "5 co-GMs");
  assert.equal((await O.req("DELETE", `/campaigns/${c.id}/members/${sixth.id}`)).status, 200);

  // ---- the party
  const party = (X, change) => X.req("POST", `/campaigns/${c.id}/party`, { json: change });
  const added = await party(A, { op: "add", items: [{ kind: "gear", ref: "Basic Medkit", gearType: "item", name: "Basic Medkit", quantity: 2 }, { kind: "weapon", ref: "pistol", name: "Pistol", ammo: 3, hidden: true }, { kind: "nope", name: "x" }], credits: 120, from: "the crate" });
  assert.equal(added.status, 200, JSON.stringify(added.data));
  assert.deepEqual(added.data.party.items.map((i) => [i.name, i.quantity ?? 1, i.ammo ?? null, "hidden" in i]), [["Basic Medkit", 2, null, false], ["Pistol", 1, 3, false]], "loot items, without loot-pile-only fields");
  assert.equal(added.data.party.credits, 120);
  assert.deepEqual(added.data.party.history.map((h) => [h.by, h.text]), [["Bodie", "put in Basic Medkit ×2, Pistol, 120 cr from the crate"]]);
  assert.equal((await party(B, { op: "credits", add: -200 })).status, 409, "not enough credits");
  assert.equal((await party(B, { op: "credits", add: -20 })).data.party.credits, 100);
  const [medkit, pistol] = added.data.party.items;
  assert.deepEqual((await party(O, { op: "quantity", itemId: medkit.id, quantity: 1 })).data.party.items.map((i) => i.quantity ?? 1), [1, 1]);
  // One made-up id in about 110 is all digits.
  sql("UPDATE campaigns SET state = REPLACE(state, ?, '1234567890') WHERE id = ?", pistol.id, c.id);
  pistol.id = "1234567890";
  const taken = await party(O, { op: "take", itemIds: [pistol.id], credits: 50, to: "a loot pile" });
  assert.deepEqual([taken.data.taken.map((i) => i.name), taken.data.party.credits, taken.data.party.items.length], [["Pistol"], 50, 1]);
  assert.equal((await party(O, { op: "take", itemIds: [pistol.id] })).status, 404, "already gone");
  assert.equal((await party(A, { op: "ship", ship: { name: "Gull", notes: "Leaks." } })).data.party.ship.name, "Gull");
  assert.equal((await party(A, { op: "ship", ship: { name: "" } })).status, 400);
  assert.equal((await party(A, { op: "warp" })).status, 400);
  const asPlayer = await get(B);
  assert.deepEqual([asPlayer.state.party.credits, asPlayer.state.party.ship.name, asPlayer.state.party.history.at(-1).text], [50, "Gull", "named the ship Gull"], "players see the party");
  // Whole-state saves leave the party alone.
  const gmView = await get(O);
  await O.req("PUT", `/campaigns/${c.id}`, { json: { state: { ...gmView.state, party: { credits: 999999, items: [] } }, revision: gmView.revision } });
  assert.equal((await get(O)).state.party.credits, 50);

  // ---- downtime
  const dt = (X, method, path, json) => X.req(method, `/campaigns/${c.id}/downtime${path}`, json ? { json } : {});
  assert.equal((await dt(A, "POST", "/actions", { text: "Fence the goods" })).status, 409, "closed");
  assert.equal((await dt(A, "PUT", "", { open: true })).status, 403);
  assert.equal((await dt(O, "PUT", "", { open: true, note: "Two weeks on Kepler Station" })).status, 200);
  const mine = await dt(A, "POST", "/actions", { text: "Fence the goods" });
  assert.equal(mine.status, 201, JSON.stringify(mine.data));
  await dt(B, "POST", "/actions", { text: "Visit my sister" });
  const aView = await get(A);
  assert.deepEqual([aView.state.downtime.note, aView.state.downtime.actions.map((a) => a.text)], ["Two weeks on Kepler Station", ["Fence the goods"]], "players see their own");
  const aAction = aView.state.downtime.actions[0];
  assert.equal((await dt(B, "PUT", `/actions/${aAction.id}`, { text: "mine now" })).status, 404, "not theirs");
  assert.equal((await dt(A, "PUT", `/actions/${aAction.id}`, { text: "Fence the goods at Maro's", done: true })).status, 200);
  assert.equal((await get(A)).state.downtime.actions[0].done, false, "players can't answer");
  assert.equal((await dt(O, "PUT", `/actions/${aAction.id}`, { result: "Maro pays 300 cr.", done: true })).status, 200);
  assert.equal((await dt(A, "DELETE", `/actions/${aAction.id}`)).status, 409, "answered: the player can't take it back");
  assert.deepEqual((await get(A)).state.downtime.actions.map((a) => [a.text, a.result, a.done]), [["Fence the goods at Maro's", "Maro pays 300 cr.", true]]);
  const cassSeat = (await get(O)).seats.find((s) => s.userId === null);
  assert.equal((await dt(O, "POST", "/actions", { text: "Rests", seatId: cassSeat.id })).status, 201, "the GM writes for any seat");
  assert.equal((await get(O)).state.downtime.actions.length, 3);
  // Table mode: everyone's actions, answers still private unless shown to everyone.
  const bAction = (await get(B)).state.downtime.actions[0];
  await dt(O, "PUT", `/actions/${bAction.id}`, { result: "She's moved away.", done: true });
  assert.deepEqual((await get(A)).state.downtime.actions.map((a) => a.text), ["Fence the goods at Maro's"], "private mode: only their own");
  assert.equal((await dt(O, "PUT", "", { visibility: "table" })).status, 200);
  const tableView = (await get(A)).state.downtime;
  assert.equal(tableView.visibility, "table");
  assert.deepEqual(tableView.actions.map((a) => [a.text, a.result ?? null]), [["Fence the goods at Maro's", "Maro pays 300 cr."], ["Visit my sister", null], ["Rests", null]], "everyone's actions, others' answers kept");
  await dt(O, "PUT", `/actions/${bAction.id}`, { resultShown: true });
  await dt(O, "PUT", "", { visibility: "private" });
  assert.deepEqual((await get(A)).state.downtime.actions.map((a) => [a.text, a.result ?? null]), [["Fence the goods at Maro's", "Maro pays 300 cr."], ["Visit my sister", "She's moved away."]], "an answer shown to everyone shows in private mode too");
  assert.equal((await dt(A, "PUT", `/actions/${aAction.id}`, { resultShown: true })).status, 409, "answered: players can't change it");
  await dt(O, "PUT", "", { open: false, clearDone: true });
  assert.deepEqual((await get(O)).state.downtime.actions.map((a) => a.text), ["Rests"], "answered ones cleared");

  // ---- journal
  const j = (X, method, path = "", json) => X.req(method, `/campaigns/${c.id}/journal${path}`, json ? { json } : {});
  const priv = (await j(A, "POST", "", { title: "Suspects", text: "I think it's Vex.", shared: false })).data.entry;
  const pub = await j(A, "POST", "", { title: "Recap", text: "We found the [[Drift]].", shared: true });
  assert.equal(pub.status, 201, JSON.stringify(pub.data));
  assert.deepEqual([pub.data.entry.authorName, pub.data.entry.mine], ["Bodie", true]);
  assert.equal((await j(A, "POST", "", { title: "", text: "" })).status, 400);
  assert.deepEqual((await j(A, "GET")).data.items.map((e) => e.title).sort(), ["Recap", "Suspects"]);
  assert.deepEqual((await j(B, "GET")).data.items.map((e) => [e.title, e.mine]), [["Recap", false]], "others see shared ones only");
  assert.deepEqual((await j(O, "GET")).data.items.map((e) => e.title), ["Recap"], "the GM too");
  assert.equal((await j(B, "PUT", `/${pub.data.entry.id}`, { text: "edited" })).status, 403);
  assert.equal((await j(B, "PUT", `/${priv.id}`, { text: "edited" })).status, 404, "private ones don't exist for others");
  assert.equal((await j(O, "DELETE", `/${priv.id}`)).status, 404, "not even for the GM");
  assert.equal((await j(A, "PUT", `/${priv.id}`, { shared: true })).data.entry.shared, true);
  assert.equal((await j(O, "DELETE", `/${priv.id}`)).status, 200, "a GM may remove a shared one");
  assert.equal((await j(A, "DELETE", `/${pub.data.entry.id}`)).status, 200);
  assert.equal((await j(new Client(), "GET")).status, 401);
  await j(A, "POST", "", { title: "Kept", text: "Mine.", shared: false });

  // ---- merchants and lore (whole-state, GM)
  const before = await get(O);
  const withMore = await O.req("PUT", `/campaigns/${c.id}`, {
    json: {
      revision: before.revision,
      state: {
        ...before.state,
        merchants: [
          { id: "m1", name: "Maro's", notes: "Fence.", shown: true, shop: { mode: "buy", pricePercent: 9999, hiddenCategories: ["cyberware", "spells"], stock: ["Rope", "rope", "Medkit"] } },
          { id: "m2", name: "Secret dealer", shown: false, shop: {} },
        ],
        lore: [{ id: "l1", name: "The Drift", text: "Old docks.", shown: true }, { id: "l2", name: "Vex", shown: false }, { name: "" }],
      },
    },
  });
  assert.equal(withMore.status, 200, JSON.stringify(withMore.data));
  assert.deepEqual(withMore.data.campaign.state.merchants[0].shop, { mode: "buy", pricePercent: 500, sellPercent: 100, hiddenCategories: ["cyberware"], hiddenItems: [], maxCost: 0, stock: ["Rope", "Medkit"] }, "shops cleaned like sdk parseShop");
  assert.equal(withMore.data.campaign.state.lore.length, 2);
  const pv = await get(B);
  assert.deepEqual([pv.state.merchants.map((m) => m.name), pv.state.lore.map((l) => l.name)], [["Maro's"], ["The Drift"]], "players see shown ones");

  resetRateLimits();
  // Lore of the modules it runs: GMs get it all, players what's known from the start; a module nobody here can open gives none.
  const list = (await O.req("POST", "/npc-lists", { json: { name: "Dock Job", visibility: "private" } })).data.list;
  const other = (await B.req("POST", "/npc-lists", { json: { name: "Not theirs", visibility: "private" } })).data.list;
  const lore = [{ id: "k", name: "The Ring", text: "A station.", shown: true }, { id: "g", name: "Marn", text: "The traitor.", shown: false }];
  for (const [who, l] of [[O, list], [B, other]]) assert.equal((await who.req("PUT", `/npc-lists/${l.id}/module`, { json: { sections: [], lore } })).status, 200);
  for (const l of [list, other]) assert.equal((await O.req("POST", `/campaigns/${c.id}/progress`, { json: { listId: l.id } })).status, 200);
  for (const gm of [O, C]) assert.deepEqual((await get(gm)).moduleLore, [{ listId: list.id, name: "Dock Job", lore }], "GMs: all of it");
  assert.deepEqual((await get(B)).moduleLore, [{ listId: list.id, name: "Dock Job", lore: [lore[0]] }], "players: what they know");
  assert.ok(!JSON.stringify((await B.req("GET", `/campaigns/${c.id}`)).data).includes("traitor"), "nothing else is sent");

  // ---- leaving and deleting
  assert.equal((await C.req("DELETE", `/campaigns/${c.id}/members/${co.id}`)).status, 200, "a co-GM may leave");
  assert.equal((await C.req("GET", `/campaigns/${c.id}`)).status, 404);
  assert.equal((await A.req("DELETE", "/auth/account", { json: { password: "Passw0rd!123" } })).status, 200);
  assert.equal(sql("SELECT COUNT(*) AS n FROM campaign_journal WHERE user_id = ?", p1.id)[0].n, 0, "account deletion takes their journal");
  await j(B, "POST", "", { title: "Mine", text: "x", shared: true });
  assert.equal((await O.req("DELETE", `/campaigns/${c.id}`)).status, 200);
  assert.equal(sql("SELECT COUNT(*) AS n FROM campaign_journal WHERE campaign_id = ?", c.id)[0].n, 0, "deleting a campaign takes its journal");

}

finish(run, "Campaigns phase 2 API regression test passed");
