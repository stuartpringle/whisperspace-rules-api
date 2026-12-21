#!/usr/bin/env node
// Account regression test (account.php): changing the password (current one needed; other sessions
// end; Google-only accounts set one), changing the email (password needed, the new address must
// confirm it, old address told, taken addresses refused), and deleting the account (password or
// typed email; everything it made goes, its seats in others' campaigns open up, follows and its
// sessions end; reports it made stay; admins refused; copies others made stay).
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const PASSWORD = "Passw0rd!123";
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
const now = new Date().toISOString();
const character = (name) => ({ id: `c-${Math.random().toString(36).slice(2)}`, name, attributes: { phys: 1, ref: 1, soc: 1, ment: 1 }, skills: {}, createdAt: now, updatedAt: now, version: 1 });
const { Client, signup, sql, makeAdmin, sentMail, finish } = startCharacterApi("account", { MAIL_FROM: "test@example.com", WS_BUILDER_URL: "https://builder.example.test" });

const login = async (email, password = PASSWORD) => {
  const c = new Client();
  const r = await c.req("POST", "/auth/login", { json: { email, password } });
  return { c, status: r.status };
};
const signedIn = async (c) => (await c.req("GET", "/auth/session")).data.user;
const tokenFrom = (mail) => new URL(mail.TextBody.match(/https?:\/\/\S+/)[0]).searchParams.get("verify");
const count = (table, column, value) => sql(`SELECT COUNT(*) AS n FROM ${table} WHERE ${column} = ?`, value)[0].n;

async function run() {
  // --- Password change
  const a = await signup("ana@example.com");
  const elsewhere = (await login("ana@example.com")).c;
  assert.equal((await new Client().req("POST", "/auth/password/change", { json: { currentPassword: PASSWORD, newPassword: "NewPassw0rd!" } })).status, 403, "no CSRF, no session");
  assert.equal((await a.client.req("POST", "/auth/password/change", { json: { currentPassword: "wrong-one!", newPassword: "NewPassw0rd!" } })).data.error, "wrong_password");
  assert.equal((await a.client.req("POST", "/auth/password/change", { json: { currentPassword: PASSWORD, newPassword: "short" } })).data.error, "password_too_short");
  const changed = await a.client.req("POST", "/auth/password/change", { json: { currentPassword: PASSWORD, newPassword: "NewPassw0rd!" } });
  assert.equal(changed.status, 200, JSON.stringify(changed.data));
  assert.ok(await signedIn(a.client), "this browser stays signed in");
  assert.equal(await signedIn(elsewhere), null, "other sessions end");
  assert.equal((await login("ana@example.com")).status, 401, "old password no longer works");
  assert.equal((await login("ana@example.com", "NewPassw0rd!")).status, 200);
  assert.match(sentMail().at(-1).Subject, /password was changed/);
  assert.equal(sentMail().at(-1).To, "ana@example.com");

  // Google-only accounts (no password yet) set one without a current password.
  const g = await signup("gina@example.com");
  assert.equal((await signedIn(g.client)).hasPassword, true);
  sql("UPDATE users SET password_hash = NULL WHERE id = ?", g.id);
  assert.equal((await signedIn(g.client)).hasPassword, false, "Settings shows Set a password");
  assert.equal((await g.client.req("POST", "/auth/password/change", { json: { newPassword: "GinaPassw0rd!" } })).status, 200);
  assert.equal((await login("gina@example.com", "GinaPassw0rd!")).status, 200);
  assert.match(sentMail().at(-1).Subject, /password was set/);

  // --- Preferences: an object on the account, merged by PATCH, in the session too.
  assert.equal((await new Client().req("GET", "/account/preferences")).status, 401);
  assert.deepEqual((await a.client.req("GET", "/account/preferences")).data, { preferences: {} });
  assert.deepEqual((await signedIn(a.client)).preferences, {});
  const set1 = await a.client.req("PATCH", "/account/preferences", { json: { preferences: { "builder.landingPage": "builder", characterGroups: ["Campaign Alpha", "NPCs"] } } });
  assert.equal(set1.status, 200, JSON.stringify(set1.data));
  const set2 = await a.client.req("PATCH", "/account/preferences", { json: { preferences: { "builder.visibility": "public", "builder.landingPage": null } } });
  assert.deepEqual(set2.data.preferences, { characterGroups: ["Campaign Alpha", "NPCs"], "builder.visibility": "public" }, "merged; null removes");
  assert.deepEqual((await signedIn(a.client)).preferences, set2.data.preferences);
  assert.equal((await a.client.req("PATCH", "/account/preferences", { json: { preferences: ["x"] } })).data.error, "invalid_preferences");
  assert.equal((await a.client.req("PATCH", "/account/preferences", { json: { preferences: { big: "x".repeat(9000) } } })).status, 413);
  const noCsrf = new Client(); noCsrf.cookies = new Map([...a.client.cookies].filter(([k]) => k !== "ws_csrf"));
  assert.equal((await noCsrf.req("PATCH", "/account/preferences", { json: { preferences: {} } })).status, 403, "CSRF");

  // --- Email change
  const b = await signup("ben@example.com");
  await signup("taken@example.com");
  assert.equal((await b.client.req("POST", "/auth/email/change", { json: { newEmail: "new-ben@example.com", password: "nope-nope" } })).data.error, "wrong_password");
  assert.equal((await b.client.req("POST", "/auth/email/change", { json: { newEmail: "not-an-email", password: PASSWORD } })).data.error, "invalid_email");
  assert.equal((await b.client.req("POST", "/auth/email/change", { json: { newEmail: "TAKEN@example.com", password: PASSWORD } })).status, 409);
  assert.equal((await b.client.req("POST", "/auth/email/change", { json: { newEmail: "Ben@example.com", password: PASSWORD } })).data.error, "same_email");
  const first = await b.client.req("POST", "/auth/email/change", { json: { newEmail: "first-ben@example.com", password: PASSWORD } });
  assert.equal(first.status, 200);
  const firstToken = tokenFrom(sentMail().find((m) => m.To === "first-ben@example.com"));
  const asked = await b.client.req("POST", "/auth/email/change", { json: { newEmail: "New-Ben@example.com", password: PASSWORD } });
  assert.deepEqual(asked.data, { ok: true, pendingEmail: "new-ben@example.com" });
  const toNew = sentMail().find((m) => m.To === "new-ben@example.com");
  assert.ok(toNew, "the link goes to the new address");
  assert.ok(sentMail().some((m) => m.To === "ben@example.com" && /is changing/.test(m.Subject)), "the old address is told");
  assert.equal((await signedIn(b.client)).email, "ben@example.com", "unchanged until confirmed");
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: firstToken } })).status, 400, "a newer request replaces the earlier link");
  const confirmed = await new Client().req("POST", "/auth/email/verify", { json: { token: tokenFrom(toNew) } });
  assert.deepEqual(confirmed.data, { ok: true, email: "new-ben@example.com" });
  assert.equal((await signedIn(b.client)).email, "new-ben@example.com");
  assert.equal((await signedIn(b.client)).emailVerified, true);
  assert.equal((await login("new-ben@example.com")).status, 200);
  assert.equal((await login("ben@example.com")).status, 401);
  assert.ok(sentMail().some((m) => m.To === "ben@example.com" && /email changed/.test(m.Subject)));
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: tokenFrom(toNew) } })).status, 400, "the link works once");

  // --- Deleting the account
  const gm = await signup("gm@example.com");
  const doomed = await signup("doomed@example.com");
  const D = doomed.client;
  await D.req("PUT", "/account/display-name", { json: { displayName: "Doomed" } });
  await gm.client.req("PUT", "/account/display-name", { json: { displayName: "The GM" } });
  // Their stuff: a character, a public NPC, homebrew, a public module with a file, a campaign they run.
  const mine = (await D.req("POST", "/characters", { json: character("Rook") })).data.id;
  const npc = (await D.req("POST", "/npcs?visibility=public", { json: { ...guard, id: undefined, name: "Doomed Guard" } })).data.record;
  const brew = (await D.req("POST", "/homebrew", { json: { kind: "item", entry: { name: "Doomed Gadget", effect: "Beeps." } } })).data.item;
  const list = (await D.req("POST", "/npc-lists", { json: { name: "Doomed Module", visibility: "public" } })).data.list;
  await D.req("PUT", `/npc-lists/${list.id}/npcs/${npc.id}`);
  const ownCampaign = (await D.req("POST", "/campaigns", { json: { name: "Doomed Campaign" } })).data.campaign;
  // Others' things they touch: they follow the GM's list, play in the GM's campaign with their character, and report the GM's NPC.
  const gmNpc = (await gm.client.req("POST", "/npcs?visibility=public", { json: { ...guard, id: undefined, name: "GM Boss" } })).data.record;
  const gmList = (await gm.client.req("POST", "/npc-lists", { json: { name: "GM List", visibility: "public" } })).data.list;
  assert.equal((await D.req("PUT", `/community/lists/${gmList.id}/follow`)).status, 200);
  const camp = (await gm.client.req("POST", "/campaigns", { json: { name: "GM Campaign" } })).data.campaign;
  const code = (await gm.client.req("POST", `/campaigns/${camp.id}/invite`)).data.code;
  const joined = (await D.req("POST", "/campaigns/join", { json: { code } })).data.campaign;
  assert.equal((await D.req("PUT", `/campaigns/${camp.id}/character`, { json: { characterId: mine } })).status, 200);
  assert.equal((await D.req("POST", "/reports", { json: { type: "npc", id: gmNpc.id, reason: "spam" } })).status, 201);
  // The GM made their own copy of the doomed NPC: that's the GM's, and stays.
  const gmCopy = (await gm.client.req("POST", `/npcs/${npc.id}/copy`)).data.record;

  assert.equal((await D.req("DELETE", "/auth/account", { json: { password: "wrong-pass" } })).data.error, "wrong_password");
  assert.equal(count("users", "id", doomed.id), 1);
  makeAdmin(doomed.id);
  assert.equal((await D.req("DELETE", "/auth/account", { json: { password: PASSWORD } })).data.error, "admin_account");
  sql("UPDATE users SET is_admin = 0 WHERE id = ?", doomed.id);
  const gone = await D.req("DELETE", "/auth/account", { json: { password: PASSWORD } });
  assert.equal(gone.status, 200, JSON.stringify(gone.data));
  assert.equal(await signedIn(D), null, "signed out");
  assert.equal((await login("doomed@example.com")).status, 401);
  assert.ok(sentMail().some((m) => m.To === "doomed@example.com" && /account was deleted/.test(m.Subject)));
  assert.equal(count("users", "id", doomed.id), 0);
  for (const [table, column] of [["characters", "owner_user_id"], ["npcs", "owner_user_id"], ["homebrew", "owner_user_id"], ["npc_lists", "owner_user_id"], ["campaigns", "owner_user_id"], ["campaign_members", "user_id"], ["npc_list_follows", "user_id"], ["user_sessions", "user_id"], ["password_resets", "user_id"]]) {
    assert.equal(count(table, column, doomed.id), 0, `${table} cleared`);
  }
  assert.equal(count("npc_list_items", "list_id", list.id), 0);
  assert.equal(count("campaigns", "id", ownCampaign.id), 0);
  assert.equal(count("homebrew", "id", brew.id), 0);
  const seat = (await gm.client.req("GET", `/campaigns/${camp.id}`)).data.campaign.seats.find((s) => s.id === joined.mySeatId);
  assert.ok(seat, "their seat stays, open");
  assert.equal(seat.userId ?? null, null);
  assert.equal(seat.character ?? null, null, "with their character gone");
  assert.equal(count("content_reports", "target_id", gmNpc.id), 1, "their report stays");
  assert.equal(sql("SELECT reporter_user_id FROM content_reports WHERE target_id = ?", gmNpc.id)[0].reporter_user_id, "deleted");
  assert.equal(count("npcs", "id", gmCopy.id), 1, "the GM's copy stays");

  // Accounts without a password confirm with their email.
  const nopw = await signup("nopw@example.com");
  sql("UPDATE users SET password_hash = NULL WHERE id = ?", nopw.id);
  assert.equal((await nopw.client.req("DELETE", "/auth/account", { json: { confirmEmail: "someone@example.com" } })).data.error, "confirm_email");
  assert.equal((await nopw.client.req("DELETE", "/auth/account", { json: { confirmEmail: " NoPW@example.com " } })).status, 200);
  assert.equal(count("users", "id", nopw.id), 0);
}

finish(run, "account API regression test passed");
