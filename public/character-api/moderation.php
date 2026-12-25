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
//   POST /admin/reports/review        (admin) { type: npc|homebrew|list|email, id }: ask the AI again
//   POST /admin/reports/email-resolve (admin) { id, action: handled|dismissed } (report-email.php)
//
// Each new or updated report queues the AI first look (moderation-review.php); the queue shows the
// newest review of each entry and puts high and critical ones first.
//
// Accounts (community guidelines: serious cases are suspended for up to a year, or closed):
//   GET  /admin/users/suspended       (admin) accounts suspended now
//   POST /admin/users/suspend         (admin) { userId, days: 1-365 | null (closed, no end date), reason?, hideShared? }
//   POST /admin/users/unsuspend       (admin) { userId }
// A suspended account can still sign in, play and export, and can't share anything
// (require_can_share); hideShared also hides everything it shares now.

const CONTENT_REPORTS_TABLE = "content_reports";
// The builder's report reasons ("attack" is "Attacks or harassment"). Retired ids are filed and
// stored as "other" (moderation_retire_old_reasons): the first one broke Stuart's wording rule
// (codex-shared/wording-check.sh); the other three were offered briefly on 20 Dec 2026.
const REPORT_REASONS = ["attack", "spam", "broken", "stolen", "ai", "other"];
const REPORT_RETIRED_REASONS = ["offensive", "private_info", "sexual", "illegal"]; // wording-check: allow (retired ids)
const REPORT_NOTE_MAX = 500;
const REPORT_ACTIONS = ["hide" => "hidden", "restore" => "restored", "promote" => "promoted", "dismiss" => "dismissed"];
const SUSPENSION_MAX_DAYS = 365;
const SUSPENSION_REASON_MAX = 500;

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
  foreach (["suspended_at" => $time, "suspended_until" => $time, "suspended_reason" => $note] as $column => $type) {
    if (!column_exists($pdo, "users", $column)) $pdo->exec("ALTER TABLE users ADD COLUMN {$column} {$type} NULL");
  }
  foreach (moderation_targets() as $target) {
    if (!column_exists($pdo, $target["table"], "hidden_at")) {
      $pdo->exec("ALTER TABLE {$target["table"]} ADD COLUMN hidden_at {$time} NULL");
    }
    // How it was shared when it was hidden (null: public), to restore it the same way.
    if (!column_exists($pdo, $target["table"], "hidden_from")) {
      $pdo->exec("ALTER TABLE {$target["table"]} ADD COLUMN hidden_from {$short} NULL");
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
  if (!$row || !content_is_shared($row["visibility"] ?? "")) respond_error(404, "not_found");
  if (($row["owner_user_id"] ?? null) === $user["id"]) respond_error(400, "own_content", ["message" => "That's yours."]);
  $reason = $body["reason"] ?? null;
  if (is_string($reason) && in_array($reason, REPORT_RETIRED_REASONS, true)) $reason = "other"; // builder pages loaded before the change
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
    report_review_enqueue($pdo, $type, $row["id"]);
    respond(200, ["ok" => true]);
  }
  $pdo->prepare(<<<'SQL'
INSERT INTO content_reports (id, target_type, target_id, reporter_user_id, reason, note, created_at)
VALUES (:id, :type, :target, :uid, :reason, :note, :now)
SQL
  )->execute([":id" => uuid4(), ":type" => $type, ":target" => $row["id"], ":uid" => $user["id"], ":reason" => $reason, ":note" => $note, ":now" => gmdate("c")]);
  report_review_enqueue($pdo, $type, $row["id"]);
  // A thank-you to a confirmed address (an unconfirmed one may not be theirs; the page thanks them anyway).
  if (!empty($user["email_verified"]) && !empty($user["email"])) report_ack_send((string)$user["email"], (string)($row["name"] ?? ""));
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
    "authorId" => $row["owner_user_id"] ?? null,
    "updatedAt" => $row["updated_at"] ?? null,
  ];
  if ($type === "homebrew") $summary["kind"] = $row["kind"];
  if ($type === "npc") $summary += ["tier" => (int)$row["tier"], "npcType" => $row["type"]];
  if ($type === "list") $summary += ["description" => $row["description"] ?? null, "isModule" => !empty($row["module"]) && empty($row["place_kind"]), "isPlace" => !empty($row["place_kind"])];
  return $summary;
}

/** Reports filed under a retired reason become "other" (their notes keep the details). */
function moderation_retire_old_reasons(PDO $pdo): void {
  $marks = implode(", ", array_fill(0, count(REPORT_RETIRED_REASONS), "?"));
  $pdo->prepare("UPDATE content_reports SET reason = 'other' WHERE reason IN ({$marks})")->execute(REPORT_RETIRED_REASONS);
}

function moderation_queue(PDO $pdo): array {
  moderation_retire_old_reasons($pdo);
  $status = $_GET["status"] ?? "open";
  if (!in_array($status, ["open", "closed"], true)) respond_error(400, "invalid_status", ["allowed" => ["open", "closed"]]);
  $where = $status === "open" ? "resolved_at IS NULL" : "resolved_at IS NOT NULL";
  $limit = max(1, min(100, (int)($_GET["limit"] ?? 50)));
  $offset = max(0, (int)($_GET["offset"] ?? 0));
  // The entries with the newest activity first (reports and the emails filed on them), then all
  // their reports.
  $at = $status === "open" ? "created_at" : "resolved_at";
  $stmt = $pdo->query(<<<SQL
SELECT target_type, target_id FROM (
  SELECT target_type, target_id, {$at} AS at FROM content_reports WHERE {$where}
  UNION ALL
  SELECT target_type, target_id, {$at} AS at FROM report_emails WHERE {$where} AND target_id IS NOT NULL
) activity GROUP BY target_type, target_id ORDER BY MAX(at) DESC LIMIT {$limit} OFFSET {$offset}
SQL);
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
  $reviews = report_reviews_for($pdo, array_map(fn(array $e) => [$e["key"]["target_type"], $e["key"]["target_id"]], $entries));

  $items = array_map(fn(array $e) => [
    "type" => $e["key"]["target_type"],
    "id" => $e["key"]["target_id"],
    "target" => moderation_target_summary($e["key"]["target_type"], $e["row"], $names),
    "review" => $reviews[$e["key"]["target_type"] . ":" . $e["key"]["target_id"]] ?? null,
    "reports" => array_map(fn(array $r) => [
      "id" => $r["id"],
      "reason" => $r["reason"],
      "note" => $r["note"],
      "reporter" => $names[$r["reporter_user_id"]] ?? null,
      "createdAt" => $r["created_at"],
      "resolvedAt" => $r["resolved_at"],
      "resolution" => $r["resolution"],
    ], $e["reports"]),
    "emails" => array_map("report_email_public", report_emails_for_entry($pdo, $e["key"]["target_type"], $e["key"]["target_id"], $status)),
  ], $entries);
  // Open entries: critical and high first (within this page), then the newest activity.
  if ($status === "open") {
    $order = array_flip(array_keys($items));
    uksort($items, fn($a, $b) => [report_review_rank($items[$a]["review"]), $order[$a]] <=> [report_review_rank($items[$b]["review"]), $order[$b]]);
  }
  return array_values($items);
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
    $pdo->prepare("UPDATE {$table} SET hidden_from = CASE WHEN visibility = 'private' AND hidden_at IS NOT NULL THEN hidden_from ELSE visibility END, visibility = 'private', hidden_at = :now WHERE id = :id")->execute([":now" => $now, ":id" => $id]);
  } elseif ($action === "restore") {
    if (empty($row["hidden_at"])) respond_error(400, "not_hidden");
    $pdo->prepare("UPDATE {$table} SET visibility = COALESCE(hidden_from, 'public'), hidden_at = NULL, hidden_from = NULL WHERE id = :id")->execute([":id" => $id]);
  } elseif ($action === "promote") {
    if (!$target["promote"]) respond_error(400, "not_promotable", ["message" => "Lists can't be official."]);
    content_require_ai_free_for_official($pdo, $type, $row);
    $pdo->prepare("UPDATE {$table} SET visibility = 'official', hidden_at = NULL, hidden_from = NULL WHERE id = :id")->execute([":id" => $id]);
  }

  if ($table === NPC_LISTS_TABLE && in_array($action, ["hide", "restore"], true)) place_name_refresh($pdo, $id);

  $pdo->prepare("UPDATE content_reports SET resolved_at = :now, resolution = :resolution, resolved_by_user_id = :admin WHERE target_type = :type AND target_id = :id AND resolved_at IS NULL")
    ->execute([":now" => $now, ":resolution" => REPORT_ACTIONS[$action], ":admin" => $admin["id"] ?? null, ":type" => $type, ":id" => $id]);
  report_emails_resolve_for_entry($pdo, $type, $id, $action === "dismiss" ? "dismissed" : "handled", $admin["id"] ?? null);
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
    $open = $pdo->query(<<<'SQL'
SELECT COUNT(*) FROM (
  SELECT target_type, target_id FROM content_reports WHERE resolved_at IS NULL
  UNION
  SELECT target_type, target_id FROM report_emails WHERE resolved_at IS NULL AND target_id IS NOT NULL
) open_entries
SQL);
    $openCount = (int)$open->fetchColumn();
    $status = ($_GET["status"] ?? "open") === "closed" ? "closed" : "open";
    $emailsOpen = (int)$pdo->query("SELECT COUNT(*) FROM report_emails WHERE resolved_at IS NULL AND target_id IS NULL")->fetchColumn();
    respond(200, ["items" => moderation_queue($pdo), "openCount" => $openCount, "emails" => report_email_queue($pdo, $status, 50), "emailOpenCount" => $emailsOpen]);
  }
  if (count($tail) === 3 && in_array($tail[2], ["resolve", "review", "email-resolve"], true)) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    if ($tail[2] === "resolve") moderation_resolve($pdo, $admin, $hasValidApiKey);
    require_csrf_unless_api_key($hasValidApiKey);
    if ($tail[2] === "email-resolve") report_email_resolve($pdo, $admin);
    moderation_review_again($pdo, $admin);
  }
  respond_error(404, "not_found");
}

/** POST /admin/reports/review: queue a fresh AI look at an entry or an emailed report. */
function moderation_review_again(PDO $pdo, array $admin): void {
  $body = parse_body();
  $type = $body["type"] ?? null;
  $id = (string)($body["id"] ?? "");
  if ($type === "email") {
    if (!report_email_fetch($pdo, $id)) respond_error(404, "not_found");
  } else {
    [$type, $target] = moderation_target_type($type);
    if (!moderation_fetch_target($pdo, $target, $id)) respond_error(404, "not_found");
  }
  report_review_enqueue($pdo, $type, $id, $admin["id"] ?? null);
  $review = report_reviews_for($pdo, [[$type, $id]])["{$type}:{$id}"] ?? null;
  respond(200, ["review" => $review]);
}

// ---- suspended accounts ----------------------------------------------------------------

/** The account's suspension now ({ since, until: null when closed with no end date, reason }), or null. */
function user_suspension(?array $user): ?array {
  if (!$user || empty($user["suspended_at"])) return null;
  $until = $user["suspended_until"] ?? null;
  if ($until && strtotime((string)$until) <= time()) return null;
  return ["since" => $user["suspended_at"], "until" => $until ?: null, "reason" => $user["suspended_reason"] ?? null];
}

function suspension_message(array $suspension): string {
  $message = $suspension["until"]
    ? "Your account is suspended until " . gmdate("j F Y", (int)strtotime($suspension["until"])) . ", so you can't share for now."
    : "Your account can no longer share on Whisperspace.";
  if (!empty($suspension["reason"])) $message .= " Reason: " . $suspension["reason"];
  return $message . " If you think we got it wrong, see whisperspace.com/community-guidelines.";
}

function admin_fetch_user(PDO $pdo, string $id): array {
  $stmt = $pdo->prepare("SELECT id, display_name, is_admin, suspended_at, suspended_until, suspended_reason FROM users WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) respond_error(404, "user_not_found");
  return $row;
}

function admin_user_public(array $row): array {
  return ["id" => $row["id"], "displayName" => $row["display_name"] ?? null, "suspension" => user_suspension($row)];
}

function handle_admin_users(PDO $pdo, array $tail, bool $hasValidApiKey): void {
  require_admin($pdo, $hasValidApiKey);
  $method = $_SERVER["REQUEST_METHOD"];
  $action = $tail[2] ?? null;
  if (count($tail) !== 3) respond_error(404, "not_found");

  if ($action === "suspended") {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    $rows = $pdo->query("SELECT id, display_name, suspended_at, suspended_until, suspended_reason FROM users WHERE suspended_at IS NOT NULL ORDER BY suspended_at DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $active = array_values(array_filter($rows, fn(array $r) => user_suspension($r) !== null));
    respond(200, ["users" => array_map("admin_user_public", $active)]);
  }
  if ($method !== "POST") respond_error(405, "method_not_allowed");
  require_csrf_unless_api_key($hasValidApiKey);
  $body = parse_body();
  $user = admin_fetch_user($pdo, (string)($body["userId"] ?? ""));

  if ($action === "suspend") {
    if (!empty($user["is_admin"])) respond_error(400, "admin_account", ["message" => "Admins can't be suspended."]);
    $days = $body["days"] ?? null;
    if ($days !== null && (!is_int($days) || $days < 1 || $days > SUSPENSION_MAX_DAYS)) {
      respond_error(400, "invalid_days", ["message" => "Suspend for 1 to " . SUSPENSION_MAX_DAYS . " days, or null to close the account to sharing."]);
    }
    $reason = is_string($body["reason"] ?? null) ? mb_substr(trim($body["reason"]), 0, SUSPENSION_REASON_MAX) : "";
    $now = time();
    $pdo->prepare("UPDATE users SET suspended_at = :since, suspended_until = :until, suspended_reason = :reason WHERE id = :id")->execute([
      ":since" => gmdate("c", $now),
      ":until" => $days === null ? null : gmdate("c", $now + $days * 86400),
      ":reason" => $reason !== "" ? $reason : null,
      ":id" => $user["id"],
    ]);
    $hidden = 0;
    if (!empty($body["hideShared"])) {
      $places = $pdo->prepare("SELECT id FROM " . NPC_LISTS_TABLE . " WHERE owner_user_id = :uid AND visibility = 'public' AND place_kind IS NOT NULL");
      $places->execute([":uid" => $user["id"]]);
      $places = $places->fetchAll(PDO::FETCH_COLUMN) ?: [];
      foreach (moderation_targets() as $target) {
        $stmt = $pdo->prepare("UPDATE {$target["table"]} SET hidden_from = visibility, visibility = 'private', hidden_at = :now WHERE owner_user_id = :uid AND visibility IN ('public', 'module')");
        $stmt->execute([":now" => gmdate("c", $now), ":uid" => $user["id"]]);
        $hidden += $stmt->rowCount();
      }
      foreach ($places as $placeId) place_name_refresh($pdo, $placeId);
    }
    respond(200, ["user" => admin_user_public(admin_fetch_user($pdo, $user["id"])), "hidden" => $hidden]);
  }
  if ($action === "unsuspend") {
    $pdo->prepare("UPDATE users SET suspended_at = NULL, suspended_until = NULL, suspended_reason = NULL WHERE id = :id")->execute([":id" => $user["id"]]);
    respond(200, ["user" => admin_user_public(admin_fetch_user($pdo, $user["id"]))]);
  }
  respond_error(404, "not_found");
}
