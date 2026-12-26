#!/usr/bin/env bash
# Tells Stripe where to report payments, refunds and disputes (purchases.php), and keeps the secret it signs them with.
#   scripts/make-stripe-webhook.sh test|live
# Needs that mode's secret key in rules-api/.env. Run once per mode, after the API is deployed, and again when the events below change. Prints no keys.
set -euo pipefail
case "${1:-}" in
  test) P=WS_STRIPE_TEST ;;
  live) P=WS_STRIPE ;;
  *) echo "Usage: $0 test|live" >&2; exit 2 ;;
esac
here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
env_file="${WS_ECOSYSTEM_ROOT:-$(cd "$here/.." && pwd)}/rules-api/.env"
url="https://rules-api.whisperspace.com/character-api/stripe/webhook"
version="$(sed -n 's/^const STRIPE_VERSION = "\(.*\)";$/\1/p' "$here/public/character-api/purchases.php")"
[ -n "$version" ] || { echo "Can't find STRIPE_VERSION in purchases.php" >&2; exit 1; }
key="$(sed -n "s/^${P}_SECRET_KEY=//p" "$env_file")"
[[ "$key" == [sr]k_"$1"_* ]] || { echo "No ${P}_SECRET_KEY for $1 mode in $env_file" >&2; exit 1; }
events=()
for e in checkout.session.completed checkout.session.expired checkout.session.async_payment_succeeded checkout.session.async_payment_failed charge.refunded refund.failed charge.dispute.closed; do events+=(-d "enabled_events[]=$e"); done
stripe() { local path="$1"; shift; printf 'user = "%s:"\n' "$key" | curl -sS -K - "https://api.stripe.com/v1/$path" "$@"; }
no() { echo "Stripe said no: $(printf '%s' "$1" | jq -r '.error.message // "no answer we know"')" >&2; exit 1; }

# Connected already: the secret stays, and it hears about whatever this version listens for.
if grep -q "^${P}_WEBHOOK_SECRET=" "$env_file"; then
  answer="$(stripe "webhook_endpoints?limit=100")"
  [ "$(printf '%s' "$answer" | jq -r '.object // ""')" = list ] || no "$answer"
  id="$(printf '%s' "$answer" | jq -r --arg url "$url" '[.data[]? | select(.url == $url) | .id][0] // empty')"
  [ -n "$id" ] || { echo "${P}_WEBHOOK_SECRET is set, but Stripe has nothing reporting to $url: remove that line from $env_file and run this again." >&2; exit 1; }
  answer="$(stripe "webhook_endpoints/$id" "${events[@]}")"
  [ "$(printf '%s' "$answer" | jq -r '.id // ""')" = "$id" ] || no "$answer"
  echo "Stripe ($1 mode) reports to $url already; its list of events is up to date."
  exit 0
fi

answer="$(stripe webhook_endpoints -d "url=$url" -d "api_version=$version" -d "description=Whisperspace purchases" "${events[@]}")"
secret="$(printf '%s' "$answer" | jq -r '.secret // empty')"
[[ "$secret" == whsec_* ]] || no "$answer"
[ -z "$(tail -c1 "$env_file")" ] || printf '\n' >> "$env_file"
printf '%s_WEBHOOK_SECRET=%s\n' "$P" "$secret" >> "$env_file"
echo "Stripe ($1 mode) now reports to $url; ${P}_WEBHOOK_SECRET saved in $env_file."
