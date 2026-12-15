#!/usr/bin/env bash
# Gateway smoke test: proves the Envoy side of GATEWAY_CONTRACT §12 (Phase 2),
# the data-plane side of §13 (Phase 3: policy service, Redis, jwt_authn via
# ECDS, rbac, cors, health checks, retries) and of §14 (Phase 4: access-log
# service, telemetry receiver, Postgres role, request ids, passthrough,
# observability listener) and of §16 (Phase 6: webhook signature verification)
# against a real Envoy v1.40.2, the real policy
# service, the real telemetry receiver, a real Redis and a real Postgres (no
# backend). Needs docker + compose v2, curl, python3, openssl, sha256sum. Run
# from anywhere:
#
#   gateway/envoy/ci/smoke.sh            # build, test, tear down
#   KEEP=1 gateway/envoy/ci/smoke.sh     # leave the stack up afterwards
#
# Lines starting "PASS" are hard assertions (script exits non-zero on the first
# failure). Lines starting "RESULT" record [CI] observations whose outcome the
# contract leaves open (§12 items 2 and 3, §13.13 items); copy them into the
# contract. Secrets (pepper, Redis passwords, RSA keys) are generated at runtime
# into a temp dir and never written to the repository.
set -euo pipefail

cd "$(dirname "$0")/../../.."
P=apishield-gwsmoke
F=gateway/envoy/ci/compose.smoke.yaml
FIX=gateway/envoy/ci/fixtures
PORT=${GATEWAY_PORT:-8080}
H=smoke.gateway.ci.localhost
GW="http://127.0.0.1:${PORT}"
EMPTY_V=e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855
SOCK=/var/run/apishield/envoy-admin.sock
WORK=$(mktemp -d)
chmod 0755 "$WORK"
BODY="$WORK/body"
CI=gateway/envoy/ci

# --- runtime secrets for the Phase 3 stack (GATEWAY_CONTRACT §13.5.2, §13.6.3)
PEPPER=$(openssl rand -hex 32)
WHKEY=$(openssl rand -hex 32)   # APISHIELD_WEBHOOK_SECRET_KEY (GATEWAY_CONTRACT §16.6)
POLICY_PW=$(openssl rand -hex 24)
MIN_PW=$(openssl rand -hex 24)
ADMIN_PW=$(openssl rand -hex 24)
shapw() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
# Exactly the §16.6 line for apishield_policy (amends §13.6.3). apishield_policy_min is the same
# line minus +hello +client|setinfo (PS-08 [CI]). smoke_admin plays Laravel's
# `runtime` connection that writes key records.
{
  echo "user default off"
  echo "user smoke_admin on #$(shapw "$ADMIN_PW") ~* &* +@all"
  echo "user apishield_policy on #$(shapw "$POLICY_PW") resetkeys %R~apikey:* %R~whsec:* ~rl:* resetchannels -@all +get +eval +evalsha +incr +pexpire +pttl +ping +hello +client|setinfo (~whreplay:* +set)"
  echo "user apishield_policy_min on #$(shapw "$MIN_PW") resetkeys %R~apikey:* %R~whsec:* ~rl:* resetchannels -@all +get +eval +evalsha +incr +pexpire +pttl +ping (~whreplay:* +set)"
} > "$WORK/redis.acl"
chmod 0644 "$WORK/redis.acl"
export SMOKE_PEPPER="$PEPPER" SMOKE_WEBHOOK_KEY="$WHKEY" SMOKE_POLICY_PASSWORD="$POLICY_PW" SMOKE_ADMIN_PASSWORD="$ADMIN_PW" SMOKE_REDIS_ACL="$WORK/redis.acl"
# --- Phase 4 (GATEWAY_CONTRACT §14.9, §14.11): Postgres superuser, the
# apishield_telemetry role, Grafana admin.
PG_PW=$(openssl rand -hex 24)
TEL_PW=$(openssl rand -hex 24)
GRAFANA_PW=$(openssl rand -hex 24)
export SMOKE_PG_PASSWORD="$PG_PW" SMOKE_TELEMETRY_PASSWORD="$TEL_PW" SMOKE_GRAFANA_PASSWORD="$GRAFANA_PW"

dc() { docker compose -f "$F" -p "$P" "$@"; }
pass() { echo "PASS  $*"; }
result() { echo "RESULT $*"; }
fail() {
  echo "FAIL  $*" >&2
  echo "--- last response body:" >&2; cat "$BODY" >&2 2>/dev/null || true; echo >&2
  echo "--- envoy logs:" >&2; dc logs --no-color --tail=150 envoy >&2 || true
  echo "--- policy logs:" >&2; dc logs --no-color --tail=60 policy >&2 || true
  echo "--- redis logs:" >&2; dc logs --no-color --tail=20 redis >&2 || true
  echo "--- telemetry logs:" >&2; dc logs --no-color --tail=60 telemetry >&2 || true
  echo "--- postgres logs:" >&2; dc logs --no-color --tail=20 postgres smoke-db-init >&2 || true
  exit 1
}
cleanup() {
  docker rm -f "${P}-noearly" "${P}-envoy6" >/dev/null 2>&1 || true
  if [[ "${KEEP:-0}" != 1 ]]; then dc --profile ipv6 --profile observability down -v --remove-orphans >/dev/null 2>&1 || true; fi
  rm -rf "$WORK"
}
trap cleanup EXIT

# admin PATH [curl args...]  — GET over the unix socket as uid 1000 (the horizon role)
admin() { local p=$1; shift; dc exec -T writer curl -sS --fail --max-time 2 --unix-socket "$SOCK" "$@" "http://envoy${p}"; }
# sv NAME_REGEX — value of one stat (text format; text readouts are quoted)
sv() { admin /stats -G --data-urlencode "filter=^$1\$" | awk -F': ' 'NR==1{gsub(/"/,"",$2); print $2}'; }
CDS='cluster_manager\.cds'
RDS='http\.apishield_http\.rds\.apishield_routes'
# req [curl args...] — request through the published port; prints status, body in $BODY
req() { curl -sS -o "$BODY" -w '%{http_code}' --max-time 5 "$@"; }
# js PYTHON_EXPR — evaluate against the JSON in $BODY as `d`; prints the value
js() { python3 -c "import json,sys; d=json.load(open('$BODY')); print($1)"; }
expect_status() { local want=$1; shift; local got; got=$(req "$@") || true; [[ "$got" == "$want" ]] || fail "$* -> $got, want $want"; }
wait_version() {
  local want=$1 i c r
  for i in $(seq 1 60); do
    c=$(sv "$CDS\.version_text" || true); r=$(sv "$RDS\.version_text" || true)
    [[ "$c" == "$want" && "$r" == "$want" ]] && return 0
    sleep 0.25
  done
  echo "cds version_text=$c rds version_text=$r" >&2
  return 1
}
# publish SRC NAME — atomic write exactly like GATEWAY_CONTRACT §1.1 (temp in same dir, then rename)
publish() {
  dc exec -T writer sh -ec "umask 022; d=/var/lib/apishield/envoy-config; t=\$d/.$2.tmp-ci; cat > \$t; mv -f \$t \$d/$2" < "$1"
}

echo "== build"
dc build --pull
IMG=apishield/envoy:local
PIMG=apishield/policy:local
docker build -q --target redistest -f infrastructure/docker/policy/Dockerfile -t apishield/policy-redistest:local gateway/policy >/dev/null
docker build -q --target pgtest -f infrastructure/docker/telemetry/Dockerfile -t apishield/telemetry-pgtest:local gateway/telemetry >/dev/null
# Variants of the bootstrap started with `docker run` outside the compose
# networks cannot bind the §14.2.4 observability address (172.30.9.2), which
# only the compose `observability` network provides; they drop that listener.
python3 - "$PWD/gateway/envoy/bootstrap.json" "$WORK/bootstrap-noobs.json" <<'PY'
import json, sys
b = json.load(open(sys.argv[1]))
ls = b["static_resources"]["listeners"]
assert [l["name"] for l in ls] == ["apishield_http", "apishield_observability"], [l["name"] for l in ls]
b["static_resources"]["listeners"] = ls[:1]
json.dump(b, open(sys.argv[2], "w"), indent=2)
PY
chmod 0644 "$WORK/bootstrap-noobs.json"

echo "== 0. static validation of the bootstrap with the §6.1 empty files"
docker run --rm --entrypoint /usr/local/bin/envoy \
  -v "$PWD/gateway/envoy/empty:/var/lib/apishield/envoy-config:ro" \
  "$IMG" --mode validate -c /etc/apishield/envoy/bootstrap.json \
  || fail "envoy --mode validate rejected bootstrap.json"
pass "bootstrap.json validates (--mode validate)"
[[ "$(docker image inspect -f '{{.Config.User}}' "$IMG")" == "65532:65532" ]] || fail "image USER is not 65532:65532"
pass "image runs as 65532:65532"

echo "== §12 item 2b. Envoy behaviour with cds.json/rds.json MISSING (launcher bypassed)"
set +e
timeout 25 docker run --rm --entrypoint /usr/local/bin/envoy --tmpfs /var/lib/apishield/envoy-config \
  -v "$WORK/bootstrap-noobs.json:/ci/bootstrap.json:ro" "$IMG" -c /ci/bootstrap.json >"$WORK/missing.log" 2>&1
rc=$?
set -e
if [[ $rc == 124 ]]; then result "item2-missing-files: Envoy KEPT RUNNING with missing files (timeout)";
else result "item2-missing-files: Envoy exited rc=$rc; last log line: $(grep -v '^\s*$' "$WORK/missing.log" | tail -1)"; fi

echo "== up (smoke-init seeds the §6.1 empty files; envoy healthcheck = probe -> admin socket /ready)"
dc up -d --wait --wait-timeout 120 || fail "stack did not become healthy"
pass "§12 item 2: Envoy boots and is /ready on the §6.1 empty files"

echo "== admin socket and volume permissions"
perm=$(dc exec -T writer stat -c '%u:%g %a' /var/run/apishield "$SOCK")
echo "$perm"
[[ "$(sed -n 1p <<<"$perm")" == "65532:65532 755" ]] || fail "envoy-admin dir owner/mode: $perm (copy-up did not apply; see COMPOSE_INTEGRATION.md fallback)"
[[ "$(sed -n 2p <<<"$perm" | cut -d' ' -f2)" == "666" ]] || fail "socket mode is not 0666: $perm"
pass "envoy-admin dir 65532 0755, socket 0666, reachable by uid 1000"
admin /server_info > "$BODY"
[[ "$(js "d['node']['id']+' '+d['node']['cluster']+' '+d['state']")" == "apishield-gateway-1 apishield-gateway LIVE" ]] \
  || fail "server_info node/state"
pass "server_info: node id/cluster from env, state LIVE"
[[ "$(sv "$CDS\.version_text")" == "$EMPTY_V" && "$(sv "$RDS\.version_text")" == "$EMPTY_V" ]] || fail "empty version_text"
pass "version_text = empty composition digest for CDS and RDS"

echo "== §12 item 3. version_text in /stats?format=json"
admin /stats -G --data-urlencode "format=json" --data-urlencode "filter=^($CDS|$RDS)\.version_text\$" > "$BODY"
result "item3-version_text-in-json: $(python3 -c "import json; d=json.load(open('$BODY')); print('present' if any('version_text' in s.get('name','') for s in d.get('stats',[])) else 'ABSENT: use text format fallback')")"

echo "== stats names (§7.1)"
admin /stats -G --data-urlencode "filter=^($CDS|$RDS)\.(update_attempt|update_success|update_rejected|update_failure|version_text)\$" > "$BODY"
cat "$BODY"
[[ $(wc -l < "$BODY") -eq 10 ]] || fail "expected 10 subscription stats"
pass "all 10 subscription stat names exist"

echo "== unknown Host -> generic local 404 (T-WEB-09, GW-HDR-06, GW-LEAK-01)"
for host in localhost 127.0.0.1 "localhost:8080"; do
  code=$(curl -sS -D "$WORK/hdr" -o "$BODY" -w '%{http_code}' -H "Host: $host" "$GW/v1/echo")
  [[ "$code" == 404 ]] || fail "Host $host -> $code"
  [[ "$(js "d['error']['code']+' '+str(d['error']['status'])")" == "gateway_error 404" ]] || fail "local reply body"
  grep -qi '^content-type: application/json' "$WORK/hdr" || fail "local reply content-type (§12 item 5)"
  grep -qi '^server: apishield' "$WORK/hdr" || fail "server header"
done
pass "Host localhost/127.0.0.1 -> local 404 JSON, content-type application/json, server: apishield"

echo "== §12 item 1. inotify move detection across the shared volume"
a0=$(sv "$RDS\.update_attempt")
publish "$FIX/cds-v1.json" cds.json
wait_version_cds() { local i; for i in $(seq 1 60); do [[ "$(sv "$CDS\.version_text")" == "$1" ]] && return 0; sleep 0.25; done; return 1; }
wait_version_cds ci-v1 || fail "CDS move not observed within 15 s (inotify? fallback: poll_interval)"
publish "$FIX/rds-v1.json" rds.json
wait_version ci-v1 || fail "RDS move not observed within 15 s (inotify? fallback: poll_interval)"
[[ "$(sv "$RDS\.update_attempt")" -gt "$a0" ]] || fail "update_attempt did not increase"
pass "renames on the named volume reload CDS then RDS (version_text ci-v1)"

admin /config_dump -G --data-urlencode resource=dynamic_route_configs > "$BODY"
[[ "$(js "[c['version_info'] for c in d['configs'] if c['route_config']['name']=='apishield_routes'][0]")" == ci-v1 ]] \
  || fail "config_dump dynamic_route_configs version_info"
admin /config_dump -G --data-urlencode resource=dynamic_active_clusters --data-urlencode mask=cluster.name > "$BODY"
[[ "$(js "','.join(sorted(c['cluster']['name'] for c in d['configs']))")" == \
   "svc_000000000000700080000000000000b1,svc_000000000000700080000000000000b2,svc_000000000000700080000000000000b3" ]] \
  || fail "config_dump active cluster names"
pass "config_dump shows our version_info (routes) and cluster names"

echo "== routing and rewrites (§12 item 4)"
expect_status 200 -H "Host: $H" "$GW/api/echo"
[[ "$(js "d['path']")" == /v1/echo ]] || fail "prefix_rewrite with path_separated_prefix: path=$(js "d['path']")"
expect_status 404 -H "Host: $H" "$GW/api"
[[ "$(js "d.get('mode')")" == rest ]] || fail "/api should reach upstream as /v1 (upstream 404)"
expect_status 404 -H "Host: $H" "$GW/apiv2/echo"
[[ "$(js "d['error']['code']")" == gateway_error ]] || fail "/apiv2 must not match /api"
pass "prefix_rewrite honoured with path_separated_prefix (/api/echo->/v1/echo, /api->/v1, /apiv2 no match)"
expect_status 200 -H "Host: $H" "$GW/root/v1/echo"
[[ "$(js "d['path']")" == /v1/echo ]] || fail "regex_rewrite /root/v1/echo -> $(js "d['path']")"
expect_status 200 -H "Host: $H" "$GW/root/healthz"
pass "regex_rewrite ^/root/? -> / works"

echo "== path normalization (T-GW-03)"
expect_status 400 --path-as-is -H "Host: $H" "$GW/api%2Fecho"
expect_status 400 --path-as-is -H "Host: $H" "$GW/api%2fecho"
expect_status 400 --path-as-is -H "Host: $H" "$GW/api%5Cecho"
pass "escaped slashes %2F %2f %5C -> 400"
expect_status 200 --path-as-is -H "Host: $H" "$GW/api/x/../echo"
[[ "$(js "d['path']")" == /v1/echo ]] || fail "dot-segment normalization"
expect_status 200 --path-as-is -H "Host: $H" "$GW//api//echo"
[[ "$(js "d['path']")" == /v1/echo ]] || fail "merge_slashes"
pass "dot segments and duplicate slashes normalized before routing"

echo "== header stripping / request id (T-GW-01, GW-HDR-03, GW-HDR-07)"
expect_status 200 -H "Host: $H" -H 'X-APIShield-Consumer-Id: forged' -H 'x-apishield-tenant: forged' \
  -H 'X-Envoy-Retry-On: 5xx' -H 'x-envoy-upstream-rq-timeout-ms: 1' -H 'x-request-id: client-supplied' \
  -H 'Authorization: Bearer t' "$GW/api/echo"
echo "upstream saw reserved header names: $(js "d['reserved_header_names']")"
for n in x-apishield-consumer-id x-apishield-tenant x-envoy-retry-on x-envoy-upstream-rq-timeout-ms; do
  [[ "$(js "'$n' in d['reserved_header_names']")" == False ]] || fail "client header $n reached upstream"
done
[[ "$(js "d['headers'].get('x-request-id')")" != client-supplied ]] || fail "client x-request-id preserved"
[[ "$(js "d['authorization_present']")" == True ]] || fail "authorization should pass through in Phase 2"
pass "client x-apishield-*/x-envoy-* stripped; x-request-id regenerated"
result "item5-suppress_envoy_headers: Envoy-added x-envoy-* names seen upstream = $(js "[n for n in d['reserved_header_names']]") (expect [])"
# Phase 5: Envoy's own x-envoy-external-address (set by the HCM for edge requests, which
# suppress_envoy_headers does not cover) is removed by the apishield.strip_envoy_headers filter.
[[ "$(js "d['reserved_header_names']")" == "[]" ]] || fail "x-apishield-*/x-envoy-* headers reached the upstream: $(js "d['reserved_header_names']")"
pass "no x-apishield-* or x-envoy-* header reaches the upstream (incl. Envoy's own x-envoy-external-address)"

echo "== limits (GW-HDR-09, T-GW-06, §12 item 5)"
expect_status 400 -H "Host: $H" -H 'x_bad: 1' "$GW/api/echo"
pass "header with underscore -> 400"
big=$(python3 -c "print('a'*33000)")
expect_status 431 -H "Host: $H" -H "x-big: $big" "$GW/api/echo"
pass "headers > 32 KiB -> 431"
hargs=(); for i in $(seq 1 101); do hargs+=(-H "x-h$i: 1"); done
expect_status 431 -H "Host: $H" "${hargs[@]}" "$GW/api/echo"
pass "more than max_headers_count (100) headers -> 431"

echo "== strip_matching_host_port with the 127.0.0.1:${PORT}->8080 mapping (§12 item 8)"
expect_status 200 -H "Host: strip.gateway.ci.localhost:8080" "$GW/v1/echo"
expect_status 404 -H "Host: strip.gateway.ci.localhost:9999" "$GW/v1/echo"
expect_status 200 -H "Host: SMOKE.Gateway.CI.localhost" "$GW/api/echo"
pass "matching :8080 stripped, other ports not, domains case-insensitive"

echo "== weighted cluster, graphql, webhook through the gateway"
seen=""
for i in $(seq 1 20); do req -H "Host: $H" "$GW/api/echo" >/dev/null; seen+="$(js "d['instance']") "; done
[[ "$seen" == *rest-a* && "$seen" == *rest-b* ]] || fail "both rest-a and rest-b expected: $seen"
pass "round robin over rest-a and rest-b"
expect_status 200 -H "Host: $H" -H 'Content-Type: application/json' --data '{"query":"{ __typename }"}' "$GW/graphql"
[[ "$(js "d['data']['__typename']")" == Query ]] || fail "graphql"
pass "graphql POST passthrough"
head -c 4096 /dev/urandom > "$WORK/payload"
want=$(sha256sum "$WORK/payload" | cut -d' ' -f1)
expect_status 202 -H "Host: $H" -H 'Content-Type: application/octet-stream' --data-binary "@$WORK/payload" "$GW/hooks/github"
[[ "$(js "d['sha256']")" == "$want" ]] || fail "webhook body not byte-exact"
expect_status 200 -H "Host: $H" "$GW/hooks/_receipts"
expect_status 404 -H "Host: $H" -X PUT "$GW/hooks/github"
pass "webhook raw body byte-exact (sha256), method matcher enforced"

echo "== access log: no stdout access log any more (§14.2.2 replaces it with the gRPC ALS), no query strings"
expect_status 200 -H "Host: $H" "$GW/api/echo?secret=s3cr3t-q"
sleep 1.5
logs=$(dc logs --no-color --no-log-prefix envoy)
! grep -q 's3cr3t-q' <<<"$logs" || fail "query string reached Envoy's stdout"
! grep -qE '^\{.*"(request_id|authority|duration_ms)"' <<<"$logs" || fail "a JSON access-log line is still written to Envoy's stdout"
pass "Envoy stdout carries no access-log JSON and no query string (entries go only to the telemetry ALS)"

echo "== §12 item 1 again: a second move (v2) is picked up"
publish "$FIX/cds-v2.json" cds.json
wait_version_cds ci-v2 || fail "cds v2 not observed"
publish "$FIX/rds-v2.json" rds.json
wait_version ci-v2 || fail "rds v2 not observed"
expect_status 200 -H "Host: $H" "$GW/v2api/echo"
pass "v2 applied via rename; new route live"

echo "== §12 item 7. deliberately invalid RDS / CDS are rejections, not crashes"
r0=$(sv "$RDS\.update_rejected")
publish "$FIX/rds-invalid-regex.json" rds.json
for i in $(seq 1 60); do [[ "$(sv "$RDS\.update_rejected")" -gt "$r0" ]] && break; sleep 0.25; done
[[ "$(sv "$RDS\.update_rejected")" -gt "$r0" ]] || fail "rds_invalid_regex not counted as update_rejected"
[[ "$(sv "$RDS\.version_text")" == ci-v2 ]] || fail "rds version_text changed after rejection"
expect_status 200 -H "Host: $H" "$GW/api/echo"
pass "rds_invalid_regex -> update_rejected+1, version_text unchanged, still serving"
publish "$FIX/rds-v2.json" rds.json
c0=$(sv "$CDS\.update_rejected")
publish "$FIX/cds-invalid-cluster.json" cds.json
for i in $(seq 1 60); do [[ "$(sv "$CDS\.update_rejected")" -gt "$c0" ]] && break; sleep 0.25; done
[[ "$(sv "$CDS\.update_rejected")" -gt "$c0" ]] || fail "cds_invalid_cluster not counted as update_rejected"
[[ "$(sv "$CDS\.version_text")" == ci-v2 ]] || fail "cds version_text changed after rejection"
expect_status 200 -H "Host: $H" "$GW/api/echo"
pass "cds_invalid_cluster -> update_rejected+1, version_text unchanged, still serving"
publish "$FIX/cds-v2.json" cds.json
[[ -z "$(dc ps --status exited -q envoy)" ]] || fail "envoy exited"

echo "== restart: stale socket path reused, config reloaded from disk (OUT-ENVOY-02 shape)"
dc restart envoy
dc up -d --wait --wait-timeout 60 envoy || fail "envoy not healthy after restart"
wait_version ci-v2 || fail "after restart, version_text != ci-v2"
expect_status 200 -H "Host: $H" "$GW/v2api/echo"
pass "restart reuses the socket path and reloads the files on disk"

echo "== §12 item 6. external x-envoy-* ignored even WITHOUT early header removal"
python3 - "$WORK/bootstrap-noobs.json" "$WORK/bootstrap-noearly.json" <<'PY'
import json, sys
b = json.load(open(sys.argv[1]))
hcm = b["static_resources"]["listeners"][0]["filter_chains"][0]["filters"][0]["typed_config"]
del hcm["early_header_mutation_extensions"]
# Also drop the Phase 5 late x-envoy-* strip, so this variant still proves what the HCM itself
# does with external x-envoy-* control headers.
hcm["http_filters"] = [f for f in hcm["http_filters"] if f["name"] != "apishield.strip_envoy_headers"]
json.dump(b, open(sys.argv[2], "w"), indent=2)
PY
chmod 0644 "$WORK/bootstrap-noearly.json"
docker run -d --rm --name "${P}-noearly" --network "${P}_edge" --read-only --cap-drop ALL \
  --tmpfs /var/run/apishield:uid=65532,gid=65532,mode=0755 \
  -v "${P}_envoy-config:/var/lib/apishield/envoy-config:ro" \
  -v "$WORK/bootstrap-noearly.json:/ci/bootstrap.json:ro" -e ENVOY_BOOTSTRAP=/ci/bootstrap.json \
  "$IMG" >/dev/null
docker network connect "${P}_upstreams" "${P}-noearly"
ok=0
for i in $(seq 1 40); do
  if dc exec -T writer curl -sS -o /dev/null -w '%{http_code}' -H "Host: $H" "http://${P}-noearly:8080/healthz" 2>/dev/null | grep -q 200; then ok=1; break; fi
  sleep 0.5
done
[[ $ok == 1 ]] || fail "no-early-mutation Envoy did not come up"
code=$(dc exec -T writer curl -sS -o /tmp/b -w '%{http_code}' -H "Host: $H" \
  -H 'x-envoy-upstream-rq-timeout-ms: 1' -H 'x-envoy-retry-on: 5xx' "http://${P}-noearly:8080/api/delay/300")
[[ "$code" == 200 ]] || fail "external x-envoy-upstream-rq-timeout-ms took effect (got $code)"
pass "external x-envoy-upstream-rq-timeout-ms has no effect without early removal (GW-HDR-03)"
result "item6-names-seen-upstream-without-early-removal: $(dc exec -T writer sh -c "curl -sS -H 'Host: $H' -H 'x-envoy-retry-on: 5xx' -H 'x-apishield-tenant: f' http://${P}-noearly:8080/api/echo" | python3 -c 'import json,sys; print(json.load(sys.stdin)["reserved_header_names"])')"

# ============================================================================
# Phase 3 (GATEWAY_CONTRACT §13): same stack, same helpers.
# ============================================================================
# shellcheck source=gateway/envoy/ci/smoke-p3.sh
source "$CI/smoke-p3.sh"

# ============================================================================
# Phase 4 (GATEWAY_CONTRACT §14): telemetry, request ids, passthrough,
# observability. Same stack, same helpers.
# ============================================================================
# shellcheck source=gateway/envoy/ci/smoke-p4.sh
source "$CI/smoke-p4.sh"

# ============================================================================
# Phase 5 (hardening): request-body cap, request timeouts, no x-envoy-*
# upstream. Same stack, same helpers (needs the Phase 4 environment P4).
# ============================================================================
# shellcheck source=gateway/envoy/ci/smoke-p5.sh
source "$CI/smoke-p5.sh"

# ============================================================================
# Phase 6 module 1 (GATEWAY_CONTRACT §16): webhook signature verification.
# Same stack, same helpers; runs last (WH-08 stops and restarts Redis).
# ============================================================================
# shellcheck source=gateway/envoy/ci/smoke-p6.sh
source "$CI/smoke-p6.sh"

echo
echo "ALL GATEWAY SMOKE CHECKS PASSED"
