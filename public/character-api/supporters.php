<?php

declare(strict_types=1);

// Who has the supporter unlock: some limits are higher for them (characters: below; campaign seats: campaigns.php; module file
// storage and PDF size: module-files.php). Rows come from buying it (purchases.php; source: the purchase's id) or are added by hand. `until` null: no end.

const USER_SUPPORTERS_TABLE = "user_supporters";
/** Characters saved to an account. Someone over it (a refund, say) keeps what they have, and can add none until there's room. */
const CHARACTERS_FREE = 10;
const CHARACTERS_SUPPORTER = 30;

function character_limit(PDO $pdo, string $userId): int {
  return user_has_paid($pdo, $userId) ? CHARACTERS_SUPPORTER : CHARACTERS_FREE;
}

/** Before a character is added to an account. */
function character_require_room(PDO $pdo, array $user): void {
  $limit = character_limit($pdo, (string)$user["id"]);
  $stmt = $pdo->prepare("SELECT COUNT(*) FROM characters WHERE owner_user_id = :u");
  $stmt->execute([":u" => $user["id"]]);
  if (($have = (int)$stmt->fetchColumn()) < $limit) return;
  $more = $limit < CHARACTERS_SUPPORTER && payments_open_to($user) ? " Supporters can have " . CHARACTERS_SUPPORTER . "." : "";
  respond_error(409, "character_limit", ["message" => "You have {$have} characters, and your account holds {$limit}: delete one to make room.{$more}", "max" => $limit]);
}

function ensure_supporters_table(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(40)" : "TEXT";
  $t = $mysql ? "`" . USER_SUPPORTERS_TABLE . "`" : USER_SUPPORTERS_TABLE;
  $pdo->exec("CREATE TABLE IF NOT EXISTS {$t} (user_id {$key} PRIMARY KEY, since {$short} NOT NULL, until {$short} NULL, source {$short} NULL)");
}

function supporter_add(PDO $pdo, string $userId, string $source): void {
  if (user_has_paid($pdo, $userId)) return;
  $pdo->prepare("DELETE FROM " . USER_SUPPORTERS_TABLE . " WHERE user_id = :u AND until IS NOT NULL")->execute([":u" => $userId]);
  $pdo->prepare("INSERT INTO " . USER_SUPPORTERS_TABLE . " (user_id, since, source) VALUES (:u, :now, :s)")->execute([":u" => $userId, ":now" => gmdate("c"), ":s" => $source]);
}

/** Takes it back only if that's where it came from. */
function supporter_remove(PDO $pdo, string $userId, string $source): void {
  $pdo->prepare("DELETE FROM " . USER_SUPPORTERS_TABLE . " WHERE user_id = :u AND source = :s")->execute([":u" => $userId, ":s" => $source]);
}

function user_has_paid(PDO $pdo, string $userId): bool {
  $stmt = $pdo->prepare("SELECT until FROM " . USER_SUPPORTERS_TABLE . " WHERE user_id = :u");
  $stmt->execute([":u" => $userId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) return false;
  return $row["until"] === null || $row["until"] === "" || strcmp((string)$row["until"], gmdate("c")) > 0;
}
