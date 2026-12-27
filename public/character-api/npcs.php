<?php

declare(strict_types=1);

// NPC / bestiary storage for the character API. Included from index.php and
// built on its helpers (auth, CSRF, schema validation, DB driver handling).
//
// Records follow sdk/schema/npc-record.v1.json (generated from the sdk's
// NpcRecordV1Schema). Visibility: private (owner only), public (anyone can
// read/copy), official (admin-curated, the shared bestiary).
//
// Images only change through the upload/delete routes: a record PUT keeps the
// stored images, so clients cannot point an NPC at an arbitrary external URL.
// Image files are content-addressed and shared between copies; a file is
// removed only once no NPC references it.

require_once __DIR__ . "/content.php";
require_once __DIR__ . "/npc-image-jobs.php";
require_once __DIR__ . "/npc-generate-jobs.php";

// Below php-fpm post_max_size (8M), which would otherwise drop the body silently.
const NPC_IMAGE_MAX_BYTES = 7 * 1024 * 1024;
// An NPC record (the stat block, without pictures); encounters carry whole copies of these.
const NPC_RECORD_MAX_BYTES = 65536;
const NPCS_MAX_PER_USER = 2000;
const NPC_IMAGE_MAX_PIXELS = 16 * 1024 * 1024;
// kind => [max edge in px, pad to a square]
const NPC_IMAGE_KINDS = [
  "portrait" => [800, false],
  "token" => [512, true],
  // Homebrew handouts (homebrew.php): a page, a map, a photo. Not an NPC image kind.
  "handout" => [2048, false],
];

function ensure_npcs_table(PDO $pdo): void {
  if (is_mysql_driver(db_driver())) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `npcs` (
  `id` VARCHAR(36) PRIMARY KEY,
  `owner_user_id` VARCHAR(36) NULL,
  `visibility` VARCHAR(16) NOT NULL DEFAULT 'private',
  `name` TEXT,
  `tier` INT NOT NULL DEFAULT 0,
  `type` VARCHAR(16) NOT NULL,
  `source_npc_id` VARCHAR(36) NULL,
  `data` LONGTEXT NOT NULL,
  `created_at` VARCHAR(40) NOT NULL,
  `updated_at` VARCHAR(40) NOT NULL
)
SQL
    );
  } else {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS npcs (
  id TEXT PRIMARY KEY,
  owner_user_id TEXT NULL,
  visibility TEXT NOT NULL DEFAULT 'private',
  name TEXT,
  tier INTEGER NOT NULL DEFAULT 0,
  type TEXT NOT NULL,
  source_npc_id TEXT NULL,
  data TEXT NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)
SQL
    );
  }
  create_index_if_missing($pdo, "npcs", "idx_npcs_owner", "owner_user_id");
  create_index_if_missing($pdo, "npcs", "idx_npcs_visibility", "visibility");
}

// ---- validation -------------------------------------------------------------

function validate_npc_record(array $record): array {
  $schema = load_sdk_schema("npc-record.v1.json", "WS_NPC_SCHEMA_PATH");
  if ($schema === []) return ["schema_unavailable"];
  $errors = record_size_errors($record, NPC_RECORD_MAX_BYTES);
  if ($errors) return $errors;
  validate_value($record, $schema, "", $errors);
  if (is_string($record["name"] ?? null) && trim($record["name"]) === "") {
    $errors[] = "name must not be empty";
  }
  if (is_string($record["aiNote"] ?? null) && mb_strlen($record["aiNote"]) > CONTENT_AI_NOTE_MAX) {
    $errors[] = "aiNote is too long (max " . CONTENT_AI_NOTE_MAX . ")";
  }
  return $errors;
}

function npc_meta(array $row, ?array $user, bool $hasValidApiKey, array $authors = []): array {
  return content_meta($row, $user, $hasValidApiKey, $authors) + ["sourceNpcId" => $row["source_npc_id"] ?? null];
}

function npc_decode(array $row): array {
  $decoded = json_decode($row["data"] ?? "", true);
  if (!is_array($decoded)) return [];
  // json_decode turns the empty competencies object into [], which would re-encode as a list.
  if (array_key_exists("competencies", $decoded) && $decoded["competencies"] === []) {
    $decoded["competencies"] = (object)[];
  }
  return $decoded;
}

function npc_encode(array $record): string {
  if (array_key_exists("competencies", $record) && $record["competencies"] === []) {
    $record["competencies"] = (object)[];
  }
  return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function npc_fetch_row(PDO $pdo, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM npcs WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function npc_respond(PDO $pdo, int $code, array $row, ?array $user, bool $hasValidApiKey): void {
  $meta = npc_meta($row, $user, $hasValidApiKey, content_authors($pdo, [$row])) + npc_ai_meta(npc_ai_made_map($pdo, [$row]), $row["id"]);
  respond($code, ["record" => npc_decode($row), "meta" => $meta]);
}

function npc_write(PDO $pdo, array $record, array $columns, bool $insert): array {
  $params = [
    ":id" => $record["id"],
    ":name" => $record["name"],
    ":tier" => (int)$record["tier"],
    ":type" => $record["type"],
    ":data" => npc_encode($record),
    ":updated_at" => $record["updatedAt"],
    ":visibility" => $columns["visibility"],
  ];
  if ($insert) {
    $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO npcs (id, owner_user_id, visibility, name, tier, type, source_npc_id, data, created_at, updated_at)
VALUES (:id, :owner, :visibility, :name, :tier, :type, :source, :data, :created_at, :updated_at)
SQL
    );
    $params[":owner"] = $columns["owner_user_id"];
    $params[":source"] = $columns["source_npc_id"] ?? null;
    $params[":created_at"] = $record["createdAt"];
  } else {
    $stmt = $pdo->prepare(<<<'SQL'
UPDATE npcs SET visibility = :visibility, name = :name, tier = :tier, type = :type, data = :data, updated_at = :updated_at
WHERE id = :id
SQL
    );
  }
  $stmt->execute($params);
  return npc_fetch_row($pdo, $record["id"]);
}

// ---- images ---------------------------------------------------------------------

function npc_media_dir(): string {
  $env = getenv("WS_NPC_MEDIA_DIR");
  return is_string($env) && $env !== "" ? $env : $GLOBALS["controlRoot"] . "/storage/npc-media";
}

function npc_media_base_url(): string {
  $env = getenv("WS_CHARACTER_API_PUBLIC_URL");
  if (is_string($env) && $env !== "") return rtrim($env, "/");
  $scheme = is_secure_request() ? "https" : "http";
  $host = $_SERVER["HTTP_HOST"] ?? "rules-api.whisperspace.com";
  return "{$scheme}://{$host}/character-api";
}

function npc_media_file_from_url(?string $url): ?string {
  if (!is_string($url)) return null;
  return preg_match('#/npc-media/([a-f0-9]{32}\.webp)$#', $url, $m) ? $m[1] : null;
}

/** True for a picture uploaded here: the media address this API hands out, not merely one that ends like it. */
function npc_media_url_is_ours($url): bool {
  return is_string($url)
    && str_starts_with($url, npc_media_base_url() . "/npc-media/")
    && npc_media_file_from_url($url) !== null;
}

function npc_image_files(array $record): array {
  $files = [];
  foreach (array_keys(NPC_IMAGE_KINDS) as $kind) {
    $file = npc_media_file_from_url($record["images"][$kind] ?? null);
    if ($file !== null) $files[] = $file;
  }
  return $files;
}

/** Where media files are referred to (table => column): NPCs, homebrew, module covers, module versions. */
const NPC_MEDIA_REFERENCES = ["npcs" => "data", "homebrew" => "data", "npc_lists" => "module", "npc_list_versions" => "snapshot", "characters" => "data"];

/** Deletes an NPC: it leaves every list, and its pictures go unless something else uses them. */
function npc_delete_row(PDO $pdo, array $row): void {
  $files = npc_image_files(npc_decode($row));
  $pdo->prepare("DELETE FROM npcs WHERE id = :id")->execute([":id" => $row["id"]]);
  npc_lists_forget_npc($pdo, $row["id"]);
  npc_cleanup_media($pdo, $files);
}

/**
 * Delete media files that nothing references any more (copies and versions share files). The names can come from text people
 * wrote, so only ones with a file here are looked for: each takes a search of everything.
 */
function npc_cleanup_media(PDO $pdo, array $files): void {
  foreach (array_unique($files) as $file) {
    if (!is_file(npc_media_dir() . "/" . $file)) continue;
    $count = 0;
    foreach (NPC_MEDIA_REFERENCES as $table => $column) {
      $stmt = $pdo->prepare("SELECT COUNT(*) AS count FROM {$table} WHERE {$column} LIKE :pattern");
      $stmt->execute([":pattern" => "%/npc-media/{$file}%"]);
      $count += (int)($stmt->fetch(PDO::FETCH_ASSOC)["count"] ?? 0);
    }
    if ($count === 0) {
      @unlink(npc_media_dir() . "/" . $file);
    }
  }
}

// Round token frame: a gunmetal ring, as a fraction of the token's width, with a light inner
// bevel and a dark outer edge, lit from above.
const NPC_TOKEN_RING_WIDTH = 0.045;

function npc_mix(array $a, array $b, float $t): array {
  return [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t, $a[2] + ($b[2] - $a[2]) * $t];
}

/** The ring's colour at `u` across its width (0 = inner edge, 1 = outer) and `lift` (-1 bottom .. 1 top). */
function npc_token_ring_colour(float $u, float $lift): array {
  $bevel = [172, 180, 188];
  $metal = [62, 68, 76];
  $edge = [18, 20, 23];
  $colour = $u < 0.18 ? npc_mix($bevel, $metal, $u / 0.18) : ($u > 0.8 ? npc_mix($metal, $edge, ($u - 0.8) / 0.2) : $metal);
  $light = 1 + 0.3 * $lift;
  return [min(255, $colour[0] * $light), min(255, $colour[1] * $light), min(255, $colour[2] * $light)];
}

/**
 * A round token: the centre square of the image (never upscaled, at most $maxEdge), masked
 * to a circle with anti-aliased edges and framed by a ring outside it. Corners are transparent.
 */
function npc_frame_token(GdImage $src, int $width, int $height, int $maxEdge): GdImage {
  $side = min($width, $height);
  $size = max(16, min($maxEdge, $side));
  $c = $size / 2;
  $outer = $c - 0.5;
  $ring = max(2.0, $size * NPC_TOKEN_RING_WIDTH);
  $inner = $outer - $ring;
  // The picture is shrunk to fit inside the ring (1px under it for a seamless edge), so the
  // ring frames it rather than covering its edge.
  $artSize = min($size, (int)ceil(2 * $inner) + 2);
  $artOffset = intdiv($size - $artSize, 2);
  $art = imagecreatetruecolor($size, $size);
  imagecopyresampled($art, $src, $artOffset, $artOffset, intdiv($width - $side, 2), intdiv($height - $side, 2), $artSize, $artSize, $side, $side);

  $out = imagecreatetruecolor($size, $size);
  imagealphablending($out, false);
  imagesavealpha($out, true);
  imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
  for ($y = 0; $y < $size; $y++) {
    $dy = $y + 0.5 - $c;
    $lift = -$dy / $c;
    for ($x = 0; $x < $size; $x++) {
      $dx = $x + 0.5 - $c;
      $d = sqrt($dx * $dx + $dy * $dy);
      $coverage = max(0.0, min(1.0, $outer - $d + 0.5));
      if ($coverage <= 0) continue;
      $artShare = max(0.0, min(1.0, $inner - $d + 0.5));
      $rgb = imagecolorat($art, $x, $y);
      $pixel = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
      if ($artShare < 1) {
        $pixel = npc_mix(npc_token_ring_colour(max(0.0, min(1.0, ($d - $inner) / $ring)), $lift), $pixel, $artShare);
      }
      imagesetpixel($out, $x, $y, imagecolorallocatealpha(
        $out, (int)round($pixel[0]), (int)round($pixel[1]), (int)round($pixel[2]), 127 - (int)round($coverage * 127)
      ));
    }
  }
  imagedestroy($art);
  return $out;
}

/**
 * Decode an uploaded image, resize it for its role and re-encode as WebP. Tokens are
 * framed as round tokens unless $frameToken is false (then padded to a square).
 */
function npc_process_image(string $bytes, string $kind, bool $frameToken = true): string {
  [$maxEdge, $square] = NPC_IMAGE_KINDS[$kind];
  $info = @getimagesizefromstring($bytes);
  if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
    respond_error(415, "unsupported_image", ["message" => "Upload a PNG, JPEG, WebP or GIF image."]);
  }
  [$width, $height] = $info;
  if ($width < 1 || $height < 1 || $width * $height > NPC_IMAGE_MAX_PIXELS) {
    respond_error(413, "image_too_large", ["message" => "Image dimensions are too large."]);
  }
  $src = @imagecreatefromstring($bytes);
  if ($src === false) respond_error(415, "unsupported_image");

  if ($kind === "token" && $frameToken) {
    $dst = npc_frame_token($src, $width, $height, $maxEdge);
    ob_start();
    imagewebp($dst, null, 85);
    $out = (string)ob_get_clean();
    imagedestroy($src);
    imagedestroy($dst);
    if ($out === "") respond_error(500, "image_encode_failed");
    return $out;
  }

  $canvasW = $width;
  $canvasH = $height;
  if ($square) {
    $canvasW = $canvasH = max($width, $height);
  }
  $scale = min(1, $maxEdge / max($canvasW, $canvasH));
  $outW = max(1, (int)round($canvasW * $scale));
  $outH = max(1, (int)round($canvasH * $scale));
  $drawW = max(1, (int)round($width * $scale));
  $drawH = max(1, (int)round($height * $scale));

  $dst = imagecreatetruecolor($outW, $outH);
  imagealphablending($dst, false);
  imagesavealpha($dst, true);
  imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
  imagecopyresampled($dst, $src, intdiv($outW - $drawW, 2), intdiv($outH - $drawH, 2), 0, 0, $drawW, $drawH, $width, $height);

  ob_start();
  imagewebp($dst, null, 85);
  $out = (string)ob_get_clean();
  imagedestroy($src);
  imagedestroy($dst);
  if ($out === "") respond_error(500, "image_encode_failed");
  return $out;
}

function npc_store_image(string $webp): string {
  $dir = npc_media_dir();
  if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
    respond_error(500, "media_storage_unavailable");
  }
  $file = substr(hash("sha256", $webp), 0, 32) . ".webp";
  $path = "{$dir}/{$file}";
  if (!file_exists($path)) {
    $tmp = "{$path}." . bin2hex(random_bytes(4)) . ".tmp";
    if (file_put_contents($tmp, $webp) === false || !rename($tmp, $path)) {
      @unlink($tmp);
      respond_error(500, "media_storage_unavailable");
    }
  }
  return $file;
}

/**
 * A picture sent inside a JSON request (base64; a data: URL is fine), stored as an NPC portrait
 * plus a round token cropped from it: { portrait, token } media file names, or null when none
 * was sent. Errors end the request.
 */
function npc_store_base64_portrait($raw): ?array {
  if ($raw === null || $raw === "") return null;
  if (!is_string($raw)) respond_error(400, "invalid_image", ["message" => "portrait must be a base64 string."]);
  $raw = preg_replace('#^data:[^,]{0,100},#', "", $raw);
  if (strlen($raw) > intdiv(NPC_IMAGE_MAX_BYTES * 4, 3) + 8) {
    respond_error(413, "image_too_large", ["message" => "That image is too large (max 7 MB)."]);
  }
  $bytes = base64_decode($raw, true);
  if ($bytes === false || $bytes === "") respond_error(400, "invalid_image", ["message" => "portrait is not valid base64."]);
  return [
    "portrait" => npc_store_image(npc_process_image($bytes, "portrait")),
    "token" => npc_store_image(npc_process_image($bytes, "token", true)),
  ];
}

/** images for a record from stored media file names. */
function npc_images_from_files(array $files): array {
  $images = [];
  foreach (["portrait", "token"] as $kind) {
    if (!empty($files[$kind])) $images[$kind] = npc_media_base_url() . "/npc-media/" . $files[$kind];
  }
  return $images;
}

function read_upload_body(): string {
  $length = (int)($_SERVER["CONTENT_LENGTH"] ?? 0);
  if ($length > NPC_IMAGE_MAX_BYTES) respond_error(413, "image_too_large", ["maxBytes" => NPC_IMAGE_MAX_BYTES]);
  $bytes = (string)file_get_contents("php://input", false, null, 0, NPC_IMAGE_MAX_BYTES + 1);
  if (strlen($bytes) > NPC_IMAGE_MAX_BYTES) respond_error(413, "image_too_large", ["maxBytes" => NPC_IMAGE_MAX_BYTES]);
  if ($bytes === "") respond_error(400, "empty_upload");
  return $bytes;
}

/**
 * Origins the API will fetch a picture from on a user's behalf (POST /homebrew/media/import):
 * Owlbear Rodeo's image CDN, so a handout picked from someone's Owlbear library can be kept.
 * Only these exact origins, and no redirects, so the API can't be pointed at anything else.
 */
function image_import_origins(): array {
  $raw = getenv("WS_IMAGE_IMPORT_ORIGINS") ?: "https://images.owlbear.rodeo";
  return array_values(array_filter(array_map(fn($o) => rtrim(trim($o), "/"), explode(",", $raw))));
}

/** The picture at $url (one of image_import_origins()), as raw bytes; responds with an error otherwise. */
function fetch_import_image(string $url): string {
  $parts = parse_url($url);
  $scheme = strtolower((string)($parts["scheme"] ?? ""));
  $host = strtolower((string)($parts["host"] ?? ""));
  $origin = "$scheme://$host" . (isset($parts["port"]) ? ":" . $parts["port"] : "");
  if (!$parts || isset($parts["user"]) || isset($parts["pass"]) || preg_match('/[\\\\\s]/', $url)
      || !in_array($origin, image_import_origins(), true)) {
    respond_error(400, "unsupported_image_source", ["message" => "Only pictures from your Owlbear Rodeo library can be copied."]);
  }
  $bytes = "";
  $tooLarge = false;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$bytes, &$tooLarge): int {
      $bytes .= $chunk;
      if (strlen($bytes) > NPC_IMAGE_MAX_BYTES) { $tooLarge = true; return 0; }
      return strlen($chunk);
    },
  ]);
  curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($tooLarge) respond_error(413, "image_too_large", ["maxBytes" => NPC_IMAGE_MAX_BYTES]);
  if ($code !== 200 || $bytes === "") respond_error(422, "image_fetch_failed", ["message" => "Couldn't download that picture."]);
  return $bytes;
}

function handle_npc_media(array $tail): void {
  $file = $tail[1] ?? "";
  if (!preg_match('/^[a-f0-9]{32}\.webp$/', $file)) respond_error(404, "not_found");
  $path = npc_media_dir() . "/" . $file;
  if (!is_file($path)) respond_error(404, "not_found");
  header("Content-Type: image/webp");
  header("Content-Length: " . filesize($path));
  // Content-addressed: a file's bytes never change.
  header("Cache-Control: public, max-age=31536000, immutable");
  header("X-Content-Type-Options: nosniff");
  readfile($path);
  exit;
}

// ---- routes -------------------------------------------------------------------

function npc_list(PDO $pdo, ?array $user, bool $hasValidApiKey): void {
  // ?list=<id>: one of the user's lists or a public one (npc-lists.php, community.php), whatever
  // the scope; only the members the viewer can see.
  if (isset($_GET["list"])) {
    $list = npc_list_fetch_viewable($pdo, (string)$_GET["list"], $user);
    // A module with versions: the viewer's version (modules.php).
    $rows = module_rows_for($pdo, $list, $user, "npcs") ?? npc_list_member_rows($pdo, $list["id"], $user);
    [$rows, $gmHidden] = content_split_gm($rows, $user, content_is_admin($user, $hasValidApiKey));
    npc_list_respond_rows($pdo, $rows, $user, $hasValidApiKey, $gmHidden);
  }
  $scope = strtolower((string)($_GET["scope"] ?? "default"));
  $where = [];
  $params = [];
  $mine = $user !== null && isset($user["id"]);
  switch ($scope) {
    case "official":
      $where[] = "visibility = 'official'";
      break;
    case "public":
      $where[] = "visibility = 'public'";
      break;
    case "mine":
      if (!$mine) respond_error(401, "unauthenticated");
      $where[] = "owner_user_id = :uid";
      $params[":uid"] = $user["id"];
      break;
    case "all":
      if (!content_is_admin($user, $hasValidApiKey)) respond_error(403, "admin_required");
      break;
    case "default":
      $where[] = $mine ? "(visibility = 'official' OR owner_user_id = :uid)" : "visibility = 'official'";
      if ($mine) $params[":uid"] = $user["id"];
      break;
    default:
      respond_error(400, "invalid_scope", ["allowed" => ["default", "official", "public", "mine", "all"]]);
  }
  $sql = "SELECT * FROM npcs" . ($where ? " WHERE " . implode(" AND ", $where) : "") . " ORDER BY tier ASC, name ASC";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  npc_list_respond_rows($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], $user, $hasValidApiKey);
}

/** $gmHidden: how many were left out until GM content is asked for. */
function npc_list_respond_rows(PDO $pdo, array $rows, ?array $user, bool $hasValidApiKey, int $gmHidden = 0): void {
  $authors = content_authors($pdo, $rows);
  $uses = content_uses($pdo, "npc", $rows);
  $drawing = npc_images_pending($pdo, $rows, $user);
  $aiMade = npc_ai_made_map($pdo, $rows);
  $items = [];
  foreach ($rows as $row) {
    $record = npc_decode($row);
    $items[] = [
      "id" => $row["id"],
      "name" => $row["name"],
      "tier" => (int)$row["tier"],
      "type" => $row["type"],
      "whisperTouched" => (bool)($record["whisperTouched"] ?? false),
      "faction" => $record["faction"] ?? null,
      "images" => $record["images"] ?? (object)[],
      "tags" => array_values(array_filter($record["tags"] ?? [], "is_string")),
      "updatedAt" => $row["updated_at"],
      "createdAt" => $row["created_at"],
      "uses" => $uses[$row["id"]] ?? 0,
    ] + (isset($drawing[$row["id"]]) ? ["imagesPending" => true] : []) + (($record["aiUse"] ?? null) === "some" ? ["aiUse" => "some"] : []) + npc_meta($row, $user, $hasValidApiKey, $authors) + npc_ai_meta($aiMade, $row["id"]);
  }
  respond(200, ["items" => $items] + ($gmHidden ? ["gmHidden" => $gmHidden] : []));
}

/** Ids (as keys) among $rows with an AI image still queued or being drawn: your NPCs, or any for an admin. */
function npc_images_pending(PDO $pdo, array $rows, ?array $user): array {
  if (!$user) return [];
  $ids = [];
  foreach ($rows as $row) {
    if (content_is_admin($user, false) || content_owned_by($row, $user)) $ids[] = $row["id"];
  }
  if (!$ids) return [];
  $marks = implode(",", array_fill(0, count($ids), "?"));
  $stmt = $pdo->prepare("SELECT DISTINCT npc_id FROM npc_image_jobs WHERE status IN ('queued', 'running') AND npc_id IN ($marks)");
  $stmt->execute($ids);
  return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [], true);
}

function npc_create(PDO $pdo, bool $hasValidApiKey): void {
  require_csrf_unless_api_key($hasValidApiKey);
  $user = content_require_actor($pdo, $hasValidApiKey);
  $body = parse_body();
  $visibility = content_requested_visibility($body, "private");
  require_content_visibility_allowed($visibility, $user, $hasValidApiKey, "NPCs");
  if (content_is_shared($visibility)) require_can_share($user);
  $now = gmdate("c");
  $body["id"] = is_string($body["id"] ?? null) && $body["id"] !== "" ? $body["id"] : uuid4();
  if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/', $body["id"])) {
    respond_error(400, "invalid_id", ["message" => "id must be 1-36 letters, digits, '-' or '_'."]);
  }
  $body["version"] = 1;
  $body["createdAt"] = $now;
  $body["updatedAt"] = $now;
  unset($body["images"]);
  rate_limit(600, 3600, "npc-write", (string)($user["id"] ?? "api-key"));
  require_owner_room($pdo, "npcs", $user, NPCS_MAX_PER_USER, "npc_limit", "NPCs");
  $errors = validate_npc_record($body);
  if ($errors) respond_error(400, "validation_failed", $errors);
  if (npc_fetch_row($pdo, $body["id"])) respond_error(409, "conflict", ["message" => "NPC already exists"]);
  if ($visibility === "official") content_require_ai_free_for_official($pdo, "npc", ["id" => $body["id"], "name" => $body["name"], "data" => npc_encode($body)]);
  $row = npc_write($pdo, $body, ["owner_user_id" => $user["id"] ?? null, "visibility" => $visibility], true);
  npc_respond($pdo, 201, $row, $user, $hasValidApiKey);
}

function npc_update(PDO $pdo, array $row, ?array $user, bool $hasValidApiKey): void {
  $body = parse_body();
  if (($body["id"] ?? $row["id"]) !== $row["id"]) respond_error(400, "id_mismatch");
  $visibility = content_requested_visibility($body, $row["visibility"]);
  require_content_visibility_allowed($visibility, $user, $hasValidApiKey, "NPCs");
  if (content_shares_more($row["visibility"], $visibility)) require_can_share($user);
  content_require_shareable($row, $visibility, $user, $hasValidApiKey);
  licensed_require_shareable($pdo, "npc", $row, $visibility);

  $ifUnmod = get_if_unmodified_since();
  if ($ifUnmod && !isset($_GET["force"])) {
    $remote = strtotime($row["updated_at"] ?? "");
    $client = strtotime($ifUnmod);
    if ($remote && $client && $remote > $client) {
      respond_error(409, "conflict", ["current" => npc_decode($row)]);
    }
  }
  $stored = npc_decode($row);
  $body["id"] = $row["id"];
  $body["version"] = 1;
  $body["createdAt"] = $stored["createdAt"] ?? $row["created_at"];
  $body["updatedAt"] = gmdate("c");
  unset($body["images"]);
  if (!empty($stored["images"])) $body["images"] = $stored["images"];
  rate_limit(600, 3600, "npc-write", (string)($user["id"] ?? "api-key"));
  $errors = validate_npc_record($body);
  if ($errors) respond_error(400, "validation_failed", $errors);
  if ($visibility === "official") content_require_ai_free_for_official($pdo, "npc", ["id" => $row["id"], "name" => $body["name"], "data" => npc_encode($body)]);
  $updated = npc_write($pdo, $body, ["visibility" => $visibility], false);
  npc_respond($pdo, 200, $updated, $user, $hasValidApiKey);
}

function npc_copy(PDO $pdo, array $source, bool $hasValidApiKey): void {
  $user = require_auth($pdo);
  require_owner_room($pdo, "npcs", $user, NPCS_MAX_PER_USER, "npc_limit", "NPCs");
  $record = npc_decode($source);
  $now = gmdate("c");
  $record["id"] = uuid4();
  $record["createdAt"] = $now;
  $record["updatedAt"] = $now;
  $row = npc_write($pdo, $record, [
    "owner_user_id" => $user["id"],
    "visibility" => "private",
    "source_npc_id" => $source["id"],
  ], true);
  // A copy of a stat block our AI drafted was drafted by AI too (its pictures are the same files).
  licensed_copy_mark($pdo, "npc", $source, (string)$row["id"], (string)$user["id"]);
  if (ai_made_ids($pdo, "npc", [$source["id"]])) ai_made_mark($pdo, "npc", $row["id"]);
  npc_respond($pdo, 201, $row, $user, $hasValidApiKey);
}

/** Store (or with null bytes, remove) one image of an NPC; returns the updated row. */
function npc_apply_image(PDO $pdo, array $row, string $kind, ?string $bytes, bool $frameToken = true): array {
  $record = npc_decode($row);
  $previous = npc_media_file_from_url($record["images"][$kind] ?? null);
  $images = is_array($record["images"] ?? null) ? $record["images"] : [];
  if ($bytes === null) {
    unset($images[$kind]);
  } else {
    $file = npc_store_image(npc_process_image($bytes, $kind, $frameToken));
    $images[$kind] = npc_media_base_url() . "/npc-media/" . $file;
  }
  if ($images) $record["images"] = $images;
  else unset($record["images"]);
  $record["updatedAt"] = gmdate("c");
  $updated = npc_write($pdo, $record, ["visibility" => $row["visibility"]], false);
  if ($previous !== null) npc_cleanup_media($pdo, [$previous]);
  return $updated;
}

function npc_set_image(PDO $pdo, array $row, string $kind, ?string $bytes, ?array $user, bool $hasValidApiKey): void {
  // Uploaded tokens get the round frame unless ?frame=0 (an already-finished token image).
  $frame = ($_GET["frame"] ?? "1") !== "0";
  npc_respond($pdo, 200, npc_apply_image($pdo, $row, $kind, $bytes, $frame), $user, $hasValidApiKey);
}

function handle_npcs(PDO $pdo, array $tail, bool $hasValidApiKey): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = current_user($pdo);

  if (count($tail) === 1) {
    if ($method === "GET") npc_list($pdo, $user, $hasValidApiKey);
    if ($method === "POST") npc_create($pdo, $hasValidApiKey);
    respond_error(405, "method_not_allowed");
  }

  // POST /npcs/generate (admin): queue an AI stat-block request (npc-generate-jobs.php).
  if (count($tail) === 2 && $tail[1] === "generate" && $method === "POST") {
    npc_generate_queue($pdo);
  }

  // Reading or copying through a module (?list=): the NPC as the viewer's version of it has it
  // (the live NPC when the list has no versions, or it isn't in the version).
  if (count($tail) === 2 && $method === "GET" && isset($_GET["list"])) {
    $versionRow = module_row_from($pdo, (string)$_GET["list"], $user, "npcs", (string)$tail[1]);
    if ($versionRow !== null) npc_respond($pdo, 200, $versionRow, $user, $hasValidApiKey);
  }
  if (count($tail) === 3 && ($tail[2] ?? null) === "copy" && $method === "POST" && isset($_GET["list"])) {
    $versionRow = module_row_from($pdo, (string)$_GET["list"], $user, "npcs", (string)$tail[1]);
    if ($versionRow !== null) {
      require_csrf();
      npc_copy($pdo, $versionRow, $hasValidApiKey);
    }
  }

  $row = npc_fetch_row($pdo, (string)$tail[1]);
  $reading = (count($tail) === 2 && $method === "GET") || (count($tail) === 3 && $tail[2] === "copy");
  // "Modules only", and not yours: as the module or place you have it from does.
  if ($row && $reading && !content_can_view($row, $user, $hasValidApiKey)) {
    $row = content_shared_module_row($pdo, "npc", $row, $user, isset($_GET["list"]) ? (string)$_GET["list"] : null);
  } elseif ($row && !content_can_view($row, $user, $hasValidApiKey)) {
    $row = null;
  }
  if (!$row) {
    // Private NPCs of other users are indistinguishable from missing ones.
    respond_error(404, "not_found");
  }

  $action = $tail[2] ?? null;
  if ($action === null) {
    if ($method === "GET") npc_respond($pdo, 200, $row, $user, $hasValidApiKey);
    if (!in_array($method, ["PUT", "DELETE"], true)) respond_error(405, "method_not_allowed");
    require_csrf_unless_api_key($hasValidApiKey);
    if (!content_can_edit($row, $user, $hasValidApiKey)) respond_error(403, "forbidden");
    if ($method === "PUT") npc_update($pdo, $row, $user, $hasValidApiKey);
    npc_delete_row($pdo, $row);
    respond(200, ["ok" => true]);
  }

  if ($action === "copy" && count($tail) === 3) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    require_csrf();
    npc_copy($pdo, $row, $hasValidApiKey);
  }

  if ($action === "images" && count($tail) === 5 && $tail[3] === "missing" && $tail[4] === "generate") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    npc_image_generate_missing($pdo, $row, $hasValidApiKey);
  }

  if ($action === "images" && count($tail) === 5 && $tail[4] === "generate" && array_key_exists($tail[3], NPC_IMAGE_KINDS)) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    npc_image_generate($pdo, $row, $tail[3], $hasValidApiKey);
  }

  if ($action === "image-jobs" && count($tail) === 3) {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    require_admin($pdo, $hasValidApiKey);
    $look = npc_image_faction_for($pdo, npc_decode($row)["faction"] ?? null);
    respond(200, ["jobs" => npc_image_jobs_latest($pdo, $row["id"]), "factionLook" => $look["name"] ?? null]);
  }

  if ($action === "images" && count($tail) === 4 && array_key_exists($tail[3], NPC_IMAGE_KINDS)) {
    if (!in_array($method, ["POST", "DELETE"], true)) respond_error(405, "method_not_allowed");
    require_csrf_unless_api_key($hasValidApiKey);
    if (!content_can_edit($row, $user, $hasValidApiKey)) respond_error(403, "forbidden");
    if ($method === "POST") rate_limit(30, 3600, "npc-image-upload");
    npc_set_image($pdo, $row, $tail[3], $method === "POST" ? read_upload_body() : null, $user, $hasValidApiKey);
  }

  respond_error(404, "not_found");
}
