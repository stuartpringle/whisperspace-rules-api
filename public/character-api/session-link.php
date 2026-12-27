<?php

declare(strict_types=1);

// Signing in from places that can't use the session cookie (Owlbear Rodeo runs the extension in a
// third-party iframe; Safari, Firefox and Brave don't send it the cookie). A device-code flow:
//
//   POST /auth/link/start                       → { code, pollToken, expiresAt }      (anyone)
//        The extension shows the code and opens builder /connect?code=… in a new tab.
//   POST /auth/link/check    { code }           → { origin, app }  (signed in by cookie + CSRF)
//        Where the code was made (the page's origin; app "owlbear" for our extension, "foundry"
//        when a Foundry system says so, else "other"), shown before the person confirms.
//   POST /auth/link/approve  { code }           → { ok }       (signed in by cookie + CSRF)
//        The person, signed in at the builder, confirms the code they see in Owlbear.
//   POST /auth/link/poll     { pollToken }      → { status: "pending" } | { status: "approved", token, user }
//        The extension polls; once approved it gets a session of its own (a user_sessions row,
//        one claim only), which it sends as the X-WS-Session header from then on.
//
// A header session replaces the cookie for that request (a bad header never falls back to the
// cookie) and needs no CSRF token: browsers never attach the header on their own.

const SESSION_LINKS_TABLE = "session_links";
const SESSION_LINK_TTL = 600;
const SESSION_HEADER = "X-WS-Session";
// No 0/O, 1/I/L: read off one screen, typed or checked on another.
const SESSION_LINK_ALPHABET = "ABCDEFGHJKMNPQRSTUVWXYZ23456789";

function ensure_session_links_table(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(16)" : "TEXT";
  $hash = $mysql ? "CHAR(64)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $q = fn(string $t) => $mysql ? "`{$t}`" : $t;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(SESSION_LINKS_TABLE)} (
  id {$key} PRIMARY KEY,
  code {$short} NOT NULL,
  poll_hash {$hash} NOT NULL,
  created_at {$time} NOT NULL,
  expires_at {$time} NOT NULL,
  approved_user_id {$key} NULL,
  approved_at {$time} NULL,
  claimed_at {$time} NULL,
  origin TEXT NULL,
  app {$short} NULL
)
SQL
  );
  // Added 2026-12-22 (Foundry: links from any origin say where they came from).
  if (!column_exists($pdo, SESSION_LINKS_TABLE, "origin")) $pdo->exec("ALTER TABLE " . $q(SESSION_LINKS_TABLE) . " ADD COLUMN origin TEXT NULL");
  if (!column_exists($pdo, SESSION_LINKS_TABLE, "app")) $pdo->exec("ALTER TABLE " . $q(SESSION_LINKS_TABLE) . " ADD COLUMN app {$short} NULL");
  create_index_if_missing($pdo, SESSION_LINKS_TABLE, "idx_session_links_code", "code");
  create_index_if_missing($pdo, SESSION_LINKS_TABLE, "idx_session_links_poll", "poll_hash");
}

/**
 * Which app a link is for: our Owlbear extension by its listed origin; an unlisted origin may say
 * it's Foundry (shown with its address, so it only labels it); anything else is "other".
 */
function session_link_app(string $origin, string $claimed): string {
  if (in_array($origin, ["https://obr.whisperspace.com", "https://gm.whisperspace.com"], true)) return "owlbear";
  if (is_open_origin_request() && $claimed === "foundry") return "foundry";
  return "other";
}

/** The X-WS-Session header's token ("" when absent). */
function session_header_token(): string {
  $key = "HTTP_" . strtoupper(str_replace("-", "_", SESSION_HEADER));
  $value = $_SERVER[$key] ?? "";
  return is_string($value) ? trim($value) : "";
}

/**
 * Someone signed in here in the browser (the builder), not through a session link: what gives out more ways in, or changes
 * the account, takes that. A link's session that leaks from a Foundry server can't make itself others that outlive it.
 */
function require_browser_session(PDO $pdo): array {
  require_csrf();
  $user = require_auth($pdo);
  if (session_header_token() !== "") respond_error(403, "browser_session_required", ["message" => "Do this from the builder."]);
  return $user;
}

function session_link_code(): string {
  $out = "";
  for ($i = 0; $i < 8; $i++) $out .= SESSION_LINK_ALPHABET[random_int(0, strlen(SESSION_LINK_ALPHABET) - 1)];
  return $out;
}

/** "abcd-efgh", "ABCDEFGH" → "ABCDEFGH". */
function session_link_normalize(string $code): string {
  return strtoupper(preg_replace("/[^A-Za-z0-9]/", "", $code) ?? "");
}

/** What a session-link session is labelled with (its user_agent), by the app that asked for it. */
const SESSION_LINK_LABELS = ["owlbear" => "Owlbear Rodeo link", "foundry" => "Foundry VTT link"];

/** A session row for a user, returning its token (no cookies: the caller keeps it). */
function issue_header_session(PDO $pdo, string $userId, string $app = "other"): string {
  $label = SESSION_LINK_LABELS[$app] ?? "Session link";
  $token = create_token(32);
  $pdo->prepare("INSERT INTO user_sessions (id, user_id, token_hash, created_at, expires_at, ip, user_agent) VALUES (:id, :user_id, :token_hash, :created_at, :expires_at, :ip, :user_agent)")
    ->execute([
      ":id" => uuid4(),
      ":user_id" => $userId,
      ":token_hash" => hash_token($token),
      ":created_at" => gmdate("c"),
      ":expires_at" => gmdate("c", time() + SESSION_TTL),
      ":ip" => client_ip(),
      ":user_agent" => $label . ": " . mb_substr((string)($_SERVER["HTTP_USER_AGENT"] ?? ""), 0, 200),
    ]);
  return $token;
}

function handle_session_link(PDO $pdo, array $tail): void {
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");
  $action = $tail[2] ?? "";
  $now = gmdate("c");

  if ($action === "start") {
    rate_limit(20, 3600, "session-link-start");
    $pdo->prepare("DELETE FROM " . SESSION_LINKS_TABLE . " WHERE expires_at < :cutoff")->execute([":cutoff" => gmdate("c", time() - 86400)]);
    $code = session_link_code();
    $pollToken = create_token(32);
    $expiresAt = gmdate("c", time() + SESSION_LINK_TTL);
    $origin = trim((string)($_SERVER["HTTP_ORIGIN"] ?? ""));
    $app = session_link_app($origin, (string)(parse_body()["app"] ?? ""));
    $pdo->prepare("INSERT INTO " . SESSION_LINKS_TABLE . " (id, code, poll_hash, created_at, expires_at, origin, app) VALUES (:id, :code, :poll, :now, :expires, :origin, :app)")
      ->execute([":id" => uuid4(), ":code" => $code, ":poll" => hash_token($pollToken), ":now" => $now, ":expires" => $expiresAt, ":origin" => $origin === "" ? null : substr($origin, 0, 300), ":app" => $app]);
    respond(201, ["code" => substr($code, 0, 4) . "-" . substr($code, 4), "pollToken" => $pollToken, "expiresAt" => $expiresAt]);
  }

  if ($action === "check") {
    require_browser_session($pdo);
    rate_limit(60, 3600, "session-link-check");
    $code = session_link_normalize((string)(parse_body()["code"] ?? ""));
    $stmt = $pdo->prepare("SELECT origin, app FROM " . SESSION_LINKS_TABLE . " WHERE code = :code AND expires_at > :now AND approved_user_id IS NULL ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([":code" => $code, ":now" => $now]);
    $link = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$link) respond_error(404, "link_not_found", ["message" => "That code has expired or was already used. Press Sign in again for a new one."]);
    respond(200, ["origin" => $link["origin"] ?? null, "app" => $link["app"] ?? "other"]);
  }

  if ($action === "approve") {
    $user = require_browser_session($pdo);
    rate_limit(30, 3600, "session-link-approve");
    $code = session_link_normalize((string)(parse_body()["code"] ?? ""));
    $stmt = $pdo->prepare("SELECT * FROM " . SESSION_LINKS_TABLE . " WHERE code = :code AND expires_at > :now AND approved_user_id IS NULL ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([":code" => $code, ":now" => $now]);
    $link = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$link) respond_error(404, "link_not_found", ["message" => "That code has expired or was already used. Press Sign in again for a new one."]);
    $pdo->prepare("UPDATE " . SESSION_LINKS_TABLE . " SET approved_user_id = :uid, approved_at = :now WHERE id = :id AND approved_user_id IS NULL")
      ->execute([":uid" => $user["id"], ":now" => $now, ":id" => $link["id"]]);
    respond(200, ["ok" => true]);
  }

  if ($action === "poll") {
    rate_limit(240, 3600, "session-link-poll");
    $pollToken = (string)(parse_body()["pollToken"] ?? "");
    if ($pollToken === "") respond_error(400, "invalid_poll_token");
    $stmt = $pdo->prepare("SELECT * FROM " . SESSION_LINKS_TABLE . " WHERE poll_hash = :hash");
    $stmt->execute([":hash" => hash_token($pollToken)]);
    $link = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$link || $link["claimed_at"] !== null) respond_error(404, "link_not_found");
    if (strtotime((string)$link["expires_at"]) < time()) respond_error(410, "link_expired"); // approved or not
    if ($link["approved_user_id"] === null) respond(200, ["status" => "pending"]);
    // One claim: whoever marks it claimed first gets the session.
    $claim = $pdo->prepare("UPDATE " . SESSION_LINKS_TABLE . " SET claimed_at = :now WHERE id = :id AND claimed_at IS NULL");
    $claim->execute([":now" => $now, ":id" => $link["id"]]);
    if ($claim->rowCount() !== 1) respond_error(404, "link_not_found");
    $token = issue_header_session($pdo, (string)$link["approved_user_id"], (string)($link["app"] ?? "other"));
    $u = $pdo->prepare("SELECT id, email, is_admin, display_name FROM users WHERE id = :id");
    $u->execute([":id" => $link["approved_user_id"]]);
    $row = $u->fetch(PDO::FETCH_ASSOC) ?: [];
    respond(200, [
      "status" => "approved",
      "token" => $token,
      "user" => ["id" => $row["id"] ?? $link["approved_user_id"], "email" => $row["email"] ?? "", "isAdmin" => (bool)($row["is_admin"] ?? false), "displayName" => $row["display_name"] ?? null],
    ]);
  }

  respond_error(404, "not_found");
}
