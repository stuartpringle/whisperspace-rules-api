#!/usr/bin/env bash
# Tells Stripe where to report payments, refunds and disputes (purchases.php), and keeps the secret it signs them with.
#   scripts/make-stripe-webhook.sh test|live
# Needs that mode's secret key in rules-api/.env. Run once per mode, after the API is deployed. Prints no keys.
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
if grep -q "^${P}_WEBHOOK_SECRET=" "$env_file"; then echo "${P}_WEBHOOK_SECRET is already set; left as it is."; exit 0; fi

answer="$(printf 'user = "%s:"\n' "$key" | curl -sS -K - https://api.stripe.com/v1/webhook_endpoints \
  -d "url=$url" -d "api_version=$version" -d "description=Whisperspace purchases" \
  -d "enabled_events[]=checkout.session.completed" -d "enabled_events[]=checkout.session.expired" \
  -d "enabled_events[]=checkout.session.async_payment_succeeded" -d "enabled_events[]=checkout.session.async_payment_failed" \
  -d "enabled_events[]=charge.refunded" -d "enabled_events[]=refund.failed" -d "enabled_events[]=charge.dispute.closed")"
secret="$(printf '%s' "$answer" | jq -r '.secret // empty')"
[[ "$secret" == whsec_* ]] || { echo "Stripe said no: $(printf '%s' "$answer" | jq -r '.error.message // "no secret came back"')" >&2; exit 1; }
[ -z "$(tail -c1 "$env_file")" ] || printf '\n' >> "$env_file"
printf '%s_WEBHOOK_SECRET=%s\n' "$P" "$secret" >> "$env_file"
echo "Stripe ($1 mode) now reports to $url; ${P}_WEBHOOK_SECRET saved in $env_file."
