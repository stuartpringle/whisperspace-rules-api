#!/usr/bin/env node
// Integration token API regression test (The Transcribinator's link to a bestiary): creating,
// listing and revoking tokens, reading the owner's NPCs, drafts with source context, and the
// admin-only AI generation queue.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { ECOSYSTEM, startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish, workerKey, php, work } = startCharacterApi("integrations");
const makePng = (w, h, red = 40) => {
  const path = join(work, `p-${w}x${h}-${red}.png`);
  php('$i=imagecreatetruecolor((int)$argv[2],(int)$argv[3]); imagefill($i,0,0,imagecolorallocate($i,(int)$argv[4],120,200)); imagepng($i,$argv[1]);', path, String(w), String(h), String(red));
  return readFileSync(path);
};
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
const bearer = (token) => new Client({ Authorization: `Bearer ${token}` });

async function run() {
  const anon = new Client();
  const gm = await signup("gm@example.com");
  const other = await signup("other@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);

  // Managing tokens needs a session (and CSRF to change anything).
  assert.equal((await anon.req("GET", "/integration-tokens")).status, 401);
  const made = await gm.client.req("POST", "/integration-tokens", { json: { name: "Transcribinator: Ashfall" } });
  assert.equal(made.status, 201, JSON.stringify(made.data));
  const token = made.data.token;
  assert.match(token, /^wsi_[0-9a-f]{48}$/);
  assert.equal(made.data.item.name, "Transcribinator: Ashfall");
  assert.deepEqual(made.data.item.scopes, ["npcs:read", "npcs:draft", "npcs:generate"]);
  const listed = await gm.client.req("GET", "/integration-tokens");
  assert.equal(listed.data.items.length, 1);
  assert.equal(listed.data.items[0].token, undefined, "the token is only returned once");
  assert.equal(JSON.stringify(listed.data).includes(token), false);
  assert.equal((await other.client.req("GET", "/integration-tokens")).data.items.length, 0, "tokens are per user");
  const noCsrf = new Client(); noCsrf.cookies = new Map([...gm.client.cookies].filter(([k]) => k !== "ws_csrf"));
  assert.equal((await noCsrf.req("POST", "/integration-tokens", { json: {} })).status, 403, "csrf required");

  // Token use: no cookies, Bearer only.
  const bot = bearer(token);
  assert.equal((await anon.req("GET", "/integrations/npcs")).status, 401);
  assert.equal((await bearer("wsi_" + "0".repeat(48)).req("GET", "/integrations/npcs")).status, 401);
  assert.equal((await bearer("not-a-token").req("GET", "/integrations/npcs")).status, 401);
  const me = await bot.req("GET", "/integrations/me");
  assert.equal(me.status, 200);
  assert.equal(me.data.name, "Transcribinator: Ashfall");
  assert.equal(me.data.canGenerate, false, "only admins may generate");

  // The owner's NPCs only (not other users', not official ones).
  const mine = await gm.client.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "Warden Sela", faction: "Ashfall Watch", description: "Grey coat, brass eye." } });
  assert.equal(mine.status, 201, JSON.stringify(mine.data));
  await other.client.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "Someone Else" } });
  await admin.client.req("POST", "/npcs?visibility=official", { json: { ...guard, id: undefined, name: "Official Thug" } });
  const npcs = await bot.req("GET", "/integrations/npcs");
  assert.equal(npcs.status, 200);
  assert.deepEqual(npcs.data.items.map((n) => n.name), ["Warden Sela"]);
  const sela = npcs.data.items[0];
  assert.equal(sela.faction, "Ashfall Watch");
  assert.equal(sela.description, "Grey coat, brass eye.");
  assert.equal(sela.url, `https://builder.whisperspace.com/bestiary/${sela.id}`);
  assert.equal(sela.portraitUrl, null);
  for (const key of ["id", "name", "faction", "type", "tier", "description", "portraitUrl", "url", "updatedAt"]) assert.ok(key in sela, key);

  // Drafts: a blank NPC with the name, the source in its notes, tagged, private.
  assert.equal((await bot.req("POST", "/integrations/npcs/drafts", { json: {} })).status, 400, "name required");
  const draft = await bot.req("POST", "/integrations/npcs/drafts", {
    json: { name: "Old Marn", source: { description: "A ferryman who owes the crew a favour.", whereMet: "the Brine Docks", session: "2026-11-17", campaign: "Ashfall" } },
  });
  assert.equal(draft.status, 201, JSON.stringify(draft.data));
  assert.equal(draft.data.url, `https://builder.whisperspace.com/bestiary/${draft.data.id}/edit`);
  const saved = await gm.client.req("GET", `/npcs/${draft.data.id}`);
  assert.equal(saved.data.record.name, "Old Marn");
  assert.equal(saved.data.meta.visibility, "private");
  assert.equal(saved.data.meta.owned, true);
  assert.deepEqual(saved.data.record.tags, ["transcribinator"]);
  assert.equal(saved.data.record.notes, "First met: the Brine Docks, 2026-11-17, Ashfall.\nFrom the session: A ferryman who owes the crew a favour.");
  assert.equal((await other.client.req("GET", `/npcs/${draft.data.id}`)).status, 404, "drafts are private");

  // Generation: admin owners only; never asks questions; status by job id, owner only.
  assert.equal((await bot.req("POST", "/integrations/npcs/generate", { json: { name: "Old Marn" } })).status, 403);
  const adminToken = (await admin.client.req("POST", "/integration-tokens", { json: {} })).data.token;
  const adminBot = bearer(adminToken);
  assert.equal((await adminBot.req("GET", "/integrations/me")).data.canGenerate, true);
  assert.equal((await adminBot.req("GET", "/integrations/me")).data.name, "The Transcribinator", "default name");
  const gen = await adminBot.req("POST", "/integrations/npcs/generate", {
    json: { name: "Old Marn", tier: 2, prompt: "Gruff but fair", source: { whereMet: "the Brine Docks" } },
  });
  assert.equal(gen.status, 202, JSON.stringify(gen.data));
  assert.equal(gen.data.job.status, "queued");
  const job = await admin.client.req("GET", `/npc-generate-jobs/${gen.data.job.id}`);
  assert.deepEqual(job.data.job.input, { type: "random", tiers: [2], description: "Gruff but fair", name: "Old Marn", source: { whereMet: "the Brine Docks" }, allowQuestions: false, autoImages: true });
  const status = await adminBot.req("GET", `/integrations/npcs/generate/${gen.data.job.id}`);
  assert.equal(status.status, 200);
  assert.deepEqual(status.data.job.npcs, []);
  assert.equal((await bot.req("GET", `/integrations/npcs/generate/${gen.data.job.id}`)).status, 404, "someone else's job");
  // When the worker is done, the status lists the drafts with builder links.
  const worker = new Client({ Authorization: `Bearer ${workerKey}` });
  assert.equal((await worker.req("POST", "/npc-generate-jobs/claim")).data.job.id, gen.data.job.id);
  const done = await worker.req("POST", `/npc-generate-jobs/${gen.data.job.id}/result`, {
    json: { kind: "npcs", npcs: [{ record: { ...guard, name: "Old Marn", tier: 2 }, notes: [] }], notes: [] },
  });
  assert.equal(done.status, 200, JSON.stringify(done.data));
  const finished = await adminBot.req("GET", `/integrations/npcs/generate/${gen.data.job.id}`);
  assert.equal(finished.data.job.status, "done");
  assert.equal(finished.data.job.npcs.length, 1);
  assert.equal(finished.data.job.npcs[0].name, "Old Marn");
  assert.equal(finished.data.job.npcs[0].url, `https://builder.whisperspace.com/bestiary/${finished.data.job.npcs[0].id}`);

  // Pictures. Without one, the AI draws a portrait, then a token with that portrait as reference.
  const marnId = finished.data.job.npcs[0].id;
  let claim = await worker.req("POST", "/npc-image-jobs/claim");
  assert.equal(claim.data.job.kind, "portrait");
  assert.equal(claim.data.job.reference, null);
  assert.match(claim.data.job.prompt, /Subject: Old Marn/, "no imageSubject from the worker: name and description");
  assert.equal((await worker.req("POST", "/npc-image-jobs/claim")).data.job, null, "the token waits for the portrait");
  assert.equal((await worker.req("POST", `/npc-image-jobs/${claim.data.job.id}/result`, { body: makePng(600, 800), contentType: "image/png" })).status, 200);
  claim = await worker.req("POST", "/npc-image-jobs/claim");
  assert.equal(claim.data.job.kind, "token");
  assert.match(claim.data.job.reference, /^iVBORw0KGgo/, "the new portrait, as PNG");
  assert.match(claim.data.job.prompt, /round virtual tabletop token/);
  await worker.req("POST", `/npc-image-jobs/${claim.data.job.id}/result`, { body: makePng(512, 512), contentType: "image/png" });
  const marnNpcs = (await adminBot.req("GET", "/integrations/npcs")).data.items;
  const marn = marnNpcs.find((n) => n.id === marnId);
  assert.ok(marn.portraitUrl && marn.tokenUrl, "both pictures saved");

  // With the bot's picture: it is the portrait at once (plus a cropped token), and the AI draws a token from it.
  const picture = makePng(900, 1200).toString("base64");
  assert.equal((await adminBot.req("POST", "/integrations/npcs/generate", { json: { name: "Brine Hag", portrait: "not base64!" } })).status, 400);
  assert.equal((await adminBot.req("POST", "/integrations/npcs/generate", { json: { name: "Brine Hag", portrait: Buffer.from("hello").toString("base64") } })).status, 415);
  const hagJob = await adminBot.req("POST", "/integrations/npcs/generate", { json: { name: "Brine Hag", portrait: `data:image/png;base64,${picture}` } });
  assert.equal(hagJob.status, 202, JSON.stringify(hagJob.data));
  const hagInput = (await admin.client.req("GET", `/npc-generate-jobs/${hagJob.data.job.id}`)).data.job.input;
  assert.equal(hagInput._server, undefined, "server-only fields are not shown");
  assert.equal((await worker.req("POST", "/npc-generate-jobs/claim")).data.job.id, hagJob.data.job.id);
  // A builder request can't smuggle in server-only fields.
  const smuggled = await admin.client.req("POST", "/npcs/generate", { json: { input: { _server: { pictures: { portrait: "x" } } } } });
  assert.equal(smuggled.status, 202);
  assert.equal((await admin.client.req("GET", `/npc-generate-jobs/${smuggled.data.job.id}`)).data.job.input._server, undefined);
  const hagDone = await worker.req("POST", `/npc-generate-jobs/${hagJob.data.job.id}/result`, {
    json: { kind: "npcs", npcs: [{ record: { ...guard, name: "Brine Hag", tier: 3 }, notes: [], imageSubject: "A hunched brine hag in a kelp shawl." }], notes: [] },
  });
  assert.equal(hagDone.status, 200, JSON.stringify(hagDone.data));
  const hag = (await adminBot.req("GET", "/integrations/npcs")).data.items.find((n) => n.name === "Brine Hag");
  assert.ok(hag.portraitUrl && hag.tokenUrl, "the bot's picture and a cropped token straight away");
  claim = await worker.req("POST", "/npc-image-jobs/claim");
  assert.equal(claim.data.job.kind, "token", "no AI portrait: the bot's picture is used");
  assert.match(claim.data.job.reference, /^iVBORw0KGgo/);
  assert.match(claim.data.job.prompt, /Subject: A hunched brine hag in a kelp shawl\./);
  await worker.req("POST", `/npc-image-jobs/${claim.data.job.id}/result`, { body: makePng(512, 512, 220), contentType: "image/png" });
  const hagAfter = (await adminBot.req("GET", "/integrations/npcs")).data.items.find((n) => n.name === "Brine Hag");
  assert.equal(hagAfter.portraitUrl, hag.portraitUrl, "the portrait stays the bot's");
  assert.notEqual(hagAfter.tokenUrl, hag.tokenUrl, "the AI token replaces the cropped one");

  // Drafts take a picture too (portrait and a cropped token; no AI).
  const drawn = await bot.req("POST", "/integrations/npcs/drafts", { json: { name: "Pictured", portrait: picture } });
  assert.equal(drawn.status, 201, JSON.stringify(drawn.data));
  const pictured = (await gm.client.req("GET", `/npcs/${drawn.data.id}`)).data.record;
  assert.ok(pictured.images.portrait && pictured.images.token);
  assert.equal((await worker.req("POST", "/npc-image-jobs/claim")).data.job, null, "no AI pictures for drafts");

  // Revoking is immediate; someone else can't revoke it.
  const id = listed.data.items[0].id;
  assert.equal((await other.client.req("DELETE", `/integration-tokens/${id}`)).status, 404);
  assert.equal((await gm.client.req("DELETE", `/integration-tokens/${id}`)).status, 200);
  assert.equal((await bot.req("GET", "/integrations/npcs")).status, 401);
  assert.equal((await gm.client.req("GET", "/integration-tokens")).data.items.length, 0);
}

finish(run, "integration API regression test passed");
