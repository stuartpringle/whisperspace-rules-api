<?php

declare(strict_types=1);

// AI image generation for NPC portraits and tokens. Included from npcs.php.
//
// The API never runs the image model itself. An admin queues a job here; a
// worker on the host (scripts/npc-image-worker.mjs, run by cron as the user
// whose Codex CLI is logged in to the ChatGPT plan) claims it with
// WS_NPC_IMAGE_WORKER_KEY, draws the picture and posts the bytes back. The
// result goes through the same pipeline as an upload (npc_apply_image), so
// resizing, WebP encoding, shared media files and cleanup are identical.
//
// Admin only: every picture uses the plan's Codex quota.

const NPC_IMAGE_JOB_MAX_ATTEMPTS = 3;
// A claimed job not reported back within this time is assumed lost.
const NPC_IMAGE_JOB_STALE_SECONDS = 15 * 60;
// Plan-limit deferrals stop once a job is this old.
const NPC_IMAGE_JOB_GIVE_UP_SECONDS = 24 * 3600;
const NPC_IMAGE_PROMPT_MAX_CHARS = 2000;
const NPC_IMAGE_STYLE_MAX_CHARS = 1000;
const NPC_IMAGE_STYLE_SETTING = "npc_image_style";
const NPC_IMAGE_DEFAULT_STYLE = "Gritty, grounded science-fiction concept art. Painterly digital illustration with realistic "
  . "proportions and materials, muted colours, cold teal shadows and warm amber highlights, dramatic rim lighting, "
  . "worn and lived-in technology.";
// Framing per image kind, added after the style and the subject.
const NPC_IMAGE_FRAMING = [
  "portrait" => "Composition: a portrait image (about 3:4), head and upper body, the subject facing the viewer, "
    . "with a softly blurred background that suits them.",
  "token" => "Composition: a square image for a virtual tabletop token. The whole subject, centred and filling most of "
    . "the frame, seen from a slightly raised three-quarter angle, with a strong clear silhouette that still reads "
    . "at a small size, on a plain dark background with no scenery.",
];

function ensure_npc_image_tables(PDO $pdo): void {
  if (is_mysql_driver(db_driver())) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `npc_image_jobs` (
  `id` VARCHAR(36) PRIMARY KEY,
  `npc_id` VARCHAR(36) NOT NULL,
  `kind` VARCHAR(16) NOT NULL,
  `prompt` TEXT NOT NULL,
  `status` VARCHAR(16) NOT NULL,
  `attempts` INT NOT NULL DEFAULT 0,
  `error` TEXT NULL,
  `requested_by` VARCHAR(36) NULL,
  `not_before` VARCHAR(40) NOT NULL,
  `claimed_at` VARCHAR(40) NULL,
  `finished_at` VARCHAR(40) NULL,
  `created_at` VARCHAR(40) NOT NULL,
  `updated_at` VARCHAR(40) NOT NULL
)
SQL
    );
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `app_settings` (
  `setting_key` VARCHAR(64) PRIMARY KEY,
  `value` TEXT NOT NULL,
  `updated_by` VARCHAR(36) NULL,
  `updated_at` VARCHAR(40) NOT NULL
)
SQL
    );
  } else {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS npc_image_jobs (
  id TEXT PRIMARY KEY,
  npc_id TEXT NOT NULL,
  kind TEXT NOT NULL,
  prompt TEXT NOT NULL,
  status TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  error TEXT NULL,
  requested_by TEXT NULL,
  not_before TEXT NOT NULL,
  claimed_at TEXT NULL,
  finished_at TEXT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)
SQL
    );
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS app_settings (
  setting_key TEXT PRIMARY KEY,
  value TEXT NOT NULL,
  updated_by TEXT NULL,
  updated_at TEXT NOT NULL
)
SQL
    );
  }
  create_index_if_missing($pdo, "npc_image_jobs", "idx_npc_image_jobs_status", "status");
  create_index_if_missing($pdo, "npc_image_jobs", "idx_npc_image_jobs_npc", "npc_id");
}

// ---- settings -------------------------------------------------------------------

function app_setting_get(PDO $pdo, string $key): ?string {
  $stmt = $pdo->prepare("SELECT value FROM app_settings WHERE setting_key = :k");
  $stmt->execute([":k" => $key]);
  $value = $stmt->fetchColumn();
  return is_string($value) ? $value : null;
}

function app_setting_set(PDO $pdo, string $key, string $value, ?string $userId): void {
  $now = gmdate("c");
  $pdo->prepare("DELETE FROM app_settings WHERE setting_key = :k")->execute([":k" => $key]);
  $pdo->prepare("INSERT INTO app_settings (setting_key, value, updated_by, updated_at) VALUES (:k, :v, :u, :t)")
    ->execute([":k" => $key, ":v" => $value, ":u" => $userId, ":t" => $now]);
}

function npc_image_style(PDO $pdo): string {
  return app_setting_get($pdo, NPC_IMAGE_STYLE_SETTING) ?? NPC_IMAGE_DEFAULT_STYLE;
}

// ---- jobs -----------------------------------------------------------------------

function npc_image_job_public(array $job): array {
  return [
    "id" => $job["id"],
    "npcId" => $job["npc_id"],
    "kind" => $job["kind"],
    "status" => $job["status"],
    "attempts" => (int)$job["attempts"],
    "error" => $job["error"],
    "notBefore" => $job["not_before"],
    "createdAt" => $job["created_at"],
    "updatedAt" => $job["updated_at"],
    "finishedAt" => $job["finished_at"],
  ];
}

function npc_image_job_fetch(PDO $pdo, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM npc_image_jobs WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function npc_image_job_update(PDO $pdo, string $id, array $fields): void {
  $fields["updated_at"] = gmdate("c");
  $sets = [];
  $params = [":id" => $id];
  foreach ($fields as $column => $value) {
    $sets[] = "{$column} = :{$column}";
    $params[":{$column}"] = $value;
  }
  $pdo->prepare("UPDATE npc_image_jobs SET " . implode(", ", $sets) . " WHERE id = :id")->execute($params);
}

/** The latest job per kind for one NPC. */
function npc_image_jobs_latest(PDO $pdo, string $npcId): array {
  $stmt = $pdo->prepare("SELECT * FROM npc_image_jobs WHERE npc_id = :npc ORDER BY created_at DESC");
  $stmt->execute([":npc" => $npcId]);
  $latest = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
    if (!isset($latest[$job["kind"]])) $latest[$job["kind"]] = npc_image_job_public($job);
  }
  return $latest;
}

function npc_image_compose_prompt(PDO $pdo, string $kind, string $subject): string {
  return "Art style: " . npc_image_style($pdo) . "\n\nSubject: " . $subject . "\n\n" . NPC_IMAGE_FRAMING[$kind];
}

/** POST /npcs/:id/images/:kind/generate  { prompt } */
function npc_image_generate(PDO $pdo, array $row, string $kind, bool $hasValidApiKey): void {
  require_csrf_unless_api_key($hasValidApiKey);
  $user = require_admin($pdo, $hasValidApiKey);
  rate_limit(20, 3600, "npc-image-generate");
  $body = parse_body();
  $subject = trim((string)($body["prompt"] ?? ""));
  if ($subject === "") respond_error(400, "prompt_required", ["message" => "Describe what to draw."]);
  if (mb_strlen($subject) > NPC_IMAGE_PROMPT_MAX_CHARS) {
    respond_error(400, "prompt_too_long", ["maxChars" => NPC_IMAGE_PROMPT_MAX_CHARS]);
  }

  $stmt = $pdo->prepare("SELECT * FROM npc_image_jobs WHERE npc_id = :npc AND kind = :kind AND status IN ('queued', 'running')");
  $stmt->execute([":npc" => $row["id"], ":kind" => $kind]);
  $pending = $stmt->fetch(PDO::FETCH_ASSOC);
  if ($pending) {
    respond_error(409, "job_pending", ["message" => "A picture is already being made for this.", "job" => npc_image_job_public($pending)]);
  }

  $now = gmdate("c");
  $job = [
    "id" => uuid4(),
    "npc_id" => $row["id"],
    "kind" => $kind,
    "prompt" => npc_image_compose_prompt($pdo, $kind, $subject),
    "status" => "queued",
    "attempts" => 0,
    "error" => null,
    "requested_by" => $user["id"] ?? null,
    "not_before" => $now,
    "claimed_at" => null,
    "finished_at" => null,
    "created_at" => $now,
    "updated_at" => $now,
  ];
  $columns = array_keys($job);
  $pdo->prepare("INSERT INTO npc_image_jobs (" . implode(", ", $columns) . ") VALUES (:" . implode(", :", $columns) . ")")
    ->execute(array_combine(array_map(fn($c) => ":{$c}", $columns), array_values($job)));
  respond(202, ["job" => npc_image_job_public($job)]);
}

/** GET|PUT /npc-image-style  (admin) */
function handle_npc_image_style(PDO $pdo, bool $hasValidApiKey): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if ($method === "GET") {
    require_admin($pdo, $hasValidApiKey);
    respond(200, ["style" => npc_image_style($pdo), "default" => NPC_IMAGE_DEFAULT_STYLE]);
  }
  if ($method !== "PUT") respond_error(405, "method_not_allowed");
  require_csrf_unless_api_key($hasValidApiKey);
  $user = require_admin($pdo, $hasValidApiKey);
  $style = trim((string)(parse_body()["style"] ?? ""));
  if (mb_strlen($style) > NPC_IMAGE_STYLE_MAX_CHARS) {
    respond_error(400, "style_too_long", ["maxChars" => NPC_IMAGE_STYLE_MAX_CHARS]);
  }
  // Empty resets to the built-in default.
  if ($style === "") {
    $pdo->prepare("DELETE FROM app_settings WHERE setting_key = :k")->execute([":k" => NPC_IMAGE_STYLE_SETTING]);
  } else {
    app_setting_set($pdo, NPC_IMAGE_STYLE_SETTING, $style, $user["id"] ?? null);
  }
  respond(200, ["style" => npc_image_style($pdo), "default" => NPC_IMAGE_DEFAULT_STYLE]);
}

// ---- worker routes ----------------------------------------------------------------

function has_valid_npc_image_worker_key(): bool {
  $expected = trim((string)(getenv("WS_NPC_IMAGE_WORKER_KEY") ?: ""));
  if ($expected === "") return false;
  $provided = get_provided_api_key();
  return $provided !== "" && hash_equals($expected, $provided);
}

/** Return lost jobs to the queue, or fail them once they are out of attempts. */
function npc_image_jobs_recover_stale(PDO $pdo): void {
  $cutoff = gmdate("c", time() - NPC_IMAGE_JOB_STALE_SECONDS);
  $stmt = $pdo->prepare("SELECT * FROM npc_image_jobs WHERE status = 'running' AND claimed_at < :cutoff");
  $stmt->execute([":cutoff" => $cutoff]);
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
    npc_image_job_retry_or_fail($pdo, $job, "The image worker stopped before finishing.");
  }
}

function npc_image_job_retry_or_fail(PDO $pdo, array $job, string $error): void {
  if ((int)$job["attempts"] >= NPC_IMAGE_JOB_MAX_ATTEMPTS) {
    npc_image_job_update($pdo, $job["id"], ["status" => "failed", "error" => $error, "finished_at" => gmdate("c")]);
    return;
  }
  npc_image_job_update($pdo, $job["id"], [
    "status" => "queued",
    "error" => $error,
    "not_before" => gmdate("c", time() + 60),
    "claimed_at" => null,
  ]);
}

function npc_image_require_running_job(PDO $pdo, string $id): array {
  $job = npc_image_job_fetch($pdo, $id);
  if (!$job) respond_error(404, "not_found");
  if ($job["status"] !== "running") respond_error(409, "job_not_running", ["status" => $job["status"]]);
  return $job;
}

function handle_npc_image_jobs(PDO $pdo, array $tail): void {
  if (!has_valid_npc_image_worker_key()) respond_error(401, "worker_key_required");
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");

  // POST /npc-image-jobs/claim: the oldest due job, or {job: null}.
  if (($tail[1] ?? null) === "claim" && count($tail) === 2) {
    npc_image_jobs_recover_stale($pdo);
    $stmt = $pdo->prepare("SELECT * FROM npc_image_jobs WHERE status = 'queued' AND not_before <= :now ORDER BY created_at ASC LIMIT 5");
    $stmt->execute([":now" => gmdate("c")]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
      $claim = $pdo->prepare("UPDATE npc_image_jobs SET status = 'running', attempts = attempts + 1, claimed_at = :claimed, updated_at = :updated WHERE id = :id AND status = 'queued'");
      $now = gmdate("c");
      $claim->execute([":claimed" => $now, ":updated" => $now, ":id" => $job["id"]]);
      if ($claim->rowCount() !== 1) continue;
      respond(200, ["job" => ["id" => $job["id"], "kind" => $job["kind"], "prompt" => $job["prompt"]]]);
    }
    respond(200, ["job" => null]);
  }

  $id = (string)($tail[1] ?? "");
  $action = $tail[2] ?? null;
  if (count($tail) !== 3) respond_error(404, "not_found");

  // POST /npc-image-jobs/:id/result  (raw image body)
  if ($action === "result") {
    $job = npc_image_require_running_job($pdo, $id);
    $bytes = read_upload_body();
    $row = npc_fetch_row($pdo, $job["npc_id"]);
    if (!$row) {
      npc_image_job_update($pdo, $id, ["status" => "failed", "error" => "The NPC was deleted.", "finished_at" => gmdate("c")]);
      respond(200, ["ok" => true, "status" => "failed"]);
    }
    // npc_process_image ends the request on a bad image; mark the job failed first so it doesn't sit "running".
    npc_image_job_update($pdo, $id, ["status" => "failed", "error" => "The generated image could not be processed.", "finished_at" => gmdate("c")]);
    npc_apply_image($pdo, $row, $job["kind"], $bytes);
    npc_image_job_update($pdo, $id, ["status" => "done", "error" => null, "finished_at" => gmdate("c")]);
    respond(200, ["ok" => true, "status" => "done"]);
  }

  // POST /npc-image-jobs/:id/fail  { error, deferSeconds? }
  if ($action === "fail") {
    $job = npc_image_require_running_job($pdo, $id);
    $body = parse_body();
    $error = mb_substr(trim((string)($body["error"] ?? "")) ?: "The image could not be generated.", 0, 500);
    $defer = (int)($body["deferSeconds"] ?? 0);
    if ($defer > 0) {
      // A plan or rate limit: try again later without spending an attempt.
      if (time() - (int)strtotime($job["created_at"]) > NPC_IMAGE_JOB_GIVE_UP_SECONDS) {
        npc_image_job_update($pdo, $id, ["status" => "failed", "error" => $error, "finished_at" => gmdate("c")]);
      } else {
        npc_image_job_update($pdo, $id, [
          "status" => "queued",
          "error" => $error,
          "attempts" => max(0, (int)$job["attempts"] - 1),
          "not_before" => gmdate("c", time() + min($defer, 6 * 3600)),
          "claimed_at" => null,
        ]);
      }
    } else {
      npc_image_job_retry_or_fail($pdo, $job, $error);
    }
    $after = npc_image_job_fetch($pdo, $id);
    respond(200, ["ok" => true, "status" => $after["status"] ?? null]);
  }

  respond_error(404, "not_found");
}
