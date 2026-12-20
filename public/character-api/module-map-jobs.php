<?php

declare(strict_types=1);

// AI battle maps for modules (admins only: every picture uses the plan's Codex quota). Included
// from index.php after module-files.php. Like NPC pictures (npc-image-jobs.php), the API only
// queues: the host worker (scripts/npc-image-worker.mjs) claims a job with WS_NPC_IMAGE_WORKER_KEY,
// draws it and posts the picture back, which becomes one of the module's files (module-files.php),
// stored and served like an upload. The builder adds it to the module as a map whose grid size
// comes from the picture's width and the squares asked for.
//
//   POST /npc-lists/:id/map-jobs      { description, squares?, aspect?, title? }   queue: { job }   owner + admin
//   GET  /npc-lists/:id/map-jobs/:jid  { job } (with file when done)                              owner
//   POST /module-map-jobs/claim | /:jid/result (raw picture) | /:jid/fail { error, deferSeconds? }  worker

require_once __DIR__ . "/ai-jobs.php";

const MODULE_MAP_JOBS_TABLE = "module_map_jobs";
const MODULE_MAP_ASPECTS = ["landscape" => "a landscape image (about 3:2)", "square" => "a square image", "portrait" => "a portrait image (about 2:3)"];
const MODULE_MAP_PROMPT_MAX = 2000;
const MODULE_MAP_SQUARES_DEFAULT = 20;

function ensure_module_map_jobs_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(40)" : "TEXT";
  $name = $mysql ? "VARCHAR(255)" : "TEXT";
  $q = fn(string $t) => $mysql ? "`{$t}`" : $t;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(MODULE_MAP_JOBS_TABLE)} (
  id {$key} PRIMARY KEY,
  list_id {$key} NOT NULL,
  title {$name} NOT NULL,
  prompt TEXT NOT NULL,
  squares INTEGER NOT NULL,
  file_id {$key} NULL,
  status {$short} NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  error TEXT NULL,
  requested_by {$key} NULL,
  not_before {$short} NOT NULL,
  claimed_at {$short} NULL,
  finished_at {$short} NULL,
  created_at {$short} NOT NULL,
  updated_at {$short} NOT NULL
)
SQL
  );
  create_index_if_missing($pdo, MODULE_MAP_JOBS_TABLE, "idx_module_map_jobs_status", "status");
  create_index_if_missing($pdo, MODULE_MAP_JOBS_TABLE, "idx_module_map_jobs_list", "list_id");
}

/** Ids of a list's files our AI drew (finished map jobs), as a set. */
function module_ai_file_ids(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT file_id FROM " . MODULE_MAP_JOBS_TABLE . " WHERE list_id = :id AND status = 'done' AND file_id IS NOT NULL");
  $stmt->execute([":id" => $listId]);
  return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [], true);
}

/** The picture's description: the house style and setting (as for NPCs), the place, and how a battle map is drawn. */
function module_map_compose_prompt(PDO $pdo, string $description, int $squares, string $aspect): string {
  return implode("\n\n", [
    "Art style: " . npc_image_style($pdo),
    "Setting: " . npc_image_setting($pdo),
    "The place: " . $description,
    "Composition: a top-down battle map for a tabletop roleplaying game, seen from directly above (orthographic: no "
      . "perspective, no horizon, no tilted walls), " . MODULE_MAP_ASPECTS[$aspect] . ". The area spans about {$squares} "
      . "squares across, each square 1.5 metres (5 feet), so doors, furniture, consoles and corridors are drawn to that "
      . "scale: a doorway about one square wide, a corridor one or two. Even, readable lighting and clear floor where "
      . "figures can stand. No grid lines, no text, labels, numbers, legends, compass roses or interface; no people or creatures.",
  ]);
}

function module_map_job_public(PDO $pdo, array $job): array {
  $out = ["id" => $job["id"], "status" => $job["status"], "title" => $job["title"], "squares" => (int)$job["squares"], "error" => $job["error"], "createdAt" => $job["created_at"]];
  if ($job["status"] === "done" && !empty($job["file_id"]) && ($file = module_file_row($pdo, $job["file_id"]))) {
    $out["file"] = module_file_public($file + ["ai" => true]);
  }
  return $out;
}

/** /npc-lists/:id/map-jobs... (the owner; npc-lists.php checked the list and CSRF). */
function handle_module_map_jobs_owner(PDO $pdo, array $list, array $user, array $tail, bool $hasValidApiKey): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if (count($tail) === 3) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    require_admin($pdo, $hasValidApiKey);
    rate_limit(20, 3600, "module-map-generate");
    $body = parse_body();
    $description = trim((string)($body["description"] ?? ""));
    if ($description === "") respond_error(400, "prompt_required", ["message" => "Describe the place to map."]);
    if (mb_strlen($description) > MODULE_MAP_PROMPT_MAX) respond_error(400, "prompt_too_long", ["maxChars" => MODULE_MAP_PROMPT_MAX]);
    $squares = module_int($body["squares"] ?? null, 5, 60) ?? MODULE_MAP_SQUARES_DEFAULT;
    $aspect = is_string($body["aspect"] ?? null) && isset(MODULE_MAP_ASPECTS[$body["aspect"]]) ? $body["aspect"] : "landscape";
    $title = module_text($body["title"] ?? null, 120) ?? mb_substr($description, 0, 60);
    // Room for the picture in the owner's storage (a generated map is a few MB).
    $quota = module_files_quota($pdo, $user["id"]);
    if (module_files_used($pdo, $user["id"]) + 20 * 1024 * 1024 > $quota) respond_error(413, "quota_exceeded", ["quotaBytes" => $quota]);
    $job = ai_job_new([
      "list_id" => $list["id"],
      "title" => $title,
      "prompt" => module_map_compose_prompt($pdo, $description, $squares, $aspect),
      "squares" => $squares,
      "file_id" => null,
      "requested_by" => $user["id"],
    ]);
    ai_job_insert($pdo, MODULE_MAP_JOBS_TABLE, $job);
    respond(202, ["job" => module_map_job_public($pdo, $job)]);
  }
  if (count($tail) === 4 && $method === "GET") {
    $job = ai_job_fetch($pdo, MODULE_MAP_JOBS_TABLE, (string)$tail[3]);
    if (!$job || $job["list_id"] !== $list["id"]) respond_error(404, "not_found");
    respond(200, ["job" => module_map_job_public($pdo, $job)]);
  }
  respond_error(404, "not_found");
}

/** /module-map-jobs/... (the host worker). */
function handle_module_map_jobs_worker(PDO $pdo, array $tail): void {
  if (!has_valid_ai_worker_key()) respond_error(401, "worker_key_required");
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");
  if (($tail[1] ?? null) === "claim" && count($tail) === 2) {
    $job = ai_job_claim_next($pdo, MODULE_MAP_JOBS_TABLE, "The image worker stopped before finishing.");
    respond(200, ["job" => $job ? ["id" => $job["id"], "kind" => "map", "prompt" => $job["prompt"], "reference" => null] : null]);
  }
  if (count($tail) !== 3) respond_error(404, "not_found");
  $job = ai_job_require_running($pdo, MODULE_MAP_JOBS_TABLE, (string)$tail[1]);
  if ($tail[2] === "fail") ai_job_worker_fail($pdo, MODULE_MAP_JOBS_TABLE, $job, "The map could not be drawn.");
  if ($tail[2] !== "result") respond_error(404, "not_found");

  $fail = function (string $error) use ($pdo, $job) {
    ai_job_finish($pdo, MODULE_MAP_JOBS_TABLE, $job["id"], "failed", $error);
    respond(200, ["ok" => true, "status" => "failed"]);
  };
  $stmt = $pdo->prepare("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $job["list_id"]]);
  $list = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$list) $fail("The module was deleted.");

  // The picture becomes one of the module's files, checked like an upload.
  $id = uuid4();
  $part = module_file_part_path($id);
  $in = fopen("php://input", "rb");
  $out = fopen($part, "wb");
  $max = MODULE_FILE_TYPES["image/png"]["max"];
  $written = ($in && $out) ? stream_copy_to_stream($in, $out, $max + 1) : false;
  if ($out) fclose($out);
  $info = $written ? @getimagesize($part) : false;
  $mime = $info["mime"] ?? "";
  if (!$written || $written > $max || !isset(MODULE_FILE_TYPES[$mime]) || !MODULE_FILE_TYPES[$mime]["image"] || !module_file_magic_ok($part, $mime)) {
    @unlink($part);
    $fail("The generated picture could not be read.");
  }
  $slug = trim(preg_replace('/[^a-z0-9]+/', "-", strtolower($job["title"])) ?? "", "-") ?: "map";
  $row = [
    "id" => $id, "list_id" => $list["id"], "user_id" => $list["owner_user_id"], "name" => mb_substr($slug, 0, 60) . "." . MODULE_FILE_TYPES[$mime]["ext"],
    "mime" => $mime, "bytes" => $written, "width" => (int)$info[0], "height" => (int)$info[1], "sha256" => hash_file("sha256", $part), "status" => "ready", "created_at" => gmdate("c"),
  ];
  if (!@rename($part, module_file_stored_path($row))) {
    @unlink($part);
    $fail("The picture could not be stored.");
  }
  $pdo->prepare("INSERT INTO " . MODULE_FILES_TABLE . " (id, list_id, user_id, name, mime, bytes, width, height, sha256, status, created_at) VALUES (:id, :list_id, :user_id, :name, :mime, :bytes, :width, :height, :sha256, :status, :created_at)")
    ->execute(array_combine(array_map(fn($k) => ":{$k}", array_keys($row)), array_values($row)));
  ai_job_finish($pdo, MODULE_MAP_JOBS_TABLE, $job["id"], "done", null, ["file_id" => $id]);
  respond(200, ["ok" => true, "status" => "done"]);
}
