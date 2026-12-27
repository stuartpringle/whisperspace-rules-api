#!/usr/bin/env node
// Campaigns regression test: creating, invites and joining (codes rotate and turn off; taking a
// seat the GM added), what players see (shown items only, no GM notes or progress; things shown in
// the VTT, to all or one player), seats the GM adds (players who don't sign in, linked to VTT
// players), characters (your own; pregens copied to you; the GM's rule), the revision check on
// whole-state saves, progress merged on the server (a VTT and the builder writing at once),
// leaving, removing and deleting, limits (12 seats, 48 when the GM has paid).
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
  assert.deepEqual(c.state, { modules: [], places: [], quests: [], log: [], factions: [], seats: [], characterRule: "either", pregens: [], shown: [], party: { credits: 0, items: [], history: [] }, downtime: { open: false, visibility: "private", actions: [] }, merchants: [], lore: [] });
  assert.deepEqual(c.gm, { userId: gm.id, name: "Ada" });
  assert.deepEqual(c.limits, { seats: 12 });

  // Seats the GM adds: players who may never sign in.
  const added = await G.req("POST", `/campaigns/${c.id}/seats`, { json: { name: "Bodie's friend Cass" } });
  assert.equal(added.status, 201, JSON.stringify(added.data));
  const cassSeat = added.data.campaign.seats[0];
  assert.deepEqual([cassSeat.name, cassSeat.userId, cassSeat.character], ["Bodie's friend Cass", null, null]);
  const benSeat = (await G.req("POST", `/campaigns/${c.id}/seats`, { json: { name: "Ben" } })).data.campaign.seats[1];

  // Invites.
  assert.equal((await A.req("POST", "/campaigns/join", { json: { code: "NOPE" } })).status, 404);
  const code = (await G.req("POST", `/campaigns/${c.id}/invite`)).data.code;
  assert.match(code, /^[A-HJ-NP-Z2-9]{10}$/);
  const preview = await A.req("GET", `/campaigns/join?code=${code}`);
  assert.equal(preview.status, 200, JSON.stringify(preview.data));
  assert.deepEqual([preview.data.campaign.name, preview.data.campaign.gm, preview.data.member, preview.data.seats.map((x) => x.name)], ["Neon Tide", "Ada", false, ["Bodie's friend Cass", "Ben"]], "open seats to take");
  const joined = await A.req("POST", "/campaigns/join", { json: { code: ` ${code.toLowerCase().slice(0, 5)}-${code.slice(5).toLowerCase()} ` } });
  assert.equal(joined.status, 200, "codes ignore case, spaces and dashes");
  assert.equal(joined.data.campaign.role, "player");
  assert.equal(joined.data.campaign.inviteCode, undefined, "players don't get the code");
  assert.equal(joined.data.campaign.seats.length, 3, "a new seat when none is taken");
  assert.equal(joined.data.campaign.seats[2].name, "Bodie");
  assert.equal(joined.data.campaign.mySeatId, joined.data.campaign.seats[2].id);
  assert.equal((await A.req("POST", "/campaigns/join", { json: { code } })).status, 200, "joining twice is fine");
  const newCode = (await G.req("POST", `/campaigns/${c.id}/invite`)).data.code;
  assert.notEqual(newCode, code);
  assert.equal((await B.req("POST", "/campaigns/join", { json: { code } })).status, 404, "an old code stops working");
  const took = await B.req("POST", "/campaigns/join", { json: { code: newCode, seatId: benSeat.id } });
  assert.equal(took.status, 200, "taking the seat the GM added");
  assert.equal(took.data.campaign.mySeatId, benSeat.id);
  assert.equal(took.data.campaign.seats.length, 3);
  const late = await signup("late@example.com");
  assert.equal((await late.client.req("POST", "/campaigns/join", { json: { code: newCode, seatId: benSeat.id } })).status, 409, "a taken seat");
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}/invite`)).data.code, null);
  assert.equal((await new Client().req("POST", "/campaigns/join", { json: { code: newCode } })).status, 401);
  assert.deepEqual((await A.req("GET", "/campaigns")).data.items.map((i) => [i.name, i.role, i.players]), [["Neon Tide", "player", 3]]);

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
  assert.deepEqual(s.modules.map(({ by, ...m }) => m), [{ listId: "list-1", sectionsDone: ["s1"], found: ["c1"], current: "s2" }], "one entry per module; ids checked");
  assert.deepEqual(s.quests.map((q) => [q.title, q.status, q.shown]), [["Find the courier", "open", true], ["Secret: the courier is dead", "open", false]]);
  assert.ok(s.quests[1].id, "items get ids");
  assert.equal(s.log[1].kind, "milestone");
  assert.match(s.log[1].date, /^\d{4}-\d{2}-\d{2}$/, "a bad date becomes today");
  assert.deepEqual(s.factions.map((f) => f.standing), [3, -2], "standing -3..3");
  assert.equal(s.notes, "The courier is dead.");
  assert.equal(s.junk, undefined);
  assert.equal(s.seats.length, 3, "whole-state saves leave seats alone");

  // What players see.
  const seen = (await A.req("GET", `/campaigns/${c.id}`)).data.campaign;
  assert.deepEqual(seen.state, {
    modules: [{ listId: "list-1" }],
    quests: [s.quests[0]],
    log: [s.log[0]],
    factions: [s.factions[0]],
    characterRule: "either",
    shown: [],
    party: { credits: 0, items: [], history: [] },
    downtime: { open: false, visibility: "private", actions: [] },
    merchants: [],
    lore: [],
  }, "shown items only; no notes, no progress");

  // Linking seats to VTT players, and what the VTT shows players.
  const linked = await G.req("PUT", `/campaigns/${c.id}/seats/${seen.mySeatId}`, { json: { obr: { id: "obr-bodie", name: "bodie_g" } } });
  assert.equal(linked.status, 200, JSON.stringify(linked.data));
  assert.deepEqual(linked.data.campaign.seats.find((x) => x.id === seen.mySeatId).obr, { id: "obr-bodie", name: "bodie_g" });
  const moved = await G.req("PUT", `/campaigns/${c.id}/seats/${cassSeat.id}`, { json: { obr: { id: "obr-bodie", name: "bodie_g" } } });
  assert.equal(moved.data.campaign.seats.find((x) => x.id === seen.mySeatId).obr, undefined, "one seat a VTT player");
  await G.req("PUT", `/campaigns/${c.id}/seats/${seen.mySeatId}`, { json: { obr: { id: "obr-bodie", name: "bodie_g" } } });
  assert.equal((await A.req("GET", `/campaigns/${c.id}`)).data.campaign.seats.find((x) => x.id === seen.mySeatId).obr, undefined, "players don't see VTT links");
  for (const item of [
    { kind: "handout", title: "Fixer's note", text: "Bay 9. Midnight." },
    { kind: "clue", title: "Clue", text: "A torn manifest.", listId: "list-1" },
    { kind: "handout", title: "For Cass", text: "Psst.", to: ["obr-cass"] },
    { kind: "portrait", title: "Vex", imageUrl: "https://example.com/vex.png" },
    { kind: "portrait", title: "Pasted", imageUrl: "data:image/png;base64,AAAA" },
  ]) assert.equal((await G.req("POST", `/campaigns/${c.id}/shown`, { json: item })).status, 201);
  assert.equal((await G.req("POST", `/campaigns/${c.id}/shown`, { json: { kind: "handout", title: "Fixer's note", text: "Bay 9. Midnight." } })).status, 201, "shown again");
  const gmShown = (await G.req("GET", `/campaigns/${c.id}`)).data.campaign.state.shown;
  assert.deepEqual(gmShown.map((x) => x.title), ["Clue", "For Cass", "Vex", "Pasted", "Fixer's note"], "shown again moves to the end, once");
  assert.equal(gmShown[3].imageUrl, undefined, "pictures as links only");
  assert.equal((await A.req("POST", `/campaigns/${c.id}/shown`, { json: { title: "x" } })).status, 403);
  const bodieSees = (await A.req("GET", `/campaigns/${c.id}`)).data.campaign.state.shown.map((x) => x.title);
  assert.deepEqual(bodieSees, ["Clue", "Vex", "Pasted", "Fixer's note"], "not what was shown to someone else");
  await G.req("PUT", `/campaigns/${c.id}/seats/${seen.mySeatId}`, { json: { obr: { id: "obr-cass", name: "cass" } } });
  assert.ok((await A.req("GET", `/campaigns/${c.id}`)).data.campaign.state.shown.some((x) => x.title === "For Cass"), "follows the VTT link");
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}/shown/${gmShown[0].id}`)).status, 200);
  assert.equal((await G.req("GET", `/campaigns/${c.id}`)).data.campaign.state.shown.length, 4);
  // A seat links to one player in each VTT: Foundry's user beside Owlbear's player.
  const both = await G.req("PUT", `/campaigns/${c.id}/seats/${seen.mySeatId}`, { json: { foundry: { id: "fvtt-bodie", name: "Bodie" } } });
  const linkedBoth = both.data.campaign.seats.find((x) => x.id === seen.mySeatId);
  assert.deepEqual([linkedBoth.obr?.id, linkedBoth.foundry], ["obr-cass", { id: "fvtt-bodie", name: "Bodie" }], "both links kept");
  const fvttMoved = await G.req("PUT", `/campaigns/${c.id}/seats/${cassSeat.id}`, { json: { foundry: { id: "fvtt-bodie", name: "Bodie" } } });
  assert.equal(fvttMoved.data.campaign.seats.find((x) => x.id === seen.mySeatId).foundry, undefined, "one seat a Foundry user");
  await G.req("PUT", `/campaigns/${c.id}/seats/${seen.mySeatId}`, { json: { foundry: { id: "fvtt-bodie", name: "Bodie" } } });
  assert.equal((await A.req("GET", `/campaigns/${c.id}`)).data.campaign.seats.find((x) => x.id === seen.mySeatId).foundry, undefined, "players don't see VTT links");
  const forFoundry = await G.req("POST", `/campaigns/${c.id}/shown`, { json: { kind: "handout", title: "In Foundry", text: "Hi.", to: ["fvtt-bodie"] } });
  assert.ok((await A.req("GET", `/campaigns/${c.id}`)).data.campaign.state.shown.some((x) => x.title === "In Foundry"), "shown to their Foundry user");
  await G.req("DELETE", `/campaigns/${c.id}/shown/${forFoundry.data.item.id}`);
  const unlinked = await G.req("PUT", `/campaigns/${c.id}/seats/${seen.mySeatId}`, { json: { foundry: null } });
  assert.equal(unlinked.data.campaign.seats.find((x) => x.id === seen.mySeatId).foundry, undefined, "unlinked");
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

  // Characters: your own, a pregen (copied to you), or none; the GM's rule.
  const mine = await A.req("POST", "/characters", { json: character("Rook") });
  assert.ok([200, 201].includes(mine.status), JSON.stringify(mine.data));
  const charId = mine.data.id ?? mine.data.character?.id;
  const theirs = await B.req("POST", "/characters", { json: character("Wren") });
  const theirId = theirs.data.id ?? theirs.data.character?.id;
  assert.equal((await A.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: theirId } })).status, 404, "not someone else's");
  const attached = await A.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: charId } });
  assert.equal(attached.status, 200);
  const rook = attached.data.campaign.seats.find((p) => p.userId === p1.id);
  assert.deepEqual([rook.name, rook.accountName, rook.character?.id, rook.character?.name, rook.character?.gmHeld], ["Bodie", "Bodie", charId, "Rook", false]);
  assert.equal((await G.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: null } })).status, 400, "the GM has no character slot");
  assert.equal((await A.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: null } })).data.campaign.seats.find((p) => p.userId === p1.id).character, null);

  const pre1 = (await G.req("POST", "/characters", { json: character("Pregen Kit") })).data.id;
  const pre2 = (await G.req("POST", "/characters", { json: character("Pregen Moss") })).data.id;
  const gmOther = (await G.req("POST", "/characters", { json: character("GM's own") })).data.id;
  const cur = (await G.req("GET", `/campaigns/${c.id}`)).data.campaign;
  const ruled = await G.req("PUT", `/campaigns/${c.id}`, { json: { revision: cur.revision, state: { ...cur.state, characterRule: "pregens", pregens: [pre1, pre2, charId] } } });
  assert.equal(ruled.status, 200, JSON.stringify(ruled.data));
  assert.deepEqual(ruled.data.campaign.state.pregens, [pre1, pre2], "pregens are the GM's own characters");
  assert.equal((await A.req("PUT", `/campaigns/${c.id}/character`, { json: { characterId: charId } })).status, 403, "pregens only");
  const playerView = (await A.req("GET", `/campaigns/${c.id}`)).data.campaign;
  assert.deepEqual(playerView.pregens.map((x) => [x.name, x.taken]), [["Pregen Kit", false], ["Pregen Moss", false]]);
  // The GM gives a pregen to the seat of someone who doesn't sign in.
  const given = await G.req("PUT", `/campaigns/${c.id}/seats/${cassSeat.id}`, { json: { characterId: pre2, name: "Cass" } });
  assert.equal(given.status, 200, JSON.stringify(given.data));
  const cass = given.data.campaign.seats.find((x) => x.id === cassSeat.id);
  assert.deepEqual([cass.name, cass.character?.name, cass.character?.gmHeld, cass.pregenId], ["Cass", "Pregen Moss", true, pre2]);
  assert.equal((await G.req("PUT", `/campaigns/${c.id}/seats/${cassSeat.id}`, { json: { characterId: theirId } })).status, 404, "not a stranger's character");
  assert.equal((await A.req("PUT", `/campaigns/${c.id}/character`, { json: { pregenId: pre2 } })).status, 409, "a taken pregen");
  const picked = await A.req("PUT", `/campaigns/${c.id}/character`, { json: { pregenId: pre1 } });
  assert.equal(picked.status, 200, JSON.stringify(picked.data));
  const bodieSeat = picked.data.campaign.seats.find((x) => x.userId === p1.id);
  assert.equal(bodieSeat.character.name, "Pregen Kit");
  assert.equal(bodieSeat.character.gmHeld, false, "a copy of their own");
  assert.notEqual(bodieSeat.character.id, pre1);
  assert.equal((await A.req("GET", `/characters/${bodieSeat.character.id}`)).status, 200, "the copy is in the player's characters");
  assert.deepEqual(picked.data.campaign.pregens.map((x) => x.taken), [true, true]);
  // The GM's character given to a player's seat: theirs to copy.
  await G.req("PUT", `/campaigns/${c.id}/seats/${benSeat.id}`, { json: { characterId: gmOther } });
  assert.equal((await B.req("GET", `/campaigns/${c.id}`)).data.campaign.seats.find((x) => x.id === benSeat.id).character.gmHeld, true);
  const copied = await B.req("PUT", `/campaigns/${c.id}/character`, { json: { pregenId: gmOther } });
  assert.equal(copied.status, 200, "the character the GM gave them");
  assert.equal(copied.data.campaign.seats.find((x) => x.id === benSeat.id).character.gmHeld, false);

  // Leaving and removing.
  assert.equal((await A.req("DELETE", `/campaigns/${c.id}/members/${p2.id}`)).status, 403, "players can't remove others");
  assert.equal((await B.req("DELETE", `/campaigns/${c.id}/members/${p2.id}`)).status, 200, "leaving");
  assert.equal((await B.req("GET", `/campaigns/${c.id}`)).status, 404);
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}/members/${p1.id}`)).status, 200, "the GM removes a player");
  const left = (await G.req("GET", `/campaigns/${c.id}`)).data.campaign.seats;
  assert.deepEqual(left.map((x) => [x.name, x.userId, x.character?.name ?? null]), [["Cass", null, "Pregen Moss"], ["Ben", null, null], ["Bodie", null, null]], "seats stay, open; their own characters go");
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}/seats/${left[2].id}`)).status, 200);

  // Limits: state size, players.
  const big = await G.req("PUT", `/campaigns/${c.id}`, { json: { state: { log: Array.from({ length: 200 }, (_, i) => ({ title: `S${i}`, text: "x".repeat(4000) })) } } });
  assert.equal(big.status, 413);
  const code2 = (await G.req("POST", `/campaigns/${c.id}/invite`)).data.code;
  for (let i = 2; i < 12; i++) assert.equal((await G.req("POST", `/campaigns/${c.id}/seats`, { json: { name: `P${i}` } })).status, 201);
  assert.equal((await G.req("POST", `/campaigns/${c.id}/seats`, { json: { name: "P13" } })).status, 409, "12 seats");
  assert.equal((await B.req("POST", "/campaigns/join", { json: { code: code2 } })).status, 409, "full: no new seat");
  sql("INSERT INTO user_supporters (user_id, since, until, source) VALUES (?, ?, NULL, 'test')", gm.id, now);
  assert.equal((await G.req("GET", `/campaigns/${c.id}`)).data.campaign.limits.seats, 48, "48 when the GM has paid");
  assert.equal((await G.req("POST", `/campaigns/${c.id}/seats`, { json: { name: "P13" } })).status, 201);
  sql("UPDATE user_supporters SET until = ? WHERE user_id = ?", "2020-01-01T00:00:00+00:00", gm.id);
  assert.equal((await G.req("GET", `/campaigns/${c.id}`)).data.campaign.limits.seats, 12, "until it runs out");

  // Deleting takes the members with it.
  assert.equal((await A.req("DELETE", `/campaigns/${c.id}`)).status, 404, "a former player can't");
  assert.equal((await G.req("DELETE", `/campaigns/${c.id}`)).status, 200);
  assert.equal(sql("SELECT COUNT(*) AS n FROM campaign_members WHERE campaign_id = ?", c.id)[0].n, 0);
  assert.equal((await G.req("GET", `/campaigns/${c.id}`)).status, 404);
}

finish(run, "Campaigns API regression test passed");
