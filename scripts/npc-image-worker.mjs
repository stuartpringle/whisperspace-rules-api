#!/usr/bin/env node
// NPC image worker: draws queued NPC portraits/tokens with the Codex CLI's
// built-in image tool on the ChatGPT plan, and sends them back to the
// character API (public/character-api/npc-image-jobs.php).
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
// Flags: --once (one job at most, then exit), --loop-seconds N.
import { spawn } from "node:child_process";
import { mkdtempSync, readFileSync, readdirSync, rmSync, statSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, extname, join } from "node:path";
import { fileURLToPath } from "node:url";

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

const fileEnv = readEnvFile(join(ROOT, ".env"));
const config = (key, fallback = "") => process.env[key] || fileEnv[key] || fallback;
const API = config("WS_NPC_IMAGE_API_URL", "https://rules-api.whisperspace.com/character-api").replace(/\/+$/, "");
const KEY = config("WS_NPC_IMAGE_WORKER_KEY");
const CODEX_BIN = config("WS_CODEX_BIN", "codex");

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
  const res = await fetch(`${API}${path}`, { method, headers, body });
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

function runCodex(instruction, cwd) {
  return new Promise((resolve) => {
    const child = spawn(
      CODEX_BIN,
      ["exec", "--ephemeral", "--skip-git-repo-check", "--ignore-user-config", "-s", "workspace-write", "-C", cwd, "--color", "never", "-"],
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
  const instruction =
    "Use your image generation tool to create exactly one image, then save it in the current folder as out.png. " +
    "No text, letters, captions, logos or watermarks in the image. Don't do anything else; when the file is saved, " +
    `reply with just: out.png\n\nImage description:\n${job.prompt}`;
  const dir = mkdtempSync(join(tmpdir(), "ws-npc-img-"));
  try {
    const started = Date.now();
    const r = await runCodex(instruction, dir);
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
  }
}

async function handle(job) {
  log(`job ${job.id}: ${job.kind}`);
  let outcome;
  try {
    outcome = await draw(job);
  } catch (err) {
    outcome = { ok: false, limited: false, error: `Worker error: ${err.message}` };
  }
  if (outcome.ok) {
    const res = await api("POST", `/npc-image-jobs/${job.id}/result`, { body: outcome.bytes, contentType: outcome.type });
    log(`job ${job.id}: ${res.status}`);
    return;
  }
  log(`job ${job.id}: failed: ${outcome.error}`);
  const res = await api("POST", `/npc-image-jobs/${job.id}/fail`, {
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
