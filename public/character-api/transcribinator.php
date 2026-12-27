<?php

declare(strict_types=1);

// The Transcribinator's session recaps in a campaign. Recaps live on the Transcribinator; we only
// read them, live, with read keys it gave us (never stored on our side beyond a few minutes'
// cache), and show them on the campaign page. A read key comes with one of the user's wsi_ tokens
// and covers the Transcribinator campaigns linked with that token (usually one), as players see
// them; a GM who linked several has several keys.
//
// Integration token (the Transcribinator, when a builder account links to it):
//   PUT    /integrations/transcribinator { readKey }   the read key for this token's campaigns (sealed: secrets.php)
//   DELETE /integrations/transcribinator               forget it (revoking the wsi_ token does too)
// Campaigns:
//   GET /campaigns/:id/transcribinator                 GM: { connected, linked?, campaigns?, error? }
//                                                      (connected: this GM has given us a key; campaigns: every key's)
//   PUT /campaigns/:id/transcribinator { campaignId | null }   GM: link one of their Transcribinator campaigns
//   GET /campaigns/:id/recaps                          any member: { linked, campaign?, sessions, status }
//                                                      status: ok | relink (the linking GM's key is gone) | unavailable
// The link is kept in the campaign state (transcribinator: { campaignId, name, url, by, tokenId });
// recaps are read with the key that listed it (tokenId), or another of the linking GM's ("by").
// Their API (WS_TRANSCRIBINATOR_API_URL), with Authorization: Bearer <readKey>:
//   GET /api/v1/campaigns               { campaigns: [{ id, name, url }] }
//   GET /api/v1/campaigns/:id/sessions  { sessions: [{ id, date, n, title, synopsis, has_notes, thumb, url }] }, newest first

const PARTNER_KEYS_TABLE = "integration_partner_keys";
const PARTNER_CACHE_TABLE = "integration_partner_cache";
const TRANSCRIBINATOR = "transcribinator";
const TRANSCRIBINATOR_CACHE_SECONDS = 300;
const TRANSCRIBINATOR_SESSIONS_MAX = 50;

function ensure_partner_tables(PDO $pdo): void {
  $mysql = is_mysql_driver(db_driver());
  $key = $mysql ? "VARCHAR(36)" : "TEXT";
  $short = $mysql ? "VARCHAR(255)" : "TEXT";
  $long = $mysql ? "MEDIUMTEXT" : "TEXT";
  $keys = $mysql ? "`" . PARTNER_KEYS_TABLE . "`" : PARTNER_KEYS_TABLE;
  $cache = $mysql ? "`" . PARTNER_CACHE_TABLE . "`" : PARTNER_CACHE_TABLE;
  // One key per integration token: revoking the token (integrations.php) ends the key's use too.
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$keys} (
  token_id {$key} PRIMARY KEY,
  user_id {$key} NOT NULL,
  partner {$short} NOT NULL,
  key_sealed {$short} NOT NULL,
  updated_at {$short} NOT NULL
)
SQL
  );
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS {$cache} (
  cache_key {$short} PRIMARY KEY,
  body {$long} NOT NULL,
  expires_at INTEGER NOT NULL
)
SQL
  );
  create_index_if_missing($pdo, PARTNER_KEYS_TABLE, "idx_partner_keys_user", "user_id");
}

function transcribinator_api_base(): string {
  return rtrim(getenv("WS_TRANSCRIBINATOR_API_URL") ?: "https://discord-transcribe-bot.stuartpringle.dev", "/");
}

// ---- the key (integration token) ----------------------------------------------------------------

function handle_integration_partner_key(PDO $pdo, array $actor, string $method): void {
  ensure_partner_tables($pdo);
  if ($method === "PUT") {
    $key = trim((string)(parse_body()["readKey"] ?? ""));
    if ($key === "" || strlen($key) > 200 || preg_match('/[\s\x00-\x1f]/', $key)) respond_error(400, "invalid_read_key", ["message" => "readKey: a key of up to 200 characters, no spaces."]);
    $sealed = secret_seal($key);
    $pdo->prepare("DELETE FROM " . PARTNER_KEYS_TABLE . " WHERE token_id = :t")->execute([":t" => $actor["token_id"]]);
    $pdo->prepare("INSERT INTO " . PARTNER_KEYS_TABLE . " (token_id, user_id, partner, key_sealed, updated_at) VALUES (:t, :u, :p, :k, :at)")
      ->execute([":t" => $actor["token_id"], ":u" => $actor["id"], ":p" => TRANSCRIBINATOR, ":k" => $sealed, ":at" => gmdate("c")]);
    respond(200, ["ok" => true]);
  }
  if ($method === "DELETE") {
    $pdo->prepare("DELETE FROM " . PARTNER_KEYS_TABLE . " WHERE token_id = :t")->execute([":t" => $actor["token_id"]]);
    respond(200, ["ok" => true]);
  }
  respond_error(405, "method_not_allowed");
}

/** The user's read keys (from tokens they haven't revoked), newest first: [token id => key]. */
function transcribinator_keys_for(PDO $pdo, string $userId): array {
  ensure_partner_tables($pdo);
  $stmt = $pdo->prepare(
    "SELECT k.token_id, k.key_sealed FROM " . PARTNER_KEYS_TABLE . " k JOIN " . INTEGRATION_TOKENS_TABLE . " t ON t.id = k.token_id"
    . " WHERE k.user_id = :u AND k.partner = :p AND t.revoked_at IS NULL ORDER BY k.updated_at DESC"
  );
  $stmt->execute([":u" => $userId, ":p" => TRANSCRIBINATOR]);
  $keys = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
    $key = secret_open((string)$r["key_sealed"]);
    if ($key !== null) $keys[(string)$r["token_id"]] = $key;
  }
  return array_slice($keys, 0, 10, true);
}

/** Every campaign the keys list: [status, [{ id, name, url?, tokenId }]]; status "ok" if any key answered. */
function transcribinator_all_campaigns(array $keys): array {
  $statuses = [];
  $out = [];
  foreach ($keys as $tokenId => $key) {
    [$status, $data] = transcribinator_get($key, "/api/v1/campaigns");
    $statuses[] = $status;
    if ($status !== "ok") continue;
    foreach (transcribinator_campaigns($data) as $c) {
      if (!in_array($c["id"], array_column($out, "id"), true)) $out[] = $c + ["tokenId" => (string)$tokenId];
    }
  }
  $status = in_array("ok", $statuses, true) ? "ok" : (in_array("unavailable", $statuses, true) ? "unavailable" : "relink");
  return [$status, $out];
}

// ---- their API ----------------------------------------------------------------------------------

/** [status, decoded body]: "ok", "relink" (they refused the key) or "unavailable". */
function transcribinator_get(string $key, string $path): array {
  $ch = curl_init(transcribinator_api_base() . $path);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT => 8,
    CURLOPT_HTTPHEADER => ["Authorization: Bearer " . $key, "Accept: application/json"],
  ]);
  $body = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($code === 401 || $code === 403) return ["relink", null];
  $data = is_string($body) && strlen($body) <= 2_000_000 ? json_decode($body, true) : null;
  if ($code !== 200 || !is_array($data)) return ["unavailable", null];
  return ["ok", $data];
}

function transcribinator_str($raw, int $max): ?string {
  if (is_int($raw)) $raw = (string)$raw;
  if (!is_string($raw)) return null;
  $s = trim($raw);
  return $s === "" ? null : mb_substr($s, 0, $max);
}

function transcribinator_https($raw): ?string {
  return is_string($raw) && strlen($raw) <= 1000 && preg_match('#^https://[^\s]+$#', $raw) ? $raw : null;
}

/** Their campaigns, cleaned: [{ id, name, url? }]. */
function transcribinator_campaigns(array $data): array {
  $out = [];
  foreach (is_array($data["campaigns"] ?? null) ? $data["campaigns"] : [] as $c) {
    if (!is_array($c) || count($out) >= 200) continue;
    $id = transcribinator_str($c["id"] ?? null, 100);
    if ($id === null) continue;
    $item = ["id" => $id, "name" => transcribinator_str($c["name"] ?? null, 200) ?? "Campaign"];
    if (($url = transcribinator_https($c["url"] ?? null)) !== null) $item["url"] = $url;
    $out[] = $item;
  }
  return $out;
}

/** Their sessions, cleaned, newest first as they send them. */
function transcribinator_sessions(array $data): array {
  $out = [];
  foreach (is_array($data["sessions"] ?? null) ? $data["sessions"] : [] as $s) {
    if (!is_array($s) || count($out) >= TRANSCRIBINATOR_SESSIONS_MAX) continue;
    $id = transcribinator_str($s["id"] ?? null, 100);
    if ($id === null) continue;
    $title = transcribinator_str($s["title"] ?? null, 200);
    $item = [
      "id" => $id,
      "date" => transcribinator_str($s["date"] ?? null, 40),
      "title" => $title ?? "Session",
      // No synopsis yet: the title stands in (as their API asks).
      "summary" => transcribinator_str($s["synopsis"] ?? null, 2000) ?? ($title ?? ""),
      "hasNotes" => ($s["has_notes"] ?? false) === true,
    ];
    if (is_int($s["n"] ?? null)) $item["n"] = $s["n"];
    if (($url = transcribinator_https($s["url"] ?? null)) !== null) $item["url"] = $url;
    if (($thumb = transcribinator_https($s["thumb"] ?? null)) !== null) $item["thumb"] = $thumb;
    $out[] = $item;
  }
  return $out;
}

function transcribinator_cached(PDO $pdo, string $cacheKey, callable $load): array {
  ensure_partner_tables($pdo);
  $stmt = $pdo->prepare("SELECT body FROM " . PARTNER_CACHE_TABLE . " WHERE cache_key = :k AND expires_at > :now");
  $stmt->execute([":k" => $cacheKey, ":now" => time()]);
  $hit = $stmt->fetchColumn();
  if (is_string($hit) && is_array($decoded = json_decode($hit, true))) return $decoded;
  $value = $load();
  // Only answers worth keeping: a refused key or an outage is asked again next time.
  if (($value["status"] ?? "") === "ok") {
    $pdo->prepare("DELETE FROM " . PARTNER_CACHE_TABLE . " WHERE cache_key = :k OR expires_at <= :now")->execute([":k" => $cacheKey, ":now" => time()]);
    $pdo->prepare("INSERT INTO " . PARTNER_CACHE_TABLE . " (cache_key, body, expires_at) VALUES (:k, :b, :e)")
      ->execute([":k" => $cacheKey, ":b" => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ":e" => time() + TRANSCRIBINATOR_CACHE_SECONDS]);
  }
  return $value;
}

function transcribinator_forget_cached(PDO $pdo, string $prefix): void {
  ensure_partner_tables($pdo);
  $pdo->prepare("DELETE FROM " . PARTNER_CACHE_TABLE . " WHERE cache_key LIKE :k")->execute([":k" => $prefix . "%"]);
}

// ---- campaigns -----------------------------------------------------------------------------------

/** The campaign state's link, cleaned (campaign_clean_state), or null. */
function campaign_clean_transcribinator($raw): ?array {
  if (!is_array($raw)) return null;
  $id = transcribinator_str($raw["campaignId"] ?? null, 100);
  $by = campaign_id_value($raw["by"] ?? null);
  if ($id === null || $by === null) return null;
  $out = ["campaignId" => $id, "name" => transcribinator_str($raw["name"] ?? null, 200) ?? "Campaign", "by" => $by];
  if (($tokenId = campaign_id_value($raw["tokenId"] ?? null)) !== null) $out["tokenId"] = $tokenId;
  if (($url = transcribinator_https($raw["url"] ?? null)) !== null) $out["url"] = $url;
  return $out;
}

/** /campaigns/:id/transcribinator and /campaigns/:id/recaps */
function campaign_transcribinator_route(PDO $pdo, array $row, array $tail, string $method, bool $gm, string $uid, array $gmIds): void {
  $part = $tail[2];
  if (count($tail) !== 3) respond_error(404, "not_found");
  $link = campaign_state($row)["transcribinator"] ?? null;

  if ($part === "recaps") {
    if ($method !== "GET") respond_error(405, "method_not_allowed");
    rate_limit(600, 3600, "campaign-recaps");
    if (!$link) respond(200, ["linked" => false, "sessions" => [], "status" => "ok"]);
    $campaign = ["name" => $link["name"]] + (isset($link["url"]) ? ["url" => $link["url"]] : []);
    // Only a GM's own key, while they GM here.
    $keys = in_array($link["by"], $gmIds, true) ? transcribinator_keys_for($pdo, $link["by"]) : [];
    if (!$keys) respond(200, ["linked" => true, "campaign" => $campaign, "sessions" => [], "status" => "relink"]);
    // The key that listed the campaign first; the GM's other keys if that one's gone (a relink with a new token).
    if (isset($link["tokenId"], $keys[$link["tokenId"]])) $keys = [$link["tokenId"] => $keys[$link["tokenId"]]] + $keys;
    $result = transcribinator_cached($pdo, "sessions:" . $link["by"] . ":" . $link["campaignId"], function () use ($keys, $link) {
      $status = "relink";
      foreach ($keys as $key) {
        [$status, $data] = transcribinator_get($key, "/api/v1/campaigns/" . rawurlencode($link["campaignId"]) . "/sessions");
        if ($status === "ok") return ["status" => "ok", "sessions" => transcribinator_sessions($data)];
        if ($status === "unavailable") break;
      }
      return ["status" => $status, "sessions" => []];
    });
    respond(200, ["linked" => true, "campaign" => $campaign, "sessions" => $result["sessions"], "status" => $result["status"]]);
  }

  // transcribinator: the GM's link
  if (!$gm) respond_error(403, "gm_only", ["message" => "Only the campaign's GMs can do that."]);
  $public = fn(?array $l) => $l ? ["campaignId" => $l["campaignId"], "name" => $l["name"]] + (isset($l["url"]) ? ["url" => $l["url"]] : []) : null;
  $keys = transcribinator_keys_for($pdo, $uid);
  $theirs = fn(): array => transcribinator_all_campaigns($keys);

  if ($method === "GET") {
    rate_limit(120, 3600, "campaign-transcribinator");
    if (!$keys) respond(200, ["connected" => false, "linked" => $public($link)]);
    [$status, $campaigns] = $theirs();
    $campaigns = array_map(fn($c) => array_diff_key($c, ["tokenId" => 1]), $campaigns);
    respond(200, ["connected" => $status !== "relink", "linked" => $public($link), "campaigns" => $campaigns] + ($status === "unavailable" ? ["error" => "The Transcribinator didn't answer. Try again in a minute."] : []));
  }

  if ($method === "PUT") {
    rate_limit(60, 3600, "campaign-transcribinator");
    $body = parse_body();
    if (!array_key_exists("campaignId", $body)) respond_error(400, "invalid_campaign", ["message" => "campaignId: one of your Transcribinator campaigns, or null."]);
    $next = null;
    if ($body["campaignId"] !== null) {
      $wanted = transcribinator_str($body["campaignId"], 100);
      if (!$keys) respond_error(409, "transcribinator_not_connected", ["message" => "Link your account to the Transcribinator first."]);
      [$status, $campaigns] = $theirs();
      if ($status === "relink") respond_error(409, "transcribinator_not_connected", ["message" => "Link your account to the Transcribinator again."]);
      if ($status !== "ok") respond_error(502, "transcribinator_unavailable", ["message" => "The Transcribinator didn't answer. Try again in a minute."]);
      $found = array_values(array_filter($campaigns, fn($c) => $c["id"] === $wanted))[0] ?? null;
      if ($found === null) respond_error(404, "transcribinator_campaign_not_found", ["message" => "That isn't one of your Transcribinator campaigns."]);
      $next = ["campaignId" => $found["id"], "name" => $found["name"], "by" => $uid, "tokenId" => $found["tokenId"]] + (isset($found["url"]) ? ["url" => $found["url"]] : []);
    }
    campaign_update($pdo, $row, function (array $state) use ($next) {
      if ($next === null) unset($state["transcribinator"]);
      else $state["transcribinator"] = $next;
      return $state;
    });
    if ($link) transcribinator_forget_cached($pdo, "sessions:" . $link["by"] . ":" . $link["campaignId"]);
    respond(200, ["linked" => $public($next)]);
  }

  respond_error(405, "method_not_allowed");
}
