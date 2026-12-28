// Shared harness for the character API regression tests: runs the API on a throwaway SQLite
// DB + media dir with PHP's built-in server, plus a cookie/CSRF-aware client.
// Runs on the Node version cron uses (18), so no getSetCookie().
import { spawn, execFileSync } from "node:child_process";
import { existsSync, mkdtempSync, readFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";
import assert from "node:assert/strict";

export const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../..");
export const ECOSYSTEM = process.env.WS_ECOSYSTEM_ROOT || join(ROOT, "..");
export const PHP = process.env.WS_PHP_BIN || "php8.4";
const MYSQL = process.env.WS_TEST_DB_DRIVER === "mysql";
const noStripe = Object.fromEntries(Object.keys(process.env).filter((k) => k.startsWith("WS_STRIPE_")).map((k) => [k, ""]));

/** Starts the API. `name` labels the temp dir; `extraEnv` adds to the server's env. Returns helpers and `finish(run)`. */
export function startCharacterApi(name, extraEnv = {}) {
  const work = mkdtempSync(join(tmpdir(), `ws-${name}-test-`));
  const dbPath = join(work, "test.sqlite");
  const mediaDir = join(work, "media");
  // A port the OS says is free (a random one could be in use: one did fail the hourly publish, 21 Dec).
  const port = Number(execFileSync(PHP, ["-r", '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];'], { encoding: "utf8" }));
  const base = `http://127.0.0.1:${port}/character-api`;
  const workerKey = "test-worker-key";

  const server = spawn(PHP, ["-S", `127.0.0.1:${port}`, "-t", join(ROOT, "public")], {
    // WS_TEST_DB_DRIVER=mysql (with DB_* set) runs against a throwaway MySQL instead.
    // WS_IGNORE_ENV_FILES: index.php would otherwise load rules-api/.env over this env, and its DB_*
    // settings are the production database's.
    // WS_CHARACTER_API_PUBLIC_URL blank: the hourly publish exports rules-api/.env, and its live URL
    // made this server treat its own media addresses as foreign (test-limits "only our picture kept").
    // WS_STRIPE_* blank for the same reason: no test may ever hold the real payment keys.
    env: { ...process.env, WS_IGNORE_ENV_FILES: "1", WS_CHARACTER_DB_DRIVER: MYSQL ? "mysql" : "sqlite", WS_CHARACTER_DB_PATH: dbPath, WS_NPC_MEDIA_DIR: mediaDir, WS_MODULE_FILES_DIR: join(work, "module-files"), WS_COOKIE_DOMAIN: "", WS_CHARACTER_API_PUBLIC_URL: "", WS_NPC_IMAGE_WORKER_KEY: workerKey, WS_MAIL_CAPTURE_FILE: join(work, "mail.jsonl"), MAIL_FROM: "", TMPDIR: work, ...noStripe, ...extraEnv },
    stdio: ["ignore", "ignore", "pipe"],
  });
  // However this process ends (an error outside the test, Ctrl-C, a timeout), the server goes with it.
  process.on("exit", () => server.kill());
  for (const signal of ["SIGINT", "SIGTERM", "SIGHUP"]) process.once(signal, () => process.exit(130));
  let serverLog = "";
  server.stderr.on("data", (d) => { serverLog += d; });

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
    async req(method, path, { json, body, contentType, headers = {}, redirect = "follow" } = {}) {
      const h = { ...this.headers, ...headers };
      if (this.cookies.size) h.Cookie = [...this.cookies].map(([k, v]) => `${k}=${v}`).join("; ");
      const csrf = this.cookies.get("ws_csrf");
      if (csrf && method !== "GET") h["X-CSRF-Token"] = decodeURIComponent(csrf);
      if (json !== undefined) { h["Content-Type"] = "application/json"; body = JSON.stringify(json); }
      else if (contentType) h["Content-Type"] = contentType;
      const res = await fetch(base + path, { method, headers: h, body, redirect });
      this.absorb(res);
      const type = res.headers.get("content-type") || "";
      const raw = Buffer.from(await res.arrayBuffer());
      // A redirect may say JSON and carry no body.
      const data = type.includes("json") ? (raw.length ? JSON.parse(raw.toString("utf8")) : null) : raw;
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

  /** Runs one SQL statement on the test DB (SQLite or MySQL) with positional parameters; returns its rows. */
  function sql(statement, ...params) {
    const connect = MYSQL
      ? '$db=new PDO("mysql:unix_socket=".getenv("DB_SOCKET").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));'
      : '$db=new PDO("sqlite:".$argv[1]);';
    const out = php(connect + ' $s=$db->prepare($argv[2]); $s->execute(array_slice($argv, 3)); echo json_encode($s->columnCount() ? $s->fetchAll(PDO::FETCH_ASSOC) : []);', dbPath, statement, ...params);
    return JSON.parse(out || "[]");
  }

  /** Clears the API's request counters (rate_limit keeps them under the server's TMPDIR), for long tests. */
  function resetRateLimits() {
    rmSync(join(work, `whisperspace_${process.getuid()}_character_rate`), { recursive: true, force: true });
  }

  function makeAdmin(userId) {
    sql("UPDATE users SET is_admin=1 WHERE id=?", userId);
  }

  function cleanup() {
    server.kill();
    rmSync(work, { recursive: true, force: true });
  }

  /** Waits for the server, runs the test, cleans up; prints the server log on failure. */
  function finish(run, passedMessage) {
    waitForServer()
      .then(run)
      .then(() => { cleanup(); console.log(passedMessage); })
      .catch((err) => {
        cleanup();
        console.error(err);
        if (serverLog.trim()) console.error(`--- server log ---\n${serverLog}`);
        process.exit(1);
      });
  }

  /** The emails the API "sent" so far (needs MAIL_FROM in extraEnv: the server never inherits the real one; nothing leaves the machine). */
  const sentMail = () => {
    const file = join(work, "mail.jsonl");
    return existsSync(file) ? readFileSync(file, "utf8").trim().split("\n").filter(Boolean).map((line) => JSON.parse(line)) : [];
  };
  return { work, dbPath, mediaDir, base, workerKey, Client, signup, php, sql, makeAdmin, resetRateLimits, sentMail, finish };
}
