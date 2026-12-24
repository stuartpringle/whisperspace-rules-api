<?php

declare(strict_types=1);

// Access rules shared by everything players and GMs make and share: NPCs (npcs.php) and homebrew
// gear (homebrew.php). Rows carry owner_user_id and visibility:
//   private  — the owner (and admins) only
//   module   — kept out of the community, but part of its owner's shared modules and places (npc-lists.php):
//              whoever reads one of those has it, once they ask for GM content (?gm=1, content_split_gm)
//   public   — anyone can read and copy it; credited to the owner's display name
//   official — admin-curated, part of the game; only admins edit it

const CONTENT_VISIBILITIES = ["private", "module", "public", "official"];

/** The visibility a create/update asks for (?visibility= or body.visibility), or $fallback. */
function content_requested_visibility(array &$body, ?string $fallback): ?string {
  $value = $_GET["visibility"] ?? ($body["visibility"] ?? $fallback);
  unset($body["visibility"]);
  if (!is_string($value)) return $fallback;
  $value = strtolower(trim($value));
  if (!in_array($value, CONTENT_VISIBILITIES, true)) {
    respond_error(400, "invalid_visibility", ["allowed" => CONTENT_VISIBILITIES]);
  }
  return $value;
}

/** Shared with others in some way (and so credited to its owner, reportable, hidden by a moderator). */
function content_is_shared(string $visibility): bool {
  return $visibility === "public" || $visibility === "module";
}

/** SQL: what others see of the members (alias $m: npcs or homebrew) of a list (alias $l). */
function content_member_shared_sql(string $m, string $l): string {
  return "({$m}.visibility IN ('public', 'official') OR ({$m}.visibility = 'module' AND {$m}.owner_user_id = {$l}.owner_user_id AND {$l}.module IS NOT NULL AND {$l}.module <> ''))";
}

/** Did the request ask for GM content (?gm=1)? */
function content_gm_asked(): bool {
  return ($_GET["gm"] ?? "") === "1";
}

/**
 * Rows of someone else's module or place without what's "modules only", unless GM content was asked for:
 * [rows, how many were left out]. Yours, and an admin's view, are whole.
 */
function content_split_gm(array $rows, ?array $user, bool $isAdmin): array {
  if ($isAdmin || content_gm_asked()) return [$rows, 0];
  $kept = array_values(array_filter($rows, fn($r) => ($r["visibility"] ?? "") !== "module" || content_owned_by($r, $user)));
  return [$kept, count($rows) - count($kept)];
}

/**
 * A "modules only" entry as the viewer has it through its owner's modules and places: the shared one named
 * ($listId), or one they have (follow, or used by one they run). As their version of it has the entry, so
 * never an unpublished draft; null when none of those has it. $type: npc | homebrew.
 */
function content_shared_module_row(PDO $pdo, string $type, array $row, ?array $user, ?string $listId): ?array {
  if (($row["visibility"] ?? "") !== "module") return null;
  [$items, $column, $rows] = $type === "npc" ? [NPC_LIST_ITEMS_TABLE, "npc_id", "npcs"] : [NPC_LIST_HOMEBREW_TABLE, "homebrew_id", "homebrew"];
  $stmt = $pdo->prepare("SELECT l.* FROM {$items} i JOIN " . NPC_LISTS_TABLE . " l ON l.id = i.list_id WHERE i.{$column} = :id AND l.owner_user_id = :owner AND l.visibility = 'public' AND l.module IS NOT NULL AND l.module <> ''");
  $stmt->execute([":id" => $row["id"], ":owner" => $row["owner_user_id"]]);
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $list) {
    if ($list["id"] !== $listId && !($user !== null && isset($user["id"]) && isset(module_lists_of($pdo, $user)[$list["id"]]))) continue;
    $version = module_rows_for($pdo, $list, $user, $rows);
    if ($version === null) return $row; // no versions: as it is now
    foreach ($version as $r) if ($r["id"] === $row["id"]) return $r;
  }
  return null;
}

/** Would this visibility share an entry with more people than it is now? (Then its owner has to be allowed to share.) */
function content_shares_more(string $from, string $to): bool {
  $reach = ["module" => 1, "public" => 2];
  return isset($reach[$to]) && $reach[$to] > ($reach[$from] ?? 0);
}

/** $noun names the kind in the error, e.g. "NPCs". */
function require_content_visibility_allowed(string $visibility, ?array $user, bool $hasValidApiKey, string $noun): void {
  if ($visibility === "official" && !content_is_admin($user, $hasValidApiKey)) {
    respond_error(403, "admin_required", ["message" => "Only admins can publish official {$noun}."]);
  }
}

/**
 * An entry a moderator hid (moderation.php) stays private until an admin restores it: its owner
 * can't share it again. $visibility is what the update asks for.
 */
function content_require_shareable(array $row, string $visibility, ?array $user, bool $hasValidApiKey): void {
  if (content_is_shared($visibility) && !empty($row["hidden_at"]) && !content_is_admin($user, $hasValidApiKey)) {
    respond_error(403, "hidden_by_moderator", ["message" => "A moderator hid this from the community, so it can't be shared again."]);
  }
}

function content_owned_by(array $row, ?array $user): bool {
  return $user !== null && isset($user["id"]) && ($row["owner_user_id"] ?? null) === $user["id"];
}

function content_is_admin(?array $user, bool $hasValidApiKey): bool {
  return $hasValidApiKey || (bool)($user["is_admin"] ?? false);
}

function content_can_view(array $row, ?array $user, bool $hasValidApiKey): bool {
  if (in_array($row["visibility"], ["public", "official"], true)) return true;
  return content_owned_by($row, $user) || content_is_admin($user, $hasValidApiKey);
}

function content_can_edit(array $row, ?array $user, bool $hasValidApiKey): bool {
  if (content_is_admin($user, $hasValidApiKey)) return true;
  return $row["visibility"] !== "official" && content_owned_by($row, $user);
}

/** Display names of the owners of public (community) rows among $rows: owner id => name. */
function content_authors(PDO $pdo, array $rows): array {
  $ids = [];
  foreach ($rows as $row) if (content_is_shared($row["visibility"] ?? "")) $ids[] = $row["owner_user_id"] ?? null;
  return user_display_names($pdo, $ids);
}

/**
 * How many people use each of $rows (NPCs or homebrew): others than its owner who copied it or
 * put it in one of their lists. id => count, for the community pages' "used by N".
 */
function content_uses(PDO $pdo, string $type, array $rows): array {
  $owners = [];
  foreach ($rows as $row) $owners[$row["id"]] = $row["owner_user_id"] ?? null;
  if (!$owners) return [];
  [$table, $sourceColumn, $listTable, $listColumn] = $type === "npc"
    ? ["npcs", "source_npc_id", NPC_LIST_ITEMS_TABLE, "npc_id"]
    : [HOMEBREW_TABLE, "source_id", NPC_LIST_HOMEBREW_TABLE, "homebrew_id"];
  $marks = [];
  $params = [];
  foreach (array_keys($owners) as $i => $id) {
    $marks[] = ":c{$i}";
    $params[":c{$i}"] = $id;
  }
  $in = implode(", ", $marks);
  $users = [];
  $copies = $pdo->prepare("SELECT {$sourceColumn} AS item, owner_user_id AS user FROM {$table} WHERE {$sourceColumn} IN ({$in})");
  $copies->execute($params);
  $listed = $pdo->prepare("SELECT li.{$listColumn} AS item, l.owner_user_id AS user FROM {$listTable} li JOIN " . NPC_LISTS_TABLE . " l ON l.id = li.list_id WHERE li.{$listColumn} IN ({$in})");
  $listed->execute($params);
  foreach ([...($copies->fetchAll(PDO::FETCH_ASSOC) ?: []), ...($listed->fetchAll(PDO::FETCH_ASSOC) ?: [])] as $use) {
    if ($use["user"] === null || $use["user"] === ($owners[$use["item"]] ?? null)) continue;
    $users[$use["item"]][$use["user"]] = true;
  }
  $out = [];
  foreach (array_keys($owners) as $id) $out[$id] = count($users[$id] ?? []);
  return $out;
}

/** What the viewer may do with a row, and who made it ($authors from content_authors). */
function content_meta(array $row, ?array $user, bool $hasValidApiKey, array $authors = []): array {
  return [
    "visibility" => $row["visibility"],
    // Community content is credited to its owner's display name (never an email).
    "author" => content_is_shared($row["visibility"] ?? "") ? ($authors[$row["owner_user_id"] ?? ""] ?? null) : null,
    "owned" => content_owned_by($row, $user),
    "editable" => content_can_edit($row, $user, $hasValidApiKey),
    // Hidden by a moderator (moderation.php); only its owner and admins can see it then.
    "hidden" => !empty($row["hidden_at"]),
  ];
}

function require_csrf_unless_api_key(bool $hasValidApiKey): void {
  if (!$hasValidApiKey) require_csrf();
}

/** The acting user: a signed-in session, or an admin acting through the API key. */
function content_require_actor(PDO $pdo, bool $hasValidApiKey): array {
  $user = current_user($pdo);
  if ($user) return $user;
  if ($hasValidApiKey) return ["id" => null, "is_admin" => true];
  respond_error(401, "unauthenticated");
}
