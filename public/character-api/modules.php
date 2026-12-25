<?php

declare(strict_types=1);

// Modules: a list (npc-lists.php) with a cover, blurb, tier and player ranges and sections
// (acts/scenes pointing at the list's NPCs and homebrew), plus published versions. Included from index.php.
//
// A version is a snapshot of the module and its members (the rows as they were) with a changelog.
// Once a module has a version, everyone but its owner sees a version, never the work in progress:
// followers the latest or the one they stay on (follows.php), anyone
// else the latest. Only members others can see (public, official) go into a snapshot. Members later
// hidden by moderation drop out of every snapshot; members the author deletes stay (a GM's table
// keeps working). A list that stops being a module serves its live members again (versions kept).
//
//   PUT  /npc-lists/:id/module        { cover?, blurb?, tierMin?, tierMax?, playersMin?, playersMax?, length?, sections }
//                                     (length: MODULE_LENGTHS), synopsis?, background?, hooks?
//                                     [{id, text, handoutId?}], clocks? [{id, name, size 2-12, whenFull?,
//                                     everyRounds?}], lore? [{id, name, text?, shown}] (linked from its
//                                     text as [[Name]]; shown: players know it from the start), tools? (MODULE_TOOLS; left out: worked out from
//                                     what the module uses), files? [{id (an uploaded file of the list,
//                                     module-files.php), title?, kind: pdf|map|image|font, gridSize? (maps,
//                                     pixels a square), playerFileId? (maps: the players' picture),
//                                     pins? (maps: the map key, numbered in order: [{id, x, y (0-1),
//                                     label?, sectionId?}])}]
//                                     (name, mime, bytes, width, height are filled in from the upload;
//                                     ai: true for a picture our AI map tool drew), aiNote? (with aiUse "some": what
//                                     AI was used for, up to 200 characters), aiUse? ("none": made
//                                     without AI, refused while the module has a file our AI drew; "some"),
//                                     mature? (true: would be rated 18A / M, Badge Licence 5; kept only when true),
//                                     style? (the print style, sdk moduleStyle.ts: {name, page {size a4|letter,
//                                     margin mm, columns 1|2, footer?, notice?, badge?, color?, image? {fileId,
//                                     fit cover|contain|tile, strength 0-100}, firstPageImage? {fileId, fit},
//                                     frame? {fileId}, coverPage?, sectionBreak? none|page}, accent, roles {<role>:
//                                     {font, size, color, weight, italic?, uppercase?, lineHeight, spaceBefore,
//                                     spaceAfter, background?, border? {style none|line|double|dashed|bar|cut, width pt,
//                                     color|null (accent), radius pt}, borderImage? {fileId, slice %, width pt}}}};
//                                     pictures are the module's image/map files or "official:<name>"; checked
//                                     by module_clean_style).
//                                     A section is {id, title, blocks, leads?}: blocks in order,
//                                     {id, type: text|readAloud, text}, {id, type: clue, text, to?},
//                                     {id, type: member, member: {type: npc|homebrew, id}}, {id, type:
//                                     file, fileId, display? banner|page} (one of the module's files; display: how a
//                                     picture prints, in the column when absent);
//                                     leads [{to, if?}] (to: a section id). Sections in the older shape
//                                     (notes, readAloud, items, clues) are taken and turned into blocks,
//                                     and every module is served with blocks (module_normalise).
//                                     places? ([{ id }] it uses: places.php),
//                                     place? (what makes it a place rather than a module: places.php)
//                                     (null: back to a plain list)                     owner
//   GET  /npc-lists/:id/versions      the versions (no snapshots)                       owner
//   POST /npc-lists/:id/versions      { label?, changelog } publish a version          owner
//   PATCH  /npc-lists/:id/versions/:vid  { label?, changelog? } relabel / reword         owner
//   DELETE /npc-lists/:id/versions/:vid  withdraw it (not the only one): its followers  owner
//          on it move to the latest; its snapshot's pictures go once nothing else uses them
//   GET  /npc-lists/:id/changes       unpublished changes (live vs latest version), skipped count  owner
//   GET  /community/lists/:id/versions                     versions (anyone who can see the list)
//   GET  /community/lists/:id/changes?from=<vid>&to=<vid>  what changed between two versions
//   PUT  /community/lists/:id/follow, /seen               follow, switch version, read what's new (follows.php)
//   GET  /npcs?list=, /homebrew?list=, /homebrew?scope=lists serve the viewer's version.

const NPC_LIST_VERSIONS_TABLE = "npc_list_versions";
const MODULE_SECTIONS_MAX = 50;
const MODULE_SECTION_ITEMS_MAX = 200;
const MODULE_TEXT_MAX = 4000;
/** The module object as stored (npc_lists.module is MEDIUMTEXT on MySQL, up to 16 MB). */
const MODULE_JSON_MAX = 1024 * 1024;
const MODULE_SNAPSHOT_MAX = 8 * 1024 * 1024;
/** Versions kept in memory while answering one request, in bytes of JSON. */
const MODULE_SNAPSHOTS_KEPT = 8 * 1024 * 1024;
const MODULE_VERSIONS_MAX = 200;
/** How long a module runs (sdk MODULE_LENGTHS). */
const MODULE_LENGTHS = ["oneshot", "short", "long", "campaign"];
const MODULE_HOOKS_MAX = 20;
const MODULE_CLOCKS_MAX = 20;
const MODULE_CLUES_MAX = 30;
const MODULE_LORE_MAX = 200;
const MODULE_LEADS_MAX = 20;
const MODULE_LINE_MAX = 1000;
const MODULE_BLOCKS_MAX = 300;
const MODULE_FILE_KINDS = ["pdf", "map", "image"];
const MODULE_GRID_DEFAULT = 150;
/** Optional parts of a module (sdk MODULE_TOOLS): clues and leads ("paths"), clocks, map keys (pins on maps). */
const MODULE_TOOLS = ["paths", "clocks", "mapkey"];
/** Numbered pins on one map (its key): each at a point of the picture (0-1 across and down). */
const MODULE_MAP_PINS_MAX = 100;
/** What browsing shows of a module (npc_lists.module_card): its details without sections. */
const MODULE_CARD_FIELDS = ["cover", "blurb", "tierMin", "tierMax", "playersMin", "playersMax", "length", "aiUse", "aiNote", "mature"];
// The author's word on AI-made content: "none" (made without AI) or "some". Left out: not said.
const MODULE_AI_USES = ["none", "some"];
/** With aiUse "some": what AI was used for (AI use policy), shown beside the label. */
const MODULE_AI_NOTE_MAX = 200;

function ensure_module_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(255)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $big = $mysql ? "LONGTEXT" : "TEXT";
  $mid = $mysql ? "MEDIUMTEXT" : "TEXT";
  if (!column_exists($pdo, NPC_LISTS_TABLE, "module")) {
    $pdo->exec("ALTER TABLE " . NPC_LISTS_TABLE . " ADD COLUMN module {$mid} NULL");
  } elseif ($mysql && column_data_type($pdo, NPC_LISTS_TABLE, "module") === "text") {
    // TEXT holds 64 KB; modules may be up to MODULE_JSON_MAX.
    $pdo->exec("ALTER TABLE " . NPC_LISTS_TABLE . " MODIFY module MEDIUMTEXT NULL");
  }
  ensure_place_schema($pdo);
  $backfillCards = !column_exists($pdo, NPC_LISTS_TABLE, "module_card");
  if ($backfillCards) $pdo->exec("ALTER TABLE " . NPC_LISTS_TABLE . " ADD COLUMN module_card TEXT NULL");
  if (!column_exists($pdo, NPC_LIST_FOLLOWS_TABLE, "version_id")) {
    $pdo->exec("ALTER TABLE " . NPC_LIST_FOLLOWS_TABLE . " ADD COLUMN version_id {$key} NULL");
  }
  $q = fn(string $t) => $mysql ? "`{$t}`" : $t;
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$q(NPC_LIST_VERSIONS_TABLE)} (
  id {$key} PRIMARY KEY,
  list_id {$key} NOT NULL,
  number INTEGER NOT NULL,
  label {$short} NOT NULL,
  changelog TEXT NULL,
  snapshot {$big} NOT NULL,
  created_at {$time} NOT NULL
)
SQL
  );
  create_index_if_missing($pdo, NPC_LIST_VERSIONS_TABLE, "idx_npc_list_versions_list", "list_id");
  ensure_follow_schema($pdo);
  if ($backfillCards) {
    foreach ($pdo->query("SELECT id FROM " . NPC_LISTS_TABLE . " WHERE module IS NOT NULL AND module <> ''")->fetchAll(PDO::FETCH_COLUMN) ?: [] as $listId) {
      module_card_refresh($pdo, (string)$listId);
    }
  }
}

// ---- the module object -------------------------------------------------------------

function module_int($raw, int $min, int $max): ?int {
  if ($raw === null || $raw === "") return null;
  if (!is_numeric($raw)) respond_error(400, "invalid_module", ["message" => "Ranges must be whole numbers."]);
  return max($min, min($max, (int)$raw));
}

function module_text($raw, int $max): ?string {
  if ($raw === null) return null;
  if (!is_string($raw)) respond_error(400, "invalid_module", ["message" => "Text fields must be text."]);
  $text = trim(mb_substr($raw, 0, $max));
  return $text === "" ? null : $text;
}

/** An id as sent (letters, digits, _ and -, up to 40), else a new one. */
function module_id($raw): string {
  return is_string($raw) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $raw) ? $raw : substr(bin2hex(random_bytes(6)), 0, 12);
}

/** A list of objects (up to $max) from a request body; anything else is a 400. */
function module_list($raw, int $max, string $what): array {
  if ($raw === null) return [];
  if (!is_array($raw) || !array_is_list($raw) || count($raw) > $max) respond_error(400, "invalid_module", ["message" => "Up to {$max} {$what}."]);
  foreach ($raw as $entry) {
    if (!is_array($entry)) respond_error(400, "invalid_module", ["message" => "Each of the {$what} must be an object."]);
  }
  return $raw;
}

/** A cleaned module from a request body; section items that aren't members are dropped. */
function module_clean(array $body, array $members, array $files = [], array $places = [], array $placeParts = [], ?array $previous = null): array {
  $module = [];
  // What it already shows of places: kept while the place doesn't have it (hidden, taken out for a while).
  $shownBefore = [];
  foreach ($previous["sections"] ?? [] as $section) {
    foreach ($section["blocks"] ?? [] as $block) {
      if (isset($block["place"]) && ($part = module_block_part($block)) !== null) $shownBefore["{$block["place"]}:{$part[0]}:{$part[1]}"] = true;
    }
  }
  if (isset($body["cover"]) && $body["cover"] !== "") {
    if (!npc_media_url_is_ours($body["cover"])) {
      respond_error(400, "invalid_module", ["message" => "The cover must be an image uploaded to Whisperspace."]);
    }
    $module["cover"] = $body["cover"];
  }
  if (($blurb = module_text($body["blurb"] ?? null, MODULE_TEXT_MAX)) !== null) $module["blurb"] = $blurb;
  // Tiers are the enemies' (NPC tiers 0-5, sdk NPC_TIERS): characters have no tiers.
  foreach (["tierMin" => [0, 5], "tierMax" => [0, 5], "playersMin" => [1, 12], "playersMax" => [1, 12]] as $field => [$min, $max]) {
    $value = module_int($body[$field] ?? null, $min, $max);
    if ($value !== null) $module[$field] = $value;
  }
  $length = $body["length"] ?? null;
  if ($length !== null && $length !== "") {
    if (!in_array($length, MODULE_LENGTHS, true)) respond_error(400, "invalid_module", ["message" => "Length must be one of " . implode(", ", MODULE_LENGTHS) . "."]);
    $module["length"] = $length;
  }
  foreach ([["tierMin", "tierMax"], ["playersMin", "playersMax"]] as [$lo, $hi]) {
    if (isset($module[$lo], $module[$hi]) && $module[$lo] > $module[$hi]) [$module[$lo], $module[$hi]] = [$module[$hi], $module[$lo]];
  }
  foreach (["synopsis", "background"] as $field) {
    if (($text = module_text($body[$field] ?? null, MODULE_TEXT_MAX)) !== null) $module[$field] = $text;
  }
  $hooks = [];
  foreach (module_list($body["hooks"] ?? null, MODULE_HOOKS_MAX, "hooks") as $hook) {
    $text = module_text($hook["text"] ?? null, MODULE_LINE_MAX);
    if ($text === null) continue;
    $clean = ["id" => module_id($hook["id"] ?? null), "text" => $text];
    $handout = $hook["handoutId"] ?? null;
    if (is_string($handout) && isset($members["homebrew"][$handout])) $clean["handoutId"] = $handout;
    $hooks[] = $clean;
  }
  if ($hooks) $module["hooks"] = $hooks;
  $clocks = [];
  foreach (module_list($body["clocks"] ?? null, MODULE_CLOCKS_MAX, "clocks") as $i => $clock) {
    $clean = [
      "id" => module_id($clock["id"] ?? null),
      "name" => module_text($clock["name"] ?? null, 80) ?? "Clock " . ($i + 1),
      "size" => module_int($clock["size"] ?? null, 2, 12) ?? 6,
    ];
    if (($whenFull = module_text($clock["whenFull"] ?? null, MODULE_LINE_MAX)) !== null) $clean["whenFull"] = $whenFull;
    if (($every = module_int($clock["everyRounds"] ?? null, 1, 100)) !== null) $clean["everyRounds"] = $every;
    $clocks[] = $clean;
  }
  if ($clocks) $module["clocks"] = $clocks;
  // Lore: named entries the module's text links to as [[Name]]; shown: players know it from the start.
  $lore = [];
  $loreIds = [];
  foreach (module_list($body["lore"] ?? null, MODULE_LORE_MAX, "lore entries") as $entry) {
    $loreName = module_text($entry["name"] ?? null, 120);
    if ($loreName === null) continue;
    $id = module_id($entry["id"] ?? null);
    while (isset($loreIds[$id])) $id = module_id(null);
    $loreIds[$id] = true;
    $clean = ["id" => $id, "name" => $loreName, "shown" => ($entry["shown"] ?? false) === true];
    if (($text = module_text($entry["text"] ?? null, MODULE_TEXT_MAX)) !== null) $clean["text"] = $text;
    $lore[] = $clean;
  }
  if ($lore) $module["lore"] = $lore;
  if (($place = place_clean($body["place"] ?? null)) !== null) $module["place"] = $place;
  elseif ($places) $module["places"] = $places;

  // Files: uploads of this list, each once, described (what kind, a title, a map's grid and player version).
  $moduleFiles = [];
  foreach (module_list($body["files"] ?? null, MODULE_FILES_PER_LIST, "files") as $file) {
    $fileId = $file["id"] ?? null;
    if (!is_string($fileId) || !isset($files[$fileId]) || isset($moduleFiles[$fileId])) continue;
    $row = $files[$fileId];
    $image = MODULE_FILE_TYPES[$row["mime"]]["image"] ?? false;
    $kind = $image ? (($file["kind"] ?? null) === "map" ? "map" : "image") : (MODULE_FILE_TYPES[$row["mime"]]["kind"] ?? "pdf");
    $clean = ["id" => $fileId, "kind" => $kind, "name" => $row["name"], "mime" => $row["mime"], "bytes" => (int)$row["bytes"]];
    if (!empty($row["ai"])) $clean["ai"] = true;
    if ($image) $clean += ["width" => (int)$row["width"], "height" => (int)$row["height"]];
    if (($title = module_text($file["title"] ?? null, 120)) !== null) $clean["title"] = $title;
    if ($kind === "map") {
      $clean["gridSize"] = module_int($file["gridSize"] ?? null, 10, 1000) ?? MODULE_GRID_DEFAULT;
      $player = $file["playerFileId"] ?? null;
      if (is_string($player) && $player !== $fileId && isset($files[$player]) && (MODULE_FILE_TYPES[$files[$player]["mime"]]["image"] ?? false)) $clean["playerFileId"] = $player;
      // The map key: pins numbered by their order. Sections they point to are checked once sections are read.
      $pins = [];
      $pinIds = [];
      foreach (module_list($file["pins"] ?? null, MODULE_MAP_PINS_MAX, "pins on a map") as $pin) {
        if (!is_numeric($pin["x"] ?? null) || !is_numeric($pin["y"] ?? null)) respond_error(400, "invalid_module", ["message" => "A pin needs x and y (0 to 1)."]);
        $id = module_id($pin["id"] ?? null);
        while (isset($pinIds[$id])) $id = module_id(null);
        $pinIds[$id] = true;
        $p = ["id" => $id, "x" => round(max(0, min(1, (float)$pin["x"])), 4), "y" => round(max(0, min(1, (float)$pin["y"])), 4)];
        if (($label = module_text($pin["label"] ?? null, 120)) !== null) $p["label"] = $label;
        if (is_string($pin["sectionId"] ?? null)) $p["sectionId"] = $pin["sectionId"];
        $pins[] = $p;
      }
      if ($pins) $clean["pins"] = $pins;
    }
    $moduleFiles[$fileId] = $clean;
  }
  if ($moduleFiles) $module["files"] = array_values($moduleFiles);

  $aiUse = $body["aiUse"] ?? null;
  if ($aiUse !== null && $aiUse !== "") {
    if (!in_array($aiUse, MODULE_AI_USES, true)) respond_error(400, "invalid_module", ["message" => "aiUse must be one of " . implode(", ", MODULE_AI_USES) . "."]);
    $module["aiUse"] = $aiUse;
  }
  // Mature (Badge Licence 5: would be rated 18A / M): kept only when true.
  if (($body["mature"] ?? null) === true) $module["mature"] = true;
  if (($module["aiUse"] ?? null) === "some" && ($aiNote = module_text($body["aiNote"] ?? null, MODULE_AI_NOTE_MAX)) !== null) $module["aiNote"] = $aiNote;
  // "Made without AI" can't stand beside a picture we know our AI drew (a map, or a map's players' version).
  if (($module["aiUse"] ?? null) === "none") {
    $drawn = [];
    foreach ($moduleFiles as $f) {
      if (!empty($f["ai"]) || (isset($f["playerFileId"]) && !empty($files[$f["playerFileId"]]["ai"]))) $drawn[] = $f["title"] ?? $f["name"];
    }
    if ($drawn) respond_error(400, "ai_content", ["message" => "This module has pictures drawn with AI, so it can't say it was made without AI.", "files" => $drawn]);
  }

  $sections = [];
  $blockIds = [];
  $raw = $body["sections"] ?? [];
  if (!is_array($raw) || count($raw) > MODULE_SECTIONS_MAX) respond_error(400, "invalid_module", ["message" => "Up to " . MODULE_SECTIONS_MAX . " sections."]);
  foreach (array_values($raw) as $i => $section) {
    if (!is_array($section)) respond_error(400, "invalid_module", ["message" => "Each section must be an object."]);
    $title = module_text($section["title"] ?? null, 120) ?? "Section " . ($i + 1);
    $id = module_id($section["id"] ?? null);
    $blocks = [];
    $seenMembers = [];
    $clueCount = 0;
    $rawBlocks = module_section_blocks($section);
    if (count($rawBlocks) > MODULE_BLOCKS_MAX) respond_error(400, "invalid_module", ["message" => "Up to " . MODULE_BLOCKS_MAX . " blocks in a section."]);
    foreach ($rawBlocks as $block) {
      if (!is_array($block)) respond_error(400, "invalid_module", ["message" => "Each block must be an object."]);
      $type = $block["type"] ?? null;
      $blockId = module_id($block["id"] ?? null);
      while (isset($blockIds[$blockId])) $blockId = module_id(null);
      if ($type === "text" || $type === "readAloud") {
        if (($text = module_text($block["text"] ?? null, MODULE_TEXT_MAX)) === null) continue;
        $clean = ["id" => $blockId, "type" => $type, "text" => $text];
      } elseif ($type === "clue") {
        if (($text = module_text($block["text"] ?? null, MODULE_LINE_MAX)) === null) continue;
        if (++$clueCount > MODULE_CLUES_MAX) respond_error(400, "invalid_module", ["message" => "Up to " . MODULE_CLUES_MAX . " clues in a section."]);
        $clean = ["id" => $blockId, "type" => "clue", "text" => $text];
        if (is_string($block["to"] ?? null) && $block["to"] !== "") $clean["to"] = $block["to"];
      } elseif (isset($block["place"]) || $type === "merchant") {
        // Something of a place the module uses, or (a place's own section) one of its merchants.
        $from = $block["place"] ?? null;
        $part = module_block_part($block);
        if ($part === null || !is_string($part[0]) || !is_string($part[1]) || $part[1] === "") continue;
        if ($from === null) {
          if (!in_array($part[1], array_column($module["place"]["merchants"] ?? [], "id"), true)) continue;
        } elseif (!is_string($from) || !array_key_exists($from, $placeParts) || ($placeParts[$from] !== null && !isset($placeParts[$from][$part[0]][$part[1]]) && !isset($shownBefore["{$from}:{$part[0]}:{$part[1]}"]))) {
          continue; // (null: it can't be opened now, so what was there stays)
        }
        $seen = "{$from}:{$part[0]}:{$part[1]}";
        if (isset($seenMembers[$seen]) || count($seenMembers) >= MODULE_SECTION_ITEMS_MAX) continue;
        $seenMembers[$seen] = true;
        $clean = ["id" => $blockId, "type" => $type] + ($type === "member" ? ["member" => ["type" => $part[0], "id" => $part[1]]] : ($type === "file" ? ["fileId" => $part[1]] : ["merchantId" => $part[1]]));
        if ($from !== null) $clean["place"] = $from;
      } elseif ($type === "file") {
        $fileId = $block["fileId"] ?? null;
        if (!is_string($fileId) || !isset($moduleFiles[$fileId]) || isset($seenMembers["file:{$fileId}"])) continue;
        $seenMembers["file:{$fileId}"] = true;
        $clean = ["id" => $blockId, "type" => "file", "fileId" => $fileId];
        // How a picture prints: in the column (the default), a banner across the page, or a page of its own.
        if (in_array($block["display"] ?? null, ["banner", "page"], true)) $clean["display"] = $block["display"];
      } elseif ($type === "member") {
        $memberType = $block["member"]["type"] ?? null;
        $memberId = $block["member"]["id"] ?? null;
        if (!in_array($memberType, ["npc", "homebrew", "official"], true) || !is_string($memberId) || !isset($members[$memberType][$memberId])) continue;
        if (isset($seenMembers["{$memberType}:{$memberId}"]) || count($seenMembers) >= MODULE_SECTION_ITEMS_MAX) continue;
        $seenMembers["{$memberType}:{$memberId}"] = true;
        $clean = ["id" => $blockId, "type" => "member", "member" => ["type" => $memberType, "id" => $memberId]];
      } else {
        respond_error(400, "invalid_module", ["message" => "Blocks are text, readAloud, clue, member, file or merchant."]);
      }
      $blockIds[$blockId] = true;
      $blocks[] = $clean;
    }
    $clean = ["id" => $id, "title" => $title, "blocks" => $blocks];
    $leads = [];
    foreach (module_list($section["leads"] ?? null, MODULE_LEADS_MAX, "leads") as $lead) {
      if (!is_string($lead["to"] ?? null)) continue;
      $l = ["to" => $lead["to"]];
      if (($if = module_text($lead["if"] ?? null, 200)) !== null) $l["if"] = $if;
      $leads[] = $l;
    }
    if ($leads) $clean["leads"] = $leads;
    $sections[] = $clean;
  }
  // Clues and leads point at sections of this module (not their own, for leads); others are dropped.
  $ids = array_flip(array_column($sections, "id"));
  foreach ($sections as &$section) {
    foreach ($section["blocks"] as $k => $block) {
      if ($block["type"] === "clue" && isset($block["to"]) && !isset($ids[$block["to"]])) unset($section["blocks"][$k]["to"]);
    }
    if (isset($section["leads"])) {
      $seen = [];
      $section["leads"] = array_values(array_filter($section["leads"], function ($lead) use ($ids, $section, &$seen) {
        if (!isset($ids[$lead["to"]]) || $lead["to"] === $section["id"] || isset($seen[$lead["to"] . "|" . ($lead["if"] ?? "")])) return false;
        return $seen[$lead["to"] . "|" . ($lead["if"] ?? "")] = true;
      }));
      if (!$section["leads"]) unset($section["leads"]);
    }
  }
  unset($section);
  $module["sections"] = $sections;
  // Pins point only at sections the module has.
  foreach ($module["files"] ?? [] as $i => $f) {
    foreach ($f["pins"] ?? [] as $j => $pin) {
      if (isset($pin["sectionId"]) && !isset($ids[$pin["sectionId"]])) unset($module["files"][$i]["pins"][$j]["sectionId"]);
    }
  }
  if (array_key_exists("tools", $body) && $body["tools"] !== null) {
    if (!is_array($body["tools"]) || !array_is_list($body["tools"])) respond_error(400, "invalid_module", ["message" => "Tools must be a list."]);
    $module["tools"] = array_values(array_intersect(MODULE_TOOLS, $body["tools"]));
  } else {
    $module["tools"] = module_used_tools($module);
  }
  if (array_key_exists("style", $body) && $body["style"] !== null) {
    $fontFiles = [];
    $imageFiles = [];
    foreach ($module["files"] ?? [] as $f) {
      if (($f["kind"] ?? null) === "font") $fontFiles[$f["id"]] = true;
      if (in_array($f["kind"] ?? null, ["image", "map"], true)) $imageFiles[$f["id"]] = true;
    }
    $module["style"] = module_clean_style($body["style"], $fontFiles, $imageFiles);
  }
  if (strlen(json_encode($module, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > MODULE_JSON_MAX) respond_error(413, "module_too_large");
  return $module;
}

function module_decode(?string $json): ?array {
  if ($json === null || $json === "") return null;
  $module = json_decode($json, true);
  return is_array($module) ? $module : null;
}

/**
 * Store what browsing shows of a list's module (npc_lists.module_card): the latest version's
 * details, or the live module's before the first version (what everyone but the owner sees);
 * null for a plain list. Run whenever the module or its versions change.
 */
function module_card_refresh(PDO $pdo, string $listId): void {
  $stmt = $pdo->prepare("SELECT module FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $listId]);
  $module = module_decode($stmt->fetchColumn() ?: null);
  if ($module !== null && ($latest = module_latest_version($pdo, $listId)) !== null) {
    $snap = $pdo->prepare("SELECT snapshot FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE id = :id");
    $snap->execute([":id" => $latest["id"]]);
    $snapshot = json_decode((string)$snap->fetchColumn(), true);
    $module = is_array($snapshot["module"] ?? null) ? $snapshot["module"] : [];
  }
  if ($module !== null) $module = place_without_hidden_parent($pdo, $module);
  $card = $module === null ? null : array_intersect_key($module, array_flip(MODULE_CARD_FIELDS));
  $place = $module["place"] ?? null;
  // The names of the shared places it uses; browsing also counts a module with any as having something in it.
  $placeNames = $module === null ? [] : array_values(array_diff(array_column($module["places"] ?? [], "name"), module_private_places($pdo, $module)));
  if ($placeNames) $card["places"] = $placeNames;
  if ($place) $card["place"] = array_intersect_key($place, ["kind" => 1, "parentName" => 1]);
  $pdo->prepare("UPDATE " . NPC_LISTS_TABLE . " SET module_card = :card, place_kind = :kind, place_parent_id = :parent WHERE id = :id")
    ->execute([":kind" => $place["kind"] ?? null, ":parent" => $place["parent"] ?? null, ":card" => $card === null ? null : json_encode((object)$card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ":id" => $listId]);
}

/** Member ids of a list: ["npc" => [id => true], "homebrew" => [id => true], "official" => [key => true]]. */
function module_member_ids(PDO $pdo, string $listId): array {
  $out = ["npc" => [], "homebrew" => [], "official" => array_fill_keys(npc_list_official_keys($pdo, $listId), true)];
  $stmt = $pdo->prepare("SELECT npc_id FROM " . NPC_LIST_ITEMS_TABLE . " WHERE list_id = :id");
  $stmt->execute([":id" => $listId]);
  foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $out["npc"][$id] = true;
  $stmt = $pdo->prepare("SELECT homebrew_id FROM " . NPC_LIST_HOMEBREW_TABLE . " WHERE list_id = :id");
  $stmt->execute([":id" => $listId]);
  foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $out["homebrew"][$id] = true;
  return $out;
}

/**
 * A section's blocks as sent or stored: its blocks, or for the older shape its readAloud, notes,
 * clues and items turned into blocks (ids worked out from the section, so they stay the same).
 * Not checked: module_clean checks what's sent.
 */
function module_section_blocks(array $section): array {
  if (array_key_exists("blocks", $section)) {
    if (!is_array($section["blocks"]) || !array_is_list($section["blocks"])) respond_error(400, "invalid_module", ["message" => "A section's blocks must be a list."]);
    return $section["blocks"];
  }
  $sid = is_string($section["id"] ?? null) ? $section["id"] : "";
  $legacyId = fn(string $what) => substr(md5("{$sid}|{$what}"), 0, 12);
  $blocks = [];
  foreach (["readAloud", "notes"] as $field) {
    if (is_string($section[$field] ?? null) && $section[$field] !== "") {
      $blocks[] = ["id" => $legacyId($field), "type" => $field === "notes" ? "text" : "readAloud", "text" => $section[$field]];
    }
  }
  foreach (is_array($section["clues"] ?? null) ? $section["clues"] : [] as $clue) {
    if (is_array($clue)) $blocks[] = ["type" => "clue"] + $clue + ["id" => $legacyId("clue" . count($blocks))];
  }
  foreach (is_array($section["items"] ?? null) ? $section["items"] : [] as $item) {
    if (is_array($item) && is_string($item["type"] ?? null) && is_string($item["id"] ?? null)) {
      $blocks[] = ["id" => $legacyId("{$item["type"]}:{$item["id"]}"), "type" => "member", "member" => ["type" => $item["type"], "id" => $item["id"]]];
    }
  }
  return $blocks;
}

/** The optional tools a module uses: paths if it has clues or leads, clocks if it has clocks. */
function module_used_tools(array $module): array {
  $paths = false;
  foreach ($module["sections"] ?? [] as $section) {
    if (!empty($section["leads"])) $paths = true;
    foreach ($section["blocks"] ?? [] as $block) if (($block["type"] ?? null) === "clue") $paths = true;
  }
  $mapKey = false;
  foreach ($module["files"] ?? [] as $f) if (!empty($f["pins"])) $mapKey = true;
  return array_keys(array_filter(["paths" => $paths, "clocks" => !empty($module["clocks"]), "mapkey" => $mapKey]));
}

/** Text roles of a print style (sdk MODULE_TEXT_ROLES). */
const MODULE_TEXT_ROLES = ["body", "heading1", "heading2", "heading3", "readAloud", "sidebar", "statBlock", "table", "caption"];

/**
 * A module's print style, checked: the shape and ranges the builder's print view uses (sdk
 * cleanModuleStyle does the same and fills gaps). Fonts are a family name (the builder falls back
 * from families it doesn't bundle) or "file:<id>" of one of the module's font files; anything
 * else is dropped. 400 when it isn't a style at all.
 */
function module_clean_style($raw, array $fontFiles, array $imageFiles = []): array {
  if (!is_array($raw) || array_is_list($raw)) respond_error(400, "invalid_module", ["message" => "The style must be an object."]);
  $hex = fn($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : null;
  $num = function ($v, float $lo, float $hi): ?float {
    return is_int($v) || is_float($v) ? round(max($lo, min($hi, (float)$v)), 2) : null;
  };
  $style = [];
  if (($name = module_text($raw["name"] ?? null, 60)) !== null) $style["name"] = $name;
  $page = is_array($raw["page"] ?? null) ? $raw["page"] : [];
  $cleanPage = [];
  if (in_array($page["size"] ?? null, ["a4", "letter"], true)) $cleanPage["size"] = $page["size"];
  if (($m = $num($page["margin"] ?? null, 5, 40)) !== null) $cleanPage["margin"] = $m;
  if (in_array($page["columns"] ?? null, [1, 2], true)) $cleanPage["columns"] = $page["columns"];
  // Page furniture (creator kit): footer line, licence notice, badge; on unless turned off.
  foreach (["footer", "notice", "badge"] as $flag) if (is_bool($page[$flag] ?? null)) $cleanPage[$flag] = $page[$flag];
  // Page art (sdk moduleStyle.ts): paper colour, a background picture, another for page 1, a frame
  // over every page, a cover page, sections starting on a new page. A picture is one of the
  // module's image files or "official:<name>" (art the builder ships with).
  $picture = fn($v) => is_string($v) && (isset($imageFiles[$v]) || preg_match('/^official:[a-z0-9-]{1,40}$/', $v)) ? $v : null;
  if (array_key_exists("color", $page)) $cleanPage["color"] = $hex($page["color"]);
  foreach (["image" => ["cover", "contain", "tile"], "firstPageImage" => ["cover", "contain"]] as $key => $fits) {
    if (!array_key_exists($key, $page)) continue;
    $art = $page[$key];
    $fileId = is_array($art) ? $picture($art["fileId"] ?? null) : null;
    if ($fileId === null) { $cleanPage[$key] = null; continue; }
    $clean = ["fileId" => $fileId, "fit" => in_array($art["fit"] ?? null, $fits, true) ? $art["fit"] : "cover"];
    if ($key === "image") $clean["strength"] = (int)($num($art["strength"] ?? null, 0, 100) ?? 100);
    $cleanPage[$key] = $clean;
  }
  if (array_key_exists("frame", $page)) {
    $fileId = is_array($page["frame"]) ? $picture($page["frame"]["fileId"] ?? null) : null;
    $cleanPage["frame"] = $fileId === null ? null : ["fileId" => $fileId];
  }
  if (is_bool($page["coverPage"] ?? null)) $cleanPage["coverPage"] = $page["coverPage"];
  if (in_array($page["sectionBreak"] ?? null, ["none", "page"], true)) $cleanPage["sectionBreak"] = $page["sectionBreak"];
  if ($cleanPage) $style["page"] = $cleanPage;
  if (($accent = $hex($raw["accent"] ?? null)) !== null) $style["accent"] = $accent;
  $roles = [];
  foreach (MODULE_TEXT_ROLES as $role) {
    $r = $raw["roles"][$role] ?? null;
    if (!is_array($r)) continue;
    $c = [];
    $font = $r["font"] ?? null;
    if (is_string($font) && (preg_match('/^[A-Za-z0-9 ]{1,60}$/', $font) || (preg_match('/^file:([A-Za-z0-9_-]{1,64})$/', $font, $fm) && isset($fontFiles[$fm[1]])))) $c["font"] = $font;
    if (($v = $num($r["size"] ?? null, 6, 72)) !== null) $c["size"] = $v;
    if (($v = $hex($r["color"] ?? null)) !== null) $c["color"] = $v;
    if (($v = $num($r["weight"] ?? null, 100, 900)) !== null) $c["weight"] = (int)(round($v / 100) * 100);
    foreach (["italic", "uppercase"] as $flag) if (is_bool($r[$flag] ?? null)) $c[$flag] = $r[$flag];
    if (($v = $num($r["lineHeight"] ?? null, 0.9, 2.5)) !== null) $c["lineHeight"] = $v;
    foreach (["spaceBefore", "spaceAfter"] as $space) if (($v = $num($r[$space] ?? null, 0, 72)) !== null) $c[$space] = $v;
    if (array_key_exists("background", $r) && $r["background"] === null) $c["background"] = null;
    elseif (($v = $hex($r["background"] ?? null)) !== null) $c["background"] = $v;
    // A box's edge: a style, width and corner (points), a colour or null for the accent; and
    // optionally a picture stretched around it (border-image: slice in percent, width in points).
    if (is_array($r["border"] ?? null)) {
      $b = $r["border"];
      $clean = [];
      if (in_array($b["style"] ?? null, ["none", "line", "double", "dashed", "bar", "cut"], true)) $clean["style"] = $b["style"];
      if (($v = $num($b["width"] ?? null, 0.25, 6)) !== null) $clean["width"] = $v;
      if (array_key_exists("color", $b)) $clean["color"] = $hex($b["color"]);
      if (($v = $num($b["radius"] ?? null, 0, 24)) !== null) $clean["radius"] = $v;
      if ($clean) $c["border"] = $clean;
    }
    if (array_key_exists("borderImage", $r)) {
      $bi = $r["borderImage"];
      $fileId = is_array($bi) ? $picture($bi["fileId"] ?? null) : null;
      $c["borderImage"] = $fileId === null ? null : [
        "fileId" => $fileId,
        "slice" => $num($bi["slice"] ?? null, 1, 50) ?? 30,
        "width" => $num($bi["width"] ?? null, 2, 48) ?? 12,
      ];
    }
    if ($c) $roles[$role] = $c;
  }
  if ($roles) $style["roles"] = $roles;
  return $style;
}

/** A stored module in the shape it's served in: sections with blocks, tools filled in. */
function module_normalise(array $module): array {
  $module["sections"] = array_map(function ($section) {
    if (!is_array($section)) return $section;
    $section["blocks"] = module_section_blocks($section);
    unset($section["notes"], $section["readAloud"], $section["items"], $section["clues"]);
    return $section;
  }, is_array($module["sections"] ?? null) ? $module["sections"] : []);
  if (!isset($module["tools"])) $module["tools"] = module_used_tools($module);
  return $module;
}

/**
 * The module as served: normalised, without blocks for members that left the list or hooks' handouts that did.
 * $placeParts (module_place_parts): what the viewer has of the places it uses; blocks for the rest go too.
 */
function module_prune(array $module, array $members, ?array $placeParts = null): array {
  $module = module_normalise($module);
  $keep = function (array $block) use ($members, $placeParts): bool {
    $part = module_block_part($block);
    if ($part === null) return true;
    // From a place the module uses: there while the viewer's version of the place has it ($placeParts null: not checked).
    if (isset($block["place"])) return $placeParts === null || isset($placeParts[$block["place"]][$part[0]][$part[1]]);
    return $block["type"] !== "member" || isset($members[$part[0]][$part[1]]);
  };
  $module["sections"] = array_map(function (array $section) use ($keep) {
    $section["blocks"] = array_values(array_filter($section["blocks"], $keep));
    return $section;
  }, $module["sections"]);
  // A place the viewer can't open is left out.
  if ($placeParts !== null && isset($module["places"])) $module["places"] = array_values(array_filter($module["places"], fn($p) => isset($placeParts[$p["id"]])));
  if (is_array($module["hooks"] ?? null)) {
    $module["hooks"] = array_map(function (array $hook) use ($members) {
      if (isset($hook["handoutId"]) && !isset($members["homebrew"][$hook["handoutId"]])) unset($hook["handoutId"]);
      return $hook;
    }, $module["hooks"]);
  }
  return $module;
}

// ---- versions ---------------------------------------------------------------------

function module_version_summary(array $row): array {
  return ["id" => $row["id"], "number" => (int)$row["number"], "label" => $row["label"], "changelog" => $row["changelog"], "createdAt" => $row["created_at"]];
}

function module_versions(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT id, number, label, changelog, created_at FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE list_id = :id ORDER BY number DESC");
  $stmt->execute([":id" => $listId]);
  return array_map("module_version_summary", $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

function module_latest_version(PDO $pdo, string $listId): ?array {
  $stmt = $pdo->prepare("SELECT id, number, label, changelog, created_at FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE list_id = :id ORDER BY number DESC LIMIT 1");
  $stmt->execute([":id" => $listId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ? module_version_summary($row) : null;
}

/** A version's snapshot, with members since hidden by moderation dropped. The last ones read are kept (up to MODULE_SNAPSHOTS_KEPT). */
function module_snapshot(PDO $pdo, string $versionId): ?array {
  static $cache = [];
  static $bytes = 0;
  if (array_key_exists($versionId, $cache)) return $cache[$versionId];
  $stmt = $pdo->prepare("SELECT * FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $versionId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) return $cache[$versionId] = null;
  $snapshot = json_decode((string)$row["snapshot"], true);
  if (!is_array($snapshot)) return $cache[$versionId] = null;
  foreach (["npcs" => "npcs", "homebrew" => "homebrew"] as $field => $table) {
    $rows = is_array($snapshot[$field] ?? null) ? $snapshot[$field] : [];
    $hidden = [];
    if ($rows && column_exists($pdo, $table, "hidden_at")) {
      $marks = implode(", ", array_fill(0, count($rows), "?"));
      $check = $pdo->prepare("SELECT id FROM {$table} WHERE hidden_at IS NOT NULL AND id IN ({$marks})");
      $check->execute(array_column($rows, "id"));
      $hidden = array_flip($check->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }
    $snapshot[$field] = array_values(array_filter($rows, fn($r) => !isset($hidden[$r["id"]])));
  }
  $snapshot["version"] = module_version_summary($row);
  $bytes += strlen((string)$row["snapshot"]);
  if ($bytes > MODULE_SNAPSHOTS_KEPT) {
    $cache = [];
    $bytes = strlen((string)$row["snapshot"]);
  }
  return $cache[$versionId] = $snapshot;
}

/** Publish a version: the module and the members others can see, as they are now. */
function module_publish(PDO $pdo, array $list, array $user): void {
  rate_limit(30, 3600, "module-publish");
  $body = parse_body();
  $changelog = module_text($body["changelog"] ?? null, MODULE_TEXT_MAX);
  $count = $pdo->prepare("SELECT COUNT(*) AS c, MAX(number) AS n FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE list_id = :id");
  $count->execute([":id" => $list["id"]]);
  $stats = $count->fetch(PDO::FETCH_ASSOC);
  if ((int)$stats["c"] >= MODULE_VERSIONS_MAX) respond_error(409, "too_many_versions");
  $number = (int)$stats["n"] + 1;
  $label = module_text($body["label"] ?? null, 40) ?? (string)$number;

  $publishable = module_publishable($pdo, $list);
  ["npcs" => $npcRows, "homebrew" => $homebrewRows, "official" => $officialKeys, "module" => $module, "skipped" => $skipped] = $publishable;
  // A module of files alone (the PDF and its maps) is worth publishing too.
  // A place can be all writing: a description and lore; a module can use only what its places have.
  if (!$npcRows && !$homebrewRows && !$officialKeys && empty($module["files"]) && !isset($module["place"]) && empty($module["places"])) {
    respond_error(400, "module_empty", ["message" => "Nothing in it others can see yet: add files, or make its NPCs and homebrew public.", "skipped" => $skipped]);
  }
  if ($private = module_private_places($pdo, $module)) {
    respond_error(400, "private_places", ["message" => implode(", ", $private) . (count($private) === 1 ? " isn't" : " aren't") . " shared, so others would get this module with holes in it. Share " . (count($private) === 1 ? "it" : "them") . " first, or take " . (count($private) === 1 ? "it" : "them") . " out.", "names" => $private]);
  }
  // Others' places may have been set inside it since: published, that would go round in a circle.
  if (isset($module["place"]) && in_array($list["id"], array_column(place_ancestors($pdo, $module["place"], null), "id"), true)) {
    respond_error(400, "invalid_place", ["message" => ($module["place"]["parentName"] ?? "The place it's inside") . " is now inside this place, so this can't be inside it. Change where it is first."]);
  }
  $snapshot = json_encode([
    "list" => ["name" => $list["name"], "description" => $list["description"]],
    "module" => $module,
    "npcs" => $npcRows,
    "homebrew" => $homebrewRows,
    "official" => $officialKeys,
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if (strlen($snapshot) > MODULE_SNAPSHOT_MAX) respond_error(413, "module_too_large", ["message" => "This module is too large to publish (8 MB)."]);
  $id = uuid4();
  $now = gmdate("c");
  $pdo->prepare("INSERT INTO " . NPC_LIST_VERSIONS_TABLE . " (id, list_id, number, label, changelog, snapshot, places, created_at) VALUES (:id, :list, :number, :label, :changelog, :snapshot, :places, :now)")
    ->execute([":id" => $id, ":list" => $list["id"], ":number" => $number, ":label" => $label, ":changelog" => $changelog, ":snapshot" => $snapshot, ":places" => follow_note_places($pdo, $module), ":now" => $now]);
  follow_first_version($pdo, $list["id"], $id);
  npc_list_touch($pdo, $list["id"]);
  module_card_refresh($pdo, $list["id"]);
  respond(201, ["version" => ["id" => $id, "number" => $number, "label" => $label, "changelog" => $changelog, "createdAt" => $now], "skipped" => $skipped]);
}

/** The version a viewer sees of a list: null for the live list (its owner, or no versions yet). */
function module_version_for(PDO $pdo, array $list, ?array $user): ?string {
  static $cache = [];
  $key = $list["id"] . "|" . ($user["id"] ?? "");
  if (array_key_exists($key, $cache)) return $cache[$key];
  if ($user && $list["owner_user_id"] === $user["id"]) return $cache[$key] = null;
  // Turned back into a plain list: everyone sees the list as it is (its versions are kept, and
  // come back if it becomes a module again).
  if (empty($list["module"])) return $cache[$key] = null;
  $latest = module_latest_version($pdo, $list["id"]);
  if (!$latest) return $cache[$key] = null;
  if ($user) {
    $held = follow_held_version($pdo, (string)$user["id"], (string)$list["id"]);
    if ($held !== null && module_snapshot($pdo, $held) !== null) return $cache[$key] = $held;
  }
  return $cache[$key] = $latest["id"];
}

/** Snapshot rows the viewer sees for a list (null: read the live list). $type: "npcs" | "homebrew". */
function module_rows_for(PDO $pdo, array $list, ?array $user, string $type): ?array {
  if (!module_open($pdo, $list, $user)) return []; // (products.php)
  $versionId = module_version_for($pdo, $list, $user);
  if ($versionId === null) return null;
  return module_snapshot($pdo, $versionId)[$type] ?? [];
}

/** A row of the viewer's version of a list by id (for copying from a version), or null. */
function module_row_from(PDO $pdo, string $listId, ?array $user, string $type, string $id): ?array {
  $stmt = $pdo->prepare("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $listId]);
  $list = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$list || (($list["visibility"] ?? "private") !== "public" && (!$user || $list["owner_user_id"] !== $user["id"]))) return null;
  foreach (module_rows_for($pdo, $list, $user, $type) ?? [] as $row) {
    if ($row["id"] === $id) return $row;
  }
  return null;
}

/** A module as `$user` (null: a guest) has it (their version; their own, live), with its list's name; null if they can't open it. */
function module_for_user(PDO $pdo, string $listId, ?array $user): ?array {
  $stmt = $pdo->prepare("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $listId]);
  $list = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$list || empty($list["module"])) return null;
  if ($list["owner_user_id"] !== ($user["id"] ?? null) && ($list["visibility"] ?? "private") !== "public") return null; // hidden by a moderator: private too
  if (!module_open($pdo, $list, $user)) return null;
  $versionId = module_version_for($pdo, $list, $user);
  $module = $versionId === null ? module_decode($list["module"]) : (module_snapshot($pdo, $versionId)["module"] ?? null);
  if (!is_array($module)) return null;
  if ($list["owner_user_id"] !== ($user["id"] ?? null)) $module = place_without_hidden_parent($pdo, $module);
  return ["name" => (string)$list["name"], "module" => $module, "list" => $list];
}

/** Module fields for a list view: the module (the viewer's version of it) and versions. */
function module_list_fields(PDO $pdo, array $listRow, ?array $user): array {
  if (!module_open($pdo, $listRow, $user)) return module_preview($pdo, $listRow);
  $versionId = module_version_for($pdo, $listRow, $user);
  if ($versionId !== null) {
    $snapshot = module_snapshot($pdo, $versionId);
    $module = $snapshot["module"] ?? null;
    if ($module !== null) {
      $included = ["npc" => array_flip(array_column($snapshot["npcs"] ?? [], "id")), "homebrew" => array_flip(array_column($snapshot["homebrew"] ?? [], "id")), "official" => array_flip($snapshot["official"] ?? [])];
      $module = place_without_hidden_parent($pdo, module_prune($module, $included, module_place_parts($pdo, $module["places"] ?? [], $user)));
    }
    return ["module" => $module, "version" => $snapshot["version"] ?? null, "latestVersion" => module_latest_version($pdo, $listRow["id"]), "official" => array_values($snapshot["official"] ?? [])];
  }
  $module = module_decode($listRow["module"] ?? null);
  $members = module_member_ids($pdo, $listRow["id"]);
  // Its author keeps blocks from a place that's private or gone for now (so saving doesn't lose them).
  $own = $user && $listRow["owner_user_id"] === $user["id"];
  if ($module !== null) $module = module_prune($module, $members, $own ? null : module_place_parts($pdo, $module["places"] ?? [], $user));
  if ($module !== null && !$own) $module = place_without_hidden_parent($pdo, $module);
  return ["module" => $module, "version" => null, "latestVersion" => module_latest_version($pdo, $listRow["id"]), "official" => array_keys($members["official"])];
}

/** A member row's content for comparing versions: its data without timestamps (a re-save isn't a change). */
function module_row_content(array $row): string {
  $data = json_decode((string)($row["data"] ?? ""), true);
  if (!is_array($data)) return (string)($row["data"] ?? "");
  unset($data["createdAt"], $data["updatedAt"]);
  return json_encode($data);
}

/** Added, removed and changed members (and whether the sections changed) from one snapshot to another. */
function module_diff(array $from, array $to): array {
  $out = ["added" => [], "removed" => [], "changed" => []];
  foreach (["npcs" => "npc", "homebrew" => "homebrew"] as $field => $type) {
    $old = array_column($from[$field] ?? [], null, "id");
    $new = array_column($to[$field] ?? [], null, "id");
    $describe = function (array $row) use ($type) {
      $item = ["type" => $type, "id" => $row["id"], "name" => $row["name"] ?? (json_decode((string)$row["data"], true)["name"] ?? "")];
      if ($type === "homebrew") $item["kind"] = $row["kind"];
      if (($row["visibility"] ?? "") === "module") $item["gm"] = true;
      return $item;
    };
    foreach ($new as $id => $row) {
      if (!isset($old[$id])) $out["added"][] = $describe($row);
      elseif (module_row_content($old[$id]) !== module_row_content($row)) $out["changed"][] = $describe($row);
    }
    foreach ($old as $id => $row) {
      if (!isset($new[$id])) $out["removed"][] = $describe($row);
    }
  }
  // Official entries: added and taken out (the rules data has their contents).
  $oldKeys = $from["official"] ?? [];
  $newKeys = $to["official"] ?? [];
  foreach (array_diff($newKeys, $oldKeys) as $key) $out["added"][] = ["type" => "official", "id" => $key, "name" => $key];
  foreach (array_diff($oldKeys, $newKeys) as $key) $out["removed"][] = ["type" => "official", "id" => $key, "name" => $key];
  // The module itself (details, story, clocks, sections); its members are compared above.
  // Normalised first: a version saved before blocks isn't "changed" just by its shape.
  $out["sectionsChanged"] = json_encode(module_normalise($from["module"] ?? [])) !== json_encode(module_normalise($to["module"] ?? []));
  return $out;
}

/** What changed between two versions of a list: added, removed and changed members. */
function module_changes(PDO $pdo, array $list, string $fromId, string $toId): array {
  $from = module_snapshot($pdo, $fromId);
  $to = module_snapshot($pdo, $toId);
  $belongs = fn($id) => ($v = module_snapshot($pdo, $id)) !== null && in_array($id, array_column(module_versions($pdo, $list["id"]), "id"), true);
  if ($from === null || $to === null || !$belongs($fromId) || !$belongs($toId)) respond_error(404, "version_not_found");
  return module_diff($from, $to);
}

/** The members a version published now would carry (others can see them) and how many it would skip. */
function module_publishable(PDO $pdo, array $list): array {
  $npcs = $pdo->prepare("SELECT n.* FROM npcs n JOIN " . NPC_LIST_ITEMS_TABLE . " i ON i.npc_id = n.id JOIN " . NPC_LISTS_TABLE . " l ON l.id = i.list_id WHERE i.list_id = :id AND " . content_member_shared_sql("n", "l"));
  $npcs->execute([":id" => $list["id"]]);
  $homebrew = $pdo->prepare("SELECT h.* FROM homebrew h JOIN " . NPC_LIST_HOMEBREW_TABLE . " i ON i.homebrew_id = h.id JOIN " . NPC_LISTS_TABLE . " l ON l.id = i.list_id WHERE i.list_id = :id AND " . content_member_shared_sql("h", "l"));
  $homebrew->execute([":id" => $list["id"]]);
  $npcRows = $npcs->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $homebrewRows = $homebrew->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $members = module_member_ids($pdo, $list["id"]);
  // Official entries are everyone's: always published.
  $included = ["npc" => array_flip(array_column($npcRows, "id")), "homebrew" => array_flip(array_column($homebrewRows, "id")), "official" => $members["official"]];
  return [
    "npcs" => $npcRows,
    "homebrew" => $homebrewRows,
    "official" => array_keys($members["official"]),
    "module" => module_prune(module_decode($list["module"] ?? null) ?? ["sections" => []], $included),
    "skipped" => count($members["npc"]) + count($members["homebrew"]) - count($npcRows) - count($homebrewRows),
  ];
}

/** The owner's unpublished changes: the module as a version published now would have it, against the latest version. */
function module_unpublished_changes(PDO $pdo, array $list): array {
  $latest = module_latest_version($pdo, $list["id"]);
  $now = module_publishable($pdo, $list);
  $from = $latest ? module_snapshot($pdo, $latest["id"]) : ["npcs" => [], "homebrew" => [], "module" => ["sections" => []]];
  $diff = module_diff($from ?? [], $now);
  $diff["since"] = $latest;
  $diff["skipped"] = $now["skipped"];
  $diff["any"] = (bool)($diff["added"] || $diff["removed"] || $diff["changed"] || $diff["sectionsChanged"]);
  return $diff;
}

/** Relabel (PATCH) or withdraw (DELETE) one of a module's versions. */
function module_version_edit(PDO $pdo, array $list, string $versionId, string $method): void {
  $versions = module_versions($pdo, $list["id"]);
  if (!in_array($versionId, array_column($versions, "id"), true)) respond_error(404, "version_not_found");
  if ($method === "PATCH") {
    $body = parse_body();
    $fields = [];
    if (array_key_exists("label", $body)) {
      $label = module_text($body["label"], 40);
      if ($label === null || trim($label) === "") respond_error(400, "invalid_module", ["message" => "A version needs a label."]);
      $fields["label"] = trim($label);
    }
    if (array_key_exists("changelog", $body)) $fields["changelog"] = module_text($body["changelog"], MODULE_TEXT_MAX);
    if ($fields) {
      $sets = implode(", ", array_map(fn($k) => "{$k} = :{$k}", array_keys($fields)));
      $params = [":id" => $versionId];
      foreach ($fields as $k => $v) $params[":{$k}"] = $v;
      $pdo->prepare("UPDATE " . NPC_LIST_VERSIONS_TABLE . " SET {$sets} WHERE id = :id")->execute($params);
      npc_list_touch($pdo, $list["id"]);
    }
    respond(200, ["items" => module_versions($pdo, $list["id"])]);
  }
  if ($method === "DELETE") {
    // Followers need a version to stay on: the only one can't go (publish a newer one first).
    if (count($versions) === 1) respond_error(409, "last_version", ["message" => "It's the only version: publish a newer one first."]);
    $snap = $pdo->prepare("SELECT snapshot FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE id = :id");
    $snap->execute([":id" => $versionId]);
    $media = homebrew_media_files(["data" => (string)$snap->fetchColumn()]);
    $pdo->prepare("DELETE FROM " . NPC_LIST_VERSIONS_TABLE . " WHERE id = :id")->execute([":id" => $versionId]);
    follow_version_withdrawn($pdo, $list["id"], array_column($versions, null, "id")[$versionId], module_versions($pdo, $list["id"]));
    npc_list_touch($pdo, $list["id"]);
    module_card_refresh($pdo, $list["id"]);
    npc_cleanup_media($pdo, $media);
    module_files_sweep($pdo, $list["id"]);
    respond(200, ["items" => module_versions($pdo, $list["id"])]);
  }
  respond_error(405, "method_not_allowed");
}

// ---- routes -----------------------------------------------------------------------

/** /npc-lists/:id/module and /npc-lists/:id/versions (the owner; npc-lists.php checked). */
function handle_module_owner(PDO $pdo, array $list, array $user, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if ($tail[2] === "module" && count($tail) === 3) {
    if ($method !== "PUT") respond_error(405, "method_not_allowed");
    $body = parse_body();
    if (array_key_exists("module", $body) && $body["module"] === null || isset($body["place"])) {
      product_require_unheld($pdo, $list);
      if (product_of($pdo, (string)$list["id"]) !== null) respond_error(409, "module_locked", ["message" => "This module is locked. Open it to everyone first."]);
    }
    $previous = module_decode($list["module"] ?? null);
    $places = isset($body["place"]) ? [] : module_clean_places($pdo, $body["places"] ?? null, $previous, $user);
    $module = array_key_exists("module", $body) && $body["module"] === null ? null : module_clean($body, module_member_ids($pdo, $list["id"]), module_list_files($pdo, $list["id"]), $places, module_place_parts($pdo, $places, $user), $previous);
    if (isset($module["place"])) $module["place"] = place_check_parent($pdo, (string)$list["id"], $module["place"], $previous["place"] ?? null, $user);
    // "Made without AI" can't stand beside NPCs or homebrew made with AI either (content-ai.php).
    if (($module["aiUse"] ?? null) === "none" && ($names = list_ai_member_names($pdo, $list["id"]))) {
      respond_error(400, "ai_content", ["message" => "This module holds things made with AI (" . implode(", ", array_slice($names, 0, 5)) . (count($names) > 5 ? ", …" : "") . "), so it can't say it was made without AI.", "names" => $names]);
    }
    if (($module["aiUse"] ?? null) === "none" && ($names = places_with_ai($pdo, $module["places"] ?? [], $user))) {
      respond_error(400, "ai_content", ["message" => "It uses places with AI content (" . implode(", ", $names) . "), so it can't say it was made without AI.", "names" => $names]);
    }
    $pdo->prepare("UPDATE " . NPC_LISTS_TABLE . " SET module = :module, updated_at = :now WHERE id = :id")
      ->execute([":module" => $module === null ? null : json_encode($module, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ":now" => gmdate("c"), ":id" => $list["id"]]);
    module_card_refresh($pdo, $list["id"]);
    module_files_sweep($pdo, $list["id"]);
    if (!empty($previous["cover"]) && ($module["cover"] ?? null) !== $previous["cover"]) {
      $file = npc_media_file_from_url($previous["cover"]);
      if ($file !== null) npc_cleanup_media($pdo, [$file]);
    }
    npc_list_respond($pdo, 200, $user, $list["id"]);
  }
  if ($tail[2] === "changes" && count($tail) === 3) {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    respond(200, module_unpublished_changes($pdo, $list));
  }
  if ($tail[2] === "versions" && count($tail) === 3) {
    if ($method === "GET") respond(200, ["items" => module_versions($pdo, $list["id"])]);
    if ($method === "POST") module_publish($pdo, $list, $user);
    respond_error(405, "method_not_allowed");
  }
  if ($tail[2] === "versions" && count($tail) === 4) module_version_edit($pdo, $list, (string)$tail[3], $method);
  respond_error(404, "not_found");
}

/** /community/lists/:id/versions and /changes (anyone who can see the list). */
function handle_module_public(PDO $pdo, array $list, ?array $user, array $tail): void {
  if ($_SERVER["REQUEST_METHOD"] !== "GET") respond_error(405, "method_not_allowed");
  require_module_open($pdo, $list, $user);
  if ($tail[3] === "versions") respond(200, ["items" => module_versions($pdo, $list["id"]), "current" => module_version_for($pdo, $list, $user)]);
  if ($tail[3] === "changes") {
    $from = (string)($_GET["from"] ?? "");
    $to = (string)($_GET["to"] ?? (module_latest_version($pdo, $list["id"])["id"] ?? ""));
    $changes = module_changes($pdo, $list, $from, $to);
    // What's "modules only" is named to whoever asks for GM content; others hear how many.
    $left = 0;
    if (!content_gm_asked() && $list["owner_user_id"] !== ($user["id"] ?? null)) {
      foreach (["added", "removed", "changed"] as $what) {
        $kept = array_values(array_filter($changes[$what], fn($i) => empty($i["gm"])));
        $left += count($changes[$what]) - count($kept);
        $changes[$what] = $kept;
      }
    }
    respond(200, $changes + ($left ? ["gmHidden" => $left] : []));
  }
  respond_error(404, "not_found");
}
