<?php

declare(strict_types=1);

header("Content-Type: application/json");

// A request whose fields have the wrong type (say {"email": []}) trips PHP's strict types deep in
// a handler: that is the caller's mistake, so a 400, not a 500. Anything else stays a 500, logged,
// with no detail sent back.
set_exception_handler(function (Throwable $e): void {
  $bad = $e instanceof TypeError || $e instanceof ValueError || $e instanceof JsonException;
  error_log("character-api " . ($bad ? "bad request" : "error") . ": " . get_class($e) . ": " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine());
  if (!headers_sent()) {
    http_response_code($bad ? 400 : 500);
    header("Content-Type: application/json");
  }
  echo json_encode($bad ? ["error" => "invalid_request", "details" => ["A field has the wrong type."]] : ["error" => "server_error"]);
});

function get_allowed_origins(): array {
  $raw = getenv("WS_CHARACTER_ALLOWED_ORIGINS") ?: "";
  if (!is_string($raw) || trim($raw) === "") {
    $raw = "https://whisperspace.com,https://www.whisperspace.com,https://builder.whisperspace.com,https://rules.whisperspace.com,https://docs.whisperspace.com,https://developer.whisperspace.com,https://gm.whisperspace.com,https://obr.whisperspace.com";
  }
  // Owlbear Rodeo's own origins are deliberately absent: our extension runs in frames on its own
  // origin, and trusting owlbear.rodeo would hand our CSRF tokens to any script running there.
  // Unlisted origins (owlbear.rodeo included) get credential-free access only: apply_cors_headers.
  $parts = array_map("trim", explode(",", $raw));
  $out = [];
  foreach ($parts as $origin) {
    if ($origin !== "") $out[$origin] = true;
  }
  return array_keys($out);
}

function normalize_header_name(string $name): string {
  $parts = explode("-", strtolower(trim($name)));
  $parts = array_filter($parts, fn($part) => $part !== "");
  if (!$parts) return "";
  return implode("-", array_map(fn($part) => ucfirst($part), $parts));
}

function get_allowed_cors_headers_value(): string {
  $base = [
    "Content-Type",
    "Authorization",
    "X-CSRF-Token",
    "If-Unmodified-Since",
    "X-WS-OBR-Write-Key",
    "X-WS-OBR-Room-Capability",
    "X-WS-Session",
  ];
  $requestedRaw = $_SERVER["HTTP_ACCESS_CONTROL_REQUEST_HEADERS"] ?? "";
  if (is_string($requestedRaw) && trim($requestedRaw) !== "") {
    foreach (explode(",", $requestedRaw) as $header) {
      $normalized = normalize_header_name($header);
      if ($normalized !== "") $base[] = $normalized;
    }
  }
  $unique = [];
  foreach ($base as $header) $unique[$header] = true;
  return implode(", ", array_keys($unique));
}

/** An http(s) origin, nothing else ("null" from sandboxed frames and file pages isn't one). */
function is_web_origin(string $origin): bool {
  return preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+$#', $origin) === 1;
}

/**
 * Origins we don't list (a Foundry VTT server is at its owner's own address) may call the API
 * without credentials: their requests never use the session cookie (it is dropped here), only the
 * X-WS-Session header a session link gave that page (session-link.php). A page there can't act with
 * a builder login, so there's nothing for it to forge; it can only use a session it was given.
 */
function is_open_origin_request(): bool {
  return (bool)($GLOBALS["ws_open_origin"] ?? false);
}

/** Signing in sets cookies: a page of someone else's mustn't sign a visitor in to an account of its choosing. */
function require_our_own_page(): void {
  if (is_open_origin_request()) respond_error(403, "origin_not_allowed", ["message" => "Sign in from the builder."]);
}

function apply_cors_headers(): bool {
  $origin = $_SERVER["HTTP_ORIGIN"] ?? "";
  if (!is_string($origin) || trim($origin) === "") return true;
  $origin = trim($origin);
  $allowed = get_allowed_origins();
  $listed = in_array($origin, $allowed, true);
  if (!$listed && !is_web_origin($origin)) return false;
  header("Access-Control-Allow-Origin: {$origin}");
  header("Vary: Origin");
  if ($listed) {
    header("Access-Control-Allow-Credentials: true");
  } else {
    $GLOBALS["ws_open_origin"] = true;
    $_COOKIE = [];
  }
  header("Access-Control-Allow-Methods: GET,POST,PUT,PATCH,DELETE,OPTIONS");
  header("Access-Control-Allow-Headers: " . get_allowed_cors_headers_value());
  header("Access-Control-Max-Age: 600");
  return true;
}

// Pictures (npc-media) are public and content-addressed: any site may load them, without
// credentials. Owlbear's own page fetches scene pictures from www.owlbear.rodeo, which may not
// call the rest of the API. Apache sets the same header for these paths (it rewrites CORS here).
function is_public_media_request(): bool {
  $method = $_SERVER["REQUEST_METHOD"] ?? "";
  $path = (string)parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH);
  // Module files (module-files.php) too: only ever served to signed links.
  return in_array($method, ["GET", "HEAD", "OPTIONS"], true)
    && (preg_match('#^/character-api/npc-media/[a-f0-9]{32}\.webp$#', $path) === 1
      || preg_match('#^/character-api/module-files/[0-9a-f-]{36}$#', $path) === 1);
}

if (is_public_media_request()) {
  header("Access-Control-Allow-Origin: *");
  header("Access-Control-Allow-Methods: GET, HEAD, OPTIONS");
} elseif (!apply_cors_headers()) {
  http_response_code(403);
  echo json_encode(["error" => "origin_not_allowed"]);
  exit;
}

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
  http_response_code(204);
  exit;
}

function load_env(string $path): void {
  if (!file_exists($path)) return;
  $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
  if ($lines === false) return;
  foreach ($lines as $line) {
    $trim = trim($line);
    if ($trim === "" || str_starts_with($trim, "#")) continue;
    $parts = explode("=", $trim, 2);
    if (count($parts) !== 2) continue;
    $key = trim($parts[0]);
    $val = trim($parts[1]);
    if ($key === "") continue;
    if ((str_starts_with($val, '"') && str_ends_with($val, '"')) || (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
      $val = substr($val, 1, -1);
    }
    putenv("$key=$val");
    $_ENV[$key] = $val;
  }
}

$controlRoot = realpath(__DIR__ . "/../..");
if (!is_string($controlRoot) || $controlRoot === "") {
  $controlRoot = dirname(__DIR__, 2);
}
$ecosystemRoot = getenv("WS_ECOSYSTEM_ROOT");
if (!is_string($ecosystemRoot) || $ecosystemRoot === "") {
  $ecosystemRoot = "/hdd/sites/whisperspace";
}
$legacyRoot = getenv("WS_LEGACY_ECOSYSTEM_ROOT");
if (!is_string($legacyRoot) || $legacyRoot === "") {
  $legacyRoot = "/hdd/sites/stuartpringle";
}

function first_existing_path(array $paths): ?string {
  foreach ($paths as $path) {
    if (is_string($path) && $path !== "" && file_exists($path)) {
      return $path;
    }
  }
  return null;
}

$envPaths = [
  $controlRoot . "/.env",
  $controlRoot . "/public/character-api/.env",
  $controlRoot . "/dist/character-api/.env",
  $ecosystemRoot . "/rules-api/.env",
  $ecosystemRoot . "/rules-api/public/character-api/.env",
  $ecosystemRoot . "/rules-api/dist/character-api/.env",
  $legacyRoot . "/whisperspace-rules-api/.env",
  $legacyRoot . "/whisperspace-rules-api/public/character-api/.env",
  $legacyRoot . "/whisperspace-rules-api/dist/character-api/.env",
];
// The regression tests (scripts/lib/character-api-test.mjs) set WS_IGNORE_ENV_FILES=1 so the .env
// files can't point them at the real database.
if (getenv("WS_IGNORE_ENV_FILES") !== "1") {
  foreach ($envPaths as $envPath) {
    load_env($envPath);
  }
}

function respond(int $code, $payload): void {
  http_response_code($code);
  echo json_encode($payload, JSON_UNESCAPED_SLASHES);
  exit;
}

/**
 * Sends the response, then runs $after with the client already answered (PHP-FPM), so how long
 * $after takes (sending an email, say) doesn't show in the response time.
 */
function respond_then(int $code, $payload, callable $after): void {
  http_response_code($code);
  echo json_encode($payload, JSON_UNESCAPED_SLASHES);
  if (function_exists("fastcgi_finish_request")) fastcgi_finish_request();
  $after();
  exit;
}

function respond_error(int $code, string $error, array $details = []): void {
  $body = ["error" => $error];
  if ($details) $body["details"] = $details;
  respond($code, $body);
}

/** A path in the temp folder of this system user's own: something left there by another (a test server run by hand) can't be written to. */
function temp_path(string $name): string {
  return sys_get_temp_dir() . "/whisperspace_" . (function_exists("posix_geteuid") ? posix_geteuid() : "web") . "_{$name}";
}

function observability_file_path(): string {
  return temp_path("character_api_observability.json");
}

function observability_sample_gate(int $sampleRate): bool {
  if ($sampleRate <= 1) return true;
  try {
    return random_int(1, $sampleRate) === 1;
  } catch (Throwable $e) {
    return false;
  }
}

function observability_increment(string $metric, int $count = 1): void {
  $path = observability_file_path();
  $dir = dirname($path);
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $fh = @fopen($path, "c+");
  if (!$fh) return;
  flock($fh, LOCK_EX);
  $raw = stream_get_contents($fh);
  $state = [];
  if (is_string($raw) && trim($raw) !== "") {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) $state = $decoded;
  }
  $state[$metric] = (int)($state[$metric] ?? 0) + $count;
  $state["_updatedAt"] = gmdate("c");
  ftruncate($fh, 0);
  rewind($fh);
  fwrite($fh, json_encode($state, JSON_UNESCAPED_SLASHES));
  fflush($fh);
  flock($fh, LOCK_UN);
  fclose($fh);
}

function observability_log(string $event, array $context = [], int $sampleRate = 1): void {
  if (!observability_sample_gate($sampleRate)) return;
  $payload = array_merge([
    "ts" => gmdate("c"),
    "event" => $event,
  ], $context);
  error_log("[ws][character-api] " . json_encode($payload, JSON_UNESCAPED_SLASHES));
}

/**
 * The caller's address. Apache's mod_remoteip (conf-enabled/remoteip-cloudflare.conf) already puts
 * the real one in REMOTE_ADDR, taking CF-Connecting-IP only from Cloudflare's own addresses; reading
 * that header (or X-Forwarded-For) here would let anyone reaching the server pick their own address
 * and step around every rate limit.
 */
function client_ip(): string {
  return (string)($_SERVER["REMOTE_ADDR"] ?? "unknown");
}

/** What a limit counts an address as: an IPv6 connection has a whole /64 to itself, so that's one. */
function client_network(): string {
  $packed = @inet_pton(client_ip());
  if (!is_string($packed) || strlen($packed) !== 16 || str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) return client_ip();
  return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . "/64";
}

/** One request at a time for this $what and $id, until it ends; false: it couldn't be arranged. (A file, like the rate limits: the API runs on one server.) */
function hold_until_done(string $what, string $id): bool {
  static $held = [];
  $file = @fopen(temp_path("{$what}_" . hash("sha256", $id)), "c");
  if (!$file || !flock($file, LOCK_EX)) return false;
  $held[] = $file;
  return true;
}

/** $subject: what is counted (default the client's address), e.g. a hash of the email being logged in to. */
function rate_limit(int $limit, int $windowSeconds, string $bucket = "", ?string $subject = null): void {
  $dir = temp_path("character_rate");
  if (!is_dir($dir)) {
    @mkdir($dir, 0755, true);
  }
  $ip = $subject ?? client_network();
  // An optional bucket gives an endpoint its own counter on top of the global one.
  $key = preg_replace("/[^a-zA-Z0-9_.-]/", "_", ($bucket !== "" ? "{$bucket}-" : "") . $ip);
  $file = $dir . "/" . $key . ".json";
  $now = time();
  $data = ["windowStart" => $now, "count" => 0];

  $fh = @fopen($file, "c+");
  if ($fh) {
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    if ($raw !== false && $raw !== "") {
      $decoded = json_decode($raw, true);
      if (is_array($decoded) && isset($decoded["windowStart"], $decoded["count"])) {
        $data = $decoded;
      }
    }
    if (($now - (int)$data["windowStart"]) >= $windowSeconds) {
      $data = ["windowStart" => $now, "count" => 0];
    }
    $data["count"] = (int)$data["count"] + 1;

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
  } else {
    error_log("character-api: can't count requests in {$dir}, so no limit applies");
  }

  $reset = (int)$data["windowStart"] + $windowSeconds;
  $remaining = max(0, $limit - (int)$data["count"]);
  header("X-RateLimit-Limit: {$limit}");
  header("X-RateLimit-Remaining: {$remaining}");
  header("X-RateLimit-Reset: {$reset}");

  if ((int)$data["count"] > $limit) {
    http_response_code(429);
    header("Retry-After: " . max(1, $reset - $now));
    echo json_encode(["error" => "rate_limited"]);
    exit;
  }
}

// Stripe sends everyone's payments from a few addresses, each message signed (purchases.php): a busy day isn't an attack.
if (str_ends_with((string)parse_url($_SERVER["REQUEST_URI"] ?? "", PHP_URL_PATH), "/stripe/webhook")) rate_limit(3000, 60, "stripe-webhook");
else rate_limit(120, 60);

function get_provided_api_key(): string {
  $headers = function_exists("getallheaders") ? getallheaders() : [];
  $authHeader = $headers["Authorization"] ?? $headers["authorization"] ?? "";
  if (is_string($authHeader) && stripos($authHeader, "Bearer ") === 0) {
    return trim(substr($authHeader, 7));
  }
  // Only from the header: a key in the address ends up in logs, history and Referer headers.
  return "";
}

$masterApiKey = getenv("WS_CHARACTER_API_KEY") ?: "";
$providedApiKey = get_provided_api_key();
$hasValidApiKey = $masterApiKey !== "" && $providedApiKey !== "" && hash_equals($masterApiKey, $providedApiKey);

function has_valid_obr_write_key(): bool {
  $expected = getenv("WS_OBR_INSTANCE_WRITE_KEY") ?: "";
  if (!is_string($expected) || trim($expected) === "") return false;
  $headers = function_exists("getallheaders") ? getallheaders() : [];
  $provided = $headers["X-WS-OBR-Write-Key"] ?? $headers["x-ws-obr-write-key"] ?? "";
  if (!is_string($provided) || trim($provided) === "") return false;
  return hash_equals(trim($expected), trim($provided));
}

function db_driver(): string {
  $env = getenv("WS_CHARACTER_DB_DRIVER");
  if (is_string($env) && $env !== "") return strtolower($env);
  $env = getenv("DB_CONNECTION");
  if (is_string($env) && $env !== "") return strtolower($env);
  return "sqlite";
}

function is_mysql_driver(string $driver): bool {
  return $driver === "mysql" || $driver === "mariadb";
}

function db_path(): string {
  $env = getenv("WS_CHARACTER_DB_PATH");
  if (is_string($env) && $env !== "") return $env;
  $path = first_existing_path([
    $GLOBALS["ecosystemRoot"] . "/character-builder/db/characters.sqlite",
    $GLOBALS["legacyRoot"] . "/whisperspace-character-builder/db/characters.sqlite",
  ]);
  return is_string($path) && $path !== ""
    ? $path
    : $GLOBALS["ecosystemRoot"] . "/character-builder/db/characters.sqlite";
}

function open_db(): PDO {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $host = getenv("DB_HOST") ?: "127.0.0.1";
    $port = getenv("DB_PORT") ?: "3306";
    $socket = getenv("DB_SOCKET") ?: "";
    $db = getenv("DB_DATABASE") ?: "";
    $user = getenv("DB_USERNAME") ?: "";
    $pass = getenv("DB_PASSWORD") ?: "";
    if ($db === "" || $user === "") {
      respond_error(500, "db_config_missing");
    }
    $dsn = $socket !== ""
      ? "mysql:unix_socket={$socket};dbname={$db};charset=utf8mb4"
      : "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);
  } else {
    $path = db_path();
    $pdo = new PDO("sqlite:" . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  }
  set_up_schema_once($pdo, $driver);
  return $pdo;
}

/** This version of the API's code: a publish changes it, and with it, once, the database is brought up to date. */
function schema_fingerprint(): string {
  $files = glob(__DIR__ . "/*.php") ?: [];
  return sha1(implode("|", array_map(fn($f) => basename($f) . ":" . filemtime($f) . ":" . filesize($f), $files)));
}

/** The version of the code that last set this database up; null: none has. */
function schema_set_up_by(PDO $pdo): ?string {
  try {
    $version = $pdo->query("SELECT version FROM schema_state WHERE id = 1")->fetchColumn();
    return is_string($version) ? $version : null;
  } catch (PDOException) {
    return null; // a new database, or one from before this was kept
  }
}

/**
 * Tables, columns and one-time changes: only when this code hasn't seen to them yet. (Each CREATE TABLE IF NOT EXISTS is
 * written to MySQL's binary log and synced to disk even when there's nothing to create, and the workers ask every few seconds.)
 */
function set_up_schema_once(PDO $pdo, string $driver): void {
  $version = schema_fingerprint();
  if (schema_set_up_by($pdo) === $version) return;
  $mysql = is_mysql_driver($driver);
  // Requests arriving together: one does it, the others wait for it and find it done.
  $lock = "ws_schema_" . substr(sha1((string)(getenv("DB_DATABASE") ?: "")), 0, 16);
  $locked = $mysql && (int)$pdo->query("SELECT GET_LOCK('{$lock}', 30)")->fetchColumn() === 1;
  try {
    if ($locked && schema_set_up_by($pdo) === $version) return;
    create_characters_table($pdo, $driver);
    create_obr_instance_sheets_table($pdo, $driver);
    apply_migrations($pdo);
    // Last: a set-up that failed halfway is done again by the next request.
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_state (id INTEGER PRIMARY KEY, version VARCHAR(64) NOT NULL)");
    $pdo->prepare(($mysql ? "REPLACE" : "INSERT OR REPLACE") . " INTO schema_state (id, version) VALUES (1, :version)")->execute([":version" => $version]);
  } finally {
    if ($locked) $pdo->query("SELECT RELEASE_LOCK('{$lock}')")->fetchColumn();
  }
}

function create_characters_table(PDO $pdo, string $driver): void {
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `characters` (
  `id` VARCHAR(36) PRIMARY KEY,
  `name` TEXT,
  `data` LONGTEXT,
  `created_at` TEXT,
  `updated_at` TEXT,
  `owner_user_id` VARCHAR(36),
  `visibility` VARCHAR(16) NOT NULL DEFAULT 'private'
)
SQL
);
    return;
  }
  $pdo->exec("CREATE TABLE IF NOT EXISTS characters (id TEXT PRIMARY KEY, name TEXT, data TEXT, created_at TEXT, updated_at TEXT)");
}

function create_obr_instance_sheets_table(PDO $pdo, string $driver): void {
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `obr_instance_sheets` (
  `room_id` VARCHAR(128) NOT NULL,
  `instance_id` VARCHAR(96) NOT NULL,
  `data` LONGTEXT NOT NULL,
  `updated_at` TEXT,
  PRIMARY KEY (`room_id`, `instance_id`)
)
SQL
);
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS obr_instance_sheets (
  room_id TEXT NOT NULL,
  instance_id TEXT NOT NULL,
  data TEXT NOT NULL,
  updated_at TEXT,
  PRIMARY KEY (room_id, instance_id)
)
SQL
  );
}

function ensure_obr_room_backups_table(PDO $pdo): void {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `obr_room_backups` (
  `id` VARCHAR(36) PRIMARY KEY,
  `room_id` VARCHAR(160) NOT NULL,
  `created_by_user_id` VARCHAR(36) NOT NULL,
  `source` VARCHAR(16) NOT NULL,
  `data` LONGTEXT NOT NULL,
  `entry_count` INT NOT NULL DEFAULT 0,
  `total_bytes` INT NOT NULL DEFAULT 0,
  `created_at` TEXT NOT NULL
)
SQL
    );
    create_index_if_missing($pdo, "obr_room_backups", "idx_obr_room_backups_room", "room_id");
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS obr_room_backups (
  id TEXT PRIMARY KEY,
  room_id TEXT NOT NULL,
  created_by_user_id TEXT NOT NULL,
  source TEXT NOT NULL,
  data TEXT NOT NULL,
  entry_count INTEGER NOT NULL DEFAULT 0,
  total_bytes INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  FOREIGN KEY(created_by_user_id) REFERENCES users(id)
)
SQL
  );
  create_index_if_missing($pdo, "obr_room_backups", "idx_obr_room_backups_room", "room_id");
}

function apply_migrations(PDO $pdo): void {
  ensure_characters_columns($pdo);
  ensure_users_table($pdo);
  ensure_user_sessions_table($pdo);
  ensure_obr_guest_sessions_table($pdo);
  ensure_obr_room_capabilities_table($pdo);
  ensure_obr_room_backups_table($pdo);
  ensure_password_resets_table($pdo);
  ensure_oauth_accounts_table($pdo);
  ensure_users_email_verified($pdo);
  ensure_users_preferences($pdo);
  ensure_npcs_table($pdo);
  ensure_npc_image_tables($pdo);
  ensure_npc_generate_tables($pdo);
  ensure_integration_tokens_table($pdo);
  ensure_npc_list_tables($pdo);
  ensure_community_schema($pdo);
  ensure_module_schema($pdo);
  ensure_module_files_schema($pdo);
  ensure_module_map_jobs_schema($pdo);
  ensure_supporters_table($pdo);
  ensure_products_schema($pdo);
  ensure_product_codes_schema($pdo);
  ensure_purchases_schema($pdo);
  ensure_campaign_tables($pdo);
  ensure_homebrew_table($pdo);
  ensure_moderation_schema($pdo);
  ensure_report_review_schema($pdo);
  ensure_report_email_schema($pdo);
  ensure_session_links_table($pdo);
  ensure_ai_made_table($pdo); // last: its first run looks through the AI jobs' tables
}

/** A MySQL column's DATA_TYPE in lower case ("text", "mediumtext", ...), or null if it's missing. */
function column_data_type(PDO $pdo, string $table, string $column): ?string {
  $stmt = $pdo->prepare(<<<'SQL'
SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column
SQL
  );
  $stmt->execute([":table" => $table, ":column" => $column]);
  $type = $stmt->fetchColumn();
  return is_string($type) ? strtolower($type) : null;
}

function table_exists(PDO $pdo, string $table): bool {
  if (is_mysql_driver(db_driver())) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table");
  } else {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :table");
  }
  $stmt->execute([":table" => $table]);
  return (int)$stmt->fetchColumn() > 0;
}

function column_exists(PDO $pdo, string $table, string $column): bool {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $stmt = $pdo->prepare(<<<'SQL'
SELECT COUNT(*) AS count
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = :table
  AND COLUMN_NAME = :column
SQL
    );
    $stmt->execute([
      ":table" => $table,
      ":column" => $column,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return (int)($row["count"] ?? 0) > 0;
  }
  $stmt = $pdo->query("PRAGMA table_info('" . str_replace("'", "''", $table) . "')");
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as $row) {
    if (($row["name"] ?? "") === $column) return true;
  }
  return false;
}

function index_exists(PDO $pdo, string $table, string $index): bool {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $stmt = $pdo->prepare(<<<'SQL'
SELECT COUNT(*) AS count
FROM INFORMATION_SCHEMA.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = :table
  AND INDEX_NAME = :index
SQL
    );
    $stmt->execute([
      ":table" => $table,
      ":index" => $index,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return (int)($row["count"] ?? 0) > 0;
  }
  $stmt = $pdo->query("PRAGMA index_list('" . str_replace("'", "''", $table) . "')");
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as $row) {
    if (($row["name"] ?? "") === $index) return true;
  }
  return false;
}

function create_index_if_missing(PDO $pdo, string $table, string $index, string $columns): void {
  if (index_exists($pdo, $table, $index)) return;
  $pdo->exec("CREATE INDEX {$index} ON {$table}({$columns})");
}

function ensure_characters_columns(PDO $pdo): void {
  if (!column_exists($pdo, "characters", "owner_user_id")) {
    $pdo->exec("ALTER TABLE characters ADD COLUMN owner_user_id TEXT");
  }
  if (!column_exists($pdo, "characters", "visibility")) {
    $pdo->exec("ALTER TABLE characters ADD COLUMN visibility TEXT NOT NULL DEFAULT 'private'");
  }
  $pdo->exec("UPDATE characters SET visibility = 'public' WHERE owner_user_id IS NULL");
}

function ensure_users_table(PDO $pdo): void {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `users` (
  `id` VARCHAR(36) PRIMARY KEY,
  `email` VARCHAR(320) UNIQUE NOT NULL,
  `password_hash` VARCHAR(255),
  `is_admin` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TEXT NOT NULL,
  `updated_at` TEXT NOT NULL
)
SQL
);
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
  id TEXT PRIMARY KEY,
  email TEXT UNIQUE NOT NULL,
  password_hash TEXT,
  is_admin INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)
SQL
);
}

function ensure_user_sessions_table(PDO $pdo): void {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `user_sessions` (
  `id` VARCHAR(36) PRIMARY KEY,
  `user_id` VARCHAR(36) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `created_at` TEXT NOT NULL,
  `expires_at` TEXT NOT NULL,
  `revoked_at` TEXT,
  `ip` VARCHAR(64),
  `user_agent` TEXT
)
SQL
);
    create_index_if_missing($pdo, "user_sessions", "idx_user_sessions_token", "token_hash");
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS user_sessions (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL,
  token_hash TEXT NOT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  revoked_at TEXT,
  ip TEXT,
  user_agent TEXT,
  FOREIGN KEY(user_id) REFERENCES users(id)
)
SQL
);
  create_index_if_missing($pdo, "user_sessions", "idx_user_sessions_token", "token_hash");
}

function ensure_obr_guest_sessions_table(PDO $pdo): void {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `obr_guest_sessions` (
  `id` VARCHAR(36) PRIMARY KEY,
  `room_id` VARCHAR(160) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `created_at` TEXT NOT NULL,
  `expires_at` TEXT NOT NULL,
  `revoked_at` TEXT,
  `ip` VARCHAR(64),
  `user_agent` TEXT
)
SQL
);
    create_index_if_missing($pdo, "obr_guest_sessions", "idx_obr_guest_sessions_token", "token_hash");
    create_index_if_missing($pdo, "obr_guest_sessions", "idx_obr_guest_sessions_room", "room_id");
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS obr_guest_sessions (
  id TEXT PRIMARY KEY,
  room_id TEXT NOT NULL,
  token_hash TEXT NOT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  revoked_at TEXT,
  ip TEXT,
  user_agent TEXT
)
SQL
);
  create_index_if_missing($pdo, "obr_guest_sessions", "idx_obr_guest_sessions_token", "token_hash");
  create_index_if_missing($pdo, "obr_guest_sessions", "idx_obr_guest_sessions_room", "room_id");
}

function ensure_obr_room_capabilities_table(PDO $pdo): void {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `obr_room_capabilities` (
  `id` VARCHAR(36) PRIMARY KEY,
  `room_id` VARCHAR(160) NOT NULL,
  `issued_by_user_id` VARCHAR(36) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `created_at` TEXT NOT NULL,
  `expires_at` TEXT NOT NULL,
  `revoked_at` TEXT,
  `ip` VARCHAR(64),
  `user_agent` TEXT
)
SQL
);
    create_index_if_missing($pdo, "obr_room_capabilities", "idx_obr_room_capabilities_token", "token_hash");
    create_index_if_missing($pdo, "obr_room_capabilities", "idx_obr_room_capabilities_room", "room_id");
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS obr_room_capabilities (
  id TEXT PRIMARY KEY,
  room_id TEXT NOT NULL,
  issued_by_user_id TEXT NOT NULL,
  token_hash TEXT NOT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  revoked_at TEXT,
  ip TEXT,
  user_agent TEXT,
  FOREIGN KEY(issued_by_user_id) REFERENCES users(id)
)
SQL
);
  create_index_if_missing($pdo, "obr_room_capabilities", "idx_obr_room_capabilities_token", "token_hash");
  create_index_if_missing($pdo, "obr_room_capabilities", "idx_obr_room_capabilities_room", "room_id");
}

function cleanup_expired_auth_rows(PDO $pdo): void {
  static $done = false;
  if ($done) return;
  $done = true;
  try {
    if (random_int(1, 100) !== 1) return;
  } catch (Throwable $e) {
    return;
  }
  $driver = db_driver();
  $now = gmdate("c");
  $revokedCutoff = gmdate("c", time() - 86400);
  if (is_mysql_driver($driver)) {
    $pdo->prepare("DELETE FROM obr_guest_sessions WHERE expires_at < :now OR (revoked_at IS NOT NULL AND revoked_at < :cutoff)")
      ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
    $pdo->prepare("DELETE FROM obr_room_capabilities WHERE expires_at < :now OR (revoked_at IS NOT NULL AND revoked_at < :cutoff)")
      ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
    $pdo->prepare("DELETE FROM user_sessions WHERE expires_at < :now OR (revoked_at IS NOT NULL AND revoked_at < :cutoff)")
      ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
    $pdo->prepare("DELETE FROM password_resets WHERE expires_at < :now OR (used_at IS NOT NULL AND used_at < :cutoff)")
      ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
    return;
  }
  $pdo->prepare("DELETE FROM obr_guest_sessions WHERE expires_at < :now OR (revoked_at IS NOT NULL AND revoked_at < :cutoff)")
    ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
  $pdo->prepare("DELETE FROM obr_room_capabilities WHERE expires_at < :now OR (revoked_at IS NOT NULL AND revoked_at < :cutoff)")
    ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
  $pdo->prepare("DELETE FROM user_sessions WHERE expires_at < :now OR (revoked_at IS NOT NULL AND revoked_at < :cutoff)")
    ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
  $pdo->prepare("DELETE FROM password_resets WHERE expires_at < :now OR (used_at IS NOT NULL AND used_at < :cutoff)")
    ->execute([":now" => $now, ":cutoff" => $revokedCutoff]);
}

function ensure_password_resets_table(PDO $pdo): void {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` VARCHAR(36) PRIMARY KEY,
  `user_id` VARCHAR(36) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `created_at` TEXT NOT NULL,
  `expires_at` TEXT NOT NULL,
  `used_at` TEXT
)
SQL
);
    create_index_if_missing($pdo, "password_resets", "idx_password_resets_token", "token_hash");
    ensure_password_resets_kind($pdo);
    ensure_password_resets_detail($pdo);
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS password_resets (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL,
  token_hash TEXT NOT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  used_at TEXT,
  FOREIGN KEY(user_id) REFERENCES users(id)
)
SQL
);
  create_index_if_missing($pdo, "password_resets", "idx_password_resets_token", "token_hash");
  ensure_password_resets_kind($pdo);
  ensure_password_resets_detail($pdo);
}

/** password_resets also holds email confirmation links: kind 'reset' or 'verify'. */
function ensure_password_resets_kind(PDO $pdo): void {
  if (column_exists($pdo, "password_resets", "kind")) return;
  $type = is_mysql_driver(db_driver()) ? "VARCHAR(16)" : "TEXT";
  $pdo->exec("ALTER TABLE password_resets ADD COLUMN kind {$type} NOT NULL DEFAULT 'reset'");
}

/** users.preferences: the account's settings for its apps, a JSON object (account.php). */
function ensure_users_preferences(PDO $pdo): void {
  if (column_exists($pdo, "users", "preferences")) return;
  $pdo->exec("ALTER TABLE users ADD COLUMN preferences TEXT NULL");
}

/** password_resets.detail: what a token is for beyond its kind (the new address of an email change). */
function ensure_password_resets_detail(PDO $pdo): void {
  if (column_exists($pdo, "password_resets", "detail")) return;
  $type = is_mysql_driver(db_driver()) ? "VARCHAR(320)" : "TEXT";
  $pdo->exec("ALTER TABLE password_resets ADD COLUMN detail {$type} NULL");
}

/**
 * users.email_verified_at: set once the address is proven (the confirmation link, a finished password
 * reset, or Google). Added once; accounts that already proved theirs one of those ways start confirmed.
 */
function ensure_users_email_verified(PDO $pdo): void {
  if (column_exists($pdo, "users", "email_verified_at")) return;
  $type = is_mysql_driver(db_driver()) ? "VARCHAR(40)" : "TEXT";
  $pdo->exec("ALTER TABLE users ADD COLUMN email_verified_at {$type} NULL");
  $stmt = $pdo->prepare(<<<'SQL'
UPDATE users SET email_verified_at = :now
WHERE id IN (SELECT owner_user_id FROM oauth_accounts WHERE provider = 'google')
   OR id IN (SELECT user_id FROM password_resets WHERE used_at IS NOT NULL)
SQL
  );
  $stmt->execute([":now" => gmdate("c")]);
}

function ensure_oauth_accounts_table(PDO $pdo): void {
  $driver = db_driver();
  if (is_mysql_driver($driver)) {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `oauth_accounts` (
  `id` VARCHAR(36) PRIMARY KEY,
  `provider` VARCHAR(64) NOT NULL,
  `provider_user_id` VARCHAR(255) NOT NULL,
  `owner_user_id` VARCHAR(36),
  `created_at` TEXT NOT NULL,
  `updated_at` TEXT NOT NULL,
  UNIQUE(`provider`, `provider_user_id`)
)
SQL
);
    return;
  }
  $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS oauth_accounts (
  id TEXT PRIMARY KEY,
  provider TEXT NOT NULL,
  provider_user_id TEXT NOT NULL,
  owner_user_id TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE(provider, provider_user_id),
  FOREIGN KEY(owner_user_id) REFERENCES users(id)
)
SQL
);
}

function uuid4(): string {
  $data = random_bytes(16);
  $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
  $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
  return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function parse_body(): array {
  $raw = file_get_contents("php://input");
  $body = json_decode($raw ?: "{}", true);
  return is_array($body) ? $body : [];
}

function sdk_schema_path(string $file, string $envVar): string {
  $env = getenv($envVar);
  if (is_string($env) && $env !== "") return $env;
  $path = first_existing_path([
    $GLOBALS["ecosystemRoot"] . "/sdk/schema/" . $file,
    $GLOBALS["legacyRoot"] . "/whisperspace-sdk/schema/" . $file,
  ]);
  return is_string($path) && $path !== ""
    ? $path
    : $GLOBALS["ecosystemRoot"] . "/sdk/schema/" . $file;
}

function load_sdk_schema(string $file, string $envVar): array {
  $path = sdk_schema_path($file, $envVar);
  if (!file_exists($path)) return [];
  $raw = file_get_contents($path);
  $decoded = json_decode($raw ?: "{}", true);
  return is_array($decoded) ? $decoded : [];
}

function load_schema(): array {
  return load_sdk_schema("character-record.v1.json", "WS_CHARACTER_SCHEMA_PATH");
}

function validate_value($value, array $schema, string $path, array &$errors): void {
  $type = $schema["type"] ?? null;
  if ($type === "object") {
    if (!is_array($value) || (array_is_list($value) && $value !== [])) {
      $errors[] = ($path === "" ? "value" : $path) . " must be an object";
      return;
    }
    $required = $schema["required"] ?? [];
    if (is_array($required)) {
      foreach ($required as $key) {
        if (!array_key_exists($key, $value)) $errors[] = ($path === "" ? $key : "$path.$key") . " is required";
      }
    }
    $properties = $schema["properties"] ?? [];
    $additional = $schema["additionalProperties"] ?? true;
    foreach ($value as $key => $val) {
      if (is_array($properties) && array_key_exists($key, $properties)) {
        $sub = $properties[$key];
        if (is_array($sub)) {
          validate_value($val, $sub, $path === "" ? $key : "$path.$key", $errors);
        }
      } elseif ($additional === false) {
        $errors[] = ($path === "" ? $key : "$path.$key") . " is not allowed";
      }
    }
    return;
  }

  if ($type === "array") {
    if (!is_array($value) || !array_is_list($value)) {
      $errors[] = ($path === "" ? "value" : $path) . " must be an array";
      return;
    }
    $items = $schema["items"] ?? [];
    if (is_array($items)) {
      foreach ($value as $idx => $item) {
        validate_value($item, $items, ($path === "" ? "items" : "{$path}[$idx]"), $errors);
      }
    }
    return;
  }

  if ($type === "string" && !is_string($value)) {
    $errors[] = ($path === "" ? "value" : $path) . " must be a string";
    return;
  }

  if ($type === "number" && !is_numeric($value)) {
    $errors[] = ($path === "" ? "value" : $path) . " must be a number";
    return;
  }
  // As the sdk's schemaValidate.ts: bounds on numbers.
  if ($type === "number" && isset($schema["minimum"]) && $value < $schema["minimum"]) {
    $errors[] = ($path === "" ? "value" : $path) . " must be at least " . $schema["minimum"];
  }
  if ($type === "number" && isset($schema["maximum"]) && $value > $schema["maximum"]) {
    $errors[] = ($path === "" ? "value" : $path) . " must be at most " . $schema["maximum"];
  }

  if (isset($schema["enum"]) && is_array($schema["enum"])) {
    if (!in_array($value, $schema["enum"], true)) {
      $errors[] = ($path === "" ? "value" : $path) . " must be one of: " . implode(", ", $schema["enum"]);
    }
  }
}

// Size limits the record schemas don't express (characters, NPCs, homebrew snapshots of them).
const RECORD_NAME_MAX = 120;
const RECORD_TEXT_MAX = 20000;
const RECORD_LIST_MAX = 500;
const CHARACTER_RECORD_MAX_BYTES = 262144;
const OBR_ROOM_BACKUP_MAX_BYTES = 4194304;
const OBR_ROOM_BACKUP_MAX_SHEETS = 300;
const OBR_BACKUP_ROOMS_MAX_PER_USER = 200;
const OBR_BACKUP_TOTAL_MAX_BYTES = 104857600; // all of an account's room backups together

function record_size_walk($value, string $path, array &$errors): void {
  if (is_string($value)) {
    if (mb_strlen($value) > RECORD_TEXT_MAX) $errors[] = ($path === "" ? "value" : $path) . " is too long (max " . RECORD_TEXT_MAX . " characters)";
    return;
  }
  if (!is_array($value)) return;
  if (array_is_list($value) && count($value) > RECORD_LIST_MAX) {
    $errors[] = ($path === "" ? "value" : $path) . " has too many entries (max " . RECORD_LIST_MAX . ")";
    return;
  }
  foreach ($value as $key => $item) {
    record_size_walk($item, is_int($key) ? "{$path}[{$key}]" : ($path === "" ? (string)$key : "{$path}.{$key}"), $errors);
  }
}

/** Errors for a record that is too big overall, has too long a name or text, or too long a list. */
function record_size_errors(array $record, int $maxBytes): array {
  $bytes = strlen((string)json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
  if ($bytes > $maxBytes) return ["record is too large (max " . intdiv($maxBytes, 1024) . " KB)"];
  $errors = [];
  if (is_string($record["name"] ?? null) && mb_strlen($record["name"]) > RECORD_NAME_MAX) {
    $errors[] = "name is too long (max " . RECORD_NAME_MAX . " characters)";
  }
  record_size_walk($record, "", $errors);
  return array_slice($errors, 0, 10);
}

/** Refuses a new row once the user already has $max of them ($label: "characters", "NPCs"). */
function require_owner_room(PDO $pdo, string $table, ?array $user, int $max, string $error, string $label): void {
  if (!isset($user["id"])) return; // admin through the API key
  $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE owner_user_id = :uid");
  $stmt->execute([":uid" => $user["id"]]);
  if ((int)$stmt->fetchColumn() >= $max) {
    respond_error(409, $error, ["message" => "You have $max $label; delete some to make more."]);
  }
}

function validate_record(array $body): array {
  $schema = load_schema();
  if ($schema === []) return ["schema_unavailable"];
  $errors = record_size_errors($body, CHARACTER_RECORD_MAX_BYTES);
  if ($errors) return $errors;
  validate_value($body, $schema, "", $errors);
  return $errors;
}

function normalize_record(array $record): array {
  if (array_key_exists("skills", $record) && is_array($record["skills"]) && array_is_list($record["skills"]) && $record["skills"] === []) {
    $record["skills"] = (object)[];
  }
  if (array_key_exists("tags", $record)) {
    $record["tags"] = normalize_tags($record["tags"]);
  }
  return $record;
}

function normalize_tags($value): array {
  if (!is_array($value) || !array_is_list($value)) {
    return [];
  }
  $tags = [];
  foreach ($value as $tag) {
    if (!is_string($tag)) continue;
    $normalized = trim($tag);
    if ($normalized === "") continue;
    $tags[$normalized] = true;
  }
  return array_keys($tags);
}

const SESSION_COOKIE = "ws_session";
const CSRF_COOKIE = "ws_csrf";
const OBR_GUEST_COOKIE = "ws_obr_guest";
const CSRF_HEADER = "X-CSRF-Token";
const OBR_ROOM_CAPABILITY_HEADER = "X-WS-OBR-Room-Capability";
const SESSION_TTL = 2592000;
const OBR_GUEST_TTL = 43200;
const OBR_ROOM_CAPABILITY_TTL = 3600;

function is_secure_request(): bool {
  if (!empty($_SERVER["HTTPS"])) return strtolower($_SERVER["HTTPS"]) !== "off";
  $proto = $_SERVER["HTTP_X_FORWARDED_PROTO"] ?? $_SERVER["HTTP_X_FORWARDED_SSL"] ?? "";
  return strtolower($proto) === "https";
}

function cookie_samesite(): string {
  // Browsers reject SameSite=None without Secure; keep local HTTP/test flows functional with Lax.
  return is_secure_request() ? "None" : "Lax";
}

function cookie_domain(): string {
  $configured = (string)(getenv("WS_COOKIE_DOMAIN") ?: "");
  if ($configured === "") return "";
  $hostHeader = (string)($_SERVER["HTTP_HOST"] ?? "");
  $host = strtolower(trim(explode(":", $hostHeader)[0] ?? ""));
  if ($host === "localhost" || $host === "127.0.0.1" || $host === "::1") {
    // Local dev/test hosts cannot set cross-domain cookies like .whisperspace.com.
    return "";
  }
  return $configured;
}

function cookie_options(): array {
  $domain = cookie_domain();
  $opts = [
    "expires" => time() + SESSION_TTL,
    "path" => "/",
    "samesite" => cookie_samesite(),
  ];
  if ($domain !== "") $opts["domain"] = $domain;
  if (is_secure_request()) $opts["secure"] = true;
  return $opts;
}

function set_session_cookies(string $token, string $csrfToken): void {
  $opts = cookie_options();
  $optsHttpOnly = $opts;
  $optsHttpOnly["httponly"] = true;
  setcookie(SESSION_COOKIE, $token, $optsHttpOnly);
  $opts["httponly"] = false;
  setcookie(CSRF_COOKIE, $csrfToken, $opts);
}

function clear_session_cookies(): void {
  $opts = [
    "expires" => time() - 3600,
    "path" => "/",
    "samesite" => cookie_samesite(),
  ];
  $domain = cookie_domain();
  if ($domain !== "") $opts["domain"] = $domain;
  if (is_secure_request()) $opts["secure"] = true;
  $opts["httponly"] = true;
  setcookie(SESSION_COOKIE, "", $opts);
  $opts["httponly"] = false;
  setcookie(CSRF_COOKIE, "", $opts);
}

function set_obr_guest_cookie(string $token): void {
  $opts = cookie_options();
  $opts["expires"] = time() + OBR_GUEST_TTL;
  $opts["httponly"] = true;
  setcookie(OBR_GUEST_COOKIE, $token, $opts);
}

function clear_obr_guest_cookie(): void {
  $opts = [
    "expires" => time() - 3600,
    "path" => "/",
    "samesite" => cookie_samesite(),
    "httponly" => true,
  ];
  $domain = cookie_domain();
  if ($domain !== "") $opts["domain"] = $domain;
  if (is_secure_request()) $opts["secure"] = true;
  setcookie(OBR_GUEST_COOKIE, "", $opts);
}

function create_token(int $bytes = 32): string {
  return bin2hex(random_bytes($bytes));
}

function hash_token(string $token): string {
  return hash("sha256", $token);
}

function get_csrf_header_value(): string {
  $headers = [];
  foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, "HTTP_")) {
      $normalized = str_replace("HTTP_", "", $key);
      $headers[strtolower($normalized)] = $value;
    }
  }
  return $headers[strtolower(str_replace("-", "_", CSRF_HEADER))] ?? ($headers[strtolower(CSRF_HEADER)] ?? "");
}

function require_csrf(): void {
  // A request signed in by the X-WS-Session header (session-link.php) carries no cookie authority:
  // browsers never add that header themselves, so there is nothing to forge.
  if (session_header_token() !== "" && ($GLOBALS["pdo"] ?? null) instanceof PDO && current_user($GLOBALS["pdo"]) !== null) return;
  $cookie = $_COOKIE[CSRF_COOKIE] ?? "";
  $header = get_csrf_header_value();
  if ($cookie === "" || $header === "" || !hash_equals($cookie, $header)) {
    respond_error(403, "csrf_mismatch");
  }
}

function current_csrf_token(): string {
  return (string)($_COOKIE[CSRF_COOKIE] ?? "");
}

function current_user(PDO $pdo): ?array {
  static $cached = null;
  if ($cached !== null) return $cached;
  // The X-WS-Session header (session-link.php), when sent, is the only credential considered.
  $headerToken = session_header_token();
  $token = $headerToken !== "" ? $headerToken : ($_COOKIE[SESSION_COOKIE] ?? "");
  if ($token === "") return $cached = null;
  $hash = hash_token($token);
  $stmt = $pdo->prepare(<<<'SQL'
SELECT us.id AS session_id, us.user_id, us.revoked_at, us.expires_at, u.email, u.is_admin, u.display_name, u.email_verified_at,
  u.suspended_at, u.suspended_until, u.suspended_reason
FROM user_sessions us
JOIN users u ON u.id = us.user_id
WHERE us.token_hash = :hash
SQL
  );
  $stmt->execute([":hash" => $hash]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) return $cached = null;
  if ($row["revoked_at"] !== null) return $cached = null;
  $expires = strtotime($row["expires_at"] ?? "");
  if ($expires && time() > $expires) return $cached = null;
  $cached = [
    "session_id" => $row["session_id"],
    "id" => $row["user_id"],
    "email" => $row["email"],
    "is_admin" => (bool)$row["is_admin"],
    "display_name" => $row["display_name"] ?? null,
    "email_verified" => !empty($row["email_verified_at"]),
    "suspended_at" => $row["suspended_at"] ?? null,
    "suspended_until" => $row["suspended_until"] ?? null,
    "suspended_reason" => $row["suspended_reason"] ?? null,
  ];
  return $cached;
}

function issue_obr_guest_session(PDO $pdo, string $roomId): array {
  $token = create_token(32);
  $hash = hash_token($token);
  $now = gmdate("c");
  $expiresAt = gmdate("c", time() + OBR_GUEST_TTL);
  $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO obr_guest_sessions (id, room_id, token_hash, created_at, expires_at, ip, user_agent)
VALUES (:id, :room_id, :token_hash, :created_at, :expires_at, :ip, :user_agent)
SQL
  );
  $stmt->execute([
    ":id" => uuid4(),
    ":room_id" => $roomId,
    ":token_hash" => $hash,
    ":created_at" => $now,
    ":expires_at" => $expiresAt,
    ":ip" => client_ip(),
    ":user_agent" => $_SERVER["HTTP_USER_AGENT"] ?? "",
  ]);
  set_obr_guest_cookie($token);
  observability_increment("obr_guest_session_issued");
  observability_log("obr_guest_session_issued", ["roomId" => $roomId], 20);
  return [
    "roomId" => $roomId,
    "expiresAt" => $expiresAt,
  ];
}

function has_valid_obr_guest_session_for_room(PDO $pdo, string $roomId): bool {
  $token = $_COOKIE[OBR_GUEST_COOKIE] ?? "";
  if (!is_string($token) || trim($token) === "") return false;
  $hash = hash_token($token);
  $stmt = $pdo->prepare(<<<'SQL'
SELECT id, room_id, revoked_at, expires_at
FROM obr_guest_sessions
WHERE token_hash = :hash
ORDER BY created_at DESC
LIMIT 1
SQL
  );
  $stmt->execute([":hash" => $hash]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) return false;
  if ((string)($row["room_id"] ?? "") !== $roomId) return false;
  if ($row["revoked_at"] !== null) return false;
  $expires = strtotime((string)($row["expires_at"] ?? ""));
  if ($expires && time() > $expires) return false;
  return true;
}

function get_obr_room_capability_token(): string {
  $headers = function_exists("getallheaders") ? getallheaders() : [];
  $provided =
    $headers[OBR_ROOM_CAPABILITY_HEADER] ??
    $headers[strtolower(OBR_ROOM_CAPABILITY_HEADER)] ??
    ($_SERVER["HTTP_X_WS_OBR_ROOM_CAPABILITY"] ?? "");
  return is_string($provided) ? trim($provided) : "";
}

function issue_obr_room_capability(PDO $pdo, string $roomId, string $userId): array {
  $token = create_token(32);
  $hash = hash_token($token);
  $now = gmdate("c");
  $expiresAt = gmdate("c", time() + OBR_ROOM_CAPABILITY_TTL);
  $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO obr_room_capabilities (id, room_id, issued_by_user_id, token_hash, created_at, expires_at, ip, user_agent)
VALUES (:id, :room_id, :issued_by_user_id, :token_hash, :created_at, :expires_at, :ip, :user_agent)
SQL
  );
  $stmt->execute([
    ":id" => uuid4(),
    ":room_id" => $roomId,
    ":issued_by_user_id" => $userId,
    ":token_hash" => $hash,
    ":created_at" => $now,
    ":expires_at" => $expiresAt,
    ":ip" => client_ip(),
    ":user_agent" => $_SERVER["HTTP_USER_AGENT"] ?? "",
  ]);
  observability_increment("obr_room_capability_issued");
  observability_log("obr_room_capability_issued", ["roomId" => $roomId, "userId" => $userId], 10);
  return [
    "token" => $token,
    "roomId" => $roomId,
    "expiresAt" => $expiresAt,
  ];
}

/** The user who was issued the request's room capability for this room, or null when there's no valid one. */
function obr_room_capability_owner(PDO $pdo, string $roomId): ?string {
  $token = get_obr_room_capability_token();
  if ($token === "") return null;
  $hash = hash_token($token);
  $stmt = $pdo->prepare(<<<'SQL'
SELECT id, room_id, issued_by_user_id, revoked_at, expires_at
FROM obr_room_capabilities
WHERE token_hash = :hash
ORDER BY created_at DESC
LIMIT 1
SQL
  );
  $stmt->execute([":hash" => $hash]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) return null;
  if ((string)($row["room_id"] ?? "") !== $roomId) return null;
  if ($row["revoked_at"] !== null) return null;
  $expires = strtotime((string)($row["expires_at"] ?? ""));
  if ($expires && time() > $expires) return null;
  $owner = (string)($row["issued_by_user_id"] ?? "");
  return $owner === "" ? null : $owner;
}

/**
 * Whose backups of this room the request may use. Anyone signed in can get a capability for any
 * room ID (Owlbear gives us no way to prove who is a room's GM), so a capability only reaches its
 * own user's backups: someone who learns a room ID can't read or replace the GM's.
 * Returns that user's id, or null (every user's) for the master API key.
 */
function require_obr_room_access(PDO $pdo, string $roomId, bool $hasValidApiKey): ?string {
  if ($hasValidApiKey) return null;
  $owner = obr_room_capability_owner($pdo, $roomId);
  if ($owner !== null) return $owner;
  $user = current_user($pdo);
  if ($user && !empty($user["is_admin"])) return (string)$user["id"];
  respond_error(401, "unauthorized");
}

function require_auth(PDO $pdo): array {
  $user = current_user($pdo);
  if (!$user) {
    respond_error(401, "unauthenticated");
  }
  return $user;
}

function require_admin(PDO $pdo, bool $hasValidApiKey): array {
  $user = current_user($pdo);
  if ($hasValidApiKey) return $user ?: ["is_admin" => true];
  if ($user && $user["is_admin"]) return $user;
  respond_error(403, "admin_required");
}

function issue_session(PDO $pdo, string $userId): void {
  $token = create_token(32);
  $csrfToken = create_token(24);
  $hash = hash_token($token);
  $now = gmdate("c");
  $expiresAt = gmdate("c", time() + SESSION_TTL);
  $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO user_sessions (id, user_id, token_hash, created_at, expires_at, ip, user_agent)
VALUES (:id, :user_id, :token_hash, :created_at, :expires_at, :ip, :user_agent)
SQL
  );
  $stmt->execute([
    ":id" => uuid4(),
    ":user_id" => $userId,
    ":token_hash" => $hash,
    ":created_at" => $now,
    ":expires_at" => $expiresAt,
    ":ip" => client_ip(),
    ":user_agent" => $_SERVER["HTTP_USER_AGENT"] ?? "",
  ]);
  set_session_cookies($token, $csrfToken);
}

function revoke_session(PDO $pdo, string $sessionId): void {
  $stmt = $pdo->prepare("UPDATE user_sessions SET revoked_at = :revoked WHERE id = :id");
  $stmt->execute([
    ":revoked" => gmdate("c"),
    ":id" => $sessionId,
  ]);
}

function revoke_all_user_sessions(PDO $pdo, string $userId): void {
  $stmt = $pdo->prepare("UPDATE user_sessions SET revoked_at = :revoked WHERE user_id = :user_id");
  $stmt->execute([
    ":revoked" => gmdate("c"),
    ":user_id" => $userId,
  ]);
}

/**
 * What could still let someone into an account, or move it, after it's been taken back: emailed links not used yet (a new
 * address, a password reset), approved session links nobody has picked up, and passes to a room's backups. Goes with every
 * change of password or address; before ending sessions, so a link picked up meanwhile can't leave a new one.
 */
function cancel_pending_access(PDO $pdo, string $userId): void {
  $pdo->prepare("UPDATE password_resets SET used_at = :now WHERE user_id = :u AND kind IN ('reset', 'email-change') AND used_at IS NULL")
    ->execute([":now" => gmdate("c"), ":u" => $userId]);
  $pdo->prepare("DELETE FROM " . SESSION_LINKS_TABLE . " WHERE approved_user_id = :u")->execute([":u" => $userId]);
  $pdo->prepare("DELETE FROM obr_room_capabilities WHERE issued_by_user_id = :u")->execute([":u" => $userId]);
}

/** An account taken back by whoever holds its address (a password reset, signing in with Google): every way in made before it closes. */
function close_every_way_in(PDO $pdo, string $userId): void {
  cancel_pending_access($pdo, $userId);
  $pdo->prepare("UPDATE " . INTEGRATION_TOKENS_TABLE . " SET revoked_at = :now WHERE user_id = :id AND revoked_at IS NULL")
    ->execute([":now" => gmdate("c"), ":id" => $userId]);
  revoke_all_user_sessions($pdo, $userId);
}

function find_user_by_email(PDO $pdo, string $email): ?array {
  $stmt = $pdo->prepare("SELECT * FROM users WHERE email = :email LIMIT 1");
  $stmt->execute([":email" => strtolower($email)]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function create_user(PDO $pdo, string $email, string $passwordHash): array {
  $emailLower = strtolower($email);
  $now = gmdate("c");
  $id = uuid4();
  try {
    $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO users (id, email, password_hash, is_admin, created_at, updated_at)
VALUES (:id, :email, :password_hash, 0, :created_at, :updated_at)
SQL
    );
    $stmt->execute([
      ":id" => $id,
      ":email" => $emailLower,
      ":password_hash" => $passwordHash,
      ":created_at" => $now,
      ":updated_at" => $now,
    ]);
    return ["id" => $id, "email" => $emailLower];
  } catch (PDOException $e) {
    // Legacy compatibility: existing installs may already have Laravel-style users columns.
    $name = explode("@", $emailLower, 2)[0] ?? "user";
    $name = trim((string)preg_replace("/[._-]+/", " ", $name));
    if ($name === "") $name = "user";
    $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO users (name, email, password, is_admin, created_at, updated_at)
VALUES (:name, :email, :password, 0, :created_at, :updated_at)
SQL
    );
    $stmt->execute([
      ":name" => $name,
      ":email" => $emailLower,
      ":password" => $passwordHash,
      ":created_at" => gmdate("Y-m-d H:i:s"),
      ":updated_at" => gmdate("Y-m-d H:i:s"),
    ]);
    $user = find_user_by_email($pdo, $emailLower);
    if (!$user) throw $e;
    return ["id" => (string)$user["id"], "email" => $emailLower];
  }
}

function send_postmark_email(array $payload): bool {
  $token = getenv("POSTMARK_SERVER_TOKEN");
  if (!$token) return false;
  if (function_exists("curl_init")) {
    $ch = curl_init("https://api.postmarkapp.com/email");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
      "Accept: application/json",
      "Content-Type: application/json",
      "X-Postmark-Server-Token: $token",
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $response = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_errno($ch);
    curl_close($ch);
    return $err === 0 && $code >= 200 && $code < 300;
  }
  $context = stream_context_create([
    "http" => [
      "method" => "POST",
      "header" => "Accept: application/json\r\nContent-Type: application/json\r\nX-Postmark-Server-Token: $token\r\n",
      "content" => json_encode($payload),
      "timeout" => 5,
    ],
  ]);
  $response = @file_get_contents("https://api.postmarkapp.com/email", false, $context);
  if ($response === false) return false;
  if (isset($http_response_header)) {
    foreach ($http_response_header as $header) {
      if (str_starts_with(strtolower($header), "http/")) {
        $parts = explode(" ", $header, 3);
        $code = (int)($parts[1] ?? 0);
        return $code >= 200 && $code < 300;
      }
    }
  }
  return false;
}

/** Sends an account email (password reset, confirmation) through Postmark; false if it couldn't. */
function send_account_email(string $to, string $subject, string $html, string $text): bool {
  $from = getenv("MAIL_FROM");
  $reply = getenv("MAIL_REPLY_TO");
  if (!$from) return false;
  $payload = ["From" => $from, "To" => $to, "Subject" => $subject, "HtmlBody" => $html, "TextBody" => $text];
  if ($reply) $payload["ReplyTo"] = $reply;
  $stream = getenv("POSTMARK_MESSAGE_STREAM");
  if ($stream) $payload["MessageStream"] = $stream;
  // Tests: written to a file instead of sent (scripts/lib/character-api-test.mjs sets it).
  $capture = getenv("WS_MAIL_CAPTURE_FILE");
  if ($capture) return file_put_contents($capture, json_encode($payload) . "\n", FILE_APPEND | LOCK_EX) !== false;
  return send_postmark_email($payload);
}

function builder_url(): string {
  return rtrim(getenv("WS_BUILDER_URL") ?: "https://builder.whisperspace.com", "/");
}

function mail_app_name(): string {
  return getenv("MAIL_APP_NAME") ?: "Whisperspace";
}

function send_password_reset_email(string $email, string $token): bool {
  $app = mail_app_name();
  $resetUrl = builder_url() . "/reset?token=" . urlencode($token);
  return send_account_email(
    $email,
    "$app password reset",
    "<p>We received a request to reset your $app password. <a href=\"$resetUrl\">Click here</a> to reset it.</p>",
    "Reset your password: $resetUrl"
  );
}

function send_email_confirmation(string $email, string $token): bool {
  $app = mail_app_name();
  $url = builder_url() . "/?verify=" . urlencode($token);
  return send_account_email(
    $email,
    "Confirm your $app email",
    "<p>Welcome to $app! <a href=\"$url\">Confirm your email address</a> so the account stays yours.</p><p>If you didn't sign up, ignore this email.</p>",
    "Confirm your email address: $url\n\nIf you didn't sign up, ignore this email."
  );
}

const PASSWORD_RESET_TTL = 3600;
const EMAIL_CONFIRM_TTL = 7 * 86400;
const PASSWORD_MIN_LENGTH = 8;
const PASSWORD_MAX_LENGTH = 200;

/** An error code when a new password won't do, else null. */
function password_problem(string $password): ?string {
  $length = mb_strlen($password);
  if ($length < PASSWORD_MIN_LENGTH) return "password_too_short";
  if ($length > PASSWORD_MAX_LENGTH) return "password_too_long";
  return null;
}

function require_good_password(string $password): void {
  $problem = password_problem($password);
  if ($problem) respond_error(400, $problem, ["minLength" => PASSWORD_MIN_LENGTH, "maxLength" => PASSWORD_MAX_LENGTH]);
}

/**
 * Stores a one-use emailed token: kind 'reset' (password reset), 'verify' (email confirmation) or
 * 'email-change' (account.php; detail is the new address).
 */
function create_user_token(PDO $pdo, string $userId, string $token, string $kind, int $ttl, ?string $detail = null): void {
  $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO password_resets (id, user_id, token_hash, kind, detail, created_at, expires_at)
VALUES (:id, :user_id, :token_hash, :kind, :detail, :created_at, :expires_at)
SQL
  );
  $stmt->execute([
    ":id" => uuid4(),
    ":user_id" => $userId,
    ":token_hash" => hash_token($token),
    ":kind" => $kind,
    ":detail" => $detail,
    ":created_at" => gmdate("c"),
    ":expires_at" => gmdate("c", time() + $ttl),
  ]);
}

/** Uses up an emailed token of that kind; its row, or null if unknown, used, expired or the wrong kind. */
function consume_user_token(PDO $pdo, string $token, string $kind): ?array {
  $stmt = $pdo->prepare("SELECT * FROM password_resets WHERE token_hash = :hash AND kind = :kind LIMIT 1");
  $stmt->execute([":hash" => hash_token($token), ":kind" => $kind]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row || $row["used_at"] !== null) return null;
  $expires = strtotime($row["expires_at"] ?? "");
  if ($expires && $expires < time()) return null;
  // Only one request gets to use it.
  $stmt = $pdo->prepare("UPDATE password_resets SET used_at = :used WHERE id = :id AND used_at IS NULL");
  $stmt->execute([":used" => gmdate("c"), ":id" => $row["id"]]);
  return $stmt->rowCount() === 1 ? $row : null;
}

function mark_email_verified(PDO $pdo, string $userId): void {
  $stmt = $pdo->prepare("UPDATE users SET email_verified_at = COALESCE(email_verified_at, :now) WHERE id = :id");
  $stmt->execute([":now" => gmdate("c"), ":id" => $userId]);
}

/** Emails a confirmation link; false if the email couldn't be sent. */
function start_email_confirmation(PDO $pdo, string $userId, string $email): bool {
  $token = create_token(32);
  create_user_token($pdo, $userId, $token, "verify", EMAIL_CONFIRM_TTL);
  return send_email_confirmation($email, $token);
}

/** The user as the auth endpoints return it. */
function auth_user_payload(array $user, bool $verified): array {
  return ["id" => $user["id"], "email" => $user["email"], "emailVerified" => $verified];
}

function google_oauth_discovery_url(string $state): string {
  $clientId = getenv("WS_OAUTH_GOOGLE_CLIENT_ID");
  $redirect = getenv("WS_OAUTH_GOOGLE_REDIRECT_URI");
  if (!$clientId || !$redirect) return "";
  $params = [
    "client_id" => $clientId,
    "redirect_uri" => $redirect,
    "response_type" => "code",
    "scope" => "openid email",
    "access_type" => "offline",
    "include_granted_scopes" => "true",
    // Always show Google's account picker: without it Google signs in with the browser's current
    // Google account, and someone with several can't choose (Stuart, 2026-12-22).
    "prompt" => "select_account",
  ];
  if ($state !== "") $params["state"] = $state;
  return "https://accounts.google.com/o/oauth2/v2/auth?" . http_build_query($params);
}

function fetch_google_tokens(string $code): ?array {
  $clientId = getenv("WS_OAUTH_GOOGLE_CLIENT_ID");
  $clientSecret = getenv("WS_OAUTH_GOOGLE_CLIENT_SECRET");
  $redirect = getenv("WS_OAUTH_GOOGLE_REDIRECT_URI");
  if (!$clientId || !$clientSecret || !$redirect) return null;
  $payload = [
    "code" => $code,
    "client_id" => $clientId,
    "client_secret" => $clientSecret,
    "redirect_uri" => $redirect,
    "grant_type" => "authorization_code",
  ];
  $context = stream_context_create([
    "http" => [
      "method" => "POST",
      "header" => "Content-Type: application/x-www-form-urlencoded\r\n",
      "content" => http_build_query($payload),
      "timeout" => 5,
    ],
  ]);
  $response = @file_get_contents(getenv("WS_OAUTH_GOOGLE_TOKEN_URL") ?: "https://oauth2.googleapis.com/token", false, $context);
  if ($response === false) return null;
  $decoded = json_decode($response, true);
  return is_array($decoded) ? $decoded : null;
}

function fetch_google_profile(string $accessToken): ?array {
  $context = stream_context_create([
    "http" => [
      "method" => "GET",
      "header" => "Authorization: Bearer $accessToken\r\n",
      "timeout" => 5,
    ],
  ]);
  $response = @file_get_contents(getenv("WS_OAUTH_GOOGLE_USERINFO_URL") ?: "https://openidconnect.googleapis.com/v1/userinfo", false, $context);
  if ($response === false) return null;
  $decoded = json_decode($response, true);
  return is_array($decoded) ? $decoded : null;
}

/**
 * Where to send someone after Google sign-in: an address on the builder's own origin, else the builder.
 * Backslashes, whitespace and control characters are refused: browsers read "https://evil.example\@builder…"
 * as evil.example.
 */
function normalize_return_url(string $value): string {
  $fallback = builder_url();
  if ($value === "" || preg_match('/[\\\\\s\x00-\x1f\x7f]/', $value)) return $fallback;
  $parts = parse_url($fallback);
  $origin = ($parts["scheme"] ?? "https") . "://" . ($parts["host"] ?? "") . (isset($parts["port"]) ? ":" . $parts["port"] : "");
  if ($value === $origin) return $value;
  foreach (["/", "?", "#"] as $next) {
    if (str_starts_with($value, $origin . $next)) return $value;
  }
  return $fallback;
}

const OAUTH_NONCE_COOKIE = "ws_oauth_nonce";

function set_oauth_nonce_cookie(string $value, int $expires): void {
  $opts = ["expires" => $expires, "path" => "/", "httponly" => true, "samesite" => "Lax"];
  if (is_secure_request()) $opts["secure"] = true;
  setcookie(OAUTH_NONCE_COOKIE, $value, $opts);
}

function base64url_encode(string $value): string {
  return rtrim(strtr(base64_encode($value), "+/", "-_"), "=");
}

function base64url_decode(string $value): string {
  return (string)base64_decode(strtr($value, "-_", "+/"), true);
}

function find_or_create_user_for_google(PDO $pdo, array $profile): ?array {
  $driver = db_driver();
  $provider = "google";
  $providerId = $profile["sub"] ?? $profile["id"] ?? null;
  $email = $profile["email"] ?? null;
  if (!$providerId || !$email) return null;
  $stmt = $pdo->prepare("SELECT owner_user_id FROM oauth_accounts WHERE provider = :provider AND provider_user_id = :pid LIMIT 1");
  $stmt->execute([
    ":provider" => $provider,
    ":pid" => $providerId,
  ]);
  $link = $stmt->fetch(PDO::FETCH_ASSOC);
  if ($link && $link["owner_user_id"]) {
    $stmt = $pdo->prepare("SELECT id, email, is_admin FROM users WHERE id = :id LIMIT 1");
    $stmt->execute([
      ":id" => $link["owner_user_id"],
    ]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user) {
      mark_email_verified($pdo, (string)$user["id"]);
      return $user;
    }
  }
  $user = find_user_by_email($pdo, $email);
  if ($user && empty($user["email_verified_at"])) {
    // An account nobody has proven owns this address, e.g. one someone else signed up with first.
    // Google has just proven it: the password and every way in go, so only the owner is left in.
    // (They can set a password again with a reset.)
    disown_unverified_account($pdo, (string)$user["id"]);
  }
  if (!$user) {
    $emailLower = strtolower($email);
    try {
      $now = gmdate("c");
      $id = uuid4();
      $stmt = $pdo->prepare("INSERT INTO users (id, email, email_verified_at, created_at, updated_at) VALUES (:id, :email, :verified, :created_at, :updated_at)");
      $stmt->execute([
        ":id" => $id,
        ":email" => $emailLower,
        ":verified" => $now,
        ":created_at" => $now,
        ":updated_at" => $now,
      ]);
      $user = ["id" => $id, "email" => $emailLower, "is_admin" => 0];
    } catch (PDOException $e) {
      // Legacy compatibility: fallback for Laravel-style users schema.
      $name = explode("@", $emailLower, 2)[0] ?? "user";
      $name = trim((string)preg_replace("/[._-]+/", " ", $name));
      if ($name === "") $name = "user";
      $stmt = $pdo->prepare("INSERT INTO users (name, email, password, is_admin, created_at, updated_at) VALUES (:name, :email, NULL, 0, :created_at, :updated_at)");
      $stmt->execute([
        ":name" => $name,
        ":email" => $emailLower,
        ":created_at" => gmdate("Y-m-d H:i:s"),
        ":updated_at" => gmdate("Y-m-d H:i:s"),
      ]);
      $existing = find_user_by_email($pdo, $emailLower);
      if (!$existing) throw $e;
      $user = [
        "id" => (string)$existing["id"],
        "email" => $emailLower,
        "is_admin" => (int)($existing["is_admin"] ?? 0),
      ];
    }
  }
  mark_email_verified($pdo, (string)$user["id"]);
  $now = gmdate("c");
  if (is_mysql_driver($driver)) {
    $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO oauth_accounts (id, provider, provider_user_id, owner_user_id, created_at, updated_at)
VALUES (:id, :provider, :pid, :owner, :created, :updated)
ON DUPLICATE KEY UPDATE
  owner_user_id = VALUES(owner_user_id),
  updated_at = VALUES(updated_at)
SQL
    );
  } else {
    $stmt = $pdo->prepare("INSERT OR REPLACE INTO oauth_accounts (id, provider, provider_user_id, owner_user_id, created_at, updated_at) VALUES (:id, :provider, :pid, :owner, :created, :updated)");
  }
  $stmt->execute([
    ":id" => uuid4(),
    ":provider" => $provider,
    ":pid" => $providerId,
    ":owner" => $user["id"],
    ":created" => $now,
    ":updated" => $now,
  ]);
  return $user;
}

/** Ends every way into an account whose email was never proven: password, sessions, integration tokens. */
function disown_unverified_account(PDO $pdo, string $userId): void {
  $now = gmdate("c");
  $pdo->prepare("UPDATE users SET password_hash = NULL, updated_at = :now WHERE id = :id")->execute([":now" => $now, ":id" => $userId]);
  if (column_exists($pdo, "users", "password")) {
    $pdo->prepare("UPDATE users SET password = NULL WHERE id = :id")->execute([":id" => $userId]);
  }
  close_every_way_in($pdo, $userId);
}

function get_visibility_param(): ?string {
  $value = $_GET["visibility"] ?? null;
  if (!is_string($value)) return null;
  $normalized = strtolower(trim($value));
  if ($normalized === "public" || $normalized === "private") return $normalized;
  return null;
}

/** A bcrypt hash of a thrown-away random password, at the cost new ones use (12): see the login route. */
function login_dummy_hash(): string {
  return '$2y$12$fE38MOJ5N5kvV3EeO.HytewubunkbLdcG3LL8B8tYA7K1PwR1bIBy';
}

function handle_auth_routes(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if (!isset($tail[1])) {
    respond_error(404, "not_found");
  }
  if ($tail[1] === "link") handle_session_link($pdo, $tail);
  switch ($tail[1]) {
    case "signup":
      if ($method !== "POST") respond_error(405, "method_not_allowed");
      require_our_own_page();
      $body = parse_body();
      $email = trim($body["email"] ?? "");
      $password = $body["password"] ?? "";
      if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($password) || $password === "") {
        respond_error(400, "invalid_credentials");
      }
      require_good_password($password);
      rate_limit(10, 3600, "signup");
      $existing = find_user_by_email($pdo, $email);
      if ($existing) respond_error(409, "user_exists");
      $hash = password_hash($password, PASSWORD_BCRYPT);
      $user = create_user($pdo, $email, $hash);
      issue_session($pdo, $user["id"]);
      // The account works at once; the link proves the address (until then Google sign-in with it wins).
      start_email_confirmation($pdo, (string)$user["id"], $user["email"]);
      respond(201, ["user" => auth_user_payload($user, false)]);
      break;

    case "login":
      if ($method !== "POST") respond_error(405, "method_not_allowed");
      require_our_own_page();
      $body = parse_body();
      $email = trim($body["email"] ?? "");
      $password = $body["password"] ?? "";
      if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($password) || $password === "") {
        respond_error(400, "invalid_credentials");
      }
      // Per account as well as per address: guessing one account's password from many IPs is slow too.
      rate_limit(10, 900, "login-account", hash("sha256", strtolower($email)));
      $user = find_user_by_email($pdo, $email);
      $storedHash = (string)($user["password_hash"] ?? $user["password"] ?? "");
      // Check a password even when there's no account (or no password), so the answer takes as long
      // either way and doesn't tell which addresses have accounts.
      $ok = password_verify($password, $storedHash !== "" ? $storedHash : login_dummy_hash());
      if (!$user || $storedHash === "" || !$ok) {
        respond_error(401, "invalid_credentials");
      }
      issue_session($pdo, $user["id"]);
      respond(200, ["user" => auth_user_payload($user, !empty($user["email_verified_at"]))]);
      break;

    case "logout":
      if ($method !== "POST") respond_error(405, "method_not_allowed");
      $user = current_user($pdo);
      require_csrf();
      if ($user) {
        revoke_session($pdo, $user["session_id"]);
      }
      clear_session_cookies();
      respond(200, ["ok" => true]);
      break;

    case "session":
      if ($method !== "GET") respond_error(405, "method_not_allowed");
      $user = current_user($pdo);
      $csrf = current_csrf_token();
      if (!$user) {
        respond(200, ["user" => null, "csrfToken" => $csrf]);
      }
      // hasPassword: Settings asks for the current one (accounts made with Google have none until they set one).
      // preferences: what the account chose in its apps (builder Settings, character groups), on every device.
      $extra = $pdo->prepare("SELECT password_hash, preferences FROM users WHERE id = :id");
      $extra->execute([":id" => $user["id"]]);
      $extra = $extra->fetch(PDO::FETCH_ASSOC) ?: [];
      respond(200, ["user" => ["id" => $user["id"], "email" => $user["email"], "emailVerified" => $user["email_verified"], "isAdmin" => (bool)$user["is_admin"], "displayName" => $user["display_name"] ?? null, "characterLimit" => character_limit($pdo, (string)$user["id"]), "suspension" => user_suspension($user), "hasPassword" => (string)($extra["password_hash"] ?? "") !== "", "preferences" => (object)account_preferences_decode($extra["preferences"] ?? null)], "csrfToken" => $csrf]);
      break;

    case "csrf":
      if ($method !== "GET") respond_error(405, "method_not_allowed");
      $user = current_user($pdo);
      respond(200, [
        "csrfToken" => current_csrf_token(),
        "authenticated" => (bool)$user,
      ]);
      break;

    case "obr-guest":
      if ($method !== "POST") respond_error(405, "method_not_allowed");
      $body = parse_body();
      $roomId = trim((string)($body["roomId"] ?? ""));
      if ($roomId === "") {
        respond_error(400, "missing_room_id");
      }
      if (strlen($roomId) > 160) {
        respond_error(400, "invalid_room_id");
      }
      $session = issue_obr_guest_session($pdo, $roomId);
      respond(200, [
        "ok" => true,
        "roomId" => $session["roomId"],
        "expiresAt" => $session["expiresAt"],
        "deprecated" => true,
      ]);
      break;

    case "obr-room-capability":
      if ($method !== "POST") respond_error(405, "method_not_allowed");
      require_csrf();
      $user = require_auth($pdo);
      $body = parse_body();
      $roomId = trim((string)($body["roomId"] ?? ""));
      if ($roomId === "") {
        respond_error(400, "missing_room_id");
      }
      if (strlen($roomId) > 160) {
        respond_error(400, "invalid_room_id");
      }
      $capability = issue_obr_room_capability($pdo, $roomId, $user["id"]);
      respond(200, [
        "ok" => true,
        "roomId" => $capability["roomId"],
        "expiresAt" => $capability["expiresAt"],
        "capability" => $capability["token"],
      ]);
      break;

    case "password":
      if (!isset($tail[2])) respond_error(404, "not_found");
      if ($tail[2] === "request") {
        if ($method !== "POST") respond_error(405, "method_not_allowed");
        $body = parse_body();
        $email = trim($body["email"] ?? "");
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
          respond_error(400, "invalid_email");
        }
        rate_limit(5, 3600, "password-request");
        rate_limit(5, 3600, "password-request-account", hash("sha256", strtolower($email)));
        // The same answer, as fast, whether or not there's an account: the email goes after it.
        respond_then(200, ["ok" => true], function () use ($pdo, $email): void {
          $user = find_user_by_email($pdo, $email);
          if (!$user) return;
          $token = create_token(32);
          create_user_token($pdo, (string)$user["id"], $token, "reset", PASSWORD_RESET_TTL);
          if (!send_password_reset_email($email, $token)) error_log("character-api: password reset email failed");
        });
      }
      if ($tail[2] === "change") {
        if ($method !== "POST") respond_error(405, "method_not_allowed");
        account_change_password($pdo);
      }
      if ($tail[2] === "reset") {
        if ($method !== "POST") respond_error(405, "method_not_allowed");
        $body = parse_body();
        $token = $body["token"] ?? "";
        $newPassword = $body["newPassword"] ?? "";
        if (!is_string($token) || !is_string($newPassword) || $token === "" || $newPassword === "") {
          respond_error(400, "missing_fields");
        }
        require_good_password($newPassword);
        rate_limit(20, 3600, "password-reset");
        $reset = consume_user_token($pdo, $token, "reset");
        if (!$reset) {
          respond_error(400, "invalid_token");
        }
        $hash = password_hash($newPassword, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare("UPDATE users SET password_hash = :hash, updated_at = :updated WHERE id = :id");
        $stmt->execute([
          ":hash" => $hash,
          ":updated" => gmdate("c"),
          ":id" => $reset["user_id"],
        ]);
        close_every_way_in($pdo, (string)$reset["user_id"]);
        // The link reached the inbox, so the address is proven.
        mark_email_verified($pdo, (string)$reset["user_id"]);
        $app = mail_app_name();
        $email = $pdo->prepare("SELECT email FROM users WHERE id = :id");
        $email->execute([":id" => $reset["user_id"]]);
        $to = (string)$email->fetchColumn();
        respond_then(200, ["ok" => true], fn() => account_notice(
          $to,
          "Your $app password was reset",
          "Your $app password was just reset. Every device was signed out, and apps connected to your account were disconnected: sign in again where you play, and connect the apps you use again in Settings → Connections."
        ));
      }
      respond_error(404, "not_found");
      break;

    case "email":
      if ($method !== "POST") respond_error(405, "method_not_allowed");
      if (($tail[2] ?? "") === "verify") {
        // From the emailed link; works in any browser, signed in or not.
        rate_limit(20, 3600, "email-verify");
        $token = parse_body()["token"] ?? "";
        if (!is_string($token) || $token === "") respond_error(400, "missing_fields");
        $row = consume_user_token($pdo, $token, "verify");
        // Or the link that moves the account to a new address (account.php), which responds itself.
        if (!$row && account_confirm_email_change($pdo, $token)) exit;
        if (!$row) respond_error(400, "invalid_token");
        mark_email_verified($pdo, (string)$row["user_id"]);
        respond(200, ["ok" => true]);
      }
      if (($tail[2] ?? "") === "change") account_change_email($pdo);
      if (($tail[2] ?? "") === "resend") {
        require_csrf();
        $user = require_auth($pdo);
        if ($user["email_verified"]) respond_error(409, "already_verified");
        rate_limit(3, 3600, "email-resend", (string)$user["id"]);
        if (!start_email_confirmation($pdo, (string)$user["id"], $user["email"])) respond_error(500, "email_failure");
        respond(200, ["ok" => true]);
      }
      respond_error(404, "not_found");
      break;

    case "account":
      if (isset($tail[2])) respond_error(404, "not_found");
      if ($method !== "DELETE") respond_error(405, "method_not_allowed");
      account_delete($pdo);
      break;

    case "oauth":
      if (!isset($tail[2]) || $tail[2] !== "google") {
        respond_error(404, "not_found");
      }
      if ($method !== "GET") respond_error(405, "method_not_allowed");
      $code = $_GET["code"] ?? "";
      $state = $_GET["state"] ?? "";
      if (!is_string($code) || !is_string($state)) respond_error(400, "invalid_request");
      if ($code === "") {
        // Out: the state carries a one-time nonce (also in a cookie only this browser has) and
        // where to return. Back: both must match, so nobody can finish a sign-in they didn't start here.
        $nonce = create_token(16);
        $redirect = google_oauth_discovery_url($nonce . "." . base64url_encode(normalize_return_url($state)));
        if (!$redirect) respond_error(500, "oauth_unconfigured");
        set_oauth_nonce_cookie($nonce, time() + 600);
        header("Location: $redirect");
        exit;
      }
      [$nonce, $encodedReturn] = array_pad(explode(".", $state, 2), 2, "");
      $expected = $_COOKIE[OAUTH_NONCE_COOKIE] ?? "";
      set_oauth_nonce_cookie("", time() - 3600);
      if ($nonce === "" || !is_string($expected) || $expected === "" || !hash_equals($expected, $nonce)) {
        respond_error(400, "oauth_state_mismatch");
      }
      $tokens = fetch_google_tokens($code);
      if (!$tokens || empty($tokens["access_token"])) {
        respond_error(500, "oauth_token_failure");
      }
      $profile = fetch_google_profile($tokens["access_token"]);
      if (!$profile) {
        respond_error(500, "oauth_profile_failure");
      }
      // Only an address Google itself has confirmed proves anything.
      $googleVerified = $profile["email_verified"] ?? false;
      if ($googleVerified !== true && $googleVerified !== "true") {
        respond_error(403, "oauth_email_unverified");
      }
      $user = find_or_create_user_for_google($pdo, $profile);
      if (!$user) {
        respond_error(500, "oauth_user_failure");
      }
      issue_session($pdo, $user["id"]);
      $return = normalize_return_url(base64url_decode($encodedReturn));
      header("Location: $return");
      exit;
      break;

    default:
      respond_error(404, "not_found");
  }
}

/** The user's own characters (admins too: everyone's are under GET /admin/characters). */
function list_characters_for_user(PDO $pdo, array $user): array {
  $stmt = $pdo->prepare("SELECT id, name, data, updated_at, owner_user_id, visibility FROM characters WHERE owner_user_id = :uid ORDER BY updated_at DESC");
  $stmt->execute([":uid" => $user["id"]]);
  return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Character pictures must be this API's media (uploaded through POST /characters/media). */
function character_image_errors(array $body): array {
  $images = $body["images"] ?? null;
  if (!is_array($images)) return [];
  $errors = [];
  foreach (["portrait", "token"] as $kind) {
    if (isset($images[$kind]) && !npc_media_url_is_ours($images[$kind])) $errors[] = "images.{$kind} must be a picture uploaded here";
  }
  return $errors;
}

/** Deletes a character; its pictures go unless something else (a copy, a pregen) uses them. */
function character_delete_row(PDO $pdo, string $id, string $data): void {
  $record = json_decode($data, true);
  $files = npc_image_files(["images" => is_array($record["images"] ?? null) ? $record["images"] : []]);
  $pdo->prepare("DELETE FROM characters WHERE id = :id")->execute([":id" => $id]);
  if ($files) npc_cleanup_media($pdo, $files);
}

function handle_characters(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  // POST /characters/media?kind=portrait|token[&frame=0] (raw image body): a character's picture,
  // stored and sized as NPC pictures are (tokens get the round frame unless frame=0); returns its
  // URL for the record's images.portrait / images.token.
  if (count($tail) === 2 && $tail[1] === "media") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    require_csrf();
    $user = require_auth($pdo);
    rate_limit(60, 3600, "character-media", (string)$user["id"]);
    $kind = (string)($_GET["kind"] ?? "portrait");
    if (!in_array($kind, ["portrait", "token"], true)) respond_error(400, "invalid_kind", ["message" => "kind is portrait or token."]);
    $file = npc_store_image(npc_process_image(read_upload_body(), $kind, ($_GET["frame"] ?? "1") !== "0"));
    respond(201, ["url" => npc_media_base_url() . "/npc-media/" . $file]);
  }
  if (count($tail) === 1) {
    if ($method === "GET") {
      $user = require_auth($pdo);
      $rows = list_characters_for_user($pdo, $user);
      $list = [];
      foreach ($rows as $row) {
        // Defense-in-depth: the list never emits another user's rows.
        if (($row["owner_user_id"] ?? null) !== $user["id"]) {
          continue;
        }
        $decoded = json_decode($row["data"] ?? "", true);
        $record = is_array($decoded) ? normalize_record($decoded) : [];
        $list[] = [
          "id" => $row["id"],
          "name" => $row["name"],
          "updatedAt" => $row["updated_at"],
          "visibility" => $row["visibility"],
          "tags" => normalize_tags($record["tags"] ?? []),
        ];
      }
      respond(200, $list);
    }
    if ($method === "POST") {
      require_csrf();
      $user = require_auth($pdo);
      rate_limit(600, 3600, "character-write", (string)$user["id"]);
      character_require_room($pdo, $user);
      $body = parse_body();
      $visibility = get_visibility_param() ?? $body["visibility"] ?? "private";
      unset($body["visibility"]);
      $visibility = $visibility === "public" ? "public" : "private";
      $errors = array_merge(validate_record($body), character_image_errors($body));
      if ($errors) {
        respond_error(400, "validation_failed", $errors);
      }
      $id = $body["id"] ?? uuid4();
      $name = $body["name"] ?? "";
      $now = gmdate("c");
      $body["id"] = $id;
      $body["createdAt"] = $body["createdAt"] ?? $now;
      $body["updatedAt"] = $body["updatedAt"] ?? $now;
      $stmt = $pdo->prepare("SELECT id FROM characters WHERE id = :id");
      $stmt->execute([":id" => $id]);
      if ($stmt->fetch()) {
        respond_error(409, "conflict", ["message" => "Character already exists"]);
      }
      $stmt = $pdo->prepare("INSERT INTO characters (id, name, data, created_at, updated_at, owner_user_id, visibility) VALUES (:id, :name, :data, :created_at, :updated_at, :owner, :visibility)");
      $stmt->execute([
        ":id" => $id,
        ":name" => $name,
        ":data" => json_encode($body, JSON_UNESCAPED_SLASHES),
        ":created_at" => $body["createdAt"],
        ":updated_at" => $body["updatedAt"],
        ":owner" => $user["id"],
        ":visibility" => $visibility,
      ]);
      respond(201, $body);
    }
    respond_error(405, "method_not_allowed");
  }
  $id = $tail[1] ?? "";
  if ($id === "") {
    respond_error(400, "missing_id");
  }
  if ($method === "GET") {
    $stmt = $pdo->prepare("SELECT data, visibility, owner_user_id FROM characters WHERE id = :id");
    $stmt->execute([":id" => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) respond_error(404, "not_found");
    if ($row["visibility"] !== "public") {
      $user = current_user($pdo);
      if (!$user || ($row["owner_user_id"] !== $user["id"] && !$user["is_admin"])) {
        respond_error(403, "forbidden");
      }
    }
    header("X-Character-Visibility: " . $row["visibility"]);
    $decoded = json_decode($row["data"], true);
    $record = is_array($decoded) ? normalize_record($decoded) : [];
    respond(200, $record);
  }
  if (!in_array($method, ["PUT", "DELETE"], true)) {
    respond_error(405, "method_not_allowed");
  }
  require_csrf();
  $user = require_auth($pdo);
  $stmt = $pdo->prepare("SELECT owner_user_id, visibility, data, updated_at FROM characters WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) respond_error(404, "not_found");
  if ($row["owner_user_id"] !== $user["id"] && !$user["is_admin"]) {
    respond_error(403, "forbidden");
  }
  if ($method === "DELETE") {
    character_delete_row($pdo, $id, (string)$row["data"]);
    respond(200, ["ok" => true]);
  }
  rate_limit(600, 3600, "character-write", (string)$user["id"]);
  $body = parse_body();
  if (($body["id"] ?? $id) !== $id) {
    respond_error(400, "id_mismatch");
  }
  $visibility = get_visibility_param() ?? $body["visibility"] ?? $row["visibility"];
  unset($body["visibility"]);
  $visibility = $visibility === "public" ? "public" : "private";
  $ifUnmod = get_if_unmodified_since();
  $remoteUpdated = strtotime($row["updated_at"] ?? "");
  if ($ifUnmod) {
    $clientUpdated = strtotime($ifUnmod);
    if ($remoteUpdated && $clientUpdated && $remoteUpdated > $clientUpdated && !isset($_GET["force"])) {
      $decoded = json_decode($row["data"], true);
      $current = is_array($decoded) ? normalize_record($decoded) : [];
      respond_error(409, "conflict", ["current" => $current]);
    }
  }
  $now = gmdate("c");
  $record = json_decode($row["data"], true) ?? [];
  $body["createdAt"] = $body["createdAt"] ?? ($record["createdAt"] ?? $now);
  $body["updatedAt"] = $now;
  $body["id"] = $id;
  $errors = array_merge(validate_record($body), character_image_errors($body));
  if ($errors) {
    respond_error(400, "validation_failed", $errors);
  }
  $stmt = $pdo->prepare("UPDATE characters SET name = :name, data = :data, updated_at = :updated, visibility = :visibility WHERE id = :id");
  $stmt->execute([
    ":id" => $id,
    ":name" => $body["name"] ?? "",
    ":data" => json_encode($body, JSON_UNESCAPED_SLASHES),
    ":updated" => $body["updatedAt"],
    ":visibility" => $visibility,
  ]);
  // A replaced or removed picture goes unless something else uses it.
  $before = npc_image_files(["images" => is_array($record["images"] ?? null) ? $record["images"] : []]);
  $after = npc_image_files(["images" => is_array($body["images"] ?? null) ? $body["images"] : []]);
  if ($gone = array_diff($before, $after)) npc_cleanup_media($pdo, $gone);
  respond(200, $body);
}

function handle_admin_routes(PDO $pdo, array $tail, bool $hasValidApiKey): void {
  if (($tail[1] ?? null) === "reports") handle_admin_reports($pdo, $tail, $hasValidApiKey);
  if (($tail[1] ?? null) === "users") handle_admin_users($pdo, $tail, $hasValidApiKey);
  if (!isset($tail[1]) || $tail[1] !== "characters") {
    respond_error(404, "not_found");
  }
  $user = require_admin($pdo, $hasValidApiKey);
  $method = $_SERVER["REQUEST_METHOD"];
  // GET /admin/characters[?q=&limit=&offset=]: every user's characters, newest first, each with its
  // owner by display name (never email); q matches the character's name, the owner's display name,
  // or exactly the owner's email (to find someone's characters for support). count: how many match.
  if ($method === "GET") {
    $where = "1 = 1";
    $params = [];
    $q = trim((string)($_GET["q"] ?? ""));
    if ($q !== "") {
      $where = "(LOWER(c.name) LIKE :like OR LOWER(COALESCE(u.display_name, '')) LIKE :like2 OR LOWER(COALESCE(u.email, '')) = :email)";
      $like = "%" . strtolower(addcslashes($q, "%_\\")) . "%";
      $params = [":like" => $like, ":like2" => $like, ":email" => strtolower($q)];
    }
    $limit = max(1, min(200, (int)($_GET["limit"] ?? 100)));
    $offset = max(0, (int)($_GET["offset"] ?? 0));
    $from = " FROM characters c LEFT JOIN users u ON u.id = c.owner_user_id WHERE {$where}";
    $count = $pdo->prepare("SELECT COUNT(*)" . $from);
    $count->execute($params);
    $stmt = $pdo->prepare("SELECT c.id, c.name, c.visibility, c.created_at, c.updated_at, c.owner_user_id, u.display_name" . $from . " ORDER BY c.updated_at DESC LIMIT {$limit} OFFSET {$offset}");
    $stmt->execute($params);
    $items = array_map(fn(array $r) => [
      "id" => $r["id"],
      "name" => $r["name"],
      "visibility" => $r["visibility"],
      "created_at" => $r["created_at"],
      "updated_at" => $r["updated_at"],
      "owner" => $r["owner_user_id"] ? ["id" => $r["owner_user_id"], "displayName" => $r["display_name"]] : null,
    ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    respond(200, ["count" => (int)$count->fetchColumn(), "items" => $items]);
  }
  respond_error(405, "method_not_allowed");
}

function get_obr_room_id(): string {
  $roomId = $_GET["roomId"] ?? "";
  if (!is_string($roomId)) $roomId = "";
  $roomId = trim($roomId);
  return $roomId;
}

// Retired per-room sheet storage (no client uses it since room backups): master key and admins only,
// since a room capability says nothing about who may change a room's sheets.
function handle_obr_instance_route(PDO $pdo, array $tail, bool $hasValidApiKey): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $instanceId = $tail[1] ?? "";
  if (!is_string($instanceId) || trim($instanceId) === "") {
    respond_error(400, "missing_instance_id");
  }
  $instanceId = trim($instanceId);
  $roomId = get_obr_room_id();
  if ($roomId === "") {
    respond_error(400, "missing_room_id");
  }

  if ($method === "GET") {
    require_admin($pdo, $hasValidApiKey);
    $stmt = $pdo->prepare("SELECT data, updated_at FROM obr_instance_sheets WHERE room_id = :room AND instance_id = :instance");
    $stmt->execute([
      ":room" => $roomId,
      ":instance" => $instanceId,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
      respond(200, [
        "instanceId" => $instanceId,
        "roomId" => $roomId,
        "updatedAt" => null,
        "found" => false,
        "sheet" => null,
      ]);
    }
    $decoded = json_decode($row["data"] ?? "", true);
    $record = is_array($decoded) ? normalize_record($decoded) : [];
    respond(200, [
      "instanceId" => $instanceId,
      "roomId" => $roomId,
      "updatedAt" => $row["updated_at"] ?? null,
      "found" => true,
      "sheet" => $record,
    ]);
  }

  if ($method === "PUT") {
    observability_increment("obr_instance_put_attempt");
    require_admin($pdo, $hasValidApiKey);
    $body = parse_body();
    $sheet = $body["sheet"] ?? null;
    if (!is_array($sheet)) {
      respond_error(400, "missing_sheet");
    }
    $errors = validate_record($sheet);
    if ($errors) {
      observability_increment("obr_instance_put_validation_failed");
      observability_log("obr_instance_put_validation_failed", [
        "roomId" => $roomId,
        "instanceId" => $instanceId,
        "errorCount" => count($errors),
      ], 5);
      respond_error(400, "validation_failed", $errors);
    }
    $now = gmdate("c");
    $sheet["updatedAt"] = $sheet["updatedAt"] ?? $now;
    $sheet["id"] = $sheet["id"] ?? ($instanceId);
    $stmt = $pdo->prepare("SELECT room_id FROM obr_instance_sheets WHERE room_id = :room AND instance_id = :instance");
    $stmt->execute([
      ":room" => $roomId,
      ":instance" => $instanceId,
    ]);
    if ($stmt->fetch(PDO::FETCH_ASSOC)) {
      $up = $pdo->prepare("UPDATE obr_instance_sheets SET data = :data, updated_at = :updated WHERE room_id = :room AND instance_id = :instance");
      $up->execute([
        ":data" => json_encode($sheet, JSON_UNESCAPED_SLASHES),
        ":updated" => $now,
        ":room" => $roomId,
        ":instance" => $instanceId,
      ]);
    } else {
      $ins = $pdo->prepare("INSERT INTO obr_instance_sheets (room_id, instance_id, data, updated_at) VALUES (:room, :instance, :data, :updated)");
      $ins->execute([
        ":room" => $roomId,
        ":instance" => $instanceId,
        ":data" => json_encode($sheet, JSON_UNESCAPED_SLASHES),
        ":updated" => $now,
      ]);
    }
    observability_increment("obr_instance_put_ok");
    respond(200, [
      "ok" => true,
      "instanceId" => $instanceId,
      "roomId" => $roomId,
      "updatedAt" => $now,
    ]);
  }

  if ($method === "DELETE") {
    observability_increment("obr_instance_delete_attempt");
    require_admin($pdo, $hasValidApiKey);
    $stmt = $pdo->prepare("DELETE FROM obr_instance_sheets WHERE room_id = :room AND instance_id = :instance");
    $stmt->execute([
      ":room" => $roomId,
      ":instance" => $instanceId,
    ]);
    observability_increment("obr_instance_delete_ok");
    respond(200, ["ok" => true]);
  }

  respond_error(405, "method_not_allowed");
}

function normalize_obr_room_backup_snapshot($snapshot): ?array {
  if (!is_array($snapshot)) return null;
  $createdAt = (int)($snapshot["createdAt"] ?? 0);
  $source = ($snapshot["source"] ?? "manual") === "auto" ? "auto" : "manual";
  $sheets = $snapshot["sheets"] ?? null;
  if ($createdAt <= 0 || !is_array($sheets) || count($sheets) > OBR_ROOM_BACKUP_MAX_SHEETS) return null;
  $normalizedSheets = [];
  foreach ($sheets as $sheetEntry) {
    if (!is_array($sheetEntry)) return null;
    foreach (["tokenId", "label", "characterInstanceId"] as $field) {
      if (isset($sheetEntry[$field]) && !is_scalar($sheetEntry[$field])) return null;
    }
    $tokenId = trim((string)($sheetEntry["tokenId"] ?? ""));
    $label = mb_substr(trim((string)($sheetEntry["label"] ?? "")), 0, RECORD_NAME_MAX);
    $characterInstanceId = trim((string)($sheetEntry["characterInstanceId"] ?? ""));
    $sheet = $sheetEntry["sheet"] ?? null;
    if ($tokenId === "" || strlen($tokenId) > 160 || strlen($characterInstanceId) > 160 || !is_array($sheet)) return null;
    $normalizedSheets[] = [
      "tokenId" => $tokenId,
      "label" => $label === "" ? "Unnamed" : $label,
      "characterInstanceId" => $characterInstanceId === "" ? null : $characterInstanceId,
      "sheet" => $sheet,
    ];
  }
  return [
    "createdAt" => $createdAt,
    "source" => $source,
    "sheets" => $normalizedSheets,
  ];
}

/** A room's backups, newest first; $ownerId limits them to one user's (null = everyone's). */
function query_obr_room_backups(PDO $pdo, string $roomId, ?string $ownerId, string $columns, int $limit): array {
  $where = "room_id = :room" . ($ownerId === null ? "" : " AND created_by_user_id = :owner");
  $stmt = $pdo->prepare("SELECT $columns FROM obr_room_backups WHERE $where ORDER BY created_at DESC LIMIT " . max(1, $limit));
  $stmt->execute([":room" => $roomId] + ($ownerId === null ? [] : [":owner" => $ownerId]));
  return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function list_obr_room_backups(PDO $pdo, string $roomId, ?string $ownerId, int $limit = 2): array {
  return query_obr_room_backups($pdo, $roomId, $ownerId, "id, room_id, source, entry_count, total_bytes, created_at", $limit);
}

function get_latest_obr_room_backup(PDO $pdo, string $roomId, ?string $ownerId): ?array {
  return query_obr_room_backups($pdo, $roomId, $ownerId, "id, room_id, source, entry_count, total_bytes, created_at, data", 1)[0] ?? null;
}

/** What a user's room backups will take up once one is saved for this room: every other room's, and the one of this room that stays with it. */
function kept_obr_room_backup_bytes(PDO $pdo, string $userId, string $roomId): int {
  $others = $pdo->prepare("SELECT COALESCE(SUM(total_bytes), 0) FROM obr_room_backups WHERE created_by_user_id = :user AND room_id <> :room");
  $others->execute([":user" => $userId, ":room" => $roomId]);
  return (int)$others->fetchColumn() + (int)(list_obr_room_backups($pdo, $roomId, $userId, 1)[0]["total_bytes"] ?? 0);
}

/** Keeps each user's newest $keep backups of the room. */
function trim_obr_room_backups(PDO $pdo, string $roomId, string $ownerId, int $keep = 2): void {
  $rows = list_obr_room_backups($pdo, $roomId, $ownerId, 50);
  if (count($rows) <= $keep) return;
  $deleteIds = array_map(fn($row) => $row["id"], array_slice($rows, $keep));
  if (!$deleteIds) return;
  $placeholders = implode(",", array_fill(0, count($deleteIds), "?"));
  $stmt = $pdo->prepare("DELETE FROM obr_room_backups WHERE id IN ($placeholders)");
  $stmt->execute($deleteIds);
}

function handle_obr_room_backups_route(PDO $pdo, array $tail, bool $hasValidApiKey): void {
  $roomId = get_obr_room_id();
  if ($roomId === "") {
    respond_error(400, "missing_room_id");
  }
  $ownerId = require_obr_room_access($pdo, $roomId, $hasValidApiKey);
  $method = $_SERVER["REQUEST_METHOD"];
  $mode = $tail[1] ?? "";

  if ($method === "GET" && $mode === "latest") {
    $row = get_latest_obr_room_backup($pdo, $roomId, $ownerId);
    if (!$row) {
      respond(200, ["found" => false, "roomId" => $roomId, "backup" => null]);
    }
    $decoded = json_decode($row["data"] ?? "", true);
    $snapshot = normalize_obr_room_backup_snapshot($decoded);
    if (!$snapshot) {
      respond_error(500, "backup_corrupt");
    }
    respond(200, [
      "found" => true,
      "roomId" => $roomId,
      "backup" => [
        "id" => $row["id"],
        "roomId" => $row["room_id"],
        "source" => $row["source"],
        "entryCount" => (int)($row["entry_count"] ?? 0),
        "totalBytes" => (int)($row["total_bytes"] ?? 0),
        "createdAt" => $row["created_at"],
        "snapshot" => $snapshot,
      ],
    ]);
  }

  if ($method === "GET" && ($mode === "" || $mode === null)) {
    $rows = list_obr_room_backups($pdo, $roomId, $ownerId);
    $items = array_map(function ($row) {
      return [
        "id" => $row["id"],
        "roomId" => $row["room_id"],
        "source" => $row["source"],
        "entryCount" => (int)($row["entry_count"] ?? 0),
        "totalBytes" => (int)($row["total_bytes"] ?? 0),
        "createdAt" => $row["created_at"],
      ];
    }, $rows);
    respond(200, $items);
  }

  if ($method === "POST" && ($mode === "" || $mode === null)) {
    require_csrf();
    $user = require_auth($pdo);
    if ($ownerId !== null && $ownerId !== (string)$user["id"]) respond_error(403, "forbidden");
    rate_limit(120, 3600, "obr-backup", (string)$user["id"]);
    $body = parse_body();
    $source = ($body["source"] ?? "manual") === "auto" ? "auto" : "manual";
    $snapshot = normalize_obr_room_backup_snapshot($body["snapshot"] ?? null);
    if (!$snapshot) {
      respond_error(400, "invalid_snapshot");
    }
    $snapshot["source"] = $source;
    $serialized = json_encode($snapshot, JSON_UNESCAPED_SLASHES);
    $totalBytes = strlen($serialized);
    if ($totalBytes > OBR_ROOM_BACKUP_MAX_BYTES) respond_error(413, "backup_too_large", ["max" => OBR_ROOM_BACKUP_MAX_BYTES]);
    // Two saves at once would each find room for itself.
    if (!hold_until_done("room_backup", (string)$user["id"])) respond_error(503, "try_again", ["message" => "Couldn't save that just now: try again in a minute."]);
    $rooms = $pdo->prepare("SELECT COUNT(DISTINCT room_id) FROM obr_room_backups WHERE created_by_user_id = :user AND room_id <> :room");
    $rooms->execute([":user" => $user["id"], ":room" => $roomId]);
    if ((int)$rooms->fetchColumn() >= OBR_BACKUP_ROOMS_MAX_PER_USER) {
      respond_error(409, "backup_room_limit", ["message" => "You have backups of " . OBR_BACKUP_ROOMS_MAX_PER_USER . " rooms."]);
    }
    if (kept_obr_room_backup_bytes($pdo, (string)$user["id"], $roomId) + $totalBytes > OBR_BACKUP_TOTAL_MAX_BYTES) {
      respond_error(409, "backup_space_limit", ["message" => "Your account's space for room backups is full."]);
    }
    $entryCount = count($snapshot["sheets"] ?? []);
    $id = uuid4();
    $createdAt = gmdate("c");
    $stmt = $pdo->prepare("INSERT INTO obr_room_backups (id, room_id, created_by_user_id, source, data, entry_count, total_bytes, created_at) VALUES (:id, :room, :user, :source, :data, :entry_count, :total_bytes, :created_at)");
    $stmt->execute([
      ":id" => $id,
      ":room" => $roomId,
      ":user" => $user["id"],
      ":source" => $source,
      ":data" => $serialized,
      ":entry_count" => $entryCount,
      ":total_bytes" => $totalBytes,
      ":created_at" => $createdAt,
    ]);
    trim_obr_room_backups($pdo, $roomId, (string)$user["id"], 2);
    respond(200, [
      "ok" => true,
      "backup" => [
        "id" => $id,
        "roomId" => $roomId,
        "source" => $source,
        "entryCount" => $entryCount,
        "totalBytes" => $totalBytes,
        "createdAt" => $createdAt,
      ],
    ]);
  }

  respond_error(405, "method_not_allowed");
}

function get_if_unmodified_since(): ?string {
  $headers = function_exists("getallheaders") ? getallheaders() : [];
  $val = $headers["If-Unmodified-Since"] ?? $headers["if-unmodified-since"] ?? null;
  if (!is_string($val) || $val === "") return null;
  return $val;
}

$uri = $_SERVER["REQUEST_URI"] ?? "/";
$path = parse_url($uri, PHP_URL_PATH);
$segments = array_values(array_filter(explode("/", trim($path, "/"))));
$idx = array_search("character-api", $segments, true);
$tail = $idx === false ? [] : array_slice($segments, $idx + 1);

if (count($tail) === 0) {
  respond(200, [
    "status" => "ok",
    "endpoints" => [
      "GET /character-api/health",
      "GET /character-api/schema.json",
      "POST /character-api/auth/signup",
      "POST /character-api/auth/login",
      "POST /character-api/auth/logout",
      "GET /character-api/auth/session",
      "GET /character-api/auth/csrf",
      "POST /character-api/auth/password/request",
      "POST /character-api/auth/password/reset",
      "POST /character-api/auth/password/change",
      "POST /character-api/auth/email/change",
      "DELETE /character-api/auth/account",
      "GET /character-api/auth/oauth/google",
      "POST /character-api/auth/obr-room-capability",
      "GET /character-api/characters",
      "POST /character-api/characters",
      "GET /character-api/characters/:id",
      "PUT /character-api/characters/:id",
      "DELETE /character-api/characters/:id",
      "GET /character-api/obr-instance/:instanceId?roomId=:roomId",
      "PUT /character-api/obr-instance/:instanceId?roomId=:roomId",
      "DELETE /character-api/obr-instance/:instanceId?roomId=:roomId",
      "GET /character-api/obr-room-backups?roomId=:roomId",
      "GET /character-api/obr-room-backups/latest?roomId=:roomId",
      "POST /character-api/obr-room-backups?roomId=:roomId",
      "GET /character-api/admin/characters",
      "DELETE /character-api/admin/characters?confirm=1",
      "GET /character-api/npc-schema.json",
      "GET /character-api/npcs?scope=default|official|public|mine|all",
      "POST /character-api/npcs?visibility=private|public|official",
      "GET /character-api/npcs/:id",
      "PUT /character-api/npcs/:id",
      "DELETE /character-api/npcs/:id",
      "POST /character-api/npcs/:id/copy",
      "POST /character-api/npcs/:id/images/portrait|token",
      "DELETE /character-api/npcs/:id/images/portrait|token",
      "POST /character-api/npcs/:id/images/portrait|token/generate (admin)",
      "GET /character-api/npcs/:id/image-jobs (admin)",
      "GET|PUT /character-api/npc-image-style (admin)",
      "POST /character-api/npc-image-jobs/claim (image worker key)",
      "POST /character-api/npc-image-jobs/:id/result|fail (image worker key)",
      "POST /character-api/npcs/generate (admin)",
      "GET /character-api/npc-generate-jobs/:id (requester)",
      "POST /character-api/npc-generate-jobs/claim (image worker key)",
      "POST /character-api/npc-generate-jobs/:id/result|fail (image worker key)",
      "GET /character-api/npc-media/:file",
      "GET|POST /character-api/integration-tokens, DELETE /character-api/integration-tokens/:id (session)",
      "GET|POST /character-api/npc-lists, GET|PUT|DELETE /character-api/npc-lists/:id, PUT|DELETE /character-api/npc-lists/:id/npcs/:npcId (session)",
      "GET /character-api/integrations/me|npcs|lists (integration token)",
      "PUT|DELETE /character-api/integrations/transcribinator (integration token: the Transcribinator's read key for the account)",
      "GET|PUT /character-api/campaigns/:id/transcribinator (GM), GET /character-api/campaigns/:id/recaps (members)",
      "POST /character-api/codes/check|redeem",
      "GET|POST /character-api/purchases, GET /character-api/purchases/:id, POST /character-api/purchases/:id/refund, POST /character-api/stripe/webhook (Stripe, signed)",
      "GET /character-api/integrations/modules, GET|POST|DELETE /character-api/integrations/modules/:id/codes (integration token made for codes)",
      "POST /character-api/integrations/npcs/drafts|generate, GET /character-api/integrations/npcs/generate/:id (integration token)",
    ],
  ]);
}

require_once __DIR__ . "/npcs.php";
require_once __DIR__ . "/npc-lists.php";
require_once __DIR__ . "/community.php";
require_once __DIR__ . "/modules.php";
require_once __DIR__ . "/places.php";
require_once __DIR__ . "/follows.php";
require_once __DIR__ . "/module-files.php";
require_once __DIR__ . "/module-map-jobs.php";
require_once __DIR__ . "/homebrew.php";
require_once __DIR__ . "/content-ai.php";
require_once __DIR__ . "/moderation.php";
require_once __DIR__ . "/moderation-review.php";
require_once __DIR__ . "/report-email.php";
require_once __DIR__ . "/secrets.php";
require_once __DIR__ . "/integrations.php";
require_once __DIR__ . "/transcribinator.php";
require_once __DIR__ . "/session-link.php";
require_once __DIR__ . "/supporters.php";
require_once __DIR__ . "/products.php";
require_once __DIR__ . "/product-codes.php";
require_once __DIR__ . "/purchases.php";
require_once __DIR__ . "/campaigns.php";
require_once __DIR__ . "/account.php";

if ($tail[0] === "npc-media") {
  handle_npc_media($tail);
}

$pdo = open_db();
cleanup_expired_auth_rows($pdo);

if ($tail[0] === "module-files") {
  handle_module_file_download($pdo, $tail);
}

if ($tail[0] === "module-map-jobs") {
  handle_module_map_jobs_worker($pdo, $tail);
}

if ($tail[0] === "health") {
  respond(200, ["ok" => true]);
}

if ($tail[0] === "schema.json") {
  $schema = load_schema();
  if ($schema === []) {
    respond_error(500, "schema_unavailable");
  }
  respond(200, $schema);
}

if ($tail[0] === "npc-schema.json") {
  $schema = load_sdk_schema("npc-record.v1.json", "WS_NPC_SCHEMA_PATH");
  if ($schema === []) {
    respond_error(500, "schema_unavailable");
  }
  respond(200, $schema);
}

if ($tail[0] === "npcs") {
  handle_npcs($pdo, $tail, $hasValidApiKey);
}

if ($tail[0] === "npc-image-style" && count($tail) === 1) {
  handle_npc_image_style($pdo, $hasValidApiKey);
}

if ($tail[0] === "npc-image-jobs") {
  handle_npc_image_jobs($pdo, $tail);
}

if ($tail[0] === "npc-generate-jobs") {
  handle_npc_generate_jobs($pdo, $tail);
}

if ($tail[0] === "npc-lists") {
  handle_npc_lists($pdo, $tail);
}

if ($tail[0] === "account") {
  handle_account($pdo, $tail);
}
if ($tail[0] === "community") {
  handle_community($pdo, $tail);
}
if ($tail[0] === "purchases") {
  handle_purchases($pdo, $tail);
}
if ($tail === ["stripe", "webhook"]) {
  handle_stripe_webhook($pdo);
}
if ($tail[0] === "codes") {
  handle_codes($pdo, $tail);
}
if ($tail[0] === "campaigns") {
  handle_campaigns($pdo, $tail);
}
if ($tail[0] === "homebrew") {
  handle_homebrew($pdo, $tail, $hasValidApiKey);
}
if ($tail[0] === "reports") {
  handle_reports($pdo, $tail);
}
if ($tail[0] === "report-review-jobs") {
  handle_report_review_jobs($pdo, $tail);
}
if ($tail[0] === "inbound" && ($tail[1] ?? null) === "report-email" && count($tail) === 2) {
  report_email_receive($pdo);
}
if ($tail[0] === "integration-tokens") {
  handle_integration_tokens($pdo, $tail);
}

if ($tail[0] === "integrations") {
  handle_integrations($pdo, $tail);
}

if ($tail[0] === "auth") {
  handle_auth_routes($pdo, $tail);
}

if ($tail[0] === "admin") {
  handle_admin_routes($pdo, $tail, $hasValidApiKey);
}

if ($tail[0] === "characters") {
  handle_characters($pdo, $tail);
}

if ($tail[0] === "obr-instance") {
  handle_obr_instance_route($pdo, $tail, $hasValidApiKey);
}

if ($tail[0] === "obr-room-backups") {
  handle_obr_room_backups_route($pdo, $tail, $hasValidApiKey);
}

respond_error(404, "not_found");
