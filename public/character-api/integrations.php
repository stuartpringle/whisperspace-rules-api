<?php

declare(strict_types=1);

// Integration tokens: let another app act on a user's bestiary without their session.
// First user: The Transcribinator (a Discord session-notes bot), which reads the GM's NPCs for
// its glossary and matching, and asks for new NPCs ("Build stats" / "Generate NPC").
//
// A token is created in the builder (Settings → Connections), shown once and stored hashed.
// Requests send it as "Authorization: Bearer wsi_…" (no cookies, no CSRF). Revoking it (or
// signing in elsewhere) is immediate. Included from index.php.
//
//   Session (builder):  GET /integration-tokens, POST /integration-tokens { name },
//                       DELETE /integration-tokens/:id
//                       (POST with use: "codes": a shop's key, admins only; see product-codes.php)
//   Token:              GET  /integrations/me
//                       GET  /integrations/lists                 the owner's NPC lists (npc-lists.php)
//                       GET  /integrations/npcs[?list=<id>]      their NPCs, or one list's NPCs
//                       POST /integrations/npcs/drafts    { name, source?, listId?, portrait? }
//                       POST /integrations/npcs/generate  { name?, prompt?, tier?, type?, source?, listId?, portrait? }  (owner must be an admin)
//                       POST /integrations/npcs/:id/portrait { portrait }  (one of the owner's NPCs
//                            without a portrait: e.g. one the bot linked to; 409 has_portrait otherwise)
//   portrait: the bot's picture of the NPC (base64). It becomes the portrait, with a token cropped
//   from it (when the NPC has no token); generate also has the AI draw a token from it, or, without
//   one, a portrait and token.
//                       GET  /integrations/npcs/generate/:jobId
//                       PUT|DELETE /integrations/transcribinator { readKey }  (transcribinator.php)

require_once __DIR__ . "/npc-generate-jobs.php";

const INTEGRATION_TOKENS_TABLE = "integration_tokens";
const INTEGRATION_TOKEN_PREFIX = "wsi_";
const INTEGRATION_TOKEN_MAX_PER_USER = 20;
const INTEGRATION_SOURCE_TAG = "transcribinator";
// What a token made for a notes app can do. One made for a shop (use: "codes") can only make unlock codes (product-codes.php).
const INTEGRATION_SCOPES = ["npcs:read", "npcs:draft", "npcs:generate"];

function ensure_integration_tokens_table(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $hash = $mysql ? "VARCHAR(64)" : "TEXT";
  $short = $mysql ? "VARCHAR(255)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $table = $mysql ? "`" . INTEGRATION_TOKENS_TABLE . "`" : INTEGRATION_TOKENS_TABLE;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$table} (
  id {$key} PRIMARY KEY,
  user_id {$key} NOT NULL,
  name {$short} NOT NULL,
  token_hash {$hash} NOT NULL,
  scopes {$short} NOT NULL,
  created_at {$time} NOT NULL,
  last_used_at {$time} NULL,
  revoked_at {$time} NULL
)
SQL
  );
  create_index_if_missing($pdo, INTEGRATION_TOKENS_TABLE, "idx_integration_tokens_hash", "token_hash");
  create_index_if_missing($pdo, INTEGRATION_TOKENS_TABLE, "idx_integration_tokens_user", "user_id");
}

function integration_builder_url(string $path): string {
  $base = rtrim(getenv("WS_BUILDER_URL") ?: "https://builder.whisperspace.com", "/");
  return $base . $path;
}

function integration_token_public(array $row): array {
  return [
    "id" => $row["id"],
    "name" => $row["name"],
    "scopes" => array_values(array_filter(explode(" ", (string)$row["scopes"]))),
    "createdAt" => $row["created_at"],
    "lastUsedAt" => $row["last_used_at"],
  ];
}

// ---- managing tokens (builder session) ----------------------------------------

function handle_integration_tokens(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = require_auth($pdo);

  if ($method === "GET" && count($tail) === 1) {
    $stmt = $pdo->prepare("SELECT * FROM " . INTEGRATION_TOKENS_TABLE . " WHERE user_id = :user AND revoked_at IS NULL ORDER BY created_at DESC");
    $stmt->execute([":user" => $user["id"]]);
    respond(200, ["items" => array_map("integration_token_public", $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [])]);
  }

  if ($method === "POST" && count($tail) === 1) {
    require_browser_session($pdo);
    rate_limit(20, 3600, "integration-token-create");
    $body = parse_body();
    $forCodes = ($body["use"] ?? null) === "codes";
    if ($forCodes && empty($user["is_admin"])) respond_error(403, "admin_required", ["message" => "Only Whisperspace can sell modules for now."]);
    $name = trim((string)($body["name"] ?? ""));
    if ($name === "") $name = $forCodes ? "Shop" : "The Transcribinator";
    $name = mb_substr($name, 0, 80);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM " . INTEGRATION_TOKENS_TABLE . " WHERE user_id = :user AND revoked_at IS NULL");
    $stmt->execute([":user" => $user["id"]]);
    if ((int)$stmt->fetchColumn() >= INTEGRATION_TOKEN_MAX_PER_USER) {
      respond_error(409, "too_many_tokens", ["message" => "Revoke a connection you no longer use first."]);
    }
    $token = INTEGRATION_TOKEN_PREFIX . create_token(24);
    $row = [
      "id" => uuid4(),
      "user_id" => $user["id"],
      "name" => $name,
      "token_hash" => hash_token($token),
      "scopes" => $forCodes ? PRODUCT_CODES_SCOPE : implode(" ", INTEGRATION_SCOPES),
      "created_at" => gmdate("c"),
      "last_used_at" => null,
      "revoked_at" => null,
    ];
    $pdo->prepare("INSERT INTO " . INTEGRATION_TOKENS_TABLE . " (id, user_id, name, token_hash, scopes, created_at, last_used_at, revoked_at) VALUES (:id, :user_id, :name, :token_hash, :scopes, :created_at, :last_used_at, :revoked_at)")
      ->execute(array_combine(array_map(fn($k) => ":$k", array_keys($row)), array_values($row)));
    // The only time the token itself is returned.
    respond(201, ["token" => $token, "item" => integration_token_public($row)]);
  }

  if ($method === "DELETE" && count($tail) === 2) {
    require_csrf();
    $stmt = $pdo->prepare("UPDATE " . INTEGRATION_TOKENS_TABLE . " SET revoked_at = :now WHERE id = :id AND user_id = :user AND revoked_at IS NULL");
    $stmt->execute([":now" => gmdate("c"), ":id" => (string)$tail[1], ":user" => $user["id"]]);
    if ($stmt->rowCount() === 0) respond_error(404, "not_found");
    respond(200, ["ok" => true]);
  }

  respond_error(405, "method_not_allowed");
}

// ---- using a token ------------------------------------------------------------

/** The token's owner (as current_user() shapes a user) plus its scopes, or a 401. */
function integration_require_token(PDO $pdo): array {
  $provided = get_provided_api_key();
  if (!str_starts_with($provided, INTEGRATION_TOKEN_PREFIX)) respond_error(401, "integration_token_required");
  $stmt = $pdo->prepare(<<<'SQL'
SELECT t.id AS token_id, t.name AS token_name, t.scopes, t.last_used_at, u.id AS user_id, u.is_admin
FROM integration_tokens t
JOIN users u ON u.id = t.user_id
WHERE t.token_hash = :hash AND t.revoked_at IS NULL
SQL
  );
  $stmt->execute([":hash" => hash_token($provided)]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) respond_error(401, "invalid_integration_token");
  // Note use at most once a minute.
  $last = strtotime((string)($row["last_used_at"] ?? "")) ?: 0;
  if (time() - $last > 60) {
    $pdo->prepare("UPDATE " . INTEGRATION_TOKENS_TABLE . " SET last_used_at = :now WHERE id = :id")
      ->execute([":now" => gmdate("c"), ":id" => $row["token_id"]]);
  }
  return [
    "id" => $row["user_id"],
    "is_admin" => (bool)$row["is_admin"],
    "token_id" => $row["token_id"],
    "token_name" => $row["token_name"],
    "scopes" => array_values(array_filter(explode(" ", (string)$row["scopes"]))),
  ];
}

function integration_require_scope(array $actor, string $scope): void {
  if (!in_array($scope, $actor["scopes"], true)) respond_error(403, "scope_required", ["scope" => $scope]);
}

/** Bounded { description, whereMet, session, campaign } from a request. */
function integration_source($raw): array {
  if (!is_array($raw)) return [];
  $limits = ["description" => NPC_GENERATE_SOURCE_DESCRIPTION_MAX, "whereMet" => 300, "session" => 40, "campaign" => 120];
  $out = [];
  foreach ($limits as $key => $max) {
    $value = mb_substr(trim((string)($raw[$key] ?? "")), 0, $max);
    if ($value !== "") $out[$key] = $value;
  }
  return $out;
}

/** Same wording as the sdk's sourceNote() (npcGenerate.ts), which AI drafts use. */
function integration_source_note(array $source): string {
  $where = implode(", ", array_filter([$source["whereMet"] ?? "", $source["session"] ?? "", $source["campaign"] ?? ""]));
  $lines = [];
  if ($where !== "") $lines[] = "First met: {$where}.";
  if (($source["description"] ?? "") !== "") $lines[] = "From the session: " . $source["description"];
  return implode("\n", $lines);
}

function integration_npc_summary(array $row, string $userId): array {
  $record = npc_decode($row);
  return [
    "id" => $row["id"],
    // A list can hold official and community NPCs too.
    "owned" => ($row["owner_user_id"] ?? null) === $userId,
    "name" => $row["name"],
    "faction" => $record["faction"] ?? null,
    "type" => $row["type"],
    "tier" => (int)$row["tier"],
    "description" => $record["description"] ?? null,
    "whisperTouched" => (bool)($record["whisperTouched"] ?? false),
    // Media URLs are unguessable and served without auth, so the bot can fetch them as is.
    "portraitUrl" => $record["images"]["portrait"] ?? null,
    "tokenUrl" => $record["images"]["token"] ?? null,
    "url" => integration_builder_url("/bestiary/" . rawurlencode($row["id"])),
    "updatedAt" => $row["updated_at"],
  ];
}

function integration_generate_job_public(array $job): array {
  $result = $job["result"] !== null ? json_decode($job["result"], true) : null;
  $npcs = [];
  if (is_array($result) && ($result["kind"] ?? "") === "npcs") {
    foreach ($result["npcs"] ?? [] as $npc) {
      $npcs[] = [
        "id" => $npc["id"],
        "name" => $npc["name"],
        "url" => integration_builder_url("/bestiary/" . rawurlencode((string)$npc["id"])),
      ];
    }
  }
  return [
    "id" => $job["id"],
    "status" => $job["status"],
    "error" => $job["error"],
    "npcs" => $npcs,
    "createdAt" => $job["created_at"],
    "finishedAt" => $job["finished_at"],
  ];
}

function handle_integrations(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $actor = integration_require_token($pdo);
  $forCodes = in_array(PRODUCT_CODES_SCOPE, $actor["scopes"], true);
  rate_limit($forCodes ? 3000 : 240, 3600, "integration:" . $actor["token_id"]);
  $path = implode("/", array_slice($tail, 1));

  if (($tail[1] ?? null) === "modules") handle_integration_codes($pdo, $actor, $tail);

  if ($method === "GET" && $path === "me") {
    respond(200, [
      "name" => $actor["token_name"],
      "scopes" => $actor["scopes"],
      // AI generation is admin-only for now.
      "canGenerate" => $actor["is_admin"] && in_array("npcs:generate", $actor["scopes"], true),
    ]);
  }

  // The Transcribinator's read key for this account (transcribinator.php).
  if ($path === "transcribinator") {
    integration_require_scope($actor, "npcs:read");
    handle_integration_partner_key($pdo, $actor, $method);
  }

  if ($method === "GET" && $path === "lists") {
    integration_require_scope($actor, "npcs:read");
    $lists = npc_lists_for_user($pdo, $actor);
    respond(200, ["items" => array_map(fn($l) => [
      "id" => $l["id"],
      "name" => $l["name"],
      "description" => $l["description"],
      "count" => $l["count"],
      "updatedAt" => $l["updatedAt"],
    ], $lists)]);
  }

  if ($method === "GET" && $path === "npcs") {
    integration_require_scope($actor, "npcs:read");
    if (isset($_GET["list"])) {
      $list = npc_list_fetch_owned($pdo, (string)$_GET["list"], $actor["id"]);
      $rows = npc_list_member_rows($pdo, $list["id"], $actor);
    } else {
      $stmt = $pdo->prepare("SELECT * FROM npcs WHERE owner_user_id = :user ORDER BY updated_at DESC");
      $stmt->execute([":user" => $actor["id"]]);
      $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    respond(200, ["items" => array_map(fn($row) => integration_npc_summary($row, $actor["id"]), $rows)]);
  }

  if ($method === "POST" && $path === "npcs/drafts") {
    integration_require_scope($actor, "npcs:draft");
    $body = parse_body();
    $name = mb_substr(trim((string)($body["name"] ?? "")), 0, 120);
    if ($name === "") respond_error(400, "name_required");
    $listId = npc_list_id_from($body["listId"] ?? null, $pdo, $actor["id"]);
    $source = integration_source($body["source"] ?? null);
    if (array_key_exists("portrait", $body)) rate_limit(30, 3600, "integration-portrait:" . $actor["token_id"]);
    $pictures = npc_store_base64_portrait($body["portrait"] ?? null);
    $now = gmdate("c");
    // A blank Tier 1 human (like the builder's "New NPC") with the name and where they were met.
    $record = [
      "id" => uuid4(),
      "version" => 1,
      "name" => $name,
      "tier" => 1,
      "type" => "human",
      // Saved as {} (npc_encode); the validator expects the PHP array form.
      "competencies" => [],
      "attacks" => [],
      "armour" => [],
      "specials" => [],
      "tags" => [INTEGRATION_SOURCE_TAG],
      "createdAt" => $now,
      "updatedAt" => $now,
    ];
    $note = integration_source_note($source);
    if ($note !== "") $record["notes"] = $note;
    $errors = validate_npc_record($record);
    if ($errors) respond_error(400, "validation_failed", $errors);
    require_owner_room($pdo, "npcs", $actor, NPCS_MAX_PER_USER, "npc_limit", "NPCs");
    if ($pictures) $record["images"] = npc_images_from_files($pictures);
    $row = npc_write($pdo, $record, ["owner_user_id" => $actor["id"], "visibility" => "private"], true);
    if ($listId !== null) npc_list_add($pdo, $listId, $row["id"]);
    respond(201, [
      "id" => $row["id"],
      "url" => integration_builder_url("/bestiary/" . rawurlencode($row["id"]) . "/edit"),
    ]);
  }

  // The bot's picture for an NPC it linked to. Only fills a missing portrait, never replaces one.
  if ($method === "POST" && preg_match('#^npcs/([A-Za-z0-9-]{1,64})/portrait$#', $path, $m)) {
    integration_require_scope($actor, "npcs:draft");
    $row = npc_fetch_row($pdo, $m[1]);
    if (!$row || ($row["owner_user_id"] ?? null) !== $actor["id"]) respond_error(404, "not_found");
    if ($row["visibility"] === "official" && !$actor["is_admin"]) respond_error(403, "forbidden");
    $record = npc_decode($row);
    if (!empty($record["images"]["portrait"])) {
      respond_error(409, "has_portrait", ["message" => "That NPC already has a portrait.", "portraitUrl" => $record["images"]["portrait"]]);
    }
    $body = parse_body();
    rate_limit(30, 3600, "integration-portrait:" . $actor["token_id"]);
    $pictures = npc_store_base64_portrait($body["portrait"] ?? null);
    if (!$pictures) respond_error(400, "portrait_required");
    $images = is_array($record["images"] ?? null) ? $record["images"] : [];
    $files = npc_images_from_files($pictures);
    $images["portrait"] = $files["portrait"];
    if (empty($images["token"])) $images["token"] = $files["token"];
    $record["images"] = $images;
    $record["updatedAt"] = gmdate("c");
    $updated = npc_write($pdo, $record, ["visibility" => $row["visibility"]], false);
    respond(200, integration_npc_summary($updated, $actor["id"]));
  }

  if ($method === "POST" && $path === "npcs/generate") {
    integration_require_scope($actor, "npcs:generate");
    if (!$actor["is_admin"]) respond_error(403, "admin_required", ["message" => "AI generation is admin-only for now."]);
    $body = parse_body();
    $tier = $body["tier"] ?? null;
    $input = [
      "type" => is_string($body["type"] ?? null) ? $body["type"] : "random",
      "tiers" => is_int($tier) ? [$tier] : [],
      "description" => is_string($body["prompt"] ?? null) ? $body["prompt"] : null,
      "name" => is_string($body["name"] ?? null) ? $body["name"] : null,
      "source" => integration_source($body["source"] ?? null) ?: null,
      "listId" => $body["listId"] ?? null,
      // Nobody is there to answer questions.
      "allowQuestions" => false,
      // Draw a portrait and token too (a token only, when the bot sent its picture).
      "autoImages" => true,
    ];
    if (array_key_exists("portrait", $body)) rate_limit(30, 3600, "integration-portrait:" . $actor["token_id"]);
    $pictures = npc_store_base64_portrait($body["portrait"] ?? null);
    $job = npc_generate_enqueue($pdo, $actor["id"], array_filter($input, fn($v) => $v !== null), $pictures ? ["pictures" => $pictures] : []);
    respond(202, ["job" => integration_generate_job_public($job)]);
  }

  if ($method === "GET" && count($tail) === 4 && $tail[1] === "npcs" && $tail[2] === "generate") {
    integration_require_scope($actor, "npcs:generate");
    $job = ai_job_fetch($pdo, NPC_GENERATE_JOBS_TABLE, (string)$tail[3]);
    if (!$job || $job["requested_by"] !== $actor["id"]) respond_error(404, "not_found");
    respond(200, ["job" => integration_generate_job_public($job)]);
  }

  respond_error(404, "not_found");
}
