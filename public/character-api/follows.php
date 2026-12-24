<?php

declare(strict_types=1);

// Keeping followed modules and places up to date (npc_list_follows). Included from index.php.
//
// The account's "autoUpdate" preference (account.php; on unless it's false) decides which version a
// follower sees: on, the latest; off, the one they're on (version_id) until they take another. One they
// chose to stay on (stay) is kept either way. seen_version_id is the last version they've read about: the
// newer ones they've been given since are the list's `updated` ("Updated: what changed").
// A place reached only through modules they're keeping back is kept back with them, at the version noted
// when the module's was published (npc_list_versions.places).
//
//   PUT /community/lists/:id/follow  { versionId?, stay? }   follow, or change version (stay: default true for an older one)
//   PUT /community/lists/:id/seen    { versionId? }          read what's new, up to that version (default: the one they see)

const PREF_AUTO_UPDATE = "autoUpdate";

function ensure_follow_schema(PDO $pdo): void {
  $key = is_mysql_driver(db_driver()) ? "VARCHAR(36)" : "TEXT";
  if (!column_exists($pdo, NPC_LIST_VERSIONS_TABLE, "places")) {
    $pdo->exec("ALTER TABLE " . NPC_LIST_VERSIONS_TABLE . " ADD COLUMN places TEXT NULL");
  }
  if (!column_exists($pdo, NPC_LIST_FOLLOWS_TABLE, "stay")) {
    $pdo->exec("ALTER TABLE " . NPC_LIST_FOLLOWS_TABLE . " ADD COLUMN stay INTEGER NOT NULL DEFAULT 0");
  }
  if (!column_exists($pdo, NPC_LIST_FOLLOWS_TABLE, "seen_version_id")) {
    $pdo->exec("ALTER TABLE " . NPC_LIST_FOLLOWS_TABLE . " ADD COLUMN seen_version_id {$key} NULL");
    // Followers from before: they've read up to the version they're on (none picked: they had the latest).
    $pdo->exec("UPDATE " . NPC_LIST_FOLLOWS_TABLE . " SET version_id = " . follow_latest_sql() . " WHERE version_id IS NULL");
    $pdo->exec("UPDATE " . NPC_LIST_FOLLOWS_TABLE . " SET seen_version_id = version_id");
  }
}

/** The latest version of a follow's list, for an UPDATE of the follows. */
function follow_latest_sql(): string {
  return "(SELECT v.id FROM " . NPC_LIST_VERSIONS_TABLE . " v WHERE v.list_id = " . NPC_LIST_FOLLOWS_TABLE . ".list_id ORDER BY v.number DESC LIMIT 1)";
}

/** Does this account's followed content update itself? */
function follow_auto_update(PDO $pdo, string $userId): bool {
  static $cache = [];
  if (!isset($cache[$userId])) {
    $stmt = $pdo->prepare("SELECT preferences FROM users WHERE id = :id");
    $stmt->execute([":id" => $userId]);
    $cache[$userId] = (account_preferences_decode($stmt->fetchColumn())[PREF_AUTO_UPDATE] ?? true) !== false;
  }
  return $cache[$userId];
}

/** Before the preference changes: turned off, everything stays on the version it's at now. */
function follow_auto_update_changing(PDO $pdo, string $userId, array $before, array $after): void {
  $on = fn(array $prefs) => ($prefs[PREF_AUTO_UPDATE] ?? true) !== false;
  if (!$on($before) || $on($after)) return;
  $pdo->prepare("UPDATE " . NPC_LIST_FOLLOWS_TABLE . " SET version_id = " . follow_latest_sql() . " WHERE user_id = :id AND stay = 0")->execute([":id" => $userId]);
}

/** What a user follows: list id => its row. Read once a request ($fresh: again, after a change). */
function follow_rows(PDO $pdo, string $userId, bool $fresh = false): array {
  static $cache = [];
  if ($fresh || !isset($cache[$userId])) {
    $stmt = $pdo->prepare("SELECT list_id, version_id, seen_version_id, stay FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE user_id = :id");
    $stmt->execute([":id" => $userId]);
    $cache[$userId] = array_column($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], null, "list_id");
  }
  return $cache[$userId];
}

function follow_is_held(PDO $pdo, string $userId, array $follow): bool {
  return !empty($follow["version_id"]) && ((int)$follow["stay"] === 1 || !follow_auto_update($pdo, $userId));
}

/** The version of a list a user is kept on; null: they get the latest. */
function follow_held_version(PDO $pdo, string $userId, string $listId): ?string {
  $follow = follow_rows($pdo, $userId)[$listId] ?? null;
  if ($follow !== null) return follow_is_held($pdo, $userId, $follow) ? $follow["version_id"] : null;
  return follow_held_places($pdo, $userId)[$listId] ?? null;
}

/** The places noted by versions: [[place id, version id, its number]...]. $by: "id" (versions), or "list_id" (lists' latest versions). */
function follow_noted_places(PDO $pdo, string $by, array $ids): array {
  if (!$ids) return [];
  $marks = implode(", ", array_fill(0, count($ids), "?"));
  $table = NPC_LIST_VERSIONS_TABLE;
  $latest = $by === "list_id" ? " AND v.number = (SELECT MAX(n.number) FROM {$table} n WHERE n.list_id = v.list_id)" : "";
  $stmt = $pdo->prepare("SELECT v.places FROM {$table} v WHERE v.{$by} IN ({$marks}) AND v.places IS NOT NULL{$latest}");
  $stmt->execute(array_values($ids));
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $json) {
    foreach (json_decode((string)$json, true) ?: [] as $p) $out[] = [$p["id"], $p["version"] ?? null, (int)($p["number"] ?? 0)];
  }
  return $out;
}

/**
 * Places a user has only through modules (and places) they're keeping back: place id => version id, the newest
 * where several note one. One that an up-to-date module of theirs uses too is up to date.
 */
function follow_held_places(PDO $pdo, string $userId): array {
  static $cache = [];
  if (isset($cache[$userId])) return $cache[$userId];
  $follows = follow_rows($pdo, $userId);
  $held = array_filter($follows, fn($f) => follow_is_held($pdo, $userId, $f));
  if (!$held) return $cache[$userId] = [];
  $current = array_flip(array_column(follow_noted_places($pdo, "list_id", array_keys(array_diff_key($follows, $held))), 0));
  $found = [];
  $next = array_column($held, "version_id");
  for ($depth = 0; $next && $depth <= PLACE_DEPTH_MAX; $depth++) {
    $noted = follow_noted_places($pdo, "id", $next);
    $next = [];
    foreach ($noted as [$place, $version, $number]) {
      if ($version === null || isset($follows[$place]) || isset($current[$place]) || $number <= ($found[$place][1] ?? 0)) continue;
      $found[$place] = [$version, $number];
      $next[] = $version;
    }
  }
  return $cache[$userId] = array_map(fn($f) => $f[0], $found);
}

/** What a version notes of the places its module uses, or its place is inside: each one's version now. Null for none. */
function follow_note_places(PDO $pdo, array $module): ?string {
  $ids = array_column($module["places"] ?? [], "id");
  if (isset($module["place"]["parent"])) $ids[] = $module["place"]["parent"];
  $notes = [];
  foreach ($ids as $id) {
    if ($latest = module_latest_version($pdo, (string)$id)) $notes[] = ["id" => $id, "version" => $latest["id"], "number" => $latest["number"]];
  }
  return $notes ? json_encode($notes) : null;
}

/** A follower's fields on a list: `stay`, and what's new since they last read about it (`updated`, newest first; `updatedFrom`: that version). */
function follow_list_fields(PDO $pdo, array $list, ?array $user): array {
  $follow = $user ? (follow_rows($pdo, (string)$user["id"])[$list["id"]] ?? null) : null;
  if ($follow === null || empty($list["module"])) return [];
  $out = ["stay" => (int)$follow["stay"] === 1];
  $versions = array_column(module_versions($pdo, $list["id"]), null, "id");
  $at = $versions[module_version_for($pdo, $list, $user) ?? ""] ?? null;
  $seen = $versions[$follow["seen_version_id"] ?? ""] ?? null;
  $new = $at === null ? [] : array_values(array_filter($versions, fn($v) => $v["number"] <= $at["number"] && $v["number"] > ($seen["number"] ?? 0)));
  return $out + ($new ? ["updated" => $new, "updatedFrom" => $seen] : []);
}

/** The first version of a list: those already following it are on it (they'd been reading the live one). */
function follow_first_version(PDO $pdo, string $listId, string $versionId): void {
  $pdo->prepare("UPDATE " . NPC_LIST_FOLLOWS_TABLE . " SET version_id = :v WHERE list_id = :list AND version_id IS NULL")->execute([":v" => $versionId, ":list" => $listId]);
}

/** A version is withdrawn ($left: the others, newest first): who was on it goes to the latest; who'd read up to it has read up to the one before. */
function follow_version_withdrawn(PDO $pdo, string $listId, array $version, array $left): void {
  $table = NPC_LIST_FOLLOWS_TABLE;
  $pdo->prepare("UPDATE {$table} SET version_id = :latest, stay = 0 WHERE list_id = :list AND version_id = :id")
    ->execute([":latest" => $left[0]["id"] ?? null, ":list" => $listId, ":id" => $version["id"]]);
  $before = array_values(array_filter($left, fn($v) => $v["number"] < $version["number"]))[0]["id"] ?? null;
  $pdo->prepare("UPDATE {$table} SET seen_version_id = :before WHERE list_id = :list AND seen_version_id = :id")
    ->execute([":before" => $before, ":list" => $listId, ":id" => $version["id"]]);
}

/** PUT follow and PUT seen (community.php checked the list and the session). */
function follow_save(PDO $pdo, array $list, array $user, array $body, bool $seenOnly): void {
  $versions = module_versions($pdo, $list["id"]);
  $numbers = array_column($versions, "number", "id");
  $asked = $body["versionId"] ?? null;
  if ($asked !== null && $asked !== "" && (!is_string($asked) || !isset($numbers[$asked]))) respond_error(404, "version_not_found");
  $asked = $asked ?: null;
  $table = NPC_LIST_FOLLOWS_TABLE;
  $follow = follow_rows($pdo, (string)$user["id"])[$list["id"]] ?? null;
  // Reading up to a version never un-reads a later one.
  $read = fn(?string $id) => $id === null || ($numbers[$follow["seen_version_id"] ?? ""] ?? 0) > $numbers[$id] ? ($follow["seen_version_id"] ?? null) : $id;
  if ($seenOnly) {
    if ($follow === null) respond_error(404, "not_following", ["message" => "You don't follow this."]);
    $pdo->prepare("UPDATE {$table} SET seen_version_id = :seen WHERE user_id = :uid AND list_id = :list")
      ->execute([":seen" => $read($asked ?? module_version_for($pdo, $list, $user)), ":uid" => $user["id"], ":list" => $list["id"]]);
  } else {
    $latest = $versions[0]["id"] ?? null;
    $version = $asked ?? $latest;
    $stay = $version !== null && (is_bool($body["stay"] ?? null) ? $body["stay"] : $version !== $latest);
    $values = [":uid" => $user["id"], ":list" => $list["id"], ":version" => $version, ":seen" => $read($version), ":stay" => $stay ? 1 : 0];
    if ($follow === null) {
      $pdo->prepare("INSERT INTO {$table} (user_id, list_id, followed_at, version_id, seen_version_id, stay) VALUES (:uid, :list, :now, :version, :seen, :stay)")
        ->execute($values + [":now" => gmdate("c")]);
    } else {
      $pdo->prepare("UPDATE {$table} SET version_id = :version, seen_version_id = :seen, stay = :stay WHERE user_id = :uid AND list_id = :list")->execute($values);
    }
  }
  follow_rows($pdo, (string)$user["id"], true);
}
