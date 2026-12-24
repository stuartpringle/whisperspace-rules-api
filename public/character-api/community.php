<?php

declare(strict_types=1);

// Community: public display names, public lists (of NPCs and homebrew) and following them. Included from index.php.
// Emails are never shown; anything shared is credited to the owner's display name, and sharing
// (a public NPC or a public list) needs one. Following a public list shows its NPCs as the author
// keeps them (Copy to mine takes a fixed copy). Others only ever see a list's public and official
// NPCs; the owner's private ones stay hidden.
//
//   PUT    /account/display-name                { displayName }   unique (ignoring case and . _ - ' and spaces)
//   GET    /account/preferences, PATCH { preferences: { key: value | null } }   (account.php)
//   GET    /community/lists[?q=&sort=popular|new&limit=&offset=&type=module|place|list&kind=&length=]  public lists with at least one visible NPC
//          (type: only modules, or only plain lists; length: modules of that length, MODULE_LENGTHS;
//          browsing gives each module's card, not the module itself)
//   GET    /community/lists/:id                 one public list (or your own; admins: any, hidden ones too)
//   PUT    /community/lists/:id/follow          follow a public list (not your own)
//   DELETE /community/lists/:id/follow
//   GET    /npcs?list=<id>                      (npcs.php) members you can see; public lists need no login
//   PUT    /npc-lists/:id { visibility }        (npc-lists.php) private | public

const DISPLAY_NAME_MIN = 3;
const DISPLAY_NAME_MAX = 24;
const DISPLAY_NAME_RESERVED = ["admin", "administrator", "moderator", "mod", "official", "staff", "system", "support", "anonymous", "deleted", "unknown", "everyone", "null"];
const NPC_LIST_FOLLOWS_TABLE = "npc_list_follows";
const NPC_LIST_VISIBILITIES = ["private", "public"];
const COMMUNITY_PAGE_MAX = 100;

function ensure_community_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $name = $mysql ? "VARCHAR(64)" : "TEXT";
  $short = $mysql ? "VARCHAR(16)" : "TEXT";
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  foreach (["display_name", "display_name_key"] as $column) {
    if (!column_exists($pdo, "users", $column)) $pdo->exec("ALTER TABLE users ADD COLUMN {$column} {$name} NULL");
  }
  if (!index_exists($pdo, "users", "idx_users_display_name_key")) {
    $pdo->exec("CREATE UNIQUE INDEX idx_users_display_name_key ON users(display_name_key)");
  }
  if (!column_exists($pdo, NPC_LISTS_TABLE, "visibility")) {
    $pdo->exec("ALTER TABLE " . NPC_LISTS_TABLE . " ADD COLUMN visibility {$short} NOT NULL DEFAULT 'private'");
  }
  if (!column_exists($pdo, NPC_LISTS_TABLE, "published_at")) {
    $pdo->exec("ALTER TABLE " . NPC_LISTS_TABLE . " ADD COLUMN published_at {$time} NULL");
  }
  create_index_if_missing($pdo, NPC_LISTS_TABLE, "idx_npc_lists_visibility", "visibility");
  $q = fn(string $t) => $mysql ? "`{$t}`" : $t;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(NPC_LIST_FOLLOWS_TABLE)} (
  user_id {$key} NOT NULL,
  list_id {$key} NOT NULL,
  followed_at {$time} NOT NULL,
  PRIMARY KEY (user_id, list_id)
)
SQL
  );
  create_index_if_missing($pdo, NPC_LIST_FOLLOWS_TABLE, "idx_npc_list_follows_list", "list_id");
}

// ---- display names ---------------------------------------------------------------

/** The comparison key: lower case without spaces and . _ - ' (so "Sam_Vex" and "sam vex" clash). */
function display_name_key(string $name): string {
  return mb_strtolower(preg_replace("/[\\s._'\\-]+/u", "", $name) ?? "");
}

/** A tidy display name, or an error response. */
function display_name_clean($raw): string {
  if (!is_string($raw)) respond_error(400, "invalid_display_name", ["message" => "Enter a display name."]);
  $name = trim(preg_replace("/\\s+/u", " ", $raw) ?? "");
  $length = mb_strlen($name);
  if ($length < DISPLAY_NAME_MIN || $length > DISPLAY_NAME_MAX) {
    respond_error(400, "invalid_display_name", ["message" => "Use " . DISPLAY_NAME_MIN . " to " . DISPLAY_NAME_MAX . " characters."]);
  }
  if (!preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} ._'\\-]*[\\p{L}\\p{N}]$/u", $name)) {
    respond_error(400, "invalid_display_name", ["message" => "Use letters and numbers, with spaces, dots, dashes, underscores or apostrophes between them."]);
  }
  $key = display_name_key($name);
  if (mb_strlen($key) < DISPLAY_NAME_MIN) respond_error(400, "invalid_display_name", ["message" => "Use at least " . DISPLAY_NAME_MIN . " letters or numbers."]);
  if (in_array($key, DISPLAY_NAME_RESERVED, true) || str_contains($key, "whisperspace")) {
    respond_error(400, "display_name_reserved", ["message" => "That name is reserved. Try another."]);
  }
  return $name;
}

function display_name_set(PDO $pdo, array $user, $raw): string {
  $name = display_name_clean($raw);
  $key = display_name_key($name);
  $taken = $pdo->prepare("SELECT id FROM users WHERE display_name_key = :key");
  $taken->execute([":key" => $key]);
  $owner = $taken->fetchColumn();
  if ($owner !== false && $owner !== $user["id"]) {
    respond_error(409, "display_name_taken", ["message" => "Someone already uses that name."]);
  }
  try {
    $pdo->prepare("UPDATE users SET display_name = :name, display_name_key = :key, updated_at = :now WHERE id = :id")
      ->execute([":name" => $name, ":key" => $key, ":now" => gmdate("c"), ":id" => $user["id"]]);
  } catch (PDOException $e) {
    // Lost a race for the same name (unique index).
    respond_error(409, "display_name_taken", ["message" => "Someone already uses that name."]);
  }
  return $name;
}

/** Sharing needs a display name: a 409 the builder answers by asking for one. */
/**
 * Before anything is shared (made public): a suspended account can't share (moderation.php), and a
 * shared entry is credited to a display name, so one must be set.
 */
function require_can_share(?array $user): void {
  if ($user === null) return; // API-key callers (no user) aren't credited.
  $suspension = user_suspension($user);
  if ($suspension) respond_error(403, "account_suspended", ["message" => suspension_message($suspension), "until" => $suspension["until"]]);
  if (trim((string)($user["display_name"] ?? "")) === "") {
    respond_error(409, "display_name_required", ["message" => "Choose a display name before sharing (Settings → Account)."]);
  }
}

/** id => display name for the given user ids (unknown or unnamed ids are left out). */
function user_display_names(PDO $pdo, array $ids): array {
  $ids = array_values(array_unique(array_filter($ids, fn($id) => is_string($id) && $id !== "")));
  if (!$ids) return [];
  $marks = [];
  $params = [];
  foreach ($ids as $i => $id) {
    $marks[] = ":u{$i}";
    $params[":u{$i}"] = $id;
  }
  $stmt = $pdo->prepare("SELECT id, display_name FROM users WHERE id IN (" . implode(", ", $marks) . ") AND display_name IS NOT NULL");
  $stmt->execute($params);
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $out[$row["id"]] = $row["display_name"];
  return $out;
}

// ---- public lists -----------------------------------------------------------------

/** A list the viewer may read: their own, or a public one. Otherwise 404 (401 for a guest). */
function npc_list_fetch_viewable(PDO $pdo, string $listId, ?array $user): array {
  $stmt = $pdo->prepare("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $listId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  // Admins read every list and module, hidden and private ones too (moderation needs to see them).
  if ($row && (($row["visibility"] ?? "private") === "public" || ($user && ($row["owner_user_id"] === $user["id"] || !empty($user["is_admin"]))))) return $row;
  if (!$user) respond_error(401, "unauthenticated");
  respond_error(404, "list_not_found");
}

/**
 * Public lists as anyone sees them: NPC count (public and official NPCs only), followers, author,
 * and whether the viewer follows each. $where/$params narrow it further.
 */
function community_list_rows(PDO $pdo, ?array $viewer, string $where, array $params, string $order, int $limit, int $offset, bool $withModule = true): array {
  $items = NPC_LIST_ITEMS_TABLE;
  $follows = NPC_LIST_FOLLOWS_TABLE;
  $sql = "SELECT l.*, u.display_name AS author,"
    . " (SELECT COUNT(*) FROM {$items} i JOIN npcs n ON n.id = i.npc_id WHERE i.list_id = l.id AND " . content_member_shared_sql("n", "l") . ") AS npc_count,"
    . " (SELECT COUNT(*) FROM " . NPC_LIST_HOMEBREW_TABLE . " lh JOIN homebrew hb ON hb.id = lh.homebrew_id WHERE lh.list_id = l.id AND " . content_member_shared_sql("hb", "l") . ") AS homebrew_count,"
    . " (SELECT COUNT(*) FROM {$follows} f WHERE f.list_id = l.id) AS follower_count";
  if ($viewer) {
    $sql .= ", (SELECT COUNT(*) FROM {$follows} mine WHERE mine.list_id = l.id AND mine.user_id = :viewer) AS is_following";
    $params[":viewer"] = $viewer["id"];
  }
  $sql .= " FROM " . NPC_LISTS_TABLE . " l JOIN users u ON u.id = l.owner_user_id WHERE {$where} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  return array_map(function (array $row) use ($viewer, $pdo, $withModule) {
    $item = community_list_item($row, $viewer);
    // Modules (modules.php): the viewer's version of the module; browsing gets only whether it is one.
    if ($withModule) {
      $fields = module_list_fields($pdo, $row, $viewer);
      // A place that isn't yours (or yours with ?gm=0): what players may read, until its GM content is asked for (places.php).
      $asGm = isset($_GET["gm"]) ? $_GET["gm"] === "1" : $item["owned"];
      if (isset($fields["module"]["place"]) && !$asGm) $fields = ["module" => place_player_module($fields["module"]), "gmHidden" => true, "official" => []] + $fields;
      return $item + $fields;
    }
    $card = empty($row["module"]) ? null : json_decode((string)($row["module_card"] ?? ""), true);
    return $item + ["isModule" => !empty($row["module"]) && empty($row["place_kind"]), "isPlace" => !empty($row["place_kind"]), "card" => is_array($card) ? $card : null, "latestVersion" => module_latest_version($pdo, $row["id"])];
  }, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

function community_list_item(array $row, ?array $viewer): array {
  return [
    "id" => $row["id"],
    "name" => $row["name"],
    "description" => $row["description"],
    "visibility" => $row["visibility"] ?? "private",
    // A moderator hid it (admins can still open it; community.php).
    "hidden" => !empty($row["hidden_at"]),
    "author" => $row["author"] ?? null,
    "owned" => $viewer !== null && $row["owner_user_id"] === $viewer["id"],
    "count" => (int)$row["npc_count"],
    "homebrewCount" => (int)$row["homebrew_count"],
    "followers" => (int)$row["follower_count"],
    "following" => (int)($row["is_following"] ?? 0) > 0,
    "publishedAt" => $row["published_at"] ?? null,
    "updatedAt" => $row["updated_at"],
  ];
}

/** Public lists the user follows (lists made private again drop out until republished). */
function npc_lists_followed(PDO $pdo, array $user): array {
  $where = "l.visibility = 'public' AND l.id IN (SELECT fw.list_id FROM " . NPC_LIST_FOLLOWS_TABLE . " fw WHERE fw.user_id = :follower)";
  return community_list_rows($pdo, $user, $where, [":follower" => $user["id"]], "l.name ASC", 500, 0);
}

/** A deleted list loses its followers. */
function npc_list_forget_follows(PDO $pdo, string $listId): void {
  $pdo->prepare("DELETE FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE list_id = :id")->execute([":id" => $listId]);
}

function handle_account(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if (count($tail) === 2 && $tail[1] === "display-name") {
    if ($method !== "PUT") respond_error(405, "method_not_allowed");
    $user = require_auth($pdo);
    require_csrf();
    rate_limit(20, 86400, "display-name");
    $body = parse_body();
    respond(200, ["displayName" => display_name_set($pdo, $user, $body["displayName"] ?? null)]);
  }
  if (count($tail) === 2 && $tail[1] === "preferences") account_preferences_route($pdo);
  respond_error(404, "not_found");
}

function handle_community(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = current_user($pdo);
  if (($tail[1] ?? "") !== "lists") respond_error(404, "not_found");

  if (count($tail) === 2) {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    $where = "l.visibility = 'public'";
    $params = [];
    $q = trim((string)($_GET["q"] ?? ""));
    if ($q !== "") {
      $like = "%" . str_replace(["!", "%", "_"], ["!!", "!%", "!_"], mb_substr($q, 0, 80)) . "%";
      $where .= " AND (l.name LIKE :q1 ESCAPE '!' OR l.description LIKE :q2 ESCAPE '!' OR u.display_name LIKE :q3 ESCAPE '!')";
      $params += [":q1" => $like, ":q2" => $like, ":q3" => $like];
    }
    $type = (string)($_GET["type"] ?? "");
    if ($type === "module") $where .= " AND l.module IS NOT NULL AND l.module <> '' AND l.place_kind IS NULL";
    elseif ($type === "place") $where .= " AND l.place_kind IS NOT NULL";
    elseif ($type === "list") $where .= " AND (l.module IS NULL OR l.module = '')";
    elseif ($type !== "") respond_error(400, "invalid_type", ["allowed" => ["module", "place", "list"]]);
    $placeKind = (string)($_GET["kind"] ?? "");
    if ($placeKind !== "") {
      if (!in_array($placeKind, PLACE_KINDS, true)) respond_error(400, "invalid_kind", ["allowed" => PLACE_KINDS]);
      $where .= " AND l.place_kind = :place_kind";
      $params[":place_kind"] = $placeKind;
    }
    $length = (string)($_GET["length"] ?? "");
    if ($length !== "") {
      if (!in_array($length, MODULE_LENGTHS, true)) respond_error(400, "invalid_length", ["allowed" => MODULE_LENGTHS]);
      // The card is our own JSON: a quoted key can't appear inside a string value (quotes there are escaped).
      $where .= " AND l.module IS NOT NULL AND l.module <> '' AND l.module_card LIKE :length";
      $params[":length"] = '%"length":"' . $length . '"%';
    }
    // Modules their authors say were made without AI.
    if (($_GET["ai"] ?? "") === "none") $where .= " AND l.module IS NOT NULL AND l.module <> '' AND l.module_card LIKE '%\"aiUse\":\"none\"%'";
    // Hide modules their authors flag as mature.
    if (($_GET["mature"] ?? "") === "hide") $where .= " AND (l.module_card IS NULL OR l.module_card NOT LIKE '%\"mature\":true%')";
    // Empty lists (nothing others can see) aren't worth browsing; a module of files alone (a PDF, maps) is.
    $where .= " AND (l.place_kind IS NOT NULL OR l.module_card LIKE '%\"places\":[%' OR EXISTS (SELECT 1 FROM " . MODULE_FILES_TABLE . " mf WHERE mf.list_id = l.id AND mf.status = 'ready' AND l.module IS NOT NULL AND l.module <> '')"
      . " OR EXISTS (SELECT 1 FROM " . NPC_LIST_ITEMS_TABLE . " vi JOIN npcs vn ON vn.id = vi.npc_id WHERE vi.list_id = l.id AND " . content_member_shared_sql("vn", "l") . ")"
      . " OR EXISTS (SELECT 1 FROM " . NPC_LIST_HOMEBREW_TABLE . " vh JOIN homebrew vhb ON vhb.id = vh.homebrew_id WHERE vh.list_id = l.id AND " . content_member_shared_sql("vhb", "l") . ")"
      . " OR EXISTS (SELECT 1 FROM " . NPC_LIST_OFFICIAL_TABLE . " vo WHERE vo.list_id = l.id))";
    $order = ($_GET["sort"] ?? "popular") === "new" ? "l.published_at DESC, l.name ASC" : "follower_count DESC, l.updated_at DESC";
    $limit = max(1, min(COMMUNITY_PAGE_MAX, (int)($_GET["limit"] ?? 50)));
    $offset = max(0, (int)($_GET["offset"] ?? 0));
    respond(200, ["items" => community_list_rows($pdo, $user, $where, $params, $order, $limit, $offset, false)]);
  }

  $list = npc_list_fetch_viewable($pdo, (string)$tail[2], $user);
  if (count($tail) === 3) {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    $rows = community_list_rows($pdo, $user, "l.id = :id", [":id" => $list["id"]], "l.id", 1, 0);
    respond(200, ["list" => $rows[0]]);
  }

  if (count($tail) === 4 && in_array($tail[3], ["versions", "changes"], true)) handle_module_public($pdo, $list, $user, $tail);
  if (count($tail) === 4 && $tail[3] === "place") handle_place_public($pdo, $list, $user);
  if (count($tail) === 4 && $tail[3] === "setting") handle_setting_public($pdo, $list, $user);
  if (count($tail) === 6 && $tail[3] === "files" && $tail[5] === "link") handle_module_file_link($pdo, $list, $user, (string)$tail[4]);

  if (count($tail) === 4 && $tail[3] === "follow") {
    $user = require_auth($pdo);
    require_csrf();
    if ($method === "PUT") {
      if (($list["visibility"] ?? "private") !== "public") respond_error(404, "list_not_found");
      if ($list["owner_user_id"] === $user["id"]) respond_error(400, "own_list", ["message" => "That's your own list."]);
      rate_limit(300, 3600, "list-follow");
      // A module with versions: the version picked ({ versionId }), else the latest.
      $versionId = module_follow_version($pdo, $list, parse_body()["versionId"] ?? null);
      $exists = $pdo->prepare("SELECT 1 FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE user_id = :uid AND list_id = :list");
      $exists->execute([":uid" => $user["id"], ":list" => $list["id"]]);
      if (!$exists->fetchColumn()) {
        $pdo->prepare("INSERT INTO " . NPC_LIST_FOLLOWS_TABLE . " (user_id, list_id, followed_at, version_id) VALUES (:uid, :list, :now, :version)")
          ->execute([":uid" => $user["id"], ":list" => $list["id"], ":now" => gmdate("c"), ":version" => $versionId]);
      } else {
        $pdo->prepare("UPDATE " . NPC_LIST_FOLLOWS_TABLE . " SET version_id = :version WHERE user_id = :uid AND list_id = :list")
          ->execute([":version" => $versionId, ":uid" => $user["id"], ":list" => $list["id"]]);
      }
    } elseif ($method === "DELETE") {
      $pdo->prepare("DELETE FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE user_id = :uid AND list_id = :list")
        ->execute([":uid" => $user["id"], ":list" => $list["id"]]);
    } else {
      respond_error(405, "method_not_allowed");
    }
    $rows = community_list_rows($pdo, $user, "l.id = :id", [":id" => $list["id"]], "l.id", 1, 0);
    respond(200, ["list" => $rows[0]]);
  }

  respond_error(404, "not_found");
}
