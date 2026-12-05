#!/usr/bin/env bash
# Waits until the migrate one-shot exited 0 and every long-running service with a
# healthcheck reports healthy. Used by CI (docker compose `--wait` treats exited
# one-shot containers inconsistently across Compose versions).
set -euo pipefail
timeout="${1:-300}"
services=(postgres redis backend horizon dashboard)
deadline=$((SECONDS + timeout))

while (( SECONDS < deadline )); do
  migrate_id=$(docker compose ps -a -q migrate)
  if [[ -n "$migrate_id" ]]; then
    state=$(docker inspect -f '{{.State.Status}} {{.State.ExitCode}}' "$migrate_id")
    if [[ "$state" == exited* && "$state" != "exited 0" ]]; then
      echo "migrate failed: $state"; docker compose logs migrate; exit 1
    fi
  fi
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
