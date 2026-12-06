<?php

declare(strict_types=1);

// AI stat-block generation for the bestiary. Included from npcs.php.
//
// Like images, the API never runs the model: an admin queues a job with a request (the sdk's
// NpcGenerateInput), the host worker (scripts/npc-image-worker.mjs) claims it, builds the
// prompt and fits the reply to the rules with the sdk (npcGenerate.ts), then posts back either
// the model's optional questions or the NPC records. Records are saved here as private drafts
// owned by the requester; the job keeps a short summary for the builder to show.
//
// Admin only for now: every request uses the plan's Codex quota.

require_once __DIR__ . "/ai-jobs.php";

const NPC_GENERATE_JOBS_TABLE = "npc_generate_jobs";
const NPC_GENERATE_INPUT_MAX_BYTES = 12000;
// Pending (queued or running) requests per user.
const NPC_GENERATE_MAX_PENDING = 3;
const NPC_GENERATE_MAX_NPCS = 6;
const NPC_GENERATE_MAX_QUESTIONS = 5;
// Matches the sdk's NPC_GENERATE_DESCRIPTION_MAX.
const NPC_GENERATE_SOURCE_DESCRIPTION_MAX = 2000;

function ensure_npc_generate_tables(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $text = $mysql ? "TEXT" : "TEXT";
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(16)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $int = $mysql ? "INT" : "INTEGER";
  $table = $mysql ? "`" . NPC_GENERATE_JOBS_TABLE . "`" : NPC_GENERATE_JOBS_TABLE;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$table} (
  id {$key} PRIMARY KEY,
  input {$text} NOT NULL,
  status {$short} NOT NULL,
  attempts {$int} NOT NULL DEFAULT 0,
  error {$text} NULL,
  result {$text} NULL,
  requested_by {$key} NULL,
  not_before {$time} NOT NULL,
  claimed_at {$time} NULL,
  finished_at {$time} NULL,
  created_at {$time} NOT NULL,
  updated_at {$time} NOT NULL
)
SQL
  );
  create_index_if_missing($pdo, NPC_GENERATE_JOBS_TABLE, "idx_npc_generate_jobs_status", "status");
  create_index_if_missing($pdo, NPC_GENERATE_JOBS_TABLE, "idx_npc_generate_jobs_requester", "requested_by");
}

function npc_generate_job_public(array $job): array {
  return [
    "id" => $job["id"],
    "status" => $job["status"],
    "attempts" => (int)$job["attempts"],
    "error" => $job["error"],
    "input" => array_diff_key(json_decode($job["input"] ?? "null", true) ?? [], ["_server" => true]),
    "result" => $job["result"] !== null ? json_decode($job["result"], true) : null,
    "notBefore" => $job["not_before"],
    "createdAt" => $job["created_at"],
    "updatedAt" => $job["updated_at"],
    "finishedAt" => $job["finished_at"],
  ];
}

/** A signed-in admin (jobs are tied to a user, who owns the drafts). */
function npc_generate_require_admin_user(PDO $pdo): array {
  $user = current_user($pdo);
  if (!$user) respond_error(401, "unauthenticated");
  if (empty($user["is_admin"])) respond_error(403, "admin_required");
  return $user;
}

/**
 * Queues a request (an sdk NpcGenerateInput; the worker checks and bounds it) for a user, who
 * owns the drafts. Used by the builder and by integrations. Responds with an error when the
 * input is too long or the user already has too many pending.
 */
function npc_generate_enqueue(PDO $pdo, string $userId, $input, array $server = []): array {
  rate_limit(20, 3600, "npc-generate:" . $userId);
  if (!is_array($input) || ($input !== [] && array_is_list($input))) {
    respond_error(400, "invalid_input", ["message" => "input must be an object."]);
  }
  // _server: set by the API only (e.g. pictures the integration uploaded), never by a client.
  unset($input["_server"]);
  if ($server) $input["_server"] = $server;
  // listId: the drafts also go into this list of the user's (checked again when they're saved).
  if (array_key_exists("listId", $input)) {
    $input["listId"] = npc_list_id_from($input["listId"], $pdo, $userId);
    if ($input["listId"] === null) unset($input["listId"]);
  }
  $encoded = json_encode((object)$input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($encoded === false || strlen($encoded) > NPC_GENERATE_INPUT_MAX_BYTES) {
    respond_error(400, "input_too_long", ["maxBytes" => NPC_GENERATE_INPUT_MAX_BYTES]);
  }
  $stmt = $pdo->prepare("SELECT COUNT(*) FROM " . NPC_GENERATE_JOBS_TABLE . " WHERE requested_by = :user AND status IN ('queued', 'running')");
  $stmt->execute([":user" => $userId]);
  if ((int)$stmt->fetchColumn() >= NPC_GENERATE_MAX_PENDING) {
    respond_error(429, "too_many_pending", ["message" => "Wait for your other requests to finish."]);
  }
  $job = ai_job_new(["input" => $encoded, "result" => null, "requested_by" => $userId]);
  ai_job_insert($pdo, NPC_GENERATE_JOBS_TABLE, $job);
  return $job;
}

/** POST /npcs/generate  { input } (builder, admin). */
function npc_generate_queue(PDO $pdo): void {
  require_csrf();
  $user = npc_generate_require_admin_user($pdo);
  $job = npc_generate_enqueue($pdo, $user["id"], parse_body()["input"] ?? null);
  respond(202, ["job" => npc_generate_job_public($job)]);
}

/** Bounded copy of the model's questions (the worker already normalised them). */
function npc_generate_clean_questions($raw): array {
  if (!is_array($raw)) return [];
  $out = [];
  foreach (array_slice($raw, 0, NPC_GENERATE_MAX_QUESTIONS) as $i => $q) {
    if (!is_array($q)) continue;
    $question = mb_substr(trim((string)($q["question"] ?? "")), 0, 300);
    if ($question === "") continue;
    $kind = in_array($q["kind"] ?? "", ["text", "yesno", "choice"], true) ? $q["kind"] : "text";
    $options = [];
    foreach (array_slice(is_array($q["options"] ?? null) ? $q["options"] : [], 0, 4) as $o) {
      $o = mb_substr(trim((string)$o), 0, 120);
      if ($o !== "") $options[] = $o;
    }
    $out[] = [
      "id" => "q" . ($i + 1),
      "question" => $question,
      "kind" => $kind,
      "options" => $kind === "choice" ? $options : [],
      "assumption" => mb_substr(trim((string)($q["assumption"] ?? "")), 0, 300),
    ];
  }
  return $out;
}

function npc_generate_clean_notes($raw, int $max = 20): array {
  if (!is_array($raw)) return [];
  $out = [];
  foreach (array_slice($raw, 0, $max) as $note) {
    $note = mb_substr(trim((string)$note), 0, 300);
    if ($note !== "") $out[] = $note;
  }
  return $out;
}

/**
 * POST /npc-generate-jobs/:id/result
 *   { kind: "questions", questions: [...] }
 *   { kind: "npcs", npcs: [{ record, notes }], notes: [...] }
 * NPCs are validated together and saved only if all pass.
 */
function npc_generate_store_result(PDO $pdo, array $job): void {
  $body = parse_body();
  $kind = $body["kind"] ?? null;

  if ($kind === "questions") {
    $questions = npc_generate_clean_questions($body["questions"] ?? null);
    if (!$questions) respond_error(400, "no_questions");
    $result = ["kind" => "questions", "questions" => $questions];
    ai_job_finish($pdo, NPC_GENERATE_JOBS_TABLE, $job["id"], "done", null, ["result" => json_encode($result, JSON_UNESCAPED_UNICODE)]);
    respond(200, ["ok" => true, "status" => "done"]);
  }

  if ($kind !== "npcs") respond_error(400, "invalid_kind");
  $entries = $body["npcs"] ?? null;
  if (!is_array($entries) || !$entries || !array_is_list($entries) || count($entries) > NPC_GENERATE_MAX_NPCS) {
    respond_error(400, "invalid_npcs");
  }
  $now = gmdate("c");
  $records = [];
  foreach ($entries as $i => $entry) {
    $record = is_array($entry["record"] ?? null) ? $entry["record"] : [];
    $record["id"] = uuid4();
    $record["version"] = 1;
    $record["createdAt"] = $now;
    $record["updatedAt"] = $now;
    unset($record["images"]);
    $errors = validate_npc_record($record);
    if ($errors) {
      $message = "Generated NPC " . ($i + 1) . " was invalid: " . implode("; ", array_slice($errors, 0, 5));
      ai_job_retry_or_fail($pdo, NPC_GENERATE_JOBS_TABLE, $job, $message);
      respond_error(400, "validation_failed", $errors);
    }
    $subject = is_string($entry["imageSubject"] ?? null) ? $entry["imageSubject"] : "";
    $records[] = [$record, npc_generate_clean_notes($entry["notes"] ?? null), $subject];
  }

  // The list the request named, if it is still the requester's.
  $input = json_decode((string)$job["input"], true);
  $listId = is_array($input) && is_string($input["listId"] ?? null) ? $input["listId"] : null;
  // Pictures: an uploaded one (portrait + cropped token now, an AI token from it later), or with
  // autoImages, an AI portrait and then a token drawn from it.
  $pictures = is_array($input["_server"]["pictures"] ?? null) ? $input["_server"]["pictures"] : null;
  foreach (["portrait", "token"] as $kind) {
    $file = $pictures[$kind] ?? null;
    if ($pictures !== null && !(is_string($file) && preg_match('/^[a-f0-9]{32}\.webp$/', $file) && is_file(npc_media_dir() . "/" . $file))) $pictures = null;
  }
  $autoImages = $pictures !== null || (is_array($input) && ($input["autoImages"] ?? false) === true);
  if ($listId !== null) {
    $stmt = $pdo->prepare("SELECT id FROM " . NPC_LISTS_TABLE . " WHERE id = :id AND owner_user_id = :uid");
    $stmt->execute([":id" => $listId, ":uid" => $job["requested_by"]]);
    $listId = $stmt->fetchColumn() ?: null;
  }

  $summary = [];
  $pdo->beginTransaction();
  try {
    foreach ($records as [$record, $notes, $subject]) {
      if ($pictures !== null) $record["images"] = npc_images_from_files($pictures);
      npc_write($pdo, $record, ["owner_user_id" => $job["requested_by"], "visibility" => "private"], true);
      if ($autoImages) npc_image_queue_for_new_npc($pdo, $record, $subject, $job["requested_by"], $pictures["portrait"] ?? null);
      // A full list just doesn't get them; the drafts are still saved.
      if ($listId !== null) npc_list_add($pdo, $listId, $record["id"]);
      $summary[] = ["id" => $record["id"], "name" => $record["name"], "tier" => $record["tier"], "type" => $record["type"], "notes" => $notes];
    }
    $result = ["kind" => "npcs", "npcs" => $summary, "notes" => npc_generate_clean_notes($body["notes"] ?? null)];
    ai_job_finish($pdo, NPC_GENERATE_JOBS_TABLE, $job["id"], "done", null, ["result" => json_encode($result, JSON_UNESCAPED_UNICODE)]);
    $pdo->commit();
  } catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
  }
  respond(200, ["ok" => true, "status" => "done", "npcs" => array_column($summary, "id")]);
}

/**
 * /npc-generate-jobs
 *   GET  /:id            the requester (or an admin): status and result
 *   POST /claim          worker: the oldest due job { id, input, setting }, or null
 *   POST /:id/result     worker: questions or NPCs
 *   POST /:id/fail       worker: { error, deferSeconds? }
 */
function handle_npc_generate_jobs(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];

  if ($method === "GET" && count($tail) === 2) {
    $user = current_user($pdo);
    if (!$user) respond_error(401, "unauthenticated");
    $job = ai_job_fetch($pdo, NPC_GENERATE_JOBS_TABLE, (string)$tail[1]);
    if (!$job || ($job["requested_by"] !== $user["id"] && empty($user["is_admin"]))) respond_error(404, "not_found");
    respond(200, ["job" => npc_generate_job_public($job)]);
  }

  if (!has_valid_ai_worker_key()) respond_error(401, "worker_key_required");
  if ($method !== "POST") respond_error(405, "method_not_allowed");

  if (($tail[1] ?? null) === "claim" && count($tail) === 2) {
    $job = ai_job_claim_next($pdo, NPC_GENERATE_JOBS_TABLE, "The worker stopped before finishing.");
    if (!$job) respond(200, ["job" => null]);
    respond(200, ["job" => [
      "id" => $job["id"],
      "input" => json_decode($job["input"], true),
      "setting" => npc_image_setting($pdo),
    ]]);
  }

  if (count($tail) !== 3) respond_error(404, "not_found");
  $job = ai_job_require_running($pdo, NPC_GENERATE_JOBS_TABLE, (string)$tail[1]);
  if ($tail[2] === "result") npc_generate_store_result($pdo, $job);
  if ($tail[2] === "fail") ai_job_worker_fail($pdo, NPC_GENERATE_JOBS_TABLE, $job, "The NPC could not be generated.");
  respond_error(404, "not_found");
}
