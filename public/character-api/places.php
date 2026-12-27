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
//   GET /community/lists/:id/setting   { places: [{ id, name, kind, used, author, owned, version, module, official,
//                                      gmHidden? }] }: the places a module uses (used), then what those are
//                                      inside; for a place, what it's inside. Each as GET /community/lists/:id has it.
//
// A module uses places: module.places [{ id, name }], its author's own or public ones. Its sections can then
// hold their NPCs, homebrew, rules entries, files and merchants (blocks with `place`: the place's id), read
// from the place as each reader has it: nothing is copied. Its author can't publish it with a private place.
// A campaign has the places of the modules it runs, what those are inside, and ones its GMs add (campaigns.php).

const PLACE_KINDS = ["station", "planet", "city", "town", "whisperspace", "site"];
/** How many places deep, itself included. */
const PLACE_DEPTH_MAX = 6;
const PLACE_INSIDE_MAX = 200;
/** Places a module uses; places a campaign has. */
const MODULE_PLACES_MAX = 10;
const CAMPAIGN_PLACES_MAX = 30;
/** How many places a campaign can say are shown (its modules' and what they're inside, besides those added). */
const CAMPAIGN_PLACES_SHOWN_MAX = 500;
/** Writing sent with one request for the places around a module or in a campaign, in bytes; past it, what's furthest out is left out. */
const SETTING_BYTES_MAX = 4 * 1024 * 1024;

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
  static $cache = []; // (a place saved in this request isn't read through here again)
  $key = $listId . "|" . ($user["id"] ?? "");
  if (array_key_exists($key, $cache)) return $cache[$key];
  $found = module_for_user($pdo, $listId, $user);
  $place = $found["module"]["place"] ?? null;
  return $cache[$key] = is_array($place) ? ["id" => $listId, "name" => $found["name"], "place" => $place] : null;
}

/** A place without the name of the one it's inside when a moderator hid that one (its author still sees it). */
function place_without_hidden_parent(PDO $pdo, array $module): array {
  if (!isset($module["place"]["parent"])) return $module;
  $stmt = $pdo->prepare("SELECT hidden_at FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $module["place"]["parent"]]);
  if ($stmt->fetchColumn()) unset($module["place"]["parent"], $module["place"]["parentName"]);
  return $module;
}

/** After a place is renamed, shared, made private, hidden or deleted: what browsing says of the places inside it and the modules that use it. */
function place_name_refresh(PDO $pdo, string $placeId): void {
  $like = '%"' . $placeId . '"%';
  $stmt = $pdo->prepare("SELECT id FROM " . NPC_LISTS_TABLE . " WHERE id <> :self AND module IS NOT NULL AND (place_parent_id = :parent OR module LIKE :live OR id IN (SELECT list_id FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE places LIKE :noted)) LIMIT 2000");
  $stmt->execute([":self" => $placeId, ":parent" => $placeId, ":live" => $like, ":noted" => $like]);
  foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) module_card_refresh($pdo, (string)$id);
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
  // Where it already was: fine to save, whatever has happened to the places around it since.
  if ($parent !== null && ($previous["parent"] ?? null) === $place["parent"]) return ["parentName" => $parent["name"]] + $place;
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
    . " WHERE l.place_parent_id = :id AND l.place_kind IS NOT NULL AND (l.visibility = 'public' OR l.owner_user_id = :viewer)"
    . (($place["listOthers"] ?? true) === false ? " AND l.owner_user_id = :only" : "")
    . " ORDER BY CASE WHEN l.owner_user_id = :author THEN 0 ELSE 1 END, l.name LIMIT " . PLACE_INSIDE_MAX);
  $stmt->execute([":id" => $list["id"], ":viewer" => $user["id"] ?? "", ":author" => $list["owner_user_id"]] + (($place["listOthers"] ?? true) === false ? [":only" => $list["owner_user_id"]] : []));
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $byAuthor = $row["owner_user_id"] === $list["owner_user_id"];
    $card = json_decode((string)$row["module_card"], true) ?: [];
    $out[] = ["id" => $row["id"], "name" => $row["name"], "kind" => $row["place_kind"], "author" => $row["display_name"], "byAuthor" => $byAuthor] + array_intersect_key($card, ["cover" => 1, "blurb" => 1]);
  }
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

// ---- places in modules --------------------------------------------------------------------------

/**
 * The places a module uses, from what was sent: ones its author can open, named as they are now. One it
 * already used that's since gone or private stays, by its name.
 */
function module_clean_places(PDO $pdo, $raw, ?array $previous, array $user): array {
  $before = array_column($previous["places"] ?? [], "name", "id");
  $out = [];
  foreach (module_list($raw, MODULE_PLACES_MAX, "places") as $p) {
    $id = $p["id"] ?? null;
    if (!is_string($id) || isset($out[$id])) continue;
    $found = place_for($pdo, $id, $user);
    if ($found === null && !isset($before[$id])) respond_error(400, "invalid_place", ["message" => "One of the places doesn't exist, or isn't shared."]);
    $out[$id] = ["id" => $id, "name" => $found["name"] ?? $before[$id]];
  }
  return array_values($out);
}

/**
 * What a place holds, as the viewer has it, GM content and all: ids as keys, by type ("npc", "homebrew",
 * "official", "file", "merchant"). Null when they can't open it, or it isn't a place.
 */
function place_parts(PDO $pdo, string $placeId, ?array $user): ?array {
  static $cache = [];
  $key = $placeId . "|" . ($user["id"] ?? "");
  if (array_key_exists($key, $cache)) return $cache[$key];
  $found = module_for_user($pdo, $placeId, $user);
  if (!isset($found["module"]["place"])) return $cache[$key] = null;
  $list = $found["list"];
  $ids = fn(array $rows) => array_fill_keys(array_column($rows, "id"), true);
  if (($versionId = module_version_for($pdo, $list, $user)) !== null) {
    $snapshot = module_snapshot($pdo, $versionId);
    $parts = ["npc" => $ids($snapshot["npcs"] ?? []), "homebrew" => $ids($snapshot["homebrew"] ?? []), "official" => array_fill_keys($snapshot["official"] ?? [], true)];
  } elseif ($user && $list["owner_user_id"] === $user["id"]) {
    $parts = module_member_ids($pdo, $placeId);
  } else {
    $now = module_publishable($pdo, $list);
    $parts = ["npc" => $ids($now["npcs"]), "homebrew" => $ids($now["homebrew"]), "official" => array_fill_keys($now["official"], true)];
  }
  $parts["file"] = $ids($found["module"]["files"] ?? []);
  $parts["merchant"] = $ids($found["module"]["place"]["merchants"] ?? []);
  return $cache[$key] = $parts;
}

/** What a section block shows, as [type, id] in place_parts; null for text. */
function module_block_part(array $block): ?array {
  return match ($block["type"] ?? null) {
    "member" => [$block["member"]["type"] ?? "", $block["member"]["id"] ?? ""],
    "file" => ["file", $block["fileId"] ?? ""],
    "merchant" => ["merchant", $block["merchantId"] ?? ""],
    default => null,
  };
}

/** Parts of each place in `$places`, by its id; null for one the viewer can't open. */
function module_place_parts(PDO $pdo, array $places, ?array $user): array {
  $out = [];
  foreach ($places as $p) $out[$p["id"]] = place_parts($pdo, (string)$p["id"], $user);
  return $out;
}

/** The names of those of `$places` that say they have AI content, or hold something we know was made with AI. */
function places_with_ai(PDO $pdo, array $places, ?array $user): array {
  $out = [];
  foreach ($places as $p) {
    $module = module_for_user($pdo, (string)$p["id"], $user)["module"] ?? null;
    if ($module === null) continue;
    $drawn = array_filter($module["files"] ?? [], fn($f) => !empty($f["ai"]));
    if (($module["aiUse"] ?? null) === "some" || $drawn || list_ai_member_names($pdo, (string)$p["id"])) $out[] = $p["name"];
  }
  return $out;
}

/** The names of the places a module uses that others can't open. */
function module_private_places(PDO $pdo, array $module): array {
  return array_values(array_column(array_filter($module["places"] ?? [], fn($p) => place_for($pdo, (string)$p["id"], null) === null), "name"));
}

/**
 * The places around a list, each as the viewer has it: the ones a module uses (`used`), or a campaign's
 * (`$start`: ids), then what those are inside, nearest first, each once.
 */
function places_setting(PDO $pdo, array $start, ?array $user): array {
  $out = [];
  $above = [];
  foreach ($start as $id) {
    $found = place_for($pdo, (string)$id, $user);
    if ($found === null) continue;
    $out[$id] = $found + ["used" => true];
    foreach (place_ancestors($pdo, $found["place"], $user) as $p) if ($p["id"] !== null) $above[$p["id"]] = true;
  }
  foreach (array_keys($above) as $id) if (!isset($out[$id])) $out[$id] = place_for($pdo, (string)$id, $user) + ["used" => false];
  return array_values($out);
}

/** GET /community/lists/:id/setting */
function handle_setting_public(PDO $pdo, array $list, ?array $user): void {
  if ($_SERVER["REQUEST_METHOD"] !== "GET") respond_error(405, "method_not_allowed");
  $module = module_for_user($pdo, (string)$list["id"], $user)["module"] ?? null;
  if ($module === null) respond_error(404, "not_a_module");
  $own = isset($module["place"]);
  $start = $own ? array_column(array_filter(place_ancestors($pdo, $module["place"], $user), fn($p) => $p["id"] !== null), "id") : array_column($module["places"] ?? [], "id");
  $setting = places_setting($pdo, $start, $user);
  $items = [];
  $bytes = 0;
  $left = 0;
  foreach ($setting as $p) {
    // The ones it uses always; what those are inside while there's room.
    if ($bytes > SETTING_BYTES_MAX && ($own || !$p["used"])) {
      $left++;
      continue;
    }
    $row = community_list_rows($pdo, $user, "l.id = :id", [":id" => $p["id"]], "l.name", 1, 0)[0] ?? null;
    if (!$row) continue;
    $items[] = ["kind" => $p["place"]["kind"], "used" => $p["used"] && !$own] + $row;
    $bytes += strlen((string)json_encode($row["module"]));
  }
  respond(200, ["places" => $items] + ($left ? ["left" => $left] : []));
}

/**
 * The modules and places a user has: their own lists, the public ones they follow, and the places those
 * modules use. id => name.
 */
function module_lists_of(PDO $pdo, array $user): array {
  static $cache = [];
  if (isset($cache[$user["id"]])) return $cache[$user["id"]];
  $stmt = $pdo->prepare("SELECT id, name, module FROM " . NPC_LISTS_TABLE . " WHERE owner_user_id = :owner"
    . " OR (visibility = 'public' AND id IN (SELECT list_id FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE user_id = :follower))");
  $stmt->execute([":owner" => $user["id"], ":follower" => $user["id"]]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $out = array_column($rows, "name", "id");
  foreach ($rows as $row) {
    if (empty($row["module"])) continue;
    foreach (module_for_user($pdo, $row["id"], $user)["module"]["places"] ?? [] as $p) {
      if (!isset($out[$p["id"]]) && ($place = place_for($pdo, (string)$p["id"], $user)) !== null) $out[$p["id"]] = $place["name"];
    }
  }
  return $cache[$user["id"]] = $out;
}

// ---- places in campaigns ------------------------------------------------------------------------

/** A GM's list for someone else in the campaign: not once a moderator has hidden it. */
function campaign_may_read(array $list, array $viewer): bool {
  return empty($list["hidden_at"]) || $list["owner_user_id"] === ($viewer["id"] ?? null);
}

/**
 * A campaign's places, each as the GM who brought it in has it (campaign_brought_by): the ones its modules use, the ones
 * the GMs added (state.places), and what those are inside. GMs get all of each (without sections and files);
 * players only those shown, and only what players may read of them: not what else there is, by name or otherwise.
 */
function campaign_places(PDO $pdo, array $state, array $gmIds, bool $gm, array $viewer): array {
  $shown = [];
  $added = [];
  $from = []; // GM => the places they brought in
  foreach ($state["places"] ?? [] as $p) {
    $shown[$p["listId"]] = $p["shown"];
    if ($p["added"]) {
      $added[$p["listId"]] = true;
      $from[campaign_brought_by($p, $gmIds)][$p["listId"]] = true;
    }
  }
  if (!$gm && !array_filter($shown)) return [];
  $via = [];
  foreach ($state["modules"] ?? [] as $m) {
    $gmId = campaign_brought_by($m, $gmIds);
    $found = module_for_user($pdo, (string)$m["listId"], ["id" => $gmId]);
    if ($found === null || !campaign_may_read($found["list"], $viewer)) continue;
    foreach ($found["module"]["places"] ?? [] as $p) {
      $via[$p["id"]] ??= $found["name"];
      $from[$gmId][$p["id"]] = true;
    }
  }
  $out = [];
  $bytes = 0;
  foreach ($from as $gmId => $theirs) {
    foreach (places_setting($pdo, array_keys($theirs), ["id" => (string)$gmId]) as $p) {
      if (isset($out[$p["id"]]) || (!$gm && !($shown[$p["id"]] ?? false))) continue;
      $found = module_for_user($pdo, $p["id"], ["id" => (string)$gmId]);
      if ($found === null || !campaign_may_read($found["list"], $viewer)) continue;
      $module = place_without_hidden_parent($pdo, $found["module"]);
      $read = $gm ? $module : place_player_module($module);
      $lore = $read["lore"] ?? [];
      $bytes += strlen((string)json_encode($lore));
      $out[$p["id"]] = ["listId" => $p["id"], "name" => $p["name"], "shown" => $shown[$p["id"]] ?? false, "added" => isset($added[$p["id"]])]
        + ($gm && isset($via[$p["id"]]) ? ["from" => $via[$p["id"]]] : [])
        + ["place" => $read["place"], "lore" => $bytes > SETTING_BYTES_MAX ? [] : $lore]
        + array_intersect_key($read, ["cover" => 1, "blurb" => 1] + ($gm ? ["synopsis" => 1] : []));
    }
  }
  // Players hear where a place is only when they've been shown that place too.
  if (!$gm) foreach ($out as $id => $p) if (!isset($out[$p["place"]["parent"] ?? ""])) unset($out[$id]["place"]["parent"], $out[$id]["place"]["parentName"]);
  $order = array_flip(array_merge(array_keys($added), array_keys($via)));
  uasort($out, fn($a, $b) => ($order[$a["listId"]] ?? 999) <=> ($order[$b["listId"]] ?? 999));
  return array_values($out);
}
