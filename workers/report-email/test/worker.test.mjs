// The Worker's email handler on a real MIME message, with fetch stubbed: what rules-api receives.
import assert from "node:assert/strict";
import worker, { canAutoReply, htmlToText } from "../src/index.js";

const raw = [
  "From: Worried GM <worried@example.org>",
  "To: reports@whisperspace.com",
  "Subject: Module with nudity",
  "MIME-Version: 1.0",
  'Content-Type: multipart/mixed; boundary="b1"',
  "",
  "--b1",
  "Content-Type: text/plain; charset=utf-8",
  "",
  "The module \"Neon Nights\" has a nude portrait on page 3.",
  "--b1",
  "Content-Type: image/png; name=shot.png",
  "Content-Transfer-Encoding: base64",
  "",
  "iVBORw0KGgo=",
  "--b1--",
  "",
].join("\r\n");

const stream = (text) => new ReadableStream({ start(c) { c.enqueue(new TextEncoder().encode(text)); c.close(); } });
const sent = [];
let status = 201;
globalThis.fetch = async (url, init) => { sent.push({ url, init }); return new Response("{}", { status }); };
const env = { REPORT_ENDPOINT: "https://example.test/inbound/report-email", WS_REPORT_EMAIL_KEY: "k" };

let rejected = null;
await worker.email({ raw: stream(raw), from: "bounce@example.org", setReject: (r) => { rejected = r; } }, env);
assert.equal(sent.length, 1);
assert.equal(sent[0].init.headers["X-WS-Inbound-Key"], "k");
const body = JSON.parse(sent[0].init.body);
assert.deepEqual(body, {
  from: "worried@example.org",
  fromName: "Worried GM",
  subject: "Module with nudity",
  text: "The module \"Neon Nights\" has a nude portrait on page 3.\n\n(1 attachment not included.)",
  autoReplyOk: false,
});
assert.equal(rejected, null);

status = 503;
await worker.email({ raw: stream(raw), from: "bounce@example.org", setReject: (r) => { rejected = r; } }, env);
assert.match(rejected, /try again later/);

// Thank-yous only to senders whose domain vouched for the mail, and never to automated mail.
const h = (pairs) => ({ headers: Object.entries(pairs).map(([key, value]) => ({ key, value })) });
const passed = "mx.cloudflare.net; dkim=pass header.d=example.org header.s=s1; spf=pass smtp.mailfrom=example.org; dmarc=pass header.from=example.org";
assert.equal(canAutoReply(h({ "Authentication-Results": passed }), "worried@example.org"), true);
assert.equal(canAutoReply(h({ "ARC-Authentication-Results": "i=1; mx.cloudflare.net; dmarc=pass" }), "worried@example.org"), true);
assert.equal(canAutoReply(h({ "Authentication-Results": "mx; dkim=pass header.d=mail.example.org; dmarc=none" }), "a@mail.example.org"), true, "DKIM from the From domain");
assert.equal(canAutoReply(h({ "Authentication-Results": "mx; dkim=pass header.d=spammer.test; dmarc=fail" }), "worried@example.org"), false, "someone else's signature");
assert.equal(canAutoReply(h({}), "worried@example.org"), false, "no results: don't reply");
assert.equal(canAutoReply(h({ "Authentication-Results": passed, "Auto-Submitted": "auto-replied" }), "worried@example.org"), false);
assert.equal(canAutoReply(h({ "Authentication-Results": passed, "List-Id": "<x.example.org>" }), "worried@example.org"), false);
assert.equal(canAutoReply(h({ "Authentication-Results": passed, Precedence: "bulk" }), "worried@example.org"), false);
assert.equal(canAutoReply(h({ "Authentication-Results": passed }), "no-reply@example.org"), false);
assert.equal(canAutoReply(h({ "Authentication-Results": passed, "Auto-Submitted": "no" }), "worried@example.org"), true);

assert.equal(htmlToText("<p>Hi&nbsp;there</p><p>Page <b>3</b> &amp; 4</p>"), "Hi there\nPage 3 & 4");
console.log("report-email worker test passed");
