#!/usr/bin/env bash
# Adds WS_SECRETS_KEY (32 random bytes, base64) to rules-api/.env, for secrets.php to seal keys that
# other apps give us. Run once per server. It never prints the key and won't replace one: a new key
# would make every sealed key unreadable (their owners would have to link again).
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
env_file="${1:-${WS_ECOSYSTEM_ROOT:-$(cd "$here/.." && pwd)}/rules-api/.env}"
if [ ! -f "$env_file" ]; then
  echo "No env file at $env_file" >&2
  exit 1
fi
if grep -q '^WS_SECRETS_KEY=' "$env_file"; then
  echo "WS_SECRETS_KEY is already set in $env_file; left as it is."
  exit 0
fi
key="$(php -r 'echo base64_encode(random_bytes(32));')"
[ -z "$(tail -c1 "$env_file")" ] || printf '\n' >> "$env_file"
printf 'WS_SECRETS_KEY=%s\n' "$key" >> "$env_file"
echo "WS_SECRETS_KEY added to $env_file."
