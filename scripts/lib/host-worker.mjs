// What the host workers share (scripts/npc-image-worker.mjs, scripts/moderation-worker.mjs):
// config from rules-api/.env or the environment, IPv4-only fetch, a logger, and calls to the
// character API with the worker key (WS_NPC_IMAGE_WORKER_KEY, checked by ai-jobs.php).
import dns from "node:dns";
import net from "node:net";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

export const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");

export function readEnvFile(path) {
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
/** A setting from the environment, else rules-api/.env, else $fallback. */
export const config = (key, fallback = "") => process.env[key] || fileEnv[key] || fallback;
export const API = config("WS_NPC_IMAGE_API_URL", "https://rules-api.whisperspace.com/character-api").replace(/\/+$/, "");
export const KEY = config("WS_NPC_IMAGE_WORKER_KEY");

export const log = (...parts) => console.log(new Date().toISOString(), ...parts);
export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** --once and --loop-seconds N (default 55: the worker runs from cron every minute). */
export function loopArgs(argv = process.argv.slice(2)) {
  const loopIdx = argv.indexOf("--loop-seconds");
  return { once: argv.includes("--once"), loopSeconds: loopIdx >= 0 ? Number(argv[loopIdx + 1]) : 55 };
}

/** A call to the character API as the worker; throws on a network error (after one retry) or an error status. */
export async function api(method, path, { json, body, contentType } = {}) {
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
