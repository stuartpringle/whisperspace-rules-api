<?php

declare(strict_types=1);

// The AI first look at reports (moderation.php) and emailed reports (report-email.php).
//
// Like the other AI jobs, the API never runs the model: each new report, or an admin's "ask
// again", queues a review of its subject (a shared entry, or an emailed report); the host worker
// (scripts/moderation-worker.mjs, on the Claude API) claims it, reads the subject and the open
// reports against the community guidelines and AI policy, and posts back a priority, a summary,
// an assessment and a suggestion. A person still decides: the review never hides, restores or
// dismisses anything. High and critical reviews email MODERATION_ALERT_EMAIL.
//
// What the worker is given: the entry's own content (never its owner's account details) and the
// reports' reasons and notes (never who sent them); for an email, its subject and text (never
// the sender's address).
//
//   POST /report-review-jobs/claim        worker: the oldest due review { id, subject, reports }, or null
//   POST /report-review-jobs/:id/result   worker: { result }
//   POST /report-review-jobs/:id/fail     worker: { error, deferSeconds? }

require_once __DIR__ . "/ai-jobs.php";

const REPORT_REVIEW_JOBS_TABLE = "report_review_jobs";
const REPORT_REVIEW_PRIORITIES = ["low", "normal", "high", "critical"];
const REPORT_REVIEW_SUGGESTIONS = ["hide", "dismiss", "look_closer"];
const REPORT_REVIEW_ALERT_PRIORITIES = ["high", "critical"];
// The entry content sent for review, in characters of JSON (about 50k tokens); longer is cut, and the review says so.
const REPORT_REVIEW_CONTENT_MAX = 200000;

function ensure_report_review_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $text = $mysql ? "MEDIUMTEXT" : "TEXT";
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(16)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $int = $mysql ? "INT" : "INTEGER";
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS report_review_jobs (
  id {$key} PRIMARY KEY,
  subject_type {$short} NOT NULL,
  subject_id {$key} NOT NULL,
  status {$short} NOT NULL,
  attempts {$int} NOT NULL DEFAULT 0,
  error TEXT NULL,
  result {$text} NULL,
  requested_by {$key} NULL,
  alerted_at {$time} NULL,
  not_before {$time} NOT NULL,
  claimed_at {$time} NULL,
  finished_at {$time} NULL,
  created_at {$time} NOT NULL,
  updated_at {$time} NOT NULL
)
SQL
  );
  create_index_if_missing($pdo, REPORT_REVIEW_JOBS_TABLE, "idx_report_review_jobs_subject", "subject_type, subject_id");
  create_index_if_missing($pdo, REPORT_REVIEW_JOBS_TABLE, "idx_report_review_jobs_status", "status");
}

/** Queues a review of a subject unless one is already waiting or running. $type: npc|homebrew|list|email. */
function report_review_enqueue(PDO $pdo, string $type, string $id, ?string $requestedBy = null): void {
  $pending = $pdo->prepare("SELECT COUNT(*) FROM report_review_jobs WHERE subject_type = :type AND subject_id = :id AND status IN ('queued', 'running')");
  $pending->execute([":type" => $type, ":id" => $id]);
  if ((int)$pending->fetchColumn() > 0) return;
  ai_job_insert($pdo, REPORT_REVIEW_JOBS_TABLE, ai_job_new([
    "subject_type" => $type,
    "subject_id" => $id,
    "result" => null,
    "requested_by" => $requestedBy,
    "alerted_at" => null,
  ]));
}

/** The newest review of each subject in $keys ([type, id] pairs), as "type:id" => public review. */
function report_reviews_for(PDO $pdo, array $keys): array {
  $out = [];
  $stmt = $pdo->prepare("SELECT * FROM report_review_jobs WHERE subject_type = :type AND subject_id = :id ORDER BY created_at DESC, CASE status WHEN 'running' THEN 0 WHEN 'queued' THEN 1 ELSE 2 END LIMIT 1");
  foreach ($keys as [$type, $id]) {
    $stmt->execute([":type" => $type, ":id" => $id]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($job) $out["{$type}:{$id}"] = report_review_public($job);
  }
  return $out;
}

function report_review_public(array $job): array {
  return [
    "status" => $job["status"],
    "error" => $job["status"] === "failed" ? $job["error"] : null,
    "result" => $job["result"] ? json_decode((string)$job["result"], true) : null,
    "createdAt" => $job["created_at"],
    "finishedAt" => $job["finished_at"],
  ];
}

/** Sort weight of a review's priority: critical first; no review yet sorts with normal. */
function report_review_rank(?array $review): int {
  $priority = $review["result"]["priority"] ?? "normal";
  $rank = array_search($priority, array_reverse(REPORT_REVIEW_PRIORITIES), true);
  return $rank === false ? 2 : (int)$rank;
}

// ---- what the worker reads -----------------------------------------------------------

/** A shared entry's own content: its row without account details, timestamps or ids, JSON columns decoded. */
/** A database row as the AI reads it: no ids, owners or timestamps; JSON columns decoded. */
function report_review_clean_row(array $row): array {
  $skip = ["id", "owner_user_id", "created_at", "updated_at", "hidden_at", "hidden_from", "published_at", "source_id", "source_npc_id", "card", "search_text"];
  $content = [];
  foreach ($row as $column => $value) {
    if (in_array($column, $skip, true) || $value === null || $value === "") continue;
    if (is_string($value) && ($value[0] === "{" || $value[0] === "[")) {
      $decoded = json_decode($value, true);
      if ($decoded !== null) $value = $decoded;
    }
    $content[$column] = $value;
  }
  return $content;
}

/** An entry's content for the AI; a list or module brings its NPCs and homebrew in full. */
function report_review_entry_content(PDO $pdo, string $type, array $row): array {
  $content = report_review_clean_row($row);
  if ($type === "list") {
    $npcs = $pdo->prepare("SELECT n.* FROM " . NPC_LIST_ITEMS_TABLE . " i JOIN npcs n ON n.id = i.npc_id WHERE i.list_id = :id ORDER BY n.name");
    $npcs->execute([":id" => $row["id"]]);
    $content["npcsInList"] = array_map("report_review_clean_row", $npcs->fetchAll(PDO::FETCH_ASSOC) ?: []);
    $gear = $pdo->prepare("SELECT hb.* FROM " . NPC_LIST_HOMEBREW_TABLE . " lh JOIN " . HOMEBREW_TABLE . " hb ON hb.id = lh.homebrew_id WHERE lh.list_id = :id ORDER BY hb.name");
    $gear->execute([":id" => $row["id"]]);
    $content["homebrewInList"] = array_map("report_review_clean_row", $gear->fetchAll(PDO::FETCH_ASSOC) ?: []);
  }
  return $content;
}

/** A shared entry as the worker sees it, its content cut to $max characters. */
function report_review_entry_subject(PDO $pdo, string $type, array $row, int $max = REPORT_REVIEW_CONTENT_MAX): array {
  $json = json_encode(report_review_entry_content($pdo, $type, $row), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: "{}";
  $truncated = mb_strlen($json) > $max;
  return [
    "type" => $type,
    "name" => $row["name"] ?? null,
    "visibility" => $row["visibility"] ?? null,
    "hidden" => !empty($row["hidden_at"]),
    "content" => $truncated ? mb_substr($json, 0, $max) : $json,
    "truncated" => $truncated,
  ];
}

/** [type, row] for each NPC, homebrew entry, list or module an email names by id (links, Reference lines). */
function report_email_named_entries(PDO $pdo, string $text): array {
  preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $text, $m);
  $ids = array_slice(array_values(array_unique(array_map("strtolower", $m[0]))), 0, REPORT_REVIEW_EMAIL_LINKS);
  $found = [];
  foreach ($ids as $id) {
    foreach (moderation_targets() as $type => $target) {
      $row = moderation_fetch_target($pdo, $target, $id);
      if (!$row) continue;
      $found[] = [$type, $row];
      break;
    }
  }
  return $found;
}

/**
 * The entries an emailed report points at (a Whisperspace link or the "Reference:" line the
 * builder's email fills in): any id in the email that names an NPC, homebrew entry, list or
 * module. Shared ones come with their content; anything else is only marked as not shared, so
 * nothing private reaches the AI. At most REPORT_REVIEW_EMAIL_LINKS, sharing the content limit.
 */
const REPORT_REVIEW_EMAIL_LINKS = 3;
const REPORT_REVIEW_EMAIL_NOTE_MAX = 5000;
function report_review_email_links(PDO $pdo, string $text): array {
  $found = report_email_named_entries($pdo, $text);
  $max = intdiv(REPORT_REVIEW_CONTENT_MAX, max(1, count($found)));
  return array_map(fn(array $f) => content_is_shared($f[1]["visibility"] ?? "")
    ? report_review_entry_subject($pdo, $f[0], $f[1], $max)
    : ["type" => $f[0], "shared" => false], $found);
}

/** The subject as the worker sees it, or null when it no longer exists. */
function report_review_subject(PDO $pdo, string $type, string $id): ?array {
  if ($type === "email") {
    $email = report_email_fetch($pdo, $id);
    if (!$email) return null;
    return ["type" => "email", "subject" => $email["subject"], "text" => $email["body"], "receivedAt" => $email["created_at"],
      "linked" => report_review_email_links($pdo, ($email["subject"] ?? "") . "\n" . $email["body"])];
  }
  $targets = moderation_targets();
  if (!isset($targets[$type])) return null;
  $row = moderation_fetch_target($pdo, $targets[$type], $id);
  return $row ? report_review_entry_subject($pdo, $type, $row) : null;
}

/** The open reports on an entry: reason, note and date only. */
function report_review_reports(PDO $pdo, string $type, string $id): array {
  if ($type === "email") return [];
  $stmt = $pdo->prepare("SELECT reason, note, created_at FROM content_reports WHERE target_type = :type AND target_id = :id AND resolved_at IS NULL ORDER BY created_at ASC");
  $stmt->execute([":type" => $type, ":id" => $id]);
  $reports = array_map(fn(array $r) => ["reason" => $r["reason"], "note" => $r["note"], "createdAt" => $r["created_at"]], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
  // Emailed reports about this entry: their subject and text, never the sender.
  foreach (report_emails_for_entry($pdo, $type, $id, "open") as $email) {
    $reports[] = ["reason" => "email", "note" => mb_substr(trim(($email["subject"] ? $email["subject"] . "\n\n" : "") . $email["body"]), 0, REPORT_REVIEW_EMAIL_NOTE_MAX), "createdAt" => $email["created_at"]];
  }
  return $reports;
}

// ---- the worker's answer -------------------------------------------------------------

/** A bounded copy of the worker's result, or a 400. */
function report_review_clean_result($raw): array {
  if (!is_array($raw)) respond_error(400, "invalid_result");
  $priority = $raw["priority"] ?? null;
  $suggestion = $raw["suggestion"] ?? null;
  if (!in_array($priority, REPORT_REVIEW_PRIORITIES, true)) respond_error(400, "invalid_priority", ["allowed" => REPORT_REVIEW_PRIORITIES]);
  if (!in_array($suggestion, REPORT_REVIEW_SUGGESTIONS, true)) respond_error(400, "invalid_suggestion", ["allowed" => REPORT_REVIEW_SUGGESTIONS]);
  $text = fn($value, int $max) => mb_substr(trim(is_string($value) ? $value : ""), 0, $max);
  $guidelines = [];
  foreach (is_array($raw["guidelines"] ?? null) ? $raw["guidelines"] : [] as $g) {
    if (is_string($g) && trim($g) !== "" && count($guidelines) < 10) $guidelines[] = $text($g, 160);
  }
  $summary = $text($raw["summary"] ?? null, 1200);
  if ($summary === "") respond_error(400, "summary_required");
  return [
    "priority" => $priority,
    "suggestion" => $suggestion,
    "summary" => $summary,
    "assessment" => $text($raw["assessment"] ?? null, 4000),
    "guidelines" => $guidelines,
    "model" => $text($raw["model"] ?? null, 80),
    "truncated" => (bool)($raw["truncated"] ?? false),
  ];
}

/** Emails MODERATION_ALERT_EMAIL about a high or critical review (once per review). */
function report_review_alert(PDO $pdo, array $job, array $result): void {
  $to = trim((string)(getenv("MODERATION_ALERT_EMAIL") ?: ""));
  if ($to === "" || !in_array($result["priority"], REPORT_REVIEW_ALERT_PRIORITIES, true) || !empty($job["alerted_at"])) return;
  $subject = report_review_subject($pdo, $job["subject_type"], $job["subject_id"]);
  $what = $job["subject_type"] === "email"
    ? "Emailed report: " . ($subject["subject"] ?? "(no subject)")
    : ucfirst($job["subject_type"]) . ": " . ($subject["name"] ?? "(deleted)");
  $level = ucfirst($result["priority"]);
  $queue = builder_url() . "/moderation";
  $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
  $sent = send_account_email(
    $to,
    "[Whisperspace] {$level} report - {$what}",
    "<p><strong>{$h($level)} priority</strong>, from the AI's first look. A person still decides.</p>"
      . "<p>{$h($what)}</p><p>{$h($result["summary"])}</p>"
      . ($result["assessment"] !== "" ? "<p>{$h($result["assessment"])}</p>" : "")
      . "<p><a href=\"{$h($queue)}\">Open the moderation queue</a></p>",
    "{$level} priority, from the AI's first look. A person still decides.\n\n{$what}\n\n{$result["summary"]}\n\n{$result["assessment"]}\n\nModeration queue: {$queue}\n"
  );
  if ($sent) ai_job_update($pdo, REPORT_REVIEW_JOBS_TABLE, $job["id"], ["alerted_at" => gmdate("c")]);
}

function report_review_store_result(PDO $pdo, array $job): void {
  $body = parse_body();
  $result = report_review_clean_result($body["result"] ?? null);
  ai_job_finish($pdo, REPORT_REVIEW_JOBS_TABLE, $job["id"], "done", null, ["result" => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
  report_review_alert($pdo, $job, $result);
  respond(200, ["ok" => true]);
}

function handle_report_review_jobs(PDO $pdo, array $tail): void {
  if (!has_valid_ai_worker_key()) respond_error(401, "worker_key_required");
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");

  if (($tail[1] ?? null) === "claim" && count($tail) === 2) {
    while ($job = ai_job_claim_next($pdo, REPORT_REVIEW_JOBS_TABLE, "The worker stopped before finishing.")) {
      $subject = report_review_subject($pdo, $job["subject_type"], $job["subject_id"]);
      if ($subject) {
        respond(200, ["job" => [
          "id" => $job["id"],
          "subject" => $subject,
          "reports" => report_review_reports($pdo, $job["subject_type"], $job["subject_id"]),
        ]]);
      }
      ai_job_finish($pdo, REPORT_REVIEW_JOBS_TABLE, $job["id"], "failed", "It was deleted before the review.");
    }
    respond(200, ["job" => null]);
  }

  if (count($tail) !== 3) respond_error(404, "not_found");
  $job = ai_job_require_running($pdo, REPORT_REVIEW_JOBS_TABLE, (string)$tail[1]);
  if ($tail[2] === "result") report_review_store_result($pdo, $job);
  if ($tail[2] === "fail") ai_job_worker_fail($pdo, REPORT_REVIEW_JOBS_TABLE, $job, "The review could not be done.");
  respond_error(404, "not_found");
}
