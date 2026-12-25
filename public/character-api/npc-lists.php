<?php

declare(strict_types=1);

// NPC lists: a user's own groupings of NPCs ("Rust Market crew", "Campaign 2"), e.g. one per
// campaign, so The Transcribinator can be pointed at a campaign's list. A list is private to its
// owner unless made public (community.php) and can hold any NPC the owner can see (their own, official and community ones). Deleting
// a list leaves its NPCs alone; deleting an NPC takes it out of every list. An NPC can be in any
// number of lists, and lists have no size cap (creating lists is rate limited). Included from index.php.
//
//   GET    /npc-lists[?npc=<id>]        the user's lists (with ?npc, whether each holds that NPC),
//                                        plus "following": public lists they follow (community.php)
//   POST   /npc-lists                   { name, description?, visibility? }
//   PUT    /npc-lists/:id               { name?, description?, visibility? }  (public needs a display name)
//   DELETE /npc-lists/:id
//   PUT    /npc-lists/:id/npcs/:npcId   add an NPC
//   DELETE /npc-lists/:id/npcs/:npcId   remove it
//   POST   /npc-lists/:id/npcs           { add?: [ids], remove?: [ids] }  (bulk; up to 500 ids)
//   GET    /npcs?list=<id>              (npcs.php) the list's NPCs
// Lists hold homebrew too (gear and feats, homebrew.php), any entry the owner can see:
//   GET    /npc-lists?homebrew=<id>     whether each of the user's lists holds that entry
//   PUT    /npc-lists/:id/homebrew/:homebrewId   add it
//   DELETE /npc-lists/:id/homebrew/:homebrewId   remove it
//   GET    /homebrew?list=<id>          (homebrew.php) the list's homebrew
// And official rules entries (official gear, feats, loot tables), by key "<kind>:<id>" (the rules
// data's id; OFFICIAL_ITEM_KEY), any list may hold; lists carry `official` (the keys, the viewer's
// version for a module others follow), module sections use them as {type: "official", id: key}:
//   GET    /npc-lists?official=<key>    whether each of the user's lists holds it
//   PUT    /npc-lists/:id/official/:key add it (up to NPC_LIST_OFFICIAL_MAX)
//   DELETE /npc-lists/:id/official/:key take it out

const NPC_LISTS_TABLE = "npc_lists";
const NPC_LIST_ITEMS_TABLE = "npc_list_items";
const NPC_LIST_HOMEBREW_TABLE = "npc_list_homebrew";
/** Official rules entries in a list, by key "<kind>:<id>" (OFFICIAL_ITEM_KEY): they live in the rules data, not as rows. */
const NPC_LIST_OFFICIAL_TABLE = "npc_list_official";
const NPC_LIST_OFFICIAL_MAX = 500;
const OFFICIAL_ITEM_KEY = '/^(weapon|armour|item|cyberware|narcotic|rig|software|feat|nanomancy|empathy|loottable):[A-Za-z0-9_.-]{1,80}$/';
const NPC_LIST_BULK_MAX = 500;
const NPC_LIST_NAME_MAX = 80;
const NPC_LIST_DESCRIPTION_MAX = 500;

function ensure_npc_list_tables(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(255)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $q = fn(string $t) => $mysql ? "`{$t}`" : $t;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(NPC_LISTS_TABLE)} (
  id {$key} PRIMARY KEY,
  owner_user_id {$key} NOT NULL,
  name {$short} NOT NULL,
  description TEXT NULL,
  created_at {$time} NOT NULL,
  updated_at {$time} NOT NULL
)
SQL
  );
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(NPC_LIST_ITEMS_TABLE)} (
  list_id {$key} NOT NULL,
  npc_id {$key} NOT NULL,
  added_at {$time} NOT NULL,
  PRIMARY KEY (list_id, npc_id)
)
SQL
  );
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(NPC_LIST_HOMEBREW_TABLE)} (
  list_id {$key} NOT NULL,
  homebrew_id {$key} NOT NULL,
  added_at {$time} NOT NULL,
  PRIMARY KEY (list_id, homebrew_id)
)
SQL
  );
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(NPC_LIST_OFFICIAL_TABLE)} (
  list_id {$key} NOT NULL,
  item_key {$short} NOT NULL,
  added_at {$time} NOT NULL,
  PRIMARY KEY (list_id, item_key)
)
SQL
  );
  create_index_if_missing($pdo, NPC_LIST_HOMEBREW_TABLE, "idx_npc_list_homebrew_item", "homebrew_id");
  create_index_if_missing($pdo, NPC_LISTS_TABLE, "idx_npc_lists_owner", "owner_user_id");
  create_index_if_missing($pdo, NPC_LIST_ITEMS_TABLE, "idx_npc_list_items_npc", "npc_id");
}

/** SQL condition: the NPC aliased `n`, in the list aliased `l`, is one the viewer (:uid) can see. */
function npc_list_visible_sql(bool $isAdmin): string {
  return $isAdmin ? "1 = 1" : "(n.owner_user_id = :uid OR " . content_member_shared_sql("n", "l") . ")";
}

/** The user's list, or a 404 (other users' lists look missing). */
function npc_list_fetch_owned(PDO $pdo, string $listId, string $userId): array {
  $stmt = $pdo->prepare("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE id = :id AND owner_user_id = :uid");
  $stmt->execute([":id" => $listId, ":uid" => $userId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) respond_error(404, "list_not_found");
  return $row;
}

/**
 * The user's lists, each with how many NPCs and homebrew entries it holds (that they can still
 * see). $contains = ["npc" => id], ["homebrew" => id] or ["official" => key] adds whether each list holds that one.
 */
function npc_lists_for_user(PDO $pdo, array $user, ?array $contains = null): array {
  $isAdmin = (bool)($user["is_admin"] ?? false);
  $visible = npc_list_visible_sql($isAdmin);
  $visibleHomebrew = $isAdmin ? "1 = 1" : "(hb.owner_user_id = :uid2 OR hb.visibility IN ('public', 'official'))";
  $sql = "SELECT l.*, (SELECT COUNT(*) FROM " . NPC_LIST_ITEMS_TABLE . " i JOIN npcs n ON n.id = i.npc_id WHERE i.list_id = l.id AND {$visible}) AS npc_count"
    . ", (SELECT COUNT(*) FROM " . NPC_LIST_HOMEBREW_TABLE . " li JOIN homebrew hb ON hb.id = li.homebrew_id WHERE li.list_id = l.id AND {$visibleHomebrew}) AS homebrew_count"
    // Members others can't see (the owner's private NPCs and homebrew), so a public list can say so.
    . ", (SELECT COUNT(*) FROM " . NPC_LIST_ITEMS_TABLE . " h JOIN npcs hn ON hn.id = h.npc_id WHERE h.list_id = l.id AND NOT " . content_member_shared_sql("hn", "l") . ")"
    . " + (SELECT COUNT(*) FROM " . NPC_LIST_HOMEBREW_TABLE . " hh JOIN homebrew hhb ON hhb.id = hh.homebrew_id WHERE hh.list_id = l.id AND NOT " . content_member_shared_sql("hhb", "l") . ") AS hidden_count"
    . ", (SELECT COUNT(*) FROM " . NPC_LIST_FOLLOWS_TABLE . " f WHERE f.list_id = l.id) AS follower_count";
  // Native prepares (MySQL): each placeholder once, and none unused.
  $params = [":owner" => $user["id"]];
  if (!$isAdmin) $params += [":uid" => $user["id"], ":uid2" => $user["id"]];
  if (isset($contains["npc"])) {
    $sql .= ", (SELECT COUNT(*) FROM " . NPC_LIST_ITEMS_TABLE . " c WHERE c.list_id = l.id AND c.npc_id = :npc) AS has_item";
    $params[":npc"] = $contains["npc"];
  } elseif (isset($contains["homebrew"])) {
    $sql .= ", (SELECT COUNT(*) FROM " . NPC_LIST_HOMEBREW_TABLE . " c WHERE c.list_id = l.id AND c.homebrew_id = :homebrew) AS has_item";
    $params[":homebrew"] = $contains["homebrew"];
  } elseif (isset($contains["official"])) {
    $sql .= ", (SELECT COUNT(*) FROM " . NPC_LIST_OFFICIAL_TABLE . " c WHERE c.list_id = l.id AND c.item_key = :official) AS has_item";
    $params[":official"] = $contains["official"];
  }
  $sql .= " FROM " . NPC_LISTS_TABLE . " l WHERE l.owner_user_id = :owner ORDER BY l.name ASC";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  return array_map(function (array $row) use ($contains, $pdo, $user) {
    $item = [
      "id" => $row["id"],
      "name" => $row["name"],
      "description" => $row["description"],
      "count" => (int)$row["npc_count"],
      "homebrewCount" => (int)$row["homebrew_count"],
      "visibility" => $row["visibility"] ?? "private",
      "hiddenCount" => (int)$row["hidden_count"],
      "followers" => (int)$row["follower_count"],
      "hidden" => !empty($row["hidden_at"]),
      "createdAt" => $row["created_at"],
      "updatedAt" => $row["updated_at"],
    ] + module_list_fields($pdo, $row, $user);
    if ($contains !== null) $item["contains"] = (int)$row["has_item"] > 0;
    return $item;
  }, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

/** Rows of the NPCs in a list that the viewer can see (the caller checked they may read the list). */
function npc_list_member_rows(PDO $pdo, string $listId, ?array $user): array {
  $visible = $user ? npc_list_visible_sql((bool)($user["is_admin"] ?? false)) : content_member_shared_sql("n", "l");
  $stmt = $pdo->prepare("SELECT n.* FROM npcs n JOIN " . NPC_LIST_ITEMS_TABLE . " i ON i.npc_id = n.id JOIN " . NPC_LISTS_TABLE . " l ON l.id = i.list_id WHERE i.list_id = :list AND {$visible} ORDER BY n.tier ASC, n.name ASC");
  $params = [":list" => $listId];
  if ($user && !($user["is_admin"] ?? false)) $params[":uid"] = $user["id"];
  $stmt->execute($params);
  return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Adds an NPC to a list (fine if it's there already); true when it was added. */
function npc_list_add(PDO $pdo, string $listId, string $npcId): bool {
  $exists = $pdo->prepare("SELECT 1 FROM " . NPC_LIST_ITEMS_TABLE . " WHERE list_id = :list AND npc_id = :npc");
  $exists->execute([":list" => $listId, ":npc" => $npcId]);
  if ($exists->fetchColumn()) return false;
  $pdo->prepare("INSERT INTO " . NPC_LIST_ITEMS_TABLE . " (list_id, npc_id, added_at) VALUES (:list, :npc, :now)")
    ->execute([":list" => $listId, ":npc" => $npcId, ":now" => gmdate("c")]);
  npc_list_touch($pdo, $listId);
  return true;
}

/** Ids from a bulk request: unique strings, at most NPC_LIST_BULK_MAX. */
function npc_list_bulk_ids($raw): array {
  if ($raw === null) return [];
  if (!is_array($raw) || !array_is_list($raw)) respond_error(400, "invalid_ids", ["message" => "add/remove must be lists of NPC ids."]);
  $ids = array_values(array_unique(array_filter($raw, fn($id) => is_string($id) && $id !== "")));
  if (count($ids) > NPC_LIST_BULK_MAX) respond_error(400, "too_many_ids", ["max" => NPC_LIST_BULK_MAX]);
  return $ids;
}

function npc_list_touch(PDO $pdo, string $listId): void {
  $pdo->prepare("UPDATE " . NPC_LISTS_TABLE . " SET updated_at = :now WHERE id = :id")->execute([":now" => gmdate("c"), ":id" => $listId]);
}

/** Adds a homebrew entry to a list (fine if it's there already). */
function npc_list_add_homebrew(PDO $pdo, string $listId, string $homebrewId): void {
  $exists = $pdo->prepare("SELECT 1 FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE list_id = :list AND homebrew_id = :hb");
  $exists->execute([":list" => $listId, ":hb" => $homebrewId]);
  if ($exists->fetchColumn()) return;
  $pdo->prepare("INSERT INTO " . NPC_LIST_HOMEBREW_TABLE . " (list_id, homebrew_id, added_at) VALUES (:list, :hb, :now)")
    ->execute([":list" => $listId, ":hb" => $homebrewId, ":now" => gmdate("c")]);
  npc_list_touch($pdo, $listId);
}

/**
 * Deletes a list or module with its versions, memberships, follows, files and map jobs; media its
 * module and versions referred to (covers, version copies of pictures) goes unless something else uses it.
 * The NPCs and homebrew in it stay.
 */
function npc_list_delete(PDO $pdo, array $list): void {
  $media = homebrew_media_files(["data" => (string)($list["module"] ?? "")]);
  $snaps = $pdo->prepare("SELECT snapshot FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE list_id = :id");
  $snaps->execute([":id" => $list["id"]]);
  foreach ($snaps->fetchAll(PDO::FETCH_COLUMN) ?: [] as $snapshot) $media = array_merge($media, homebrew_media_files(["data" => (string)$snapshot]));
  $pdo->prepare("DELETE FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE list_id = :id")->execute([":id" => $list["id"]]);
  $pdo->prepare("DELETE FROM " . NPC_LIST_ITEMS_TABLE . " WHERE list_id = :id")->execute([":id" => $list["id"]]);
  $pdo->prepare("DELETE FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE list_id = :id")->execute([":id" => $list["id"]]);
  $pdo->prepare("DELETE FROM " . NPC_LIST_OFFICIAL_TABLE . " WHERE list_id = :id")->execute([":id" => $list["id"]]);
  npc_list_forget_follows($pdo, $list["id"]);
  product_forget($pdo, (string)$list["id"]);
  module_files_sweep($pdo, $list["id"], true);
  $pdo->prepare("DELETE FROM " . MODULE_MAP_JOBS_TABLE . " WHERE list_id = :id")->execute([":id" => $list["id"]]);
  $pdo->prepare("DELETE FROM " . NPC_LISTS_TABLE . " WHERE id = :id")->execute([":id" => $list["id"]]);
  npc_cleanup_media($pdo, $media);
}

/**
 * A private copy of one of your lists or modules to start another from: its name with " (copy)",
 * the same NPCs and homebrew (the entries themselves, not copies), the module as it is now (not its
 * versions; unpublished) and copies of the files it uses (counted against your storage). Maps our AI
 * drew stay marked as AI in the copy. Returns the new list's id.
 */
function npc_list_duplicate(PDO $pdo, array $list, array $user): string {
  // A copy of something a moderator hid would come back unhidden.
  if (!empty($list["hidden_at"])) respond_error(403, "hidden", ["message" => "A moderator hid this, so it can't be copied."]);
  rate_limit(30, 3600, "npc-list-duplicate", (string)$user["id"]);
  $refs = module_file_refs(module_decode($list["module"] ?? null));
  $files = array_filter(module_list_files($pdo, (string)$list["id"]), fn($row) => isset($refs[$row["id"]]));
  $bytes = array_sum(array_map(fn($row) => (int)$row["bytes"], $files));
  $quota = module_files_quota($pdo, (string)$user["id"]);
  if ($files && module_files_used($pdo, (string)$user["id"]) + $bytes > $quota) {
    respond_error(413, "quota_exceeded", ["quotaBytes" => $quota, "message" => "Copying its files would go over your storage. Delete some files first."]);
  }
  // New ids for the copied files; ids are UUIDs, so replacing them in the module's JSON is exact.
  $fileIds = [];
  foreach ($files as $row) $fileIds[$row["id"]] = uuid4();
  $module = isset($list["module"]) && $list["module"] !== "" ? strtr((string)$list["module"], $fileIds) : null;
  $card = isset($list["module_card"]) && $list["module_card"] !== "" ? strtr((string)$list["module_card"], $fileIds) : null;

  $id = uuid4();
  $now = gmdate("c");
  $suffix = " (copy)";
  $name = mb_substr((string)$list["name"], 0, NPC_LIST_NAME_MAX - mb_strlen($suffix)) . $suffix;
  $pdo->prepare("INSERT INTO " . NPC_LISTS_TABLE . " (id, owner_user_id, name, description, visibility, published_at, module, module_card, created_at, updated_at) VALUES (:id, :uid, :name, :description, 'private', NULL, :module, :card, :now, :now2)")
    ->execute([":id" => $id, ":uid" => $user["id"], ":name" => $name, ":description" => $list["description"] ?? null, ":module" => $module, ":card" => $card, ":now" => $now, ":now2" => $now]);
  $pdo->prepare("INSERT INTO " . NPC_LIST_ITEMS_TABLE . " (list_id, npc_id, added_at) SELECT :new, npc_id, added_at FROM " . NPC_LIST_ITEMS_TABLE . " WHERE list_id = :old")
    ->execute([":new" => $id, ":old" => $list["id"]]);
  $pdo->prepare("INSERT INTO " . NPC_LIST_HOMEBREW_TABLE . " (list_id, homebrew_id, added_at) SELECT :new, homebrew_id, added_at FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE list_id = :old")
    ->execute([":new" => $id, ":old" => $list["id"]]);
  $pdo->prepare("INSERT INTO " . NPC_LIST_OFFICIAL_TABLE . " (list_id, item_key, added_at) SELECT :new, item_key, added_at FROM " . NPC_LIST_OFFICIAL_TABLE . " WHERE list_id = :old")
    ->execute([":new" => $id, ":old" => $list["id"]]);

  $insertFile = $pdo->prepare("INSERT INTO " . MODULE_FILES_TABLE . " (id, list_id, user_id, name, mime, bytes, width, height, sha256, status, created_at) VALUES (:id, :list, :uid, :name, :mime, :bytes, :w, :h, :sha, 'ready', :now)");
  $insertAiJob = $pdo->prepare("INSERT INTO " . MODULE_MAP_JOBS_TABLE . " (id, list_id, title, prompt, squares, file_id, status, attempts, requested_by, not_before, created_at, updated_at, finished_at) SELECT :id, :list, title, prompt, squares, :file, 'done', attempts, requested_by, not_before, created_at, :now, finished_at FROM " . MODULE_MAP_JOBS_TABLE . " WHERE list_id = :old AND file_id = :oldfile AND status = 'done'");
  foreach ($files as $oldId => $row) {
    $copy = ["id" => $fileIds[$oldId]] + $row;
    $from = module_file_stored_path($row);
    $to = module_file_stored_path($copy);
    // A hard link shares the bytes on disk (each copy is still its own file to delete); else a copy.
    if (!@link($from, $to) && !@copy($from, $to)) {
      npc_list_delete($pdo, npc_list_fetch_owned($pdo, $id, (string)$user["id"]));
      respond_error(500, "storage_unavailable", ["message" => "Couldn't copy the module's files. Try again."]);
    }
    $insertFile->execute([":id" => $copy["id"], ":list" => $id, ":uid" => $user["id"], ":name" => $row["name"], ":mime" => $row["mime"], ":bytes" => $row["bytes"], ":w" => $row["width"], ":h" => $row["height"], ":sha" => $row["sha256"], ":now" => $now]);
    if (!empty($row["ai"])) $insertAiJob->execute([":id" => uuid4(), ":list" => $id, ":file" => $copy["id"], ":now" => $now, ":old" => $list["id"], ":oldfile" => $oldId]);
  }
  if ($module !== null) module_card_refresh($pdo, $id);
  return $id;
}

/** A list's official entries ("<kind>:<id>"), oldest first. */
function npc_list_official_keys(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT item_key FROM " . NPC_LIST_OFFICIAL_TABLE . " WHERE list_id = :id ORDER BY added_at, item_key");
  $stmt->execute([":id" => $listId]);
  return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

/** A deleted homebrew entry leaves every list. */
function npc_lists_forget_homebrew(PDO $pdo, string $homebrewId): void {
  $pdo->prepare("DELETE FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE homebrew_id = :hb")->execute([":hb" => $homebrewId]);
}

/** A deleted NPC leaves every list. */
function npc_lists_forget_npc(PDO $pdo, string $npcId): void {
  $pdo->prepare("DELETE FROM " . NPC_LIST_ITEMS_TABLE . " WHERE npc_id = :npc")->execute([":npc" => $npcId]);
}

/**
 * The list id a request names, checked to be the user's own, or null when none was given.
 * Used by the AI generate request and the integration API.
 */
function npc_list_id_from($raw, PDO $pdo, string $userId): ?string {
  if ($raw === null || $raw === "") return null;
  if (!is_string($raw)) respond_error(400, "invalid_list_id");
  return npc_list_fetch_owned($pdo, $raw, $userId)["id"];
}

/** { name, description } from a request body, bounded. With $partial, missing keys are left out. */
function npc_list_fields(array $body, bool $partial): array {
  $out = [];
  if (!$partial || array_key_exists("name", $body)) {
    $name = mb_substr(trim((string)($body["name"] ?? "")), 0, NPC_LIST_NAME_MAX);
    if ($name === "") respond_error(400, "name_required");
    $out["name"] = $name;
  }
  if (!$partial || array_key_exists("description", $body)) {
    $description = mb_substr(trim((string)($body["description"] ?? "")), 0, NPC_LIST_DESCRIPTION_MAX);
    $out["description"] = $description === "" ? null : $description;
  }
  if (array_key_exists("visibility", $body)) {
    $visibility = $body["visibility"];
    if (!in_array($visibility, NPC_LIST_VISIBILITIES, true)) respond_error(400, "invalid_visibility", ["allowed" => NPC_LIST_VISIBILITIES]);
    $out["visibility"] = $visibility;
  } elseif (!$partial) {
    $out["visibility"] = "private";
  }
  return $out;
}

function npc_list_respond(PDO $pdo, int $code, array $user, string $listId): void {
  foreach (npc_lists_for_user($pdo, $user) as $item) {
    if ($item["id"] === $listId) respond($code, ["list" => $item]);
  }
  respond_error(404, "list_not_found");
}

function handle_npc_lists(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = require_auth($pdo);
  if ($method !== "GET") require_csrf();

  if (count($tail) === 1) {
    if ($method === "GET") {
      $contains = isset($_GET["npc"]) ? ["npc" => (string)$_GET["npc"]] : (isset($_GET["homebrew"]) ? ["homebrew" => (string)$_GET["homebrew"]] : (isset($_GET["official"]) ? ["official" => (string)$_GET["official"]] : null));
      respond(200, ["items" => npc_lists_for_user($pdo, $user, $contains), "following" => npc_lists_followed($pdo, $user)]);
    }
    if ($method === "POST") {
      rate_limit(60, 3600, "npc-list-create");
      $fields = npc_list_fields(parse_body(), false);
      if ($fields["visibility"] === "public") require_can_share($user);
      $now = gmdate("c");
      $id = uuid4();
      $pdo->prepare("INSERT INTO " . NPC_LISTS_TABLE . " (id, owner_user_id, name, description, visibility, published_at, created_at, updated_at) VALUES (:id, :uid, :name, :description, :visibility, :published, :now, :now2)")
        ->execute([":id" => $id, ":uid" => $user["id"], ":name" => $fields["name"], ":description" => $fields["description"], ":visibility" => $fields["visibility"], ":published" => $fields["visibility"] === "public" ? $now : null, ":now" => $now, ":now2" => $now]);
      npc_list_respond($pdo, 201, $user, $id);
    }
    respond_error(405, "method_not_allowed");
  }

  $list = npc_list_fetch_owned($pdo, (string)$tail[1], $user["id"]);

  if (count($tail) === 2) {
    if ($method === "GET") npc_list_respond($pdo, 200, $user, $list["id"]);
    if ($method === "PUT") {
      $fields = npc_list_fields(parse_body(), true);
      if (($fields["visibility"] ?? null) === "private" && ($list["visibility"] ?? "private") === "public") product_require_unheld($pdo, $list);
      if (($fields["visibility"] ?? null) === "public" && ($list["visibility"] ?? "private") !== "public") {
        require_can_share($user);
        content_require_shareable($list, "public", $user, false);
        if (empty($list["published_at"])) $fields["published_at"] = gmdate("c");
      }
      if ($fields) {
        $sets = implode(", ", array_map(fn($k) => "{$k} = :{$k}", array_keys($fields)));
        $params = [":id" => $list["id"], ":now" => gmdate("c")];
        foreach ($fields as $k => $v) $params[":{$k}"] = $v;
        $pdo->prepare("UPDATE " . NPC_LISTS_TABLE . " SET {$sets}, updated_at = :now WHERE id = :id")->execute($params);
        if (!empty($list["place_kind"]) && array_intersect_key($fields, ["name" => 1, "visibility" => 1])) place_name_refresh($pdo, $list["id"]);
      }
      npc_list_respond($pdo, 200, $user, $list["id"]);
    }
    if ($method === "DELETE") {
      product_require_unheld($pdo, $list);
      npc_list_delete($pdo, $list);
      if (!empty($list["place_kind"])) place_name_refresh($pdo, $list["id"]);
      respond(200, ["ok" => true]);
    }
    respond_error(405, "method_not_allowed");
  }

  if (count($tail) === 3 && $tail[2] === "duplicate") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    npc_list_respond($pdo, 201, $user, npc_list_duplicate($pdo, $list, $user));
  }

  // Modules (modules.php): the module object and its versions.
  if (count($tail) === 3 && in_array($tail[2], ["module", "versions", "changes"], true)) handle_module_owner($pdo, $list, $user, $tail);
  if (count($tail) === 4 && $tail[2] === "versions") handle_module_owner($pdo, $list, $user, $tail);
  if (count($tail) >= 3 && count($tail) <= 5 && $tail[2] === "files") handle_module_files_owner($pdo, $list, $user, $tail);
  // AI maps: admins, signed in (not the integration key).
  if (count($tail) >= 3 && count($tail) <= 4 && $tail[2] === "map-jobs") handle_module_map_jobs_owner($pdo, $list, $user, $tail, false);

  if (count($tail) >= 3 && in_array($tail[2], ["product", "holders", "codes"], true)) handle_product_owner($pdo, $list, $user, $tail);

  // Bulk: { add: [ids], remove: [ids] }. NPCs the user can't see are skipped.
  if (count($tail) === 3 && $tail[2] === "npcs") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    $body = parse_body();
    $add = npc_list_bulk_ids($body["add"] ?? null);
    $remove = npc_list_bulk_ids($body["remove"] ?? null);
    $added = 0;
    $skipped = [];
    $rows = [];
    foreach ($add as $npcId) {
      $row = npc_fetch_row($pdo, $npcId);
      if (!$row || !content_can_view($row, $user, false)) $skipped[] = $npcId;
      else $rows[] = $row;
    }
    foreach ($rows as $row) list_require_ai_free_addition($pdo, $list, "npc", $row);
    $pdo->beginTransaction();
    foreach ($rows as $row) {
      if (npc_list_add($pdo, $list["id"], $row["id"])) $added++;
    }
    $removed = 0;
    $delete = $pdo->prepare("DELETE FROM " . NPC_LIST_ITEMS_TABLE . " WHERE list_id = :list AND npc_id = :npc");
    foreach ($remove as $npcId) {
      $delete->execute([":list" => $list["id"], ":npc" => $npcId]);
      $removed += $delete->rowCount();
    }
    if ($removed) npc_list_touch($pdo, $list["id"]);
    $pdo->commit();
    foreach (npc_lists_for_user($pdo, $user) as $item) {
      if ($item["id"] === $list["id"]) respond(200, ["list" => $item, "added" => $added, "removed" => $removed, "skipped" => $skipped]);
    }
  }

  if (count($tail) === 4 && $tail[2] === "npcs") {
    $npcId = (string)$tail[3];
    if ($method === "PUT") {
      $row = npc_fetch_row($pdo, $npcId);
      if (!$row || !content_can_view($row, $user, false)) respond_error(404, "not_found");
      list_require_ai_free_addition($pdo, $list, "npc", $row);
      npc_list_add($pdo, $list["id"], $row["id"]);
      npc_list_respond($pdo, 200, $user, $list["id"]);
    }
    if ($method === "DELETE") {
      $pdo->prepare("DELETE FROM " . NPC_LIST_ITEMS_TABLE . " WHERE list_id = :list AND npc_id = :npc")
        ->execute([":list" => $list["id"], ":npc" => $npcId]);
      npc_list_touch($pdo, $list["id"]);
      npc_list_respond($pdo, 200, $user, $list["id"]);
    }
    respond_error(405, "method_not_allowed");
  }

  // Official rules entries (weapons, armour, items, feats ...): PUT adds, DELETE takes out. The key
  // isn't checked against the rules data (it changes); clients show one they can't find as missing.
  if (count($tail) === 4 && $tail[2] === "official") {
    $key = rawurldecode((string)$tail[3]);
    if (!preg_match(OFFICIAL_ITEM_KEY, $key)) respond_error(400, "invalid_official_key", ["message" => "An official entry is <kind>:<id>, as the rules data names it."]);
    if ($method === "PUT") {
      $exists = $pdo->prepare("SELECT 1 FROM " . NPC_LIST_OFFICIAL_TABLE . " WHERE list_id = :list AND item_key = :key");
      $exists->execute([":list" => $list["id"], ":key" => $key]);
      if (!$exists->fetchColumn()) {
        $count = $pdo->prepare("SELECT COUNT(*) FROM " . NPC_LIST_OFFICIAL_TABLE . " WHERE list_id = :list");
        $count->execute([":list" => $list["id"]]);
        if ((int)$count->fetchColumn() >= NPC_LIST_OFFICIAL_MAX) respond_error(409, "list_full", ["message" => "Up to " . NPC_LIST_OFFICIAL_MAX . " official entries in a list."]);
        $pdo->prepare("INSERT INTO " . NPC_LIST_OFFICIAL_TABLE . " (list_id, item_key, added_at) VALUES (:list, :key, :now)")
          ->execute([":list" => $list["id"], ":key" => $key, ":now" => gmdate("c")]);
        npc_list_touch($pdo, $list["id"]);
      }
      npc_list_respond($pdo, 200, $user, $list["id"]);
    }
    if ($method === "DELETE") {
      $pdo->prepare("DELETE FROM " . NPC_LIST_OFFICIAL_TABLE . " WHERE list_id = :list AND item_key = :key")->execute([":list" => $list["id"], ":key" => $key]);
      npc_list_touch($pdo, $list["id"]);
      npc_list_respond($pdo, 200, $user, $list["id"]);
    }
    respond_error(405, "method_not_allowed");
  }

  if (count($tail) === 4 && $tail[2] === "homebrew") {
    $homebrewId = (string)$tail[3];
    if ($method === "PUT") {
      $row = homebrew_fetch_row($pdo, $homebrewId);
      if (!$row || !content_can_view($row, $user, false)) respond_error(404, "not_found");
      list_require_ai_free_addition($pdo, $list, "homebrew", $row);
      npc_list_add_homebrew($pdo, $list["id"], $row["id"]);
      npc_list_respond($pdo, 200, $user, $list["id"]);
    }
    if ($method === "DELETE") {
      $pdo->prepare("DELETE FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE list_id = :list AND homebrew_id = :hb")
        ->execute([":list" => $list["id"], ":hb" => $homebrewId]);
      npc_list_touch($pdo, $list["id"]);
      npc_list_respond($pdo, 200, $user, $list["id"]);
    }
    respond_error(405, "method_not_allowed");
  }

  respond_error(404, "not_found");
}
