<?php

declare(strict_types=1);

// Module files: PDFs, maps and pictures a module carries (included from index.php). Stored on the
// server's disk outside the web root (WS_MODULE_FILES_DIR, default rules-api/storage/module-files),
// never at a public address: every download is a signed link, and links are only handed to people
// who may have the file (module_file_visible). That one check is where buying a module will gate
// its files (marketplace codes, .codex/plans/modules-and-marketplace.md).
//
// A file is uploaded in chunks (PHP takes 8 MB a request; Cloudflare 100 MB), then becomes part
// of the module when the module lists it (module["files"], modules.php checks the ids). Versions
// freeze that list. Files nothing refers to (the live module, any version) are removed a day later.
//
//   GET  /npc-lists/:id/files                          the list's files, your storage use and   owner
//                                                       limits: { items, usedBytes, quotaBytes, pdfMaxBytes }
//   POST /npc-lists/:id/files      { name, mime, bytes }  start an upload: { file, chunkSize }   owner
//   PUT  /npc-lists/:id/files/:fid?offset=N  (raw body)  the next chunk: { received }            owner
//   POST /npc-lists/:id/files/:fid/complete             check it and keep it: { file }           owner
//   GET  /community/lists/:id/files/:fid/link?lasting=1  a signed link: { url, expiresAt }   anyone who may
//        (lasting: pictures only, a link that never expires, for Owlbear scenes players load)  have the file
//   GET  /module-files/:fid?exp=&sig=                   the file (any origin; Range requests)    signed link

const MODULE_FILES_TABLE = "module_files";
const MODULE_FILE_CHUNK = 4 * 1024 * 1024;
/** Storage per account: free, and for supporters (anyone who has paid, user_has_paid in supporters.php). */
const MODULE_FILES_QUOTA = 200 * 1024 * 1024;
const MODULE_FILES_QUOTA_SUPPORTER = 2 * 1024 * 1024 * 1024;
/** A PDF on a free account (supporters: MODULE_FILE_TYPES' max). */
const MODULE_FILE_PDF_MAX = 100 * 1024 * 1024;
const MODULE_FILES_PER_LIST = 200;
/** Unreferenced files and unfinished uploads are kept this long (seconds) before they go. */
const MODULE_FILE_GRACE = 86400;
const MODULE_FILE_LINK_TTL = 6 * 3600;
const MODULE_FILE_DIMENSION_MAX = 20000;
/** What can be uploaded: mime => extension, largest size, whether it's a picture. */
const MODULE_FILE_TYPES = [
  "application/pdf" => ["ext" => "pdf", "max" => 300 * 1024 * 1024, "image" => false, "kind" => "pdf"],
  "image/png" => ["ext" => "png", "max" => 50 * 1024 * 1024, "image" => true, "kind" => "image"],
  "image/jpeg" => ["ext" => "jpg", "max" => 50 * 1024 * 1024, "image" => true, "kind" => "image"],
  "image/webp" => ["ext" => "webp", "max" => 50 * 1024 * 1024, "image" => true, "kind" => "image"],
  // Fonts for the module's print style (sdk moduleStyle.ts "file:<id>"); the author vouches that its
  // licence allows embedding.
  "font/woff2" => ["ext" => "woff2", "max" => 5 * 1024 * 1024, "image" => false, "kind" => "font"],
  "font/ttf" => ["ext" => "ttf", "max" => 5 * 1024 * 1024, "image" => false, "kind" => "font"],
  "font/otf" => ["ext" => "otf", "max" => 5 * 1024 * 1024, "image" => false, "kind" => "font"],
];

/** The account's storage in bytes. Over it (files kept from before), nothing new uploads until files go. */
function module_files_quota(PDO $pdo, string $userId): int {
  return user_has_paid($pdo, $userId) ? MODULE_FILES_QUOTA_SUPPORTER : MODULE_FILES_QUOTA;
}

/** The largest file of a type this account may upload. */
function module_file_max(PDO $pdo, string $userId, string $mime): int {
  $max = MODULE_FILE_TYPES[$mime]["max"];
  return $mime === "application/pdf" && !user_has_paid($pdo, $userId) ? min($max, MODULE_FILE_PDF_MAX) : $max;
}

function module_files_dir(): string {
  $env = getenv("WS_MODULE_FILES_DIR");
  return is_string($env) && $env !== "" ? rtrim($env, "/") : $GLOBALS["controlRoot"] . "/storage/module-files";
}

function module_files_subdir(string $name): string {
  $dir = module_files_dir() . "/" . $name;
  if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) respond_error(500, "storage_unavailable");
  return $dir;
}

function ensure_module_files_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(255)" : "TEXT";
  $tiny = $mysql ? "VARCHAR(40)" : "TEXT";
  $big = $mysql ? "BIGINT" : "INTEGER";
  $hash = $mysql ? "CHAR(64)" : "TEXT";
  $q = fn(string $t) => $mysql ? "`{$t}`" : $t;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(MODULE_FILES_TABLE)} (
  id {$key} PRIMARY KEY,
  list_id {$key} NOT NULL,
  user_id {$key} NOT NULL,
  name {$short} NOT NULL,
  mime {$tiny} NOT NULL,
  bytes {$big} NOT NULL,
  width INTEGER NULL,
  height INTEGER NULL,
  sha256 {$hash} NULL,
  status {$tiny} NOT NULL,
  created_at {$tiny} NOT NULL
)
SQL
  );
  create_index_if_missing($pdo, MODULE_FILES_TABLE, "idx_module_files_list", "list_id");
  create_index_if_missing($pdo, MODULE_FILES_TABLE, "idx_module_files_user", "user_id");
}

/** The key links are signed with: WS_MODULE_FILES_SECRET, else one made once and kept beside the files. */
function module_files_secret(): string {
  $env = getenv("WS_MODULE_FILES_SECRET");
  if (is_string($env) && strlen($env) >= 32) return $env;
  $path = module_files_dir() . "/.link-secret";
  $secret = is_file($path) ? trim((string)file_get_contents($path)) : "";
  if (strlen($secret) >= 32) return $secret;
  module_files_subdir("files");
  $secret = bin2hex(random_bytes(32));
  // Two first requests at once: whoever writes first wins, the other reads it back.
  $fh = @fopen($path, "x");
  if ($fh) {
    fwrite($fh, $secret);
    fclose($fh);
    @chmod($path, 0600);
    return $secret;
  }
  $secret = trim((string)file_get_contents($path));
  if (strlen($secret) < 32) respond_error(500, "storage_unavailable");
  return $secret;
}

function module_file_sign(string $fileId, int $exp): string {
  return rtrim(strtr(base64_encode(substr(hash_hmac("sha256", "{$fileId}|{$exp}", module_files_secret(), true), 0, 24)), "+/", "-_"), "=");
}

/** A signed download link; $exp 0: never expires (pictures in Owlbear scenes). */
function module_file_url(string $fileId, int $exp): string {
  return npc_media_base_url() . "/module-files/" . rawurlencode($fileId) . "?exp={$exp}&sig=" . module_file_sign($fileId, $exp);
}

function module_file_stored_path(array $row): string {
  return module_files_subdir("files") . "/" . $row["id"] . "." . MODULE_FILE_TYPES[$row["mime"]]["ext"];
}

function module_file_part_path(string $fileId): string {
  return module_files_subdir("uploads") . "/" . $fileId . ".part";
}

function module_file_public(array $row): array {
  $out = ["id" => $row["id"], "name" => $row["name"], "mime" => $row["mime"], "bytes" => (int)$row["bytes"], "status" => $row["status"], "createdAt" => $row["created_at"]];
  // Drawn by our AI map tool (module-map-jobs.php): a module with it can't say it was made without AI.
  if (!empty($row["ai"])) $out["ai"] = true;
  if ($row["width"] !== null) $out["width"] = (int)$row["width"];
  if ($row["height"] !== null) $out["height"] = (int)$row["height"];
  return $out;
}

function module_file_row(PDO $pdo, string $fileId): ?array {
  $stmt = $pdo->prepare("SELECT * FROM " . MODULE_FILES_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $fileId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

/** Ready files of a list, by id. */
function module_list_files(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT * FROM " . MODULE_FILES_TABLE . " WHERE list_id = :id AND status = 'ready' ORDER BY created_at");
  $stmt->execute([":id" => $listId]);
  $ai = module_ai_file_ids($pdo, $listId);
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $out[$row["id"]] = $row + ["ai" => isset($ai[$row["id"]])];
  return $out;
}

/** File ids a module refers to: its files and their player versions. */
function module_file_refs(?array $module): array {
  $ids = [];
  foreach (is_array($module["files"] ?? null) ? $module["files"] : [] as $file) {
    if (is_string($file["id"] ?? null)) $ids[$file["id"]] = true;
    if (is_string($file["playerFileId"] ?? null)) $ids[$file["playerFileId"]] = true;
  }
  return $ids;
}

/**
 * Remove a list's files nothing refers to (the live module or any version): those older than the
 * grace period, or all of them ($all, when the list itself goes). Unfinished uploads go the same way.
 */
function module_files_sweep(PDO $pdo, string $listId, bool $all = false): void {
  $refs = [];
  if (!$all) {
    $stmt = $pdo->prepare("SELECT module FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
    $stmt->execute([":id" => $listId]);
    $refs = module_file_refs(module_decode($stmt->fetchColumn() ?: null));
    $snaps = $pdo->prepare("SELECT snapshot FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE list_id = :id");
    $snaps->execute([":id" => $listId]);
    foreach ($snaps->fetchAll(PDO::FETCH_COLUMN) ?: [] as $snapshot) {
      $decoded = json_decode((string)$snapshot, true);
      $refs += module_file_refs(is_array($decoded["module"] ?? null) ? $decoded["module"] : null);
    }
  }
  $cutoff = gmdate("c", time() - MODULE_FILE_GRACE);
  $stmt = $pdo->prepare("SELECT * FROM " . MODULE_FILES_TABLE . " WHERE list_id = :id");
  $stmt->execute([":id" => $listId]);
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    if (isset($refs[$row["id"]]) || (!$all && $row["created_at"] > $cutoff)) continue;
    $pdo->prepare("DELETE FROM " . MODULE_FILES_TABLE . " WHERE id = :id")->execute([":id" => $row["id"]]);
    @unlink(module_file_part_path($row["id"]));
    if (isset(MODULE_FILE_TYPES[$row["mime"]])) @unlink(module_file_stored_path($row));
  }
}

/**
 * The file if this viewer may have it, else null: the owner, any of the list's files; anyone else,
 * a file in the module as they're served it (their version, or the live module before the first).
 * Buying a module will gate its files here.
 */
function module_file_visible(PDO $pdo, array $list, ?array $user, string $fileId): ?array {
  $row = module_file_row($pdo, $fileId);
  if (!$row || $row["list_id"] !== $list["id"] || $row["status"] !== "ready") return null;
  // The owner and admins get any of the module's files; others only those its version uses.
  if ($user !== null && (($list["owner_user_id"] ?? null) === $user["id"] || !empty($user["is_admin"]))) return $row;
  $module = module_list_fields($pdo, $list, $user)["module"] ?? null;
  return isset(module_file_refs($module)[$fileId]) ? $row : null;
}

/** How much the user stores (finished and unfinished uploads). */
function module_files_used(PDO $pdo, string $userId): int {
  $stmt = $pdo->prepare("SELECT COALESCE(SUM(bytes), 0) FROM " . MODULE_FILES_TABLE . " WHERE user_id = :id");
  $stmt->execute([":id" => $userId]);
  return (int)$stmt->fetchColumn();
}

/** Whether a file's first bytes are what its type says. */
function module_file_magic_ok(string $path, string $mime): bool {
  $head = (string)@file_get_contents($path, false, null, 0, 16);
  return match ($mime) {
    "application/pdf" => str_starts_with($head, "%PDF-"),
    "image/png" => str_starts_with($head, "\x89PNG\r\n\x1a\n"),
    "image/jpeg" => str_starts_with($head, "\xFF\xD8\xFF"),
    "image/webp" => str_starts_with($head, "RIFF") && substr($head, 8, 4) === "WEBP",
    "font/woff2" => str_starts_with($head, "wOF2"),
    "font/ttf" => str_starts_with($head, "\x00\x01\x00\x00") || str_starts_with($head, "true"),
    "font/otf" => str_starts_with($head, "OTTO"),
    default => false,
  };
}

/** /npc-lists/:id/files... (the owner; npc-lists.php checked the list and CSRF). */
function handle_module_files_owner(PDO $pdo, array $list, array $user, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if (count($tail) === 3) {
    if ($method === "GET") {
      respond(200, [
        "items" => array_values(array_map("module_file_public", module_list_files($pdo, $list["id"]))),
        "usedBytes" => module_files_used($pdo, $user["id"]),
        "quotaBytes" => module_files_quota($pdo, $user["id"]),
        "pdfMaxBytes" => module_file_max($pdo, $user["id"], "application/pdf"),
      ]);
    }
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    rate_limit(300, 3600, "module-file-upload");
    $body = parse_body();
    $mime = $body["mime"] ?? null;
    if (!is_string($mime) || !isset(MODULE_FILE_TYPES[$mime])) respond_error(400, "unsupported_file", ["message" => "Upload PDFs, PNG, JPEG or WebP pictures, or WOFF2, TTF or OTF fonts."]);
    $type = MODULE_FILE_TYPES[$mime];
    $bytes = $body["bytes"] ?? null;
    if (!is_int($bytes) || $bytes < 1) respond_error(400, "invalid_file", ["message" => "The file's size is missing."]);
    $max = module_file_max($pdo, $user["id"], $mime);
    if ($bytes > $max) respond_error(413, "file_too_large", ["maxBytes" => $max]);
    $name = is_string($body["name"] ?? null) ? trim(mb_substr(basename(str_replace("\\", "/", $body["name"])), 0, 200)) : "";
    $name = preg_replace('/[\x00-\x1f\x7f]/u', "", $name) ?: "file." . $type["ext"];
    $count = $pdo->prepare("SELECT COUNT(*) FROM " . MODULE_FILES_TABLE . " WHERE list_id = :id");
    $count->execute([":id" => $list["id"]]);
    if ((int)$count->fetchColumn() >= MODULE_FILES_PER_LIST) respond_error(409, "too_many_files", ["max" => MODULE_FILES_PER_LIST]);
    $quota = module_files_quota($pdo, $user["id"]);
    if (module_files_used($pdo, $user["id"]) + $bytes > $quota) respond_error(413, "quota_exceeded", ["quotaBytes" => $quota]);
    $id = uuid4();
    $pdo->prepare("INSERT INTO " . MODULE_FILES_TABLE . " (id, list_id, user_id, name, mime, bytes, status, created_at) VALUES (:id, :list, :user, :name, :mime, :bytes, 'uploading', :now)")
      ->execute([":id" => $id, ":list" => $list["id"], ":user" => $user["id"], ":name" => $name, ":mime" => $mime, ":bytes" => $bytes, ":now" => gmdate("c")]);
    touch(module_file_part_path($id));
    respond(201, ["file" => module_file_public(module_file_row($pdo, $id)), "chunkSize" => MODULE_FILE_CHUNK]);
  }

  $row = module_file_row($pdo, (string)$tail[3]);
  if (!$row || $row["list_id"] !== $list["id"]) respond_error(404, "not_found");

  if (count($tail) === 4) {
    if ($method !== "PUT") respond_error(405, "method_not_allowed");
    if ($row["status"] !== "uploading") respond_error(409, "already_complete");
    $part = module_file_part_path($row["id"]);
    clearstatcache(true, $part);
    $have = is_file($part) ? (int)filesize($part) : 0;
    $offset = filter_var($_GET["offset"] ?? null, FILTER_VALIDATE_INT);
    // A chunk sent again (the answer was lost): say where to carry on from.
    if ($offset !== $have) respond_error(409, "wrong_offset", ["received" => $have]);
    $in = fopen("php://input", "rb");
    $out = fopen($part, "ab");
    if (!$in || !$out || !flock($out, LOCK_EX)) respond_error(500, "storage_unavailable");
    $written = stream_copy_to_stream($in, $out, MODULE_FILE_CHUNK + 1);
    fflush($out);
    if ($written === false || $written > MODULE_FILE_CHUNK || $have + $written > (int)$row["bytes"]) {
      ftruncate($out, $have);
      flock($out, LOCK_UN);
      fclose($out);
      respond_error(400, "invalid_chunk", ["message" => "Chunks are up to " . MODULE_FILE_CHUNK . " bytes, and no more than the file's size.", "received" => $have]);
    }
    flock($out, LOCK_UN);
    fclose($out);
    respond(200, ["received" => $have + $written]);
  }

  if (count($tail) === 5 && $tail[4] === "complete") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    if ($row["status"] === "ready") respond(200, ["file" => module_file_public($row)]);
    $part = module_file_part_path($row["id"]);
    clearstatcache(true, $part);
    if (!is_file($part) || (int)filesize($part) !== (int)$row["bytes"]) respond_error(409, "incomplete", ["received" => is_file($part) ? (int)filesize($part) : 0]);
    $fail = function (string $message) use ($pdo, $row, $part) {
      @unlink($part);
      $pdo->prepare("DELETE FROM " . MODULE_FILES_TABLE . " WHERE id = :id")->execute([":id" => $row["id"]]);
      respond_error(400, "invalid_file", ["message" => $message]);
    };
    if (!module_file_magic_ok($part, $row["mime"])) $fail("That isn't the kind of file it says it is.");
    $width = $height = null;
    if (MODULE_FILE_TYPES[$row["mime"]]["image"]) {
      $info = @getimagesize($part);
      if (!$info || ($info["mime"] ?? "") !== $row["mime"]) $fail("That picture can't be read.");
      [$width, $height] = [(int)$info[0], (int)$info[1]];
      if ($width < 1 || $height < 1 || $width > MODULE_FILE_DIMENSION_MAX || $height > MODULE_FILE_DIMENSION_MAX) $fail("Pictures can be up to " . MODULE_FILE_DIMENSION_MAX . " pixels a side.");
    }
    $sha = hash_file("sha256", $part);
    if (!@rename($part, module_file_stored_path($row))) respond_error(500, "storage_unavailable");
    $pdo->prepare("UPDATE " . MODULE_FILES_TABLE . " SET status = 'ready', width = :w, height = :h, sha256 = :sha WHERE id = :id")
      ->execute([":w" => $width, ":h" => $height, ":sha" => $sha, ":id" => $row["id"]]);
    respond(200, ["file" => module_file_public(module_file_row($pdo, $row["id"]))]);
  }
  respond_error(404, "not_found");
}

/** GET /community/lists/:id/files/:fid/link (community.php found the list visible to the viewer). */
function handle_module_file_link(PDO $pdo, array $list, ?array $user, string $fileId): void {
  if ($_SERVER["REQUEST_METHOD"] !== "GET") respond_error(405, "method_not_allowed");
  $row = module_file_visible($pdo, $list, $user, $fileId);
  if (!$row) respond_error(404, "not_found");
  $lasting = ($_GET["lasting"] ?? "") === "1";
  if ($lasting && !MODULE_FILE_TYPES[$row["mime"]]["image"]) respond_error(400, "not_a_picture", ["message" => "Only pictures get lasting links."]);
  $exp = $lasting ? 0 : time() + MODULE_FILE_LINK_TTL;
  respond(200, ["url" => module_file_url($row["id"], $exp), "expiresAt" => $lasting ? null : gmdate("c", $exp)]);
}

/** Request paths only served to signed links: any origin may load them (no credentials). */
function is_module_file_path(string $path): bool {
  return preg_match('#^/character-api/module-files/[0-9a-f-]{36}$#', $path) === 1;
}

/** GET|HEAD /module-files/:fid?exp=&sig= : the file, for whoever holds a signed link. */
function handle_module_file_download(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if ($method !== "GET" && $method !== "HEAD") respond_error(405, "method_not_allowed");
  $fileId = (string)($tail[1] ?? "");
  $exp = filter_var($_GET["exp"] ?? null, FILTER_VALIDATE_INT);
  $sig = (string)($_GET["sig"] ?? "");
  if (count($tail) !== 2 || $exp === false || $exp < 0 || !hash_equals(module_file_sign($fileId, $exp), $sig)) respond_error(404, "not_found");
  if ($exp !== 0 && $exp < time()) respond_error(410, "link_expired");
  $row = module_file_row($pdo, $fileId);
  if (!$row || $row["status"] !== "ready" || !isset(MODULE_FILE_TYPES[$row["mime"]])) respond_error(404, "not_found");
  $path = module_file_stored_path($row);
  if (!is_file($path)) respond_error(404, "not_found");
  $size = (int)filesize($path);
  $start = 0;
  $end = $size - 1;
  if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER["HTTP_RANGE"] ?? ""), $m) && ($m[1] !== "" || $m[2] !== "")) {
    if ($m[1] === "") {
      $start = max(0, $size - (int)$m[2]);
    } else {
      $start = (int)$m[1];
      if ($m[2] !== "") $end = min($end, (int)$m[2]);
    }
    if ($start > $end || $start >= $size) {
      header("Content-Range: bytes */{$size}");
      respond_error(416, "range_not_satisfiable");
    }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
  }
  $ascii = preg_replace('/[^A-Za-z0-9._ -]/', "_", $row["name"]) ?: "file";
  header("Content-Type: " . $row["mime"]);
  header("Content-Length: " . ($end - $start + 1));
  header("Accept-Ranges: bytes");
  // Other sites' pages (the builder on another origin, Owlbear) may read these, so pdf.js can fetch a big PDF in ranges.
  header("Access-Control-Expose-Headers: Accept-Ranges, Content-Range, Content-Length, ETag");
  header("Content-Disposition: inline; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($row["name"]));
  header("X-Content-Type-Options: nosniff");
  // A file's bytes never change; lasting links can be kept, expiring ones only briefly.
  header("Cache-Control: " . ($exp === 0 ? "public, max-age=31536000, immutable" : "private, max-age=3600"));
  if (!empty($row["sha256"])) header("ETag: \"" . $row["sha256"] . "\"");
  if ($method === "HEAD") exit;
  @set_time_limit(0);
  $fh = fopen($path, "rb");
  if (!$fh) respond_error(500, "storage_unavailable");
  fseek($fh, $start);
  $left = $end - $start + 1;
  while ($left > 0 && !feof($fh)) {
    $buf = fread($fh, (int)min(1024 * 1024, $left));
    if ($buf === false || $buf === "") break;
    echo $buf;
    $left -= strlen($buf);
    flush();
  }
  fclose($fh);
  exit;
}
