<?php
// The account itself, for the signed-in user (builder Settings → Account):
//   POST   /auth/password/change {currentPassword?, newPassword}   currentPassword unless the account has none (Google only)
//   POST   /auth/email/change    {newEmail, password?}             emails a link to the new address; /auth/email/verify finishes it
//   DELETE /auth/account         {password?} or {confirmEmail}     deletes the account and everything it made
//   GET    /account/preferences, PATCH /account/preferences { preferences: { key: value | null } }
//          settings the account's apps keep for it (a JSON object, 8 KB at most); PATCH sets the keys
//          given (null removes one) and keeps the rest. /auth/session returns them too.
// Each needs the browser's own session (not a session link) and CSRF; the old address is told about each change.

/** The most a user's preferences may take, as JSON. */
const ACCOUNT_PREFERENCES_MAX = 8192;

/** The stored preferences as an object ({} when none or unreadable). */
function account_preferences_decode($raw): array {
  if (!is_string($raw) || $raw === "") return [];
  $value = json_decode($raw, true);
  return is_array($value) && !array_is_list($value) ? $value : [];
}

function account_preferences_route(PDO $pdo): void {
  $method = $_SERVER["REQUEST_METHOD"];
  $user = require_auth($pdo);
  $read = function () use ($pdo, $user): array {
    $stmt = $pdo->prepare("SELECT preferences FROM users WHERE id = :id");
    $stmt->execute([":id" => $user["id"]]);
    return account_preferences_decode($stmt->fetchColumn());
  };
  if ($method === "GET") respond(200, ["preferences" => (object)$read()]);
  if ($method !== "PATCH") respond_error(405, "method_not_allowed");
  require_csrf();
  rate_limit(300, 3600, "account-preferences", (string)$user["id"]);
  $changes = parse_body()["preferences"] ?? null;
  if (!is_array($changes) || ($changes && array_is_list($changes))) respond_error(400, "invalid_preferences", ["message" => "preferences must be an object."]);
  $before = $prefs = $read();
  foreach ($changes as $key => $value) {
    if (!is_string($key) || $key === "" || strlen($key) > 64) respond_error(400, "invalid_preferences", ["message" => "Keys are 1 to 64 characters."]);
    if ($value === null) unset($prefs[$key]);
    else $prefs[$key] = $value;
  }
  $json = json_encode((object)$prefs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if ($json === false || strlen($json) > ACCOUNT_PREFERENCES_MAX) respond_error(413, "preferences_too_large", ["message" => "Preferences are limited to 8 KB."]);
  follow_auto_update_changing($pdo, (string)$user["id"], $before, $prefs);
  $pdo->prepare("UPDATE users SET preferences = :p WHERE id = :id")->execute([":p" => $json, ":id" => $user["id"]]);
  respond(200, ["preferences" => (object)$prefs]);
}

/** Emailed tokens that move an account to a new address (password_resets.kind 'email-change', detail = the address). */
const EMAIL_CHANGE_TTL = 86400;

/** The signed-in user for an account change: a browser session (not a session link) with CSRF, and their stored password hash. */
function account_require_user(PDO $pdo): array {
  $user = require_browser_session($pdo);
  $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id");
  $stmt->execute([":id" => $user["id"]]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) respond_error(401, "unauthorized");
  $user["password_hash"] = (string)($row["password_hash"] ?? $row["password"] ?? "");
  return $user;
}

/** Checks the account's current password (when it has one); a wrong one is a 401 and counts toward the limit. */
function account_check_password(array $user, $password): void {
  if ($user["password_hash"] === "") return;
  rate_limit(10, 900, "account-password-check", (string)$user["id"]);
  if (!is_string($password) || $password === "" || !password_verify($password, $user["password_hash"])) {
    respond_error(401, "wrong_password", ["message" => "That isn't your current password."]);
  }
}

/** Ends the account's other sessions (other browsers, devices); this one stays signed in. */
function account_revoke_other_sessions(PDO $pdo, array $user): void {
  $pdo->prepare("UPDATE user_sessions SET revoked_at = :now WHERE user_id = :u AND id <> :current AND revoked_at IS NULL")
    ->execute([":now" => gmdate("c"), ":u" => $user["id"], ":current" => $user["session_id"]]);
}

/** A short notice to an account's address about a change to it (failures are only logged). */
function account_notice(string $to, string $subject, string $text): void {
  $html = "<p>" . nl2br(htmlspecialchars($text, ENT_QUOTES)) . "</p>";
  if (!send_account_email($to, $subject, $html, $text)) error_log("character-api: account notice email failed");
}

function account_change_password(PDO $pdo): void {
  $user = account_require_user($pdo);
  $body = parse_body();
  $new = $body["newPassword"] ?? "";
  if (!is_string($new) || $new === "") respond_error(400, "missing_fields");
  account_check_password($user, $body["currentPassword"] ?? "");
  require_good_password($new);
  rate_limit(10, 3600, "account-password-change", (string)$user["id"]);
  $pdo->prepare("UPDATE users SET password_hash = :hash, updated_at = :now WHERE id = :id")
    ->execute([":hash" => password_hash($new, PASSWORD_BCRYPT), ":now" => gmdate("c"), ":id" => $user["id"]]);
  cancel_pending_access($pdo, (string)$user["id"]);
  account_revoke_other_sessions($pdo, $user);
  // Other apps' tokens keep working (theirs to remove): the notice says there are some, in case one isn't theirs.
  $tokens = $pdo->prepare("SELECT COUNT(*) FROM " . INTEGRATION_TOKENS_TABLE . " WHERE user_id = :u AND revoked_at IS NULL");
  $tokens->execute([":u" => $user["id"]]);
  $connected = (int)$tokens->fetchColumn();
  $app = mail_app_name();
  $had = $user["password_hash"] !== "";
  respond_then(200, ["ok" => true], fn() => account_notice(
    $user["email"],
    $had ? "Your $app password was changed" : "A password was set on your $app account",
    ($had ? "Your $app password was just changed" : "A password was just set on your $app account") . ", and other devices were signed out. Links we emailed you before this (to confirm a new address, say) no longer work."
      . ($connected > 0 ? "\n\nApps still connected to your account: $connected. Remove any you don't know in Settings → Connections." : "")
      . "\n\nIf this wasn't you, reset your password now: Log in → Forgot password? at " . builder_url()
  ));
}

function account_change_email(PDO $pdo): void {
  $user = account_require_user($pdo);
  $body = parse_body();
  $newEmail = strtolower(trim((string)($body["newEmail"] ?? "")));
  if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($newEmail) > 254) respond_error(400, "invalid_email");
  account_check_password($user, $body["password"] ?? "");
  if ($newEmail === strtolower((string)$user["email"])) respond_error(400, "same_email", ["message" => "That's already your address."]);
  rate_limit(5, 3600, "account-email-change", (string)$user["id"]);
  if (find_user_by_email($pdo, $newEmail)) respond_error(409, "user_exists", ["message" => "Another account uses that address."]);
  // A new request replaces any earlier one.
  $pdo->prepare("UPDATE password_resets SET used_at = :now WHERE user_id = :u AND kind = 'email-change' AND used_at IS NULL")
    ->execute([":now" => gmdate("c"), ":u" => $user["id"]]);
  $token = create_token(32);
  create_user_token($pdo, (string)$user["id"], $token, "email-change", EMAIL_CHANGE_TTL, $newEmail);
  $app = mail_app_name();
  $url = builder_url() . "/?verify=" . urlencode($token);
  if (!send_account_email(
    $newEmail,
    "Confirm your new $app email",
    "<p>Confirm this address for your $app account: <a href=\"$url\">use this address</a>. The link works for a day.</p><p>If you didn't ask for this, ignore this email.</p>",
    "Confirm this address for your $app account (the link works for a day): $url\n\nIf you didn't ask for this, ignore this email."
  )) respond_error(500, "email_failure");
  respond_then(200, ["ok" => true, "pendingEmail" => $newEmail], fn() => account_notice(
    $user["email"],
    "Your $app email is changing",
    "Someone signed in to your $app account asked to change its email to $newEmail. It changes once that address confirms it.\n\nIf this wasn't you, reset your password now: Log in → Forgot password? at " . builder_url()
  ));
}

/** From the emailed link (/auth/email/verify): moves the account to its new address. True if the token was one. */
function account_confirm_email_change(PDO $pdo, string $token): bool {
  $row = consume_user_token($pdo, $token, "email-change");
  if (!$row) return false;
  $newEmail = strtolower((string)($row["detail"] ?? ""));
  if ($newEmail === "") respond_error(400, "invalid_token");
  $stmt = $pdo->prepare("SELECT email FROM users WHERE id = :id");
  $stmt->execute([":id" => $row["user_id"]]);
  $oldEmail = $stmt->fetchColumn();
  if ($oldEmail === false) respond_error(400, "invalid_token");
  $taken = find_user_by_email($pdo, $newEmail);
  if ($taken && $taken["id"] !== $row["user_id"]) respond_error(409, "user_exists", ["message" => "Another account uses that address now."]);
  $now = gmdate("c");
  $pdo->prepare("UPDATE users SET email = :email, email_verified_at = :verified, updated_at = :now WHERE id = :id")
    ->execute([":email" => $newEmail, ":verified" => $now, ":now" => $now, ":id" => $row["user_id"]]);
  cancel_pending_access($pdo, (string)$row["user_id"]); // a reset link in the old inbox, say
  $app = mail_app_name();
  respond_then(200, ["ok" => true, "email" => $newEmail], fn() => account_notice(
    (string)$oldEmail,
    "Your $app email changed",
    "Your $app account now uses $newEmail. This address no longer signs in to it.\n\nIf this wasn't you, reply to this email."
  ));
  return true;
}

function account_delete(PDO $pdo): void {
  $user = account_require_user($pdo);
  $body = parse_body();
  if ($user["password_hash"] !== "") {
    account_check_password($user, $body["password"] ?? "");
  } elseif (strtolower(trim((string)($body["confirmEmail"] ?? ""))) !== strtolower((string)$user["email"])) {
    respond_error(400, "confirm_email", ["message" => "Type your account's email address to confirm."]);
  }
  // Moderation needs an admin left: an admin is made an ordinary account first, by hand.
  if ($user["is_admin"]) respond_error(409, "admin_account", ["message" => "Admin accounts can't be deleted here."]);
  rate_limit(5, 3600, "account-delete", (string)$user["id"]);
  account_delete_data($pdo, (string)$user["id"]);
  clear_session_cookies();
  $app = mail_app_name();
  respond_then(200, ["ok" => true], fn() => account_notice(
    (string)$user["email"],
    "Your $app account was deleted",
    "Your $app account and everything you made with it (characters, NPCs, homebrew, lists, modules and campaigns) were deleted. Campaigns you ran with a co-GM were handed to your longest-standing co-GM instead.\n\nCopies other people made of things you shared are theirs and stay. You can sign up again with this address at any time."
  ));
}

/**
 * Everything an account made, then the account. The user row goes last, so a failure part way
 * leaves a working (emptier) account to try again with. Copies others made of shared content are theirs.
 */
function account_delete_data(PDO $pdo, string $uid): void {
  $ids = function (string $sql) use ($pdo, $uid): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute([":u" => $uid]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  };
  $run = fn(string $sql) => $pdo->prepare($sql)->execute([":u" => $uid]);

  // Campaigns they run pass to their longest-standing co-GM (or go, with none); in others', they
  // leave their seat (and their characters leave with them).
  campaign_owner_leaves($pdo, $uid);
  foreach ($ids("SELECT campaign_id FROM " . CAMPAIGN_MEMBERS_TABLE . " WHERE user_id = :u") as $m) {
    $row = campaign_row($pdo, (string)$m["campaign_id"]);
    if ($row) campaign_remove_member($pdo, $row, $uid);
  }
  // Their journal entries in any campaign, shared or not.
  $run("DELETE FROM " . CAMPAIGN_JOURNAL_TABLE . " WHERE user_id = :u");
  $run("DELETE FROM characters WHERE owner_user_id = :u");
  foreach ($ids("SELECT * FROM " . NPC_LISTS_TABLE . " WHERE owner_user_id = :u") as $list) npc_list_delete($pdo, $list);
  foreach ($ids("SELECT * FROM npcs WHERE owner_user_id = :u") as $npc) npc_delete_row($pdo, $npc);
  foreach ($ids("SELECT * FROM homebrew WHERE owner_user_id = :u") as $entry) homebrew_delete_row($pdo, $entry);
  $run("DELETE FROM " . NPC_LIST_FOLLOWS_TABLE . " WHERE user_id = :u");
  foreach ([NPC_GENERATE_JOBS_TABLE, NPC_IMAGE_JOBS_TABLE, MODULE_MAP_JOBS_TABLE] as $jobs) {
    $run("DELETE FROM {$jobs} WHERE requested_by = :u");
  }
  // Reports they made stay for moderation, no longer tied to them.
  $pdo->prepare("UPDATE " . CONTENT_REPORTS_TABLE . " SET reporter_user_id = 'deleted' WHERE reporter_user_id = :u")->execute([":u" => $uid]);
  $run("UPDATE " . CONTENT_REPORTS_TABLE . " SET resolved_by_user_id = NULL WHERE resolved_by_user_id = :u");
  $run("UPDATE " . REPORT_EMAILS_TABLE . " SET resolved_by_user_id = NULL WHERE resolved_by_user_id = :u");
  $run("DELETE FROM obr_room_backups WHERE created_by_user_id = :u");
  $run("DELETE FROM obr_room_capabilities WHERE issued_by_user_id = :u");
  $run("DELETE FROM " . SESSION_LINKS_TABLE . " WHERE approved_user_id = :u");
  $run("DELETE FROM " . INTEGRATION_TOKENS_TABLE . " WHERE user_id = :u");
  if (table_exists($pdo, PARTNER_KEYS_TABLE)) $run("DELETE FROM " . PARTNER_KEYS_TABLE . " WHERE user_id = :u"); // made when first used
  $run("DELETE FROM " . USER_SUPPORTERS_TABLE . " WHERE user_id = :u");
  $run("DELETE FROM " . ENTITLEMENTS_TABLE . " WHERE user_id = :u");
  product_codes_forget_user($pdo, $uid);
  purchases_forget_user($pdo, $uid);
  $run("DELETE FROM oauth_accounts WHERE owner_user_id = :u");
  $run("DELETE FROM password_resets WHERE user_id = :u");
  $run("DELETE FROM user_sessions WHERE user_id = :u");
  $run("DELETE FROM users WHERE id = :u");
}
