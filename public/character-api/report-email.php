<?php

declare(strict_types=1);

// Reports by email: mail to reports@whisperspace.com goes through Cloudflare Email Routing to a
// small Worker (rules-api/workers/report-email), which posts it here. An email that names a shared
// entry (a link or the builder's Reference line) is filed on that entry: it shows on the entry's
// queue card, joins the entry's AI review, and closes when the entry's reports are resolved.
// Any other email is its own item in the queue with its own AI look, closed as handled or
// dismissed.
//
//   POST /inbound/report-email   Worker only (X-WS-Inbound-Key = WS_REPORT_EMAIL_KEY)
//                                { from, fromName?, subject?, text, autoReplyOk? }
//
// Everyone who reports gets a short thank-you (report_ack_send): signed-in reporters at their
// confirmed address, emailed reports at the sender when the Worker says a reply is safe
// (autoReplyOk: the sender's domain authenticated the mail and it isn't automated mail), at most
// once a day per address, and never to our own sender.
//   POST /admin/reports/email-resolve   (admin, moderation.php) { id, action: handled|dismissed }

const REPORT_EMAILS_TABLE = "report_emails";
const REPORT_EMAIL_BODY_MAX = 20000;
const REPORT_EMAIL_SUBJECT_MAX = 300;
const REPORT_EMAIL_ACTIONS = ["handled", "dismissed"];
// Emails past this many a day still reach the queue, without the AI look (spam can't run up the bill).
const REPORT_EMAIL_REVIEWS_PER_DAY = 40;
const REPORT_ACK_GUIDELINES_URL = "https://whisperspace.com/community-guidelines";

/** Thanks someone for a report; $what names the entry ("" when we don't know). True if sent. */
function report_ack_send(string $to, string $what): bool {
  $about = $what !== "" ? "“{$what}”" : "what you reported";
  $lines = [
    "Thanks for telling us about {$about}. A moderator will look at it against our community guidelines: " . REPORT_ACK_GUIDELINES_URL,
    "An AI tool reads each report first and writes notes for the moderator; a person makes every decision.",
    "We never tell creators who reported their work, and we don't usually write back with the outcome. If you have more to add, email reports@whisperspace.com.",
    "Whisperspace",
  ];
  $html = implode("", array_map(fn(string $line) => "<p>" . preg_replace('~(https://\S+)~', '<a href="$1">$1</a>', htmlspecialchars($line, ENT_QUOTES)) . "</p>", $lines));
  return send_account_email($to, "Thanks for your report", $html, implode("\n\n", $lines));
}

function ensure_report_email_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(16)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $line = $mysql ? "VARCHAR(320)" : "TEXT";
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS report_emails (
  id {$key} PRIMARY KEY,
  from_address {$line} NOT NULL,
  from_name {$line} NULL,
  subject {$line} NULL,
  body TEXT NOT NULL,
  created_at {$time} NOT NULL,
  resolved_at {$time} NULL,
  resolution {$short} NULL,
  resolved_by_user_id {$key} NULL
)
SQL
  );
  create_index_if_missing($pdo, REPORT_EMAILS_TABLE, "idx_report_emails_open", "resolved_at");
  if (!column_exists($pdo, REPORT_EMAILS_TABLE, "ack_sent_at")) $pdo->exec("ALTER TABLE report_emails ADD COLUMN ack_sent_at {$time} NULL");
  if (!column_exists($pdo, REPORT_EMAILS_TABLE, "target_id")) {
    $pdo->exec("ALTER TABLE report_emails ADD COLUMN target_type {$short} NULL");
    $pdo->exec("ALTER TABLE report_emails ADD COLUMN target_id {$key} NULL");
    // Once, when the columns arrive: file the open emails that already name a shared entry.
    foreach ($pdo->query("SELECT id, subject, body FROM report_emails WHERE resolved_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $email) {
      report_email_link_entry($pdo, $email["id"], ($email["subject"] ?? "") . "\n" . $email["body"]);
    }
  }
}

/** Files an email on the first shared entry it names; returns [type, id] or null. */
function report_email_link_entry(PDO $pdo, string $emailId, string $text): ?array {
  foreach (report_email_named_entries($pdo, $text) as [$type, $row]) {
    if (($row["visibility"] ?? "") !== "public") continue;
    $pdo->prepare("UPDATE report_emails SET target_type = :type, target_id = :target WHERE id = :id")
      ->execute([":type" => $type, ":target" => $row["id"], ":id" => $emailId]);
    return [$type, $row["id"]];
  }
  return null;
}

/** The emails filed on an entry ("open" or "closed"), oldest first. */
function report_emails_for_entry(PDO $pdo, string $type, string $id, string $status): array {
  $where = $status === "open" ? "resolved_at IS NULL" : "resolved_at IS NOT NULL";
  $stmt = $pdo->prepare("SELECT * FROM report_emails WHERE target_type = :type AND target_id = :id AND {$where} ORDER BY created_at ASC");
  $stmt->execute([":type" => $type, ":id" => $id]);
  return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** An email as admins see it (sender included); review only for emails that are their own item. */
function report_email_public(array $r, ?array $review = null): array {
  return [
    "id" => $r["id"],
    "from" => $r["from_address"],
    "fromName" => $r["from_name"],
    "subject" => $r["subject"],
    "text" => $r["body"],
    "createdAt" => $r["created_at"],
    "resolvedAt" => $r["resolved_at"],
    "resolution" => $r["resolution"],
    "review" => $review,
  ];
}

/** Closes the open emails filed on an entry along with its reports. */
function report_emails_resolve_for_entry(PDO $pdo, string $type, string $id, string $resolution, ?string $adminId): void {
  $pdo->prepare("UPDATE report_emails SET resolved_at = :now, resolution = :resolution, resolved_by_user_id = :admin WHERE target_type = :type AND target_id = :id AND resolved_at IS NULL")
    ->execute([":now" => gmdate("c"), ":resolution" => $resolution, ":admin" => $adminId, ":type" => $type, ":id" => $id]);
}

function report_email_fetch(PDO $pdo, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM report_emails WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function has_valid_report_email_key(): bool {
  $expected = trim((string)(getenv("WS_REPORT_EMAIL_KEY") ?: ""));
  $headers = function_exists("getallheaders") ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
  $provided = trim((string)($headers["x-ws-inbound-key"] ?? ($_SERVER["HTTP_X_WS_INBOUND_KEY"] ?? "")));
  return $expected !== "" && $provided !== "" && hash_equals($expected, $provided);
}

/** One line of text: control characters out, trimmed, cut to $max. */
function report_email_line($value, int $max): string {
  return mb_substr(trim(preg_replace("/[\\x00-\\x1F\\x7F]+/u", " ", is_string($value) ? $value : "") ?? ""), 0, $max);
}

/** True for mail Whisperspace sent itself (MAIL_FROM), such as a moderation alert sent to reports@. */
function report_email_from_us(string $from): bool {
  $ours = (string)getenv("MAIL_FROM");
  if (preg_match('/<([^>]+)>/', $ours, $m)) $ours = $m[1];
  return $ours !== "" && strcasecmp(trim($ours), $from) === 0;
}

function report_email_receive(PDO $pdo): void {
  if (!has_valid_report_email_key()) respond_error(401, "inbound_key_required");
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");
  $body = parse_body();
  $from = report_email_line($body["from"] ?? null, 320);
  if ($from === "" || !filter_var($from, FILTER_VALIDATE_EMAIL)) respond_error(400, "invalid_from");
  $text = trim(str_replace("\0", "", is_string($body["text"] ?? null) ? $body["text"] : ""));
  $subject = report_email_line($body["subject"] ?? null, REPORT_EMAIL_SUBJECT_MAX);
  if ($text === "" && $subject === "") respond_error(400, "empty_email");
  $id = uuid4();
  $pdo->prepare(<<<'SQL'
INSERT INTO report_emails (id, from_address, from_name, subject, body, created_at)
VALUES (:id, :from, :name, :subject, :body, :now)
SQL
  )->execute([
    ":id" => $id,
    ":from" => $from,
    ":name" => report_email_line($body["fromName"] ?? null, 320) ?: null,
    ":subject" => $subject ?: null,
    ":body" => mb_substr($text, 0, REPORT_EMAIL_BODY_MAX),
    ":now" => gmdate("c"),
  ]);
  $today = $pdo->prepare("SELECT COUNT(*) FROM report_emails WHERE created_at >= :since");
  $today->execute([":since" => gmdate("c", time() - 86400)]);
  $entry = report_email_link_entry($pdo, $id, $subject . "\n" . $text);
  $ours = report_email_from_us($from);
  // Our own mail (an alert sent to this address) is kept but never reviewed, so it can't loop.
  // An email filed on an entry joins that entry's review; any other gets its own.
  if (!$ours && (int)$today->fetchColumn() <= REPORT_EMAIL_REVIEWS_PER_DAY) {
    $entry ? report_review_enqueue($pdo, $entry[0], $entry[1]) : report_review_enqueue($pdo, "email", $id);
  }
  if (!$ours && ($body["autoReplyOk"] ?? false) === true) report_email_ack($pdo, $id, $from, $entry);
  respond(201, ["ok" => true, "id" => $id]);
}

/** The emailed reports for the admin queue (open or closed), newest first, each with its review. */
/** Thanks the sender of an emailed report, at most once a day per address. */
function report_email_ack(PDO $pdo, string $id, string $from, ?array $entry): void {
  $recent = $pdo->prepare("SELECT COUNT(*) FROM report_emails WHERE LOWER(from_address) = LOWER(:from) AND ack_sent_at >= :since");
  $recent->execute([":from" => $from, ":since" => gmdate("c", time() - 86400)]);
  if ((int)$recent->fetchColumn() > 0) return;
  $name = "";
  if ($entry) $name = (string)(moderation_fetch_target($pdo, moderation_targets()[$entry[0]], $entry[1])["name"] ?? "");
  if (report_ack_send($from, $name)) {
    $pdo->prepare("UPDATE report_emails SET ack_sent_at = :now WHERE id = :id")->execute([":now" => gmdate("c"), ":id" => $id]);
  }
}

/** What an email names, for the admin's links (private entries included: admins see them). */
function report_email_about(PDO $pdo, array $r): array {
  return array_map(fn(array $f) => ["type" => $f[0], "id" => $f[1]["id"]] + moderation_target_summary($f[0], $f[1], []),
    report_email_named_entries($pdo, ($r["subject"] ?? "") . "\n" . $r["body"]));
}

function report_email_queue(PDO $pdo, string $status, int $limit): array {
  $where = $status === "open" ? "resolved_at IS NULL" : "resolved_at IS NOT NULL";
  $order = $status === "open" ? "created_at" : "resolved_at";
  // Emails filed on an entry show on that entry's card instead.
  $rows = $pdo->query("SELECT * FROM report_emails WHERE {$where} AND target_id IS NULL ORDER BY {$order} DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $reviews = report_reviews_for($pdo, array_map(fn(array $r) => ["email", $r["id"]], $rows));
  return array_map(fn(array $r) => report_email_public($r, $reviews["email:" . $r["id"]] ?? null) + ["about" => report_email_about($pdo, $r)], $rows);
}

function report_email_resolve(PDO $pdo, array $admin): void {
  $body = parse_body();
  $id = (string)($body["id"] ?? "");
  $action = $body["action"] ?? null;
  if (!is_string($action) || !in_array($action, REPORT_EMAIL_ACTIONS, true)) respond_error(400, "invalid_action", ["allowed" => REPORT_EMAIL_ACTIONS]);
  if (!report_email_fetch($pdo, $id)) respond_error(404, "not_found");
  $pdo->prepare("UPDATE report_emails SET resolved_at = :now, resolution = :resolution, resolved_by_user_id = :admin WHERE id = :id")
    ->execute([":now" => gmdate("c"), ":resolution" => $action, ":admin" => $admin["id"] ?? null, ":id" => $id]);
  respond(200, ["ok" => true]);
}
