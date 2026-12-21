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
//   DELETE /campaigns/:id/members/:userId     GM removes a player (their seat stays, open), or a player leaves
//   DELETE /campaigns/:id                     GM
//
// state (cleaned by campaign_clean_state): {
//   modules: [{ listId, sectionsDone: [id], found: [clue id], current?: section id }],
//   quests: [{ id, title, notes?, status: open|done|failed, shown }],
//   log: [{ id, kind: session|milestone, date (YYYY-MM-DD), title, text?, shown }],
//   factions: [{ id, name, standing -3..3, notes?, shown }],
//   seats: [{ id, name, userId?, characterId?, pregenId?, obr?: { id, name } }],
//   characterRule: own|pregens|either (what players may pick), pregens: [GM's character id],
//   shown: [{ id, kind, title, text?, imageUrl?, listId?, to?: [VTT player id], at }] (newest last),
//   notes? (GM only) }
//
// Seats: 12 a campaign, 48 when the GM has paid for anything (supporters.php).

const CAMPAIGNS_TABLE = "campaigns";
const CAMPAIGN_MEMBERS_TABLE = "campaign_members";
const CAMPAIGNS_OWNED_MAX = 20;
const CAMPAIGN_SEATS_FREE = 12;
const CAMPAIGN_SEATS_PAID = 48;
const CAMPAIGNS_JOINED_MAX = 50;
const CAMPAIGN_STATE_MAX = 262144;
const CAMPAIGN_LIMITS = ["modules" => 10, "ids" => 500, "quests" => 100, "log" => 200, "factions" => 40, "text" => 4000, "notes" => 20000, "pregens" => 30, "shown" => 150, "shownText" => 3000];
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
/** Unique ids from a list, up to the limit. */
function campaign_ids($raw): array {
  if (!is_array($raw)) return [];
  $out = [];
  foreach ($raw as $v) {
    if (($id = campaign_id_value($v)) !== null) $out[$id] = true;
    if (count($out) >= CAMPAIGN_LIMITS["ids"]) break;
  }
  return array_keys($out);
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
    $state["modules"][] = $module;
  }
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
    $obr = $seat["obr"] ?? null;
    if (is_array($obr) && is_string($obr["id"] ?? null) && $obr["id"] !== "" && strlen($obr["id"]) <= 128) $out["obr"] = ["id" => $obr["id"], "name" => campaign_str($obr["name"] ?? null, 80) ?? ""];
    return $out;
  });
  $state["characterRule"] = in_array($raw["characterRule"] ?? null, CAMPAIGN_CHARACTER_RULES, true) ? $raw["characterRule"] : "either";
  $state["pregens"] = array_slice(campaign_ids($raw["pregens"] ?? null), 0, CAMPAIGN_LIMITS["pregens"]);
  $state["shown"] = campaign_items($raw["shown"] ?? null, CAMPAIGN_LIMITS["shown"], "campaign_clean_shown");
  if (($notes = campaign_str($raw["notes"] ?? null, CAMPAIGN_LIMITS["notes"])) !== null) $state["notes"] = $notes;
  if (strlen(json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > CAMPAIGN_STATE_MAX) respond_error(413, "campaign_too_large");
  return $state;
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

/** What a player sees of the state: shown quests, log entries, factions and what was shown to them; no GM notes, progress or pregens' ids. */
function campaign_player_state(array $state, ?array $seat): array {
  $shown = fn(array $items) => array_values(array_filter($items, fn($i) => ($i["shown"] ?? false) === true));
  $obrId = $seat["obr"]["id"] ?? null;
  return [
    "modules" => array_map(fn($m) => ["listId" => $m["listId"]], $state["modules"] ?? []),
    "quests" => $shown($state["quests"] ?? []),
    "log" => $shown($state["log"] ?? []),
    "factions" => $shown($state["factions"] ?? []),
    "characterRule" => $state["characterRule"] ?? "either",
    // Shown to the whole table, or to this player's VTT player.
    "shown" => array_values(array_filter($state["shown"] ?? [], fn($s) => !isset($s["to"]) || ($obrId !== null && in_array($obrId, $s["to"], true)))),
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

function campaign_is_member(PDO $pdo, string $campaignId, string $userId): bool {
  $stmt = $pdo->prepare("SELECT 1 FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u");
  $stmt->execute([":c" => $campaignId, ":u" => $userId]);
  return (bool)$stmt->fetchColumn();
}

/** The campaign and the viewer's role in it ("gm" | "player"), or 404. */
function campaign_for_member(PDO $pdo, string $id, array $user): array {
  $row = campaign_row($pdo, $id);
  if ($row && $row["owner_user_id"] === $user["id"]) return [$row, "gm"];
  if ($row && campaign_is_member($pdo, $id, (string)$user["id"])) return [$row, "player"];
  respond_error(404, "not_found");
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

function campaign_public(PDO $pdo, array $row, string $role, array $user): array {
  $state = campaign_state($row);
  $gm = $role === "gm";
  $owner = (string)$row["owner_user_id"];
  $mySeat = $gm ? null : campaign_seat_of($state, (string)$user["id"]);
  $characters = campaign_characters($pdo, array_merge(array_column($state["seats"], "characterId"), $state["pregens"]));
  $names = user_display_names($pdo, array_merge([$owner], array_values(array_filter(array_column($state["seats"], "userId")))));
  $taken = array_flip(array_filter(array_merge(array_column($state["seats"], "pregenId"), array_column($state["seats"], "characterId"))));
  $seats = array_map(function ($seat) use ($characters, $names, $owner, $gm) {
    $c = isset($seat["characterId"]) ? ($characters[$seat["characterId"]] ?? null) : null;
    // A character counts when it belongs to the seat's player or to the GM.
    $ok = $c && ($c["owner"] === $owner || (isset($seat["userId"]) && $c["owner"] === $seat["userId"]));
    $out = [
      "id" => $seat["id"],
      "name" => $seat["name"],
      "userId" => $seat["userId"] ?? null,
      "accountName" => isset($seat["userId"]) ? ($names[$seat["userId"]] ?? null) : null,
      "character" => $ok ? ["id" => $seat["characterId"], "name" => $c["name"], "gmHeld" => $c["owner"] === $owner, "shared" => $c["shared"]] : null,
    ];
    if (isset($seat["pregenId"])) $out["pregenId"] = $seat["pregenId"];
    if ($gm && isset($seat["obr"])) $out["obr"] = $seat["obr"];
    return $out;
  }, $state["seats"]);
  $pregens = [];
  if ($gm || $state["characterRule"] !== "own") {
    foreach ($state["pregens"] as $pid) {
      $c = $characters[$pid] ?? null;
      if ($c && $c["owner"] === $owner) $pregens[] = ["id" => $pid, "name" => $c["name"], "taken" => isset($taken[$pid])];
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
    "seats" => $seats,
    "pregens" => $pregens,
    "limits" => ["seats" => campaign_seat_cap($pdo, $owner)],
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
  $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :id")->execute([":id" => $id]);
  $pdo->prepare("DELETE FROM " . CAMPAIGNS_TABLE . " WHERE id = :id")->execute([":id" => $id]);
}

/** A player leaves (or is removed): their seat stays, open (the GM may still run them, or someone takes it), with a GM-held character only. */
function campaign_remove_member(PDO $pdo, array $row, string $target): void {
  $owner = (string)$row["owner_user_id"];
  campaign_update($pdo, $row, function (array $state) use ($target, $owner, $pdo) {
    foreach ($state["seats"] as $i => $seat) {
      if (($seat["userId"] ?? null) !== $target) continue;
      unset($state["seats"][$i]["userId"]);
      if (isset($seat["characterId"]) && !campaign_owns_character($pdo, $seat["characterId"], $owner)) unset($state["seats"][$i]["characterId"], $state["seats"][$i]["pregenId"]);
    }
    return $state;
  });
  $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u")->execute([":c" => $row["id"], ":u" => $target]);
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

/** A copy of one of the GM's characters (a pregen) in a player's own characters; its id. */
function campaign_copy_character(PDO $pdo, string $characterId, string $ownerId, string $toUserId): string {
  $stmt = $pdo->prepare("SELECT name, data FROM characters WHERE id = :id AND owner_user_id = :o");
  $stmt->execute([":id" => $characterId, ":o" => $ownerId]);
  $src = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$src) respond_error(404, "character_not_found", ["message" => "That character isn't there any more."]);
  require_owner_room($pdo, "characters", ["id" => $toUserId], CHARACTERS_MAX_PER_USER, "character_limit", "characters");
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
      $stmt = $pdo->prepare("SELECT c.id, c.name, c.description, c.owner_user_id, c.updated_at, c.state FROM " . CAMPAIGNS_TABLE . " c WHERE c.owner_user_id = :u OR EXISTS (SELECT 1 FROM " . CAMPAIGN_MEMBERS_TABLE . " m WHERE m.campaign_id = c.id AND m.user_id = :u2) ORDER BY c.updated_at DESC");
      $stmt->execute([":u" => $uid, ":u2" => $uid]);
      respond(200, ["items" => array_map(fn($r) => ["id" => $r["id"], "name" => $r["name"], "description" => $r["description"], "role" => $r["owner_user_id"] === $uid ? "gm" : "player", "players" => count(json_decode((string)$r["state"], true)["seats"] ?? []), "updatedAt" => $r["updated_at"]], $stmt->fetchAll(PDO::FETCH_ASSOC))]);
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

  [$row, $role] = campaign_for_member($pdo, (string)$tail[1], $user);
  $gm = $role === "gm";
  $owner = (string)$row["owner_user_id"];
  $requireGm = function () use ($gm): void {
    if (!$gm) respond_error(403, "gm_only", ["message" => "Only the campaign's GM can do that."]);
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
      $current = campaign_state($row);
      $state = array_key_exists("state", $body) ? campaign_clean_state($body["state"]) : $current;
      // Seats and what was shown have their own routes (players and the VTT change them too).
      $state["seats"] = $current["seats"];
      $state["shown"] = $current["shown"];
      // Pregens: the GM's own characters.
      $state["pregens"] = array_values(array_filter($state["pregens"], fn($id) => campaign_owns_character($pdo, $id, $owner)));
      if (!campaign_save_state($pdo, $row, $state, $fields)) respond(409, ["error" => "campaign_changed", "campaign" => campaign_public($pdo, campaign_row($pdo, $row["id"]), $role, $user)]);
      campaign_respond($pdo, 200, $row["id"], $user);
    }
    if ($method === "DELETE") {
      $requireGm();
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
    $state = campaign_update($pdo, $row, function (array $state) use ($listId, $body) {
      $i = array_search($listId, array_column($state["modules"], "listId"), true);
      if ($i === false) {
        if (count($state["modules"]) >= CAMPAIGN_LIMITS["modules"]) respond_error(409, "too_many_modules", ["max" => CAMPAIGN_LIMITS["modules"]]);
        $state["modules"][] = ["listId" => $listId, "sectionsDone" => [], "found" => []];
        $i = count($state["modules"]) - 1;
      }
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
      campaign_update($pdo, $row, function (array $state) use ($pdo, $seatId, $body, $characterId, $name, $owner) {
        $i = campaign_seat_index($state, $seatId);
        $seat = $state["seats"][$i];
        if ($name !== false) $seat["name"] = $name;
        if (array_key_exists("obr", $body)) {
          $obr = $body["obr"];
          unset($seat["obr"]);
          if (is_array($obr) && is_string($obr["id"] ?? null) && $obr["id"] !== "") {
            $seat["obr"] = ["id" => substr($obr["id"], 0, 128), "name" => campaign_str($obr["name"] ?? null, 80) ?? ""];
            // One seat a VTT player.
            foreach ($state["seats"] as $j => $other) if ($j !== $i && ($other["obr"]["id"] ?? null) === $seat["obr"]["id"]) unset($state["seats"][$j]["obr"]);
          }
        }
        if ($characterId !== false) {
          unset($seat["characterId"], $seat["pregenId"]);
          if ($characterId !== null) {
            // The GM's own (a pregen they hold for this player), or the seat's player's.
            $mine = campaign_owns_character($pdo, $characterId, $owner);
            if (!$mine && !(isset($seat["userId"]) && campaign_owns_character($pdo, $characterId, $seat["userId"]))) respond_error(404, "character_not_found", ["message" => "That's neither your character nor this player's."]);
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
      $newCharacter = campaign_copy_character($pdo, $pregenId, $owner, $uid);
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
    if ($method !== "DELETE") respond_error(405, "method_not_allowed");
    $target = (string)$tail[3];
    if (!$gm && $target !== $uid) respond_error(403, "gm_only");
    campaign_remove_member($pdo, $row, $target);
    respond(200, ["ok" => true]);
  }

  respond_error(404, "not_found");
}
