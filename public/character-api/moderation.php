<?php

declare(strict_types=1);

// Moderation of what players share (community NPCs, homebrew, public NPC lists). Sharing is
// immediate; anyone signed in can report a shared entry, and admins work through the reports:
//   hide     — back to private with hidden_at set; the owner keeps it but can't share it again
//              until an admin restores it (content_require_shareable)
//   restore  — public again
//   promote  — official (NPCs and homebrew; lists can't be official)
//   dismiss  — the reports were unfounded; nothing changes
// Each action closes every open report on that entry. Admins can act on an entry with no reports.
// Reporters are never shown to the entry's owner.
//
//   POST /reports                     { type: npc|homebrew|list, id, reason, note? }
//   GET  /admin/reports?status=open|closed&limit=&offset=   (admin) reports grouped by entry
//   POST /admin/reports/resolve       (admin) { type, id, action: hide|restore|promote|dismiss, note? }

const CONTENT_REPORTS_TABLE = "content_reports";
const REPORT_REASONS = ["offensive", "spam", "broken", "stolen", "ai", "other"];
const REPORT_NOTE_MAX = 500;
const REPORT_ACTIONS = ["hide" => "hidden", "restore" => "restored", "promote" => "promoted", "dismiss" => "dismissed"];

/** What can be reported: type => table, and whether it can become official. */
function moderation_targets(): array {
  return [
    "npc" => ["table" => "npcs", "promote" => true],
    "homebrew" => ["table" => HOMEBREW_TABLE, "promote" => true],
    "list" => ["table" => NPC_LISTS_TABLE, "promote" => false],
  ];
}

function ensure_moderation_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(16)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $note = $mysql ? "VARCHAR(" . REPORT_NOTE_MAX . ")" : "TEXT";
  foreach (moderation_targets() as $target) {
    if (!column_exists($pdo, $target["table"], "hidden_at")) {
      $pdo->exec("ALTER TABLE {$target["table"]} ADD COLUMN hidden_at {$time} NULL");
    }
  }
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS content_reports (
  id {$key} PRIMARY KEY,
  target_type {$short} NOT NULL,
  target_id {$key} NOT NULL,
  reporter_user_id {$key} NOT NULL,
  reason {$short} NOT NULL,
  note {$note} NULL,
  created_at {$time} NOT NULL,
  resolved_at {$time} NULL,
  resolution {$short} NULL,
  resolved_by_user_id {$key} NULL
)
SQL
  );
  create_index_if_missing($pdo, CONTENT_REPORTS_TABLE, "idx_content_reports_target", "target_type, target_id");
  create_index_if_missing($pdo, CONTENT_REPORTS_TABLE, "idx_content_reports_open", "resolved_at");
}

/** [type, target config] from a body's type, or a 400. */
function moderation_target_type($type): array {
  $targets = moderation_targets();
  if (!is_string($type) || !isset($targets[$type])) respond_error(400, "invalid_type", ["allowed" => array_keys($targets)]);
  return [$type, $targets[$type]];
}

function moderation_fetch_target(PDO $pdo, array $target, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM {$target["table"]} WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

// ---- reporting -------------------------------------------------------------------------

function moderation_report(PDO $pdo): void {
  $user = require_auth($pdo);
  require_csrf();
  $body = parse_body();
  [$type, $target] = moderation_target_type($body["type"] ?? null);
  $row = moderation_fetch_target($pdo, $target, (string)($body["id"] ?? ""));
  // Only shared entries can be reported; anything else looks missing.
  if (!$row || ($row["visibility"] ?? "") !== "public") respond_error(404, "not_found");
  if (($row["owner_user_id"] ?? null) === $user["id"]) respond_error(400, "own_content", ["message" => "That's yours."]);
  $reason = $body["reason"] ?? null;
  if (!is_string($reason) || !in_array($reason, REPORT_REASONS, true)) respond_error(400, "invalid_reason", ["allowed" => REPORT_REASONS]);
  $note = $body["note"] ?? null;
  if ($note !== null && !is_string($note)) respond_error(400, "invalid_note");
  $note = $note === null ? null : mb_substr(trim($note), 0, REPORT_NOTE_MAX);
  if ($note === "") $note = null;
  rate_limit(30, 86400, "content-report");

  // One open report per person and entry: reporting again updates it.
  $open = $pdo->prepare("SELECT id FROM content_reports WHERE target_type = :type AND target_id = :id AND reporter_user_id = :uid AND resolved_at IS NULL");
  $open->execute([":type" => $type, ":id" => $row["id"], ":uid" => $user["id"]]);
  $existing = $open->fetchColumn();
  if ($existing !== false) {
    $pdo->prepare("UPDATE content_reports SET reason = :reason, note = :note WHERE id = :id")
      ->execute([":reason" => $reason, ":note" => $note, ":id" => $existing]);
    respond(200, ["ok" => true]);
  }
  $pdo->prepare(<<<'SQL'
INSERT INTO content_reports (id, target_type, target_id, reporter_user_id, reason, note, created_at)
VALUES (:id, :type, :target, :uid, :reason, :note, :now)
SQL
  )->execute([":id" => uuid4(), ":type" => $type, ":target" => $row["id"], ":uid" => $user["id"], ":reason" => $reason, ":note" => $note, ":now" => gmdate("c")]);
  respond(201, ["ok" => true]);
}

// ---- the admin queue -------------------------------------------------------------------

/** An entry as the queue shows it (null when it has been deleted). */
function moderation_target_summary(string $type, ?array $row, array $authors): ?array {
  if (!$row) return null;
  $summary = [
    "name" => $row["name"],
    "visibility" => $row["visibility"],
    "hidden" => !empty($row["hidden_at"]),
    "hiddenAt" => $row["hidden_at"] ?? null,
    "author" => $authors[$row["owner_user_id"] ?? ""] ?? null,
    "updatedAt" => $row["updated_at"] ?? null,
  ];
  if ($type === "homebrew") $summary["kind"] = $row["kind"];
  if ($type === "npc") $summary += ["tier" => (int)$row["tier"], "npcType" => $row["type"]];
  if ($type === "list") $summary["description"] = $row["description"] ?? null;
  return $summary;
}

function moderation_queue(PDO $pdo): array {
  $status = $_GET["status"] ?? "open";
  if (!in_array($status, ["open", "closed"], true)) respond_error(400, "invalid_status", ["allowed" => ["open", "closed"]]);
  $where = $status === "open" ? "resolved_at IS NULL" : "resolved_at IS NOT NULL";
  $limit = max(1, min(100, (int)($_GET["limit"] ?? 50)));
  $offset = max(0, (int)($_GET["offset"] ?? 0));
  // The entries with the newest activity first, then all their reports.
  $order = $status === "open" ? "MAX(created_at)" : "MAX(resolved_at)";
  $stmt = $pdo->query("SELECT target_type, target_id FROM content_reports WHERE {$where} GROUP BY target_type, target_id ORDER BY {$order} DESC LIMIT {$limit} OFFSET {$offset}");
  $keys = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

  $targets = moderation_targets();
  $entries = [];
  $owners = [];
  foreach ($keys as $key) {
    $row = moderation_fetch_target($pdo, $targets[$key["target_type"]] ?? $targets["npc"], $key["target_id"]);
    $reports = $pdo->prepare("SELECT * FROM content_reports WHERE target_type = :type AND target_id = :id AND {$where} ORDER BY created_at DESC");
    $reports->execute([":type" => $key["target_type"], ":id" => $key["target_id"]]);
    $reportRows = $reports->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $entries[] = ["key" => $key, "row" => $row, "reports" => $reportRows];
    if ($row) $owners[] = $row["owner_user_id"] ?? null;
    foreach ($reportRows as $r) $owners[] = $r["reporter_user_id"];
  }
  $names = user_display_names($pdo, $owners);

  return array_map(fn(array $e) => [
    "type" => $e["key"]["target_type"],
    "id" => $e["key"]["target_id"],
    "target" => moderation_target_summary($e["key"]["target_type"], $e["row"], $names),
    "reports" => array_map(fn(array $r) => [
      "id" => $r["id"],
      "reason" => $r["reason"],
      "note" => $r["note"],
      "reporter" => $names[$r["reporter_user_id"]] ?? null,
      "createdAt" => $r["created_at"],
      "resolvedAt" => $r["resolved_at"],
      "resolution" => $r["resolution"],
    ], $e["reports"]),
  ], $entries);
}

function moderation_resolve(PDO $pdo, array $admin, bool $hasValidApiKey): void {
  require_csrf_unless_api_key($hasValidApiKey);
  $body = parse_body();
  [$type, $target] = moderation_target_type($body["type"] ?? null);
  $id = (string)($body["id"] ?? "");
  $action = $body["action"] ?? null;
  if (!is_string($action) || !isset(REPORT_ACTIONS[$action])) respond_error(400, "invalid_action", ["allowed" => array_keys(REPORT_ACTIONS)]);
  $row = moderation_fetch_target($pdo, $target, $id);
  if (!$row && $action !== "dismiss") respond_error(404, "not_found");
  $now = gmdate("c");
  $table = $target["table"];

  if ($action === "hide") {
    if (($row["visibility"] ?? "") === "official") respond_error(400, "official", ["message" => "Official entries aren't hidden; make it private by editing it."]);
    $pdo->prepare("UPDATE {$table} SET visibility = 'private', hidden_at = :now WHERE id = :id")->execute([":now" => $now, ":id" => $id]);
  } elseif ($action === "restore") {
    if (empty($row["hidden_at"])) respond_error(400, "not_hidden");
    $pdo->prepare("UPDATE {$table} SET visibility = 'public', hidden_at = NULL WHERE id = :id")->execute([":id" => $id]);
  } elseif ($action === "promote") {
    if (!$target["promote"]) respond_error(400, "not_promotable", ["message" => "Lists can't be official."]);
    $pdo->prepare("UPDATE {$table} SET visibility = 'official', hidden_at = NULL WHERE id = :id")->execute([":id" => $id]);
  }

  $pdo->prepare("UPDATE content_reports SET resolved_at = :now, resolution = :resolution, resolved_by_user_id = :admin WHERE target_type = :type AND target_id = :id AND resolved_at IS NULL")
    ->execute([":now" => $now, ":resolution" => REPORT_ACTIONS[$action], ":admin" => $admin["id"] ?? null, ":type" => $type, ":id" => $id]);
  $after = moderation_fetch_target($pdo, $target, $id);
  respond(200, ["type" => $type, "id" => $id, "target" => moderation_target_summary($type, $after, $after ? user_display_names($pdo, [$after["owner_user_id"] ?? null]) : [])]);
}

function handle_reports(PDO $pdo, array $tail): void {
  if (count($tail) !== 1) respond_error(404, "not_found");
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");
  moderation_report($pdo);
}

/** /admin/reports... (index.php's admin routes hand these over). */
function handle_admin_reports(PDO $pdo, array $tail, bool $hasValidApiKey): void {
  $admin = require_admin($pdo, $hasValidApiKey);
  $method = $_SERVER["REQUEST_METHOD"];
  if (count($tail) === 2) {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    $open = $pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM content_reports WHERE resolved_at IS NULL GROUP BY target_type, target_id) open_entries");
    respond(200, ["items" => moderation_queue($pdo), "openCount" => (int)$open->fetchColumn()]);
  }
  if (count($tail) === 3 && $tail[2] === "resolve") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    moderation_resolve($pdo, $admin, $hasValidApiKey);
  }
  respond_error(404, "not_found");
}
