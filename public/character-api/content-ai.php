<?php
declare(strict_types=1);

// AI use on NPCs and homebrew (the AI use policy; sdk contentAi.ts).
//   - The author's word: aiUse "some" (and aiNote, what AI was used for, up to CONTENT_AI_NOTE_MAX):
//     in an NPC's record, or beside a homebrew entry in its data. The author can change it.
//   - What the API knows (table ai_made, never removed by the author): "npc" rows are NPCs our AI
//     tool drafted (npc-generate-jobs.php; a copy of one is too), "media" rows are pictures our AI
//     drew (npc-image-jobs.php). NPCs show both as meta.aiMade { statBlock?, pictures? }.
// Official content is made without AI: nothing with either is made official. A module that says
// "Made without AI" can't be saved holding any, nor have any added to it.

const AI_MADE_TABLE = "ai_made";
const CONTENT_AI_NOTE_MAX = 200;

function ensure_ai_made_table(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $isNew = !table_exists($pdo, AI_MADE_TABLE);
  $key = $mysql ? "VARCHAR(64)" : "TEXT";
  $kind = $mysql ? "VARCHAR(8)" : "TEXT";
  $time = $mysql ? "VARCHAR(40)" : "TEXT";
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS ai_made (
  kind {$kind} NOT NULL,
  item_id {$key} NOT NULL,
  created_at {$time} NOT NULL,
  PRIMARY KEY (kind, item_id)
)
SQL
  );
  if ($isNew) ai_made_backfill($pdo);
}

/**
 * Once, when the table is made: what the AI jobs made before it existed. NPCs from finished
 * generate jobs (their results list them), and each NPC picture whose file was written while one
 * of its finished image jobs ran (the job didn't keep the file's name).
 */
function ai_made_backfill(PDO $pdo): void {
  try {
    foreach ($pdo->query("SELECT result FROM " . NPC_GENERATE_JOBS_TABLE . " WHERE status = 'done' AND result IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) ?: [] as $raw) {
      $result = json_decode((string)$raw, true);
      foreach (is_array($result["npcs"] ?? null) ? $result["npcs"] : [] as $npc) {
        if (is_string($npc["id"] ?? null) && npc_fetch_row($pdo, $npc["id"])) ai_made_mark($pdo, "npc", $npc["id"]);
      }
    }
    $jobs = $pdo->query("SELECT npc_id, kind, claimed_at, finished_at FROM " . NPC_IMAGE_JOBS_TABLE . " WHERE status = 'done'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($jobs as $job) {
      $row = npc_fetch_row($pdo, (string)$job["npc_id"]);
      if (!$row) continue;
      $file = npc_media_file_from_url(npc_decode($row)["images"][$job["kind"]] ?? null);
      $path = $file === null ? null : npc_media_dir() . "/" . $file;
      if ($path === null || !is_file($path)) continue;
      $written = filemtime($path);
      $from = strtotime((string)($job["claimed_at"] ?? "")) ?: null;
      $to = strtotime((string)($job["finished_at"] ?? "")) ?: null;
      if ($written !== false && $from !== null && $to !== null && $written >= $from - 2 && $written <= $to + 2) ai_made_mark($pdo, "media", $file);
    }
  } catch (Throwable $e) {
    error_log("ai_made backfill: " . $e->getMessage());
  }
}

function ai_made_mark(PDO $pdo, string $kind, string $id): void {
  $exists = $pdo->prepare("SELECT 1 FROM " . AI_MADE_TABLE . " WHERE kind = :kind AND item_id = :id");
  $exists->execute([":kind" => $kind, ":id" => $id]);
  if ($exists->fetchColumn()) return;
  $pdo->prepare("INSERT INTO " . AI_MADE_TABLE . " (kind, item_id, created_at) VALUES (:kind, :id, :now)")
    ->execute([":kind" => $kind, ":id" => $id, ":now" => gmdate("c")]);
}

/** Of these ids, the ones marked $kind (as keys). */
function ai_made_ids(PDO $pdo, string $kind, array $ids): array {
  $ids = array_values(array_unique(array_filter($ids, "is_string")));
  if (!$ids) return [];
  $out = [];
  foreach (array_chunk($ids, 500) as $chunk) {
    $marks = implode(",", array_fill(0, count($chunk), "?"));
    $stmt = $pdo->prepare("SELECT item_id FROM " . AI_MADE_TABLE . " WHERE kind = ? AND item_id IN ({$marks})");
    $stmt->execute(array_merge([$kind], $chunk));
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $out[$id] = true;
  }
  return $out;
}

/** NPC id => aiMade ({ statBlock?, pictures? }) for those with either. */
function npc_ai_made_map(PDO $pdo, array $rows): array {
  $files = [];
  $records = [];
  foreach ($rows as $row) {
    $records[$row["id"]] = npc_decode($row);
    foreach (npc_image_files($records[$row["id"]]) as $file) $files[] = $file;
  }
  $drafted = ai_made_ids($pdo, "npc", array_keys($records));
  $drawn = ai_made_ids($pdo, "media", $files);
  $out = [];
  foreach ($records as $id => $record) {
    $made = [];
    if (isset($drafted[$id])) $made["statBlock"] = true;
    foreach (npc_image_files($record) as $file) if (isset($drawn[$file])) $made["pictures"] = true;
    if ($made) $out[$id] = $made;
  }
  return $out;
}

/** The meta field for one NPC: ["aiMade" => ...] or nothing. */
function npc_ai_meta(array $aiMade, string $id): array {
  return isset($aiMade[$id]) ? ["aiMade" => $aiMade[$id]] : [];
}

/** aiUse and aiNote from a request body ($into gets them; problems go to $errors). */
function content_ai_clean(array $body, array &$into, array &$errors): void {
  $use = $body["aiUse"] ?? null;
  if ($use === null || $use === "") return;
  if ($use !== "some") {
    $errors[] = 'aiUse must be "some" (or left out)';
    return;
  }
  $into["aiUse"] = "some";
  $note = $body["aiNote"] ?? null;
  if ($note === null) return;
  if (!is_string($note) || mb_strlen($note) > CONTENT_AI_NOTE_MAX) $errors[] = "aiNote must be text of at most " . CONTENT_AI_NOTE_MAX . " characters";
  elseif (trim($note) !== "") $into["aiNote"] = trim($note);
}

/** Why this NPC counts as made with AI, or [] when nothing says so. */
function npc_ai_reasons(PDO $pdo, array $row): array {
  $made = npc_ai_made_map($pdo, [$row])[$row["id"]] ?? [];
  $record = npc_decode($row);
  return array_values(array_filter([
    isset($made["statBlock"]) ? "its stat block was drafted by AI" : null,
    isset($made["pictures"]) ? "its pictures were drawn by AI" : null,
    ($record["aiUse"] ?? null) === "some" ? "its author says AI was used" : null,
  ]));
}

function homebrew_has_ai(array $row): bool {
  $data = json_decode($row["data"] ?? "", true);
  return is_array($data) && ($data["aiUse"] ?? null) === "some";
}

/** Refuses (409 ai_content) to make an NPC or homebrew entry with AI official. */
function content_require_ai_free_for_official(PDO $pdo, string $type, array $row): void {
  $reasons = $type === "npc" ? npc_ai_reasons($pdo, $row) : (homebrew_has_ai($row) ? ["its author says AI was used"] : []);
  if ($reasons) respond_error(409, "ai_content", ["message" => "Official content is made without AI, and " . implode(", and ", $reasons) . "."]);
}

/** Names of the NPCs and homebrew in a list that were made with AI. */
function list_ai_member_names(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT n.* FROM npcs n JOIN " . NPC_LIST_ITEMS_TABLE . " i ON i.npc_id = n.id WHERE i.list_id = :id");
  $stmt->execute([":id" => $listId]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $made = npc_ai_made_map($pdo, $rows);
  $names = [];
  foreach ($rows as $row) {
    if (isset($made[$row["id"]]) || (npc_decode($row)["aiUse"] ?? null) === "some") $names[] = (string)$row["name"];
  }
  $stmt = $pdo->prepare("SELECT h.* FROM " . HOMEBREW_TABLE . " h JOIN " . NPC_LIST_HOMEBREW_TABLE . " i ON i.homebrew_id = h.id WHERE i.list_id = :id");
  $stmt->execute([":id" => $listId]);
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    if (homebrew_has_ai($row)) $names[] = (string)$row["name"];
  }
  return $names;
}

/** Refuses (409 ai_content) to put something made with AI in a module that says it was made without AI. */
function list_require_ai_free_addition(PDO $pdo, array $list, string $type, array $row): void {
  $module = module_decode($list["module"] ?? null);
  if (($module["aiUse"] ?? null) !== "none") return;
  $ai = $type === "npc" ? (bool)npc_ai_reasons($pdo, $row) : homebrew_has_ai($row);
  if ($ai) respond_error(409, "ai_content", ["message" => "\"" . $row["name"] . "\" was made with AI, and this module says it was made without AI. Change that under its details first.", "names" => [(string)$row["name"]]]);
}
