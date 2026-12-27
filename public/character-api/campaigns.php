<?php

declare(strict_types=1);

// Campaigns: a GM's long-running game. The table is a list of seats: a player who joined with the
// invite code (an account) or one the GM added who never signs in, each with a character (their
// own, or one of the GM's: a pregen) and, once the GM links them, their Owlbear player. The
// campaign keeps the table's long-term progress (modules being run: sections done, clues found,
// where play is; quests; the session log and milestones; faction standing; GM notes) and what was
// shown to the players at the table (handouts, clues, portraits shown in the VTT). Live play state
// (clocks, the round) stays in the VTT room. Players see the campaign without the GM's notes,
// module progress or anything not shown to them.
//
//   GET    /campaigns                         { items: [{ id, name, description, role, players, updatedAt }] }
//   POST   /campaigns                         { name, description? }                          201 { campaign }
//   GET    /campaigns/:id                     { campaign } (a player's view for players)
//   PUT    /campaigns/:id                     { name?, description?, state?, revision? }       GM; 409 { campaign } when revision is stale.
//                                             Seats and shown items aren't changed here (their own routes below).
//   POST   /campaigns/:id/progress            { listId, found?: {add?, remove?}, sectionsDone?: {add?, remove?}, current? }
//                                             GM; merged on the server (no revision), so a VTT and the builder can both write
//   POST   /campaigns/:id/shown               { kind: handout|portrait|clue, title, text?, imageUrl?, listId?, to?: [VTT player id] }  GM
//   DELETE /campaigns/:id/shown/:itemId       GM
//   POST   /campaigns/:id/seats               { name }: a player who doesn't sign in                         GM
//   PUT    /campaigns/:id/seats/:seatId       { name?, obr?: { id, name } | null, characterId? | null }        GM
//                                             (a character of the seat's player or of the GM)
//   DELETE /campaigns/:id/seats/:seatId       GM (a seat with an account: that player leaves the campaign)
//   POST   /campaigns/:id/invite              new invite code { code }; DELETE turns invites off            GM
//   GET    /campaigns/join?code=              { campaign: { name, gm }, seats: [{ id, name }] }: open seats to take
//   POST   /campaigns/join                    { code, seatId? }: takes an open seat, or a new one      { campaign }
//   PUT    /campaigns/:id/character           { characterId } (your own) | { pregenId } (copied to your characters) | { characterId: null }  player
//   DELETE /campaigns/:id/members/:userId     GM removes a player (their seat stays, open), the owner removes a co-GM, or anyone leaves
//   PUT    /campaigns/:id/members/:userId     { role: gm|player }: owner makes a member a co-GM (their seat opens) or a player again (a new seat)
//   POST   /campaigns/:id/transfer            { userId }: owner hands the campaign to a co-GM (and stays on as a co-GM)
//   POST   /campaigns/:id/party               any member: { op: credits, add } | { op: add, items, credits?, from? } | { op: quantity, itemId, quantity }
//                                             | { op: take, itemIds, credits?, to? } | { op: ship, ship: { name, notes? } | null }   { party, taken? }
//   PUT    /campaigns/:id/downtime            { open?, visibility?: private|table, note?, clearDone? }  GM
//   POST   /campaigns/:id/downtime/actions    { text, seatId? }: a player for their seat while downtime is open; a GM for any seat
//   PUT    /campaigns/:id/downtime/actions/:actionId   a player: { text } of their own unanswered one; a GM: { text?, result?, done?, resultShown? }
//   DELETE /campaigns/:id/downtime/actions/:actionId   a player: their own unanswered one; a GM: any
//   GET    /campaigns/:id/journal             { items }: your entries and the ones others shared with the table
//   POST   /campaigns/:id/journal             { title, text, shared }  201 { entry }; PUT/DELETE /journal/:entryId: the author (a GM may delete shared ones)
//   GET|PUT /campaigns/:id/transcribinator, GET /campaigns/:id/recaps   the Transcribinator's recaps (transcribinator.php)
//   DELETE /campaigns/:id                     owner
//
// GMs: the owner and up to 5 co-GMs (members with role gm). Co-GMs do everything the owner does but
// delete the campaign, hand it on and choose who's a GM; their characters count as the GM's
// (pregens, characters held for seats). Seats follow the owner's limit.
//
// state (cleaned by campaign_clean_state): {
//   modules: [{ listId, sectionsDone: [id], found: [clue id], current?: section id }],
//   quests: [{ id, title, notes?, status: open|done|failed, shown }],
//   log: [{ id, kind: session|milestone, date (YYYY-MM-DD), title, text?, shown }],
//   factions: [{ id, name, standing -3..3, notes?, shown }],
//   seats: [{ id, name, userId?, characterId?, pregenId?, obr?: { id, name } }],
//   characterRule: own|pregens|either (what players may pick), pregens: [GM's character id],
//   shown: [{ id, kind, title, text?, imageUrl?, listId?, to?: [VTT player id], at }] (newest last),
//   notes? (GM only),
//   party: { credits, items: [loot item: { id, kind, ref?, gearType?, name, quantity?, ammo?, durability?, effect?, homebrew? }],
//            ship?: { name, notes? }, history: [{ at, by, text }] } (everyone; its own route),
//   downtime: { open, visibility: private|table, note?, actions: [{ id, seatId, text, result?, done, resultShown }] }
//             (players: their seat's, everyone's actions in table mode, and answers shown to everyone; its own routes),
//   merchants: [{ id, name, notes?, shop: { mode, pricePercent, sellPercent, hiddenCategories, hiddenItems, maxCost, stock? }, shown }],
//   lore: [{ id, name, text?, shown }] }
//   places: [{ listId, shown, added }] (added: by a GM; else one of its modules', or what those are inside)
// A campaign also comes with places (places.php campaign_places): the places it's set in, and moduleLore: [{ listId, name, lore }], the lore of the modules it runs (modules.php):
// all of it for GMs, the shown entries for players.
// Journal entries are rows of their own (campaign_journal): private to the author, or shared with the table.
//
// Seats: 12 a campaign, 48 when the GM has paid for anything (supporters.php).

const CAMPAIGNS_TABLE = "campaigns";
const CAMPAIGN_MEMBERS_TABLE = "campaign_members";
const CAMPAIGN_JOURNAL_TABLE = "campaign_journal";
const CAMPAIGN_COGMS_MAX = 5;
const CAMPAIGNS_OWNED_MAX = 20;
const CAMPAIGN_SEATS_FREE = 12;
const CAMPAIGN_SEATS_PAID = 48;
const CAMPAIGNS_JOINED_MAX = 50;
const CAMPAIGN_STATE_MAX = 262144;
/** The VTT players a seat can be linked to, one per VTT: Owlbear's player, Foundry's user. */
const CAMPAIGN_VTT_LINKS = ["obr", "foundry"];
const CAMPAIGN_LIMITS = [
  "modules" => 10, "ids" => 500, "quests" => 100, "log" => 200, "factions" => 40, "text" => 4000, "notes" => 20000, "pregens" => 30, "shown" => 150, "shownText" => 3000,
  "partyItems" => 150, "partyHistory" => 60, "credits" => 1000000000, "homebrewEntry" => 16000, "downtimeActions" => 200, "downtimePerSeat" => 10, "downtimeText" => 2000,
  "merchants" => 30, "lore" => 200, "journal" => 100, "journalText" => 8000,
];
const CAMPAIGN_SHOP_CATEGORIES = ["weapon", "armour", "item", "cyberware", "narcotics", "hacker_gear"];
const CAMPAIGN_CHARACTER_RULES = ["own", "pregens", "either"];

function ensure_campaign_tables(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(40)" : "TEXT";
  $name = $mysql ? "VARCHAR(255)" : "TEXT";
  $long = $mysql ? "MEDIUMTEXT" : "TEXT";
  $q = fn(string $t) => $mysql ? "`{$t}`" : $t;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(CAMPAIGNS_TABLE)} (
  id {$key} PRIMARY KEY,
  owner_user_id {$key} NOT NULL,
  name {$name} NOT NULL,
  description TEXT NULL,
  invite_code {$short} NULL,
  state {$long} NOT NULL,
  revision INTEGER NOT NULL DEFAULT 1,
  created_at {$short} NOT NULL,
  updated_at {$short} NOT NULL
)
SQL
  );
  // Who may open the campaign (their seat, character and the rest are in the state).
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(CAMPAIGN_MEMBERS_TABLE)} (
  campaign_id {$key} NOT NULL,
  user_id {$key} NOT NULL,
  joined_at {$short} NOT NULL,
  PRIMARY KEY (campaign_id, user_id)
)
SQL
  );
  // gm: a co-GM (no seat); player: has (or had) a seat.
  if (!column_exists($pdo, CAMPAIGN_MEMBERS_TABLE, "role")) $pdo->exec("ALTER TABLE " . $q(CAMPAIGN_MEMBERS_TABLE) . " ADD COLUMN role {$short} NOT NULL DEFAULT 'player'");
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(CAMPAIGN_JOURNAL_TABLE)} (
  id {$key} PRIMARY KEY,
  campaign_id {$key} NOT NULL,
  user_id {$key} NOT NULL,
  title {$name} NOT NULL,
  body {$long} NOT NULL,
  shared INTEGER NOT NULL DEFAULT 0,
  created_at {$short} NOT NULL,
  updated_at {$short} NOT NULL
)
SQL
  );
  create_index_if_missing($pdo, CAMPAIGN_JOURNAL_TABLE, "idx_campaign_journal_campaign", "campaign_id");
  create_index_if_missing($pdo, CAMPAIGN_JOURNAL_TABLE, "idx_campaign_journal_user", "user_id");
  create_index_if_missing($pdo, CAMPAIGNS_TABLE, "idx_campaigns_owner", "owner_user_id");
  create_index_if_missing($pdo, CAMPAIGNS_TABLE, "idx_campaigns_invite", "invite_code");
  create_index_if_missing($pdo, CAMPAIGN_MEMBERS_TABLE, "idx_campaign_members_user", "user_id");
}

// ---- state --------------------------------------------------------------------------------------

function campaign_str($raw, int $max): ?string {
  if (!is_string($raw)) return null;
  $text = trim(mb_substr(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', "", $raw) ?? "", 0, $max));
  return $text === "" ? null : $text;
}
function campaign_id_value($raw): ?string {
  return is_string($raw) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raw) ? $raw : null;
}
/** Unique ids from a list, up to the limit: always text (PHP makes an array key of digits alone a number). */
function campaign_ids($raw): array {
  if (!is_array($raw)) return [];
  $out = [];
  foreach ($raw as $v) {
    if (($id = campaign_id_value($v)) !== null) $out[$id] = true;
    if (count($out) >= CAMPAIGN_LIMITS["ids"]) break;
  }
  return array_map("strval", array_keys($out));
}
/** Items with an id each (made up when missing or repeated), up to $max, each through $clean (null drops it). */
function campaign_items($raw, int $max, callable $clean): array {
  if (!is_array($raw) || !array_is_list($raw)) return [];
  $out = [];
  $seen = [];
  foreach ($raw as $item) {
    if (count($out) >= $max) break;
    if (!is_array($item)) continue;
    $clean_item = $clean($item);
    if ($clean_item === null) continue;
    $id = campaign_id_value($item["id"] ?? null);
    if ($id === null || isset($seen[$id])) $id = substr(bin2hex(random_bytes(6)), 0, 10);
    $seen[$id] = true;
    $out[] = ["id" => $id] + $clean_item;
  }
  return $out;
}

/** A campaign's state as sent, checked: unknown parts dropped, text trimmed, lists capped. */
function campaign_clean_state($raw): array {
  if ($raw === null) $raw = [];
  if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) respond_error(400, "invalid_campaign", ["message" => "The state must be an object."]);
  $state = ["modules" => [], "quests" => [], "log" => [], "factions" => []];
  $listsSeen = [];
  foreach (is_array($raw["modules"] ?? null) ? $raw["modules"] : [] as $m) {
    if (count($state["modules"]) >= CAMPAIGN_LIMITS["modules"]) break;
    $listId = is_array($m) ? campaign_id_value($m["listId"] ?? null) : null;
    if ($listId === null || isset($listsSeen[$listId])) continue;
    $listsSeen[$listId] = true;
    $module = ["listId" => $listId, "sectionsDone" => campaign_ids($m["sectionsDone"] ?? null), "found" => campaign_ids($m["found"] ?? null)];
    if (($current = campaign_id_value($m["current"] ?? null)) !== null) $module["current"] = $current;
    if (($by = campaign_id_value($m["by"] ?? null)) !== null) $module["by"] = $by;
    $state["modules"][] = $module;
  }
  $state["places"] = [];
  foreach (is_array($raw["places"] ?? null) ? $raw["places"] : [] as $p) {
    $listId = is_array($p) ? campaign_id_value($p["listId"] ?? null) : null;
    if ($listId === null || isset($state["places"][$listId])) continue;
    $place = ["listId" => $listId, "shown" => ($p["shown"] ?? false) === true, "added" => ($p["added"] ?? false) === true];
    if ($place["added"] && ($by = campaign_id_value($p["by"] ?? null)) !== null) $place["by"] = $by;
    if ($place["shown"] || $place["added"]) $state["places"][$listId] = $place;
  }
  $state["places"] = array_values($state["places"]);
  if (count(array_filter($state["places"], fn($p) => $p["added"])) > CAMPAIGN_PLACES_MAX) respond_error(400, "invalid_campaign", ["message" => "Up to " . CAMPAIGN_PLACES_MAX . " places can be added to a campaign."]);
  if (count($state["places"]) > CAMPAIGN_PLACES_SHOWN_MAX) respond_error(400, "invalid_campaign", ["message" => "Too many places are shown to the players."]);
  $state["quests"] = campaign_items($raw["quests"] ?? null, CAMPAIGN_LIMITS["quests"], function (array $q): ?array {
    $title = campaign_str($q["title"] ?? null, 200);
    if ($title === null) return null;
    $out = ["title" => $title, "status" => in_array($q["status"] ?? null, ["open", "done", "failed"], true) ? $q["status"] : "open", "shown" => ($q["shown"] ?? false) === true];
    if (($notes = campaign_str($q["notes"] ?? null, CAMPAIGN_LIMITS["text"])) !== null) $out["notes"] = $notes;
    return $out;
  });
  $state["log"] = campaign_items($raw["log"] ?? null, CAMPAIGN_LIMITS["log"], function (array $e): ?array {
    $title = campaign_str($e["title"] ?? null, 200);
    $text = campaign_str($e["text"] ?? null, CAMPAIGN_LIMITS["text"]);
    if ($title === null && $text === null) return null;
    $date = is_string($e["date"] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $e["date"]) ? $e["date"] : gmdate("Y-m-d");
    $out = ["kind" => ($e["kind"] ?? null) === "milestone" ? "milestone" : "session", "date" => $date, "title" => $title ?? "Session", "shown" => ($e["shown"] ?? false) === true];
    if ($text !== null) $out["text"] = $text;
    return $out;
  });
  $state["factions"] = campaign_items($raw["factions"] ?? null, CAMPAIGN_LIMITS["factions"], function (array $f): ?array {
    $name = campaign_str($f["name"] ?? null, 120);
    if ($name === null) return null;
    $standing = is_int($f["standing"] ?? null) ? max(-3, min(3, $f["standing"])) : 0;
    $out = ["name" => $name, "standing" => $standing, "shown" => ($f["shown"] ?? false) === true];
    if (($notes = campaign_str($f["notes"] ?? null, CAMPAIGN_LIMITS["text"])) !== null) $out["notes"] = $notes;
    return $out;
  });
  $state["seats"] = campaign_items($raw["seats"] ?? null, CAMPAIGN_SEATS_PAID, function (array $seat): ?array {
    $name = campaign_str($seat["name"] ?? null, 80);
    if ($name === null) return null;
    $out = ["name" => $name];
    foreach (["userId", "characterId", "pregenId"] as $k) if (is_string($seat[$k] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $seat[$k])) $out[$k] = $seat[$k];
    foreach (CAMPAIGN_VTT_LINKS as $vtt) {
      $link = campaign_vtt_link($seat[$vtt] ?? null);
      if ($link !== null) $out[$vtt] = $link;
    }
    return $out;
  });
  $state["characterRule"] = in_array($raw["characterRule"] ?? null, CAMPAIGN_CHARACTER_RULES, true) ? $raw["characterRule"] : "either";
  $state["pregens"] = array_slice(campaign_ids($raw["pregens"] ?? null), 0, CAMPAIGN_LIMITS["pregens"]);
  $state["shown"] = campaign_items($raw["shown"] ?? null, CAMPAIGN_LIMITS["shown"], "campaign_clean_shown");
  if (($notes = campaign_str($raw["notes"] ?? null, CAMPAIGN_LIMITS["notes"])) !== null) $state["notes"] = $notes;
  $state["party"] = campaign_clean_party($raw["party"] ?? null);
  $downtime = is_array($raw["downtime"] ?? null) ? $raw["downtime"] : [];
  // visibility: "private" (players see their own seat's actions), "table" (everyone's actions; answers stay private).
  $state["downtime"] = ["open" => ($downtime["open"] ?? false) === true, "visibility" => ($downtime["visibility"] ?? null) === "table" ? "table" : "private", "actions" => campaign_items($downtime["actions"] ?? null, CAMPAIGN_LIMITS["downtimeActions"], function (array $a): ?array {
    $seatId = campaign_id_value($a["seatId"] ?? null);
    $text = campaign_str($a["text"] ?? null, CAMPAIGN_LIMITS["downtimeText"]);
    if ($seatId === null || $text === null) return null;
    // resultShown: the GM showed this answer (and so the action) to everyone.
    $out = ["seatId" => $seatId, "text" => $text, "done" => ($a["done"] ?? false) === true, "resultShown" => ($a["resultShown"] ?? false) === true];
    if (($result = campaign_str($a["result"] ?? null, CAMPAIGN_LIMITS["downtimeText"])) !== null) $out["result"] = $result;
    return $out;
  })];
  if (($note = campaign_str($downtime["note"] ?? null, 1000)) !== null) $state["downtime"]["note"] = $note;
  $state["merchants"] = campaign_items($raw["merchants"] ?? null, CAMPAIGN_LIMITS["merchants"], "campaign_clean_merchant");
  $state["lore"] = campaign_items($raw["lore"] ?? null, CAMPAIGN_LIMITS["lore"], function (array $l): ?array {
    $name = campaign_str($l["name"] ?? null, 120);
    if ($name === null) return null;
    $out = ["name" => $name, "shown" => ($l["shown"] ?? false) === true];
    if (($text = campaign_str($l["text"] ?? null, CAMPAIGN_LIMITS["text"])) !== null) $out["text"] = $text;
    return $out;
  });
  // The linked Transcribinator campaign (transcribinator.php; its own route).
  if (($link = campaign_clean_transcribinator($raw["transcribinator"] ?? null)) !== null) $state["transcribinator"] = $link;
  if (strlen(json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > CAMPAIGN_STATE_MAX) respond_error(413, "campaign_too_large");
  return $state;
}

/** An int from a number (whole), clamped; $fallback when it isn't one. */
function campaign_int($raw, int $min, int $max, ?int $fallback): ?int {
  if (!is_int($raw) && !(is_float($raw) && is_finite($raw))) return $fallback;
  return max($min, min($max, (int)round($raw)));
}

/** The party: credits, the stash (loot items, as the VTT keeps them), the ship and who changed what. */
function campaign_clean_party($raw): array {
  $raw = is_array($raw) ? $raw : [];
  $party = [
    "credits" => campaign_int($raw["credits"] ?? null, 0, CAMPAIGN_LIMITS["credits"], 0),
    "items" => campaign_items($raw["items"] ?? null, CAMPAIGN_LIMITS["partyItems"], "campaign_clean_party_item"),
    "history" => [],
  ];
  $ship = $raw["ship"] ?? null;
  if (is_array($ship) && ($shipName = campaign_str($ship["name"] ?? null, 120)) !== null) {
    $party["ship"] = ["name" => $shipName];
    if (($notes = campaign_str($ship["notes"] ?? null, CAMPAIGN_LIMITS["text"])) !== null) $party["ship"]["notes"] = $notes;
  }
  foreach (is_array($raw["history"] ?? null) && array_is_list($raw["history"]) ? $raw["history"] : [] as $h) {
    $text = is_array($h) ? campaign_str($h["text"] ?? null, 300) : null;
    if ($text === null) continue;
    $party["history"][] = ["at" => is_string($h["at"] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $h["at"]) ? substr($h["at"], 0, 40) : gmdate("c"), "by" => campaign_str($h["by"] ?? null, 80) ?? "Someone", "text" => $text];
  }
  $party["history"] = array_slice($party["history"], -CAMPAIGN_LIMITS["partyHistory"]);
  return $party;
}

/** A stash item: the VTT's loot item (core LootItem) without what's only for loot piles (hidden, unidentified). */
function campaign_clean_party_item(array $i): ?array {
  $kind = in_array($i["kind"] ?? null, ["weapon", "armour", "gear"], true) ? $i["kind"] : null;
  $name = campaign_str($i["name"] ?? null, 200);
  if ($kind === null || $name === null) return null;
  $out = ["kind" => $kind, "name" => $name];
  if (($ref = campaign_str($i["ref"] ?? null, 200)) !== null) $out["ref"] = $ref;
  if (in_array($i["gearType"] ?? null, ["item", "cyberware", "narcotics", "hacker_gear"], true)) $out["gearType"] = $i["gearType"];
  if (($quantity = campaign_int($i["quantity"] ?? null, 1, 999, null)) !== null && $quantity > 1) $out["quantity"] = $quantity;
  foreach (["ammo", "durability"] as $k) if (($n = campaign_int($i[$k] ?? null, 0, 9999, null)) !== null) $out[$k] = $n;
  if (($effect = campaign_str($i["effect"] ?? null, 1000)) !== null) $out["effect"] = $effect;
  // Homebrew: the entry itself (players' sheets only know the official catalogue), kept as sent within a size.
  $hb = $i["homebrew"] ?? null;
  if (is_array($hb) && ($hbId = campaign_id_value($hb["id"] ?? null)) !== null && is_array($hb["entry"] ?? null) && !array_is_list($hb["entry"])) {
    $json = json_encode($hb["entry"], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false && strlen($json) <= CAMPAIGN_LIMITS["homebrewEntry"]) $out["homebrew"] = ["id" => $hbId, "entry" => $hb["entry"]];
  }
  return $out;
}

/** Gear names: trimmed, no repeats (case ignored), up to $max. */
function campaign_names($raw, int $max): array {
  $out = [];
  foreach (is_array($raw) ? $raw : [] as $n) {
    $name = campaign_str($n, 200);
    if ($name !== null && !isset($out[mb_strtolower($name)])) $out[mb_strtolower($name)] = $name;
    if (count($out) >= $max) break;
  }
  return array_values($out);
}

/** A merchant's shop, as sdk shop.ts parseShop reads it (unknown values fall back to the defaults). */
/** A merchant: a named shop (a campaign's, or a place's: places.php). */
function campaign_clean_merchant(array $m): ?array {
  $name = campaign_str($m["name"] ?? null, 120);
  if ($name === null) return null;
  $out = ["name" => $name, "shop" => campaign_clean_shop($m["shop"] ?? null), "shown" => ($m["shown"] ?? false) === true];
  if (($notes = campaign_str($m["notes"] ?? null, CAMPAIGN_LIMITS["text"])) !== null) $out["notes"] = $notes;
  return $out;
}

function campaign_clean_shop($raw): array {
  $raw = is_array($raw) ? $raw : [];
  $shop = [
    "mode" => in_array($raw["mode"] ?? null, ["open", "buy", "loot"], true) ? $raw["mode"] : "open",
    "pricePercent" => campaign_int($raw["pricePercent"] ?? null, 10, 500, 100),
    "sellPercent" => campaign_int($raw["sellPercent"] ?? null, 0, 100, 100),
    "hiddenCategories" => array_values(array_filter(CAMPAIGN_SHOP_CATEGORIES, fn($c) => is_array($raw["hiddenCategories"] ?? null) && in_array($c, $raw["hiddenCategories"], true))),
    "hiddenItems" => campaign_names($raw["hiddenItems"] ?? null, 500),
    "maxCost" => campaign_int($raw["maxCost"] ?? null, 0, 1000000, 0),
  ];
  if ($stock = campaign_names($raw["stock"] ?? null, 200)) $shop["stock"] = $stock;
  return $shop;
}

function campaign_clean_shown(array $s): ?array {
  $title = campaign_str($s["title"] ?? null, 200);
  if ($title === null) return null;
  $out = ["kind" => in_array($s["kind"] ?? null, ["handout", "portrait", "clue"], true) ? $s["kind"] : "handout", "title" => $title];
  if (($text = campaign_str($s["text"] ?? null, CAMPAIGN_LIMITS["shownText"])) !== null) $out["text"] = $text;
  // Links only (a picture pasted in as data stays in the room).
  $image = $s["imageUrl"] ?? null;
  if (is_string($image) && strlen($image) <= 1000 && preg_match('#^https://#', $image)) $out["imageUrl"] = $image;
  if (($listId = campaign_id_value($s["listId"] ?? null)) !== null) $out["listId"] = $listId;
  if (is_array($s["to"] ?? null)) {
    $to = array_values(array_filter($s["to"], fn($v) => is_string($v) && $v !== "" && strlen($v) <= 128));
    if ($to) $out["to"] = array_slice($to, 0, CAMPAIGN_SEATS_PAID);
  }
  $out["at"] = is_string($s["at"] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $s["at"]) ? substr($s["at"], 0, 40) : gmdate("c");
  return $out;
}

/**
 * Downtime as a player sees it: their own seat's actions with answers; in "table" mode everyone's
 * actions; any action whose answer the GM showed to everyone, with it. Others' answers stay out.
 */
function campaign_player_downtime(array $downtime, ?array $seat): array {
  $actions = [];
  foreach ($downtime["actions"] as $a) {
    $mine = $seat !== null && $a["seatId"] === $seat["id"];
    if (!$mine && !$a["resultShown"] && $downtime["visibility"] !== "table") continue;
    if (!$mine && !$a["resultShown"]) unset($a["result"]);
    $actions[] = $a;
  }
  $out = ["open" => $downtime["open"], "visibility" => $downtime["visibility"], "actions" => $actions];
  if (isset($downtime["note"])) $out["note"] = $downtime["note"];
  return $out;
}

/** A seat's link to a VTT player ({id, name}), or null if `$link` isn't one. */
function campaign_vtt_link(mixed $link): ?array {
  if (!is_array($link) || !is_string($link["id"] ?? null) || $link["id"] === "" || strlen($link["id"]) > 128) return null;
  return ["id" => $link["id"], "name" => campaign_str($link["name"] ?? null, 80) ?? ""];
}

/** The VTT player ids a seat is linked to (what things shown to one player name). */
function campaign_seat_vtt_ids(?array $seat): array {
  $ids = [];
  foreach (CAMPAIGN_VTT_LINKS as $vtt) if (is_string($seat[$vtt]["id"] ?? null)) $ids[] = $seat[$vtt]["id"];
  return $ids;
}

/** What a player sees of the state: shown quests, log entries, factions and what was shown to them; no GM notes, progress or pregens' ids. */
function campaign_player_state(array $state, ?array $seat): array {
  $shown = fn(array $items) => array_values(array_filter($items, fn($i) => ($i["shown"] ?? false) === true));
  $vttIds = campaign_seat_vtt_ids($seat);
  return [
    "modules" => array_map(fn($m) => ["listId" => $m["listId"]], $state["modules"] ?? []),
    "quests" => $shown($state["quests"] ?? []),
    "log" => $shown($state["log"] ?? []),
    "factions" => $shown($state["factions"] ?? []),
    "characterRule" => $state["characterRule"] ?? "either",
    // Shown to the whole table, or to this player's VTT player (in any VTT).
    "shown" => array_values(array_filter($state["shown"] ?? [], fn($s) => !isset($s["to"]) || array_intersect($vttIds, $s["to"]) !== [])),
    "party" => $state["party"],
    "downtime" => campaign_player_downtime($state["downtime"], $seat),
    "merchants" => $shown($state["merchants"] ?? []),
    "lore" => $shown($state["lore"] ?? []),
  ];
}

// ---- reads --------------------------------------------------------------------------------------

function campaign_row(PDO $pdo, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM " . CAMPAIGNS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $id]);
  return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function campaign_state(array $row): array {
  return campaign_clean_state(json_decode((string)$row["state"], true) ?: []);
}

/** A member's role ("gm" for a co-GM, "player"), or null when they aren't a member (the owner isn't one). */
function campaign_member_role(PDO $pdo, string $campaignId, string $userId): ?string {
  $stmt = $pdo->prepare("SELECT role FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u");
  $stmt->execute([":c" => $campaignId, ":u" => $userId]);
  $role = $stmt->fetchColumn();
  return $role === false ? null : ($role === "gm" ? "gm" : "player");
}
function campaign_is_member(PDO $pdo, string $campaignId, string $userId): bool {
  return campaign_member_role($pdo, $campaignId, $userId) !== null;
}

/** The campaign, the viewer's role in it ("gm" for the owner and co-GMs, "player") and whether they own it; or 404. */
function campaign_for_member(PDO $pdo, string $id, array $user): array {
  $row = campaign_row($pdo, $id);
  if ($row && $row["owner_user_id"] === $user["id"]) return [$row, "gm", true];
  $role = $row ? campaign_member_role($pdo, $id, (string)$user["id"]) : null;
  if ($role !== null) return [$row, $role, false];
  respond_error(404, "not_found");
}

/** The co-GMs' user ids, longest-standing first. */
function campaign_cogm_ids(PDO $pdo, string $campaignId): array {
  $stmt = $pdo->prepare("SELECT user_id FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND role = 'gm' ORDER BY joined_at, user_id");
  $stmt->execute([":c" => $campaignId]);
  return array_map("strval", $stmt->fetchAll(PDO::FETCH_COLUMN));
}
/** Everyone who GMs it: the owner first, then co-GMs. */
function campaign_gm_ids(PDO $pdo, array $row): array {
  return array_merge([(string)$row["owner_user_id"]], campaign_cogm_ids($pdo, (string)$row["id"]));
}

/** Whether one of the campaign's GMs owns the character. */
function campaign_gm_owns_character(PDO $pdo, string $characterId, array $gmIds): bool {
  $c = campaign_characters($pdo, [$characterId])[$characterId] ?? null;
  return $c !== null && in_array($c["owner"], $gmIds, true);
}

/** Seats a campaign may have: more when its GM has paid for anything. */
function campaign_seat_cap(PDO $pdo, string $ownerId): int {
  return user_has_paid($pdo, $ownerId) ? CAMPAIGN_SEATS_PAID : CAMPAIGN_SEATS_FREE;
}

/** Characters by id: [id => { name, owner, shared }]. */
function campaign_characters(PDO $pdo, array $ids): array {
  $ids = array_values(array_unique(array_filter($ids, "is_string")));
  if (!$ids) return [];
  $marks = implode(",", array_fill(0, count($ids), "?"));
  $stmt = $pdo->prepare("SELECT id, name, owner_user_id, visibility FROM characters WHERE id IN ({$marks})");
  $stmt->execute($ids);
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) $out[$c["id"]] = ["name" => (string)$c["name"], "owner" => (string)$c["owner_user_id"], "shared" => ($c["visibility"] ?? "private") === "public"];
  return $out;
}

/** The seat a player sits in, or null. */
function campaign_seat_of(array $state, string $userId): ?array {
  foreach ($state["seats"] as $seat) if (($seat["userId"] ?? null) === $userId) return $seat;
  return null;
}

/**
 * Whose copy of a module or place a campaign shows: the GM's who brought it in (`by`), and no other's. A GM who has it isn't
 * asked before being made one (or the owner), so their having it can't open it for whoever put its id here. Without a `by`
 * (from before it was kept): the owner's, until they hand the campaign on (campaign_transfer). By someone who no longer GMs
 * here: "", nobody's, which reads what anyone may.
 */
function campaign_brought_by(array $entry, array $gmIds): string {
  if (!isset($entry["by"])) return (string)$gmIds[0];
  return in_array($entry["by"], $gmIds, true) ? (string)$entry["by"] : "";
}

/**
 * The state without the added places that can't be read any more (the GM who added one has left, or can't open it): they'd
 * show nowhere, with nothing to remove, and adding one again wouldn't count as adding it.
 */
function campaign_without_lost_places(PDO $pdo, array $state, array $gmIds): array {
  foreach ($state["places"] as $i => $p) {
    if (!$p["added"] || module_for_user($pdo, (string)$p["listId"], ["id" => campaign_brought_by($p, $gmIds)]) !== null) continue;
    unset($state["places"][$i]["by"]);
    $state["places"][$i]["added"] = false;
    if (!$p["shown"]) unset($state["places"][$i]);
  }
  $state["places"] = array_values($state["places"]);
  return $state;
}

/** After a GM saves the campaign: what's new in it was brought in by them; the rest keeps who did (never what the request says). */
function campaign_note_who(array $state, ?array $before, string $uid): array {
  foreach (["modules", "places"] as $key) {
    $had = array_column($before[$key] ?? [], null, "listId");
    foreach ($state[$key] as $i => $entry) {
      unset($state[$key][$i]["by"]);
      if ($key === "places" && !$entry["added"]) continue;
      $old = $had[$entry["listId"]] ?? null;
      if ($old !== null && ($key === "modules" || $old["added"])) {
        if (isset($old["by"])) $state[$key][$i]["by"] = $old["by"];
      } else $state[$key][$i]["by"] = $uid;
    }
  }
  return $state;
}

/**
 * Lore of the modules a campaign runs, each as the GM who brought it in has it: all of it for a GM, what players know from
 * the start for a player. Modules without any are left out.
 */
function campaign_module_lore(PDO $pdo, array $state, array $gmIds, bool $gm, array $viewer): array {
  $out = [];
  foreach ($state["modules"] ?? [] as $m) {
    $found = module_for_user($pdo, (string)$m["listId"], ["id" => campaign_brought_by($m, $gmIds)]);
    if ($found === null || !campaign_may_read($found["list"], $viewer)) continue;
    $lore = array_values(array_filter($found["module"]["lore"] ?? [], fn($l) => $gm || ($l["shown"] ?? false) === true));
    if ($lore) $out[] = ["listId" => $m["listId"], "name" => $found["name"], "lore" => $lore];
  }
  return $out;
}

function campaign_public(PDO $pdo, array $row, string $role, array $user): array {
  $state = campaign_state($row);
  $gm = $role === "gm";
  $owner = (string)$row["owner_user_id"];
  $gmIds = campaign_gm_ids($pdo, $row);
  $state = campaign_without_lost_places($pdo, $state, $gmIds);
  $mySeat = $gm ? null : campaign_seat_of($state, (string)$user["id"]);
  $characters = campaign_characters($pdo, array_merge(array_column($state["seats"], "characterId"), $state["pregens"]));
  $names = user_display_names($pdo, array_merge($gmIds, array_values(array_filter(array_column($state["seats"], "userId")))));
  $taken = array_flip(array_filter(array_merge(array_column($state["seats"], "pregenId"), array_column($state["seats"], "characterId"))));
  $seats = array_map(function ($seat) use ($characters, $names, $gmIds, $gm) {
    $c = isset($seat["characterId"]) ? ($characters[$seat["characterId"]] ?? null) : null;
    // A character counts when it belongs to the seat's player or to one of the GMs.
    $held = $c && in_array($c["owner"], $gmIds, true);
    $ok = $c && ($held || (isset($seat["userId"]) && $c["owner"] === $seat["userId"]));
    $out = [
      "id" => $seat["id"],
      "name" => $seat["name"],
      "userId" => $seat["userId"] ?? null,
      "accountName" => isset($seat["userId"]) ? ($names[$seat["userId"]] ?? null) : null,
      "character" => $ok ? ["id" => $seat["characterId"], "name" => $c["name"], "gmHeld" => $held, "shared" => $c["shared"]] : null,
    ];
    if (isset($seat["pregenId"])) $out["pregenId"] = $seat["pregenId"];
    if ($gm) foreach (CAMPAIGN_VTT_LINKS as $vtt) if (isset($seat[$vtt])) $out[$vtt] = $seat[$vtt];
    return $out;
  }, $state["seats"]);
  $pregens = [];
  if ($gm || $state["characterRule"] !== "own") {
    foreach ($state["pregens"] as $pid) {
      $c = $characters[$pid] ?? null;
      if ($c && in_array($c["owner"], $gmIds, true)) $pregens[] = ["id" => $pid, "name" => $c["name"], "taken" => isset($taken[$pid])];
    }
  }
  $out = [
    "id" => $row["id"],
    "name" => $row["name"],
    "description" => $row["description"],
    "role" => $role,
    "revision" => (int)$row["revision"],
    "state" => $gm ? $state : campaign_player_state($state, $mySeat),
    "gm" => ["userId" => $owner, "name" => $names[$owner] ?? null],
    "gms" => array_map(fn($id) => ["userId" => $id, "name" => $names[$id] ?? null, "owner" => $id === $owner], $gmIds),
    "isOwner" => $owner === (string)$user["id"],
    "seats" => $seats,
    "pregens" => $pregens,
    "limits" => ["seats" => campaign_seat_cap($pdo, $owner)],
    "moduleLore" => campaign_module_lore($pdo, $state, $gmIds, $gm, $user),
    "places" => campaign_places($pdo, $state, $gmIds, $gm, $user),
    "createdAt" => $row["created_at"],
    "updatedAt" => $row["updated_at"],
  ];
  if ($gm) $out["inviteCode"] = $row["invite_code"];
  else $out["mySeatId"] = $mySeat["id"] ?? null;
  return $out;
}

function campaign_respond(PDO $pdo, int $code, string $id, array $user): void {
  [$row, $role] = campaign_for_member($pdo, $id, $user);
  respond($code, ["campaign" => campaign_public($pdo, $row, $role, $user)]);
}

function campaign_new_code(): string {
  // No look-alike characters (0/O, 1/I/L).
  $alphabet = "ABCDEFGHJKMNPQRSTUVWXYZ23456789";
  $code = "";
  for ($i = 0; $i < 10; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
  return $code;
}

function campaign_new_item_id(): string {
  return substr(bin2hex(random_bytes(6)), 0, 10);
}

// ---- writes -------------------------------------------------------------------------------------

function campaign_save_state(PDO $pdo, array $row, array $state, array $fields = []): bool {
  $sets = ["state = :state", "revision = revision + 1", "updated_at = :now"];
  $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if (strlen($json) > CAMPAIGN_STATE_MAX) respond_error(413, "campaign_too_large");
  $params = [":state" => $json, ":now" => gmdate("c"), ":id" => $row["id"], ":rev" => (int)$row["revision"]];
  foreach ($fields as $k => $v) {
    $sets[] = "{$k} = :{$k}";
    $params[":{$k}"] = $v;
  }
  $stmt = $pdo->prepare("UPDATE " . CAMPAIGNS_TABLE . " SET " . implode(", ", $sets) . " WHERE id = :id AND revision = :rev");
  $stmt->execute($params);
  return $stmt->rowCount() === 1;
}

/**
 * A change to the latest state, retried when someone else saved meanwhile (a VTT and the builder
 * writing at once both land). $change gets the state and returns it changed (or responds with an
 * error); returns the saved state.
 */
/** Deletes a campaign and its memberships (the characters in it stay their owners'). */
function campaign_delete(PDO $pdo, string $id): void {
  $pdo->prepare("DELETE FROM " . CAMPAIGN_JOURNAL_TABLE . " WHERE campaign_id = :id")->execute([":id" => $id]);
  $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :id")->execute([":id" => $id]);
  $pdo->prepare("DELETE FROM " . CAMPAIGNS_TABLE . " WHERE id = :id")->execute([":id" => $id]);
}

/**
 * A member leaves (or is removed): a player's seat stays, open (a GM may still run them, or someone
 * takes it), with a GM-held character only. Their journal entries stay (theirs again if they come back).
 */
function campaign_remove_member(PDO $pdo, array $row, string $target): void {
  $gmIds = array_values(array_diff(campaign_gm_ids($pdo, $row), [$target]));
  campaign_update($pdo, $row, fn(array $state) => campaign_open_seat_of($pdo, $state, $target, $gmIds));
  $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u")->execute([":c" => $row["id"], ":u" => $target]);
}

function campaign_has_room_to_own(PDO $pdo, string $userId): bool {
  $count = $pdo->prepare("SELECT COUNT(*) FROM " . CAMPAIGNS_TABLE . " WHERE owner_user_id = :u");
  $count->execute([":u" => $userId]);
  return (int)$count->fetchColumn() < CAMPAIGNS_OWNED_MAX;
}

/** Hands a campaign from its owner to one of its co-GMs; the old owner stays on as a co-GM when $keepOld. */
function campaign_transfer(PDO $pdo, string $campaignId, string $from, string $to, bool $keepOld): void {
  // What has no `by` was shown as the old owner has it, and still is: the new one's copy of it isn't theirs to open.
  $bare = fn(array $state, string $key): array => array_keys(array_filter($state[$key], fn($e) => !isset($e["by"]) && ($key === "modules" || $e["added"])));
  $row = campaign_row($pdo, $campaignId);
  $state = $row ? campaign_state($row) : null;
  if ($state && ($bare($state, "modules") || $bare($state, "places"))) campaign_update($pdo, $row, function (array $state) use ($bare, $from) {
    foreach (["modules", "places"] as $key) foreach ($bare($state, $key) as $i) $state[$key][$i]["by"] = $from;
    return $state;
  });
  $pdo->beginTransaction();
  $pdo->prepare("UPDATE " . CAMPAIGNS_TABLE . " SET owner_user_id = :t, updated_at = :now WHERE id = :id AND owner_user_id = :o")->execute([":t" => $to, ":now" => gmdate("c"), ":id" => $campaignId, ":o" => $from]);
  $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u")->execute([":c" => $campaignId, ":u" => $to]);
  if ($keepOld) $pdo->prepare("INSERT INTO " . CAMPAIGN_MEMBERS_TABLE . " (campaign_id, user_id, joined_at, role) VALUES (:c, :u, :now, 'gm')")->execute([":c" => $campaignId, ":u" => $from, ":now" => gmdate("c")]);
  $pdo->commit();
}

/**
 * An owner's account goes: each campaign they run passes to its longest-standing co-GM who has room
 * for another; one with no such co-GM is deleted. Returns [handed on, deleted] counts.
 */
function campaign_owner_leaves(PDO $pdo, string $ownerId): array {
  $stmt = $pdo->prepare("SELECT id FROM " . CAMPAIGNS_TABLE . " WHERE owner_user_id = :u");
  $stmt->execute([":u" => $ownerId]);
  $handed = 0;
  $deleted = 0;
  foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $campaignId) {
    $heir = null;
    foreach (campaign_cogm_ids($pdo, (string)$campaignId) as $candidate) {
      if (campaign_has_room_to_own($pdo, $candidate)) {
        $heir = $candidate;
        break;
      }
    }
    if ($heir === null) {
      campaign_delete($pdo, (string)$campaignId);
      $deleted++;
    } else {
      campaign_transfer($pdo, (string)$campaignId, $ownerId, $heir, false);
      $handed++;
    }
  }
  return [$handed, $deleted];
}

/** The state with $userId's seat opened up: no account in it, and only a GM-held character kept. */
function campaign_open_seat_of(PDO $pdo, array $state, string $userId, array $gmIds): array {
  foreach ($state["seats"] as $i => $seat) {
    if (($seat["userId"] ?? null) !== $userId) continue;
    unset($state["seats"][$i]["userId"]);
    if (isset($seat["characterId"]) && !campaign_gm_owns_character($pdo, $seat["characterId"], $gmIds)) unset($state["seats"][$i]["characterId"], $state["seats"][$i]["pregenId"]);
  }
  return $state;
}

/** Who did something, as the table knows them: their seat's name, else their account's name. */
function campaign_actor_name(PDO $pdo, array $state, string $userId): string {
  $seat = campaign_seat_of($state, $userId);
  if ($seat) return $seat["name"];
  return user_display_names($pdo, [$userId])[$userId] ?? "The GM";
}

function campaign_update(PDO $pdo, array $row, callable $change): array {
  for ($attempt = 0; $attempt < 3; $attempt++) {
    $row = campaign_row($pdo, $row["id"]);
    if (!$row) respond_error(404, "not_found");
    $state = $change(campaign_state($row), $row);
    if (campaign_save_state($pdo, $row, $state)) return $state;
  }
  respond_error(409, "campaign_changed", ["message" => "The campaign is busy; try again."]);
}

function campaign_seat_index(array $state, string $seatId): int {
  $i = array_search($seatId, array_column($state["seats"], "id"), true);
  if ($i === false) respond_error(404, "seat_not_found");
  return $i;
}

/** A copy of one of the GMs' characters (a pregen) in a player's own characters; its id. */
function campaign_copy_character(PDO $pdo, string $characterId, array $gmIds, string $toUserId): string {
  $stmt = $pdo->prepare("SELECT name, data, owner_user_id FROM characters WHERE id = :id");
  $stmt->execute([":id" => $characterId]);
  $src = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$src || !in_array((string)$src["owner_user_id"], $gmIds, true)) respond_error(404, "character_not_found", ["message" => "That character isn't there any more."]);
  character_require_room($pdo, ["id" => $toUserId]);
  $record = json_decode((string)$src["data"], true) ?: [];
  $id = uuid4();
  $now = gmdate("c");
  $record["id"] = $id;
  $record["createdAt"] = $now;
  $record["updatedAt"] = $now;
  $pdo->prepare("INSERT INTO characters (id, name, data, created_at, updated_at, owner_user_id, visibility) VALUES (:id, :name, :data, :c, :u, :owner, 'private')")
    ->execute([":id" => $id, ":name" => $src["name"], ":data" => json_encode($record, JSON_UNESCAPED_SLASHES), ":c" => $now, ":u" => $now, ":owner" => $toUserId]);
  return $id;
}

function campaign_owns_character(PDO $pdo, string $characterId, string $userId): bool {
  $stmt = $pdo->prepare("SELECT 1 FROM characters WHERE id = :id AND owner_user_id = :u");
  $stmt->execute([":id" => $characterId, ":u" => $userId]);
  return (bool)$stmt->fetchColumn();
}

// ---- routes -------------------------------------------------------------------------------------

function handle_campaigns(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = require_auth($pdo);
  $uid = (string)$user["id"];
  if ($method !== "GET") require_csrf();

  if (count($tail) === 1) {
    if ($method === "GET") {
      $stmt = $pdo->prepare("SELECT c.id, c.name, c.description, c.owner_user_id, c.updated_at, c.state, m.role AS member_role FROM " . CAMPAIGNS_TABLE . " c LEFT JOIN " . CAMPAIGN_MEMBERS_TABLE . " m ON m.campaign_id = c.id AND m.user_id = :u2 WHERE c.owner_user_id = :u OR m.user_id IS NOT NULL ORDER BY c.updated_at DESC");
      $stmt->execute([":u" => $uid, ":u2" => $uid]);
      respond(200, ["items" => array_map(fn($r) => ["id" => $r["id"], "name" => $r["name"], "description" => $r["description"], "role" => $r["owner_user_id"] === $uid || $r["member_role"] === "gm" ? "gm" : "player", "players" => count(json_decode((string)$r["state"], true)["seats"] ?? []), "updatedAt" => $r["updated_at"]], $stmt->fetchAll(PDO::FETCH_ASSOC))]);
    }
    if ($method === "POST") {
      rate_limit(30, 3600, "campaign-create");
      $body = parse_body();
      $name = campaign_str($body["name"] ?? null, 120);
      if ($name === null) respond_error(400, "invalid_campaign", ["message" => "A campaign needs a name."]);
      $count = $pdo->prepare("SELECT COUNT(*) FROM " . CAMPAIGNS_TABLE . " WHERE owner_user_id = :u");
      $count->execute([":u" => $uid]);
      if ((int)$count->fetchColumn() >= CAMPAIGNS_OWNED_MAX) respond_error(409, "too_many_campaigns", ["max" => CAMPAIGNS_OWNED_MAX]);
      $state = campaign_clean_state($body["state"] ?? null);
      $state["seats"] = [];
      $state["shown"] = [];
      $state["pregens"] = [];
      unset($state["transcribinator"]); // linked by its own route, with one's own key
      $state = campaign_note_who($state, null, $uid);
      $id = uuid4();
      $now = gmdate("c");
      $pdo->prepare("INSERT INTO " . CAMPAIGNS_TABLE . " (id, owner_user_id, name, description, invite_code, state, revision, created_at, updated_at) VALUES (:id, :u, :name, :d, NULL, :state, 1, :now, :now2)")
        ->execute([":id" => $id, ":u" => $uid, ":name" => $name, ":d" => campaign_str($body["description"] ?? null, CAMPAIGN_LIMITS["text"]), ":state" => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ":now" => $now, ":now2" => $now]);
      campaign_respond($pdo, 201, $id, $user);
    }
    respond_error(405, "method_not_allowed");
  }

  if ($tail[1] === "join" && count($tail) === 2) {
    if ($method !== "POST" && $method !== "GET") respond_error(405, "method_not_allowed");
    rate_limit(60, 3600, "campaign-join");
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', "", (string)($method === "GET" ? ($_GET["code"] ?? "") : (parse_body()["code"] ?? ""))));
    $stmt = $pdo->prepare("SELECT * FROM " . CAMPAIGNS_TABLE . " WHERE invite_code = :code");
    $stmt->execute([":code" => $code]);
    $row = $code !== "" ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    if (!$row) respond_error(404, "invalid_code", ["message" => "That invite code doesn't work (it may have been changed)."]);
    if ($method === "GET") {
      // Which seats are open, so someone the GM already added can take theirs.
      $state = campaign_state($row);
      $names = user_display_names($pdo, [(string)$row["owner_user_id"]]);
      respond(200, [
        "campaign" => ["id" => $row["id"], "name" => $row["name"], "gm" => $names[$row["owner_user_id"]] ?? null],
        "member" => $row["owner_user_id"] === $uid || campaign_is_member($pdo, $row["id"], $uid),
        "seats" => array_values(array_map(fn($s) => ["id" => $s["id"], "name" => $s["name"]], array_filter($state["seats"], fn($s) => !isset($s["userId"])))),
      ]);
    }
    if ($row["owner_user_id"] === $uid || campaign_is_member($pdo, $row["id"], $uid)) campaign_respond($pdo, 200, $row["id"], $user);
    $joined = $pdo->prepare("SELECT COUNT(*) FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE user_id = :u");
    $joined->execute([":u" => $uid]);
    if ((int)$joined->fetchColumn() >= CAMPAIGNS_JOINED_MAX) respond_error(409, "too_many_campaigns", ["max" => CAMPAIGNS_JOINED_MAX]);
    $seatId = campaign_id_value(parse_body()["seatId"] ?? null);
    $cap = campaign_seat_cap($pdo, (string)$row["owner_user_id"]);
    $displayName = user_display_names($pdo, [$uid])[$uid] ?? null;
    campaign_update($pdo, $row, function (array $state) use ($seatId, $cap, $uid, $displayName) {
      if ($seatId !== null) {
        $i = campaign_seat_index($state, $seatId);
        if (isset($state["seats"][$i]["userId"])) respond_error(409, "seat_taken", ["message" => "Someone already took that seat."]);
        $state["seats"][$i]["userId"] = $uid;
        return $state;
      }
      if (count($state["seats"]) >= $cap) respond_error(409, "campaign_full", ["max" => $cap]);
      $state["seats"][] = ["id" => campaign_new_item_id(), "name" => $displayName ?? "Player", "userId" => $uid];
      return $state;
    });
    $pdo->prepare("INSERT INTO " . CAMPAIGN_MEMBERS_TABLE . " (campaign_id, user_id, joined_at) VALUES (:c, :u, :now)")
      ->execute([":c" => $row["id"], ":u" => $uid, ":now" => gmdate("c")]);
    campaign_respond($pdo, 200, $row["id"], $user);
  }

  [$row, $role, $isOwner] = campaign_for_member($pdo, (string)$tail[1], $user);
  $gm = $role === "gm";
  $owner = (string)$row["owner_user_id"];
  $gmIds = campaign_gm_ids($pdo, $row);
  $requireGm = function () use ($gm): void {
    if (!$gm) respond_error(403, "gm_only", ["message" => "Only the campaign's GMs can do that."]);
  };
  $requireOwner = function () use ($isOwner): void {
    if (!$isOwner) respond_error(403, "owner_only", ["message" => "Only the campaign's owner can do that."]);
  };

  if (count($tail) === 2) {
    if ($method === "GET") respond(200, ["campaign" => campaign_public($pdo, $row, $role, $user)]);
    if ($method === "PUT") {
      $requireGm();
      $body = parse_body();
      if (array_key_exists("revision", $body) && (int)$body["revision"] !== (int)$row["revision"]) {
        respond(409, ["error" => "campaign_changed", "campaign" => campaign_public($pdo, $row, $role, $user)]);
      }
      $fields = [];
      if (array_key_exists("name", $body)) {
        $name = campaign_str($body["name"], 120);
        if ($name === null) respond_error(400, "invalid_campaign", ["message" => "A campaign needs a name."]);
        $fields["name"] = $name;
      }
      if (array_key_exists("description", $body)) $fields["description"] = campaign_str($body["description"], CAMPAIGN_LIMITS["text"]);
      $current = campaign_without_lost_places($pdo, campaign_state($row), $gmIds);
      $state = array_key_exists("state", $body) ? campaign_clean_state($body["state"]) : $current;
      // Seats, what was shown, the party and downtime have their own routes (players and the VTT change them too).
      foreach (["seats", "shown", "party", "downtime"] as $own) $state[$own] = $current[$own];
      if (isset($current["transcribinator"])) $state["transcribinator"] = $current["transcribinator"];
      else unset($state["transcribinator"]);
      $state = campaign_note_who($state, $current, $uid);
      // Pregens: the GMs' own characters, each added by the GM whose it is.
      $state["pregens"] = array_values(array_filter($state["pregens"], fn($id) => campaign_gm_owns_character($pdo, $id, in_array($id, $current["pregens"], true) ? $gmIds : [$uid])));
      if (!campaign_save_state($pdo, $row, $state, $fields)) respond(409, ["error" => "campaign_changed", "campaign" => campaign_public($pdo, campaign_row($pdo, $row["id"]), $role, $user)]);
      campaign_respond($pdo, 200, $row["id"], $user);
    }
    if ($method === "DELETE") {
      $requireOwner();
      campaign_delete($pdo, (string)$row["id"]);
      respond(200, ["ok" => true]);
    }
    respond_error(405, "method_not_allowed");
  }

  $part = $tail[2];
  if ($part === "progress" && count($tail) === 3) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    $requireGm();
    rate_limit(1200, 3600, "campaign-progress");
    $body = parse_body();
    $listId = campaign_id_value($body["listId"] ?? null);
    if ($listId === null) respond_error(400, "invalid_campaign", ["message" => "Which module?"]);
    $opens = module_for_user($pdo, $listId, $user) !== null;
    $state = campaign_update($pdo, $row, function (array $state) use ($pdo, $listId, $body, $uid, $opens, $gmIds) {
      $i = array_search($listId, array_column($state["modules"], "listId"), true);
      if ($i === false) {
        if (count($state["modules"]) >= CAMPAIGN_LIMITS["modules"]) respond_error(409, "too_many_modules", ["max" => CAMPAIGN_LIMITS["modules"]]);
        $state["modules"][] = ["listId" => $listId, "sectionsDone" => [], "found" => [], "by" => $uid];
        $i = count($state["modules"]) - 1;
      }
      // Run here by a GM who has it, where the one who brought it in hasn't (any more): it's theirs that's shown.
      $by = campaign_brought_by($state["modules"][$i], $gmIds);
      if ($opens && $by !== $uid && module_for_user($pdo, $listId, ["id" => $by]) === null) $state["modules"][$i]["by"] = $uid;
      foreach (["found", "sectionsDone"] as $key) {
        $change = is_array($body[$key] ?? null) ? $body[$key] : [];
        $ids = array_diff(array_merge($state["modules"][$i][$key], campaign_ids($change["add"] ?? null)), campaign_ids($change["remove"] ?? null));
        $state["modules"][$i][$key] = array_slice(array_values(array_unique($ids)), 0, CAMPAIGN_LIMITS["ids"]);
      }
      if (array_key_exists("current", $body)) {
        $current = campaign_id_value($body["current"]);
        if ($current === null) unset($state["modules"][$i]["current"]);
        else $state["modules"][$i]["current"] = $current;
      }
      return $state;
    });
    $saved = campaign_row($pdo, $row["id"]);
    $module = $state["modules"][array_search($listId, array_column($state["modules"], "listId"), true)];
    unset($module["by"]);
    respond(200, ["module" => $module, "revision" => (int)$saved["revision"]]);
  }

  if ($part === "shown") {
    $requireGm();
    if (count($tail) === 3 && $method === "POST") {
      rate_limit(600, 3600, "campaign-shown");
      $item = campaign_clean_shown(parse_body());
      if ($item === null) respond_error(400, "invalid_campaign", ["message" => "What was shown needs a title."]);
      $item = ["id" => campaign_new_item_id()] + $item;
      campaign_update($pdo, $row, function (array $state) use ($item) {
        // Shown again: it moves to the end (newest), once.
        $same = fn($s) => $s["title"] === $item["title"] && ($s["text"] ?? null) === ($item["text"] ?? null) && ($s["imageUrl"] ?? null) === ($item["imageUrl"] ?? null) && ($s["to"] ?? null) === ($item["to"] ?? null);
        $state["shown"] = array_values(array_filter($state["shown"], fn($s) => !$same($s)));
        $state["shown"][] = $item;
        $state["shown"] = array_slice($state["shown"], -CAMPAIGN_LIMITS["shown"]);
        return $state;
      });
      respond(201, ["item" => $item]);
    }
    if (count($tail) === 4 && $method === "DELETE") {
      $itemId = (string)$tail[3];
      campaign_update($pdo, $row, function (array $state) use ($itemId) {
        $state["shown"] = array_values(array_filter($state["shown"], fn($s) => $s["id"] !== $itemId));
        return $state;
      });
      respond(200, ["ok" => true]);
    }
    respond_error(405, "method_not_allowed");
  }

  if ($part === "seats") {
    $requireGm();
    if (count($tail) === 3 && $method === "POST") {
      $name = campaign_str(parse_body()["name"] ?? null, 80);
      if ($name === null) respond_error(400, "invalid_seat", ["message" => "Give the player a name."]);
      $cap = campaign_seat_cap($pdo, $owner);
      campaign_update($pdo, $row, function (array $state) use ($name, $cap) {
        if (count($state["seats"]) >= $cap) respond_error(409, "campaign_full", ["max" => $cap]);
        $state["seats"][] = ["id" => campaign_new_item_id(), "name" => $name];
        return $state;
      });
      campaign_respond($pdo, 201, $row["id"], $user);
    }
    if (count($tail) !== 4) respond_error(404, "not_found");
    $seatId = (string)$tail[3];
    if ($method === "PUT") {
      $body = parse_body();
      $characterId = array_key_exists("characterId", $body) ? $body["characterId"] : false;
      if ($characterId !== false && $characterId !== null && !is_string($characterId)) respond_error(400, "invalid_seat");
      $name = array_key_exists("name", $body) ? campaign_str($body["name"], 80) : false;
      if ($name === null) respond_error(400, "invalid_seat", ["message" => "Give the player a name."]);
      campaign_update($pdo, $row, function (array $state) use ($pdo, $seatId, $body, $characterId, $name, $gmIds, $uid) {
        $i = campaign_seat_index($state, $seatId);
        $seat = $state["seats"][$i];
        if ($name !== false) $seat["name"] = $name;
        foreach (CAMPAIGN_VTT_LINKS as $vtt) {
          if (!array_key_exists($vtt, $body)) continue;
          unset($seat[$vtt]);
          $link = campaign_vtt_link($body[$vtt]);
          if ($link === null) continue;
          $seat[$vtt] = $link;
          // One seat a VTT player.
          foreach ($state["seats"] as $j => $other) if ($j !== $i && ($other[$vtt]["id"] ?? null) === $link["id"]) unset($state["seats"][$j][$vtt]);
        }
        if ($characterId !== false) {
          unset($seat["characterId"], $seat["pregenId"]);
          if ($characterId !== null) {
            // Your own or a pregen (held for this player), or the seat's player's.
            $mine = campaign_gm_owns_character($pdo, $characterId, in_array($characterId, $state["pregens"], true) ? $gmIds : [$uid]);
            if (!$mine && !(isset($seat["userId"]) && campaign_owns_character($pdo, $characterId, $seat["userId"]))) respond_error(404, "character_not_found", ["message" => "That's neither a GM's character nor this player's."]);
            $seat["characterId"] = $characterId;
            if ($mine && in_array($characterId, $state["pregens"], true)) $seat["pregenId"] = $characterId;
          }
        }
        $state["seats"][$i] = $seat;
        return $state;
      });
      campaign_respond($pdo, 200, $row["id"], $user);
    }
    if ($method === "DELETE") {
      $left = null;
      campaign_update($pdo, $row, function (array $state) use ($seatId, &$left) {
        $i = campaign_seat_index($state, $seatId);
        $left = $state["seats"][$i]["userId"] ?? null;
        array_splice($state["seats"], $i, 1);
        return $state;
      });
      if ($left !== null) $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u")->execute([":c" => $row["id"], ":u" => $left]);
      campaign_respond($pdo, 200, $row["id"], $user);
    }
    respond_error(405, "method_not_allowed");
  }

  if ($part === "invite" && count($tail) === 3) {
    $requireGm();
    if ($method === "POST") {
      rate_limit(60, 3600, "campaign-invite");
      $code = campaign_new_code();
      $pdo->prepare("UPDATE " . CAMPAIGNS_TABLE . " SET invite_code = :code, updated_at = :now WHERE id = :id")->execute([":code" => $code, ":now" => gmdate("c"), ":id" => $row["id"]]);
      respond(200, ["code" => $code]);
    }
    if ($method === "DELETE") {
      $pdo->prepare("UPDATE " . CAMPAIGNS_TABLE . " SET invite_code = NULL, updated_at = :now WHERE id = :id")->execute([":now" => gmdate("c"), ":id" => $row["id"]]);
      respond(200, ["code" => null]);
    }
    respond_error(405, "method_not_allowed");
  }

  if ($part === "character" && count($tail) === 3) {
    if ($method !== "PUT") respond_error(405, "method_not_allowed");
    if ($gm) respond_error(400, "not_a_player", ["message" => "The GM doesn't play a character in their own campaign."]);
    $body = parse_body();
    $state = campaign_state($row);
    $rule = $state["characterRule"];
    $seat = campaign_seat_of($state, $uid);
    if (!$seat) respond_error(409, "no_seat", ["message" => "You don't have a seat in this campaign."]);
    $pregenId = campaign_id_value($body["pregenId"] ?? null);
    $characterId = array_key_exists("characterId", $body) ? $body["characterId"] : false;
    $newCharacter = null;
    $newPregen = null;
    if ($pregenId !== null) {
      // A pregen of this campaign that no one else has, or the one the GM gave this seat: copied into your characters.
      if ($rule === "own") respond_error(403, "own_characters_only", ["message" => "This campaign's GM asks players to bring their own characters."]);
      $heldHere = ($seat["characterId"] ?? null) === $pregenId;
      if (!in_array($pregenId, $state["pregens"], true) && !$heldHere) respond_error(404, "character_not_found", ["message" => "That isn't one of this campaign's characters."]);
      foreach ($state["seats"] as $other) {
        if ($other["id"] !== $seat["id"] && (($other["pregenId"] ?? null) === $pregenId || ($other["characterId"] ?? null) === $pregenId)) respond_error(409, "pregen_taken", ["message" => "Someone else is playing that character."]);
      }
      $newCharacter = campaign_copy_character($pdo, $pregenId, $gmIds, $uid);
      $newPregen = $pregenId;
    } elseif ($characterId === null) {
      $newCharacter = null;
    } elseif (is_string($characterId)) {
      if ($rule === "pregens") respond_error(403, "pregens_only", ["message" => "This campaign's GM asks players to pick one of the campaign's characters."]);
      if (!campaign_owns_character($pdo, $characterId, $uid)) respond_error(404, "character_not_found", ["message" => "That isn't one of your saved characters."]);
      $newCharacter = $characterId;
    } else respond_error(400, "invalid_campaign", ["message" => "Which character?"]);
    campaign_update($pdo, $row, function (array $state) use ($uid, $newCharacter, $newPregen) {
      $seat = campaign_seat_of($state, $uid);
      if (!$seat) respond_error(409, "no_seat");
      $i = campaign_seat_index($state, $seat["id"]);
      unset($state["seats"][$i]["characterId"], $state["seats"][$i]["pregenId"]);
      if ($newCharacter !== null) $state["seats"][$i]["characterId"] = $newCharacter;
      if ($newPregen !== null) $state["seats"][$i]["pregenId"] = $newPregen;
      return $state;
    });
    campaign_respond($pdo, 200, $row["id"], $user);
  }

  if ($part === "members" && count($tail) === 4) {
    $target = (string)$tail[3];
    $targetRole = campaign_member_role($pdo, (string)$row["id"], $target);
    if ($method === "DELETE") {
      if ($target === $owner) $isOwner ? respond_error(409, "owner_cannot_leave", ["message" => "Hand the campaign to a co-GM first, or delete it."]) : respond_error(403, "owner_only");
      // Anyone may leave; GMs remove players; only the owner removes a co-GM.
      if ($target !== $uid && !($gm && $targetRole !== "gm") && !($isOwner && $targetRole === "gm")) respond_error(403, $gm ? "owner_only" : "gm_only");
      if ($targetRole !== null) campaign_remove_member($pdo, $row, $target);
      respond(200, ["ok" => true]);
    }
    if ($method === "PUT") {
      $requireOwner();
      $newRole = parse_body()["role"] ?? null;
      if (!in_array($newRole, ["gm", "player"], true)) respond_error(400, "invalid_role");
      if ($targetRole === null) respond_error(404, "not_a_member", ["message" => "They aren't in this campaign."]);
      if ($newRole === $targetRole) campaign_respond($pdo, 200, $row["id"], $user);
      if ($newRole === "gm") {
        if (count($gmIds) - 1 >= CAMPAIGN_COGMS_MAX) respond_error(409, "too_many_gms", ["max" => CAMPAIGN_COGMS_MAX, "message" => "A campaign has up to " . CAMPAIGN_COGMS_MAX . " co-GMs."]);
        // A GM doesn't sit at the table: their seat opens up. Their own character leaves with them (whoever sits there next could
        // copy it); one the GMs held for the seat stays.
        campaign_update($pdo, $row, function (array $state) use ($pdo, $target) {
          foreach ($state["seats"] as $i => $seat) {
            if (($seat["userId"] ?? null) !== $target) continue;
            unset($state["seats"][$i]["userId"]);
            if (isset($seat["characterId"]) && campaign_owns_character($pdo, $seat["characterId"], $target)) unset($state["seats"][$i]["characterId"], $state["seats"][$i]["pregenId"]);
          }
          return $state;
        });
      } else {
        // A player again: a new seat (when there's room).
        $cap = campaign_seat_cap($pdo, $owner);
        $displayName = user_display_names($pdo, [$target])[$target] ?? null;
        campaign_update($pdo, $row, function (array $state) use ($cap, $target, $displayName) {
          if (count($state["seats"]) >= $cap) respond_error(409, "campaign_full", ["max" => $cap]);
          $state["seats"][] = ["id" => campaign_new_item_id(), "name" => $displayName ?? "Player", "userId" => $target];
          return $state;
        });
      }
      $pdo->prepare("UPDATE " . CAMPAIGN_MEMBERS_TABLE . " SET role = :r WHERE campaign_id = :c AND user_id = :u")->execute([":r" => $newRole, ":c" => $row["id"], ":u" => $target]);
      campaign_respond($pdo, 200, $row["id"], $user);
    }
    respond_error(405, "method_not_allowed");
  }

  if ($part === "transfer" && count($tail) === 3) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    $requireOwner();
    $target = (string)(parse_body()["userId"] ?? "");
    if (campaign_member_role($pdo, (string)$row["id"], $target) !== "gm") respond_error(409, "not_a_cogm", ["message" => "Make them a co-GM first."]);
    if (!campaign_has_room_to_own($pdo, $target)) respond_error(409, "too_many_campaigns", ["max" => CAMPAIGNS_OWNED_MAX, "message" => "They already run " . CAMPAIGNS_OWNED_MAX . " campaigns."]);
    campaign_transfer($pdo, (string)$row["id"], $uid, $target, true);
    campaign_respond($pdo, 200, $row["id"], $user);
  }

  if ($part === "party" && count($tail) === 3) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    rate_limit(1200, 3600, "campaign-party");
    campaign_party_change($pdo, $row, $uid, parse_body());
  }

  if ($part === "downtime") campaign_downtime_route($pdo, $row, $tail, $method, $gm, $uid, $user);

  if ($part === "journal") campaign_journal_route($pdo, $row, $tail, $method, $gm, $uid);

  if ($part === "transcribinator" || $part === "recaps") campaign_transcribinator_route($pdo, $row, $tail, $method, $gm, $uid, $gmIds);

  respond_error(404, "not_found");
}

// ---- the party -------------------------------------------------------------------------------------

/** "Medkit ×2" */
function campaign_party_item_text(array $item): string {
  return $item["name"] . (($item["quantity"] ?? 1) > 1 ? " ×" . $item["quantity"] : "");
}
function campaign_credits_text(int $n): string {
  return number_format($n) . " cr";
}

/** Applies one party change (sdk withCampaignPartyChange does the same in the browser) and responds { party, taken? }. */
function campaign_party_change(PDO $pdo, array $row, string $uid, array $body): void {
  $op = $body["op"] ?? null;
  $taken = null;
  $state = campaign_update($pdo, $row, function (array $state) use ($pdo, $uid, $body, $op, &$taken) {
    $party = $state["party"];
    $by = campaign_actor_name($pdo, $state, $uid);
    $note = null;
    switch ($op) {
      case "credits":
        $add = campaign_int($body["add"] ?? null, -CAMPAIGN_LIMITS["credits"], CAMPAIGN_LIMITS["credits"], null);
        if (!$add) respond_error(400, "invalid_party", ["message" => "How many credits?"]);
        if ($party["credits"] + $add < 0) respond_error(409, "not_enough_credits", ["message" => "The party has " . campaign_credits_text($party["credits"]) . ".", "credits" => $party["credits"]]);
        $party["credits"] = min(CAMPAIGN_LIMITS["credits"], $party["credits"] + $add);
        $note = $add > 0 ? "put in " . campaign_credits_text($add) : "took " . campaign_credits_text(-$add);
        break;
      case "add":
        $items = [];
        foreach (is_array($body["items"] ?? null) && array_is_list($body["items"]) ? $body["items"] : [] as $raw) {
          $item = is_array($raw) ? campaign_clean_party_item($raw) : null;
          if ($item !== null) $items[] = ["id" => campaign_new_item_id()] + $item;
        }
        $credits = campaign_int($body["credits"] ?? null, 0, CAMPAIGN_LIMITS["credits"], 0);
        if (!$items && !$credits) respond_error(400, "invalid_party", ["message" => "Nothing to put in the stash."]);
        if (count($party["items"]) + count($items) > CAMPAIGN_LIMITS["partyItems"]) respond_error(409, "party_full", ["max" => CAMPAIGN_LIMITS["partyItems"], "message" => "The stash holds up to " . CAMPAIGN_LIMITS["partyItems"] . " things."]);
        $party["items"] = array_merge($party["items"], $items);
        $party["credits"] = min(CAMPAIGN_LIMITS["credits"], $party["credits"] + $credits);
        $what = array_map("campaign_party_item_text", $items);
        if ($credits) $what[] = campaign_credits_text($credits);
        $from = campaign_str($body["from"] ?? null, 80);
        $note = "put in " . implode(", ", $what) . ($from !== null ? " from {$from}" : "");
        break;
      case "quantity":
        $itemId = (string)($body["itemId"] ?? "");
        $i = array_search($itemId, array_column($party["items"], "id"), true);
        if ($i === false) respond_error(404, "item_not_found", ["message" => "That's no longer in the stash."]);
        $quantity = campaign_int($body["quantity"] ?? null, 0, 999, null);
        if ($quantity === null) respond_error(400, "invalid_party");
        $item = $party["items"][$i];
        if ($quantity === 0) {
          array_splice($party["items"], $i, 1);
          $note = "took out " . campaign_party_item_text($item);
        } else {
          if ($quantity > 1) $party["items"][$i]["quantity"] = $quantity;
          else unset($party["items"][$i]["quantity"]);
          $note = "made it " . campaign_party_item_text($party["items"][$i]) . " (was " . ($item["quantity"] ?? 1) . ")";
        }
        break;
      case "take":
        $ids = campaign_ids($body["itemIds"] ?? null);
        $credits = campaign_int($body["credits"] ?? null, 0, CAMPAIGN_LIMITS["credits"], 0);
        if ($credits > $party["credits"]) respond_error(409, "not_enough_credits", ["message" => "The party has " . campaign_credits_text($party["credits"]) . ".", "credits" => $party["credits"]]);
        $taken = array_values(array_filter($party["items"], fn($it) => in_array($it["id"], $ids, true)));
        if (!$taken && !$credits) respond_error(404, "item_not_found", ["message" => "That's no longer in the stash."]);
        $party["items"] = array_values(array_filter($party["items"], fn($it) => !in_array($it["id"], $ids, true)));
        $party["credits"] -= $credits;
        $what = array_map("campaign_party_item_text", $taken);
        if ($credits) $what[] = campaign_credits_text($credits);
        $to = campaign_str($body["to"] ?? null, 80);
        $note = "took out " . implode(", ", $what) . ($to !== null ? " to {$to}" : "");
        break;
      case "ship":
        $ship = $body["ship"] ?? null;
        if ($ship === null) {
          unset($party["ship"]);
          $note = "cleared the ship";
        } else {
          $name = is_array($ship) ? campaign_str($ship["name"] ?? null, 120) : null;
          if ($name === null) respond_error(400, "invalid_party", ["message" => "Name the ship."]);
          $before = $party["ship"] ?? null;
          $party["ship"] = ["name" => $name];
          if (($notes = campaign_str($ship["notes"] ?? null, CAMPAIGN_LIMITS["text"])) !== null) $party["ship"]["notes"] = $notes;
          $note = $before === null ? "named the ship {$name}" : ($before["name"] !== $name ? "renamed the ship {$name}" : "changed the ship's notes");
        }
        break;
      default:
        respond_error(400, "invalid_party", ["message" => "Unknown change."]);
    }
    $party["history"][] = ["at" => gmdate("c"), "by" => $by, "text" => $note];
    $party["history"] = array_slice($party["history"], -CAMPAIGN_LIMITS["partyHistory"]);
    $state["party"] = $party;
    return $state;
  });
  respond(200, ["party" => $state["party"]] + ($taken !== null ? ["taken" => $taken] : []));
}

// ---- downtime ----------------------------------------------------------------------------------------

function campaign_downtime_route(PDO $pdo, array $row, array $tail, string $method, bool $gm, string $uid, array $user): void {
  rate_limit(600, 3600, "campaign-downtime");
  if (count($tail) === 3) {
    if ($method !== "PUT") respond_error(405, "method_not_allowed");
    if (!$gm) respond_error(403, "gm_only");
    $body = parse_body();
    campaign_update($pdo, $row, function (array $state) use ($body) {
      if (array_key_exists("open", $body)) $state["downtime"]["open"] = $body["open"] === true;
      if (in_array($body["visibility"] ?? null, ["private", "table"], true)) $state["downtime"]["visibility"] = $body["visibility"];
      if (array_key_exists("note", $body)) {
        unset($state["downtime"]["note"]);
        if (($note = campaign_str($body["note"], 1000)) !== null) $state["downtime"]["note"] = $note;
      }
      if (($body["clearDone"] ?? false) === true) $state["downtime"]["actions"] = array_values(array_filter($state["downtime"]["actions"], fn($a) => !$a["done"]));
      return $state;
    });
    campaign_respond($pdo, 200, $row["id"], $user);
  }
  if (($tail[3] ?? null) !== "actions") respond_error(404, "not_found");
  $body = $method === "DELETE" ? [] : parse_body();
  if (count($tail) === 4) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    $text = campaign_str($body["text"] ?? null, CAMPAIGN_LIMITS["downtimeText"]);
    if ($text === null) respond_error(400, "invalid_downtime", ["message" => "What does your character do?"]);
    campaign_update($pdo, $row, function (array $state) use ($gm, $uid, $body, $text) {
      if ($gm) {
        $seatId = (string)($body["seatId"] ?? "");
        campaign_seat_index($state, $seatId);
      } else {
        $seat = campaign_seat_of($state, $uid);
        if (!$seat) respond_error(409, "no_seat", ["message" => "You don't have a seat in this campaign."]);
        if (!$state["downtime"]["open"]) respond_error(409, "downtime_closed", ["message" => "The GM hasn't opened downtime."]);
        $seatId = $seat["id"];
      }
      if (count(array_filter($state["downtime"]["actions"], fn($a) => $a["seatId"] === $seatId)) >= CAMPAIGN_LIMITS["downtimePerSeat"]) respond_error(409, "too_many_actions", ["max" => CAMPAIGN_LIMITS["downtimePerSeat"]]);
      if (count($state["downtime"]["actions"]) >= CAMPAIGN_LIMITS["downtimeActions"]) respond_error(409, "too_many_actions", ["max" => CAMPAIGN_LIMITS["downtimeActions"]]);
      $state["downtime"]["actions"][] = ["id" => campaign_new_item_id(), "seatId" => $seatId, "text" => $text, "done" => false, "resultShown" => false];
      return $state;
    });
    campaign_respond($pdo, 201, $row["id"], $user);
  }
  if (count($tail) !== 5) respond_error(404, "not_found");
  $actionId = (string)$tail[4];
  if ($method !== "PUT" && $method !== "DELETE") respond_error(405, "method_not_allowed");
  campaign_update($pdo, $row, function (array $state) use ($gm, $uid, $body, $actionId, $method) {
    $i = array_search($actionId, array_column($state["downtime"]["actions"], "id"), true);
    if ($i === false) respond_error(404, "action_not_found");
    $action = $state["downtime"]["actions"][$i];
    if (!$gm) {
      $seat = campaign_seat_of($state, $uid);
      if (!$seat || $seat["id"] !== $action["seatId"]) respond_error(404, "action_not_found");
      if ($action["done"]) respond_error(409, "action_done", ["message" => "The GM has answered that one."]);
    }
    if ($method === "DELETE") {
      array_splice($state["downtime"]["actions"], $i, 1);
      return $state;
    }
    if (array_key_exists("text", $body)) {
      $text = campaign_str($body["text"], CAMPAIGN_LIMITS["downtimeText"]);
      if ($text === null) respond_error(400, "invalid_downtime", ["message" => "What does your character do?"]);
      $action["text"] = $text;
    }
    if ($gm && array_key_exists("result", $body)) {
      unset($action["result"]);
      if (($result = campaign_str($body["result"], CAMPAIGN_LIMITS["downtimeText"])) !== null) $action["result"] = $result;
    }
    if ($gm && array_key_exists("done", $body)) $action["done"] = $body["done"] === true;
    if ($gm && array_key_exists("resultShown", $body)) $action["resultShown"] = $body["resultShown"] === true;
    $state["downtime"]["actions"][$i] = $action;
    return $state;
  });
  campaign_respond($pdo, 200, $row["id"], $user);
}

// ---- journal -----------------------------------------------------------------------------------------

function campaign_journal_public(array $r, string $uid, array $names): array {
  return [
    "id" => $r["id"],
    "authorId" => $r["user_id"],
    "authorName" => $names[$r["user_id"]] ?? null,
    "title" => $r["title"],
    "text" => $r["body"],
    "shared" => (int)$r["shared"] === 1,
    "mine" => $r["user_id"] === $uid,
    "createdAt" => $r["created_at"],
    "updatedAt" => $r["updated_at"],
  ];
}

/** Authors' names as the table knows them: their seat's name, else their account's. */
function campaign_journal_names(PDO $pdo, array $row, array $userIds): array {
  $names = user_display_names($pdo, $userIds);
  foreach (campaign_state($row)["seats"] as $seat) if (isset($seat["userId"]) && in_array($seat["userId"], $userIds, true)) $names[$seat["userId"]] = $seat["name"];
  return $names;
}

function campaign_journal_route(PDO $pdo, array $row, array $tail, string $method, bool $gm, string $uid): void {
  $table = CAMPAIGN_JOURNAL_TABLE;
  $cid = (string)$row["id"];
  $fields = function (array $body, bool $partial): array {
    $out = [];
    if (!$partial || array_key_exists("title", $body)) $out["title"] = campaign_str($body["title"] ?? null, 200) ?? "Untitled";
    if (!$partial || array_key_exists("text", $body)) $out["body"] = campaign_str($body["text"] ?? null, CAMPAIGN_LIMITS["journalText"]) ?? "";
    if (!$partial || array_key_exists("shared", $body)) $out["shared"] = ($body["shared"] ?? false) === true ? 1 : 0;
    return $out;
  };
  $one = function (string $id) use ($pdo, $table, $cid): array {
    $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE id = :id AND campaign_id = :c");
    $stmt->execute([":id" => $id, ":c" => $cid]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) respond_error(404, "entry_not_found");
    return $r;
  };
  $out = fn(array $r) => campaign_journal_public($r, $uid, campaign_journal_names($pdo, $row, [$r["user_id"]]));
  if (count($tail) === 3) {
    if ($method === "GET") {
      $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE campaign_id = :c AND (user_id = :u OR shared = 1) ORDER BY updated_at DESC");
      $stmt->execute([":c" => $cid, ":u" => $uid]);
      $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
      $names = campaign_journal_names($pdo, $row, array_values(array_unique(array_column($rows, "user_id"))));
      respond(200, ["items" => array_map(fn($r) => campaign_journal_public($r, $uid, $names), $rows)]);
    }
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    rate_limit(300, 3600, "campaign-journal");
    $count = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE campaign_id = :c AND user_id = :u");
    $count->execute([":c" => $cid, ":u" => $uid]);
    if ((int)$count->fetchColumn() >= CAMPAIGN_LIMITS["journal"]) respond_error(409, "journal_full", ["max" => CAMPAIGN_LIMITS["journal"], "message" => "You have " . CAMPAIGN_LIMITS["journal"] . " journal entries in this campaign: remove one first."]);
    $f = $fields(parse_body(), false);
    if ($f["body"] === "" && $f["title"] === "Untitled") respond_error(400, "invalid_entry", ["message" => "Write something first."]);
    $id = uuid4();
    $now = gmdate("c");
    $pdo->prepare("INSERT INTO {$table} (id, campaign_id, user_id, title, body, shared, created_at, updated_at) VALUES (:id, :c, :u, :t, :b, :s, :now, :now2)")
      ->execute([":id" => $id, ":c" => $cid, ":u" => $uid, ":t" => $f["title"], ":b" => $f["body"], ":s" => $f["shared"], ":now" => $now, ":now2" => $now]);
    respond(201, ["entry" => $out($one($id))]);
  }
  if (count($tail) !== 4) respond_error(404, "not_found");
  $entry = $one((string)$tail[3]);
  $mine = $entry["user_id"] === $uid;
  if ($method === "PUT") {
    if (!$mine) respond_error($entry["shared"] ? 403 : 404, $entry["shared"] ? "not_yours" : "entry_not_found");
    rate_limit(600, 3600, "campaign-journal-edit");
    $f = $fields(parse_body(), true);
    $sets = ["updated_at = :now"];
    $params = [":now" => gmdate("c"), ":id" => $entry["id"]];
    foreach ($f as $k => $v) {
      $sets[] = "{$k} = :{$k}";
      $params[":{$k}"] = $v;
    }
    $pdo->prepare("UPDATE {$table} SET " . implode(", ", $sets) . " WHERE id = :id")->execute($params);
    respond(200, ["entry" => $out($one($entry["id"]))]);
  }
  if ($method === "DELETE") {
    // The author, or a GM tidying up what was shared with the table.
    if (!$mine && !($gm && (int)$entry["shared"] === 1)) respond_error($entry["shared"] ? 403 : 404, $entry["shared"] ? "not_yours" : "entry_not_found");
    $pdo->prepare("DELETE FROM {$table} WHERE id = :id")->execute([":id" => $entry["id"]]);
    respond(200, ["ok" => true]);
  }
  respond_error(405, "method_not_allowed");
}
