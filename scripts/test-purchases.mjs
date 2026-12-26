#!/usr/bin/env node
// Buying a locked module or the supporter unlock (purchases.php), against a stand-in for Stripe: paid opens it, a refund or a
// lost dispute takes back what that purchase gave, and late, repeated, unsigned or out-of-order messages do no harm. Throwaway database.
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { createServer } from "node:http";
import { startCharacterApi } from "./lib/character-api-test.mjs";

// ---- the stand-in ----
const sessions = new Map(); // id -> { params, status, payment_status, intent, charge, disputes }
const calls = [];
let down = false;
let slowly = 0;
let refuses = false;
let loses = false;
const stripe = createServer((req, res) => {
  let body = "";
  req.on("data", (d) => (body += d));
  req.on("end", () => {
    const url = new URL(req.url, "http://x");
    const params = Object.fromEntries(new URLSearchParams(body));
    calls.push({ method: req.method, path: url.pathname, params, headers: req.headers });
    const say = (status, data) => { res.writeHead(status, { "Content-Type": "application/json" }); res.end(JSON.stringify(data)); };
    if (down) return say(500, { error: { type: "api_error" } });
    if (!["Bearer sk_test_standin", "Bearer rk_live_standin"].includes(req.headers.authorization)) return say(401, { error: { type: "auth" } });
    const view = (s) => ({ id: s.id, object: "checkout.session", status: s.status, payment_status: s.payment_status, client_secret: `${s.id}_secret`, payment_intent: s.intent ? { id: s.intent, status: s.intentStatus ?? "succeeded", latest_charge: s.charge } : null });
    const [, , a, b, id, verb] = url.pathname.split("/");
    if (a === "checkout" && b === "sessions" && !id) {
      const s = { id: `cs_test_${sessions.size + 1}`, params, status: "open", payment_status: "unpaid", intent: null, charge: null, disputes: [] };
      sessions.set(s.id, s);
      return void setTimeout(() => say(200, view(s)), slowly);
    }
    const s = sessions.get(id);
    if (a === "checkout" && s && verb === "expire") {
      if (s.status !== "open") return say(400, { error: { type: "invalid_request_error" } });
      s.status = "expired";
      return say(200, view(s));
    }
    if (a === "checkout" && s) return say(200, view(s));
    if (a === "refunds" && req.method === "POST") {
      const s = [...sessions.values()].find((x) => x.intent === params.payment_intent);
      if (!s || s.charge.refunded) return say(400, { error: { type: "invalid_request_error", code: "charge_already_refunded" } });
      if (refuses) return say(400, { error: { type: "invalid_request_error", code: "charge_disputed" } });
      s.charge.refunded = true;
      // The answer lost on its way back: the refund was made all the same.
      return loses ? void req.socket.destroy() : say(200, { id: "re_1", object: "refund", status: "succeeded" });
    }
    if (a === "disputes") return say(200, { data: [...sessions.values()].find((x) => x.intent === url.searchParams.get("payment_intent"))?.disputes ?? [] });
    say(404, { error: { type: "invalid_request_error" } });
  });
});
await new Promise((r) => stripe.listen(0, "127.0.0.1", r));
stripe.unref();
const pay = (s) => Object.assign(s, { status: "complete", payment_status: "paid", intent: `pi_${s.id}`, charge: { id: `ch_${s.id}`, refunded: false, disputed: false } });

const SECRET = "whsec_standin";
const { Client, base, signup, finish, resetRateLimits, makeAdmin, sql, sentMail } = startCharacterApi("purchases", {
  WS_STRIPE_TEST_SECRET_KEY: "sk_test_standin", WS_STRIPE_TEST_PUBLISHABLE_KEY: "pk_test_standin", WS_STRIPE_TEST_WEBHOOK_SECRET: SECRET,
  MAIL_FROM: "test@example.com", MODERATION_ALERT_EMAIL: "alerts@example.com",
  // On MySQL (test-on-mysql.sh, as live), requests really at once.
  ...(process.env.WS_TEST_DB_DRIVER === "mysql" ? { PHP_CLI_SERVER_WORKERS: "6" } : {}),
  WS_STRIPE_API_BASE: `http://127.0.0.1:${stripe.address().port}`, WS_BUILDER_URL: "https://builder.example",
});

async function run() {
  const people = {};
  for (const name of ["Ada", "Bodie", "Cass", "Dee"]) {
    people[name] = await signup(`${name.toLowerCase()}@example.com`);
    assert.equal((await people[name].client.req("PUT", "/account/display-name", { json: { displayName: name } })).status, 200);
  }
  // Test mode is for admins: Cass stays an ordinary account.
  for (const name of ["Ada", "Bodie", "Dee"]) makeAdmin(people[name].id);
  const [A, B, C, D, guest] = [...Object.values(people).map((p) => p.client), new Client()];
  const ok = (r, status = 200) => (assert.equal(r.status, status, JSON.stringify(r.data).slice(0, 400)), r.data);
  const refused = (r, status, error) => assert.deepEqual([r.status, r.data?.error], [status, error], JSON.stringify(r.data).slice(0, 300));
  const session = (p) => sessions.get(sql("SELECT session_id FROM purchases WHERE id = ?", p.id)[0].session_id);
  const look = async (who, p) => ok(await who.req("GET", `/purchases/${p.id}`)).purchase.status;
  /** Stripe's message about something, as it signs it. */
  const tell = async (object, { at = Math.floor(Date.now() / 1000), secret = SECRET, header } = {}) => {
    const body = JSON.stringify({ id: "evt_1", type: "whatever", data: { object } });
    const signature = createHmac("sha256", secret).update(`${at}.${body}`).digest("hex");
    const r = await fetch(`${base}/stripe/webhook`, { method: "POST", body, headers: { "Stripe-Signature": header ?? `t=${at},v0=nope,v1=${signature},payload=x` } });
    return { status: r.status, data: await r.json() };
  };

  const npc = ok(await A.req("POST", "/npcs?visibility=public", { json: { id: crypto.randomUUID(), version: 1, name: "Barkeep", tier: 1, type: "human", competencies: {}, attacks: [], armour: [], specials: [], createdAt: "2026-12-25T00:00:00Z", updatedAt: "2026-12-25T00:00:00Z" } }), 201).record;
  const id = ok(await A.req("POST", "/npc-lists", { json: { name: "The Long Dark", visibility: "public" } }), 201).list.id;
  ok(await A.req("PUT", `/npc-lists/${id}/npcs/${npc.id}`));
  ok(await A.req("PUT", `/npc-lists/${id}/module`, { json: { blurb: "A quiet station.", synopsis: "SECRET", sections: [{ id: "s1", title: "Docking", blocks: [] }] } }));
  ok(await A.req("POST", `/npc-lists/${id}/versions`, { json: { changelog: "First" } }), 201);
  const product = (json) => A.req("PUT", `/npc-lists/${id}/product`, { json });
  const buy = (who, json = {}) => who.req("POST", "/purchases", { json: { item: "module", listId: id, currency: "usd", ...json } });
  const has = (userId) => sql("SELECT how, via FROM entitlements WHERE user_id = ? AND list_id = ? AND revoked_at IS NULL", userId, id)[0] ?? null;

  // ---- a price: both currencies or none ----
  ok(await product({}));
  refused(await buy(B), 409, "not_for_sale");
  for (const price of [{ usd: 1500 }, { usd: 15.5, cad: 2000 }, { usd: 99, cad: 2000 }, { usd: 1500, cad: 50001 }, { usd: "1500", cad: 2000 }, 15]) refused(await product({ price }), 400, "invalid_price");
  assert.deepEqual(ok(await product({ price: { usd: 1500, cad: 2000 } })).product.price, { usd: 1500, cad: 2000 });
  assert.deepEqual(ok(await product({ sample: ["s1"] })).product.price, { usd: 1500, cad: 2000 }, "kept when something else changes");
  const priceFor = async (who) => ok(await who.req("GET", `/community/lists/${id}`)).list.product.price;
  // Test cards are public knowledge: in test mode only admins see a price or can buy.
  assert.deepEqual([await priceFor(guest), await priceFor(C), await priceFor(B)], [undefined, undefined, { usd: 1500, cad: 2000 }]);
  assert.deepEqual([ok(await guest.req("GET", "/purchases")).mode, ok(await C.req("GET", "/purchases")).publishableKey], [null, null]);
  refused(await buy(C), 403, "payments_closed");
  refused(await C.req("POST", "/purchases", { json: { item: "supporter", currency: "cad" } }), 403, "payments_closed");
  refused(await buy(guest), 401, "unauthenticated");
  const shop = ok(await B.req("GET", "/purchases"));
  assert.deepEqual([shop.mode, shop.publishableKey, shop.supporter, shop.items], ["test", "pk_test_standin", { price: { usd: 1500, cad: 2000 }, have: false }, []]);
  assert.doesNotMatch(JSON.stringify(shop), /sk_test/);
  assert.equal(ok(await B.req("GET", "/purchases", { headers: { "CF-IPCountry": "CA" } })).currency, "cad");

  // ---- buying: the price is ours, whatever the page says ----
  refused(await buy(B, { currency: "eur" }), 400, "invalid_currency");
  refused(await buy(B, { item: "other" }), 400, "invalid_item");
  const first = ok(await buy(B, { currency: "cad", amount: 1, price: { cad: 1 } }), 201);
  assert.deepEqual([first.purchase.amount, first.purchase.currency, first.purchase.status, first.purchase.test, first.clientSecret], [2000, "cad", "open", true, "cs_test_1_secret"]);
  const asked = calls.at(-1);
  assert.deepEqual(
    [asked.params["line_items[0][price_data][unit_amount]"], asked.params["line_items[0][price_data][currency]"], asked.params["line_items[0][price_data][tax_behavior]"], asked.params["managed_payments[enabled]"], asked.params.customer_email, asked.params["metadata[purchase]"], asked.params.return_url, asked.headers["idempotency-key"]],
    ["2000", "cad", "inclusive", "true", "bodie@example.com", first.purchase.id, `https://builder.example/buy/${id}?purchase=${first.purchase.id}`, first.purchase.id],
  );
  assert.equal(await look(B, first.purchase), "open");
  assert.equal(has(people.Bodie.id), null, "nothing until it's paid");
  refused(await D.req("GET", `/purchases/${first.purchase.id}`), 404, "not_found");

  // ---- one try at a time: the last is closed, so it can't be paid twice ----
  const second = ok(await buy(B), 201);
  assert.equal(session(first.purchase).status, "expired");
  assert.equal(await look(B, first.purchase), "expired");
  // Three presses at once, with Stripe slow to answer: one form left that can be paid.
  slowly = 400;
  // (A moment apart: PHP's test server hands requests that arrive together to one worker, which takes them in turn.)
  const presses = (await Promise.all([0, 100, 200].map((ms) => new Promise((go) => setTimeout(go, ms)).then(() => buy(B))))).map((r) => ok(r, 201).purchase);
  slowly = 0;
  const payable = () => [first.purchase, second.purchase, ...presses].filter((p) => session(p).status === "open");
  assert.equal(payable().length, 1, "never two that could both be paid");
  second.purchase = payable()[0];
  // Paid in another tab, unknown to us, then Buy pressed again.
  pay(session(second.purchase));
  refused(await buy(B), 409, "already_have");
  assert.deepEqual(has(people.Bodie.id), { how: "bought", via: second.purchase.id });
  assert.ok(ok(await B.req("GET", "/npc-lists")).following.some((l) => l.id === id), "it's in their Modules");
  refused(await buy(B), 409, "already_have");
  assert.deepEqual(ok(await B.req("GET", "/purchases")).items.map((p) => [p.title, p.status, p.amount]), [["The Long Dark", "paid", 1500]]);
  assert.deepEqual(ok(await A.req("GET", `/npc-lists/${id}/product`)).sales, [{ currency: "usd", test: true, count: 1, amount: 1500 }]);

  // ---- Stripe's messages: signed, recent, and only ever "look again" ----
  const s2 = session(second.purchase);
  const charge = { object: "charge", id: s2.charge.id, payment_intent: s2.intent };
  s2.charge.refunded = true;
  refused(await tell(charge, { secret: "whsec_other" }), 400, "invalid_signature");
  refused(await tell(charge, { at: Math.floor(Date.now() / 1000) - 400 }), 400, "invalid_signature");
  for (const header of ["", "t=1", "v1=abc", `t=${Math.floor(Date.now() / 1000)},v1=`]) refused(await tell(charge, { header }), 400, "invalid_signature");
  assert.ok(has(people.Bodie.id));
  down = true;
  refused(await tell(charge), 503, "try_again");
  down = false;
  ok(await tell(charge));
  assert.equal(has(people.Bodie.id), null, "refunded: taken back");
  assert.ok(!ok(await B.req("GET", "/npc-lists")).following.some((l) => l.id === id));
  ok(await tell(charge));
  // An answer from before the refund, arriving after it.
  s2.charge.refunded = false;
  ok(await tell({ object: "checkout.session", id: s2.id }));
  assert.equal(has(people.Bodie.id), null, "a late message gives nothing back");
  assert.deepEqual(ok(await tell({ object: "charge", payment_intent: "pi_someone_elses" })), { ok: true, ours: false });
  assert.deepEqual(ok(await tell({ object: "checkout.session", id: "cs_unknown" })), { ok: true, ours: false });

  // Bought again after the refund; this time the message gets here before they come back.
  const third = ok(await buy(B), 201).purchase;
  pay(session(third));
  ok(await tell({ object: "checkout.session", id: session(third).id }));
  ok(await tell({ object: "checkout.session", id: session(third).id }));
  assert.deepEqual([has(people.Bodie.id)?.via, await look(B, third)], [third.id, "paid"]);
  // Money taken but not here yet (a slow way of paying) opens nothing.
  const slow = ok(await buy(D), 201).purchase;
  Object.assign(session(slow), { status: "complete", payment_status: "unpaid", intent: "pi_slow", intentStatus: "processing" });
  ok(await tell({ object: "checkout.session", id: session(slow).id }));
  assert.equal(has(people.Dee.id), null);
  refused(await buy(D), 409, "payment_pending");
  // Days later it's still on its way: the module can't be deleted, though nobody else has it.
  sql("UPDATE purchases SET created_at = '2026-01-01T00:00:00+00:00' WHERE id = ?", slow.id);
  sql("UPDATE entitlements SET revoked_at = 'later' WHERE revoked_at IS NULL");
  refused(await A.req("DELETE", `/npc-lists/${id}`), 409, "module_held");
  sql("UPDATE entitlements SET revoked_at = NULL WHERE revoked_at = 'later'");
  session(slow).intentStatus = "requires_payment_method";
  ok(await tell({ object: "checkout.session", id: session(slow).id }));
  assert.equal(await look(D, slow), "expired", "it failed: they can try again");
  session(slow).intentStatus = "succeeded";
  pay(session(slow));
  ok(await tell({ object: "checkout.session", id: session(slow).id }));
  assert.ok(has(people.Dee.id));

  // ---- a dispute: nothing changes until it's lost ----
  const s4 = session(slow);
  s4.charge.disputed = true;
  s4.disputes = [{ status: "needs_response" }];
  ok(await tell({ object: "dispute", payment_intent: s4.intent }));
  assert.ok(has(people.Dee.id));
  s4.disputes = [{ status: "lost" }];
  ok(await tell({ object: "dispute", payment_intent: s4.intent }));
  assert.equal(has(people.Dee.id), null);

  // ---- a refund takes back only what the purchase gave ----
  const fourth = ok(await buy(D), 201).purchase;
  ok(await A.req("POST", `/npc-lists/${id}/holders`, { json: { displayName: "Dee" } }));
  pay(session(fourth));
  assert.equal(await look(D, fourth), "paid");
  session(fourth).charge.refunded = true;
  ok(await tell({ object: "charge", payment_intent: session(fourth).intent }));
  assert.equal(has(people.Dee.id).how, "gift", "let in by hand while the form was open: they keep that");
  resetRateLimits();

  // ---- the supporter unlock ----
  const supporter = async (who) => ok(await who.req("GET", "/purchases")).supporter.have;
  // Characters: 10 on a free account, 30 for a supporter; over the limit after a refund, they keep what they have.
  const slots = async (who) => ok(await who.req("GET", "/auth/session")).user.characterLimit;
  const add = (who) => who.req("POST", "/characters", { json: { id: crypto.randomUUID(), name: "Vey", attributes: { phys: 1, ref: 1, soc: 1, ment: 1 }, skills: {}, createdAt: "2026-12-25T00:00:00Z", updatedAt: "2026-12-25T00:00:00Z", version: 1 } });
  assert.equal(await slots(D), 10);
  for (let i = 0; i < 10; i++) ok(await add(D), 201);
  const full = await add(D);
  refused(full, 409, "character_limit");
  assert.match(full.data.details.message, /holds 10: .*Supporters can have 30/);
  const up = ok(await D.req("POST", "/purchases", { json: { item: "supporter", currency: "cad" } }), 201).purchase;
  assert.deepEqual([up.amount, up.title, await supporter(D)], [2000, "Whisperspace supporter", false]);
  pay(session(up));
  assert.equal(await look(D, up), "paid");
  assert.deepEqual([await supporter(D), await slots(D)], [true, 30]);
  ok(await add(D), 201);
  refused(await D.req("POST", "/purchases", { json: { item: "supporter", currency: "cad" } }), 409, "already_have");
  session(up).charge.refunded = true;
  ok(await tell({ object: "charge", payment_intent: session(up).intent }));
  assert.deepEqual([await supporter(D), await slots(D), ok(await D.req("GET", "/characters")).length], [false, 10, 11]);
  refused(await add(D), 409, "character_limit");
  resetRateLimits();
  const again = ok(await D.req("POST", "/purchases", { json: { item: "supporter", currency: "usd" } }), 201).purchase;
  sql("INSERT INTO user_supporters (user_id, since, source) VALUES (?, ?, ?)", people.Dee.id, "2026-12-01T00:00:00+00:00", "backer");
  pay(session(again));
  assert.equal(await look(D, again), "paid");
  session(again).charge.refunded = true;
  ok(await tell({ object: "charge", payment_intent: session(again).intent }));
  assert.equal(await supporter(D), true, "a backer's stays");

  // ---- not while someone's paying; not when it's withdrawn; not when Stripe is down ----
  sql("DELETE FROM entitlements WHERE user_id = ?", people.Dee.id);
  const fifth = ok(await buy(D), 201).purchase;
  sql("UPDATE entitlements SET revoked_at = 'x'");
  refused(await A.req("DELETE", `/npc-lists/${id}`), 409, "module_held");
  ok(await product({ offered: false }));
  refused(await buy(B), 409, "not_for_sale");
  pay(session(fifth));
  assert.equal(await look(D, fifth), "paid", "a form already open is honoured");
  ok(await product({ offered: true }));
  sql("DELETE FROM entitlements WHERE user_id = ?", people.Bodie.id);
  sql("UPDATE purchases SET status = 'refunded' WHERE user_id = ?", people.Bodie.id);
  const before = sql("SELECT COUNT(*) AS n FROM purchases")[0].n;
  down = true;
  refused(await buy(B), 502, "payments_unavailable");
  down = false;
  assert.equal(sql("SELECT COUNT(*) AS n FROM purchases")[0].n, before, "and nothing is left behind");
  ok(await product({ price: null }));
  refused(await buy(B), 409, "not_for_sale");

  // ---- the buyer's own refund: all of it, for 14 days, each purchase on its own ----
  resetRateLimits();
  sql("DELETE FROM entitlements");
  sql("DELETE FROM purchases");
  sql("DELETE FROM user_supporters");
  ok(await product({ price: { usd: 1500, cad: 2000 }, offered: true }));
  const refund = (who, p, json = {}) => who.req("POST", `/purchases/${p.id}/refund`, { json });
  const paidFor = async (who, json) => { const p = ok(await buy(who, json), 201).purchase; pay(session(p)); return ok(await who.req("GET", `/purchases/${p.id}`)).purchase; };
  const until = async (who, p) => ok(await who.req("GET", "/purchases")).items.find((x) => x.id === p.id).refundUntil;
  const refundsAsked = () => calls.filter((c) => c.path === "/v1/refunds").length;
  const r1 = await paidFor(B);
  assert.equal(Date.parse(r1.refundUntil) - Date.parse(r1.paidAt), 14 * 86400e3);
  assert.equal(await until(B, r1), r1.refundUntil);
  refused(await refund(D, r1), 404, "not_found");
  refused(await refund(guest, r1), 401, "unauthenticated");
  assert.equal((await fetch(`${base}/purchases/${r1.id}/refund`, { method: "POST", headers: { Cookie: [...B.cookies].map(([k, v]) => `${k}=${v}`).join("; ") } })).status, 403, "not without the CSRF token");
  refused(await refund(B, r1, { note: "x".repeat(2001) }), 400, "invalid_note");
  refused(await refund(B, r1, { note: ["x"] }), 400, "invalid_note");
  const open = ok(await D.req("POST", "/purchases", { json: { item: "supporter", currency: "usd" } }), 201).purchase;
  refused(await refund(D, open), 409, "refund_by_email");
  assert.equal(refundsAsked(), 0, "none of those reached Stripe");
  down = true;
  refused(await refund(B, r1), 502, "payments_unavailable");
  down = false;
  refuses = true;
  refused(await refund(B, r1), 502, "refund_failed");
  refuses = false;
  assert.ok(has(people.Bodie.id), "still theirs while it isn't refunded");
  const mails = sentMail().length;
  const back = ok(await refund(B, r1, { note: "  Too scary <b>for me</b>  " })).purchase;
  assert.deepEqual([back.status, back.refundUntil, has(people.Bodie.id)], ["refunded", null, null]);
  assert.deepEqual([calls.filter((c) => c.path === "/v1/refunds").at(-1).params], [{ payment_intent: session(r1).intent, reason: "requested_by_customer", "metadata[purchase]": r1.id }], "all of it: no amount");
  const told = sentMail().slice(mails);
  assert.deepEqual(told.map((m) => m.To), ["alerts@example.com"]);
  assert.match(JSON.stringify(told[0]), /Too scary/);
  assert.doesNotMatch(JSON.stringify(told[0]), /bodie@example\.com/);
  // Pressed again: nothing more happens.
  const asked2 = refundsAsked();
  assert.equal(ok(await refund(B, r1)).purchase.status, "refunded");
  assert.equal(refundsAsked(), asked2);
  // Bought again: a new purchase with its own 14 days. The old one, refunded, does nothing to it.
  const again1 = await paidFor(B);
  assert.equal(await until(B, again1), again1.refundUntil);
  assert.equal(await until(B, r1), null);
  const asked3 = refundsAsked();
  assert.equal(ok(await refund(B, r1)).purchase.status, "refunded");
  assert.deepEqual([refundsAsked(), has(people.Bodie.id)?.via, await look(B, again1)], [asked3, again1.id, "paid"], "the old one can't be refunded twice, nor touch the new one");
  assert.equal(ok(await refund(B, again1)).purchase.status, "refunded");
  assert.equal(has(people.Bodie.id), null);
  const r2 = await paidFor(B);
  // Something else has its own; the answer lost on the way, it's still refunded, with no note and no email.
  const up2 = ok(await B.req("POST", "/purchases", { json: { item: "supporter", currency: "cad" } }), 201).purchase;
  pay(session(up2));
  assert.equal(await look(B, up2), "paid");
  assert.equal(await supporter(B), true);
  loses = true;
  assert.equal(ok(await refund(B, up2)).purchase.status, "refunded");
  loses = false;
  assert.deepEqual([await supporter(B), sentMail().length], [false, mails + 1]);
  // The last day is a whole day; then it's over.
  const paidAgo = (days) => sql("UPDATE purchases SET paid_at = ? WHERE id = ?", new Date(Date.now() - days * 86400e3).toISOString(), r2.id);
  paidAgo(14.9);
  assert.ok(await until(B, r2));
  paidAgo(15.1);
  assert.equal(await until(B, r2), null);
  refused(await refund(B, r2), 409, "refund_by_email");
  // The bank turns a refund down days later: we hear of it.
  const s1 = session(r1);
  ok(await tell({ object: "refund", status: "succeeded", payment_intent: s1.intent }));
  assert.equal(sentMail().length, mails + 1);
  ok(await tell({ object: "refund", status: "failed", payment_intent: s1.intent }));
  assert.match(JSON.stringify(sentMail().at(-1)), /A refund failed: The Long Dark/);
  const fifthNow = await paidFor(D);

  // ---- a deleted account's purchases stay for the books ----
  sql("UPDATE users SET is_admin = 0 WHERE id = ?", people.Dee.id);
  ok(await D.req("DELETE", "/auth/account", { json: { password: "Passw0rd!123" } }));
  assert.deepEqual(sql("SELECT user_id, status FROM purchases WHERE id = ?", fifthNow.id), [{ user_id: null, status: "paid" }]);
}

// ---- live keys: real money, for admins only until it's opened to everyone ----
async function runLive(open) {
  const LIVE = { WS_STRIPE_SECRET_KEY: "rk_live_standin", WS_STRIPE_PUBLISHABLE_KEY: "pk_live_standin", WS_STRIPE_API_BASE: `http://127.0.0.1:${stripe.address().port}`, WS_BUILDER_URL: "https://builder.example" };
  // Anything but "1" is closed. The test key is there too, as it will be: the live one wins.
  const api = startCharacterApi(`purchases-live-${open || "closed"}`, { ...LIVE, WS_STRIPE_TEST_SECRET_KEY: "sk_test_standin", WS_STRIPE_TEST_PUBLISHABLE_KEY: "pk_test_standin", WS_STRIPE_OPEN: open });
  const all = open === "1";
  await new Promise((done) => api.finish(async () => {
    const tag = `live${open || "closed"}`;
    const [admin, player] = [await api.signup(`admin-${tag}@example.com`), await api.signup(`player-${tag}@example.com`)];
    api.makeAdmin(admin.id);
    const shop = async (c) => { const { status, data } = await c.req("GET", "/purchases"); assert.equal(status, 200); return [data.mode, data.adminsOnly, data.publishableKey]; };
    const buy = (c) => c.req("POST", "/purchases", { json: { item: "supporter", currency: "cad" } });
    const [yes, no] = [["live", !all, "pk_live_standin"], [null, false, null]];
    assert.deepEqual([await shop(admin.client), await shop(player.client), await shop(new api.Client())], [yes, all ? yes : no, all ? yes : no]);
    const mine = await buy(admin.client);
    assert.deepEqual([mine.status, mine.data.purchase?.test, calls.at(-1).headers.authorization], [201, false, "Bearer rk_live_standin"]);
    const before = calls.length;
    const theirs = await buy(player.client);
    assert.deepEqual([theirs.status, theirs.data.error ?? null, calls.length - before], all ? [201, null, 1] : [403, "payments_closed", 0]);
    done();
  }, `[purchases] live, ${all ? "open to everyone" : `admins only (WS_STRIPE_OPEN="${open}")`}: ok`));
}

finish(async () => {
  await run();
  for (const open of ["", "0", "1"]) await runLive(open);
}, "[purchases] ok");
