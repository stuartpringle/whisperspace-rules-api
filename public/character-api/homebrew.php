<?php

declare(strict_types=1);

// Homebrew gear and feats players and GMs make: weapons, armour, items, cyberware, narcotics,
// hacking gear and feats. Each entry is a template in the same shape as the rules data (weapons.json
// etc.; feats as the rules' feat table), so clients show and use it exactly like official content;
// adding one to a character copies it in.
// Access follows content.php (private / public / official); sharing needs a display name.
//
//   GET    /homebrew?scope=mine|public|official|default|lists&kind=&q=&sort=new|name|popular&limit=&offset=
//          lists: entries in the caller's own lists and the public lists they follow (each with
//          `lists`, the ones holding it); ?list=<id>: one list's entries (npc-lists.php).
//          Items carry `uses`: how many others copied it or put it in a list (content_uses).
//   POST   /homebrew                  { kind, entry, description? } (?visibility=)
//   GET    /homebrew/:id
//   PUT    /homebrew/:id              { kind, entry, description?, visibility? }
//   DELETE /homebrew/:id
//   POST   /homebrew/:id/copy         a private copy for the caller

require_once __DIR__ . "/content.php";

const HOMEBREW_TABLE = "homebrew";
const HOMEBREW_MAX_PER_USER = 500;
const HOMEBREW_TEXT_MAX = 2000;
const HOMEBREW_LONGTEXT_MAX = 8000;
const HOMEBREW_NAME_MAX = 80;
const HOMEBREW_NUMBER_MAX = 10000000;

/** Fields of each kind: field => "string" | "number" | "strings". Every kind has a name. */
const HOMEBREW_KINDS = [
  "weapon" => [
    "skillId" => "string", "useDC" => "number", "damage" => "number", "range" => "string", "ammo" => "number",
    "bulk" => "number", "cost" => "number", "req" => "string", "damageType" => "string", "keywords" => "strings",
    "gameplayEffects" => "strings",
  ],
  "armour" => [
    "protection" => "number", "durability" => "number", "bulk" => "number", "cost" => "number", "req" => "string",
    "special" => "string", "keywords" => "strings", "gameplayEffects" => "strings",
  ],
  "item" => ["effect" => "string", "uses" => "string", "bulk" => "number", "cost" => "number", "gameplayEffects" => "strings"],
  "cyberware" => [
    "tier" => "number", "effect" => "string", "installationDifficulty" => "number", "requirements" => "string",
    "physicalImpact" => "string", "bulk" => "number", "cost" => "number", "gameplayEffects" => "strings",
  ],
  "narcotic" => [
    "effect" => "string", "uses" => "number", "addictionScore" => "number", "legality" => "string", "bulk" => "number",
    "cost" => "number", "gameplayEffects" => "strings",
  ],
  "rig" => ["systemTierAccess" => "number", "maxSoftwareTier" => "number", "bulk" => "number", "cost" => "number"],
  "software" => ["tier" => "number", "notes" => "string", "cost" => "number"],
  // Feats: the rules' feat table (category, requirement, description) plus gameplay effects.
  "feat" => ["category" => "string", "requirement" => "string", "description" => "string", "gameplayEffects" => "strings"],
  // Nanomantic effects (sdk NanomancyEffect; dc as text: "8", "9-nd" or "counter").
  "nanomancy" => [
    "field" => "string", "dc" => "string", "range" => "string", "stressBase" => "number", "stressPerAction" => "number",
    "actionMin" => "number", "actionMax" => "number", "actionLabel" => "string", "summary" => "string",
  ],
  // Empathic abilities (sdk EmpathicAbility). path: an official path ("reader") or a homebrew path's
  // name (its feat is "Empath: <Path>").
  "empathy" => [
    "path" => "string", "dc" => "string", "range" => "string", "actionMin" => "number", "actionMax" => "number",
    "actionLabel" => "string", "text" => "string",
  ],
  // Pregens: a snapshot of a character (sdk CharacterRecordV1, checked against the character schema)
  // that others copy into their own characters. role: a short tag ("Soldier", "Hacker").
  "pregen" => ["role" => "string", "summary" => "string", "character" => "character"],
  // Loot tables (sdk lootTable.ts): weighted rows of gear or credits, rolled `rolls` times.
  "loottable" => ["description" => "string", "rolls" => "number", "rows" => "lootrows"],
  // Encounters (sdk encounter.ts): groups of NPCs (each a snapshot of the record, so a shared
  // encounter works without access to the NPCs; the GM's live copy is used when they can see it),
  // an optional loot table (carried whole) and an optional ambush preset.
  "encounter" => ["description" => "string", "groups" => "encountergroups", "loot" => "loottable", "ambush" => "ambush"],
  // Handouts: text to read aloud or hand over, and/or a picture (a letter, a map, a photo) uploaded
  // through POST /homebrew/media (only our own media URLs: players' browsers load it). The GM
  // reveals it to players in Owlbear.
  "handout" => ["text" => "longtext", "image" => "media", "font" => "string"],
  // Roll tables (sdk rollTable.ts): weighted rows of text (rumours, complications, random
  // encounters). Weights adding up to a die's size read as that die's ranges ("1-3").
  "rolltable" => ["description" => "string", "rows" => "rollrows"],
];

/** Fields a kind can't do without, beyond the name. */
const HOMEBREW_REQUIRED = [
  "nanomancy" => ["field"],
  "empathy" => ["path"],
  "pregen" => ["character"],
  "loottable" => ["rows"],
  "rolltable" => ["rows"],
  "encounter" => ["groups"],
];
const HOMEBREW_ENCOUNTER_MAX_GROUPS = 12;
const HOMEBREW_ENCOUNTER_MAX_COUNT = 16;
const HOMEBREW_NPC_SNAPSHOT_MAX_BYTES = NPC_RECORD_MAX_BYTES;
const HOMEBREW_CHARACTER_MAX_BYTES = CHARACTER_RECORD_MAX_BYTES;
const NANOMANCY_FIELDS = ["burner", "physic", "kinetic"];

function ensure_homebrew_table(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(16)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $name = $mysql ? "VARCHAR(" . HOMEBREW_NAME_MAX . ")" : "TEXT";
  $data = $mysql ? "MEDIUMTEXT" : "TEXT";
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS homebrew (
  id {$key} PRIMARY KEY,
  owner_user_id {$key} NULL,
  visibility {$short} NOT NULL DEFAULT 'private',
  kind {$short} NOT NULL,
  name {$name} NOT NULL,
  source_id {$key} NULL,
  data {$data} NOT NULL,
  created_at {$time} NOT NULL,
  updated_at {$time} NOT NULL,
  published_at {$time} NULL
)
SQL
  );
  create_index_if_missing($pdo, HOMEBREW_TABLE, "idx_homebrew_owner", "owner_user_id");
  create_index_if_missing($pdo, HOMEBREW_TABLE, "idx_homebrew_visibility", "visibility, kind");
}

// ---- validation -------------------------------------------------------------------

/** The cleaned { kind, entry, description } from a request body, or a 400 listing every problem. */
function homebrew_clean_body(array $body): array {
  $errors = [];
  $kind = $body["kind"] ?? null;
  if (!is_string($kind) || !isset(HOMEBREW_KINDS[$kind])) {
    respond_error(400, "validation_failed", ["kind must be one of " . implode(", ", array_keys(HOMEBREW_KINDS))]);
  }
  $entry = $body["entry"] ?? null;
  if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) respond_error(400, "validation_failed", ["entry must be an object"]);

  $fields = ["name" => "string"] + HOMEBREW_KINDS[$kind];
  $clean = [];
  foreach ($entry as $field => $value) {
    if ($field === "id") continue; // clients may echo the id they show; the row id is the id
    $type = $fields[$field] ?? null;
    if ($type === null) {
      $errors[] = "entry.{$field} is not a {$kind} field";
      continue;
    }
    if ($value === null) continue;
    if ($type === "longtext") {
      if (!is_string($value)) $errors[] = "entry.{$field} must be text";
      elseif (mb_strlen($value) > HOMEBREW_LONGTEXT_MAX) $errors[] = "entry.{$field} is too long (max " . HOMEBREW_LONGTEXT_MAX . ")";
      elseif (trim($value) !== "") $clean[$field] = trim($value);
    } elseif ($type === "media") {
      if (!npc_media_url_is_ours($value)) $errors[] = "entry.{$field} must be an image uploaded to Whisperspace";
      else $clean[$field] = $value;
    } elseif ($type === "string") {
      if (!is_string($value)) $errors[] = "entry.{$field} must be text";
      elseif (mb_strlen($value) > HOMEBREW_TEXT_MAX) $errors[] = "entry.{$field} is too long (max " . HOMEBREW_TEXT_MAX . ")";
      elseif (trim($value) !== "") $clean[$field] = trim($value);
    } elseif ($type === "character") {
      if (!is_array($value) || array_is_list($value)) {
        $errors[] = "entry.{$field} must be a character";
        continue;
      }
      if (strlen((string)json_encode($value)) > HOMEBREW_CHARACTER_MAX_BYTES) {
        $errors[] = "entry.{$field} is too large";
        continue;
      }
      $characterErrors = [];
      validate_value($value, load_schema(), "entry.{$field}", $characterErrors);
      if ($characterErrors) array_push($errors, ...array_slice($characterErrors, 0, 10));
      else $clean[$field] = $value;
    } elseif ($type === "lootrows") {
      $rows = homebrew_clean_loot_rows($value, $errors);
      if ($rows !== null) $clean[$field] = $rows;
    } elseif ($type === "rollrows") {
      $rows = homebrew_clean_roll_rows($value, $errors);
      if ($rows !== null) $clean[$field] = $rows;
    } elseif ($type === "encountergroups") {
      $groups = homebrew_clean_encounter_groups($value, $errors);
      if ($groups !== null) $clean[$field] = $groups;
    } elseif ($type === "loottable") {
      $table = homebrew_clean_embedded_loot($value, $errors);
      if ($table !== null) $clean[$field] = $table;
    } elseif ($type === "ambush") {
      $ambush = homebrew_clean_ambush($value, $errors);
      if ($ambush !== null) $clean[$field] = $ambush;
    } elseif ($type === "number") {
      if (!is_int($value) && !is_float($value)) $errors[] = "entry.{$field} must be a number";
      elseif (!is_finite((float)$value) || $value < 0 || $value > HOMEBREW_NUMBER_MAX) $errors[] = "entry.{$field} must be between 0 and " . HOMEBREW_NUMBER_MAX;
      else $clean[$field] = $value;
    } else {
      if (!is_array($value) || !array_is_list($value) || count($value) > 30) {
        $errors[] = "entry.{$field} must be a list of at most 30";
        continue;
      }
      $list = [];
      foreach ($value as $item) {
        if (!is_string($item) || mb_strlen($item) > 200) $errors[] = "entry.{$field} items must be text of at most 200 characters";
        elseif (trim($item) !== "") $list[] = trim($item);
      }
      if ($list) $clean[$field] = $list;
    }
  }
  foreach (HOMEBREW_REQUIRED[$kind] ?? [] as $field) {
    if (!isset($clean[$field])) $errors[] = "entry.{$field} is required";
  }
  if ($kind === "nanomancy" && isset($clean["field"]) && !in_array($clean["field"], NANOMANCY_FIELDS, true)) {
    $errors[] = "entry.field must be one of " . implode(", ", NANOMANCY_FIELDS);
  }
  if ($kind === "handout" && !isset($clean["text"]) && !isset($clean["image"])) {
    $errors[] = "a handout needs text or an image";
  }
  // Handout fonts: the sdk's HANDOUT_FONTS.
  if ($kind === "handout" && isset($clean["font"]) && !in_array($clean["font"], ["plain", "typewriter", "handwritten", "print", "terminal", "display"], true)) {
    $errors[] = "entry.font is not a handout font";
  }
  if ($kind === "loottable" && isset($clean["rolls"]) && ($clean["rolls"] < 1 || $clean["rolls"] > 20 || floor($clean["rolls"]) != $clean["rolls"])) {
    $errors[] = "entry.rolls must be a whole number from 1 to 20";
  }
  if ($kind === "empathy" && isset($clean["path"])) {
    $clean["path"] = mb_strtolower($clean["path"]);
    if (mb_strlen($clean["path"]) > 40) $errors[] = "entry.path is too long (max 40)";
  }
  $name = $clean["name"] ?? "";
  if ($name === "") $errors[] = "entry.name must not be empty";
  elseif (mb_strlen($name) > HOMEBREW_NAME_MAX) $errors[] = "entry.name is too long (max " . HOMEBREW_NAME_MAX . ")";

  $description = $body["description"] ?? null;
  if ($description !== null && (!is_string($description) || mb_strlen($description) > HOMEBREW_TEXT_MAX)) {
    $errors[] = "description must be text of at most " . HOMEBREW_TEXT_MAX . " characters";
  }
  $ai = [];
  content_ai_clean($body, $ai, $errors);
  if ($errors) respond_error(400, "validation_failed", $errors);
  $out = ["kind" => $kind, "entry" => $clean];
  if (is_string($description) && trim($description) !== "") $out["description"] = trim($description);
  return $out + $ai;
}

/**
 * A loot table's rows, or null (errors added): at most 100, each { type: "item", item, weight, min, max }
 * or { type: "credits", weight, min, max }. Items name official gear (kind, gearType, ref, name) or
 * carry a homebrew entry (homebrew: { id, kind, entry }, at most 20 KB).
 */
/** A roll table's rows (sdk ROLL_TABLE_MAX_ROWS, ROLL_TABLE_ROW_TEXT_MAX, ROLL_TABLE_MAX_WEIGHT). */
function homebrew_clean_roll_rows($value, array &$errors): ?array {
  if (!is_array($value) || !array_is_list($value) || count($value) < 1 || count($value) > 100) {
    $errors[] = "entry.rows must be a list of 1 to 100 rows";
    return null;
  }
  $out = [];
  foreach ($value as $i => $row) {
    $weight = is_array($row) ? ($row["weight"] ?? null) : null;
    $text = is_array($row) ? ($row["text"] ?? null) : null;
    if (!is_array($row) || array_is_list($row)) { $errors[] = "entry.rows[{$i}] must be an object"; continue; }
    if (!is_int($weight) || $weight < 1 || $weight > 1000) { $errors[] = "entry.rows[{$i}] weight must be a whole number from 1 to 1000"; continue; }
    if (!is_string($text) || trim($text) === "" || mb_strlen($text) > 1000) { $errors[] = "entry.rows[{$i}] text must be 1 to 1000 characters"; continue; }
    $out[] = ["weight" => $weight, "text" => trim($text)];
  }
  return $out;
}

function homebrew_clean_loot_rows($value, array &$errors): ?array {
  if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
    $errors[] = "entry.rows must be a list of at most 100 rows";
    return null;
  }
  $out = [];
  $bad = function (int $i, string $what) use (&$errors) { $errors[] = "entry.rows[{$i}] {$what}"; };
  foreach ($value as $i => $row) {
    if (!is_array($row) || array_is_list($row)) { $bad($i, "must be an object"); continue; }
    $type = $row["type"] ?? null;
    $clean = ["type" => $type];
    foreach (["weight", "min", "max"] as $n) {
      $v = $row[$n] ?? null;
      if (!is_int($v) || $v < 0 || $v > 1000000) { $bad($i, "{$n} must be a whole number from 0 to 1000000"); continue 2; }
      $clean[$n] = $v;
    }
    if ($clean["min"] > $clean["max"]) { $bad($i, "min must not be more than max"); continue; }
    if ($type === "credits") { $out[] = $clean; continue; }
    if ($type !== "item") { $bad($i, "type must be item or credits"); continue; }
    $item = $row["item"] ?? null;
    if (!is_array($item) || array_is_list($item)) { $bad($i, "item must be an object"); continue; }
    $kind = $item["kind"] ?? null;
    $name = $item["name"] ?? null;
    if (!in_array($kind, ["weapon", "armour", "gear"], true)) { $bad($i, "item.kind must be weapon, armour or gear"); continue; }
    if (!is_string($name) || trim($name) === "" || mb_strlen($name) > HOMEBREW_NAME_MAX) { $bad($i, "item.name must be text of 1 to " . HOMEBREW_NAME_MAX . " characters"); continue; }
    $cleanItem = ["kind" => $kind, "name" => trim($name)];
    $gearType = $item["gearType"] ?? null;
    if ($gearType !== null) {
      if (!in_array($gearType, ["item", "cyberware", "narcotics", "hacker_gear"], true)) { $bad($i, "item.gearType is not a gear type"); continue; }
      $cleanItem["gearType"] = $gearType;
    }
    $ref = $item["ref"] ?? null;
    if ($ref !== null) {
      if (!is_string($ref) || mb_strlen($ref) > 200) { $bad($i, "item.ref must be text of at most 200 characters"); continue; }
      $cleanItem["ref"] = $ref;
    }
    $homebrew = $item["homebrew"] ?? null;
    if ($homebrew !== null) {
      $ok = is_array($homebrew) && is_string($homebrew["id"] ?? null) && is_string($homebrew["kind"] ?? null)
        && isset(HOMEBREW_KINDS[$homebrew["kind"]]) && is_array($homebrew["entry"] ?? null) && !array_is_list($homebrew["entry"])
        && strlen((string)json_encode($homebrew)) <= 20480;
      if (!$ok) { $bad($i, "item.homebrew must be { id, kind, entry } of at most 20 KB"); continue; }
      $cleanItem["homebrew"] = ["id" => $homebrew["id"], "kind" => $homebrew["kind"], "entry" => $homebrew["entry"]];
    } elseif (!isset($cleanItem["ref"])) {
      $bad($i, "item needs a ref (official gear) or homebrew");
      continue;
    }
    $clean["item"] = $cleanItem;
    $out[] = $clean;
  }
  return $out;
}

/**
 * An encounter's NPC groups, or null (errors added): 1 to 12 of { npc: { id, record }, count 1-16,
 * hidden? }. record is a snapshot of the NPC (sdk NpcRecordV1, checked, at most 64 KB).
 */
function homebrew_clean_encounter_groups($value, array &$errors): ?array {
  if (!is_array($value) || !array_is_list($value) || count($value) < 1 || count($value) > HOMEBREW_ENCOUNTER_MAX_GROUPS) {
    $errors[] = "entry.groups must be a list of 1 to " . HOMEBREW_ENCOUNTER_MAX_GROUPS . " groups";
    return null;
  }
  $out = [];
  foreach ($value as $i => $group) {
    $at = "entry.groups[{$i}]";
    if (!is_array($group) || array_is_list($group)) { $errors[] = "{$at} must be an object"; continue; }
    $count = $group["count"] ?? 1;
    if (!is_int($count) || $count < 1 || $count > HOMEBREW_ENCOUNTER_MAX_COUNT) { $errors[] = "{$at}.count must be a whole number from 1 to " . HOMEBREW_ENCOUNTER_MAX_COUNT; continue; }
    $hidden = $group["hidden"] ?? false;
    if (!is_bool($hidden)) { $errors[] = "{$at}.hidden must be true or false"; continue; }
    $npc = $group["npc"] ?? null;
    $id = is_array($npc) ? ($npc["id"] ?? null) : null;
    $record = is_array($npc) ? ($npc["record"] ?? null) : null;
    if (!is_string($id) || $id === "" || mb_strlen($id) > 100 || !is_array($record) || array_is_list($record)) {
      $errors[] = "{$at}.npc must be { id, record }";
      continue;
    }
    if (strlen((string)json_encode($record)) > HOMEBREW_NPC_SNAPSHOT_MAX_BYTES) { $errors[] = "{$at}.npc.record is too large"; continue; }
    $recordErrors = validate_npc_record($record);
    if ($recordErrors) {
      foreach (array_slice($recordErrors, 0, 5) as $e) $errors[] = "{$at}.npc.record {$e}";
      continue;
    }
    // A snapshot keeps only pictures uploaded here, so a shared encounter can't load images from elsewhere.
    if (is_array($record["images"] ?? null)) {
      $record["images"] = array_filter($record["images"], "npc_media_url_is_ours");
      if (!$record["images"]) unset($record["images"]);
    } else {
      unset($record["images"]);
    }
    $out[] = ["npc" => ["id" => $id, "record" => $record], "count" => $count] + ($hidden ? ["hidden" => true] : []);
  }
  return $out;
}

/** A loot table carried whole (an encounter's loot): { name, rolls 1-20, rows, sourceId? (the homebrew table it came from) }. */
function homebrew_clean_embedded_loot($value, array &$errors): ?array {
  if (!is_array($value) || array_is_list($value)) { $errors[] = "entry.loot must be a loot table"; return null; }
  $name = $value["name"] ?? null;
  $rolls = $value["rolls"] ?? 1;
  if (!is_string($name) || trim($name) === "" || mb_strlen($name) > HOMEBREW_NAME_MAX) { $errors[] = "entry.loot.name must be text of 1 to " . HOMEBREW_NAME_MAX . " characters"; return null; }
  if (!is_int($rolls) || $rolls < 1 || $rolls > 20) { $errors[] = "entry.loot.rolls must be a whole number from 1 to 20"; return null; }
  $rowErrors = [];
  $rows = homebrew_clean_loot_rows($value["rows"] ?? null, $rowErrors);
  if ($rowErrors || !$rows) {
    $errors[] = "entry.loot.rows: " . ($rowErrors[0] ?? "at least one row");
    return null;
  }
  $sourceId = $value["sourceId"] ?? null;
  $source = is_string($sourceId) && $sourceId !== "" && mb_strlen($sourceId) <= 100 ? ["sourceId" => $sourceId] : [];
  return ["name" => trim($name), "rolls" => $rolls, "rows" => $rows] + $source;
}

/** An encounter's ambush preset: { ambushers: "npc" | "pc", severity?: 1-5 }. */
function homebrew_clean_ambush($value, array &$errors): ?array {
  if (!is_array($value) || array_is_list($value) || !in_array($value["ambushers"] ?? null, ["npc", "pc"], true)) {
    $errors[] = "entry.ambush must be { ambushers: npc or pc, severity? }";
    return null;
  }
  $out = ["ambushers" => $value["ambushers"]];
  if (array_key_exists("severity", $value) && $value["severity"] !== null) {
    if (!is_int($value["severity"]) || $value["severity"] < 1 || $value["severity"] > 5) { $errors[] = "entry.ambush.severity must be 1 to 5"; return null; }
    $out["severity"] = $value["severity"];
  }
  return $out;
}

/** Media files an entry's row refers to (a handout's image). */
/** Deletes a homebrew entry: it leaves every list, and its pictures go unless something else uses them. */
function homebrew_delete_row(PDO $pdo, array $row): void {
  $pdo->prepare("DELETE FROM homebrew WHERE id = :id")->execute([":id" => $row["id"]]);
  npc_lists_forget_homebrew($pdo, $row["id"]);
  npc_cleanup_media($pdo, homebrew_media_files($row));
}

function homebrew_media_files(array $row): array {
  preg_match_all('#/npc-media/([a-f0-9]{32}\.webp)#', (string)($row["data"] ?? ""), $m);
  return $m[1] ?? [];
}

// ---- storage -------------------------------------------------------------------------

function homebrew_fetch_row(PDO $pdo, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM homebrew WHERE id = :id");
  $stmt->execute([":id" => $id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

/**
 * An entry as someone other than its owner may see it. Encounters carry a snapshot of each NPC
 * record; the notes of an NPC that isn't public (or official) stay with its owner. (Public by someone else, only the notes it has
 * itself: anyone can make a public NPC with the id of one that's gone.)
 */
function homebrew_entry_for_viewer(PDO $pdo, array $row, array $entry, ?array $user): array {
  if (($row["kind"] ?? "") !== "encounter" || !is_array($entry["groups"] ?? null)) return $entry;
  if ($user && ($row["owner_user_id"] ?? null) === $user["id"]) return $entry;
  $ids = [];
  foreach ($entry["groups"] as $g) {
    $id = $g["npc"]["id"] ?? null;
    if (is_string($id) && $id !== "" && isset($g["npc"]["record"]["notes"])) $ids[$id] = true;
  }
  if (!$ids) return $entry;
  $shared = [];
  $public = []; // someone else's: id => its notes
  try {
    $marks = implode(", ", array_fill(0, count($ids), "?"));
    $stmt = $pdo->prepare("SELECT id, owner_user_id, visibility, data FROM npcs WHERE visibility IN ('official', 'public') AND id IN ({$marks})");
    $stmt->execute(array_map("strval", array_keys($ids)));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $npc) {
      if ($npc["visibility"] === "official" || $npc["owner_user_id"] === ($row["owner_user_id"] ?? null)) $shared[$npc["id"]] = true;
      else $public[$npc["id"]] = json_decode((string)$npc["data"], true)["notes"] ?? null;
    }
  } catch (Throwable $e) {
    $shared = $public = [];
  }
  foreach ($entry["groups"] as $i => $g) {
    $id = $g["npc"]["id"] ?? null;
    $record = $g["npc"]["record"] ?? null;
    if (is_array($record) && !isset($shared[$id]) && (!isset($public[$id]) || ($record["notes"] ?? null) !== $public[$id])) unset($entry["groups"][$i]["npc"]["record"]["notes"]);
  }
  return $entry;
}

/** A row as the API shows it: the record plus what the viewer may do with it. */
function homebrew_view(PDO $pdo, array $row, ?array $user, bool $hasValidApiKey, array $authors): array {
  $data = json_decode($row["data"] ?? "", true);
  $data = is_array($data) ? $data : [];
  $entry = homebrew_entry_for_viewer($pdo, $row, is_array($data["entry"] ?? null) ? $data["entry"] : [], $user);
  return [
    "id" => $row["id"],
    "kind" => $row["kind"],
    "name" => $row["name"],
    "entry" => (object)$entry,
    "description" => $data["description"] ?? null,
    "createdAt" => $row["created_at"],
    "updatedAt" => $row["updated_at"],
    "publishedAt" => $row["published_at"] ?? null,
    "sourceId" => $row["source_id"] ?? null,
  ] + array_intersect_key($data, array_flip(["aiUse", "aiNote"])) + content_meta($row, $user, $hasValidApiKey, $authors);
}

function homebrew_respond(PDO $pdo, int $code, array $row, ?array $user, bool $hasValidApiKey): void {
  $uses = content_uses($pdo, "homebrew", [$row]);
  respond($code, ["item" => homebrew_view($pdo, $row, $user, $hasValidApiKey, content_authors($pdo, [$row])) + ["uses" => $uses[$row["id"]] ?? 0]]);
}

/** Inserts (with owner/source) or updates a row from a cleaned body; returns the stored row. */
function homebrew_write(PDO $pdo, string $id, array $clean, string $visibility, ?array $insert, ?array $previous = null): array {
  $now = gmdate("c");
  $data = json_encode(
    ["entry" => (object)$clean["entry"]] + array_intersect_key($clean, array_flip(["description", "aiUse", "aiNote"])),
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
  );
  // First made public (or official): the "newest" order of the community pages.
  $published = $previous["published_at"] ?? null;
  if (in_array($visibility, ["public", "official"], true) && $published === null) $published = $now;
  $params = [
    ":id" => $id,
    ":visibility" => $visibility,
    ":kind" => $clean["kind"],
    ":name" => $clean["entry"]["name"],
    ":data" => $data,
    ":updated_at" => $now,
    ":published_at" => $published,
  ];
  if ($insert !== null) {
    $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO homebrew (id, owner_user_id, visibility, kind, name, source_id, data, created_at, updated_at, published_at)
VALUES (:id, :owner, :visibility, :kind, :name, :source, :data, :created_at, :updated_at, :published_at)
SQL
    );
    $params[":owner"] = $insert["owner_user_id"];
    $params[":source"] = $insert["source_id"] ?? null;
    $params[":created_at"] = $now;
  } else {
    $stmt = $pdo->prepare(<<<'SQL'
UPDATE homebrew SET visibility = :visibility, kind = :kind, name = :name, data = :data, updated_at = :updated_at, published_at = :published_at
WHERE id = :id
SQL
    );
  }
  $stmt->execute($params);
  return homebrew_fetch_row($pdo, $id);
}

function homebrew_require_room(PDO $pdo, ?array $user): void {
  require_owner_room($pdo, "homebrew", $user, HOMEBREW_MAX_PER_USER, "homebrew_limit", "homebrew entries");
}

// ---- routes ----------------------------------------------------------------------------

function homebrew_list(PDO $pdo, ?array $user, bool $hasValidApiKey): void {
  $where = [];
  $params = [];
  $mine = isset($user["id"]);
  $isAdmin = content_is_admin($user, $hasValidApiKey);
  // What the viewer can see of an entry in a list: shared ones, and their own.
  // $listIds: those lists. (Its parameters are its own, and only there when it uses them: MySQL takes one once, and
  // neither database takes one the query doesn't have.)
  $visibleInList = function (array $listIds) use ($mine, $isAdmin, $user, &$params): string {
    if ($isAdmin) return "1 = 1";
    foreach (array_values($listIds) as $i => $id) $params[":in{$i}"] = $id;
    $lists = implode(", ", array_map(fn($i) => ":in{$i}", array_keys(array_values($listIds))));
    // Modules-only entries: when one of these lists is a shared module or place of their owner's.
    $inModule = "(visibility = 'module' AND id IN (SELECT mh.homebrew_id FROM " . NPC_LIST_HOMEBREW_TABLE . " mh JOIN " . NPC_LISTS_TABLE . " ml ON ml.id = mh.list_id WHERE ml.id IN ({$lists}) AND ml.owner_user_id = homebrew.owner_user_id AND ml.visibility = 'public' AND ml.module IS NOT NULL AND ml.module <> ''))";
    if (!$mine) return "(visibility IN ('public', 'official') OR {$inModule})";
    $params[":viewer"] = $user["id"];
    return "(visibility IN ('public', 'official') OR {$inModule} OR owner_user_id = :viewer)";
  };
  $listsOf = null; // scope=lists: the caller's own and followed list ids
  $snapshotRows = null; // ?list= of a module with versions: the viewer's version (modules.php)
  $versioned = []; // scope=lists: such modules, list id => their rows
  if (isset($_GET["list"])) {
    $list = npc_list_fetch_viewable($pdo, (string)$_GET["list"], $user);
    $snapshotRows = module_rows_for($pdo, $list, $user, "homebrew");
    $where[] = "id IN (SELECT homebrew_id FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE list_id = :list)";
    $params[":list"] = $list["id"];
    $where[] = $visibleInList([$list["id"]]);
  } else {
    $scope = strtolower((string)($_GET["scope"] ?? "default"));
    switch ($scope) {
      case "official":
        $where[] = "visibility = 'official'";
        break;
      case "public":
        $where[] = "visibility = 'public'";
        break;
      case "mine":
        if (!$mine) respond_error(401, "unauthenticated");
        $where[] = "owner_user_id = :uid";
        $params[":uid"] = $user["id"];
        break;
      case "lists":
        if (!$mine) respond_error(401, "unauthenticated");
        $listsOf = module_lists_of($pdo, $user);
        if (!$listsOf) respond(200, ["items" => []]);
        $marks = [];
        foreach (array_keys($listsOf) as $i => $id) {
          $listRow = $pdo->prepare("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
          $listRow->execute([":id" => $id]);
          $rowsOf = module_rows_for($pdo, $listRow->fetch(PDO::FETCH_ASSOC) ?: ["id" => $id, "owner_user_id" => $user["id"]], $user, "homebrew");
          if ($rowsOf !== null) {
            $versioned[$id] = $rowsOf;
            continue;
          }
          $marks[] = ":l{$i}";
          $params[":l{$i}"] = $id;
        }
        $where[] = $marks ? "id IN (SELECT homebrew_id FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE list_id IN (" . implode(", ", $marks) . "))" : "1 = 0";
        if ($marks) $where[] = $visibleInList(array_map(fn($mark) => $params[$mark], $marks));
        break;
      case "default":
        $where[] = $mine ? "(visibility = 'official' OR owner_user_id = :uid)" : "visibility = 'official'";
        if ($mine) $params[":uid"] = $user["id"];
        break;
      default:
        respond_error(400, "invalid_scope", ["allowed" => ["default", "official", "public", "mine", "lists"]]);
    }
  }
  $kind = $_GET["kind"] ?? null;
  if ($kind !== null) {
    if (!is_string($kind) || !isset(HOMEBREW_KINDS[$kind])) respond_error(400, "invalid_kind", ["allowed" => array_keys(HOMEBREW_KINDS)]);
    $where[] = "kind = :kind";
    $params[":kind"] = $kind;
  }
  $q = trim((string)($_GET["q"] ?? ""));
  if ($q !== "") {
    $where[] = "LOWER(name) LIKE :q ESCAPE '!'";
    $params[":q"] = "%" . strtr(mb_strtolower(mb_substr($q, 0, 80)), ["!" => "!!", "%" => "!%", "_" => "!_"]) . "%";
  }
  $sort = (string)($_GET["sort"] ?? "name");
  $order = $sort === "new" ? "published_at DESC, name ASC" : "name ASC";
  $limit = max(1, min(1000, (int)($_GET["limit"] ?? 1000)));
  $offset = max(0, (int)($_GET["offset"] ?? 0));
  // Most used is counted, not stored: sort every match, then take the page.
  $page = $sort === "popular" ? "" : " LIMIT {$limit} OFFSET {$offset}";
  // Rows from a module version, filtered like the query would.
  $matches = fn(array $row) => ($kind === null || $row["kind"] === $kind) && ($q === "" || str_contains(mb_strtolower((string)$row["name"]), mb_strtolower(mb_substr($q, 0, 80))));
  if ($snapshotRows !== null) {
    $rows = array_values(array_filter($snapshotRows, $matches));
    usort($rows, fn($a, $b) => strcmp((string)$a["name"], (string)$b["name"]));
  } else {
    $stmt = $pdo->prepare("SELECT * FROM homebrew WHERE " . implode(" AND ", $where) . " ORDER BY {$order}{$page}");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
  $gmHidden = 0;
  if (isset($_GET["list"]) || $listsOf !== null) [$rows, $gmHidden] = content_split_gm($rows, $user, $isAdmin);
  $uses = content_uses($pdo, "homebrew", $rows);
  if ($sort === "popular") {
    usort($rows, fn($a, $b) => ($uses[$b["id"]] <=> $uses[$a["id"]]) ?: strcmp((string)$b["published_at"], (string)$a["published_at"]));
    $rows = array_slice($rows, $offset, $limit);
  }
  $authors = content_authors($pdo, $rows);
  $inLists = $listsOf === null ? [] : homebrew_lists_holding($pdo, array_diff_key($listsOf, $versioned), array_column($rows, "id"));
  // Versioned modules' entries join the rest (an entry already there just gains the list).
  $have = array_flip(array_column($rows, "id"));
  foreach ($versioned as $listId => $listRows) {
    [$listRows, $left] = content_split_gm($listRows, $user, $isAdmin);
    $gmHidden += $left;
    foreach (array_filter($listRows, $matches) as $row) {
      if (!isset($have[$row["id"]])) {
        $rows[] = $row;
        $have[$row["id"]] = true;
      }
      $inLists[$row["id"]][] = ["id" => $listId, "name" => $listsOf[$listId]];
    }
  }
  if ($versioned) {
    $authors = content_authors($pdo, $rows);
    $uses = content_uses($pdo, "homebrew", $rows);
  }
  respond(200, ["items" => array_map(function ($row) use ($pdo, $user, $hasValidApiKey, $authors, $uses, $listsOf, $inLists) {
    $view = homebrew_view($pdo, $row, $user, $hasValidApiKey, $authors) + ["uses" => $uses[$row["id"]] ?? 0];
    if ($listsOf !== null) $view["lists"] = $inLists[$row["id"]] ?? [];
    return $view;
  }, $rows)] + ($gmHidden ? ["gmHidden" => $gmHidden] : []));
}

/** homebrew id => [{ id, name }] of the lists among $lists (id => name) that hold it. */
function homebrew_lists_holding(PDO $pdo, array $lists, array $homebrewIds): array {
  if (!$homebrewIds) return [];
  $marks = [];
  $params = [];
  foreach (array_values($homebrewIds) as $i => $id) {
    $marks[] = ":h{$i}";
    $params[":h{$i}"] = $id;
  }
  $stmt = $pdo->prepare("SELECT list_id, homebrew_id FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE homebrew_id IN (" . implode(", ", $marks) . ") ORDER BY added_at");
  $stmt->execute($params);
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    if (isset($lists[$row["list_id"]])) $out[$row["homebrew_id"]][] = ["id" => $row["list_id"], "name" => $lists[$row["list_id"]]];
  }
  return $out;
}

function homebrew_create(PDO $pdo, bool $hasValidApiKey): void {
  require_csrf_unless_api_key($hasValidApiKey);
  $user = content_require_actor($pdo, $hasValidApiKey);
  $body = parse_body();
  $visibility = content_requested_visibility($body, "private");
  require_content_visibility_allowed($visibility, $user, $hasValidApiKey, "gear");
  if (content_is_shared($visibility)) require_can_share($user);
  $clean = homebrew_clean_body($body);
  if ($visibility === "official" && ($clean["aiUse"] ?? null) === "some") content_require_ai_free_for_official($pdo, "homebrew", ["data" => json_encode($clean)]);
  rate_limit(120, 3600, "homebrew-write");
  homebrew_require_room($pdo, $user);
  $row = homebrew_write($pdo, uuid4(), $clean, $visibility, ["owner_user_id" => $user["id"] ?? null]);
  homebrew_respond($pdo, 201, $row, $user, $hasValidApiKey);
}

function homebrew_update(PDO $pdo, array $row, ?array $user, bool $hasValidApiKey): void {
  $body = parse_body();
  $visibility = content_requested_visibility($body, $row["visibility"]);
  require_content_visibility_allowed($visibility, $user, $hasValidApiKey, "gear");
  if (content_shares_more($row["visibility"], $visibility)) require_can_share($user);
  content_require_shareable($row, $visibility, $user, $hasValidApiKey);
  licensed_require_shareable($pdo, "homebrew", $row, $visibility);
  $clean = homebrew_clean_body($body);
  if ($visibility === "official" && ($clean["aiUse"] ?? null) === "some") content_require_ai_free_for_official($pdo, "homebrew", ["data" => json_encode($clean)]);
  rate_limit(120, 3600, "homebrew-write");
  $updated = homebrew_write($pdo, $row["id"], $clean, $visibility, null, $row);
  npc_cleanup_media($pdo, array_diff(homebrew_media_files($row), homebrew_media_files($updated)));
  homebrew_respond($pdo, 200, $updated, $user, $hasValidApiKey);
}

function homebrew_copy(PDO $pdo, array $source, bool $hasValidApiKey): void {
  require_csrf();
  $user = require_auth($pdo);
  homebrew_require_room($pdo, $user);
  $data = json_decode($source["data"] ?? "", true);
  $clean = ["kind" => $source["kind"], "entry" => is_array($data["entry"] ?? null) ? homebrew_entry_for_viewer($pdo, $source, $data["entry"], $user) : ["name" => $source["name"]]];
  if (isset($data["description"])) $clean["description"] = $data["description"];
  $clean += array_intersect_key(is_array($data) ? $data : [], array_flip(["aiUse", "aiNote"]));
  $row = homebrew_write($pdo, uuid4(), $clean, "private", ["owner_user_id" => $user["id"], "source_id" => $source["id"]]);
  licensed_copy_mark($pdo, "homebrew", $source, (string)$row["id"], (string)$user["id"]);
  homebrew_respond($pdo, 201, $row, $user, $hasValidApiKey);
}

function handle_homebrew(PDO $pdo, array $tail, bool $hasValidApiKey): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = current_user($pdo);

  if (count($tail) === 1) {
    if ($method === "GET") homebrew_list($pdo, $user, $hasValidApiKey);
    if ($method === "POST") homebrew_create($pdo, $hasValidApiKey);
    respond_error(405, "method_not_allowed");
  }

  // POST /homebrew/media (raw image body): a handout picture, stored like NPC images; returns its
  // URL for an entry's "image" field. Unused uploads are swept by the media cleanup.
  if (count($tail) === 2 && $tail[1] === "media") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    require_csrf_unless_api_key($hasValidApiKey);
    content_require_actor($pdo, $hasValidApiKey);
    rate_limit(60, 3600, "homebrew-media");
    $file = npc_store_image(npc_process_image(read_upload_body(), "handout"));
    respond(201, ["url" => npc_media_base_url() . "/npc-media/" . $file]);
  }

  // POST /homebrew/media/import { url }: the same, for a picture the API downloads itself (from
  // Owlbear Rodeo's image CDN only; see image_import_origins), when the browser can't read it.
  if (count($tail) === 3 && $tail[1] === "media" && $tail[2] === "import") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    require_csrf_unless_api_key($hasValidApiKey);
    content_require_actor($pdo, $hasValidApiKey);
    $url = parse_body()["url"] ?? null;
    if (!is_string($url) || $url === "" || strlen($url) > 2000) respond_error(400, "missing_fields");
    rate_limit(60, 3600, "homebrew-media");
    $file = npc_store_image(npc_process_image(fetch_import_image($url), "handout"));
    respond(201, ["url" => npc_media_base_url() . "/npc-media/" . $file]);
  }

  // Copying from a module version (?list=): the entry as that version has it, even if the author
  // has since changed or deleted it.
  if (count($tail) === 3 && $tail[2] === "copy" && $method === "POST" && isset($_GET["list"])) {
    $versionRow = module_row_from($pdo, (string)$_GET["list"], $user, "homebrew", (string)$tail[1]);
    if ($versionRow !== null) homebrew_copy($pdo, $versionRow, $hasValidApiKey);
  }

  $row = homebrew_fetch_row($pdo, (string)$tail[1]);
  // Someone else's private entries are indistinguishable from missing ones.
  $reading = (count($tail) === 2 && $method === "GET") || (count($tail) === 3 && $tail[2] === "copy");
  // "Modules only", and not yours: as the module or place you have it from does.
  if ($row && !content_can_view($row, $user, $hasValidApiKey)) {
    $row = $reading ? content_shared_module_row($pdo, "homebrew", $row, $user, isset($_GET["list"]) ? (string)$_GET["list"] : null) : null;
  }
  if (!$row) respond_error(404, "not_found");

  if (count($tail) === 2) {
    if ($method === "GET") homebrew_respond($pdo, 200, $row, $user, $hasValidApiKey);
    if (!in_array($method, ["PUT", "DELETE"], true)) respond_error(405, "method_not_allowed");
    require_csrf_unless_api_key($hasValidApiKey);
    if (!content_can_edit($row, $user, $hasValidApiKey)) respond_error(403, "forbidden");
    if ($method === "PUT") homebrew_update($pdo, $row, $user, $hasValidApiKey);
    homebrew_delete_row($pdo, $row);
    respond(200, ["ok" => true]);
  }

  if (count($tail) === 3 && $tail[2] === "copy") {
    if ($method !== "POST") respond_error(405, "method_not_allowed");
    homebrew_copy($pdo, $row, $hasValidApiKey);
  }

  respond_error(404, "not_found");
}
