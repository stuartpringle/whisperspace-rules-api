<?php

declare(strict_types=1);

// Modules only some people may open (paid ones: .codex/plans/selling-modules.md). Included from index.php.
//
// A module with a row in `products` is locked: its author, admins and whoever holds an entitlement open it; everyone
// else gets module_preview() (cover, blurb, section titles, how much is in it, the sample sections' writing).
// module_open() is the one question every way in asks; a campaign asks it for its GM. People buy it
// (purchases.php), use a code (product-codes.php) or are let in by hand (gift). Only admins lock modules until there are terms for other sellers.
//
//   GET    /npc-lists/:id/product                    its owner: { product, holders, codes, public, sales }
//   PUT    /npc-lists/:id/product  { offered?, sample?, price? }   lock it, or change it (sample: section ids anyone may read;
//                                                    price: { usd, cad } in cents, null: not for sale)
//   DELETE /npc-lists/:id/product                    open it to everyone again
//   POST   /npc-lists/:id/holders  { displayName | email }   let someone in (and follow it for them)
//   DELETE /npc-lists/:id/holders/:userId          take it back
//
// What someone has stays theirs: a locked module people hold can't be deleted, made private or turned back into a plain list;
// `offered` false takes it out of browsing. Locking one people already follow or run lets them keep it.

const PRODUCTS_TABLE = "products";
const ENTITLEMENTS_TABLE = "entitlements";
const LICENSED_COPIES_TABLE = "licensed_copies";

function ensure_products_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(40)" : "TEXT";
  $pdo->exec("CREATE TABLE IF NOT EXISTS " . PRODUCTS_TABLE . " (list_id {$key} PRIMARY KEY, offered INTEGER NOT NULL DEFAULT 1, sample TEXT NULL, created_at {$short} NOT NULL, updated_at {$short} NOT NULL)");
  foreach (["price_usd", "price_cad"] as $column) {
    if (!column_exists($pdo, PRODUCTS_TABLE, $column)) $pdo->exec("ALTER TABLE " . PRODUCTS_TABLE . " ADD COLUMN {$column} INTEGER NULL");
  }
  $pdo->exec("CREATE TABLE IF NOT EXISTS " . ENTITLEMENTS_TABLE . " (user_id {$key} NOT NULL, list_id {$key} NOT NULL, how {$short} NOT NULL, since {$short} NOT NULL, PRIMARY KEY (user_id, list_id))");
  create_index_if_missing($pdo, ENTITLEMENTS_TABLE, "idx_entitlements_list", "list_id");
  // via: the batch of codes or the purchase it came from. revoked_at: taken back (kept, so a code everyone shares doesn't undo it).
  foreach (["via" => $key, "revoked_at" => $short] as $column => $type) {
    if (!column_exists($pdo, ENTITLEMENTS_TABLE, $column)) $pdo->exec("ALTER TABLE " . ENTITLEMENTS_TABLE . " ADD COLUMN {$column} {$type} NULL");
  }
  // Copies people made of what's in a locked module: theirs to change and use, not to share.
  $pdo->exec("CREATE TABLE IF NOT EXISTS " . LICENSED_COPIES_TABLE . " (type {$short} NOT NULL, item_id {$key} NOT NULL, list_id {$key} NOT NULL, PRIMARY KEY (type, item_id))");
}

/** The locked modules (list id => product). There are few, so they're read once a request; $fresh: again, after a change. */
function products_all(PDO $pdo, bool $fresh = false): array {
  static $cache = null;
  if ($cache === null || $fresh) $cache = array_column($pdo->query("SELECT * FROM " . PRODUCTS_TABLE)->fetchAll(PDO::FETCH_ASSOC) ?: [], null, "list_id");
  return $cache;
}

function product_of(PDO $pdo, string $listId): ?array {
  return products_all($pdo)[$listId] ?? null;
}

/** What someone was given or bought: list id => { how, since }. */
function entitlements_of(PDO $pdo, string $userId, bool $fresh = false): array {
  static $cache = [];
  if ($fresh || !isset($cache[$userId])) {
    $stmt = $pdo->prepare("SELECT list_id, how, since FROM " . ENTITLEMENTS_TABLE . " WHERE user_id = :u AND revoked_at IS NULL");
    $stmt->execute([":u" => $userId]);
    $cache[$userId] = array_column($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], null, "list_id");
  }
  return $cache[$userId];
}

/** Take it back; $via: only if it came from that purchase. */
function entitlement_take_back(PDO $pdo, string $userId, string $listId, ?string $via = null): void {
  $them = [":u" => $userId, ":l" => $listId];
  $take = $pdo->prepare("UPDATE " . ENTITLEMENTS_TABLE . " SET revoked_at = :now WHERE user_id = :u AND list_id = :l AND revoked_at IS NULL" . ($via === null ? "" : " AND via = :via"));
  $take->execute($them + [":now" => gmdate("c")] + ($via === null ? [] : [":via" => $via]));
  if ($via === null || $take->rowCount()) $pdo->prepare("DELETE FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE user_id = :u AND list_id = :l")->execute($them);
}

function entitlement_was_taken_back(PDO $pdo, string $userId, string $listId): bool {
  $stmt = $pdo->prepare("SELECT 1 FROM " . ENTITLEMENTS_TABLE . " WHERE user_id = :u AND list_id = :l AND revoked_at IS NOT NULL");
  $stmt->execute([":u" => $userId, ":l" => $listId]);
  return $stmt->fetchColumn() !== false;
}

/** May this person open what's inside the list? (Whether they may see that it exists is asked elsewhere.) */
function module_open(PDO $pdo, array $list, ?array $user): bool {
  if (product_of($pdo, (string)$list["id"]) === null) return true;
  if ($user === null || !isset($user["id"])) return false;
  return ($list["owner_user_id"] ?? null) === $user["id"] || !empty($user["is_admin"]) || isset(entitlements_of($pdo, (string)$user["id"])[$list["id"]]);
}

function require_module_open(PDO $pdo, array $list, ?array $user): void {
  if (!module_open($pdo, $list, $user)) respond_error(403, "module_locked", ["message" => "You don't have this module yet."]);
}

/** A version as those without the module hear of it: not what changed (it can give the story away). */
function module_version_outside(?array $version): ?array {
  return $version === null ? null : ["changelog" => null] + $version;
}

/** What anyone may see of a locked module (as last published), and how much there is in it. */
function module_preview(PDO $pdo, array $list): array {
  $latest = module_latest_version($pdo, (string)$list["id"]);
  $snapshot = $latest === null ? module_publishable($pdo, $list) : (module_snapshot($pdo, $latest["id"]) ?? []);
  $module = $snapshot["module"] ?? [];
  $sample = array_flip(product_sample(product_of($pdo, (string)$list["id"])));
  $out = array_intersect_key($module, array_flip(MODULE_CARD_FIELDS)) + ["tools" => []];
  $out["sections"] = array_map(fn($s) => [
    "id" => $s["id"],
    "title" => $s["title"],
    // Its writing only: the pictures, NPCs and entries it shows come with the module.
    "blocks" => isset($sample[$s["id"]]) ? array_values(array_filter(module_section_blocks($s), fn($b) => in_array($b["type"] ?? null, ["text", "readAloud"], true))) : [],
  ], $module["sections"] ?? []);
  $kinds = array_count_values(array_map(fn($f) => (string)($f["kind"] ?? ""), $module["files"] ?? []));
  $counts = [
    "npcs" => count($snapshot["npcs"] ?? []),
    "homebrew" => count($snapshot["homebrew"] ?? []),
    "official" => count($snapshot["official"] ?? []),
    "maps" => $kinds["map"] ?? 0,
    "pdfs" => $kinds["pdf"] ?? 0,
    "pictures" => $kinds["image"] ?? 0,
  ];
  return ["module" => $out, "version" => null, "latestVersion" => module_version_outside($latest), "official" => [], "locked" => ["counts" => $counts, "sample" => array_values(array_intersect(array_column($out["sections"], "id"), array_keys($sample)))]];
}

function product_sample(?array $product): array {
  $ids = json_decode((string)($product["sample"] ?? ""), true);
  return is_array($ids) ? $ids : [];
}

/** What a list says of being a locked module: nothing for the rest. */
function product_list_fields(PDO $pdo, array $list, ?array $user): array {
  $product = product_of($pdo, (string)$list["id"]);
  if ($product === null) return [];
  $have = $user !== null && isset($user["id"]) ? (entitlements_of($pdo, (string)$user["id"])[$list["id"]] ?? null) : null;
  $price = (int)$product["offered"] === 1 && payments_open_to($user) ? product_price($product) : null;
  return ["product" => ["offered" => (int)$product["offered"] === 1] + ($price ? ["price" => $price] : []) + ($have ? ["have" => ["how" => $have["how"], "since" => $have["since"]]] : [])];
}

/** SQL: a list (alias $l) that's not withdrawn from offer. */
function product_offered_sql(string $l): string {
  return "NOT EXISTS (SELECT 1 FROM " . PRODUCTS_TABLE . " pr WHERE pr.list_id = {$l}.id AND pr.offered = 0)";
}

/** Let someone in (false: they already had it), and put it with what they follow, so it's in their Modules and at their table. */
function entitle(PDO $pdo, array $list, array $user, string $how, ?string $via = null): bool {
  $new = !isset(entitlements_of($pdo, (string)$user["id"], true)[$list["id"]]);
  if ($new) {
    // Only when there's one to clear: on MySQL, deleting nothing locks the gap, and two people using codes at once would deadlock.
    if (entitlement_was_taken_back($pdo, (string)$user["id"], (string)$list["id"])) {
      $pdo->prepare("DELETE FROM " . ENTITLEMENTS_TABLE . " WHERE user_id = :u AND list_id = :l")->execute([":u" => $user["id"], ":l" => $list["id"]]);
    }
    $pdo->prepare("INSERT INTO " . ENTITLEMENTS_TABLE . " (user_id, list_id, how, since, via) VALUES (:u, :l, :how, :now, :via)")
      ->execute([":u" => $user["id"], ":l" => $list["id"], ":how" => $how, ":now" => gmdate("c"), ":via" => $via]);
    entitlements_of($pdo, (string)$user["id"], true);
  }
  if (!isset(follow_rows($pdo, (string)$user["id"])[$list["id"]])) follow_save($pdo, $list, $user, [], false);
  return $new;
}

/** Everyone who has it now keeps it when it's locked: who follows it, and the GMs of campaigns running it. */
function entitle_those_who_have_it(PDO $pdo, array $list): void {
  $stmt = $pdo->prepare("SELECT user_id FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE list_id = :l");
  $stmt->execute([":l" => $list["id"]]);
  $users = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
  $running = $pdo->prepare("SELECT * FROM " . CAMPAIGNS_TABLE . " WHERE state LIKE :id");
  $running->execute([":id" => '%"' . $list["id"] . '"%']);
  foreach ($running->fetchAll(PDO::FETCH_ASSOC) ?: [] as $campaign) {
    if (in_array($list["id"], array_column(campaign_state($campaign)["modules"] ?? [], "listId"), true)) $users = array_merge($users, campaign_gm_ids($pdo, $campaign));
  }
  foreach (array_unique($users) as $id) {
    if ($id !== $list["owner_user_id"]) entitle($pdo, $list, ["id" => (string)$id], "had");
  }
}

function product_holders(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT e.user_id, e.how, e.since, e.via, u.display_name FROM " . ENTITLEMENTS_TABLE . " e JOIN users u ON u.id = e.user_id WHERE e.list_id = :l AND e.revoked_at IS NULL ORDER BY e.since DESC, e.user_id");
  $stmt->execute([":l" => $listId]);
  // Someone new may have no display name: the code they used tells them apart (and which order a refund is for).
  $codes = product_codes_used($pdo, $listId);
  return array_map(fn($r) => ["userId" => $r["user_id"], "name" => $r["display_name"], "how" => $r["how"], "since" => $r["since"]] + ($r["via"] === null ? [] : ($codes["{$r["user_id"]} {$r["via"]}"] ?? [])), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

/** Before its owner deletes a module, makes it private or a plain list: not while people have it, or a code for it. */
function product_require_unheld(PDO $pdo, array $list): void {
  if (product_of($pdo, (string)$list["id"]) === null) return;
  if (purchases_under_way($pdo, (string)$list["id"])) respond_error(409, "module_held", ["message" => "Someone may be paying for this module right now. Stop listing it, then try again in an hour."]);
  if (!($n = count(product_holders($pdo, (string)$list["id"])))) {
    if (!($codes = product_codes_waiting($pdo, (string)$list["id"]))) return;
    respond_error(409, "module_held", ["message" => ($codes === 1 ? "A code for this module still works" : number_format($codes) . " codes for this module haven't been used yet") . ". Cancel " . ($codes === 1 ? "it" : "them") . " first if nobody is waiting to use " . ($codes === 1 ? "it" : "one") . "."]);
  }
  respond_error(409, "module_held", ["message" => ($n === 1 ? "Someone has" : "{$n} people have") . " this module, and what they have stays theirs. Stop listing it instead: it leaves the community pages, and they keep it."]);
}

/** After a list is deleted. */
function product_forget(PDO $pdo, string $listId): void {
  foreach ([PRODUCTS_TABLE, ENTITLEMENTS_TABLE, PRODUCT_CODES_TABLE, PRODUCT_CODE_BATCHES_TABLE] as $table) $pdo->prepare("DELETE FROM {$table} WHERE list_id = :l")->execute([":l" => $listId]);
  products_all($pdo, true);
}

// ---- copies of what's in a locked module --------------------------------------------------------

/** The locked module an entry comes from (one of someone else's), or null. $type: npc | homebrew. */
function licensed_from(PDO $pdo, string $type, array $row, ?string $viaList): ?string {
  $stmt = $pdo->prepare("SELECT list_id FROM " . LICENSED_COPIES_TABLE . " WHERE type = :t AND item_id = :id");
  $stmt->execute([":t" => $type, ":id" => $row["id"]]);
  if (($from = $stmt->fetchColumn()) !== false) return (string)$from;
  if (($row["visibility"] ?? "") !== "module" || !products_all($pdo)) return null;
  if ($viaList !== null && product_of($pdo, $viaList) !== null) return $viaList;
  [$items, $column] = $type === "npc" ? [NPC_LIST_ITEMS_TABLE, "npc_id"] : [NPC_LIST_HOMEBREW_TABLE, "homebrew_id"];
  $in = $pdo->prepare("SELECT i.list_id FROM {$items} i JOIN " . PRODUCTS_TABLE . " p ON p.list_id = i.list_id JOIN " . NPC_LISTS_TABLE . " l ON l.id = i.list_id WHERE i.{$column} = :id AND l.owner_user_id = :owner LIMIT 1");
  $in->execute([":id" => $row["id"], ":owner" => $row["owner_user_id"] ?? ""]);
  return ($from = $in->fetchColumn()) === false ? null : (string)$from;
}

function licensed_copy_mark(PDO $pdo, string $type, array $source, string $copyId, ?string $ownerId): void {
  if (($source["owner_user_id"] ?? null) === $ownerId && ($source["visibility"] ?? "") === "module") return; // the author's own copy
  $from = licensed_from($pdo, $type, $source, isset($_GET["list"]) ? (string)$_GET["list"] : null);
  if ($from !== null) $pdo->prepare("INSERT INTO " . LICENSED_COPIES_TABLE . " (type, item_id, list_id) VALUES (:t, :id, :l)")->execute([":t" => $type, ":id" => $copyId, ":l" => $from]);
}

/** Before an entry is shared: not a copy out of a module that's still locked. */
function licensed_require_shareable(PDO $pdo, string $type, array $row, string $visibility): void {
  if (!content_is_shared($visibility) && $visibility !== "official") return;
  $stmt = $pdo->prepare("SELECT l.name FROM " . LICENSED_COPIES_TABLE . " c JOIN " . PRODUCTS_TABLE . " p ON p.list_id = c.list_id JOIN " . NPC_LISTS_TABLE . " l ON l.id = c.list_id WHERE c.type = :t AND c.item_id = :id");
  $stmt->execute([":t" => $type, ":id" => $row["id"]]);
  if (($name = $stmt->fetchColumn()) !== false) respond_error(403, "licensed_copy", ["message" => "This is a copy from {$name}, which people get by having the module, so it can't be shared. It's yours to change and use at your table."]);
}

// ---- routes (npc-lists.php checked that it's the owner's) ------------------------------------------

/** Nobody else can open a private module, so there's nobody to let in yet. */
function product_require_shared(array $list): void {
  if (($list["visibility"] ?? "private") !== "public") respond_error(409, "not_shared", ["message" => "Share the module first: nobody else can open a private one. (Stop listing it to keep it off the community pages.)"]);
}

function product_respond(PDO $pdo, array $list, array $more = []): void {
  $product = products_all($pdo, true)[$list["id"]] ?? null;
  // Entries that are public of themselves stay public whatever the module is.
  $open = [];
  foreach ([["npcs", NPC_LIST_ITEMS_TABLE, "npc_id"], ["homebrew", NPC_LIST_HOMEBREW_TABLE, "homebrew_id"]] as [$table, $items, $column]) {
    $stmt = $pdo->prepare("SELECT m.id, m.name FROM {$items} i JOIN {$table} m ON m.id = i.{$column} WHERE i.list_id = :l AND m.visibility = 'public' ORDER BY m.name");
    $stmt->execute([":l" => $list["id"]]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $open[] = ["type" => $table === "npcs" ? "npc" : "homebrew"] + $r;
  }
  respond(200, ["product" => $product === null ? null : ["offered" => (int)$product["offered"] === 1, "sample" => product_sample($product), "price" => product_price($product)], "sales" => purchases_sales($pdo, (string)$list["id"]), "holders" => product_holders($pdo, (string)$list["id"]), "codes" => product_code_batches($pdo, (string)$list["id"]), "public" => $open] + $more);
}

function handle_product_owner(PDO $pdo, array $list, array $user, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if (empty($user["is_admin"])) respond_error(403, "admin_required", ["message" => "Only Whisperspace can lock modules for now."]);
  $product = product_of($pdo, (string)$list["id"]);
  if ($tail[2] === "product" && count($tail) === 3) {
    if ($method === "GET") product_respond($pdo, $list);
    if ($method === "DELETE") {
      // Those who had it keep their entitlement, for if it's locked again.
      $pdo->prepare("DELETE FROM " . PRODUCTS_TABLE . " WHERE list_id = :l")->execute([":l" => $list["id"]]);
      product_respond($pdo, $list);
    }
    if ($method !== "PUT") respond_error(405, "method_not_allowed");
    $module = module_decode($list["module"] ?? null);
    if ($module === null || isset($module["place"])) respond_error(400, "not_a_module", ["message" => "Only modules can be locked."]);
    $body = parse_body();
    $sample = array_key_exists("sample", $body) ? $body["sample"] : product_sample($product);
    if (!is_array($sample) || !array_is_list($sample) || array_filter($sample, fn($id) => !is_string($id))) respond_error(400, "invalid_sample", ["message" => "The sample is a list of section ids."]);
    $sample = array_values(array_intersect(array_column($module["sections"] ?? [], "id"), $sample));
    $offered = is_bool($body["offered"] ?? null) ? $body["offered"] : (int)($product["offered"] ?? 1) === 1;
    $price = array_key_exists("price", $body) ? purchase_clean_price($body["price"]) : product_price($product);
    $now = gmdate("c");
    $pdo->beginTransaction();
    if ($product === null) {
      $pdo->prepare("INSERT INTO " . PRODUCTS_TABLE . " (list_id, offered, sample, created_at, updated_at) VALUES (:l, :o, :s, :now, :now2)")
        ->execute([":l" => $list["id"], ":o" => $offered ? 1 : 0, ":s" => json_encode($sample), ":now" => $now, ":now2" => $now]);
      entitle_those_who_have_it($pdo, $list);
    } else {
      $pdo->prepare("UPDATE " . PRODUCTS_TABLE . " SET offered = :o, sample = :s, updated_at = :now WHERE list_id = :l")
        ->execute([":l" => $list["id"], ":o" => $offered ? 1 : 0, ":s" => json_encode($sample), ":now" => $now]);
    }
    $pdo->prepare("UPDATE " . PRODUCTS_TABLE . " SET price_usd = :usd, price_cad = :cad WHERE list_id = :l")->execute([":usd" => $price["usd"] ?? null, ":cad" => $price["cad"] ?? null, ":l" => $list["id"]]);
    $pdo->commit();
    product_respond($pdo, $list);
  }
  if ($product === null) respond_error(409, "not_locked", ["message" => "Everyone can open this module. Lock it first."]);
  if ($tail[2] === "codes") handle_product_codes_owner($pdo, $list, $tail);
  if ($tail[2] === "holders") {
    if ($method === "POST" && count($tail) === 3) {
      rate_limit(300, 3600, "entitle");
      product_require_shared($list);
      $body = parse_body();
      [$column, $value] = is_string($body["email"] ?? null) ? ["LOWER(email)", mb_strtolower(trim($body["email"]))] : ["display_name_key", display_name_key((string)($body["displayName"] ?? ""))];
      if ($value === "") respond_error(400, "missing_fields");
      $stmt = $pdo->prepare("SELECT id, email_verified_at FROM users WHERE {$column} = :v");
      $stmt->execute([":v" => $value]);
      $found = $stmt->fetch(PDO::FETCH_ASSOC);
      // Anyone can sign up with an address: it says who they are only once they've confirmed it.
      if ($found && $column !== "display_name_key" && empty($found["email_verified_at"])) respond_error(409, "email_unconfirmed", ["message" => "That account hasn't confirmed its email address yet, so it may not be theirs. Ask them to confirm it (builder, Settings), or use their display name."]);
      if (($id = $found ? $found["id"] : false) === false) respond_error(404, "user_not_found", ["message" => "No account has that " . ($column === "display_name_key" ? "display name" : "email address") . "."]);
      if ($id === $list["owner_user_id"]) respond_error(400, "own_list", ["message" => "That's your own module."]);
      entitle($pdo, $list, ["id" => (string)$id], "gift");
      product_respond($pdo, $list);
    }
    if ($method === "DELETE" && count($tail) === 4) {
      entitlement_take_back($pdo, (string)$tail[3], (string)$list["id"]);
      product_respond($pdo, $list);
    }
    respond_error(405, "method_not_allowed");
  }
  respond_error(404, "not_found");
}
