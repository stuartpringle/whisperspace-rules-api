#!/usr/bin/env node
// NPC AI worker: draws queued NPC portraits/tokens and module battle maps with
// the Codex CLI's built-in image tool on the ChatGPT plan, and sends them back
// to the character API (public/character-api/npc-image-jobs.php and
// module-map-jobs.php). It also writes
// queued NPC stat blocks (npc-generate-jobs.php): the prompt, the reply schema
// and the rules check come from the sdk (sdk/src/npcGenerate.ts), loaded
// through the sdk's tsx.
//
// Runs on the host as the user whose `codex` is logged in, from cron:
//   * * * * * cd /hdd/sites/whisperspace/rules-api && flock -n /tmp/ws-npc-image-worker.lock node scripts/npc-image-worker.mjs >> storage/npc-image-worker.log 2>&1
// Each run checks for jobs every few seconds for --loop-seconds (default 55),
// so a queued job starts within seconds; a job that is still running keeps the
// lock, and the next cron run simply skips.
//
// Config (rules-api/.env or the environment):
//   WS_NPC_IMAGE_WORKER_KEY  shared secret, the same value the API reads (required)
//   WS_NPC_IMAGE_API_URL     character API base (default https://rules-api.whisperspace.com/character-api)
//   WS_CODEX_BIN             codex executable (default: `codex` from PATH, minus asdf's pinned install folders)
//   WS_ECOSYSTEM_ROOT        workspace root holding sdk/ (default: the folder above rules-api)
// Flags: --once (one job at most, then exit), --loop-seconds N.
import { spawn } from "node:child_process";
import dns from "node:dns";
import net from "node:net";
import { mkdtempSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, extname, join } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..");
const CODEX_TIMEOUT_MS = 10 * 60 * 1000;
const POLL_MS = 5000;
const PLAN_LIMIT_DEFER_S = 30 * 60;
const LIMIT_WORDS = ["usage limit", "rate limit", "limit reached", "quota", "try again at", "credits"];
const IMAGE_TYPES = { ".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg", ".webp": "image/webp" };

function readEnvFile(path) {
  const out = {};
  let text = "";
  try { text = readFileSync(path, "utf8"); } catch { return out; }
  for (const line of text.split("\n")) {
    const m = line.trim().match(/^([A-Z0-9_]+)=(.*)$/);
    if (m) out[m[1]] = m[2].trim().replace(/^(["'])(.*)\1$/, "$2");
  }
  return out;
}

// This host has IPv6 addresses but no IPv6 route out. fetch tries both families with a
// 250 ms window per attempt, so a slow IPv4 connect fell through to IPv6 and failed
// ("fetch failed", ETIMEDOUT). Connect over IPv4 only.
dns.setDefaultResultOrder("ipv4first");
net.setDefaultAutoSelectFamily(false);

const fileEnv = readEnvFile(join(ROOT, ".env"));
const config = (key, fallback = "") => process.env[key] || fileEnv[key] || fallback;
const API = config("WS_NPC_IMAGE_API_URL", "https://rules-api.whisperspace.com/character-api").replace(/\/+$/, "");
const KEY = config("WS_NPC_IMAGE_WORKER_KEY");
const CODEX_BIN = config("WS_CODEX_BIN", "codex");
const ECOSYSTEM = config("WS_ECOSYSTEM_ROOT", join(ROOT, ".."));
// The published rules data on this host (the same files rules-api serves).
const RULES_DIR = join(ROOT, "public", "rules-api", "latest");

const args = process.argv.slice(2);
const once = args.includes("--once");
const loopIdx = args.indexOf("--loop-seconds");
const loopSeconds = loopIdx >= 0 ? Number(args[loopIdx + 1]) : 55;

const log = (...parts) => console.log(new Date().toISOString(), ...parts);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function api(method, path, { json, body, contentType } = {}) {
  const headers = { Authorization: `Bearer ${KEY}` };
  if (json !== undefined) {
    headers["Content-Type"] = "application/json";
    body = JSON.stringify(json);
  } else if (contentType) {
    headers["Content-Type"] = contentType;
  }
  let res;
  for (let attempt = 1; ; attempt++) {
    try {
      res = await fetch(`${API}${path}`, { method, headers, body });
      break;
    } catch (err) {
      // Network errors hide their reason in `cause`.
      const reason = err.cause ? `${err.message} (${err.cause.code ?? err.cause.name}: ${err.cause.message ?? ""})` : err.message;
      if (attempt >= 2) throw new Error(`${method} ${path}: ${reason}`);
      log(`${method} ${path}: ${reason}; retrying`);
      await sleep(2000);
    }
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(`${method} ${path} -> ${res.status} ${JSON.stringify(data)}`);
  return data;
}

/**
 * Without API keys, so codex uses the ChatGPT plan login rather than a key. Also without the
 * asdf install folders that launching node from rules-api (which pins an older Node) put
 * first on PATH: they hold an old codex. The shim then resolves codex from the temp folder,
 * i.e. the user's default Node.
 */
function cliEnv() {
  const env = { ...process.env };
  for (const k of ["OPENAI_API_KEY", "CODEX_API_KEY", "ANTHROPIC_API_KEY", "ANTHROPIC_AUTH_TOKEN", "ASDF_NODEJS_VERSION"]) delete env[k];
  env.PATH = (env.PATH ?? "").split(":").filter((dir) => dir && !dir.includes("/.asdf/installs/")).join(":");
  return env;
}

function runCodex(instruction, cwd, extraArgs = [], sandbox = "workspace-write") {
  return new Promise((resolve) => {
    const child = spawn(
      CODEX_BIN,
      ["exec", "--ephemeral", "--skip-git-repo-check", "--ignore-user-config", "-s", sandbox, "-C", cwd, "--color", "never", ...extraArgs, "-"],
      { cwd, env: cliEnv(), stdio: ["pipe", "pipe", "pipe"] },
    );
    let output = "";
    let timedOut = false;
    const timer = setTimeout(() => { timedOut = true; child.kill("SIGTERM"); }, CODEX_TIMEOUT_MS);
    child.stdout.on("data", (d) => { output += d; });
    child.stderr.on("data", (d) => { output += d; });
    child.on("error", (err) => { output += `\n${err.message}`; });
    child.on("close", (code) => {
      clearTimeout(timer);
      resolve({ code: timedOut ? null : code, output, timedOut });
    });
    child.stdin.end(instruction);
  });
}

function findImage(dir) {
  const preferred = join(dir, "out.png");
  try { if (statSync(preferred).size > 0) return preferred; } catch {}
  // It may have picked another name.
  const found = readdirSync(dir).filter((f) => IMAGE_TYPES[extname(f).toLowerCase()]);
  return found.length ? join(dir, found[0]) : null;
}

async function draw(job) {
  // A reference picture of the subject (e.g. the portrait a token is drawn from) goes in as an
  // attachment; Codex's image tool keeps the subject's look from it.
  const reference = job.reference
    ? "The attached image is a reference picture of this subject. Draw the same character: keep their face, build, " +
      "clothing, colours and distinguishing features, but follow the composition below rather than the reference's framing.\n\n"
    : "";
  const instruction =
    "Use your image generation tool to create exactly one image, then save it in the current folder as out.png. " +
    "No text, letters, captions, logos or watermarks in the image. Don't do anything else; when the file is saved, " +
    `reply with just: out.png\n\n${reference}Image description:\n${job.prompt}`;
  const dir = mkdtempSync(join(tmpdir(), "ws-npc-img-"));
  try {
    const started = Date.now();
    const extra = [];
    if (job.reference) {
      // Outside the output folder, so findImage can't mistake it for the result.
      writeFileSync(`${dir}-reference.png`, Buffer.from(job.reference, "base64"));
      extra.push("-i", `${dir}-reference.png`);
    }
    const r = await runCodex(instruction, dir, extra);
    const file = findImage(dir);
    const tokens = r.output.match(/tokens used\s*\n\s*([\d,]+)/)?.[1];
    log(`job ${job.id} codex exit=${r.code} in ${Math.round((Date.now() - started) / 1000)}s` + (tokens ? `, ${tokens} tokens` : ""));
    if (r.code === 0 && file) {
      return { ok: true, bytes: readFileSync(file), type: IMAGE_TYPES[extname(file).toLowerCase()] };
    }
    const detail = (r.timedOut ? "codex timed out" : r.output.trim().slice(-1500)) || "no image was saved";
    const limited = LIMIT_WORDS.some((w) => detail.toLowerCase().includes(w));
    return { ok: false, limited, error: limited ? `Codex plan limit: ${detail.slice(-300)}` : `Codex failed: ${detail.slice(-400)}` };
  } finally {
    rmSync(dir, { recursive: true, force: true });
    rmSync(`${dir}-reference.png`, { force: true });
  }
}

// ---- stat blocks ------------------------------------------------------------------

let sdkPromise = null;
/** The sdk, loaded once through its own tsx (only when a stat-block job comes in). */
function loadSdk() {
  sdkPromise ??= (async () => {
    const tsx = await import(pathToFileURL(join(ECOSYSTEM, "sdk/node_modules/tsx/dist/esm/api/index.mjs")).href);
    return tsx.tsImport(join(ECOSYSTEM, "sdk/src/index.ts"), import.meta.url);
  })();
  return sdkPromise;
}

const readRules = async (file) => JSON.parse(readFileSync(join(RULES_DIR, file), "utf8"));

/** Runs the model on a stat-block request and fits the reply to the rules. */
async function writeStats(job) {
  const sdk = await loadSdk();
  const input = sdk.sanitizeNpcGenerateInput(job.input);
  const gear = await sdk.loadNpcGearData(readRules);
  const tables = sdk.extractNpcRuleTables(await readRules(sdk.NPC_RULES_CHAPTER_ASSET));
  // Keywords, damage types, conditions, actions, feats, cyberware, hacking and the setting chapter help the model reuse the game's own rules;
  // a missing chapter only leaves that part out.
  const optional = (file) => readRules(file).catch(() => null);
  const [gearChapter, combatChapter, worldChapter, conditionsChapter, featsChapter, hackingChapter, cyberware] = await Promise.all([
    optional(sdk.NPC_GEAR_CHAPTER_ASSET),
    optional(sdk.NPC_COMBAT_CHAPTER_ASSET),
    optional(sdk.NPC_WORLD_CHAPTER_ASSET),
    optional(sdk.NPC_CONDITIONS_CHAPTER_ASSET),
    optional(sdk.NPC_FEATS_CHAPTER_ASSET),
    optional(sdk.NPC_HACKING_CHAPTER_ASSET),
    optional(sdk.NPC_CYBERWARE_ASSET),
  ]);
  const prompt = sdk.buildNpcGeneratePrompt(input, {
    tables,
    gear,
    setting: job.setting || undefined,
    gearRules: gearChapter && combatChapter ? sdk.extractNpcGearRules(gearChapter, combatChapter) : undefined,
    world: worldChapter ? sdk.rulesChapterText(worldChapter) : undefined,
    reference: sdk.extractNpcRulesReference({ conditionsChapter, combatChapter, featsChapter, hackingChapter, cyberware }),
  });
  const dir = mkdtempSync(join(tmpdir(), "ws-npc-gen-"));
  try {
    writeFileSync(join(dir, "schema.json"), JSON.stringify(sdk.NPC_GENERATE_REPLY_SCHEMA));
    const started = Date.now();
    const r = await runCodex(prompt, dir, ["--output-schema", join(dir, "schema.json"), "-o", join(dir, "reply.json")], "read-only");
    const tokens = r.output.match(/tokens used\s*\n\s*([\d,]+)/)?.[1];
    log(`job ${job.id} codex exit=${r.code} in ${Math.round((Date.now() - started) / 1000)}s` + (tokens ? `, ${tokens} tokens` : ""));
    let text = "";
    try { text = readFileSync(join(dir, "reply.json"), "utf8"); } catch {}
    if (r.code !== 0 || !text.trim()) {
      const detail = (r.timedOut ? "codex timed out" : r.output.trim().slice(-1500)) || "no reply";
      const limited = LIMIT_WORDS.some((w) => detail.toLowerCase().includes(w));
      return { ok: false, limited, error: limited ? `Codex plan limit: ${detail.slice(-300)}` : `Codex failed: ${detail.slice(-400)}` };
    }
    let reply;
    try {
      reply = JSON.parse(text.trim().replace(/^```(?:json)?\s*|\s*```$/g, ""));
    } catch {
      return { ok: false, limited: false, error: "The reply was not valid JSON." };
    }
    const out = sdk.normalizeNpcGenerateReply(reply, input, { gear });
    if (out.kind === "questions") return { ok: true, result: { kind: "questions", questions: out.questions } };
    // imageSubject: what the API uses if it draws pictures for them (autoImages).
    const npcs = out.npcs.map((n) => ({ ...n, imageSubject: sdk.buildNpcImagePrompt(n.record) }));
    return { ok: true, result: { kind: "npcs", npcs, notes: out.notes } };
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

async function handleStats(job) {
  log(`job ${job.id}: stat block`);
  let outcome;
  try {
    outcome = await writeStats(job);
  } catch (err) {
    outcome = { ok: false, limited: false, error: `Worker error: ${err.message}` };
  }
  if (outcome.ok) {
    try {
      const res = await api("POST", `/npc-generate-jobs/${job.id}/result`, { json: outcome.result });
      log(`job ${job.id}: ${res.status} (${outcome.result.kind})`);
      return;
    } catch (err) {
      // The API rejected the records (it marks the attempt failed itself).
      log(`job ${job.id}: result rejected: ${err.message.slice(0, 500)}`);
      return;
    }
  }
  log(`job ${job.id}: failed: ${outcome.error}`);
  const res = await api("POST", `/npc-generate-jobs/${job.id}/fail`, {
    json: { error: outcome.error, ...(outcome.limited ? { deferSeconds: PLAN_LIMIT_DEFER_S } : {}) },
  });
  log(`job ${job.id}: now ${res.status}`);
}

// ---- images -------------------------------------------------------------------------

/** Draws one picture job and reports it to its queue (/npc-image-jobs or /module-map-jobs). */
async function handle(job, queue = "/npc-image-jobs") {
  log(`job ${job.id}: ${job.kind}`);
  let outcome;
  try {
    outcome = await draw(job);
  } catch (err) {
    outcome = { ok: false, limited: false, error: `Worker error: ${err.message}` };
  }
  if (outcome.ok) {
    const res = await api("POST", `${queue}/${job.id}/result`, { body: outcome.bytes, contentType: outcome.type });
    log(`job ${job.id}: ${res.status}`);
    return;
  }
  log(`job ${job.id}: failed: ${outcome.error}`);
  const res = await api("POST", `${queue}/${job.id}/fail`, {
    json: { error: outcome.error, ...(outcome.limited ? { deferSeconds: PLAN_LIMIT_DEFER_S } : {}) },
  });
  log(`job ${job.id}: now ${res.status}`);
}

async function main() {
  if (!KEY) {
    console.error("WS_NPC_IMAGE_WORKER_KEY is not set (rules-api/.env or the environment).");
    process.exit(2);
  }
  const deadline = Date.now() + loopSeconds * 1000;
  for (;;) {
    // Stat blocks first: someone is usually waiting on the result in the builder.
    // (A failed claim, e.g. an API without stat-block jobs yet, must not stop image jobs.)
    const stats = await api("POST", "/npc-generate-jobs/claim").then((d) => d.job, (err) => {
      log(`stat-block claim failed: ${err.message.slice(0, 200)}`);
      return null;
    });
    if (stats) {
      await handleStats(stats);
      if (once) return;
      continue;
    }
    // Then maps (an author is waiting in the module editor). Not fatal either: an API without them yet.
    const map = await api("POST", "/module-map-jobs/claim").then((d) => d.job, (err) => {
      log(`map claim failed: ${err.message.slice(0, 200)}`);
      return null;
    });
    if (map) {
      await handle(map, "/module-map-jobs");
      if (once) return;
      continue;
    }
    const { job } = await api("POST", "/npc-image-jobs/claim");
    if (job) {
      await handle(job);
      if (once) return;
      continue;
    }
    if (once || Date.now() + POLL_MS >= deadline) return;
    await sleep(POLL_MS);
  }
}

main().catch((err) => {
  log(`worker error: ${err.message}`);
  process.exit(1);
});
