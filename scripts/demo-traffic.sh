#!/usr/bin/env bash
# Sends real demo traffic through the Envoy gateway (FR-20, ADR-0017 decision 40), so the
# request inspector and analytics show requests that actually happened. It never writes
# request logs or metrics directly.
#
# Needs the running stack and a published configuration for the seeded acme storefront
# dev environment (publish it from the dashboard's Configurations page first).
#
# Usage: scripts/demo-traffic.sh [rounds]   (default 20; each round sends 9 requests)
set -euo pipefail

rounds="${1:-20}"
[[ "$rounds" =~ ^[0-9]+$ && "$rounds" -ge 1 && "$rounds" -le 1000 ]] || { echo "rounds must be 1..1000" >&2; exit 2; }
env_file="$(dirname "$0")/../.env"
if [[ -z "${GATEWAY_PORT:-}" && -f "$env_file" ]]; then
  # Same port compose publishes (GATEWAY_PORT in .env); the shell value wins if set.
  GATEWAY_PORT=$(sed -n 's/^GATEWAY_PORT=\([0-9]*\)$/\1/p' "$env_file" | tail -n 1)
fi
gateway="http://127.0.0.1:${GATEWAY_PORT:-8080}"
host="${DEMO_HOST:-dev.storefront.acme.localhost}"

req() { # expected-status method path [curl args...]
  local want="$1" method="$2" path="$3"; shift 3
  local got
  got=$(curl -sS -o /dev/null -w '%{http_code}' -X "$method" -H "Host: $host" "$@" "$gateway$path")
  if [[ "$got" != "$want" ]]; then
    echo "unexpected: $method $path -> $got (expected $want)" >&2
    return 1
  fi
}

status=$(curl -sS -o /dev/null -w '%{http_code}' -H "Host: $host" "$gateway/v1/items" || true)
if [[ "$status" != 200 ]]; then
  echo "GET $host/v1/items returned $status. Start the stack (make up) and publish the dev configuration first." >&2
  exit 1
fi

sent=0
for ((i = 1; i <= rounds; i++)); do
  # Successful REST, GraphQL (GET and POST) and webhook requests.
  req 200 GET /v1/items
  req 200 GET "/v1/items?page=$i"                       # query strings are never stored, only has_query
  req 200 GET "/v1/delay/$(( (i % 5) * 20 ))"           # spreads latency across histogram buckets
  req 200 POST /graphql -H 'Content-Type: application/json' --data '{"query":"query Items { items { id name } }"}'
  req 200 GET '/graphql?query=%7B__typename%7D'
  req 202 POST /webhooks/demo -H 'Content-Type: application/json' --data "{\"event\":\"demo.ping\",\"n\":$i}"
  # Failing requests: an upstream 5xx, an upstream 4xx and an invalid GraphQL operation.
  req 503 GET /v1/status/503
  req 404 GET /v1/items/does-not-exist
  req 400 POST /graphql -H 'Content-Type: application/json' --data '{"query":"{ unknownField }"}'
  sent=$((sent + 9))
done

echo "Sent $sent demo requests through $gateway (Host: $host): $((rounds * 6)) successful, $((rounds * 3)) failing (plus 1 readiness check)."
echo "Logs and metrics appear in the dashboard within a few seconds (Request inspector, Analytics)."
