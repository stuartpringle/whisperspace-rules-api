#!/usr/bin/env bash
# Sets up the reports@whisperspace.com Email Worker (README.md). Run it yourself, after
# `npx wrangler login` in this folder. It:
#   1. makes the shared key WS_REPORT_EMAIL_KEY in rules-api/.env if it isn't there (never printed);
#   2. deploys the Worker to Cloudflare;
#   3. gives the Worker the same key as a secret (piped, never printed).
# Then add the routing rule in the Cloudflare dashboard (the script prints the steps).
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
RULES_API="$(cd "${HERE}/../.." && pwd)"
# The live rules-api's .env (a worktree copy has none).
ENV_FILE="${WS_RULES_API_ENV:-/hdd/sites/whisperspace/rules-api/.env}"
[ -f "${ENV_FILE}" ] || { echo "No ${ENV_FILE}." >&2; exit 1; }

cd "${HERE}"
[ -d node_modules ] || npm install --silent
npx wrangler whoami >/dev/null 2>&1 || { echo "Sign in to Cloudflare first: cd ${HERE} && npx wrangler login" >&2; exit 1; }

if grep -q '^WS_REPORT_EMAIL_KEY=.' "${ENV_FILE}"; then
  echo "WS_REPORT_EMAIL_KEY: already set in ${ENV_FILE}"
else
  key="$(openssl rand -hex 32)"
  # Appending keeps the file's owner and permissions.
  printf '\nWS_REPORT_EMAIL_KEY=%s\n' "${key}" >> "${ENV_FILE}"
  unset key
  echo "WS_REPORT_EMAIL_KEY: set in ${ENV_FILE}"
fi

npx wrangler deploy
grep -m1 '^WS_REPORT_EMAIL_KEY=' "${ENV_FILE}" | cut -d= -f2- | tr -d "\"'\n" | npx wrangler secret put WS_REPORT_EMAIL_KEY

cat <<'STEPS'

The Worker is deployed. Last step, in the Cloudflare dashboard (dash.cloudflare.com):
  1. Open whisperspace.com, then Email > Email Routing > Routing rules.
  2. Create address: custom address "reports", action "Send to a Worker",
     destination "whisperspace-report-email". Save.
  3. Send a test email to reports@whisperspace.com: it shows up under "Emailed reports"
     in the builder's moderation page within a minute or two (once rules-api has the change).
STEPS
