#!/usr/bin/env bash
# Waits until the migrate, telemetry-db-init and gateway-init one-shots exited 0 and every long-running service with a
# healthcheck reports healthy. Used by CI (docker compose `--wait` treats exited
# one-shot containers inconsistently across Compose versions).
set -euo pipefail
timeout="${1:-300}"
services=(postgres redis backend horizon dashboard policy telemetry envoy upstream-rest-a upstream-rest-b upstream-graphql upstream-webhook)
deadline=$((SECONDS + timeout))

while (( SECONDS < deadline )); do
  for oneshot in migrate telemetry-db-init gateway-init; do
    oneshot_id=$(docker compose ps -a -q "$oneshot")
    if [[ -n "$oneshot_id" ]]; then
      state=$(docker inspect -f '{{.State.Status}} {{.State.ExitCode}}' "$oneshot_id")
      if [[ "$state" == exited* && "$state" != "exited 0" ]]; then
        echo "$oneshot failed: $state"; docker compose logs "$oneshot"; exit 1
      fi
    fi
  done
  pending=()
  for s in "${services[@]}"; do
    id=$(docker compose ps -q "$s")
    health=$([[ -n "$id" ]] && docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$id" || echo missing)
    [[ "$health" == healthy ]] || pending+=("$s=$health")
  done
  if (( ${#pending[@]} == 0 )); then
    echo "All services healthy after ${SECONDS}s."; docker compose ps; exit 0
  fi
  echo "waiting: ${pending[*]}"; sleep 5
done
echo "Timed out after ${timeout}s"; docker compose ps -a; exit 1
