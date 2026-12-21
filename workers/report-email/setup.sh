#!/usr/bin/env bash
# Deploys the reports@whisperspace.com Email Worker with the cf CLI (README.md). Safe to run again.
#   1. makes the shared key WS_REPORT_EMAIL_KEY in rules-api/.env if it isn't there (never printed);
#   2. deploys the Worker with the same key as its secret (from a private temporary file);
#   3. adds the Email Routing rule reports@whisperspace.com -> this Worker, if it isn't there.
# Needs `cf auth login` (cf auth whoami) with access to whisperspace.com.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
WORKER="whisperspace-report-email"
ZONE="whisperspace.com"
ADDRESS="reports@whisperspace.com"
# The live rules-api's .env (a worktree copy has none).
ENV_FILE="${WS_RULES_API_ENV:-/hdd/sites/whisperspace/rules-api/.env}"
[ -f "${ENV_FILE}" ] || { echo "No ${ENV_FILE}." >&2; exit 1; }

cd "${HERE}"
[ -d node_modules/cf ] || npm install --silent
cf auth whoami >/dev/null 2>&1 || { echo "Sign in to Cloudflare first: cf auth login" >&2; exit 1; }

if grep -q '^WS_REPORT_EMAIL_KEY=.' "${ENV_FILE}"; then
  echo "WS_REPORT_EMAIL_KEY: already set in ${ENV_FILE}"
else
  key="$(openssl rand -hex 32)"
  # Appending keeps the file's owner and permissions.
  printf '\nWS_REPORT_EMAIL_KEY=%s\n' "${key}" >> "${ENV_FILE}"
  unset key
  echo "WS_REPORT_EMAIL_KEY: set in ${ENV_FILE}"
fi

secrets_dir="$(mktemp -d)"
trap 'rm -rf "${secrets_dir:?}"' EXIT
chmod 700 "${secrets_dir}"
(umask 077; grep -m1 '^WS_REPORT_EMAIL_KEY=' "${ENV_FILE}" > "${secrets_dir}/secrets.env")
cf deploy --secrets-file "${secrets_dir}/secrets.env" --message "reports@ email worker"

rules="$(cf email-routing rules list-account --zone "${ZONE}" 2>/dev/null)"
if printf '%s' "${rules}" | ADDRESS="${ADDRESS}" python3 -c 'import json,os,sys; sys.exit(0 if any(m.get("value")==os.environ["ADDRESS"] for r in json.load(sys.stdin) for m in r.get("matchers",[])) else 1)'; then
  echo "Routing rule for ${ADDRESS}: already there"
else
  cf email-routing rules create --zone "${ZONE}" --name "Reports to the moderation queue" --enabled true \
    --matchers "[{\"type\":\"literal\",\"field\":\"to\",\"value\":\"${ADDRESS}\"}]" \
    --actions "[{\"type\":\"worker\",\"value\":[\"${WORKER}\"]}]" >/dev/null
  echo "Routing rule for ${ADDRESS}: added"
fi
echo "Done. Send a test email to ${ADDRESS}: it shows up under \"Emailed reports\" on the builder's moderation page within a minute or two."
