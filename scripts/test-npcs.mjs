#!/usr/bin/env node
// NPC (bestiary) API regression test: runs the character API on a throwaway
// SQLite DB + media dir and checks visibility/ownership rules, validation,
// copying, image processing and media cleanup.
// Runs on the Node version cron uses (18), so no getSetCookie().
import { spawn, execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";
import assert from "node:assert/strict";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..");
const ECOSYSTEM = process.env.WS_ECOSYSTEM_ROOT || join(ROOT, "..");
const PHP = process.env.WS_PHP_BIN || "php8.4";
const work = mkdtempSync(join(tmpdir(), "ws-npc-test-"));
const dbPath = join(work, "test.sqlite");
const mediaDir = join(work, "media");
const port = 20000 + Math.floor(Math.random() * 20000);
const base = `http://127.0.0.1:${port}/character-api`;
const apiKey = process.env.WS_CHARACTER_API_KEY || "";
// index.php loads rules-api/.env over the process env, so use its worker key when it has one.
const envFileKey = (() => {
  try {
    const m = readFileSync(join(ROOT, ".env"), "utf8").match(/^WS_NPC_IMAGE_WORKER_KEY=["']?([^"'\n]+)/m);
    return m ? m[1].trim() : "";
  } catch { return ""; }
})();
const workerKey = envFileKey || "test-worker-key";

const server = spawn(PHP, ["-S", `127.0.0.1:${port}`, "-t", join(ROOT, "public")], {
  env: { ...process.env, WS_CHARACTER_DB_DRIVER: "sqlite", WS_CHARACTER_DB_PATH: dbPath, WS_NPC_MEDIA_DIR: mediaDir, WS_COOKIE_DOMAIN: "", WS_NPC_IMAGE_WORKER_KEY: workerKey, TMPDIR: work },
  stdio: ["ignore", "ignore", "pipe"],
});
let serverLog = "";
server.stderr.on("data", (d) => { serverLog += d; });

function cleanup() {
  server.kill();
  rmSync(work, { recursive: true, force: true });
}

class Client {
  constructor(headers = {}) { this.cookies = new Map(); this.headers = headers; }
  absorb(res) {
    const raw = res.headers.get("set-cookie");
    if (!raw) return;
    for (const part of raw.split(/,(?=\s*[A-Za-z0-9_]+=)/)) {
      const [pair] = part.trim().split(";");
      const eq = pair.indexOf("=");
      this.cookies.set(pair.slice(0, eq), pair.slice(eq + 1));
    }
  }
  async req(method, path, { json, body, contentType, headers = {} } = {}) {
    const h = { ...this.headers, ...headers };
    if (this.cookies.size) h.Cookie = [...this.cookies].map(([k, v]) => `${k}=${v}`).join("; ");
    const csrf = this.cookies.get("ws_csrf");
    if (csrf && method !== "GET") h["X-CSRF-Token"] = decodeURIComponent(csrf);
    if (json !== undefined) { h["Content-Type"] = "application/json"; body = JSON.stringify(json); }
    else if (contentType) h["Content-Type"] = contentType;
    const res = await fetch(base + path, { method, headers: h, body });
    this.absorb(res);
    const type = res.headers.get("content-type") || "";
    const data = type.includes("json") ? await res.json() : Buffer.from(await res.arrayBuffer());
    return { status: res.status, data, headers: res.headers };
  }
}

async function waitForServer() {
  for (let i = 0; i < 60; i++) {
    try { if ((await fetch(`${base}/health`)).ok) return; } catch {}
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`character API test server did not start:\n${serverLog}`);
}

async function signup(email) {
  const c = new Client();
  const r = await c.req("POST", "/auth/signup", { json: { email, password: "Passw0rd!123" } });
  assert.equal(r.status, 201, `signup ${email}: ${JSON.stringify(r.data)}`);
  return { client: c, id: r.data.user.id };
}

function php(code, ...args) {
  return execFileSync(PHP, ["-r", code, ...args], { encoding: "utf8" });
}

function makePng(path, w, h) {
  php('$i=imagecreatetruecolor((int)$argv[2],(int)$argv[3]); imagefill($i,0,0,imagecolorallocate($i,200,40,40)); imagepng($i,$argv[1]);', path, String(w), String(h));
  return readFileSync(path);
}

function imageSize(bytes) {
  const f = join(work, `probe-${Math.random()}.webp`);
  writeFileSync(f, bytes);
  return php('$s=getimagesize($argv[1]); echo $s[0]."x".$s[1]." ".$s["mime"];', f);
}

const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));

async function run() {
  await waitForServer();
  const anon = new Client();
  const owner = await signup("npc-owner@example.com");
  const other = await signup("npc-other@example.com");
  const admin = await signup("npc-admin@example.com");
  php('$db=new PDO("sqlite:".$argv[1]); $db->prepare("UPDATE users SET is_admin=1 WHERE id=?")->execute([$argv[2]]);', dbPath, admin.id);

  // Schema endpoint serves the sdk-generated schema.
  const schema = await anon.req("GET", "/npc-schema.json");
  assert.equal(schema.status, 200);
  assert.equal(schema.data.title, "Whisperspace NPC Record V1");

  // Create: auth + CSRF required, schema enforced, official is admin-only.
  assert.equal((await anon.req("POST", "/npcs", { json: guard })).status, 403, "anonymous create needs CSRF/auth");
  const invalid = await owner.client.req("POST", "/npcs", { json: { ...guard, id: undefined, tier: 9, competencies: { hacking: 1 } } });
  assert.equal(invalid.status, 400);
  assert.ok(invalid.data.details.includes("competencies.hacking is not allowed"), JSON.stringify(invalid.data));
  assert.equal((await owner.client.req("POST", "/npcs", { json: { ...guard, id: "x".repeat(37) } })).status, 400, "over-long id");
  assert.equal((await owner.client.req("POST", "/npcs", { json: { ...guard, id: "../etc" } })).status, 400, "id charset");
  const notAdmin = await owner.client.req("POST", "/npcs?visibility=official", { json: { ...guard, id: undefined } });
  assert.equal(notAdmin.status, 403);

  const mine = await owner.client.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "Owner's Guard", images: { portrait: "https://evil.example/x.png" } } });
  assert.equal(mine.status, 201, JSON.stringify(mine.data));
  assert.equal(mine.data.meta.visibility, "private");
  assert.equal(mine.data.meta.owned, true);
  assert.equal(mine.data.record.images, undefined, "client-supplied image URLs are dropped");
  const mineId = mine.data.record.id;

  const official = await admin.client.req("POST", "/npcs?visibility=official", { json: { ...guard, id: undefined, name: "Official Guard" } });
  assert.equal(official.status, 201);
  const officialId = official.data.record.id;

  if (apiKey) {
    const viaKey = await new Client({ Authorization: `Bearer ${apiKey}` }).req("POST", "/npcs?visibility=official", {
      json: { ...guard, id: undefined, name: "Keyed Guard" },
    });
    assert.equal(viaKey.status, 201, `API key create: ${JSON.stringify(viaKey.data)}`);
  }

  // Visibility.
  const anonList = await anon.req("GET", "/npcs");
  assert.ok(anonList.data.items.every((n) => n.visibility === "official"), "anonymous sees only official");
  const otherList = await other.client.req("GET", "/npcs");
  assert.ok(!otherList.data.items.some((n) => n.id === mineId), "others never see a private NPC");
  const ownerList = await owner.client.req("GET", "/npcs");
  assert.ok(ownerList.data.items.some((n) => n.id === mineId) && ownerList.data.items.some((n) => n.id === officialId));
  assert.equal((await other.client.req("GET", `/npcs/${mineId}`)).status, 404, "private NPC is invisible, not forbidden");
  assert.equal((await anon.req("GET", "/npcs?scope=mine")).status, 401);
  assert.equal((await owner.client.req("GET", "/npcs?scope=all")).status, 403);

  // Editing: owners edit their own; nobody but admins edits official.
  const edited = await owner.client.req("PUT", `/npcs/${mineId}`, { json: { ...mine.data.record, name: "Renamed Guard", tier: 2 } });
  assert.equal(edited.status, 200);
  assert.equal(edited.data.record.name, "Renamed Guard");
  assert.equal((await other.client.req("PUT", `/npcs/${officialId}`, { json: official.data.record })).status, 403);
  assert.equal((await owner.client.req("PUT", `/npcs/${mineId}?visibility=official`, { json: edited.data.record })).status, 403);
  assert.equal((await owner.client.req("DELETE", `/npcs/${officialId}`)).status, 403);
  const stale = await owner.client.req("PUT", `/npcs/${mineId}`, {
    json: edited.data.record,
    headers: { "If-Unmodified-Since": "2000-01-01T00:00:00Z" },
  });
  assert.equal(stale.status, 409, "optimistic lock");

  // Images: resized, re-encoded, served; only editors can upload.
  const png = makePng(join(work, "portrait.png"), 900, 600);
  assert.equal((await other.client.req("POST", `/npcs/${officialId}/images/portrait`, { body: png, contentType: "image/png" })).status, 403);
  assert.equal((await admin.client.req("POST", `/npcs/${officialId}/images/portrait`, { body: Buffer.from("not an image"), contentType: "image/png" })).status, 415);
  const withPortrait = await admin.client.req("POST", `/npcs/${officialId}/images/portrait`, { body: png, contentType: "image/png" });
  assert.equal(withPortrait.status, 200, JSON.stringify(withPortrait.data));
  const portraitUrl = withPortrait.data.record.images.portrait;
  assert.match(portraitUrl, /\/character-api\/npc-media\/[a-f0-9]{32}\.webp$/);
  const served = await anon.req("GET", portraitUrl.slice(portraitUrl.indexOf("/npc-media/")));
  assert.equal(served.status, 200);
  assert.equal(served.headers.get("content-type"), "image/webp");
  assert.match(served.headers.get("cache-control"), /immutable/);
  assert.equal(imageSize(served.data), "800x533 image/webp", "portrait fits within 800px");

  const tokenPng = makePng(join(work, "token.png"), 300, 200);
  const unframed = await admin.client.req("POST", `/npcs/${officialId}/images/token?frame=0`, { body: tokenPng, contentType: "image/png" });
  const unframedPath = unframed.data.record.images.token.slice(unframed.data.record.images.token.indexOf("/npc-media/"));
  assert.equal(imageSize((await anon.req("GET", unframedPath)).data), "300x300 image/webp", "?frame=0: token padded to a square, never upscaled");

  const withToken = await admin.client.req("POST", `/npcs/${officialId}/images/token`, { body: tokenPng, contentType: "image/png" });
  const tokenPath = withToken.data.record.images.token.slice(withToken.data.record.images.token.indexOf("/npc-media/"));
  const framed = (await anon.req("GET", tokenPath)).data;
  assert.equal(imageSize(framed), "200x200 image/webp", "framed token: centre square, never upscaled");
  const probe = join(work, "framed.webp");
  writeFileSync(probe, framed);
  assert.equal(
    php('$i=imagecreatefromwebp($argv[1]); $a=fn($x,$y)=>(imagecolorat($i,$x,$y)>>24)&0x7F; echo $a(0,0)," ",$a(100,100)," ",$a(100,1);', probe),
    "127 0 0",
    "round token: transparent corners, opaque centre and ring",
  );

  // A record PUT keeps server-side images and ignores client-supplied ones.
  const keep = await admin.client.req("PUT", `/npcs/${officialId}`, {
    json: { ...withToken.data.record, images: { portrait: "https://evil.example/x.png" } },
  });
  assert.equal(keep.data.record.images.portrait, portraitUrl);

  // Copy: anyone signed in can copy a visible NPC into their own private list; files are shared.
  assert.equal((await other.client.req("POST", `/npcs/${mineId}/copy`)).status, 404, "cannot copy what you cannot see");
  const copy = await other.client.req("POST", `/npcs/${officialId}/copy`);
  assert.equal(copy.status, 201);
  assert.equal(copy.data.meta.visibility, "private");
  assert.equal(copy.data.meta.sourceNpcId, officialId);
  assert.notEqual(copy.data.record.id, officialId);
  assert.equal(copy.data.record.images.portrait, portraitUrl);

  // Media cleanup: a shared file survives until its last reference is gone.
  const countFiles = () => readdirSync(mediaDir).filter((f) => f.endsWith(".webp")).length;
  assert.equal(countFiles(), 2);
  assert.equal((await admin.client.req("DELETE", `/npcs/${officialId}/images/portrait`)).status, 200);
  assert.equal(countFiles(), 2, "copy still references the portrait");
  assert.equal((await other.client.req("DELETE", `/npcs/${copy.data.record.id}`)).status, 200);
  assert.equal(countFiles(), 1, "portrait removed with its last reference; token still used by the official NPC");
  assert.equal((await admin.client.req("DELETE", `/npcs/${officialId}`)).status, 200);
  assert.equal(countFiles(), 0);

  // AI image jobs: admins queue, the worker (its own key) claims and returns the picture.
  const setNotBeforePast = () =>
    php('$db=new PDO("sqlite:".$argv[1]); $db->exec("UPDATE npc_image_jobs SET not_before=\'2000-01-01T00:00:00+00:00\'");', dbPath);
  const worker = new Client({ Authorization: `Bearer ${workerKey}` });
  assert.equal((await owner.client.req("POST", `/npcs/${mineId}/images/portrait/generate`, { json: { prompt: "a guard" } })).status, 403, "generation is admin-only");
  assert.equal((await owner.client.req("GET", `/npcs/${mineId}/image-jobs`)).status, 403);
  assert.equal((await owner.client.req("GET", "/npc-image-style")).status, 403);
  assert.equal((await admin.client.req("POST", `/npcs/${mineId}/images/portrait/generate`, { json: { prompt: "  " } })).status, 400);
  assert.equal((await admin.client.req("POST", `/npcs/${mineId}/images/portrait/generate`, { json: { prompt: "x".repeat(2001) } })).status, 400);

  const style = await admin.client.req("PUT", "/npc-image-style", { json: { style: "Test house style." } });
  assert.equal(style.status, 200);
  assert.equal(style.data.style, "Test house style.");
  assert.ok(style.data.default.length > 0);

  const queued = await admin.client.req("POST", `/npcs/${mineId}/images/portrait/generate`, { json: { prompt: "A tired station guard" } });
  assert.equal(queued.status, 202, JSON.stringify(queued.data));
  assert.equal(queued.data.job.status, "queued");
  assert.equal((await admin.client.req("POST", `/npcs/${mineId}/images/portrait/generate`, { json: { prompt: "again" } })).status, 409, "one pending job per kind");

  assert.equal((await anon.req("POST", "/npc-image-jobs/claim")).status, 401, "worker key required");
  assert.equal((await new Client({ Authorization: "Bearer wrong" }).req("POST", "/npc-image-jobs/claim")).status, 401);
  const claimed = await worker.req("POST", "/npc-image-jobs/claim");
  assert.equal(claimed.status, 200);
  assert.equal(claimed.data.job.id, queued.data.job.id);
  assert.equal(claimed.data.job.kind, "portrait");
  assert.match(claimed.data.job.prompt, /^Art style: Test house style\.\n\nSetting: The Shatterbelt.*\n\nSubject: A tired station guard\n\nComposition: a portrait/s);
  assert.doesNotMatch(claimed.data.job.prompt, /Faction look/, "no faction, no faction notes");
  assert.equal((await worker.req("POST", "/npc-image-jobs/claim")).data.job, null, "a running job is not handed out twice");

  // A plan limit defers without spending an attempt.
  const deferred = await worker.req("POST", `/npc-image-jobs/${claimed.data.job.id}/fail`, { json: { error: "plan limit", deferSeconds: 1800 } });
  assert.equal(deferred.data.status, "queued");
  assert.equal((await worker.req("POST", "/npc-image-jobs/claim")).data.job, null, "deferred job waits");
  let jobs = await admin.client.req("GET", `/npcs/${mineId}/image-jobs`);
  assert.equal(jobs.data.jobs.portrait.status, "queued");
  assert.equal(jobs.data.jobs.portrait.attempts, 0);
  assert.equal(jobs.data.jobs.portrait.error, "plan limit");

  setNotBeforePast();
  const again = await worker.req("POST", "/npc-image-jobs/claim");
  assert.equal(again.data.job.id, queued.data.job.id);
  const result = await worker.req("POST", `/npc-image-jobs/${again.data.job.id}/result`, { body: makePng(join(work, "ai.png"), 1024, 1536), contentType: "image/png" });
  assert.equal(result.status, 200, JSON.stringify(result.data));
  assert.equal(result.data.status, "done");
  assert.equal((await worker.req("POST", `/npc-image-jobs/${again.data.job.id}/result`, { body: png, contentType: "image/png" })).status, 409, "finished jobs take no more results");
  jobs = await admin.client.req("GET", `/npcs/${mineId}/image-jobs`);
  assert.equal(jobs.data.jobs.portrait.status, "done");
  assert.equal(jobs.data.jobs.portrait.error, null);
  const withAi = await owner.client.req("GET", `/npcs/${mineId}`);
  const aiPath = withAi.data.record.images.portrait.slice(withAi.data.record.images.portrait.indexOf("/npc-media/"));
  assert.equal(imageSize((await anon.req("GET", aiPath)).data), "533x800 image/webp", "generated image goes through the upload pipeline");

  // An ordinary failure is retried until the attempts run out.
  const tokenJob = await admin.client.req("POST", `/npcs/${mineId}/images/token/generate`, { json: { prompt: "A guard token" } });
  assert.equal(tokenJob.status, 202);
  for (let attempt = 1; attempt <= 3; attempt++) {
    setNotBeforePast();
    const c = await worker.req("POST", "/npc-image-jobs/claim");
    assert.equal(c.data.job.kind, "token");
    const f = await worker.req("POST", `/npc-image-jobs/${c.data.job.id}/fail`, { json: { error: `boom ${attempt}` } });
    assert.equal(f.data.status, attempt < 3 ? "queued" : "failed");
  }
  jobs = await admin.client.req("GET", `/npcs/${mineId}/image-jobs`);
  assert.equal(jobs.data.jobs.token.status, "failed");
  assert.equal(jobs.data.jobs.token.error, "boom 3");

  // Faction notes: matched by name or alias, as whole words, longest match wins.
  const guide = await admin.client.req("GET", "/npc-image-style");
  assert.ok(guide.data.factions.some((f) => f.name === "Black Suns"), "default faction notes");
  assert.equal(guide.data.setting, guide.data.defaultSetting);
  assert.equal((await admin.client.req("PUT", "/npc-image-style", { json: { factions: [{ name: "X", notes: "" }] } })).status, 400);
  assert.equal((await admin.client.req("PUT", "/npc-image-style", { json: { factions: { name: "X" } } })).status, 400);
  const custom = await admin.client.req("PUT", "/npc-image-style", {
    json: {
      setting: "Test setting.",
      factions: [
        { name: "Black Suns", aliases: [" ", "Suns"], notes: "Matte black armour." },
        { name: "Suns of Dawn", notes: "Gold robes." },
      ],
    },
  });
  assert.equal(custom.status, 200, JSON.stringify(custom.data));
  assert.deepEqual(custom.data.factions[0].aliases, ["Suns"], "blank aliases dropped");
  assert.equal(custom.data.style, "Test house style.", "fields left out are unchanged");

  const setFaction = async (faction) => {
    const current = (await owner.client.req("GET", `/npcs/${mineId}`)).data.record;
    const put = await owner.client.req("PUT", `/npcs/${mineId}`, { json: { ...current, faction } });
    assert.equal(put.status, 200, JSON.stringify(put.data));
  };
  const lookFor = async (faction) => {
    await setFaction(faction);
    return (await admin.client.req("GET", `/npcs/${mineId}/image-jobs`)).data.factionLook;
  };
  assert.equal(await lookFor("The Black Suns, team Kappa"), "Black Suns");
  assert.equal(await lookFor("suns"), "Black Suns", "alias");
  assert.equal(await lookFor("Suns of Dawn"), "Suns of Dawn", "longest match wins");
  assert.equal(await lookFor("Sunspot Raiders"), null, "whole words only");

  await setFaction("Black Suns");
  const withFaction = await admin.client.req("POST", `/npcs/${mineId}/images/portrait/generate`, { json: { prompt: "A mercenary" } });
  assert.equal(withFaction.status, 202);
  const factionJob = await worker.req("POST", "/npc-image-jobs/claim");
  assert.match(factionJob.data.job.prompt, /\n\nSetting: Test setting\.\n\nFaction look \(Black Suns\): Matte black armour\.\n\nSubject: A mercenary\n\n/);
  await worker.req("POST", `/npc-image-jobs/${factionJob.data.job.id}/fail`, { json: { error: "done testing" } });

  // Resetting returns the defaults.
  const reset = await admin.client.req("PUT", "/npc-image-style", { json: { style: "", setting: "", factions: null } });
  assert.equal(reset.data.style, reset.data.default);
  assert.equal(reset.data.setting, reset.data.defaultSetting);
  assert.deepEqual(reset.data.factions, reset.data.defaultFactions);

  // AI stat-block generation: admins queue, the worker returns questions or NPC drafts.
  const genPast = () => php('$db=new PDO("sqlite:".$argv[1]); $db->exec("UPDATE npc_generate_jobs SET not_before=\'2000-01-01T00:00:00+00:00\'");', dbPath);
  assert.equal((await owner.client.req("POST", "/npcs/generate", { json: { input: { type: "robot" } } })).status, 403, "generation is admin-only");
  assert.equal((await anon.req("POST", "/npcs/generate", { json: { input: {} } })).status, 403, "anonymous: CSRF/auth");
  assert.equal((await admin.client.req("POST", "/npcs/generate", { json: { input: [1, 2] } })).status, 400, "input must be an object");
  assert.equal((await admin.client.req("POST", "/npcs/generate", { json: { input: { description: "x".repeat(13000) } } })).status, 400);
  const gen = await admin.client.req("POST", "/npcs/generate", { json: { input: { type: "human", tiers: [1, 3], description: "Dock gang", allowQuestions: true } } });
  assert.equal(gen.status, 202, JSON.stringify(gen.data));
  const genId = gen.data.job.id;
  assert.equal(gen.data.job.input.tiers[1], 3);
  assert.equal((await owner.client.req("GET", `/npc-generate-jobs/${genId}`)).status, 404, "other users can't see the job");
  assert.equal((await anon.req("POST", "/npc-generate-jobs/claim")).status, 401, "worker key required");
  const gClaim = await worker.req("POST", "/npc-generate-jobs/claim");
  assert.equal(gClaim.data.job.id, genId);
  assert.equal(gClaim.data.job.input.description, "Dock gang");
  assert.ok(gClaim.data.job.setting.length > 0, "setting primer sent to the worker");
  assert.equal((await worker.req("POST", "/npc-generate-jobs/claim")).data.job, null);
  // Questions end the job; the answers come back as a new request.
  const qs = await worker.req("POST", `/npc-generate-jobs/${genId}/result`, {
    json: { kind: "questions", questions: [{ id: "zz", question: "Smugglers or thieves?", kind: "choice", options: ["Smugglers", "Thieves"], assumption: "Smugglers" }] },
  });
  assert.equal(qs.status, 200, JSON.stringify(qs.data));
  let gJob = (await admin.client.req("GET", `/npc-generate-jobs/${genId}`)).data.job;
  assert.equal(gJob.status, "done");
  assert.equal(gJob.result.kind, "questions");
  assert.equal(gJob.result.questions[0].id, "q1");

  const gen2 = await admin.client.req("POST", "/npcs/generate", { json: { input: { type: "human", tiers: [1, 3], answers: [{ id: "q1", question: "Smugglers or thieves?", answer: "" }] } } });
  const g2 = (await worker.req("POST", "/npc-generate-jobs/claim")).data.job;
  assert.equal(g2.id, gen2.data.job.id);
  // An invalid record fails the attempt and saves nothing.
  const bad = await worker.req("POST", `/npc-generate-jobs/${g2.id}/result`, { json: { kind: "npcs", npcs: [{ record: { ...guard, tier: 9 }, notes: [] }] } });
  assert.equal(bad.status, 400);
  assert.equal((await admin.client.req("GET", `/npc-generate-jobs/${g2.id}`)).data.job.status, "queued", "retried");
  genPast();
  const g3 = (await worker.req("POST", "/npc-generate-jobs/claim")).data.job;
  assert.equal(g3.id, g2.id);
  const family = ["family:abc"];
  const saved = await worker.req("POST", `/npc-generate-jobs/${g3.id}/result`, {
    json: {
      kind: "npcs",
      npcs: [
        { record: { ...guard, id: "ignored", name: "Dock Rat", tier: 1, tags: ["ai-draft", ...family], images: { portrait: "https://evil.example/x.png" } }, notes: ["Competencies fitted."] },
        { record: { ...guard, name: "Dock Boss", tier: 3, tags: ["ai-draft", ...family] }, notes: [] },
      ],
      notes: ["Asked for 2."],
    },
  });
  assert.equal(saved.status, 200, JSON.stringify(saved.data));
  gJob = (await admin.client.req("GET", `/npc-generate-jobs/${g3.id}`)).data.job;
  assert.equal(gJob.result.kind, "npcs");
  assert.deepEqual(gJob.result.npcs.map((x) => [x.name, x.tier]), [["Dock Rat", 1], ["Dock Boss", 3]]);
  assert.deepEqual(gJob.result.npcs[0].notes, ["Competencies fitted."]);
  const draftNpc = await admin.client.req("GET", `/npcs/${gJob.result.npcs[0].id}`);
  assert.equal(draftNpc.data.meta.visibility, "private");
  assert.equal(draftNpc.data.meta.owned, true);
  assert.notEqual(draftNpc.data.record.id, "ignored", "server assigns ids");
  assert.equal(draftNpc.data.record.images, undefined, "no image URLs from the worker");
  assert.equal((await owner.client.req("GET", `/npcs/${gJob.result.npcs[0].id}`)).status, 404, "drafts are private");
  const listed = (await admin.client.req("GET", "/npcs?scope=mine")).data.items.find((x) => x.id === gJob.result.npcs[0].id);
  assert.deepEqual(listed.tags, ["ai-draft", "family:abc"], "list includes tags");
  assert.equal((await worker.req("POST", `/npc-generate-jobs/${g3.id}/result`, { json: { kind: "questions", questions: [{ question: "?" }] } })).status, 409);
  // Pending cap per user.
  for (let i = 0; i < 3; i++) assert.equal((await admin.client.req("POST", "/npcs/generate", { json: { input: {} } })).status, 202);
  assert.equal((await admin.client.req("POST", "/npcs/generate", { json: { input: {} } })).status, 429);

  console.log("npc API regression test passed");
}

run()
  .then(cleanup)
  .catch((err) => {
    cleanup();
    console.error(err);
    if (serverLog.trim()) console.error(`--- server log ---\n${serverLog}`);
    process.exit(1);
  });
