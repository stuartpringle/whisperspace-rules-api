#!/usr/bin/env node
// Campaigns regression test: creating, invites and joining (codes rotate and turn off), what
// players see (shown items only, no GM notes or progress), attaching your own character, the
// revision check on whole-state saves, progress merged on the server (a VTT and the builder
// writing at once), leaving, removing and deleting, limits.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, sql } = startCharacterApi("campaigns");
const now = new Date().toISOString();
const character = (name) => ({ id: `c-${Math.random().toString(36).slice(2)}`, name, attributes: { phys: 1, ref: 1, soc: 1, ment: 1 }, skills: {}, createdAt: now, updatedAt: now, version: 1 });

async function run() {
  const gm = await signup("gm@example.com");
  await gm.client.req("PUT", "/account/display-name", { json: { displayName: "Ada" } });
  const p1 = await signup("p1@example.com");
  await p1.client.req("PUT", "/account/display-name", { json: { displayName: "Bodie" } });
  const p2 = await signup("p2@example.com");
  const G = gm.client;
  const A = p1.client;
  const B = p2.client;

  assert.equal((await new Client().req("GET", "/campaigns")).status, 401, "signed in only");
  assert.equal((await G.req("POST", "/campaigns", { json: { name: "  " } })).status, 400, "needs a name");
  const made = await G.req("POST", "/campaigns", { json: { name: "Neon Tide", description: "Weekly, Thursdays." } });
  assert.equal(made.status, 201, JSON.stringify(made.data));
  const c = made.data.campaign;
  assert.equal(c.role, "gm");
  assert.equal(c.inviteCode, null, "no invites until the GM makes a code");
  assert.deepEqual(c.state, { modules: [], quests: [], log: [], factions: [] });
  assert.deepEqual(c.gm, { userId: gm.id, name: "Ada" });

  // Invites.
  assert.equal((await A.req("POST", "/campaigns/join", { json: { code: "NOPE" } })).status, 404);
  const code = (await G.req("POST", `/campaigns/${c.id}/invite`)).data.code;
  assert.match(code, /^[A-HJ-NP-Z2-9]{10}$/);
  const joined = await A.req("POST", "/campaigns/join", { json: { code: ` ${code.toLowerCase().slice(0, 5)}-${code.slice(5).toLowerCase()} ` } });
  assert.equal(joined.status, 200, "codes ignore case, spaces and dashes");
  assert.equal(joined.data.campaign.role, "player");
  assert.equal(joined.data.campaign.inviteCode, undefined, "players don't get the code");
  assert.equal((await A.req("POST", "/campaigns/join", { json: { code } })).status, 200, "joining twice is fine");
  const newCode = (await G.req("POST", `/campaigns/${c.id}/invite`)).data.code;
  assert.notEqual(newCode, code);
  assert.equal((await B.req("POST", "/campaigns/join", { json: { code } })).status, 404, "an old code stops working");
  assert.equal((await B.req("POST", "/campaigns/join", { json: { code: newCode } })).status, 200);
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}/invite`)).data.code, null);
  assert.equal((await new Client().req("POST", "/campaigns/join", { json: { code: newCode } })).status, 401);
  assert.deepEqual((await A.req("GET", "/campaigns")).data.items.map((i) => [i.name, i.role, i.players]), [["Neon Tide", "player", 2]]);

  // The GM's state: cleaned.
  const rev = (await G.req("GET", `/campaigns/${c.id}`)).data.campaign.revision;
  const put = await G.req("PUT", `/campaigns/${c.id}`, {
    json: {
      revision: rev,
      name: "Neon Tide II",
      state: {
        modules: [{ listId: "list-1", sectionsDone: ["s1", "s1", "bad id!"], found: ["c1"], current: "s2" }, { listId: "list-1" }, { listId: "<x>" }],
        quests: [{ id: "q1", title: "Find the courier", status: "open", shown: true }, { title: "Secret: the courier is dead", status: "weird" }, { title: "" }],
        log: [{ id: "l1", kind: "session", date: "2026-12-18", title: "Session 1", text: "They met Vex.", shown: true }, { kind: "milestone", date: "nope", title: "Hidden milestone" }],
        factions: [{ name: "Dock Union", standing: 9, shown: true }, { name: "Syndicate", standing: -2 }],
        notes: "The courier is dead.",
        junk: true,
      },
    },
  });
  assert.equal(put.status, 200, JSON.stringify(put.data));
  const s = put.data.campaign.state;
  assert.equal(put.data.campaign.name, "Neon Tide II");
  assert.equal(put.data.campaign.revision, rev + 1);
  assert.deepEqual(s.modules, [{ listId: "list-1", sectionsDone: ["s1"], found: ["c1"], current: "s2" }], "one entry per module; ids checked");
  assert.deepEqual(s.quests.map((q) => [q.title, q.status, q.shown]), [["Find the courier", "open", true], ["Secret: the courier is dead", "open", false]]);
  assert.ok(s.quests[1].id, "items get ids");
  assert.equal(s.log[1].kind, "milestone");
  assert.match(s.log[1].date, /^\d{4}-\d{2}-\d{2}$/, "a bad date becomes today");
  assert.deepEqual(s.factions.map((f) => f.standing), [3, -2], "standing -3..3");
  assert.equal(s.notes, "The courier is dead.");
  assert.equal(s.junk, undefined);

  // What players see.
  const seen = (await A.req("GET", `/campaigns/${c.id}`)).data.campaign;
  assert.deepEqual(seen.state, {
    modules: [{ listId: "list-1" }],
    quests: [s.quests[0]],
    log: [s.log[0]],
    factions: [s.factions[0]],
  }, "shown items only; no notes, no progress");
  assert.equal((await A.req("PUT", `/campaigns/${c.id}`, { json: { name: "Mine now" } })).status, 403, "GM only");
  assert.equal((await A.req("POST", `/campaigns/${c.id}/progress`, { json: { listId: "list-1", found: { add: ["c9"] } } })).status, 403);
  assert.equal((await A.req("POST", `/campaigns/${c.id}/invite`)).status, 403);
  assert.equal((await new Client().req("GET", `/campaigns/${c.id}`)).status, 401);
  const stranger = await signup("x@example.com");
  assert.equal((await stranger.client.req("GET", `/campaigns/${c.id}`)).status, 404, "not a member: not found");

  // Revisions: a stale whole-state save is refused with the current campaign.
  const stale = await G.req("PUT", `/campaigns/${c.id}`, { json: { revision: rev, state: {} } });
  assert.equal(stale.status, 409);
  assert.equal(stale.data.campaign.state.quests.length, 2, "nothing lost");

  // Progress: merged on the server whatever the revision.
  const prog = await G.req("POST", `/campaigns/${c.id}/progress`, { json: { listId: "list-1", found: { add: ["c2", "c1"], remove: ["nope"] }, sectionsDone: { add: ["s2"], remove: ["s1"] }, current: "s3" } });
  assert.equal(prog.status, 200, JSON.stringify(prog.data));
  assert.deepEqual(prog.data.module, { listId: "list-1", sectionsDone: ["s2"], found: ["c1", "c2"], current: "s3" });
  const other = await G.req("POST", `/campaigns/${c.id}/progress`, { json: { listId: "list-2", found: { add: ["z"] } } });
  assert.deepEqual(other.data.module, { listId: "list-2", sectionsDone: [], found: ["z"] }, "a new module starts its own progress");
  assert.equal((await G.req("POST", `/campaigns/${c.id}/progress`, { json: { listId: "list-1", current: null } })).data.module.current, undefined);
  const after = (await G.req("GET", `/campaigns/${c.id}`)).data.campaign;
  assert.equal(after.state.quests.length, 2, "progress leaves the rest alone");

  // Characters: your own, or none.
  const mine = await A.req("POST", "/characters", { json: character("Rook") });
  assert.ok([200, 201].includes(mine.status), JSON.stringify(mine.data));
  const charId = mine.data.id ?? mine.data.character?.id;
  const theirs = await B.req("POST", "/characters", { json: character("Wren") });
  const theirId = theirs.data.id ?? theirs.data.character?.id;
  assert.equal((await A.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: theirId } })).status, 404, "not someone else's");
  const attached = await A.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: charId } });
  assert.equal(attached.status, 200);
  const rook = attached.data.campaign.players.find((p) => p.userId === p1.id);
  assert.deepEqual([rook.name, rook.character?.id, rook.character?.name], ["Bodie", charId, "Rook"]);
  assert.equal((await G.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: null } })).status, 400, "the GM has no character slot");
  assert.equal((await A.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: null } })).data.campaign.players.find((p) => p.userId === p1.id).character, null);

  // Leaving and removing.
  assert.equal((await A.req("DELETE", `/campaigns/${c.id}/members/${p2.id}`)).status, 403, "players can't remove others");
  assert.equal((await B.req("DELETE", `/campaigns/${c.id}/members/${p2.id}`)).status, 200, "leaving");
  assert.equal((await B.req("GET", `/campaigns/${c.id}`)).status, 404);
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}/members/${p1.id}`)).status, 200, "the GM removes a player");
  assert.deepEqual((await G.req("GET", `/campaigns/${c.id}`)).data.campaign.players, []);

  // Limits: state size, players.
  const big = await G.req("PUT", `/campaigns/${c.id}`, { json: { state: { log: Array.from({ length: 200 }, (_, i) => ({ title: `S${i}`, text: "x".repeat(4000) })) } } });
  assert.equal(big.status, 413);
  const code2 = (await G.req("POST", `/campaigns/${c.id}/invite`)).data.code;
  for (let i = 0; i < 12; i++) sql("INSERT INTO campaign_members (campaign_id, user_id, character_id, joined_at) VALUES (?, ?, NULL, ?)", c.id, `filler-${i}`, now);
  assert.equal((await B.req("POST", "/campaigns/join", { json: { code: code2 } })).status, 409, "12 players at most");

  // Deleting takes the members with it.
  assert.equal((await A.req("DELETE", `/campaigns/${c.id}`)).status, 404, "a former player can't");
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}`)).status, 200);
  assert.equal(sql("SELECT COUNT(*) AS n FROM campaign_members WHERE campaign_id = ?", c.id)[0].n, 0);
  assert.equal((await G.req("GET", `/campaigns/${c.id}`)).status, 404);
}

finish(run, "Campaigns API regression test passed");
