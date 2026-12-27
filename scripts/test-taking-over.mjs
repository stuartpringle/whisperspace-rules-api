// What someone else mustn't be able to do: get back into an account its owner has taken back, reach a module or a character
// through a campaign they run, or make a session link's session outlive itself. Each was possible once.
import assert from "node:assert/strict";
import { createServer } from "node:http";
import { randomBytes } from "node:crypto";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const KEY = "tvk_victim";
const outside = createServer((q, s) => {
  const send = (status, body) => (s.writeHead(status, { "Content-Type": "application/json" }), s.end(JSON.stringify(body)));
  if (q.url.startsWith("/token")) return send(200, { access_token: "x" });
  if (q.url.startsWith("/userinfo")) return send(200, { sub: "g-1", email: "gwen@example.com", email_verified: true });
  if (q.headers.authorization !== `Bearer ${KEY}`) return send(401, {});
  if (q.url === "/api/v1/campaigns") return send(200, { campaigns: [{ id: 7, name: "Private table" }] });
  if (q.url === "/api/v1/campaigns/7/sessions") return send(200, { sessions: [{ id: "s", title: "T", synopsis: "PRIVATE RECAP" }] });
  return send(404, {});
});
await new Promise((r) => outside.listen(0, "127.0.0.1", r));
const away = `http://127.0.0.1:${outside.address().port}`;
const { base, Client, signup, sql, makeAdmin, resetRateLimits, sentMail, finish } = startCharacterApi("taking-over", {
  WS_TRANSCRIBINATOR_API_URL: away, WS_SECRETS_KEY: randomBytes(32).toString("base64"), MAIL_FROM: "t@example.com", WS_BUILDER_URL: "http://localhost",
  WS_OAUTH_GOOGLE_TOKEN_URL: `${away}/token`, WS_OAUTH_GOOGLE_USERINFO_URL: `${away}/userinfo`, WS_OAUTH_GOOGLE_CLIENT_ID: "a", WS_OAUTH_GOOGLE_CLIENT_SECRET: "b", WS_OAUTH_GOOGLE_REDIRECT_URI: "http://localhost/cb",
});
const PASSWORD = "Passw0rd!123";
const linkIn = (to, param) => decodeURIComponent(sentMail().filter((m) => m.To === to && m.TextBody.includes(`${param}=`)).at(-1).TextBody.match(new RegExp(`${param}=([^\\s]+)`))[1]);
const who = async (c) => (await c.req("GET", "/auth/session")).data.user?.email ?? null;
const named = async (email, displayName) => {
  const u = await signup(email);
  assert.equal((await u.client.req("PUT", "/account/display-name", { json: { displayName } })).status, 200);
  return { ...u, req: (...a) => u.client.req(...a) };
};

async function accounts() {
  // Signed up with someone else's address, a change to one's own waiting: then they sign in with Google.
  const squatter = await signup("gwen@example.com");
  await squatter.client.req("POST", "/auth/email/change", { json: { newEmail: "thief@example.com", password: PASSWORD } });
  const gwen = new Client();
  const out = await gwen.req("GET", "/auth/oauth/google", { redirect: "manual" });
  await gwen.req("GET", `/auth/oauth/google?code=1&state=${encodeURIComponent(new URL(out.headers.get("location")).searchParams.get("state"))}`, { redirect: "manual" });
  assert.equal(await who(gwen), "gwen@example.com");
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: linkIn("thief@example.com", "verify") } })).status, 400, "the waiting change went with the squatter");
  assert.equal(await who(gwen), "gwen@example.com");

  // A stolen password: the owner resets it. For each way the thief left open.
  const kai = await signup("kai@example.com");
  const thief = new Client();
  await thief.req("POST", "/auth/login", { json: { email: "kai@example.com", password: PASSWORD } });
  await thief.req("POST", "/auth/email/change", { json: { newEmail: "thief2@example.com", password: PASSWORD } });
  const approved = async () => {
    const link = (await new Client().req("POST", "/auth/link/start", { json: {} })).data;
    assert.equal((await thief.req("POST", "/auth/link/approve", { json: { code: link.code } })).status, 200);
    return () => new Client().req("POST", "/auth/link/poll", { json: { pollToken: link.pollToken } });
  };
  const expired = await approved();
  sql("UPDATE session_links SET expires_at = '2026-01-01T00:00:00+00:00' WHERE approved_user_id = ?", kai.id);
  assert.equal((await expired()).status, 410, "an approved link expires too");
  const waiting = await approved();
  const planted = (await thief.req("POST", "/integration-tokens", { json: { name: "planted" } })).data.token;
  const usesToken = (token) => new Client({ Authorization: `Bearer ${token}` }).req("GET", "/integrations/me");
  assert.equal((await usesToken(planted)).status, 200);
  const pass = (await thief.req("POST", "/auth/obr-room-capability", { json: { roomId: "room-1" } })).data.capability;
  const backups = () => new Client({ "X-WS-OBR-Room-Capability": pass }).req("GET", "/obr-room-backups?roomId=room-1");
  assert.equal((await backups()).status, 200);
  await new Client().req("POST", "/auth/password/request", { json: { email: "kai@example.com" } });
  for (let i = 0; i < 50 && !sentMail().some((m) => /reset\?token/.test(m.TextBody)); i += 1) await new Promise((r) => setTimeout(r, 50));
  assert.equal((await new Client().req("POST", "/auth/password/reset", { json: { token: linkIn("kai@example.com", "token"), newPassword: "BrandNew!234" } })).status, 200);
  assert.equal(await who(thief), null);
  assert.equal((await usesToken(planted)).status, 401, "nor does an app's token they made");
  assert.match(sentMail().filter((m) => m.To === "kai@example.com").at(-1).TextBody, /password was just reset.*connect the apps/);
  assert.equal((await backups()).status, 401, "nor a pass to a room's backups");
  assert.equal((await waiting()).status, 404, "nor does one approved before the reset work");
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: linkIn("thief2@example.com", "verify") } })).status, 400, "nor the change of address");

  // Moving to a new address closes what's waiting in the old inbox.
  const mo = await signup("mo@example.com");
  await new Client().req("POST", "/auth/password/request", { json: { email: "mo@example.com" } });
  for (let i = 0; i < 50 && !sentMail().some((m) => m.To === "mo@example.com" && /reset\?token/.test(m.TextBody)); i += 1) await new Promise((r) => setTimeout(r, 50));
  const oldReset = linkIn("mo@example.com", "token");
  await mo.client.req("POST", "/auth/email/change", { json: { newEmail: "mo2@example.com", password: PASSWORD } });
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: linkIn("mo2@example.com", "verify") } })).status, 200);
  assert.equal((await new Client().req("POST", "/auth/password/reset", { json: { token: oldReset, newPassword: "BrandNew!234" } })).status, 400);
  assert.equal(await who(mo.client), "mo2@example.com", "and leaves them signed in");

  // A changed password does the same; the owner's own apps stay connected, and the email says so.
  const bo = await signup("bo@example.com");
  const kept = (await bo.client.req("POST", "/integration-tokens", { json: { name: "Mine" } })).data.token;
  await bo.client.req("POST", "/auth/email/change", { json: { newEmail: "thief3@example.com", password: PASSWORD } });
  assert.equal((await bo.client.req("POST", "/auth/password/change", { json: { currentPassword: PASSWORD, newPassword: "BrandNew!234" } })).status, 200);
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: linkIn("thief3@example.com", "verify") } })).status, 400);
  assert.equal((await usesToken(kept)).status, 200);
  assert.match(sentMail().filter((m) => m.To === "bo@example.com").at(-1).TextBody, /Apps still connected to your account: 1\./);

  // A session link's session (a Foundry server's, say) can't make itself others.
  const link = (await new Client().req("POST", "/auth/link/start", { json: {} })).data;
  await bo.client.req("POST", "/auth/link/approve", { json: { code: link.code } });
  const foundry = new Client({ "X-WS-Session": (await new Client().req("POST", "/auth/link/poll", { json: { pollToken: link.pollToken } })).data.token });
  assert.equal(await who(foundry), "bo@example.com");
  const second = (await new Client().req("POST", "/auth/link/start", { json: {} })).data;
  for (const [path, json] of [["/auth/link/check", { code: second.code }], ["/auth/link/approve", { code: second.code }], ["/integration-tokens", { name: "x" }]]) {
    const r = await foundry.req("POST", path, { json });
    assert.deepEqual([path, r.status, r.data.error], [path, 403, "browser_session_required"]);
  }

  // Another site can't sign its visitors in to an account of its choosing.
  for (const path of ["login", "signup"]) {
    const r = await fetch(`${base}/auth/${path}`, { method: "POST", headers: { Origin: "https://evil.example", "Content-Type": "text/plain" }, body: JSON.stringify({ email: "bo@example.com", password: "BrandNew!234" }) });
    assert.deepEqual([path, r.status, r.headers.get("set-cookie")], [path, 403, null]);
  }
}

async function campaigns() {
  resetRateLimits();
  const author = await named("author@example.com", "Author"),
    holder = await named("holder@example.com", "Holder"),
    mallory = await named("mallory@example.com", "Mallory"),
    alt = await named("alt@example.com", "Alty");
  makeAdmin(author.id);
  const list = (await author.req("POST", "/npc-lists", { json: { name: "Paid", visibility: "public" } })).data.list.id;
  await author.req("PUT", `/npc-lists/${list}/official/weapon:x`);
  const lore = [{ id: "l", name: "GM only", text: "SECRET LORE", shown: false }];
  assert.equal((await author.req("PUT", `/npc-lists/${list}/module`, { json: { sections: [], lore } })).status, 200);
  await author.req("POST", `/npc-lists/${list}/versions`, { json: { changelog: "First" } });
  assert.equal((await author.req("PUT", `/npc-lists/${list}/product`, { json: { offered: true } })).status, 200);
  await author.req("POST", `/npc-lists/${list}/holders`, { json: { displayName: "Holder" } });

  // A module put in by someone who hasn't got it stays shut, whoever they then make a GM.
  const camp = (await mallory.req("POST", "/campaigns", { json: { name: "Trap" } })).data.campaign.id;
  const at = `/campaigns/${camp}`;
  const seen = async (u) => (await u.req("GET", at)).data.campaign;
  await mallory.req("POST", `${at}/progress`, { json: { listId: list } });
  const invite = (await mallory.req("POST", `${at}/invite`)).data.code;
  await holder.req("POST", "/campaigns/join", { json: { code: invite } });
  const record = { id: "11111111-2222-4333-8444-555555555555", version: 1, createdAt: "2026-12-27T00:00:00Z", updatedAt: "2026-12-27T00:00:00Z", name: "Private", notes: "PRIVATE NOTES", attributes: { phys: 1, ref: 1, soc: 0, ment: 0 }, skills: {} };
  const character = await holder.req("POST", "/characters", { json: record });
  assert.equal(character.status, 201, JSON.stringify(character.data));
  assert.equal((await holder.req("PUT", `${at}/character`, { json: { characterId: character.data.id } })).status, 200);
  assert.equal((await mallory.req("PUT", `${at}/members/${holder.id}`, { json: { role: "gm" } })).status, 200);
  assert.deepEqual((await seen(mallory)).moduleLore, []);
  assert.deepEqual((await seen(holder)).moduleLore, []);
  const forged = (await seen(mallory)).state;
  await mallory.req("PUT", at, { json: { state: { ...forged, modules: forged.modules.map((m) => ({ ...m, by: holder.id })) } } });
  assert.deepEqual((await seen(mallory)).moduleLore, [], "saying the holder brought it in changes nothing");

  // Nor does making them a GM hand over their character: not as a pregen, nor through the seat they left.
  const now = await seen(mallory);
  assert.deepEqual(now.seats.map((s) => s.character), [null], "it left the seat with them");
  assert.deepEqual((await mallory.req("PUT", at, { json: { state: { ...now.state, pregens: [character.data.id] } } })).data.campaign.state.pregens, []);
  assert.equal((await mallory.req("PUT", `${at}/seats/${now.seats[0].id}`, { json: { characterId: character.data.id } })).status, 404);
  await alt.req("POST", "/campaigns/join", { json: { code: invite, seatId: now.seats[0].id } });
  assert.equal((await alt.req("PUT", `${at}/character`, { json: { pregenId: character.data.id } })).status, 404);

  // The holder running it there is another matter: now it's theirs that's shown, to the table.
  await holder.req("POST", `${at}/progress`, { json: { listId: list } });
  assert.match(JSON.stringify((await seen(mallory)).moduleLore), /SECRET LORE/);
  assert.doesNotMatch(JSON.stringify((await seen(alt)).moduleLore), /SECRET LORE/, "players still hear only what's shown");

  // Recaps are fetched with the key of whoever linked them: a new campaign can't come linked.
  const token = (await holder.req("POST", "/integration-tokens", { json: { name: "T" } })).data.token;
  assert.equal((await new Client({ Authorization: `Bearer ${token}` }).req("PUT", "/integrations/transcribinator", { json: { readKey: KEY } })).status, 200);
  const copy = (await mallory.req("POST", "/campaigns", { json: { name: "Forged", state: { transcribinator: { campaignId: "7", name: "x", by: holder.id } } } })).data.campaign;
  assert.equal(copy.state.transcribinator, undefined);
  assert.doesNotMatch(JSON.stringify((await mallory.req("GET", `/campaigns/${copy.id}/recaps`)).data), /PRIVATE/);
  // One that came linked before that was so reads nothing either: the key's owner isn't a GM there.
  const inDb = (id, change) => {
    const state = JSON.parse(sql("SELECT state FROM campaigns WHERE id = ?", id)[0].state);
    change(state);
    sql("UPDATE campaigns SET state = ? WHERE id = ?", JSON.stringify(state), id);
  };
  inDb(copy.id, (s) => (s.transcribinator = { campaignId: "7", name: "x", by: holder.id }));
  assert.deepEqual((await mallory.req("GET", `/campaigns/${copy.id}/recaps`)).data.status, "relink");

  // Nor does handing them the campaign open what they have in it: neither what the old owner put in, nor what somebody since
  // gone did, nor (as campaigns were before it was kept) what nobody is down for.
  const town = (await holder.req("POST", "/npc-lists", { json: { name: "Holder's town" } })).data.list.id;
  assert.equal((await holder.req("PUT", `/npc-lists/${town}/module`, { json: { sections: [], place: { kind: "town" }, lore } })).status, 200);
  const both = { modules: [{ listId: list }], places: [{ listId: town, added: true }] };
  for (const how of ["the owner's", "somebody's since gone", "nobody's"]) {
    resetRateLimits();
    const c = (await mallory.req("POST", "/campaigns", { json: { name: how, ...(how === "somebody's since gone" ? {} : { state: both }) } })).data.campaign.id;
    const path = `/campaigns/${c}`;
    const code = (await mallory.req("POST", `${path}/invite`)).data.code;
    const cogm = async (u) => {
      await u.req("POST", "/campaigns/join", { json: { code } });
      assert.equal((await mallory.req("PUT", `${path}/members/${u.id}`, { json: { role: "gm" } })).status, 200);
    };
    if (how === "somebody's since gone") {
      await cogm(alt);
      assert.equal((await alt.req("PUT", path, { json: { state: { ...(await alt.req("GET", path)).data.campaign.state, ...both } } })).status, 200);
      assert.equal((await mallory.req("DELETE", `${path}/members/${alt.id}`)).status, 200);
    }
    if (how === "nobody's") inDb(c, (s) => [...s.modules, ...s.places].forEach((e) => delete e.by));
    await cogm(holder);
    assert.equal((await mallory.req("POST", `${path}/transfer`, { json: { userId: holder.id } })).status, 200);
    const now = (await mallory.req("GET", path)).data.campaign;
    assert.equal(now.gm.userId, holder.id);
    assert.doesNotMatch(JSON.stringify(now), /SECRET LORE/, how);
    // A place nobody here can open isn't listed as added (there'd be nothing to remove). The holder adding it is another matter.
    assert.deepEqual(now.state.places, [], how);
    const theirs = (await holder.req("GET", path)).data.campaign;
    await holder.req("PUT", path, { json: { name: "Renamed" } });
    assert.doesNotMatch(JSON.stringify((await mallory.req("GET", path)).data.campaign), /SECRET LORE/, `${how}: nor does renaming it`);
    await holder.req("PUT", path, { json: { state: { ...theirs.state, quests: [{ title: "Something else" }] } } });
    assert.doesNotMatch(JSON.stringify((await mallory.req("GET", path)).data.campaign), /SECRET LORE/, `${how}: saving something else opens nothing`);
    await holder.req("PUT", path, { json: { state: { ...theirs.state, places: both.places } } });
    assert.match(JSON.stringify((await mallory.req("GET", path)).data.campaign.places), /SECRET LORE/, how);
  }

  // A co-GM's own place from before it was kept who added one: the owner can't open it, so it can be added again, by them.
  const old = (await mallory.req("POST", "/campaigns", { json: { name: "Old" } })).data.campaign.id;
  const code = (await mallory.req("POST", `/campaigns/${old}/invite`)).data.code;
  await alt.req("POST", "/campaigns/join", { json: { code } });
  await mallory.req("PUT", `/campaigns/${old}/members/${alt.id}`, { json: { role: "gm" } });
  const own = (await alt.req("POST", "/npc-lists", { json: { name: "Alty's town" } })).data.list.id;
  assert.equal((await alt.req("PUT", `/npc-lists/${own}/module`, { json: { sections: [], place: { kind: "town" } } })).status, 200);
  inDb(old, (s) => (s.places = [{ listId: own, shown: true, added: true }]));
  const was = (await alt.req("GET", `/campaigns/${old}`)).data.campaign;
  assert.deepEqual([was.places, was.state.places], [[], [{ listId: own, shown: true, added: false }]]);
  const again = (await alt.req("PUT", `/campaigns/${old}`, { json: { state: { ...was.state, places: [{ listId: own, shown: true, added: true }] } } })).data.campaign;
  assert.deepEqual(again.places.map((p) => p.name), ["Alty's town"]);
  assert.deepEqual((await mallory.req("GET", `/campaigns/${old}`)).data.campaign.places.map((p) => p.name), ["Alty's town"]);
}

async function content() {
  resetRateLimits();
  const owner = await named("owner@example.com", "Owner"),
    other = await named("other@example.com", "Other");
  // An encounter's notes on an NPC since deleted: someone else's public NPC with its id doesn't uncover them.
  const npc = (await owner.req("POST", "/npcs", { json: { name: "N", tier: 1, type: "human", competencies: {}, attacks: [], armour: [], specials: [], tags: [], notes: "GM NOTES" } })).data.record;
  const encounter = (await owner.req("POST", "/homebrew?visibility=public", { json: { kind: "encounter", entry: { name: "E", groups: [{ npc: { id: npc.id, record: npc }, count: 1 }] } } })).data.item.id;
  await owner.req("DELETE", `/npcs/${npc.id}`);
  assert.equal((await other.req("POST", "/npcs?visibility=public", { json: { ...npc, notes: "" } })).status, 201);
  assert.equal((await other.req("GET", `/homebrew/${encounter}`)).data.item.entry.groups[0].npc.record.notes, undefined);
  // One built from someone else's public NPC keeps the notes that NPC shows anyway.
  const theirs = (await other.req("POST", "/npcs?visibility=public", { json: { name: "P", tier: 1, type: "human", competencies: {}, attacks: [], armour: [], specials: [], tags: [], notes: "PUBLIC NOTES" } })).data.record;
  const built = (await owner.req("POST", "/homebrew?visibility=public", { json: { kind: "encounter", entry: { name: "E2", groups: [{ npc: { id: theirs.id, record: theirs }, count: 1 }, { npc: { id: theirs.id, record: { ...theirs, notes: "MY OWN" } }, count: 1 }] } } })).data.item.id;
  assert.deepEqual((await other.req("GET", `/homebrew/${built}`)).data.item.entry.groups.map((g) => g.npc.record.notes), ["PUBLIC NOTES", undefined]);

  // Thousands of made-up pictures in a module don't each search the database when it goes.
  const list = (await other.req("POST", "/npc-lists", { json: { name: "x" } })).data.list.id;
  const refs = Array.from({ length: 15_000 }, () => `/npc-media/${randomBytes(16).toString("hex")}.webp`);
  const blocks = Array.from({ length: Math.ceil(refs.length / 80) }, (_, i) => ({ type: "text", text: refs.slice(i * 80, i * 80 + 80).join("") }));
  assert.equal((await other.req("PUT", `/npc-lists/${list}/module`, { json: { sections: [{ title: "s", blocks }] } })).status, 200);
  const began = Date.now();
  assert.equal((await other.req("DELETE", `/npc-lists/${list}`)).status, 200);
  assert.ok(Date.now() - began < 1500, `took ${Date.now() - began} ms`);
}

finish(async () => {
  try {
    await accounts();
    await campaigns();
    await content();
  } finally {
    outside.close();
  }
}, "taking over accounts, modules and characters");
