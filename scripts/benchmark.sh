#!/usr/bin/env bash
# Gateway benchmark (PRD §12): setup through the real API → k6 (pinned image) per scenario →
# tests/performance/results/<date>-<sha>.json and a markdown summary on stdout.
#
# Needs the running, seeded stack (make up && make seed), Docker, Node >= 20 and jq.
# Latency is reported, never asserted; the exit code is non-zero only when a correctness
# threshold fails (wrong status codes, failed requests, wrong 429 count) or a step breaks.
#
# Environment (defaults in brackets):
#   BENCH_NETWORK   edge | host [edge]. edge: k6 joins the compose edge network and calls
#                   envoy:8080 directly; host: k6 calls 127.0.0.1:$GATEWAY_PORT like a local
#                   client (adds Docker's loopback port-forwarding hop). See tests/performance/README.md.
#   BENCH_RATE [200] BENCH_WARMUP [15s] BENCH_DURATION [60s]
#   BENCH_EXPERIMENT_RATE [1000] (0 disables the non-gating open_experiment run)
#   BENCH_TELEMETRY_STOP [1] (0 skips the telemetry-stopped run)
#   BENCH_RL_LIMIT [300] BENCH_RL_WINDOW [60] BENCH_RL_RATE [50] BENCH_RL_DURATION_S [20]
set -euo pipefail

cd "$(dirname "$0")/.."
ROOT=$(pwd)
PROJECT=${COMPOSE_PROJECT_NAME:-apishield}
K6_IMAGE=grafana/k6:2.4.0           # docs/VERSIONS.md
NETWORK=${BENCH_NETWORK:-edge}
RATE=${BENCH_RATE:-200}
WARMUP=${BENCH_WARMUP:-15s}
DURATION=${BENCH_DURATION:-60s}
EXPERIMENT_RATE=${BENCH_EXPERIMENT_RATE:-1000}
TELEMETRY_STOP=${BENCH_TELEMETRY_STOP:-1}
export BENCH_RL_LIMIT=${BENCH_RL_LIMIT:-300} BENCH_RL_WINDOW=${BENCH_RL_WINDOW:-60}
RL_RATE=${BENCH_RL_RATE:-50}
RL_DURATION_S=${BENCH_RL_DURATION_S:-20}
GATEWAY_PORT=${GATEWAY_PORT:-8080}

for tool in docker node jq curl; do command -v "$tool" >/dev/null || { echo "benchmark: $tool is required" >&2; exit 2; }; done
[[ "$RATE" =~ ^[0-9]+$ && "$RATE" -ge 1 ]] || { echo "BENCH_RATE must be a positive integer" >&2; exit 2; }

seconds() { local v=$1; case $v in *m) echo $(( ${v%m} * 60 ));; *s) echo "${v%s}";; *) echo "$v";; esac; }

sha=$(git rev-parse --short=12 HEAD 2>/dev/null || echo unknown)
run_id="$(date -u +%Y-%m-%dT%H%MZ)-$sha"
results_dir=tests/performance/results
raw_rel="$results_dir/raw/$run_id"
raw="$ROOT/$raw_rel"
mkdir -p "$raw"
started_at=$(date -u +%FT%TZ)

# ---- preflight: the stack is up and the gateway answers -------------------------------
curl -fsS "http://127.0.0.1:${DASHBOARD_PORT:-3000}/healthz" >/dev/null || { echo "benchmark: dashboard not healthy (make up)" >&2; exit 1; }
code=$(curl -sS -o /dev/null -w '%{http_code}' -H 'Host: localhost' "http://127.0.0.1:$GATEWAY_PORT/" || true)
[ "$code" = 404 ] || { echo "benchmark: gateway on 127.0.0.1:$GATEWAY_PORT answered $code, expected the generic 404" >&2; exit 1; }

case $NETWORK in
  edge)
    k6_net=(--network "${PROJECT}_edge"); gateway_url=http://envoy:8080
    network_note="k6 container on the compose edge network, calling envoy:8080 (no Docker port-forwarding hop)" ;;
  host)
    k6_net=(--network host); gateway_url="http://127.0.0.1:$GATEWAY_PORT"
    network_note="k6 on the host network, calling the published 127.0.0.1:$GATEWAY_PORT" ;;
  *) echo "BENCH_NETWORK must be edge or host" >&2; exit 2 ;;
esac

# ---- machine and version info ------------------------------------------------------------
if [ -r /proc/meminfo ]; then
  mem_mib=$(( $(awk '/^MemTotal:/ {print $2}' /proc/meminfo) / 1024 ))
  cpu_model=$(awk -F': ' '/^model name/ {print $2; exit}' /proc/cpuinfo)
else
  mem_mib=$(( $(sysctl -n hw.memsize) / 1024 / 1024 ))
  cpu_model=$(sysctl -n machdep.cpu.brand_string 2>/dev/null || echo unknown)
fi
cpus=$(getconf _NPROCESSORS_ONLN)
docker_version=$(docker version --format '{{.Server.Version}}')
compose_version=$(docker compose version --short)
docker pull -q "$K6_IMAGE" >/dev/null
k6_version=$(docker run --rm "$K6_IMAGE" version | head -1)
docker compose images > "$raw/compose-images.txt"

# ---- fixture through the real API ----------------------------------------------------------
node tests/performance/setup.mjs | tee "$raw/setup.txt"
state_file="$ROOT/tests/performance/.state/bench.json"
telemetry_stopped=0
cleanup() {
  if [ "$telemetry_stopped" = 1 ]; then docker compose start telemetry >/dev/null || true; fi
  node tests/performance/setup.mjs --teardown || echo "benchmark: key revocation failed; revoke the bench-* keys by hand" >&2
}
trap cleanup EXIT

runs_json="[]"
stats_pid=""
start_stats() { # file
  ( while :; do docker stats --no-stream --format '{{json .}}' >> "$1" 2>/dev/null || true; sleep 5; done ) &
  stats_pid=$!
}
stop_stats() { [ -n "$stats_pid" ] && kill "$stats_pid" 2>/dev/null; wait "$stats_pid" 2>/dev/null || true; stats_pid=""; }

run_k6() { # scenario gating(true|false) rate measure_seconds [extra -e args...]
  local scenario=$1 gating=$2 rate=$3 measure=$4; shift 4
  local nets=("${k6_net[@]}") url="$gateway_url" rc=0
  if [ "$scenario" = upstream_direct ]; then
    # Baseline: the same request straight to the upstream, over its internal network.
    nets=(--network "${PROJECT}_upstreams")
  fi
  echo "::group::k6 $scenario"
  start_stats "$raw/$scenario-stats.jsonl"
  docker run --rm --name "${PROJECT}-bench-k6" "${nets[@]}" \
    --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -v "$ROOT/tests/performance:/perf:ro" -v "$raw:/out" \
    "$K6_IMAGE" run --no-usage-report --quiet \
    --system-tags=status,scenario,method,expected_response \
    --out "json=/out/$scenario.json.gz" \
    -e SCENARIO="$scenario" -e GATEWAY_URL="$url" -e STATE_PATH=/perf/.state/bench.json \
    -e RATE="$RATE" -e WARMUP="$WARMUP" -e DURATION="$DURATION" "$@" \
    /perf/k6/gateway.js 2>&1 | tee "$raw/$scenario.txt" || rc=${PIPESTATUS[0]}
  stop_stats
  echo "$rc" > "$raw/$scenario.exit"
  echo "::endgroup::"
  echo "k6 $scenario exit code $rc"
  runs_json=$(jq -c --arg s "$scenario" --argjson g "$gating" --argjson r "$rate" --argjson m "$measure" \
    --argjson l "$BENCH_RL_LIMIT" --argjson w "$BENCH_RL_WINDOW" \
    '. + [{scenario: $s, gating: $g, rate: $r, measure_seconds: $m} + (if $s == "rate_limit" then {rl_limit: $l, rl_window_seconds: $w} else {} end)]' <<<"$runs_json")
}

measure_s=$(seconds "$DURATION")
run_k6 upstream_direct true "$RATE" "$measure_s"
run_k6 open true "$RATE" "$measure_s"
run_k6 api_key true "$RATE" "$measure_s"
run_k6 jwt true "$RATE" "$measure_s"
run_k6 rate_limit true "$RL_RATE" "$RL_DURATION_S" -e RL_RATE="$RL_RATE" -e RL_DURATION_S="$RL_DURATION_S"
if [ "$EXPERIMENT_RATE" -gt 0 ]; then
  run_k6 open_experiment false "$EXPERIMENT_RATE" 30 -e EXPERIMENT_RATE="$EXPERIMENT_RATE" -e EXPERIMENT_DURATION=30s
fi
if [ "$TELEMETRY_STOP" = 1 ]; then
  # Telemetry never blocks traffic (ADR-0017): with the receiver stopped every request must
  # still be answered 200. Log entries for these requests are lost by design (counted by Envoy).
  docker compose stop telemetry
  telemetry_stopped=1
  run_k6 open_telemetry_stopped true "$RATE" "$measure_s"
  docker compose start telemetry
  telemetry_stopped=0
  ./scripts/wait-healthy.sh 120
fi

jq -n \
  --arg run_id "$run_id" --arg commit "$(git rev-parse HEAD 2>/dev/null || echo unknown)" \
  --arg started "$started_at" --arg image "$K6_IMAGE" --arg k6v "$k6_version" \
  --arg network "$NETWORK" --arg note "$network_note" --arg raw "$raw_rel" \
  --argjson cpus "$cpus" --arg cpu_model "$cpu_model" --argjson mem "$mem_mib" \
  --arg os "$(uname -sr)" --arg dv "$docker_version" --arg cv "$compose_version" \
  --arg warmup "$WARMUP" --arg duration "$DURATION" --argjson runs "$runs_json" \
  '{run_id: $run_id, commit: $commit, started_at: $started, k6_image: $image, k6_version: $k6v,
    network: $network, network_note: $note, raw_dir: $raw,
    machine: {cpus: $cpus, cpu_model: $cpu_model, mem_total_mib: $mem, os: $os, docker_version: $dv, compose_version: $cv},
    load: {executor: "constant-arrival-rate", warmup: $warmup, duration: $duration, method: "GET", path_upstream: "/v1/items"},
    runs: $runs}' > "$raw/meta.json"

node tests/performance/summarize.mjs "$raw" "$results_dir/$run_id.json"
