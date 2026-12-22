#!/usr/bin/env node
// Campaigns: an owner deleting their account hands each campaign they run to its longest-standing
// co-GM (who has room for another); a campaign with no co-GM goes.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { signup, finish, sql } = startCharacterApi("campaigns-handover");

async function run() {
  const named = async (email, name) => {
    const u = await signup(email);
    await u.client.req("PUT", "/account/display-name", { json: { displayName: name } });
    return u;
  };
  const owner = await named("owner@example.com", "Hana");
  const first = await named("first@example.com", "Ivora");
  const second = await named("second@example.com", "Junot");
  const O = owner.client;
  const kept = (await O.req("POST", "/campaigns", { json: { name: "Kept" } })).data.campaign;
  const lost = (await O.req("POST", "/campaigns", { json: { name: "Lost" } })).data.campaign;
  const code = (await O.req("POST", `/campaigns/${kept.id}/invite`)).data.code;
  for (const u of [first, second]) {
    assert.equal((await u.client.req("POST", "/campaigns/join", { json: { code } })).status, 200);
    assert.equal((await O.req("PUT", `/campaigns/${kept.id}/members/${u.id}`, { json: { role: "gm" } })).status, 200);
  }
  sql("UPDATE campaign_members SET joined_at = '2026-01-01T00:00:00+00:00' WHERE campaign_id = ? AND user_id = ?", kept.id, first.id);
  sql("UPDATE campaign_members SET joined_at = '2026-02-01T00:00:00+00:00' WHERE campaign_id = ? AND user_id = ?", kept.id, second.id);
  // A co-GM who already runs as many campaigns as an account may is passed over.
  for (let i = 0; i < 20; i++) sql("INSERT INTO campaigns (id, owner_user_id, name, state, revision, created_at, updated_at) VALUES (?, ?, ?, '{}', 1, ?, ?)", `full-${i}`, first.id, `C${i}`, "2026-01-01T00:00:00Z", "2026-01-01T00:00:00Z");
  assert.equal((await O.req("DELETE", "/auth/account", { json: { password: "Passw0rd!123" } })).status, 200);
  const after = (await second.client.req("GET", `/campaigns/${kept.id}`)).data.campaign;
  assert.deepEqual([after.isOwner, after.gms.map((g) => [g.name, g.owner])], [true, [["Junot", true], ["Ivora", false]]], "the longest-standing co-GM with room owns it now");
  assert.equal(sql("SELECT COUNT(*) AS n FROM campaigns WHERE id = ?", lost.id)[0].n, 0, "no co-GM: deleted");
  sql("DELETE FROM campaigns WHERE owner_user_id = ? AND id LIKE 'full-%'", first.id);
  // And with room, the longest-standing one gets it.
  const again = (await second.client.req("POST", "/campaigns", { json: { name: "Again" } })).data.campaign;
  const code2 = (await second.client.req("POST", `/campaigns/${again.id}/invite`)).data.code;
  const third = await named("third@example.com", "Kesta");
  for (const u of [first, third]) {
    await u.client.req("POST", "/campaigns/join", { json: { code: code2 } });
    await second.client.req("PUT", `/campaigns/${again.id}/members/${u.id}`, { json: { role: "gm" } });
  }
  // Joins in one test land in the same second; date them apart so "longest-standing" is clear.
  sql("UPDATE campaign_members SET joined_at = '2026-01-01T00:00:00+00:00' WHERE campaign_id = ? AND user_id = ?", again.id, first.id);
  sql("UPDATE campaign_members SET joined_at = '2026-02-01T00:00:00+00:00' WHERE campaign_id = ? AND user_id = ?", again.id, third.id);
  await second.client.req("DELETE", "/auth/account", { json: { password: "Passw0rd!123" } });
  assert.equal((await first.client.req("GET", `/campaigns/${again.id}`)).data.campaign.isOwner, true, "joined first, made GM first");
}

finish(run, "Campaign hand-on (owner deletes their account) regression test passed");
