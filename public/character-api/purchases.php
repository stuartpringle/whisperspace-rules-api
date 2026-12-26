<?php

declare(strict_types=1);

// Buying: a locked module (products.php) or the supporter unlock (supporters.php), once, through Stripe. Included from index.php.
//
// The payment form is Stripe's, inside our page (embedded Checkout), with Managed Payments: Stripe is the seller, works out
// and pays the sales tax, and handles disputes. Card details never reach us.
//
// What a purchase is worth is always asked of Stripe (purchase_sync), when the buyer comes back and when Stripe tells us
// something happened: its messages arrive late, twice and out of order, so none is believed for more than "look again".
// Paid opens the thing; refunded in full, or a dispute lost, takes back what that purchase gave and nothing else.
//
//   GET  /purchases           { mode, adminsOnly, publishableKey, currency, supporter: { price, have }, items }  (mode null: nothing to buy)
//   POST /purchases           { item: "module", listId, currency } | { item: "supporter", currency }  -> { purchase, clientSecret }
//   GET  /purchases/:id       your own, asked again of Stripe while it's open
//   POST /purchases/:id/refund { note? }   all of it back, from the buyer's own Settings: within REFUND_DAYS, once per thing
//   POST /stripe/webhook      Stripe only (signed)
//
// With only a test key set, no money moves and test cards are public knowledge, so only admins can buy (their own modules too).
// With live keys, still only admins until WS_STRIPE_OPEN=1.

const PURCHASES_TABLE = "purchases";
const PURCHASE_CURRENCIES = ["usd", "cad"];
const PURCHASE_PRICE_MIN = 100;
const PURCHASE_PRICE_MAX = 50000;
/** In cents (.codex/plans/money.md). */
const SUPPORTER_PRICE = ["usd" => 1500, "cad" => 2000];
const STRIPE_VERSION = "2026-12-16.endive";
/** "General: electronically supplied services": PDF, maps and what's in the builder and the tabletops are sold as one. */
const STRIPE_TAX_CODE = "txcd_10000000";
const STRIPE_SIGNATURE_SECONDS = 300;
/** Refunds without asking us (whisperspace.com/refunds). After that, or a second time for the same thing: SUPPORT_ADDRESS. */
const REFUND_DAYS = 14;
const SUPPORT_ADDRESS = "support@whisperspace.com";

function ensure_purchases_schema(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(40)" : "TEXT";
  $long = $mysql ? "VARCHAR(255)" : "TEXT";
  // status: open (not paid yet), paid, refunded (or a dispute lost), expired (never paid). amount: in cents, what they pay, any sales tax included.
  $pdo->exec("CREATE TABLE IF NOT EXISTS " . PURCHASES_TABLE . " (id {$key} PRIMARY KEY, user_id {$key} NULL, item {$short} NOT NULL, list_id {$key} NULL, title {$long} NOT NULL, currency {$short} NOT NULL, amount INTEGER NOT NULL, mode {$short} NOT NULL, status {$short} NOT NULL, session_id {$long} NULL, payment_intent {$long} NULL, created_at {$short} NOT NULL, paid_at {$short} NULL, ended_at {$short} NULL)");
  create_index_if_missing($pdo, PURCHASES_TABLE, "idx_purchases_user", "user_id");
  create_index_if_missing($pdo, PURCHASES_TABLE, "idx_purchases_list", "list_id");
  create_index_if_missing($pdo, PURCHASES_TABLE, "idx_purchases_intent", "payment_intent");
}

// ---- Stripe -------------------------------------------------------------------------------------

/** live | test | null (no key: nothing can be bought). */
function payments_mode(): ?string {
  foreach (["live" => "WS_STRIPE_SECRET_KEY", "test" => "WS_STRIPE_TEST_SECRET_KEY"] as $mode => $env) {
    // rk_: a key that may only do what buying needs, as Stripe advises.
    if (preg_match("/^[sr]k_{$mode}_/", (string)getenv($env)) && payments_env($mode, "PUBLISHABLE_KEY") !== "") return $mode;
  }
  return null;
}

function payments_env(string $mode, string $name): string {
  return (string)getenv("WS_STRIPE_" . ($mode === "test" ? "TEST_" : "") . $name);
}

/** Real payments, and opened to everyone (WS_STRIPE_OPEN=1). Until then only admins can buy, so live keys can be tried first. */
function payments_open_to_all(): bool {
  return payments_mode() === "live" && getenv("WS_STRIPE_OPEN") === "1";
}

/** May this person buy things now? A guest may once it's open to everyone (they're asked to log in). */
function payments_open_to(?array $user): bool {
  return payments_open_to_all() || (payments_mode() !== null && !empty($user["is_admin"]));
}

/** [HTTP status, decoded answer]; status 0 when Stripe couldn't be reached. */
function stripe_request(string $mode, string $method, string $path, array $fields = [], ?string $idempotencyKey = null): array {
  $url = rtrim(getenv("WS_STRIPE_API_BASE") ?: "https://api.stripe.com", "/") . "/v1/{$path}";
  if ($method === "GET" && $fields) $url .= "?" . http_build_query($fields);
  $headers = ["Authorization: Bearer " . payments_env($mode, "SECRET_KEY"), "Stripe-Version: " . STRIPE_VERSION];
  if ($idempotencyKey !== null) $headers[] = "Idempotency-Key: {$idempotencyKey}";
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => $headers,
  ] + ($method === "POST" ? [CURLOPT_POSTFIELDS => http_build_query($fields)] : []));
  $body = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $data = is_string($body) ? json_decode($body, true) : null;
  if ($status !== 200) error_log("stripe {$method} " . preg_replace('#/cs_[^/]+#', "/cs_…", $path) . ": {$status} " . ($data["error"]["code"] ?? $data["error"]["type"] ?? "") . " " . ($data["error"]["param"] ?? ""));
  return [is_array($data) ? $status : 0, is_array($data) ? $data : []];
}

/** Which mode's secret signed this body, or null. */
function stripe_signature_mode(string $body, string $header): ?string {
  $time = null;
  $signatures = [];
  foreach (explode(",", $header) as $part) {
    [$name, $value] = array_pad(explode("=", trim($part), 2), 2, "");
    if ($name === "t" && ctype_digit($value)) $time = $value;
    if ($name === "v1") $signatures[] = $value;
  }
  if ($time === null || abs(time() - (int)$time) > STRIPE_SIGNATURE_SECONDS) return null;
  foreach (["live", "test"] as $mode) {
    $secret = payments_env($mode, "WEBHOOK_SECRET");
    if ($secret === "") continue;
    $expected = hash_hmac("sha256", "{$time}.{$body}", $secret);
    foreach ($signatures as $signature) if (hash_equals($expected, $signature)) return $mode;
  }
  return null;
}

// ---- what a purchase gives ------------------------------------------------------------------------

function purchase_fetch(PDO $pdo, string $column, string $value): ?array {
  $stmt = $pdo->prepare("SELECT * FROM " . PURCHASES_TABLE . " WHERE {$column} = :v");
  $stmt->execute([":v" => $value]);
  return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** refundUntil: when they can no longer refund it themselves; null when they can't. */
function purchase_public(array $p, ?string $refundUntil = null): array {
  return ["refundUntil" => $refundUntil, "id" => $p["id"], "item" => $p["item"], "listId" => $p["list_id"], "title" => $p["title"], "currency" => $p["currency"], "amount" => (int)$p["amount"], "test" => $p["mode"] === "test", "status" => $p["status"], "createdAt" => $p["created_at"], "paidAt" => $p["paid_at"]];
}

function purchase_grant(PDO $pdo, array $p): void {
  $user = ["id" => (string)$p["user_id"]];
  if ($p["item"] === "supporter") {
    supporter_add($pdo, $user["id"], (string)$p["id"]);
    return;
  }
  $stmt = $pdo->prepare("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE id = :id");
  $stmt->execute([":id" => $p["list_id"]]);
  $list = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$list) {
    error_log("purchase {$p["id"]}: paid for a module that's gone; refund it");
    return;
  }
  if ($list["owner_user_id"] === $user["id"]) return; // an admin trying their own out
  try {
    entitle($pdo, $list, $user, "bought", (string)$p["id"]);
  } catch (PDOException $e) {
    // They got it another way at the same moment; they still have it.
    if (!isset(entitlements_of($pdo, $user["id"], true)[$list["id"]])) throw $e;
  }
}

/** Ask Stripe how it stands and act on it. Null when Stripe can't say now. */
function purchase_sync(PDO $pdo, array $p): ?array {
  if ($p["session_id"] === null) return $p;
  [$status, $session] = stripe_request($p["mode"], "GET", "checkout/sessions/" . rawurlencode($p["session_id"]), ["expand" => ["payment_intent.latest_charge"]]);
  if ($status !== 200) return null;
  $intent = is_array($session["payment_intent"] ?? null) ? $session["payment_intent"] : null;
  $charge = is_array($intent["latest_charge"] ?? null) ? $intent["latest_charge"] : [];
  $now = "open";
  if (($session["status"] ?? "") === "expired") $now = "expired";
  // Sent by a slow way of paying that then failed.
  if (($session["status"] ?? "") === "complete" && in_array($intent["status"] ?? "", ["requires_payment_method", "canceled"], true)) $now = "expired";
  if (($session["status"] ?? "") === "complete" && in_array($session["payment_status"] ?? "", ["paid", "no_payment_required"], true)) {
    $now = "paid";
    if (!empty($charge["refunded"])) $now = "refunded";
    elseif (!empty($charge["disputed"])) {
      [$status, $disputes] = stripe_request($p["mode"], "GET", "disputes", ["payment_intent" => $intent["id"]]);
      if ($status !== 200) return null;
      if (in_array("lost", array_column($disputes["data"] ?? [], "status"), true)) $now = "refunded";
    }
  }
  if ($now === "open") return $p;
  // Only forwards: an answer from before a refund that arrives after it changes nothing.
  $from = ["paid" => "('open', 'expired')", "refunded" => "('open', 'expired', 'paid')", "expired" => "('open')"][$now];
  $pdo->beginTransaction();
  $move = $pdo->prepare("UPDATE " . PURCHASES_TABLE . " SET status = :s, payment_intent = COALESCE(:pi, payment_intent), " . ($now === "paid" ? "paid_at" : "ended_at") . " = :now WHERE id = :id AND status IN {$from}");
  $move->execute([":s" => $now, ":pi" => $intent["id"] ?? null, ":now" => gmdate("c"), ":id" => $p["id"]]);
  if ($move->rowCount() === 1 && $p["user_id"] !== null) {
    if ($now === "paid") purchase_grant($pdo, $p);
    if ($now === "refunded") {
      if ($p["item"] === "supporter") supporter_remove($pdo, (string)$p["user_id"], (string)$p["id"]);
      else entitlement_take_back($pdo, (string)$p["user_id"], (string)$p["list_id"], (string)$p["id"]);
    }
  }
  $pdo->commit();
  return purchase_fetch($pdo, "id", (string)$p["id"]);
}

/**
 * When the buyer can no longer have their money back by pressing a button, or null when they can't now. Once for each thing: bought
 * again after a refund (or a dispute lost), it's for a person to look at, or someone could buy, download and refund it for ever.
 */
function purchase_refund_until(PDO $pdo, array $p): ?string {
  $paid = $p["status"] === "paid" && $p["payment_intent"] !== null ? strtotime((string)$p["paid_at"]) : false;
  if ($paid === false || $p["user_id"] === null) return null;
  // The page says the day; the whole of that day counts, wherever they are.
  if (time() > $paid + (REFUND_DAYS + 1) * 86400) return null;
  $before = $pdo->prepare("SELECT 1 FROM " . PURCHASES_TABLE . " WHERE user_id = :u AND item = :i AND COALESCE(list_id, '') = :l AND mode = :m AND status = 'refunded'");
  $before->execute([":u" => $p["user_id"], ":i" => $p["item"], ":l" => $p["list_id"] ?? "", ":m" => $p["mode"]]);
  return $before->fetchColumn() === false ? gmdate("c", $paid + REFUND_DAYS * 86400) : null;
}

/** The buyer wants their money back: all of it, through Stripe, and what the purchase gave is taken back. */
function purchase_refund(PDO $pdo, array $user, string $id): void {
  $uid = (string)$user["id"];
  purchase_hold($uid);
  $p = purchase_fetch($pdo, "id", $id);
  if ($p === null || $p["user_id"] !== $uid) respond_error(404, "not_found");
  $note = parse_body()["note"] ?? "";
  if (!is_string($note) || mb_strlen($note = trim($note)) > 2000) respond_error(400, "invalid_note", ["message" => "Keep it under 2000 characters."]);
  // Refunded already, by us or by Stripe, or pressed twice: that's what they wanted.
  $p = purchase_sync($pdo, $p);
  $unsure = ["message" => "The payment service isn't answering. Look here again in a few minutes: if it doesn't say refunded, try again or write to " . SUPPORT_ADDRESS . "."];
  if ($p === null) respond_error(502, "payments_unavailable", $unsure);
  if ($p["status"] === "refunded") respond(200, ["purchase" => purchase_public($p)]);
  if (purchase_refund_until($pdo, $p) === null) respond_error(409, "refund_by_email", ["message" => "This one can't be refunded from here: write to " . SUPPORT_ADDRESS . "."]);

  [$status] = stripe_request($p["mode"], "POST", "refunds", ["payment_intent" => $p["payment_intent"], "reason" => "requested_by_customer", "metadata" => ["purchase" => $p["id"]]]);
  // Whatever it answered (or didn't), what counts is how the payment stands now.
  $after = purchase_sync($pdo, $p);
  if ($after === null || ($status === 0 && $after["status"] !== "refunded")) respond_error(502, "payments_unavailable", $unsure);
  if ($after["status"] !== "refunded") respond_error(502, "refund_failed", ["message" => "The refund didn't go through. Write to " . SUPPORT_ADDRESS . " and we'll do it by hand."]);
  if ($note !== "") purchase_tell_us("Refunded: {$p["title"]}", "Someone had their money back for {$p["title"]} (" . purchase_amount_text($p) . "). What they said:\n\n{$note}\n\nNothing to do: it's refunded. Purchase {$p["id"]}.");
  respond(200, ["purchase" => purchase_public($after)]);
}

function purchase_amount_text(array $p): string {
  return "$" . number_format((int)$p["amount"] / 100, 2) . " " . strtoupper((string)$p["currency"]) . ($p["mode"] === "test" ? ", a test" : "");
}

/** An email to whoever looks after the site. */
function purchase_tell_us(string $subject, string $text): void {
  $to = trim((string)(getenv("MODERATION_ALERT_EMAIL") ?: ""));
  if ($to !== "") account_notice($to, $subject, $text);
}

/** Someone may be paying for this module: a form is open (an hour at most), or a slow payment is on its way (days). Asked of Stripe. */
function purchases_under_way(PDO $pdo, string $listId): bool {
  $stmt = $pdo->prepare("SELECT * FROM " . PURCHASES_TABLE . " WHERE list_id = :l AND status = 'open' ORDER BY created_at DESC");
  $stmt->execute([":l" => $listId]);
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
    // No form was ever made for it, or one is being made this minute.
    if ($p["session_id"] === null && strtotime((string)$p["created_at"]) < time() - 120) continue;
    if ((purchase_sync($pdo, $p) ?? $p)["status"] === "open") return true;
  }
  return false;
}

/** What a module has sold, for its owner: per currency, as paid (tax included, fees not taken off), without refunds. Tests apart. */
function purchases_sales(PDO $pdo, string $listId): array {
  $stmt = $pdo->prepare("SELECT currency, mode, COUNT(*) AS n, SUM(amount) AS total FROM " . PURCHASES_TABLE . " WHERE list_id = :l AND status = 'paid' GROUP BY currency, mode ORDER BY mode, currency");
  $stmt->execute([":l" => $listId]);
  return array_map(fn($r) => ["currency" => $r["currency"], "test" => $r["mode"] === "test", "count" => (int)$r["n"], "amount" => (int)$r["total"]], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

/** A deleted account's purchases stay for the books, tied to nobody. */
function purchases_forget_user(PDO $pdo, string $userId): void {
  $pdo->prepare("UPDATE " . PURCHASES_TABLE . " SET user_id = NULL WHERE user_id = :u")->execute([":u" => $userId]);
}

// ---- prices ---------------------------------------------------------------------------------------

/** { usd, cad } in cents, or null (not for sale). */
function product_price(?array $product): ?array {
  return isset($product["price_usd"], $product["price_cad"]) ? ["usd" => (int)$product["price_usd"], "cad" => (int)$product["price_cad"]] : null;
}

/** A price from a request: both currencies, in cents, or null to stop selling. */
function purchase_clean_price($raw): ?array {
  if ($raw === null) return null;
  $price = [];
  foreach (PURCHASE_CURRENCIES as $c) {
    $cents = is_array($raw) ? ($raw[$c] ?? null) : null;
    if (!is_int($cents) || $cents < PURCHASE_PRICE_MIN || $cents > PURCHASE_PRICE_MAX) respond_error(400, "invalid_price", ["message" => "Give a price in both US and Canadian dollars, from $1 to $500."]);
    $price[$c] = $cents;
  }
  return $price;
}

// ---- routes ---------------------------------------------------------------------------------------

/**
 * One purchase at a time per person, held until this request ends: two at once would each see no form to close and leave two
 * that could both be paid. (A file, like the rate limits: the API runs on one server.)
 */
function purchase_hold(string $userId): void {
  static $held = null;
  $held = @fopen(sys_get_temp_dir() . "/whisperspace_purchase_" . hash("sha256", $userId), "c");
  if (!$held || !flock($held, LOCK_EX)) respond_error(503, "try_again", ["message" => "Couldn't start that just now. Nothing was charged: try again in a minute."]);
}

/** Settle an earlier try at the same thing: paid after all, or closed so it can't be paid twice. The caller holds purchase_hold(). */
function purchase_close_earlier(PDO $pdo, string $userId, string $item, ?string $listId): void {
  $stmt = $pdo->prepare("SELECT * FROM " . PURCHASES_TABLE . " WHERE user_id = :u AND item = :i AND status = 'open' AND " . ($listId === null ? "list_id IS NULL" : "list_id = :l"));
  $stmt->execute([":u" => $userId, ":i" => $item] + ($listId === null ? [] : [":l" => $listId]));
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
    if ($p["session_id"] === null) {
      // Its form never reached anyone (we hold the lock, so none is being made now).
      $pdo->prepare("UPDATE " . PURCHASES_TABLE . " SET status = 'expired', ended_at = :now WHERE id = :id")->execute([":now" => gmdate("c"), ":id" => $p["id"]]);
      continue;
    }
    // Refused when it's been paid (or has run out) meanwhile: asking again says which.
    stripe_request($p["mode"], "POST", "checkout/sessions/" . rawurlencode($p["session_id"]) . "/expire");
    $p = purchase_sync($pdo, $p);
    if ($p !== null && $p["status"] === "open") respond_error(409, "payment_pending", ["message" => "Your last payment for this is still on its way. It opens by itself once it arrives; if it doesn't go through, you can try again then."]);
    if ($p === null) respond_error(502, "payments_unavailable", ["message" => "The payment service isn't answering. Nothing was charged: try again in a minute."]);
    if ($p["status"] === "paid") respond_error(409, "already_have", ["message" => "You've paid for this already: it's yours.", "purchaseId" => $p["id"]]);
  }
}

function handle_purchases(PDO $pdo, array $tail): void {
  $method = $_SERVER["REQUEST_METHOD"];
  if ($method === "GET" && count($tail) === 1) {
    $user = current_user($pdo);
    $mode = payments_open_to($user) ? payments_mode() : null;
    $items = [];
    if ($user !== null) {
      $stmt = $pdo->prepare("SELECT * FROM " . PURCHASES_TABLE . " WHERE user_id = :u AND status IN ('paid', 'refunded') ORDER BY created_at DESC");
      $stmt->execute([":u" => $user["id"]]);
      $items = array_map(fn($p) => purchase_public($p, purchase_refund_until($pdo, $p)), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }
    respond(200, [
      "mode" => $mode,
      "adminsOnly" => $mode !== null && !payments_open_to_all(),
      "publishableKey" => $mode === null ? null : payments_env($mode, "PUBLISHABLE_KEY"),
      // A guess (Cloudflare says which country); the page lets them switch.
      "currency" => ($_SERVER["HTTP_CF_IPCOUNTRY"] ?? "") === "CA" ? "cad" : "usd",
      "supporter" => ["price" => SUPPORTER_PRICE, "have" => $user !== null && user_has_paid($pdo, (string)$user["id"])],
      "items" => $items,
    ]);
  }
  $user = require_auth($pdo);
  $uid = (string)$user["id"];
  if ($method === "GET" && count($tail) === 2) {
    $p = purchase_fetch($pdo, "id", (string)$tail[1]);
    if ($p === null || $p["user_id"] !== $uid) respond_error(404, "not_found");
    if ($p["status"] === "open") $p = purchase_sync($pdo, $p) ?? $p;
    respond(200, ["purchase" => purchase_public($p, purchase_refund_until($pdo, $p))]);
  }
  if ($method === "POST" && count($tail) === 3 && $tail[2] === "refund") {
    require_csrf();
    rate_limit(20, 3600, "refund", $uid);
    purchase_refund($pdo, $user, (string)$tail[1]);
  }
  if ($method !== "POST" || count($tail) !== 1) respond_error(405, "method_not_allowed");

  require_csrf();
  rate_limit(30, 3600, "purchase", $uid);
  $mode = payments_mode();
  if ($mode === null || !payments_open_to($user)) respond_error(403, "payments_closed", ["message" => "Nothing is for sale yet."]);
  purchase_hold($uid);
  $body = parse_body();
  $currency = $body["currency"] ?? null;
  if (!in_array($currency, PURCHASE_CURRENCIES, true)) respond_error(400, "invalid_currency");
  $listId = null;
  if (($body["item"] ?? null) === "supporter") {
    if (user_has_paid($pdo, $uid)) respond_error(409, "already_have", ["message" => "You're a supporter already. Thank you!"]);
    [$item, $title, $price] = ["supporter", "Whisperspace supporter", SUPPORTER_PRICE];
  } elseif (($body["item"] ?? null) === "module") {
    $list = npc_list_fetch_viewable($pdo, (string)($body["listId"] ?? ""), $user);
    $listId = (string)$list["id"];
    $product = product_of($pdo, $listId);
    $price = product_price($product);
    if (($list["visibility"] ?? "private") !== "public" || $price === null || (int)$product["offered"] !== 1) respond_error(409, "not_for_sale", ["message" => "This module isn't for sale."]);
    if ($mode === "live" && $list["owner_user_id"] === $uid) respond_error(409, "own_list", ["message" => "That's your own module."]);
    if (isset(entitlements_of($pdo, $uid)[$listId])) respond_error(409, "already_have", ["message" => "You already have {$list["name"]}."]);
    [$item, $title] = ["module", (string)$list["name"]];
  } else {
    respond_error(400, "invalid_item");
  }
  purchase_close_earlier($pdo, $uid, $item, $listId);

  $id = uuid4();
  $pdo->prepare("INSERT INTO " . PURCHASES_TABLE . " (id, user_id, item, list_id, title, currency, amount, mode, status, created_at) VALUES (:id, :u, :i, :l, :t, :c, :a, :m, 'open', :now)")
    ->execute([":id" => $id, ":u" => $uid, ":i" => $item, ":l" => $listId, ":t" => mb_substr($title, 0, 250), ":c" => $currency, ":a" => $price[$currency], ":m" => $mode, ":now" => gmdate("c")]);
  [$status, $session] = stripe_request($mode, "POST", "checkout/sessions", [
    "mode" => "payment",
    "ui_mode" => "embedded_page",
    "redirect_on_completion" => "if_required",
    "return_url" => integration_builder_url("/buy/" . ($listId === null ? "supporter" : rawurlencode($listId)) . "?purchase={$id}"),
    "managed_payments" => ["enabled" => "true"],
    "line_items" => [["quantity" => 1, "price_data" => ["currency" => $currency, "unit_amount" => $price[$currency], "tax_behavior" => "inclusive", "product_data" => ["name" => mb_substr($title, 0, 250), "tax_code" => STRIPE_TAX_CODE]]]],
    "customer_email" => $user["email"],
    "client_reference_id" => $id,
    "metadata" => ["purchase" => $id],
    "payment_intent_data" => ["metadata" => ["purchase" => $id]],
    "expires_at" => time() + 3600,
    // The builder's own colours, so the form looks at home on the page.
    "branding_settings" => ["display_name" => "Whisperspace", "background_color" => "#0b1326", "button_color" => "#2563eb", "border_style" => "rounded", "font_family" => "inter"],
  ], $id);
  if ($status !== 200 || !is_string($session["client_secret"] ?? null)) {
    $pdo->prepare("DELETE FROM " . PURCHASES_TABLE . " WHERE id = :id")->execute([":id" => $id]);
    respond_error(502, "payments_unavailable", ["message" => "The payment service isn't answering. Nothing was charged: try again in a minute."]);
  }
  $pdo->prepare("UPDATE " . PURCHASES_TABLE . " SET session_id = :s WHERE id = :id")->execute([":s" => $session["id"], ":id" => $id]);
  respond(201, ["purchase" => purchase_public(purchase_fetch($pdo, "id", $id)), "clientSecret" => $session["client_secret"]]);
}

/** Stripe says something happened: look at the purchase it's about. Anything but 2xx and it tells us again later. */
function handle_stripe_webhook(PDO $pdo): void {
  if ($_SERVER["REQUEST_METHOD"] !== "POST") respond_error(405, "method_not_allowed");
  $body = (string)file_get_contents("php://input");
  $mode = stripe_signature_mode($body, (string)($_SERVER["HTTP_STRIPE_SIGNATURE"] ?? ""));
  if ($mode === null) respond_error(400, "invalid_signature");
  $object = json_decode($body, true)["data"]["object"] ?? null;
  $p = null;
  if (is_array($object)) {
    if (($object["object"] ?? "") === "checkout.session") $p = purchase_fetch($pdo, "session_id", (string)($object["id"] ?? ""));
    elseif (is_string($object["payment_intent"] ?? null)) $p = purchase_fetch($pdo, "payment_intent", $object["payment_intent"]);
  }
  if ($p === null || $p["mode"] !== $mode) respond(200, ["ok" => true, "ours" => false]);
  // The bank sent the money back to us, perhaps days later. The buyer has neither it nor the thing, so a person has to sort it out.
  if (($object["object"] ?? "") === "refund" && ($object["status"] ?? "") === "failed") {
    error_log("purchase {$p["id"]}: its refund failed");
    purchase_tell_us("A refund failed: {$p["title"]}", "The bank wouldn't take a refund of {$p["title"]} (" . purchase_amount_text($p) . "), so the buyer doesn't have their money. Open the payment in Stripe to see why, and pay them back another way.\n\nPurchase {$p["id"]}.");
  }
  if (purchase_sync($pdo, $p) === null) respond_error(503, "try_again");
  respond(200, ["ok" => true]);
}
