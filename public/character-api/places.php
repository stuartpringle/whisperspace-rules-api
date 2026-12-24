<?php

declare(strict_types=1);

// Places: stations, planets, cities, ruins ... A place is a list with a module object (modules.php) that has a
// `place` part, so it has members, files, versions, followers and moderation as a module does:
//
//   place: { kind (PLACE_KINDS), parent? (the id of the place it's inside), parentName? (kept by the server, for
//            when that one is gone or private), about? (what anyone may read), merchants? [{id, name, notes?,
//            shop, shown}] (as a campaign's), listOthers? (false: other people's places set here aren't
//            listed on its page) }
//
// A place can be inside one of yours, or a public one of someone else's: at most PLACE_DEPTH_MAX deep, never in
// a loop. Yours links up to it; nothing of theirs changes.
//
//   GET /community/lists/:id           for a place that isn't yours: what players may read (place_player_module)
//                                      with gmHidden: true; ?gm=1 for all of it (yours is whole, unless ?gm=0)
//   GET /community/lists/:id/place     { path: [{ id|null, name, kind? }] from the outermost in, inside: [{ id,
//                                      name, kind, cover?, blurb?, author, byAuthor }] }
//   GET /community/lists?type=place&kind=<kind>   browsing (community.php)

const PLACE_KINDS = ["station", "planet", "city", "town", "whisperspace", "site"];
/** How many places deep, itself included. */
const PLACE_DEPTH_MAX = 6;
const PLACE_INSIDE_MAX = 200;

function ensure_place_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  // What others see of it (its latest version, else the live one): kept by module_card_refresh.
  foreach (["place_kind" => $mysql ? "VARCHAR(20)" : "TEXT", "place_parent_id" => $mysql ? "VARCHAR(36)" : "TEXT"] as $column => $type) {
    if (!column_exists($pdo, NPC_LISTS_TABLE, $column)) $pdo->exec("ALTER TABLE " . NPC_LISTS_TABLE . " ADD COLUMN {$column} {$type} NULL");
  }
  create_index_if_missing($pdo, NPC_LISTS_TABLE, "idx_npc_lists_place_parent", "place_parent_id");
}

/** The place part of a module object as sent, cleaned; null when there's none. */
function place_clean($raw): ?array {
  if ($raw === null) return null;
  if (!is_array($raw) || array_is_list($raw)) respond_error(400, "invalid_module", ["message" => "A place must be an object."]);
  if (!in_array($raw["kind"] ?? null, PLACE_KINDS, true)) respond_error(400, "invalid_module", ["message" => "A place is one of " . implode(", ", PLACE_KINDS) . "."]);
  $place = ["kind" => $raw["kind"]];
  if (is_string($raw["parent"] ?? null) && $raw["parent"] !== "") $place["parent"] = mb_substr($raw["parent"], 0, 64);
  if (($about = module_text($raw["about"] ?? null, MODULE_TEXT_MAX)) !== null) $place["about"] = $about;
  if ($merchants = campaign_items($raw["merchants"] ?? null, CAMPAIGN_LIMITS["merchants"], "campaign_clean_merchant")) $place["merchants"] = $merchants;
  if (($raw["listOthers"] ?? null) === false) $place["listOthers"] = false;
  return $place;
}

/** A place as a viewer has it: ["id", "name", "place"], or null if they can't open it or it isn't one. */
function place_for(PDO $pdo, string $listId, ?array $user): ?array {
  $found = module_for_user($pdo, $listId, $user);
  $place = $found["module"]["place"] ?? null;
  return is_array($place) ? ["id" => $listId, "name" => $found["name"], "place" => $place] : null;
}

/** The places `$place` is inside, the nearest first: [{ id|null, name, kind? }]. One that's gone or private is only its name, and ends it. */
function place_ancestors(PDO $pdo, array $place, ?array $user): array {
  $out = [];
  $seen = [];
  while (isset($place["parent"]) && count($out) < PLACE_DEPTH_MAX && !isset($seen[$place["parent"]])) {
    $seen[$place["parent"]] = true;
    $parent = place_for($pdo, $place["parent"], $user);
    if ($parent === null) {
      if (isset($place["parentName"])) $out[] = ["id" => null, "name" => $place["parentName"]];
      break;
    }
    $out[] = ["id" => $parent["id"], "name" => $parent["name"], "kind" => $parent["place"]["kind"]];
    $place = $parent["place"];
  }
  return $out;
}

/**
 * Checks where a place is being put, and notes the outer place's name. An outer place that was already set
 * and has since gone (deleted, made private) may stay: the place keeps its name.
 */
function place_check_parent(PDO $pdo, string $listId, array $place, ?array $previous, array $user): array {
  if (!isset($place["parent"])) return $place;
  $refuse = fn(string $message) => respond_error(400, "invalid_place", ["message" => $message]);
  if ($place["parent"] === $listId) $refuse("A place can't be inside itself.");
  $parent = place_for($pdo, $place["parent"], $user);
  if ($parent === null) {
    if (($previous["parent"] ?? null) !== $place["parent"]) $refuse("That place doesn't exist, or isn't shared.");
    if (isset($previous["parentName"])) $place["parentName"] = $previous["parentName"];
    return $place;
  }
  $above = place_ancestors($pdo, $place, $user);
  if (in_array($listId, array_column($above, "id"), true)) $refuse("{$parent["name"]} is inside this place, so this can't be inside it.");
  if (count($above) >= PLACE_DEPTH_MAX) $refuse("Places can be up to " . PLACE_DEPTH_MAX . " deep: {$parent["name"]} is too far in.");
  $place["parentName"] = $parent["name"];
  return $place;
}

/** The places directly inside one that the viewer can open: its author's, then others' (unless its author turned those off). */
function place_inside(PDO $pdo, array $list, array $place, ?array $user): array {
  $stmt = $pdo->prepare("SELECT l.id, l.name, l.place_kind, l.module_card, l.owner_user_id, u.display_name FROM " . NPC_LISTS_TABLE . " l JOIN users u ON u.id = l.owner_user_id"
    . " WHERE l.place_parent_id = :id AND l.place_kind IS NOT NULL AND (l.visibility = 'public' OR l.owner_user_id = :viewer) ORDER BY l.name LIMIT " . PLACE_INSIDE_MAX);
  $stmt->execute([":id" => $list["id"], ":viewer" => $user["id"] ?? ""]);
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $byAuthor = $row["owner_user_id"] === $list["owner_user_id"];
    if (!$byAuthor && ($place["listOthers"] ?? true) === false) continue;
    $card = json_decode((string)$row["module_card"], true) ?: [];
    $out[] = ["id" => $row["id"], "name" => $row["name"], "kind" => $row["place_kind"], "author" => $row["display_name"], "byAuthor" => $byAuthor] + array_intersect_key($card, ["cover" => 1, "blurb" => 1]);
  }
  usort($out, fn($a, $b) => $b["byAuthor"] <=> $a["byAuthor"]);
  return $out;
}

/**
 * What anyone may read of a place: what it is, its description, the lore and merchants its author shows, and the
 * players' versions of its maps (without the key). No GM text, sections, NPCs or other files.
 */
function place_player_module(array $module): array {
  $shown = fn($items) => array_values(array_filter(is_array($items) ? $items : [], fn($i) => ($i["shown"] ?? false) === true));
  $out = array_intersect_key($module, array_flip(MODULE_CARD_FIELDS));
  $out["place"] = $module["place"];
  unset($out["place"]["merchants"]);
  if ($merchants = $shown($module["place"]["merchants"] ?? null)) $out["place"]["merchants"] = $merchants;
  if ($lore = $shown($module["lore"] ?? null)) $out["lore"] = $lore;
  $maps = [];
  foreach ($module["files"] ?? [] as $file) {
    if (($file["kind"] ?? null) !== "map" || !isset($file["playerFileId"])) continue;
    $maps[] = ["id" => $file["playerFileId"], "kind" => "map", "name" => $file["title"] ?? "Map", "mime" => $file["mime"], "bytes" => 0] + (isset($file["title"]) ? ["title" => $file["title"]] : []);
  }
  if ($maps) $out["files"] = $maps;
  return $out + ["tools" => [], "sections" => []];
}

/** GET /community/lists/:id/place */
function handle_place_public(PDO $pdo, array $list, ?array $user): void {
  if ($_SERVER["REQUEST_METHOD"] !== "GET") respond_error(405, "method_not_allowed");
  $place = place_for($pdo, (string)$list["id"], $user);
  if ($place === null) respond_error(404, "not_a_place");
  respond(200, ["path" => array_reverse(place_ancestors($pdo, $place["place"], $user)), "inside" => place_inside($pdo, $list, $place["place"], $user)]);
}
