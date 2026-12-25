<?php

declare(strict_types=1);

// Codes that open a locked module (products.php). Included from index.php. Two kinds:
//   single: a batch, each code good once (backers, shops, prizes)
//   shared: one code for everyone (printed in a PDF); anyone who sees it gets the module, until it's replaced
// A code is found by its hash and kept sealed (secrets.php), so its owner can export it again. A single-use code is
// spent only by someone who didn't have the module, and one that was given out keeps working when the module is no
// longer listed.
//
// Owner (npc-lists.php checked that; products.php that they're an admin); answers are products.php's, with `codes`:
//   POST   /npc-lists/:id/codes  { kind: single | shared, count?, label? }  -> + made: { batchId, codes: [...] }
//   GET    /npc-lists/:id/codes/:batchId                                    -> { codes: [...] }, for an export
//   DELETE /npc-lists/:id/codes/:batchId                                    cancel those not used yet
// Anyone:
//   POST   /codes/check   { code }   what it opens; no account needed, nothing spent
//   POST   /codes/redeem  { code }   signed in
// A shop's key (integration token made with use: "codes"; it can do nothing else), for its owner's locked modules:
//   GET    /integrations/modules
//   POST   /integrations/modules/:id/codes  { reference, count? }   the same reference gets the same codes again
//   GET|DELETE /integrations/modules/:id/codes?reference=           those codes; cancel the unused ones

const PRODUCT_CODES_TABLE = "product_codes";
const PRODUCT_CODE_BATCHES_TABLE = "product_code_batches";
const PRODUCT_CODES_SCOPE = "codes:write";
const PRODUCT_CODES_BATCH_MAX = 2000;
const PRODUCT_CODES_ORDER_MAX = 100;
const PRODUCT_CODES_WAITING_MAX = 20000;
// No vowels (no words by accident) and nothing that looks like something else: 28 signs, 16 of them, 76 bits.
const PRODUCT_CODE_SIGNS = "BCDFGHJKLMNPQRSTVWXZ23456789";

function ensure_product_codes_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(40)" : "TEXT";
  $long = $mysql ? "VARCHAR(255)" : "TEXT";
  $pdo->exec("CREATE TABLE IF NOT EXISTS " . PRODUCT_CODE_BATCHES_TABLE . " (id {$key} PRIMARY KEY, list_id {$key} NOT NULL, kind {$short} NOT NULL, label {$long} NULL, token_id {$key} NULL, created_at {$short} NOT NULL)");
  create_index_if_missing($pdo, PRODUCT_CODE_BATCHES_TABLE, "idx_product_code_batches_list", "list_id");
  $hash = $mysql ? "VARCHAR(64)" : "TEXT";
  $pdo->exec("CREATE TABLE IF NOT EXISTS " . PRODUCT_CODES_TABLE . " (code_hash {$hash} PRIMARY KEY, batch_id {$key} NOT NULL, list_id {$key} NOT NULL, sealed {$long} NOT NULL, reference {$long} NULL, created_at {$short} NOT NULL, used_by {$key} NULL, used_at {$short} NULL, cancelled_at {$short} NULL)");
  create_index_if_missing($pdo, PRODUCT_CODES_TABLE, "idx_product_codes_batch", "batch_id");
  create_index_if_missing($pdo, PRODUCT_CODES_TABLE, "idx_product_codes_list", "list_id");
}

/** A code as typed or pasted (any case, dashes or not), as it's looked up. */
function product_code_normal($typed): string {
  return is_string($typed) ? strtoupper(preg_replace('/[^A-Za-z0-9]/', "", substr($typed, 0, 200))) : "";
}

function product_code_hash(string $code): string {
  return hash_token("module-code:" . product_code_normal($code));
}

/** Makes codes in a batch; the caller has a transaction open. Returns them as shown (XXXX-XXXX-XXXX-XXXX). */
function product_codes_insert(PDO $pdo, string $listId, string $batchId, int $count, ?string $reference = null): array {
  $insert = $pdo->prepare("INSERT INTO " . PRODUCT_CODES_TABLE . " (code_hash, batch_id, list_id, sealed, reference, created_at) VALUES (:h, :b, :l, :s, :r, :now)");
  $made = [];
  for ($n = 0; $n < $count; $n++) {
    $code = "";
    for ($i = 0; $i < 16; $i++) $code .= ($i && $i % 4 === 0 ? "-" : "") . PRODUCT_CODE_SIGNS[random_int(0, strlen(PRODUCT_CODE_SIGNS) - 1)];
    $insert->execute([":h" => product_code_hash($code), ":b" => $batchId, ":l" => $listId, ":s" => secret_seal($code), ":r" => $reference, ":now" => gmdate("c")]);
    $made[] = $code;
  }
  return $made;
}

/** Codes given out and not used yet, a shared one counting as one. */
function product_codes_waiting(PDO $pdo, string $listId): int {
  $stmt = $pdo->prepare("SELECT COUNT(*) FROM " . PRODUCT_CODES_TABLE . " WHERE list_id = :l AND used_at IS NULL AND cancelled_at IS NULL");
  $stmt->execute([":l" => $listId]);
  return (int)$stmt->fetchColumn();
}

function product_codes_require_room(PDO $pdo, string $listId, int $more): void {
  if (product_codes_waiting($pdo, $listId) + $more > PRODUCT_CODES_WAITING_MAX) respond_error(409, "too_many_codes", ["message" => "A module can have " . number_format(PRODUCT_CODES_WAITING_MAX) . " unused codes at most. Cancel a batch you don't need first.", "max" => PRODUCT_CODES_WAITING_MAX]);
}

/** A module's batches for its owner, newest first. `key`: made by a shop's key. `code`: a shared one, while it works. */
function product_code_batches(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT * FROM " . PRODUCT_CODE_BATCHES_TABLE . " WHERE list_id = :l ORDER BY created_at DESC, id");
  $stmt->execute([":l" => $listId]);
  $batches = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  if (!$batches) return [];
  $stmt = $pdo->prepare("SELECT batch_id, COUNT(*) AS total, COUNT(used_at) AS used, COUNT(cancelled_at) AS cancelled, MAX(CASE WHEN cancelled_at IS NULL THEN sealed END) AS sealed FROM " . PRODUCT_CODES_TABLE . " WHERE list_id = :l GROUP BY batch_id");
  $stmt->execute([":l" => $listId]);
  $counts = array_column($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], null, "batch_id");
  $stmt = $pdo->prepare("SELECT via, COUNT(*) AS n FROM " . ENTITLEMENTS_TABLE . " WHERE list_id = :l AND via IS NOT NULL GROUP BY via");
  $stmt->execute([":l" => $listId]);
  $people = array_column($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], "n", "via");
  return array_map(function (array $b) use ($counts, $people) {
    $c = $counts[$b["id"]] ?? ["total" => 0, "used" => 0, "cancelled" => 0, "sealed" => null];
    $shared = $b["kind"] === "shared";
    $used = $shared ? (int)($people[$b["id"]] ?? 0) : (int)$c["used"];
    return ["id" => $b["id"], "kind" => $b["kind"], "label" => $b["label"], "key" => $b["token_id"] !== null, "createdAt" => $b["created_at"], "total" => (int)$c["total"], "used" => $used, "cancelled" => (int)$c["cancelled"]]
      + ($shared && $c["sealed"] !== null ? ["code" => secret_open((string)$c["sealed"])] : []);
  }, $batches);
}

/** Codes as their owner or shop sees them. $where: on product_codes (c). */
function product_codes_list(PDO $pdo, string $where, array $params, bool $names): array {
  $stmt = $pdo->prepare("SELECT c.sealed, c.reference, c.used_at, c.cancelled_at, u.display_name FROM " . PRODUCT_CODES_TABLE . " c LEFT JOIN users u ON u.id = c.used_by WHERE {$where} ORDER BY c.created_at, c.code_hash");
  $stmt->execute($params);
  return array_map(fn($r) => ["code" => secret_open((string)$r["sealed"]), "reference" => $r["reference"], "status" => $r["used_at"] !== null ? "used" : ($r["cancelled_at"] !== null ? "cancelled" : "unused"), "usedAt" => $r["used_at"]] + ($names ? ["usedBy" => $r["display_name"]] : []), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

/** The single-use codes people used: "user batch" => { code, reference } (the latest, had they used two). */
function product_codes_used(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT used_by, batch_id, sealed, reference FROM " . PRODUCT_CODES_TABLE . " WHERE list_id = :l AND used_by IS NOT NULL ORDER BY used_at");
  $stmt->execute([":l" => $listId]);
  $out = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out["{$r["used_by"]} {$r["batch_id"]}"] = ["code" => secret_open((string)$r["sealed"]), "reference" => $r["reference"]];
  return $out;
}

/** $where: on product_codes. Used ones stay used. Returns how many were cancelled. */
function product_codes_cancel(PDO $pdo, string $where, array $params): int {
  $stmt = $pdo->prepare("UPDATE " . PRODUCT_CODES_TABLE . " SET cancelled_at = :now WHERE {$where} AND used_at IS NULL AND cancelled_at IS NULL");
  $stmt->execute([":now" => gmdate("c")] + $params);
  return $stmt->rowCount();
}

/** A deleted account's codes stay used, by nobody. */
function product_codes_forget_user(PDO $pdo, string $userId): void {
  $pdo->prepare("UPDATE " . PRODUCT_CODES_TABLE . " SET used_by = NULL WHERE used_by = :u")->execute([":u" => $userId]);
}

// ---- its owner ----------------------------------------------------------------------------------

function handle_product_codes_owner(PDO $pdo, array $list, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $listId = (string)$list["id"];
  if ($method === "POST" && count($tail) === 3) {
    rate_limit(60, 3600, "product-codes");
    product_require_shared($list);
    $body = parse_body();
    $kind = $body["kind"] ?? null;
    $count = $kind === "shared" ? 1 : ($body["count"] ?? null);
    if (!in_array($kind, ["single", "shared"], true) || !is_int($count) || $count < 1 || $count > PRODUCT_CODES_BATCH_MAX) respond_error(400, "invalid_codes", ["message" => "Make 1 to " . number_format(PRODUCT_CODES_BATCH_MAX) . " codes at a time.", "max" => PRODUCT_CODES_BATCH_MAX]);
    $label = is_string($body["label"] ?? null) ? mb_substr(trim($body["label"]), 0, 80) : "";
    product_codes_require_room($pdo, $listId, $count);
    $batch = uuid4();
    $pdo->beginTransaction();
    // One shared code at a time: a new one replaces the last.
    if ($kind === "shared") product_codes_cancel($pdo, "list_id = :l AND batch_id IN (SELECT id FROM " . PRODUCT_CODE_BATCHES_TABLE . " WHERE list_id = :l2 AND kind = 'shared')", [":l" => $listId, ":l2" => $listId]);
    $pdo->prepare("INSERT INTO " . PRODUCT_CODE_BATCHES_TABLE . " (id, list_id, kind, label, created_at) VALUES (:id, :l, :k, :label, :now)")
      ->execute([":id" => $batch, ":l" => $listId, ":k" => $kind, ":label" => $label === "" ? null : $label, ":now" => gmdate("c")]);
    $codes = product_codes_insert($pdo, $listId, $batch, $count);
    $pdo->commit();
    product_respond($pdo, $list, ["made" => ["batchId" => $batch, "codes" => $codes]]);
  }
  if (count($tail) !== 4) respond_error(405, "method_not_allowed");
  $params = [":b" => (string)$tail[3], ":l" => $listId];
  $stmt = $pdo->prepare("SELECT 1 FROM " . PRODUCT_CODE_BATCHES_TABLE . " WHERE id = :b AND list_id = :l");
  $stmt->execute($params);
  if ($stmt->fetchColumn() === false) respond_error(404, "batch_not_found");
  if ($method === "GET") respond(200, ["codes" => product_codes_list($pdo, "c.batch_id = :b AND c.list_id = :l", $params, true)]);
  if ($method !== "DELETE") respond_error(405, "method_not_allowed");
  product_codes_cancel($pdo, "batch_id = :b AND list_id = :l", $params);
  product_respond($pdo, $list);
}

// ---- whoever has a code ---------------------------------------------------------------------------

/** The code's row with its batch's kind, and its module; refuses one that opens nothing (any more). */
function product_code_find(PDO $pdo, $typed, ?array $user): array {
  $code = product_code_normal($typed);
  $stmt = $pdo->prepare("SELECT c.*, b.kind FROM " . PRODUCT_CODES_TABLE . " c JOIN " . PRODUCT_CODE_BATCHES_TABLE . " b ON b.id = c.batch_id WHERE c.code_hash = :h");
  $stmt->execute([":h" => product_code_hash($code)]);
  $row = $code === "" ? false : $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) respond_error(404, "invalid_code", ["message" => "That code doesn't match anything. Check it for a typo: it's four groups of four."]);
  // Your own spent code still says what it opened.
  $yours = $user !== null && $row["used_by"] === $user["id"] && isset(entitlements_of($pdo, (string)$user["id"])[$row["list_id"]]);
  if ($row["used_at"] !== null && !$yours) respond_error(409, "code_used", ["message" => "That code has been used already. Each one works once: ask whoever gave it to you for another."]);
  if ($row["cancelled_at"] !== null) respond_error(410, "code_cancelled", ["message" => "That code has been cancelled. Ask whoever gave it to you for a new one."]);
  $stmt = $pdo->prepare("SELECT l.*, u.display_name AS author FROM " . NPC_LISTS_TABLE . " l JOIN users u ON u.id = l.owner_user_id WHERE l.id = :id");
  $stmt->execute([":id" => $row["list_id"]]);
  $list = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$list || ($list["visibility"] ?? "private") !== "public") respond_error(409, "module_unavailable", ["message" => "The module this code opens isn't available right now. The code isn't used up: try again later."]);
  return [$row, $list];
}

function handle_codes(PDO $pdo, array $tail): void {
  if (count($tail) !== 2 || !in_array($tail[1], ["check", "redeem"], true)) respond_error(404, "not_found");
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");
  $redeem = $tail[1] === "redeem";
  $user = $redeem ? require_auth($pdo) : current_user($pdo);
  if ($redeem) require_csrf();
  rate_limit(120, 3600, "module-code");
  $code = parse_body()["code"] ?? null;
  [$row, $list] = product_code_find($pdo, $code, $user);
  $card = json_decode((string)($list["module_card"] ?? ""), true);
  $about = ["id" => $list["id"], "name" => $list["name"], "author" => $list["author"], "blurb" => is_array($card) ? ($card["blurb"] ?? null) : null, "cover" => is_array($card) ? ($card["cover"] ?? null) : null];
  $have = $user === null ? false : (($list["owner_user_id"] === $user["id"]) ? "own" : (isset(entitlements_of($pdo, (string)$user["id"])[$list["id"]]) ? "have" : false));
  if (!$redeem) respond(200, ["module" => $about, "yours" => $have ?: "new"]);

  $unused = $row["kind"] === "single" && $row["used_at"] === null ? " The code isn't used up: someone else can use it." : "";
  $alreadyHave = fn() => respond_error(409, "already_have", ["message" => "You already have {$list["name"]}.{$unused}"]);
  if ($have === "own") respond_error(409, "own_list", ["message" => "{$list["name"]} is your own module.{$unused}"]);
  if ($have === "have") $alreadyHave();
  // One shared code can't undo a refund; a code of their own can.
  if ($row["kind"] === "shared" && entitlement_was_taken_back($pdo, (string)$user["id"], (string)$list["id"])) respond_error(403, "taken_back", ["message" => "{$list["name"]} was taken back from your account, so this code doesn't open it for you. If that's a mistake, ask its author."]);
  $pdo->beginTransaction();
  if ($row["kind"] === "shared") {
    // Still good now, and held so: one cancelled a moment ago lets nobody in, and cancelling waits for whoever is halfway.
    $still = $pdo->prepare("SELECT 1 FROM " . PRODUCT_CODES_TABLE . " WHERE code_hash = :h AND cancelled_at IS NULL" . (is_mysql_driver(db_driver()) ? " LOCK IN SHARE MODE" : ""));
    $still->execute([":h" => $row["code_hash"]]);
    if ($still->fetchColumn() === false) {
      $pdo->rollBack();
      product_code_find($pdo, $code, null); // says why
      respond_error(410, "code_cancelled");
    }
  } else {
    // Whoever gets here first has it.
    $spend = $pdo->prepare("UPDATE " . PRODUCT_CODES_TABLE . " SET used_by = :u, used_at = :now WHERE code_hash = :h AND used_at IS NULL AND cancelled_at IS NULL");
    $spend->execute([":u" => $user["id"], ":now" => gmdate("c"), ":h" => $row["code_hash"]]);
    if ($spend->rowCount() !== 1) {
      $pdo->rollBack();
      product_code_find($pdo, $code, null); // says why
      respond_error(409, "code_used");
    }
  }
  // Getting it another way at the same moment (just before this, or as it's written) spends nothing.
  try {
    if (!entitle($pdo, $list, $user, "code", (string)$row["batch_id"])) {
      $pdo->rollBack();
      $alreadyHave();
    }
  } catch (PDOException $e) {
    $pdo->rollBack();
    if (!isset(entitlements_of($pdo, (string)$user["id"], true)[$list["id"]])) throw $e;
    $alreadyHave();
  }
  $pdo->commit();
  respond(200, ["module" => $about, "yours" => "have"]);
}

// ---- a shop's key -----------------------------------------------------------------------------------

/** The batch a key's codes for a module go in: one per key, however many orders. */
function product_key_batch_id(string $listId, array $actor): string {
  return substr(hash("sha256", "{$listId}:{$actor["token_id"]}"), 0, 36);
}

function product_key_batch_create(PDO $pdo, string $id, string $listId, array $actor): void {
  $find = $pdo->prepare("SELECT 1 FROM " . PRODUCT_CODE_BATCHES_TABLE . " WHERE id = :id");
  $exists = fn() => $find->execute([":id" => $id]) && $find->fetchColumn() !== false;
  if ($exists()) return;
  try {
    $pdo->prepare("INSERT INTO " . PRODUCT_CODE_BATCHES_TABLE . " (id, list_id, kind, label, token_id, created_at) VALUES (:id, :l, 'single', :label, :t, :now)")
      ->execute([":id" => $id, ":l" => $listId, ":label" => $actor["token_name"], ":t" => $actor["token_id"], ":now" => gmdate("c")]);
  } catch (PDOException $e) {
    if (!$exists()) throw $e; // else another order got there first
  }
}

function handle_integration_codes(PDO $pdo, array $actor, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  integration_require_scope($actor, PRODUCT_CODES_SCOPE);
  if (!$actor["is_admin"]) respond_error(403, "admin_required", ["message" => "Only Whisperspace can sell modules for now."]);
  if (count($tail) === 2) {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    $stmt = $pdo->prepare("SELECT l.id, l.name FROM " . PRODUCTS_TABLE . " p JOIN " . NPC_LISTS_TABLE . " l ON l.id = p.list_id WHERE l.owner_user_id = :u ORDER BY l.name");
    $stmt->execute([":u" => $actor["id"]]);
    respond(200, ["items" => array_map(fn($l) => $l + ["url" => integration_builder_url("/modules/" . rawurlencode($l["id"]))], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [])]);
  }
  if (count($tail) !== 4 || $tail[3] !== "codes") respond_error(404, "not_found");
  $list = npc_list_fetch_owned($pdo, (string)$tail[2], $actor["id"]);
  if (product_of($pdo, (string)$list["id"]) === null) respond_error(409, "not_locked", ["message" => "Everyone can open this module: it needs no codes."]);
  $body = $method === "POST" ? parse_body() : $_GET;
  $reference = $body["reference"] ?? null;
  if (!is_string($reference) || ($reference = trim($reference)) === "" || mb_strlen($reference) > 100 || preg_match('/[\x00-\x1f\x7f]/', $reference)) respond_error(400, "reference_required", ["message" => "reference: your order's number or id, up to 100 characters. Asking again with the same one gets the same codes."]);
  $count = $method === "POST" ? ($body["count"] ?? 1) : 1;
  if (!is_int($count) || $count < 1 || $count > PRODUCT_CODES_ORDER_MAX) respond_error(400, "invalid_codes", ["message" => "count: 1 to " . PRODUCT_CODES_ORDER_MAX . ".", "max" => PRODUCT_CODES_ORDER_MAX]);
  $batch = product_key_batch_id((string)$list["id"], $actor);
  $params = [":b" => $batch, ":r" => $reference];
  $codes = fn() => array_map(fn($c) => $c + ["url" => integration_builder_url("/redeem#" . $c["code"])], product_codes_list($pdo, "c.batch_id = :b AND c.reference = :r", $params, false));
  if ($method === "GET") respond(200, ["codes" => $codes()]);
  if ($method === "DELETE") {
    $cancelled = product_codes_cancel($pdo, "batch_id = :b AND reference = :r", $params);
    respond(200, ["cancelled" => $cancelled, "codes" => $codes()]);
  }
  if ($method !== "POST") respond_error(405, "method_not_allowed");
  product_require_shared($list);
  product_key_batch_create($pdo, $batch, (string)$list["id"], $actor);
  $pdo->beginTransaction();
  // One order at a time per key (this holds the batch), so the same order asked for twice at once is still made once.
  $pdo->prepare("UPDATE " . PRODUCT_CODE_BATCHES_TABLE . " SET label = :label WHERE id = :id")->execute([":label" => $actor["token_name"], ":id" => $batch]);
  $now = $codes();
  if (!$now) {
    product_codes_require_room($pdo, (string)$list["id"], $count);
    product_codes_insert($pdo, (string)$list["id"], $batch, $count, $reference);
  } elseif (count($now) !== $count) {
    respond_error(409, "reference_used", ["message" => "That reference already has " . count($now) . " codes. Use another for a new order."]);
  }
  $pdo->commit();
  respond($now ? 200 : 201, ["codes" => $codes()]);
}
