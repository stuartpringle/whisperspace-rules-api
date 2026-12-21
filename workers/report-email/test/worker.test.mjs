// The Worker's email handler on a real MIME message, with fetch stubbed: what rules-api receives.
import assert from "node:assert/strict";
import worker, { htmlToText } from "../src/index.js";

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
});
assert.equal(rejected, null);

status = 503;
await worker.email({ raw: stream(raw), from: "bounce@example.org", setReject: (r) => { rejected = r; } }, env);
assert.match(rejected, /try again later/);

assert.equal(htmlToText("<p>Hi&nbsp;there</p><p>Page <b>3</b> &amp; 4</p>"), "Hi there\nPage 3 & 4");
console.log("report-email worker test passed");
