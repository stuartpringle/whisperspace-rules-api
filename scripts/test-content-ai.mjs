#!/usr/bin/env node
// AI use on NPCs and homebrew (content-ai.php): the author's word (aiUse, aiNote), what the API
// knows (NPCs our AI tool drafted and pictures it drew, meta.aiMade, kept on copies), official
// content refusing either, and modules that say "Made without AI" refusing to hold any.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const ECOSYSTEM = process.env.WS_ECOSYSTEM_ROOT || join(dirname(fileURLToPath(import.meta.url)), "../..");
const { work, workerKey, Client, signup, php, sql, makeAdmin, finish } = startCharacterApi("content-ai");
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
const png = () => {
  const path = join(work, `p${Math.random()}.png`);
  // Media files are named by their content, so each picture gets its own colour.
  php('$i=imagecreatetruecolor(300,300); imagefill($i,0,0,imagecolorallocate($i,mt_rand(0,255),mt_rand(0,255),mt_rand(0,255))); imagepng($i,$argv[1]);', path);
  return readFileSync(path);
};

async function run() {
  const gm = await signup("gm@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  const G = gm.client;
  const A = admin.client;
  const worker = new Client({ Authorization: `Bearer ${workerKey}` });
  await G.req("PUT", "/account/display-name", { json: { displayName: "Gemma" } });
  await A.req("PUT", "/account/display-name", { json: { displayName: "Ada" } });

  // The author's word, on an NPC record: kept, listed, and the note's length checked.
  const said = await G.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "Said AI", aiUse: "some", aiNote: "the description" } });
  assert.equal(said.status, 201, JSON.stringify(said.data));
  assert.equal(said.data.record.aiNote, "the description");
  assert.equal(said.data.meta.aiMade, undefined, "nothing the API knows");
  assert.equal((await G.req("POST", "/npcs", { json: { ...guard, id: undefined, aiUse: "some", aiNote: "x".repeat(201) } })).status, 400);
  assert.equal((await G.req("POST", "/npcs", { json: { ...guard, id: undefined, aiUse: "lots" } })).status, 400);
  const mine = await G.req("GET", "/npcs?scope=mine");
  assert.equal(mine.data.items.find((i) => i.id === said.data.record.id).aiUse, "some");

  // An NPC our AI drafted: marked, shown, kept on a copy, and not to be made official.
  const job = await A.req("POST", "/npcs/generate", { json: { input: { type: "human", tiers: [2] } } });
  assert.equal(job.status, 202, JSON.stringify(job.data));
  const claimed = (await worker.req("POST", "/npc-generate-jobs/claim")).data.job;
  const done = await worker.req("POST", `/npc-generate-jobs/${claimed.id}/result`, { json: { kind: "npcs", npcs: [{ record: { ...guard, name: "Drafted", tier: 2 }, notes: [] }] } });
  assert.equal(done.status, 200, JSON.stringify(done.data));
  const draftedId = (await A.req("GET", `/npc-generate-jobs/${claimed.id}`)).data.job.result.npcs[0].id;
  const drafted = await A.req("GET", `/npcs/${draftedId}`);
  assert.deepEqual(drafted.data.meta.aiMade, { statBlock: true });
  const listed = (await A.req("GET", "/npcs?scope=mine")).data.items.find((i) => i.id === draftedId);
  assert.deepEqual(listed.aiMade, { statBlock: true });
  // Its author can't take that away by editing the record.
  const edited = await A.req("PUT", `/npcs/${draftedId}`, { json: { ...drafted.data.record, name: "Drafted, edited" } });
  assert.deepEqual(edited.data.meta.aiMade, { statBlock: true });
  const official = await A.req("PUT", `/npcs/${draftedId}?visibility=official`, { json: edited.data.record });
  assert.equal(official.status, 409, JSON.stringify(official.data));
  assert.equal(official.data.error, "ai_content");
  const shared = await A.req("PUT", `/npcs/${draftedId}?visibility=public`, { json: edited.data.record });
  assert.equal(shared.status, 200, JSON.stringify(shared.data));
  const copy = await G.req("POST", `/npcs/${draftedId}/copy`);
  assert.equal(copy.status, 201, JSON.stringify(copy.data));
  assert.deepEqual(copy.data.meta.aiMade, { statBlock: true }, "a copy of an AI draft is one too");
  // Saying AI was used also keeps an NPC from being official; a plain one is fine.
  assert.equal((await A.req("POST", "/npcs?visibility=official", { json: { ...guard, id: undefined, aiUse: "some" } })).status, 409);
  const plain = await A.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "Plain" } });
  assert.equal((await A.req("PUT", `/npcs/${plain.data.record.id}?visibility=official`, { json: plain.data.record })).status, 200);

  // A picture our AI drew: the NPC shows it; an uploaded picture in its place clears it.
  const pictured = await A.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "Pictured" } });
  const pid = pictured.data.record.id;
  assert.equal((await A.req("POST", `/npcs/${pid}/images/portrait/generate`, { json: { prompt: "a face" } })).status, 202);
  const imageJob = (await worker.req("POST", "/npc-image-jobs/claim")).data.job;
  assert.equal((await worker.req("POST", `/npc-image-jobs/${imageJob.id}/result`, { body: png(), contentType: "image/png" })).status, 200);
  assert.deepEqual((await A.req("GET", `/npcs/${pid}`)).data.meta.aiMade, { pictures: true });
  assert.equal((await A.req("PUT", `/npcs/${pid}?visibility=official`, { json: (await A.req("GET", `/npcs/${pid}`)).data.record })).status, 409);
  const uploaded = await A.req("POST", `/npcs/${pid}/images/portrait`, { body: png(), contentType: "image/png" });
  assert.equal(uploaded.status, 200);
  assert.equal((await A.req("GET", `/npcs/${pid}`)).data.meta.aiMade, undefined, "the AI picture is gone");

  // Homebrew: the author's word, kept on copies, shown, refused as official and by moderators.
  const hb = await G.req("POST", "/homebrew", { json: { kind: "item", entry: { name: "Odd Box" }, aiUse: "some", aiNote: "the name", visibility: "public" } });
  assert.equal(hb.status, 201, JSON.stringify(hb.data));
  assert.equal(hb.data.item.aiUse, "some");
  assert.equal(hb.data.item.aiNote, "the name");
  assert.equal((await G.req("POST", "/homebrew", { json: { kind: "item", entry: { name: "x" }, aiUse: "yes" } })).status, 400);
  const hbCopy = await A.req("POST", `/homebrew/${hb.data.item.id}/copy`);
  assert.equal(hbCopy.data.item.aiUse, "some");
  const hbNoAi = await G.req("PUT", `/homebrew/${hb.data.item.id}`, { json: { kind: "item", entry: { name: "Odd Box" } } });
  assert.equal(hbNoAi.data.item.aiUse, undefined, "the author can change their word");
  assert.equal((await A.req("PUT", `/homebrew/${hbCopy.data.item.id}?visibility=official`, { json: { kind: "item", entry: { name: "Odd Box" }, aiUse: "some" } })).status, 409);
  await G.req("POST", "/reports", { json: { type: "npc", id: draftedId, reason: "ai" } });
  const promote = await A.req("POST", "/admin/reports/resolve", { json: { type: "npc", id: draftedId, action: "promote" } });
  assert.equal(promote.status, 409, JSON.stringify(promote.data));

  // A module that says "Made without AI" can't hold anything made with AI, nor take it in.
  const list = (await G.req("POST", "/npc-lists", { json: { name: "Clean module" } })).data.list;
  assert.equal((await G.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "none", sections: [] } })).status, 200);
  const addAi = await G.req("PUT", `/npc-lists/${list.id}/npcs/${said.data.record.id}`);
  assert.equal(addAi.status, 409, JSON.stringify(addAi.data));
  assert.equal(addAi.data.error, "ai_content");
  assert.equal((await G.req("POST", `/npc-lists/${list.id}/npcs`, { json: { add: [copy.data.record.id] } })).status, 409, "bulk adds too");
  const aiBrew = await G.req("POST", "/homebrew", { json: { kind: "item", entry: { name: "Bot Box" }, aiUse: "some" } });
  assert.equal((await G.req("PUT", `/npc-lists/${list.id}/homebrew/${aiBrew.data.item.id}`)).status, 409);
  assert.equal((await G.req("PUT", `/npc-lists/${list.id}/npcs/${plain.data.record.id}`)).status, 200, "plain NPCs go in");
  // Said "some": anything goes in; then "none" is refused while it's there.
  await G.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "some", sections: [] } });
  assert.equal((await G.req("PUT", `/npc-lists/${list.id}/npcs/${said.data.record.id}`)).status, 200);
  const none = await G.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "none", sections: [] } });
  assert.equal(none.status, 400);
  assert.equal(none.data.error, "ai_content");
  assert.deepEqual(none.data.details.names, ["Said AI"]);

  // The table is made once; a fresh table looks back through the AI jobs (the backfill): NPCs
  // from generate jobs, and pictures written while an image job of theirs ran.
  const kept = await A.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "Kept AI picture" } });
  await A.req("POST", `/npcs/${kept.data.record.id}/images/portrait/generate`, { json: { prompt: "a face" } });
  const keptJob = (await worker.req("POST", "/npc-image-jobs/claim")).data.job;
  await worker.req("POST", `/npc-image-jobs/${keptJob.id}/result`, { body: png(), contentType: "image/png" });
  // Pictured's job ran long before its uploaded picture (here, a moment before).
  sql("UPDATE npc_image_jobs SET claimed_at='2000-01-01T00:00:00+00:00', finished_at='2000-01-01T00:00:10+00:00' WHERE id=?", imageJob.id);
  sql("DROP TABLE ai_made");
  sql("DELETE FROM schema_state"); // as for a version that has not set this database up yet
  assert.deepEqual((await A.req("GET", `/npcs/${draftedId}`)).data.meta.aiMade, { statBlock: true }, "backfilled from the generate job");
  const back = await A.req("GET", `/npcs/${pid}`);
  assert.equal(back.data.meta.aiMade, undefined, "the uploaded picture isn't AI's");
  assert.deepEqual((await A.req("GET", `/npcs/${kept.data.record.id}`)).data.meta.aiMade, { pictures: true }, "backfilled from the image job");
}

finish(run, "Content AI API regression test passed");
