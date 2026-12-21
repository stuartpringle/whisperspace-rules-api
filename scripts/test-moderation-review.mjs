#!/usr/bin/env node
// AI first look and accounts regression test: a report queues a review, the worker claims it
// (seeing the content and the reports' reasons, never who reported or who wrote it), posts a
// result, and the admin queue shows it with high and critical first; emailed reports arrive
// through the inbound key and get the same review; admins ask again; suspended accounts can't
// share and see why; hideShared takes their shared entries down.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const inboundKey = "test-inbound-key";
const { Client, signup, makeAdmin, workerKey, sql, sentMail, finish } = startCharacterApi("moderation-review", { WS_REPORT_EMAIL_KEY: inboundKey, MAIL_FROM: "Whisperspace <alerts@example.net>" });
const blaster = { kind: "weapon", entry: { name: "Ion Blaster", damage: 4, cost: 2400 } };
const charm = { kind: "item", entry: { name: "Lucky Charm" } };

async function run() {
  const worker = new Client({ Authorization: `Bearer ${workerKey}` });
  const gm = await signup("gm@example.com");
  const fan = await signup("fan@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  await gm.client.req("PUT", "/account/display-name", { json: { displayName: "Sela Vance" } });
  await fan.client.req("PUT", "/account/display-name", { json: { displayName: "Ceres Fan" } });
  const item = (await gm.client.req("POST", "/homebrew?visibility=public", { json: blaster })).data.item;
  const other = (await gm.client.req("POST", "/homebrew?visibility=public", { json: charm })).data.item;
  const kit = (await gm.client.req("POST", "/homebrew", { json: { kind: "item", description: "Private notes.", entry: { name: "Secret Kit" } } })).data.item;
  const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
  const npc = (await gm.client.req("POST", "/npcs?visibility=public", { json: { ...guard, id: undefined, name: "Dock Boss" } })).data.record;
  const module = (await gm.client.req("POST", "/npc-lists", { json: { name: "Ceres Job", visibility: "public" } })).data.list;
  await gm.client.req("PUT", `/npc-lists/${module.id}/npcs/${npc.id}`);
  await gm.client.req("PUT", `/npc-lists/${module.id}/homebrew/${item.id}`);

  // Thank-you emails: a new report from a confirmed address gets one; an unconfirmed address none.
  const thanks = () => sentMail().filter((m) => m.Subject === "Thanks for your report");
  sql("UPDATE users SET email_verified_at = ? WHERE id = ?", new Date().toISOString(), fan.id);
  // A report queues one review; reporting again while it waits doesn't queue another.
  assert.equal((await fan.client.req("POST", "/reports", { json: { type: "homebrew", id: item.id, reason: "attack", note: "Slurs in the description." } })).status, 201);
  assert.equal((await fan.client.req("POST", "/reports", { json: { type: "homebrew", id: item.id, reason: "attack", note: "Slurs in the name too." } })).status, 200);
  assert.equal(sql("SELECT COUNT(*) AS n FROM report_review_jobs WHERE subject_id = ?", item.id)[0].n, 1);
  assert.deepEqual(thanks().map((m) => [m.To, m.TextBody.includes("“Ion Blaster”")]), [["fan@example.com", true]], "one thank-you (updating the report sends none)");

  // Only the worker claims; it sees the content and the reports, not who sent or wrote them.
  assert.equal((await fan.client.req("POST", "/report-review-jobs/claim")).status, 401);
  const claim = await worker.req("POST", "/report-review-jobs/claim");
  assert.equal(claim.status, 200, JSON.stringify(claim.data));
  const job = claim.data.job;
  assert.equal(job.subject.type, "homebrew");
  assert.equal(job.subject.name, "Ion Blaster");
  assert.ok(job.subject.content.includes("2400"), "the entry's own content");
  assert.deepEqual(job.reports.map((r) => [r.reason, r.note]), [["attack", "Slurs in the name too."]]);
  const seen = JSON.stringify(job);
  for (const leak of ["@example.com", "Ceres Fan", "Sela Vance", gm.id, fan.id]) assert.ok(!seen.includes(leak), `no ${leak} in the job`);
  assert.equal((await worker.req("POST", "/report-review-jobs/claim")).data.job, null, "nothing else waiting");

  // The result is checked, stored and shown in the queue.
  const post = (id, result) => worker.req("POST", `/report-review-jobs/${id}/result`, { json: { result } });
  assert.equal((await post(job.id, { priority: "urgent", suggestion: "hide", summary: "x" })).data.error, "invalid_priority");
  const result = { priority: "high", suggestion: "hide", summary: "A weapon whose description uses a slur.", assessment: "Breaks Treat people decently.", guidelines: ["Treat people decently"], model: "claude-opus-5-5" };
  assert.equal((await post(job.id, result)).status, 200);
  assert.equal((await post(job.id, result)).status, 409, "a finished job takes no second result");

  // A second, low-priority entry: the queue lists high first even though it's older.
  await fan.client.req("POST", "/reports", { json: { type: "homebrew", id: other.id, reason: "spam" } });
  const low = (await worker.req("POST", "/report-review-jobs/claim")).data.job;
  await post(low.id, { priority: "low", suggestion: "dismiss", summary: "A plain item; nothing wrong found.", guidelines: [] });
  const queue = (await admin.client.req("GET", "/admin/reports")).data;
  assert.deepEqual(queue.items.map((e) => [e.target.name, e.review.result.priority]), [["Ion Blaster", "high"], ["Lucky Charm", "low"]]);
  assert.equal(queue.items[0].review.result.summary, result.summary);
  assert.equal(queue.items[0].target.authorId, gm.id, "admins get the author's id, for suspending");

  // Ask again: queues a fresh review (admin only).
  assert.equal((await fan.client.req("POST", "/admin/reports/review", { json: { type: "homebrew", id: item.id } })).status, 403);
  const again = await admin.client.req("POST", "/admin/reports/review", { json: { type: "homebrew", id: item.id } });
  assert.equal(again.data.review.status, "queued");
  const retry = (await worker.req("POST", "/report-review-jobs/claim")).data.job;
  assert.equal((await worker.req("POST", `/report-review-jobs/${retry.id}/fail`, { json: { error: "Rate limited", deferSeconds: 120 } })).data.status, "queued");

  // A reported list or module brings its NPCs and homebrew in full, not just their names.
  await fan.client.req("POST", "/reports", { json: { type: "list", id: module.id, reason: "attack" } });
  const listJob = (await worker.req("POST", "/report-review-jobs/claim")).data.job;
  const listContent = JSON.parse(listJob.subject.content);
  assert.equal(listContent.npcsInList[0].name, "Dock Boss");
  assert.ok(JSON.stringify(listContent.npcsInList[0]).length > 200, "the NPC's whole record, not just its name");
  assert.equal(listContent.homebrewInList[0].name, "Ion Blaster");
  assert.equal(listContent.homebrewInList[0].data.entry.cost, 2400, "the homebrew entry in full");
  assert.ok(!listJob.subject.content.includes(gm.id), "no owner ids in attached content");
  await post(listJob.id, { priority: "low", suggestion: "dismiss", summary: "A list.", guidelines: [] });

  // An emailed report that names a shared entry is filed on it: it shows on the entry's card,
  // joins the entry's review (text only, never the sender) and closes with the entry's reports.
  const mail = (json) => new Client({ "X-WS-Inbound-Key": inboundKey }).req("POST", "/inbound/report-email", { json });
  const filedText = `I'm reporting: Ceres Job\nPage: https://builder.whisperspace.com/modules/${module.id}\nReference: list ${module.id}\n\nWhat's wrong with it: the boss.`;
  const before = thanks().length;
  assert.equal((await mail({ from: "worried@example.org", subject: "About a module", text: filedText, autoReplyOk: true })).status, 201);
  assert.deepEqual(thanks().slice(before).map((m) => [m.To, m.TextBody.includes("“Ceres Job”")]), [["worried@example.org", true]], "the sender is thanked, naming the entry");
  const filedJob = (await worker.req("POST", "/report-review-jobs/claim")).data.job;
  assert.deepEqual([filedJob.subject.type, filedJob.subject.name], ["list", "Ceres Job"], "the entry's review, not a separate one");
  const emailed = filedJob.reports.find((r) => r.reason === "email");
  assert.ok(emailed && emailed.note.includes("the boss"), "the email's text is one of the entry's reports");
  assert.ok(!JSON.stringify(filedJob).includes("worried@example.org"), "never the sender");
  await post(filedJob.id, { priority: "normal", suggestion: "look_closer", summary: "A module.", guidelines: [] });
  let reports = (await admin.client.req("GET", "/admin/reports")).data;
  const card = reports.items.find((e) => e.id === module.id);
  assert.deepEqual(card.emails.map((e) => [e.from, e.subject]), [["worried@example.org", "About a module"]], "on the entry's card");
  assert.ok(!reports.emails.some((e) => e.subject === "About a module"), "not also in the emailed reports list");
  assert.equal(reports.emailOpenCount, 0);
  assert.equal((await admin.client.req("POST", "/admin/reports/resolve", { json: { type: "list", id: module.id, action: "dismiss" } })).status, 200);
  assert.ok(sql("SELECT resolved_at FROM report_emails WHERE subject = ?", "About a module")[0].resolved_at, "closed with the entry's reports");
  // An email that names only a private entry stays its own item; the AI is told it isn't shared, nothing more.
  assert.equal((await mail({ from: "worried@example.org", subject: "A kit", text: `This is bad: https://builder.whisperspace.com/x/${kit.id}`, autoReplyOk: true })).status, 201);
  assert.equal(thanks().length, before + 1, "once a day per address");
  const lone = (await worker.req("POST", "/report-review-jobs/claim")).data.job;
  assert.equal(lone.subject.type, "email");
  assert.deepEqual(lone.subject.linked, [{ type: "homebrew", shared: false }], "private: no name, no content");
  assert.ok(!JSON.stringify(lone).includes("Private notes") && !JSON.stringify(lone).includes("Secret Kit"), "nothing private reaches the AI");
  await post(lone.id, { priority: "low", suggestion: "dismiss", summary: "An email.", guidelines: [] });
  reports = (await admin.client.req("GET", "/admin/reports")).data;
  const loneEmail = reports.emails.find((e) => e.subject === "A kit");
  assert.ok(loneEmail, "in the emailed reports list");
  assert.deepEqual(loneEmail.about.map((a) => [a.type, a.id, a.name, a.visibility]), [["homebrew", kit.id, "Secret Kit", "private"]], "admins get a link to what it names");
  assert.equal(card.target.isModule, false, "a plain list");
  assert.equal((await admin.client.req("POST", "/admin/reports/email-resolve", { json: { id: loneEmail.id, action: "dismissed" } })).status, 200);
  assert.equal((await mail({ from: "spoofed@example.org", subject: "Hi", text: "Unverified sender." })).status, 201);
  assert.equal(thanks().length, before + 1, "no thank-you unless the Worker says a reply is safe");
  // Nothing named: a plain thanks.
  assert.equal((await mail({ from: "plain@example.org", subject: "Hi", text: "Something on your site.", autoReplyOk: true })).status, 201);
  assert.ok(thanks().at(-1).TextBody.startsWith("Thanks for your report. A moderator will look at it"), thanks().at(-1).TextBody);
  for (let i = 0; i < 2; i++) {
    const extraJob = (await worker.req("POST", "/report-review-jobs/claim")).data.job;
    await post(extraJob.id, { priority: "low", suggestion: "dismiss", summary: "Hi.", guidelines: [] });
  }
  for (const extra of (await admin.client.req("GET", "/admin/reports")).data.emails.filter((e) => e.subject === "Hi")) {
    await admin.client.req("POST", "/admin/reports/email-resolve", { json: { id: extra.id, action: "dismissed" } });
  }

  // Emailed reports: the inbound key only; the sender's address reaches admins, never the AI.
  const inbound = (key, json) => new Client(key ? { "X-WS-Inbound-Key": key } : {}).req("POST", "/inbound/report-email", { json });
  const email = { from: "worried@example.org", fromName: "Worried GM", subject: "Module with nudity", text: "The module \"Neon Nights\" has a nude portrait on page 3." };
  assert.equal((await inbound(null, email)).status, 401);
  assert.equal((await inbound("wrong", email)).status, 401);
  assert.equal((await inbound(inboundKey, { ...email, from: "not an address" })).data.error, "invalid_from");
  const received = await inbound(inboundKey, email);
  assert.equal(received.status, 201, JSON.stringify(received.data));
  const emailJob = (await worker.req("POST", "/report-review-jobs/claim")).data.job;
  assert.deepEqual([emailJob.subject.type, emailJob.subject.subject], ["email", "Module with nudity"]);
  assert.ok(!JSON.stringify(emailJob).includes("worried@example.org"), "the AI never sees the sender");
  await post(emailJob.id, { priority: "critical", suggestion: "look_closer", summary: "Says a module shows nudity.", guidelines: ["Sexual content"] });
  const withEmail = (await admin.client.req("GET", "/admin/reports")).data;
  assert.equal(withEmail.emailOpenCount, 1);
  assert.deepEqual([withEmail.emails[0].from, withEmail.emails[0].review.result.priority], ["worried@example.org", "critical"]);
  assert.equal((await admin.client.req("POST", "/admin/reports/email-resolve", { json: { id: received.data.id, action: "handled" } })).status, 200);
  assert.equal((await admin.client.req("GET", "/admin/reports")).data.emailOpenCount, 0);
  // Our own mail (an alert sent to reports@) is kept but never reviewed, so alerts can't loop.
  const ours = await inbound(inboundKey, { from: "ALERTS@example.net", subject: "A report needs a look", text: "Critical: see the queue.", autoReplyOk: true });
  assert.equal(ours.status, 201);
  assert.ok(!sentMail().some((m) => m.To.toLowerCase() === "alerts@example.net" && m.Subject === "Thanks for your report"), "never thanks our own mail");
  assert.equal((await worker.req("POST", "/report-review-jobs/claim")).data.job, null, "no review for our own mail");
  assert.equal((await admin.client.req("GET", "/admin/reports")).data.emailOpenCount, 1);
  assert.equal((await admin.client.req("POST", "/admin/reports/email-resolve", { json: { id: ours.data.id, action: "dismissed" } })).status, 200);

  // Suspension: admins only; no sharing while it lasts (private work goes on); the session says why.
  const suspend = (json) => admin.client.req("POST", "/admin/users/suspend", { json });
  assert.equal((await fan.client.req("POST", "/admin/users/suspend", { json: { userId: gm.id, days: 7 } })).status, 403);
  assert.equal((await suspend({ userId: gm.id, days: 400 })).data.error, "invalid_days");
  assert.equal((await suspend({ userId: admin.id, days: 7 })).data.error, "admin_account");
  const suspended = await suspend({ userId: gm.id, days: 30, reason: "Slurs in shared gear.", hideShared: true });
  assert.equal(suspended.status, 200, JSON.stringify(suspended.data));
  assert.equal(suspended.data.hidden, 4, "every shared entry hidden (two homebrew, the NPC, the module)");
  assert.ok(suspended.data.user.suspension.until, "an end date");
  const share = await gm.client.req("POST", "/homebrew?visibility=public", { json: { kind: "item", entry: { name: "New Thing" } } });
  assert.deepEqual([share.status, share.data.error], [403, "account_suspended"]);
  assert.match(share.data.details.message, /suspended until .*Reason: Slurs in shared gear\./);
  assert.equal((await gm.client.req("POST", "/homebrew", { json: { kind: "item", entry: { name: "Private Thing" } } })).status, 201, "private work goes on");
  assert.equal((await gm.client.req("POST", "/npc-lists", { json: { name: "Shared List", visibility: "public" } })).data.error, "account_suspended");
  assert.ok((await gm.client.req("GET", "/auth/session")).data.user.suspension.until);
  assert.deepEqual((await admin.client.req("GET", "/admin/users/suspended")).data.users.map((u) => u.displayName), ["Sela Vance"]);

  // Closed (no end date), then lifted.
  assert.equal((await suspend({ userId: gm.id, days: null })).data.user.suspension.until, null);
  assert.equal((await gm.client.req("POST", "/homebrew?visibility=public", { json: { kind: "item", entry: { name: "New Thing" } } })).data.details.message, "Your account can no longer share on Whisperspace. If you think we got it wrong, see whisperspace.com/community-guidelines.");
  assert.equal((await admin.client.req("POST", "/admin/users/unsuspend", { json: { userId: gm.id } })).data.user.suspension, null);
  assert.equal((await gm.client.req("POST", "/homebrew?visibility=public", { json: { kind: "item", entry: { name: "New Thing" } } })).status, 201);
  assert.equal((await gm.client.req("GET", "/auth/session")).data.user.suspension, null);
}

finish(run, "Moderation review and accounts regression test passed");
