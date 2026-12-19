<?php

declare(strict_types=1);

// Campaigns: a GM's long-running game. Players join with an invite code and attach a character;
// the campaign keeps the table's long-term progress (modules being run: sections done, clues found,
// where play is; quests; the session log and milestones; faction standing; GM notes). Live play
// state (clocks, the round) stays in the VTT room; the VTT records progress here as it happens.
// Players see the campaign without the GM's notes, module progress or anything not shown to them.
//
//   GET    /campaigns                         { items: [{ id, name, description, role, players, updatedAt }] }
//   POST   /campaigns                         { name, description? }                          201 { campaign }
//   GET    /campaigns/:id                     { campaign } (a player's view for players)
//   PUT    /campaigns/:id                     { name?, description?, state?, revision? }       GM; 409 { campaign } when revision is stale
//   POST   /campaigns/:id/progress            { listId, found?: {add?, remove?}, sectionsDone?: {add?, remove?}, current? }
//                                             GM; merged on the server (no revision), so a VTT and the builder can both write
//   POST   /campaigns/:id/invite              new invite code { code }; DELETE turns invites off            GM
//   POST   /campaigns/join                    { code }                                         { campaign }
//   PUT    /campaigns/:id/character           { characterId | null }: one of your own characters             player
//   DELETE /campaigns/:id/members/:userId     GM removes a player, or a player leaves
//   DELETE /campaigns/:id                     GM
//
// state (cleaned by campaign_clean_state): {
//   modules: [{ listId, sectionsDone: [id], found: [clue id], current?: section id }],
//   quests: [{ id, title, notes?, status: open|done|failed, shown }],
//   log: [{ id, kind: session|milestone, date (YYYY-MM-DD), title, text?, shown }],
//   factions: [{ id, name, standing -3..3, notes?, shown }],
//   notes? (GM only) }

const CAMPAIGNS_TABLE = "campaigns";
const CAMPAIGN_MEMBERS_TABLE = "campaign_members";
const CAMPAIGNS_OWNED_MAX = 20;
const CAMPAIGN_PLAYERS_MAX = 12;
const CAMPAIGNS_JOINED_MAX = 50;
const CAMPAIGN_STATE_MAX = 65536;
const CAMPAIGN_LIMITS = ["modules" => 10, "ids" => 500, "quests" => 100, "log" => 200, "factions" => 40, "text" => 4000, "notes" => 20000];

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
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(CAMPAIGN_MEMBERS_TABLE)} (
  campaign_id {$key} NOT NULL,
  user_id {$key} NOT NULL,
  character_id {$key} NULL,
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
  if (($notes = campaign_str($raw["notes"] ?? null, CAMPAIGN_LIMITS["notes"])) !== null) $state["notes"] = $notes;
  if (strlen(json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > CAMPAIGN_STATE_MAX) respond_error(413, "campaign_too_large");
  return $state;
}

/** What players see of the state: shown quests, log entries and factions; no GM notes or module progress. */
function campaign_player_state(array $state): array {
  $shown = fn(array $items) => array_values(array_filter($items, fn($i) => ($i["shown"] ?? false) === true));
  return ["modules" => array_map(fn($m) => ["listId" => $m["listId"]], $state["modules"] ?? []), "quests" => $shown($state["quests"] ?? []), "log" => $shown($state["log"] ?? []), "factions" => $shown($state["factions"] ?? [])];
}

// ---- reads --------------------------------------------------------------------------------------

function campaign_row(PDO $pdo, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM " . CAMPAIGNS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $id]);
  return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The campaign and the viewer's role in it ("gm" | "player"), or 404. */
function campaign_for_member(PDO $pdo, string $id, array $user): array {
  $row = campaign_row($pdo, $id);
  if ($row && $row["owner_user_id"] === $user["id"]) return [$row, "gm"];
  if ($row) {
    $stmt = $pdo->prepare("SELECT 1 FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u");
    $stmt->execute([":c" => $id, ":u" => $user["id"]]);
    if ($stmt->fetchColumn()) return [$row, "player"];
  }
  respond_error(404, "not_found");
}

function campaign_members(PDO $pdo, array $row): array {
  $stmt = $pdo->prepare("SELECT m.user_id, m.character_id, m.joined_at, c.name AS character_name, c.visibility AS character_visibility FROM " . CAMPAIGN_MEMBERS_TABLE . " m LEFT JOIN characters c ON c.id = m.character_id AND c.owner_user_id = m.user_id WHERE m.campaign_id = :id ORDER BY m.joined_at");
  $stmt->execute([":id" => $row["id"]]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  $names = user_display_names($pdo, array_merge([$row["owner_user_id"]], array_column($rows, "user_id")));
  return [
    "gm" => ["userId" => $row["owner_user_id"], "name" => $names[$row["owner_user_id"]] ?? null],
    "players" => array_map(fn($m) => [
      "userId" => $m["user_id"],
      "name" => $names[$m["user_id"]] ?? null,
      "joinedAt" => $m["joined_at"],
      "character" => $m["character_id"] && $m["character_name"] !== null ? ["id" => $m["character_id"], "name" => $m["character_name"], "shared" => ($m["character_visibility"] ?? "private") === "public"] : null,
    ], $rows),
  ];
}

function campaign_public(PDO $pdo, array $row, string $role): array {
  $state = json_decode((string)$row["state"], true) ?: [];
  $out = [
    "id" => $row["id"],
    "name" => $row["name"],
    "description" => $row["description"],
    "role" => $role,
    "revision" => (int)$row["revision"],
    "state" => $role === "gm" ? campaign_clean_state($state) : campaign_player_state(campaign_clean_state($state)),
    "createdAt" => $row["created_at"],
    "updatedAt" => $row["updated_at"],
  ] + campaign_members($pdo, $row);
  if ($role === "gm") $out["inviteCode"] = $row["invite_code"];
  return $out;
}

function campaign_respond(PDO $pdo, int $code, string $id, array $user): void {
  [$row, $role] = campaign_for_member($pdo, $id, $user);
  respond($code, ["campaign" => campaign_public($pdo, $row, $role)]);
}

function campaign_new_code(): string {
  // No look-alike characters (0/O, 1/I/L).
  $alphabet = "ABCDEFGHJKMNPQRSTUVWXYZ23456789";
  $code = "";
  for ($i = 0; $i < 10; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
  return $code;
}

function campaign_save_state(PDO $pdo, array $row, array $state, array $fields = []): void {
  $sets = ["state = :state", "revision = revision + 1", "updated_at = :now"];
  $params = [":state" => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ":now" => gmdate("c"), ":id" => $row["id"], ":rev" => (int)$row["revision"]];
  foreach ($fields as $k => $v) {
    $sets[] = "{$k} = :{$k}";
    $params[":{$k}"] = $v;
  }
  $stmt = $pdo->prepare("UPDATE " . CAMPAIGNS_TABLE . " SET " . implode(", ", $sets) . " WHERE id = :id AND revision = :rev");
  $stmt->execute($params);
  if ($stmt->rowCount() !== 1) respond_error(409, "campaign_changed", ["message" => "The campaign changed meanwhile; try again."]);
}

// ---- routes -------------------------------------------------------------------------------------

function handle_campaigns(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = require_auth($pdo);
  if ($method !== "GET") require_csrf();

  if (count($tail) === 1) {
    if ($method === "GET") {
      $stmt = $pdo->prepare("SELECT c.id, c.name, c.description, c.owner_user_id, c.updated_at, (SELECT COUNT(*) FROM " . CAMPAIGN_MEMBERS_TABLE . " m2 WHERE m2.campaign_id = c.id) AS players FROM " . CAMPAIGNS_TABLE . " c WHERE c.owner_user_id = :u OR EXISTS (SELECT 1 FROM " . CAMPAIGN_MEMBERS_TABLE . " m WHERE m.campaign_id = c.id AND m.user_id = :u2) ORDER BY c.updated_at DESC");
      $stmt->execute([":u" => $user["id"], ":u2" => $user["id"]]);
      respond(200, ["items" => array_map(fn($r) => ["id" => $r["id"], "name" => $r["name"], "description" => $r["description"], "role" => $r["owner_user_id"] === $user["id"] ? "gm" : "player", "players" => (int)$r["players"], "updatedAt" => $r["updated_at"]], $stmt->fetchAll(PDO::FETCH_ASSOC))]);
    }
    if ($method === "POST") {
      rate_limit(30, 3600, "campaign-create");
      $body = parse_body();
      $name = campaign_str($body["name"] ?? null, 120);
      if ($name === null) respond_error(400, "invalid_campaign", ["message" => "A campaign needs a name."]);
      $count = $pdo->prepare("SELECT COUNT(*) FROM " . CAMPAIGNS_TABLE . " WHERE owner_user_id = :u");
      $count->execute([":u" => $user["id"]]);
      if ((int)$count->fetchColumn() >= CAMPAIGNS_OWNED_MAX) respond_error(409, "too_many_campaigns", ["max" => CAMPAIGNS_OWNED_MAX]);
      $id = uuid4();
      $now = gmdate("c");
      $pdo->prepare("INSERT INTO " . CAMPAIGNS_TABLE . " (id, owner_user_id, name, description, invite_code, state, revision, created_at, updated_at) VALUES (:id, :u, :name, :d, NULL, :state, 1, :now, :now2)")
        ->execute([":id" => $id, ":u" => $user["id"], ":name" => $name, ":d" => campaign_str($body["description"] ?? null, CAMPAIGN_LIMITS["text"]), ":state" => json_encode(campaign_clean_state($body["state"] ?? null)), ":now" => $now, ":now2" => $now]);
      campaign_respond($pdo, 201, $id, $user);
    }
    respond_error(405, "method_not_allowed");
  }

  if ($tail[1] === "join" && count($tail) === 2) {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    rate_limit(30, 3600, "campaign-join");
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', "", (string)(parse_body()["code"] ?? "")));
    $stmt = $pdo->prepare("SELECT * FROM " . CAMPAIGNS_TABLE . " WHERE invite_code = :code");
    $stmt->execute([":code" => $code]);
    $row = $code !== "" ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    if (!$row) respond_error(404, "invalid_code", ["message" => "That invite code doesn't work (it may have been changed)."]);
    if ($row["owner_user_id"] === $user["id"]) campaign_respond($pdo, 200, $row["id"], $user);
    $member = $pdo->prepare("SELECT 1 FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u");
    $member->execute([":c" => $row["id"], ":u" => $user["id"]]);
    if (!$member->fetchColumn()) {
      $players = $pdo->prepare("SELECT COUNT(*) FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c");
      $players->execute([":c" => $row["id"]]);
      if ((int)$players->fetchColumn() >= CAMPAIGN_PLAYERS_MAX) respond_error(409, "campaign_full", ["max" => CAMPAIGN_PLAYERS_MAX]);
      $joined = $pdo->prepare("SELECT COUNT(*) FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE user_id = :u");
      $joined->execute([":u" => $user["id"]]);
      if ((int)$joined->fetchColumn() >= CAMPAIGNS_JOINED_MAX) respond_error(409, "too_many_campaigns", ["max" => CAMPAIGNS_JOINED_MAX]);
      $pdo->prepare("INSERT INTO " . CAMPAIGN_MEMBERS_TABLE . " (campaign_id, user_id, character_id, joined_at) VALUES (:c, :u, NULL, :now)")
        ->execute([":c" => $row["id"], ":u" => $user["id"], ":now" => gmdate("c")]);
    }
    campaign_respond($pdo, 200, $row["id"], $user);
  }

  [$row, $role] = campaign_for_member($pdo, (string)$tail[1], $user);
  $gm = $role === "gm";
  $requireGm = function () use ($gm): void {
    if (!$gm) respond_error(403, "gm_only", ["message" => "Only the campaign's GM can do that."]);
  };

  if (count($tail) === 2) {
    if ($method === "GET") respond(200, ["campaign" => campaign_public($pdo, $row, $role)]);
    if ($method === "PUT") {
      $requireGm();
      $body = parse_body();
      if (array_key_exists("revision", $body) && (int)$body["revision"] !== (int)$row["revision"]) {
        respond(409, ["error" => "campaign_changed", "campaign" => campaign_public($pdo, $row, $role)]);
      }
      $fields = [];
      if (array_key_exists("name", $body)) {
        $name = campaign_str($body["name"], 120);
        if ($name === null) respond_error(400, "invalid_campaign", ["message" => "A campaign needs a name."]);
        $fields["name"] = $name;
      }
      if (array_key_exists("description", $body)) $fields["description"] = campaign_str($body["description"], CAMPAIGN_LIMITS["text"]);
      $state = array_key_exists("state", $body) ? campaign_clean_state($body["state"]) : campaign_clean_state(json_decode((string)$row["state"], true) ?: []);
      campaign_save_state($pdo, $row, $state, $fields);
      campaign_respond($pdo, 200, $row["id"], $user);
    }
    if ($method === "DELETE") {
      $requireGm();
      $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :id")->execute([":id" => $row["id"]]);
      $pdo->prepare("DELETE FROM " . CAMPAIGNS_TABLE . " WHERE id = :id")->execute([":id" => $row["id"]]);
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
    // Retried on a lost race, so a VTT and the builder writing at once both land.
    for ($attempt = 0; $attempt < 3; $attempt++) {
      $row = campaign_row($pdo, $row["id"]);
      $state = campaign_clean_state(json_decode((string)$row["state"], true) ?: []);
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
      $stmt = $pdo->prepare("UPDATE " . CAMPAIGNS_TABLE . " SET state = :state, revision = revision + 1, updated_at = :now WHERE id = :id AND revision = :rev");
      $stmt->execute([":state" => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ":now" => gmdate("c"), ":id" => $row["id"], ":rev" => (int)$row["revision"]]);
      if ($stmt->rowCount() === 1) respond(200, ["module" => $state["modules"][$i], "revision" => (int)$row["revision"] + 1]);
    }
    respond_error(409, "campaign_changed", ["message" => "The campaign is busy; try again."]);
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
    $characterId = parse_body()["characterId"] ?? null;
    if ($characterId !== null) {
      $stmt = $pdo->prepare("SELECT id FROM characters WHERE id = :id AND owner_user_id = :u");
      $stmt->execute([":id" => (string)$characterId, ":u" => $user["id"]]);
      if (!$stmt->fetchColumn()) respond_error(404, "character_not_found", ["message" => "That isn't one of your saved characters."]);
    }
    $pdo->prepare("UPDATE " . CAMPAIGN_MEMBERS_TABLE . " SET character_id = :ch WHERE campaign_id = :c AND user_id = :u")
      ->execute([":ch" => $characterId === null ? null : (string)$characterId, ":c" => $row["id"], ":u" => $user["id"]]);
    campaign_respond($pdo, 200, $row["id"], $user);
  }

  if ($part === "members" && count($tail) === 4) {
    if ($method !== "DELETE") respond_error(405, "method_not_allowed");
    $target = (string)$tail[3];
    if (!$gm && $target !== $user["id"]) respond_error(403, "gm_only");
    $pdo->prepare("DELETE FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE campaign_id = :c AND user_id = :u")->execute([":c" => $row["id"], ":u" => $target]);
    respond(200, ["ok" => true]);
  }

  respond_error(404, "not_found");
}
