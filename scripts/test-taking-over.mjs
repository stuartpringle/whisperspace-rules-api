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
  await new Client().req("POST", "/auth/password/request", { json: { email: "kai@example.com" } });
  for (let i = 0; i < 50 && !sentMail().some((m) => /reset\?token/.test(m.TextBody)); i += 1) await new Promise((r) => setTimeout(r, 50));
  assert.equal((await new Client().req("POST", "/auth/password/reset", { json: { token: linkIn("kai@example.com", "token"), newPassword: "BrandNew!234" } })).status, 200);
  assert.equal(await who(thief), null);
  assert.equal((await waiting()).status, 404, "nor does one approved before the reset work");
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: linkIn("thief2@example.com", "verify") } })).status, 400, "nor the change of address");

  // A changed password does the same.
  const bo = await signup("bo@example.com");
  await bo.client.req("POST", "/auth/email/change", { json: { newEmail: "thief3@example.com", password: PASSWORD } });
  assert.equal((await bo.client.req("POST", "/auth/password/change", { json: { currentPassword: PASSWORD, newPassword: "BrandNew!234" } })).status, 200);
  assert.equal((await new Client().req("POST", "/auth/email/verify", { json: { token: linkIn("thief3@example.com", "verify") } })).status, 400);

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
