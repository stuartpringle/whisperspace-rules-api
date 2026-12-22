<?php

declare(strict_types=1);

// Secrets we must use again (not just check), e.g. another app's key we call it with: sealed with
// libsodium's secretbox under WS_SECRETS_KEY (base64 of 32 random bytes, in rules-api/.env; made by
// scripts/make-secrets-key.sh). A secret we only check (passwords, our own tokens) is hashed instead.
// Included from index.php.

const SECRETS_KEY_ENV = "WS_SECRETS_KEY";

function secrets_key(): ?string {
  $raw = base64_decode((string)(getenv(SECRETS_KEY_ENV) ?: ""), true);
  return is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $raw : null;
}

function secrets_available(): bool {
  return secrets_key() !== null;
}

/** "v1.<base64 nonce+box>"; a 503 when the server has no key. */
function secret_seal(string $plain): string {
  $key = secrets_key();
  if ($key === null) respond_error(503, "secrets_not_configured", ["message" => "This server can't keep that safely yet."]);
  $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
  return "v1." . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
}

/** The secret, or null (no key, another key, or tampered with). */
function secret_open(string $sealed): ?string {
  $key = secrets_key();
  if ($key === null || !str_starts_with($sealed, "v1.")) return null;
  $raw = base64_decode(substr($sealed, 3), true);
  if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
  $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
  return $plain === false ? null : $plain;
}
