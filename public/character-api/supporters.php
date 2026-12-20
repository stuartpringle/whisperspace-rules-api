<?php

declare(strict_types=1);

// Who has paid for anything (a module, a subscription, a tip): some limits are higher for them
// (campaign seats: campaigns.php; module file storage and PDF size: module-files.php). Nothing sells yet, so rows come from the marketplace once it
// takes payments (or a row added by hand). `until` null: no end.

const USER_SUPPORTERS_TABLE = "user_supporters";

function ensure_supporters_table(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(40)" : "TEXT";
  $t = $mysql ? "`" . USER_SUPPORTERS_TABLE . "`" : USER_SUPPORTERS_TABLE;
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$t} (user_id {$key} PRIMARY KEY, since {$short} NOT NULL, until {$short} NULL, source {$short} NULL)");
}

function user_has_paid(PDO $pdo, string $userId): bool {
  $stmt = $pdo->prepare("SELECT until FROM " . USER_SUPPORTERS_TABLE . " WHERE user_id = :u");
  $stmt->execute([":u" => $userId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) return false;
  return $row["until"] === null || $row["until"] === "" || strcmp((string)$row["until"], gmdate("c")) > 0;
}
