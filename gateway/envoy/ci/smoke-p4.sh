# shellcheck shell=bash
# Phase 4 gateway smoke (GATEWAY_CONTRACT §14.14 checks 1-21, §14.15 [CI]
# checklist). Sourced by smoke.sh after the Phase 2 and Phase 3 checks, on the
# same running stack and with the same helpers (dc, admin, sv, publish,
# wait_version, wait_version_cds, pass, result, fail; from smoke-p3.sh: L, tok,
# newkey, cid, reqh, want, hdr, compdigest).
#
# The stand-alone smoke stack has no backend, so this script plays its part:
# it publishes a smoke environment P4 itself, and creates the Postgres side
# with gateway/telemetry/testdata/schema.sql (DOMAIN_MODEL §7 tables + minimal
# routes/users/api_keys/audit_logs) and the exact §14.9 role SQL
# (smoke-db-init). Every [CI] item of §14.15 prints a "RESULT p4-ci-<n>-…" line.
#
# Item ids refer to docs/TEST_MATRIX.md (TEL-*, GW-FWD-*).

H4=smoke4.gateway.ci.localhost
ENV_P4=01938f4e-1a00-7000-8000-00000000a0f4
P4CANARY=CANARY7f3a
OBS=http://172.30.9.2:9902
DB=apishield_smoke

L4() { python3 "$CI/p4lib.py" "$@"; }
R4() { L4 rid "$1"; }
# q SQL — one psql query as the superuser inside the postgres container; unaligned, tuples only
q() { dc exec -T postgres psql -X -v ON_ERROR_STOP=1 -U postgres -d "$DB" -At -c "$1"; }
# tm — fetch /telemetry/metrics through the observability listener into $WORK/tm
tm() { dc exec -T obs-client curl -sS --fail --max-time 3 "$OBS/telemetry/metrics" > "$WORK/tm"; }
# tv NAME — one sample value from $WORK/tm (NAME may include a {label} set)
tv() { awk -v n="apishield_telemetry_$1" '$1 == n { print $2; f=1 } END { if (!f) print "MISSING" }' "$WORK/tm"; }
dropped_all() { echo $(( $(tv 'entries_dropped_total{reason="queue_full"}') + $(tv 'entries_dropped_total{reason="db_error"}') + $(tv 'entries_dropped_total{reason="commit_unknown"}') )); }
# tel_settle MIN_RECEIVED — wait (<= 60 s) until the receiver has received at
# least MIN_RECEIVED entries in total, its queue is empty and every received
# entry is accounted for (§14.3 invariant with nothing queued or in flight).
tel_settle() {
  local want=$1 i r acc
  for i in $(seq 1 240); do
    if tm 2>/dev/null; then
      r=$(tv entries_received_total)
      acc=$(( $(tv entries_written_total) + $(tv entries_unattributed_total) + $(tv entries_invalid_total) + $(dropped_all) ))
      if [[ "$r" -ge "$want" && "$(tv queue_depth)" == 0 && "$acc" == "$r" ]]; then return 0; fi
    fi
    sleep 0.25
  done
  echo "telemetry did not settle: $(tr '\n' ' ' < "$WORK/tm")" >&2
  return 1
}
received() { if tm 2>/dev/null; then tv entries_received_total; else echo 0; fi; }
# rows_for REQUEST_ID — number of request_logs rows with that request id
rows_for() { q "SELECT count(*) FROM request_logs WHERE request_id = '$1'"; }
row_json() { q "SELECT row_to_json(r) FROM request_logs r WHERE request_id = '$1'"; }
rj() { python3 -c "import json,sys; print(json.loads(sys.argv[1])$2)" "$1"; }
# one HOST PATH [curl args] — a request whose access-log entry we wait for:
# prints the status ("no-entry" if the receiver never saw it; callers compare
# the status, because `fail` cannot stop the script from inside $(…)); body in
# $BODY, headers in $WORK/hdr, request id in $WORK/rid
one() {
  local r0 c; r0=$(received)
  c=$(reqh "$@") || true
  hdr x-request-id > "$WORK/rid"
  tel_settle $((r0 + 1)) || { echo "no-entry($c)"; return 0; }
  echo "$c"
}
rid() { cat "$WORK/rid"; }
envoy_started() { docker inspect -f '{{.State.StartedAt}}' "$(dc ps -q envoy)"; }

echo
echo "################ Phase 4 (GATEWAY_CONTRACT §14) ################"

echo "== P4 setup: smoke environment P4 (published like the reconciler would) and its routes rows"
L4 fragment "$WORK/frag-p4.json"
VALL4=$(compdigest "$ENV_X" "$FX" "$ENV_S" "$WORK/frag-s.json" "$ENV_B" "$WORK/frag-b.json" "$ENV_P4" "$WORK/frag-p4.json")
mkdir -p "$WORK/all4"
L compose "$FX" "$WORK/frag-s.json" "$WORK/frag-b.json" "$WORK/frag-p4.json" "$WORK/all4" "$VALL4"
q "$(L4 routes_sql)" >/dev/null || fail "could not insert the P4 routes rows"
[[ "$(q "SELECT count(*) FROM routes WHERE environment_id = '$ENV_P4'")" == 8 ]] || fail "P4 routes rows"
publish "$WORK/all4/cds.json" cds.json
wait_version_cds "$VALL4" || fail "P4 CDS not accepted"
LJ=$(ecds config_reload)
publish "$WORK/all4/jwt.json" jwt.json
for i in $(seq 1 60); do [[ "$(ecds config_reload)" -gt "$LJ" ]] && break; sleep 0.25; done
publish "$WORK/all4/rds.json" rds.json
wait_version "$VALL4" || fail "P4 RDS not accepted"
want 200 "$H4" /v1/echo
pass "P4 composition $VALL4 applied (§13.3 order); 8 attributable P4 routes in routes, /p4/unknown deliberately absent"

# ---------------------------------------------------------------- check 1
echo "== check 1: §14.2 bootstrap — Envoy ready, no stdout access log, observability listener on 172.30.9.2:9902"
admin /ready >/dev/null || fail "Envoy /ready"
admin /listeners > "$BODY"
grep -q '^apishield_observability::172.30.9.2:9902$' "$BODY" || fail "observability listener: $(tr '\n' ' ' < "$BODY")"
dc exec -T obs-client curl -sS --fail --max-time 3 -o /dev/null "$OBS/telemetry/metrics" || fail "172.30.9.2:9902 not reachable from the observability network"
logs=$(dc logs --no-color --no-log-prefix envoy)
! grep -qE '^\{.*"(request_id|authority|duration_ms)"' <<<"$logs" || fail "access-log JSON on Envoy stdout"
pass "check 1: Envoy /ready 200 with the §14.2 bootstrap; listeners include apishield_observability::172.30.9.2:9902 (reachable from 172.30.9.5); no access-log JSON on stdout"
result "p4-ci-5-fixed-address-listener: Envoy bound 172.30.9.2:9902 on the compose observability network (subnet 172.30.9.0/24) and serves it; $(grep -c . "$BODY") listeners: $(tr '\n' ' ' < "$BODY")"

# ---------------------------------------------------------------- check 2
echo "== check 2: telemetry has no TCP/UDP listener and is attached only to db"
TC=$(dc ps -q telemetry)
docker run --rm --user 65532:65532 --network "container:$TC" --pid "container:$TC" golang:1.27.4-trixie \
  sh -c 'for f in tcp tcp6 udp udp6; do sed "1d;s/^/$f /" /proc/net/$f; done; echo FD; ls -l /proc/1/fd' > "$WORK/tnet" \
  || fail "check 2: could not inspect the telemetry netns"
python3 - "$WORK/tnet" <<'PY' > "$WORK/tel02" || fail "check 2: $(cat "$WORK/tel02")"
import re, sys
net, fd = open(sys.argv[1]).read().split("FD\n", 1)
own = set(re.findall(r"socket:\[(\d+)\]", fd))
if not own:
    print("no sockets visible in /proc/1/fd (wrong pid namespace?)"); sys.exit(1)
listen, mine = [], []
for l in net.splitlines():
    f = l.split()
    kind, local, st, inode = f[0], f[2], f[4], f[10]
    if (kind.startswith("tcp") and st == "0A") or (kind.startswith("udp") and st == "07"):
        listen.append(kind + " " + local)
        if inode in own:
            mine.append(kind + " " + local)
others = [x for x in listen if not x.split()[1].startswith("0B00007F:")]
if mine or others:
    print("telemetry-owned listeners", mine, "non-Docker-DNS listeners", others); sys.exit(1)
print("netns listeners=%s (Docker DNS only); receiver sockets=%d, none listening on TCP/UDP" % (listen, len(own)))
PY
nets=$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$TC")
[[ "$nets" == "${P}_db " ]] || fail "telemetry networks: $nets"
pass "check 2: no TCP/UDP listener in the telemetry netns (/proc/net/{tcp,tcp6,udp,udp6} + the receiver's own fds); networks = db only"
result "tel-no-tcp-listener: $(cat "$WORK/tel02") (method: /proc/net in the container netns, as PS-03; apishield-probe has no tcp-listeners subcommand)"

# ---------------------------------------------------------------- check 3
echo "== check 3: telemetry-socket mounted only by telemetry (rw) and envoy (ro); Envoy's mount refuses writes"
mounts=$(for c in $(dc ps -aq); do docker inspect -f '{{.Name}} {{range .Mounts}}{{if eq .Name "'"${P}"'_telemetry-socket"}}rw={{.RW}}{{end}}{{end}}' "$c"; done | grep 'rw=' | sort)
[[ "$mounts" == "/${P}-envoy-1 rw=false"$'\n'"/${P}-telemetry-1 rw=true" ]] || fail "telemetry-socket mounts: $mounts"
sockperm=$(docker run --rm -v "${P}_telemetry-socket:/v:ro" golang:1.27.4-trixie stat -c '%n %u:%g %a' /v /v/als.sock /v/metrics.sock)
[[ "$sockperm" == $'/v 65532:65532 755\n/v/als.sock 65532:65532 666\n/v/metrics.sock 65532:65532 666' ]] || fail "telemetry-socket owner/mode: $sockperm"
set +e
werr=$(docker run --rm --volumes-from "$(dc ps -q envoy)" --user 65532:65532 golang:1.27.4-trixie \
  sh -c 'touch /var/run/apishield-telemetry/written-by-envoy' 2>&1); wrc=$?
set -e
[[ $wrc != 0 && "$werr" == *"Read-only file system"* ]] || fail "write through Envoy's telemetry-socket mount: rc=$wrc $werr"
pass "check 3: only envoy (ro) + telemetry (rw) mount telemetry-socket; dir 65532 0755 (copy-up), als.sock/metrics.sock 0666; a write with Envoy's mounts (--volumes-from) fails: Read-only file system"

# --------------------------------------------------------------- check 19
echo "== check 19 / TEL-21: observability listener serves exactly two read-only paths"
oc() { dc exec -T obs-client curl -sS --max-time 5 -o /tmp/o -w '%{http_code}' "$@" || true; }
c=$(oc "$OBS/stats/prometheus"); dc exec -T obs-client cat /tmp/o > "$WORK/envoy.prom"
[[ "$c" == 200 ]] && grep -q '^envoy_cluster_upstream_rq_total{' "$WORK/envoy.prom" || fail "GET /stats/prometheus -> $c"
c=$(oc "$OBS/stats/prometheus?filter=cluster_manager"); [[ "$c" == 200 ]] || fail "GET /stats/prometheus?filter= -> $c"
c=$(oc "$OBS/telemetry/metrics"); dc exec -T obs-client cat /tmp/o > "$WORK/tel.prom"
[[ "$c" == 200 ]] && grep -q '^apishield_telemetry_entries_received_total ' "$WORK/tel.prom" || fail "GET /telemetry/metrics -> $c"
EST4=$(envoy_started)
for spec in "POST /stats/prometheus" "GET /config_dump" "GET /clusters" "POST /quitquitquit" "POST /healthcheck/fail" "POST /runtime_modify?x=1" "POST /telemetry/metrics" "GET /telemetry/metrics/x" "GET /"; do
  c=$(oc -X "${spec%% *}" "$OBS${spec#* }"); [[ "$c" == 404 ]] || fail "observability listener: $spec -> $c (want 404)"
done
sleep 1
admin /ready >/dev/null || fail "Envoy not ready after POST /quitquitquit through the observability listener"
[[ "$(envoy_started)" == "$EST4" ]] || fail "Envoy restarted"
for from in client-up writer; do
  for url in "$OBS/stats/prometheus" "http://envoy:9902/stats/prometheus"; do
    set +e; dc exec -T "$from" curl -sS --max-time 3 -o /dev/null "$url" >/dev/null 2>&1; rc=$?; set -e
    [[ $rc != 0 ]] || fail "$from reached $url"
  done
done
pass "check 19: from observability GET /stats/prometheus (+?filter) and GET /telemetry/metrics -> 200; POST /stats/prometheus, /config_dump, /clusters, POST /quitquitquit, /healthcheck/fail, /runtime_modify, other paths -> 404, Envoy still up (same StartedAt); from upstreams and edge 172.30.9.2:9902 and envoy:9902 do not connect"
result "p4-ci-6-admin-pipe-proxy: GET /stats/prometheus through the observability listener -> apishield_admin pipe returned $(L4 promseries "$WORK/envoy.prom") samples; admin mutations 404"

# ----------------------------------------------------------- check 4 (TEL-11)
echo "== check 4 / TEL-11 / TEL-01: one request -> exactly one request_logs row, request ids equal"
c=$(one "$H4" /v1/echo -H "X-Request-Id: client-supplied-p4")
[[ "$c" == 200 ]] || fail "check 4 request -> $c"
RID4=$(rid); UP_RID=$(js "d['headers'].get('x-request-id')")
[[ "$RID4" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || fail "response x-request-id '$RID4'"
[[ "$RID4" == "$UP_RID" ]] || fail "response x-request-id $RID4 != upstream x-request-id $UP_RID"
[[ "$(rows_for "$RID4")" == 1 ]] || fail "rows for $RID4: $(rows_for "$RID4")"
row=$(row_json "$RID4")
[[ "$(rj "$row" "['route_id']")" == "$(R4 2)" && "$(rj "$row" "['environment_id']")" == "$ENV_P4" && "$(rj "$row" "['method']")" == GET && "$(rj "$row" "['status']")" == 200 && "$(rj "$row" "['path']")" == /v1/echo ]] \
  || fail "row fields: $row"
pass "check 4: exactly one row; request_id = response x-request-id = upstream x-request-id ($RID4; client value replaced); route/env/method/status/path mapped"
result "tel-11-row-sample: $row"

# ----------------------------------------------------------- check 5 (TEL-02)
echo "== check 5 / TEL-02: query string cut; canary absent"
c=$(one "$H4" "/v1/echo?api_key=${P4CANARY}-query&q=1"); [[ "$c" == 200 ]] || fail "check 5 -> $c"
row=$(row_json "$(rid)")
[[ "$(rj "$row" "['path']")" == /v1/echo && "$(rj "$row" "['has_query']")" == True ]] || fail "check 5 row: $row"
[[ "$row" != *"$P4CANARY"* ]] || fail "canary in the row: $row"
pass "check 5: row path=/v1/echo, has_query=true, no canary in the row (whole-run table/log scan below)"

# ------------------------------------------------------ check 6 (TEL-02/03)
echo "== check 6 / TEL-02 / TEL-03: credential headers and body never stored"
CJWT=$(L4 canary_jwt); echo "$CJWT" >> "$SECRETS"
c=$(one "$H4" /v1/echo -X POST -H "Authorization: Bearer $CJWT" -H "Cookie: s=${P4CANARY}-cookie" \
  -H "X-API-Key: ${P4CANARY}-key" -H "Content-Type: text/plain" -H "User-Agent: smoke-p4-agent" --data "${P4CANARY}-body")
[[ "$c" == 200 && "$(js "d['body_bytes']")" == 15 ]] || fail "check 6 -> $c"
row=$(row_json "$(rid)")
[[ "$row" != *"$P4CANARY"* && "$(rj "$row" "['user_agent']")" == smoke-p4-agent && "$(rj "$row" "['request_content_type']")" == text/plain ]] || fail "check 6 row: $row"
pass "check 6: Authorization/Cookie/X-API-Key/body canaries absent from the row; user_agent and request content-type stored"

# ----------------------------------------------------------- check 7 (TEL-04)
echo "== check 7 / TEL-04: hostile paths stored literally or rejected by Envoy"
LONG=/v1/echo/$(python3 -c "print('a' * 4096)")
enc_report=""
for spec in "crlf|/v1/echo/%0d%0a" "ansi|/v1/echo/%1b[31m" "json|/v1/echo/\"},{\"x\":" "long|$LONG"; do
  name=${spec%%|*}; path=${spec#*|}
  r0=$(received)
  read -r c r <<<"$(L4 get "$PORT" "$H4" "$path" "$BODY")"
  [[ "$r" == - ]] && r=""
  if [[ "$c" == 400 ]]; then
    sleep 2
    [[ -z "$r" || "$(rows_for "$r")" == 0 ]] || fail "check 7 $name: Envoy 400 but a row was stored"
    enc_report+="$name=400(no row) "
    continue
  fi
  tel_settle $((r0 + 1)) || fail "check 7 $name: no entry"
  [[ "$(rows_for "$r")" == 1 ]] || fail "check 7 $name: rows=$(rows_for "$r")"
  row=$(row_json "$r"); stored=$(rj "$row" "['path']"); echoed=$(js "d.get('path', '')")
  python3 - "$stored" "$echoed" "$(rj "$row" "['path_truncated']")" "$name" <<'PY' || fail "check 7 $name: stored path $(rj "$row" "['path'][:80]") vs upstream $(js "d.get('path','')[:80]")"
import sys
stored, echoed, trunc, name = sys.argv[1], sys.argv[2], sys.argv[3] == "True", sys.argv[4]
if any(ord(ch) < 0x20 or ord(ch) == 0x7f for ch in stored) or "?" in stored or not stored.startswith("/v1/echo/"):
    sys.exit(1)
if name == "long":
    sys.exit(0 if trunc and len(stored) == 1024 and echoed.startswith(stored) else 1)
if trunc or len(stored) > 1024:
    sys.exit(1)
# Go's EscapedPath re-escapes characters such as '"'; compare only where it keeps the bytes.
sys.exit(0 if name == "json" or stored == echoed else 1)
PY
  enc_report+="$name=$c(stored ${#stored} chars: $(rj "$row" "['path'][:40]")) "
done
pass "check 7: every hostile path is either an Envoy 400 with no row or exactly one row with the literal path (no control characters, no query, 4 KiB path truncated to 1024 with path_truncated=true)"
result "tel-04-envoy-encodings: $enc_report"

# ----------------------------------------------------- check 8 / 18 (TEL-07)
echo "== check 8 / TEL-07 and check 18: unknown Host -> no row, entries_unattributed +1; local reply carries x-request-id"
tm; u0=$(tv entries_unattributed_total)
c=$(one nohost.gateway.ci.localhost /v1/echo); [[ "$c" == 404 ]] || fail "unknown host -> $c"
RID8=$(rid); BODY_RID=$(js "d['error']['request_id']")
tm; [[ "$(tv entries_unattributed_total)" == $((u0 + 1)) ]] || fail "entries_unattributed $u0 -> $(tv entries_unattributed_total)"
[[ -z "$RID8" || "$(rows_for "$RID8")" == 0 ]] && [[ "$(rows_for "$BODY_RID")" == 0 ]] || fail "unknown-host request stored"
c=$(one "$H4" /p4/unknown); [[ "$c" == 200 ]] || fail "/p4/unknown -> $c"
tm; [[ "$(tv entries_unattributed_total)" == $((u0 + 2)) && "$(rows_for "$(rid)")" == 0 ]] || fail "route missing from routes must be unattributed"
pass "check 8: unknown Host 404 and a served route absent from routes -> no request_logs row, entries_unattributed +1 each"
if [[ -n "$RID8" && "$RID8" == "$BODY_RID" ]]; then
  pass "check 18: local 404 carries x-request-id = error.request_id ($RID8)"
  result "p4-ci-2-request-id-on-local-replies: YES (always_set_request_id_in_response covers local replies; header = body request_id)"
else
  result "p4-ci-2-request-id-on-local-replies: NO (header='$RID8', body='$BODY_RID'): apply the §14.2.1 fallback (local_reply_config mappers add x-request-id)"
fi

# ----------------------------------------------------- check 9 (TEL-23)
echo "== check 9 / TEL-23: identities from dynamic metadata only"
C_P4=$(cid 41); K_P4=$(newkey "$ENV_P4" "$C_P4" null)
c=$(one "$H4" /p4/key -H "X-API-Key: $K_P4" -H "X-APIShield-Consumer-Id: $(cid 999)"); [[ "$c" == 200 ]] || fail "api_key route -> $c"
got=$(rj "$(row_json "$(rid)")" "['consumer_id']")
result "p4-ci-4-ext-authz-metadata-in-als: consumer_id from AccessLogCommon.metadata[envoy.filters.http.ext_authz] = $got (expected $C_P4)"
[[ "$got" == "$C_P4" ]] || fail "check 9: consumer_id $got, want $C_P4 (§14.13 fallback: log x-apishield-consumer-id)"
c=$(one "$H4" /v1/echo -H "X-APIShield-Consumer-Id: $C_P4" -H "X-APIShield-Jwt-Sub: forged"); [[ "$c" == 200 ]] || fail "open route -> $c"
row=$(row_json "$(rid)")
[[ "$(rj "$row" "['consumer_id']")" == None && "$(rj "$row" "['jwt_sub']")" == None ]] || fail "client identity headers stored: $row"
c=$(one "$H4" /p4/jwt -H "Authorization: Bearer $(tok valid)"); [[ "$c" == 200 ]] || fail "jwt route -> $c"
row=$(row_json "$(rid)")
[[ "$(rj "$row" "['jwt_sub']")" == user-1 && "$(rj "$row" "['consumer_id']")" == None ]] || fail "jwt route row: $row"
pass "check 9: api_key route -> consumer_id = the key's consumer (client header ignored); open route with client X-APIShield-Consumer-Id -> NULL; jwt route -> jwt_sub = user-1"

# ----------------------------------------------------- check 10
echo "== check 10: prefix_rewrite route logs the client path"
c=$(one "$H4" /p4/v1/echo); [[ "$c" == 200 && "$(js "d['path']")" == /v1/echo ]] || fail "/p4/v1/echo -> $c $(js "d.get('path')")"
logged=$(rj "$(row_json "$(rid)")" "['path']")
result "p4-ci-3-original-path-with-rewrite: client /p4/v1/echo, upstream /v1/echo, logged $logged (client path captured by set_filter_state apishield.client_path; suppress_envoy_headers keeps x-envoy-original-path unset)"
[[ "$logged" == /p4/v1/echo ]] || fail "check 10: logged path $logged, want the client path /p4/v1/echo"
# The capture must not leak upstream: no x-apishield-* header and no x-envoy-* header at all
# (x-envoy-original-path, and since Phase 5 also Envoy's own x-envoy-external-address).
[[ "$(js "d['reserved_header_names']")" == "[]" ]] || fail "check 10: reserved headers reached the upstream: $(js "d['reserved_header_names']")"
c=$(one "$H4" "/p4/v1/echo?api_key=${P4CANARY}-rewrite&q=1"); [[ "$c" == 200 && "$(js "d['path']")" == /v1/echo ]] || fail "/p4/v1/echo?… -> $c"
row=$(row_json "$(rid)")
[[ "$(rj "$row" "['path']")" == /p4/v1/echo && "$(rj "$row" "['has_query']")" == True && "$row" != *"$P4CANARY"* ]] || fail "check 10 with query: $row"
pass "check 10: rewritten route logged with the client path /p4/v1/echo (with a query: has_query=true, query text not stored); nothing new reaches the upstream"

# ----------------------------------------------------- check 14 (TEL-09/19)
echo "== check 14 / TEL-09 / TEL-19: 100 x 200 + 37 mixed 4xx/5xx -> 137 rows and exact aggregates"
r0=$(received)
L4 load 100 10 "$PORT" "$H4" /p4/agg/200 > "$WORK/agg.jsonl"
for sc in 400:10 404:10 500:9 503:8; do L4 load "${sc#*:}" 4 "$PORT" "$H4" "/p4/agg/${sc%:*}" >> "$WORK/agg.jsonl"; done
python3 - "$WORK/agg.jsonl" <<'PY' || fail "check 14 statuses: $(cat "$WORK/agg.jsonl")"
import json, sys
got = {}
for a in open(sys.argv[1]):
    for k, v in json.loads(a)["status"].items():
        got[k] = got.get(k, 0) + v
sys.exit(0 if got == {"200": 100, "400": 10, "404": 10, "500": 9, "503": 8} else 1)
PY
tel_settle $((r0 + 137)) || fail "check 14 entries"
R8=$(R4 8)
[[ "$(q "SELECT count(*) FROM request_logs WHERE route_id = '$R8'")" == 137 ]] || fail "rows for /p4/agg: $(q "SELECT count(*) FROM request_logs WHERE route_id = '$R8'")"
agg=$(q "SELECT status_class || ':' || sum(request_count) FROM metric_aggregates WHERE route_id = '$R8' GROUP BY status_class ORDER BY status_class" | tr '\n' ' ')
[[ "$agg" == "2:100 4:20 5:17 " ]] || fail "aggregates per class: $agg"
bad=$(q "SELECT count(*) FROM metric_aggregates m WHERE route_id = '$R8' AND (request_count <> (SELECT sum(c) FROM unnest(m.bucket_counts) c) OR cardinality(bucket_counts) <> 25 OR boundary_set <> 1)")
[[ "$bad" == 0 ]] || fail "$bad aggregate rows with Σ bucket_counts <> request_count"
mismatch=$(q "SELECT count(*) FROM metric_aggregates m WHERE route_id = '$R8' AND request_count <> (SELECT count(*) FROM request_logs r WHERE r.route_id = m.route_id AND r.status_class = m.status_class AND date_bin('1 minute', r.occurred_at, TIMESTAMPTZ '2000-01-01 00:00:00+00') = m.bucket_start)")
[[ "$mismatch" == 0 ]] || fail "$mismatch aggregate rows disagree with request_logs per (minute, class)"
pass "check 14: 137 rows; Σ request_count per class 2xx=100 4xx=20 5xx=17; Σ bucket_counts = request_count and per-(minute, class) counts equal request_logs"

# ----------------------------------------------------- check 15 (TEL-14)
echo "== check 15 / TEL-14: apishield_telemetry role scope, from inside the stack"
telsql() { PGPASSWORD="$TEL_PW" dc run --rm --no-deps -T -e PGUSER=apishield_telemetry -e PGPASSWORD smoke-db-init \
  psql -X -v VERBOSITY=verbose -d "$DB" -At -c "$1" 2>&1; }
o=$(telsql "SELECT count(*) FROM routes WHERE environment_id = '$ENV_P4'") && [[ "$o" == 8 ]] || fail "allowed routes lookup: $o"
o=$(telsql "SELECT id, environment_id, organization_id FROM routes LIMIT 1") || fail "allowed column set: $o"
o=$(telsql "SHOW statement_timeout") && [[ "$o" == 5s ]] || fail "statement_timeout: $o"
for sql in "SELECT * FROM users" "SELECT * FROM api_keys" "SELECT * FROM audit_logs" "SELECT * FROM request_logs" \
  "SELECT name FROM routes" "UPDATE request_logs SET path = '/x'" "DELETE FROM request_logs" "TRUNCATE request_logs" \
  "CREATE TABLE should_fail (id int)"; do
  set +e; o=$(telsql "$sql"); rc=$?; set -e
  [[ $rc != 0 && "$o" == *42501* ]] || fail "TEL-14: '$sql' -> rc=$rc $o"
done
pass "check 15: as apishield_telemetry SELECT users/api_keys/audit_logs/request_logs/routes.name, UPDATE/DELETE/TRUNCATE request_logs, CREATE TABLE -> SQLSTATE 42501; routes(id, environment_id, organization_id) readable; statement_timeout 5s"

echo "== TEL-19 / TEL-14: real-Postgres integration tests (pgtest image, throwaway database)"
set +e
APISHIELD_TEST_PG_ADMIN_PASSWORD="$PG_PW" APISHIELD_TEST_PG_TELEMETRY_PASSWORD="$TEL_PW" \
  docker run --rm --network "${P}_db" -e APISHIELD_TEST_PG_HOST=postgres -e APISHIELD_TEST_PG_ADMIN_USER=postgres \
  -e APISHIELD_TEST_PG_ADMIN_PASSWORD -e APISHIELD_TEST_PG_TELEMETRY_PASSWORD \
  apishield/telemetry-pgtest:local -test.v -test.count=1 -test.run '^TestTEL(19|14)' > "$WORK/pgtest.log" 2>&1
rc=$?
set -e
grep -E '^(=== RUN|--- |PASS|FAIL|ok)' "$WORK/pgtest.log" || true
[[ $rc == 0 ]] || { cat "$WORK/pgtest.log"; fail "pgintegration tests failed"; }
for t in TestTEL19OneTransactionPerBatch TestTEL19FailureBeforeCommitLeavesNothing TestTEL19CommitFailureNotRetried TestTEL14RoleScope; do
  grep -q -- "--- PASS: $t " "$WORK/pgtest.log" || fail "$t did not pass"
done
pass "TEL-19/TEL-14 (pgintegration): one transaction per batch with exact aggregates and stats, failure before COMMIT leaves nothing and is retried, a failed COMMIT is never retried (commit_unknown), role scope incl. COPY with INSERT only"

# ----------------------------------------------------- check 16 (GW-FWD-04)
echo "== check 16 / GW-FWD-04: GraphQL passthrough, POST and GET"
c=$(one "$H4" /graphql -X POST -H 'Content-Type: application/json' --data '{"query":"{ __typename }"}')
[[ "$c" == 200 && "$(js "d['data']['__typename'] + ' ' + d['extensions']['mode']")" == "Query graphql" ]] || fail "GraphQL POST -> $c $(cat "$BODY")"
row=$(row_json "$(rid)"); [[ "$(rj "$row" "['method']") $(rj "$row" "['path']") $(rj "$row" "['has_query']")" == "POST /graphql False" ]] || fail "POST row: $row"
c=$(one "$H4" "/graphql?query=%7B__typename%7D")
[[ "$c" == 200 && "$(js "d['data']['__typename'] + ' ' + d['extensions']['mode']")" == "Query graphql" ]] || fail "GraphQL GET -> $c $(cat "$BODY")"
row=$(row_json "$(rid)")
[[ "$(rj "$row" "['method']") $(rj "$row" "['path']") $(rj "$row" "['has_query']")" == "GET /graphql True" && "$row" != *typename* ]] || fail "GET row: $row"
c=$(reqh "$H4" /graphql -X DELETE) || true; [[ "$c" == 404 ]] || fail "DELETE /graphql -> $c (route methods GET, POST)"
pass "check 16: POST and GET /graphql -> 200 from upstream-graphql; GET row path=/graphql has_query=true without query text; DELETE not routed (404)"

# ------------------------------------------------- check 17 (GW-FWD-05/06)
echo "== check 17 / GW-FWD-05 / GW-FWD-06: webhook bodies byte-exact, 1 MiB + 1 -> 413 from the upstream"
head -c 65536 /dev/urandom > "$WORK/hook64k"
want64=$(sha256sum "$WORK/hook64k" | cut -d' ' -f1)
c=$(one "$H4" /webhooks/github -H 'Content-Type: application/octet-stream' --data-binary "@$WORK/hook64k")
[[ "$c" == 202 && "$(js "d['sha256']")" == "$want64" && "$(js "d['bytes']")" == 65536 ]] || fail "Content-Length webhook -> $c $(cat "$BODY")"
row=$(row_json "$(rid)"); rb_cl=$(rj "$row" "['request_bytes']")
c=$(one "$H4" /webhooks/github -H 'Content-Type: application/octet-stream' -H 'Transfer-Encoding: chunked' --data-binary "@$WORK/hook64k")
[[ "$c" == 202 && "$(js "d['sha256']")" == "$want64" ]] || fail "chunked webhook -> $c $(cat "$BODY")"
row=$(row_json "$(rid)"); rb_ch=$(rj "$row" "['request_bytes']")
head -c 1048577 /dev/urandom > "$WORK/hookbig"
c=$(one "$H4" /webhooks/github -H 'Content-Type: application/octet-stream' --data-binary "@$WORK/hookbig")
[[ "$c" == 413 && "$(hdr x-upstream-instance)" == webhook ]] || fail "1 MiB + 1 webhook -> $c (want 413 from upstream-webhook)"
row=$(row_json "$(rid)")
[[ "$(rj "$row" "['status']")" == 413 ]] || fail "413 row: $row"
pass "check 17: 64 KiB random body sha256-identical upstream with Content-Length and chunked; 1,048,577 bytes -> 413 from upstream-webhook, row status 413"
result "gw-fwd-05-06-request-bytes: content-length=$rb_cl chunked=$rb_ch oversize=$(rj "$row" "['request_bytes']") (no gateway body cap, ADR-0017 §32)"

# ------------------------------------------------- check 21 (TEL-05)
echo "== check 21 / TEL-05: raw 0xFF byte in the path"
tm; m0=$(tv messages_rejected_total); r0=$(tv entries_received_total)
rawc=$(L4 raw "$PORT" "$H4")
sleep 2.5
tm; m1=$(tv messages_rejected_total); r1=$(tv entries_received_total)
c=$(one "$H4" /v1/echo/after-raw); [[ "$c" == 200 && "$(rows_for "$(rid)")" == 1 ]] || fail "request after the raw byte not logged"
result "p4-ci-7-raw-non-utf8-path: Envoy answered $rawc; messages_rejected $m0 -> $m1; entries_received $r0 -> $r1; the following request was logged"
[[ "$rawc" == 400 || "$rawc" == closed || $m1 -gt $m0 || $r1 -gt $r0 ]] || fail "raw 0xFF path: neither rejected by Envoy nor seen by the receiver ($rawc)"
pass "check 21: raw 0xFF path -> Envoy $rawc (messages_rejected $m0 -> $m1); the next request is logged normally"

# ------------------------------------------------- TEL-08 cardinality
echo "== TEL-08: 10,000 random paths add no metric series"
L4 load 50 10 "$PORT" "$H4" "/v1/echo/warm-{rand}" >/dev/null
r0=$(received)
oc "$OBS/stats/prometheus" >/dev/null; dc exec -T obs-client cat /tmp/o > "$WORK/envoy0.prom"
tm; cp "$WORK/tm" "$WORK/tel0.prom"
out=$(L4 load 10000 50 "$PORT" "$H4" "/v1/echo/rand-{rand}")
[[ "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["status"])' "$out")" == "{'200': 10000}" ]] || fail "TEL-08 load: $out"
tel_settle $((r0 + 10000)) || fail "TEL-08 entries"
oc "$OBS/stats/prometheus" >/dev/null; dc exec -T obs-client cat /tmp/o > "$WORK/envoy1.prom"
s_t0=$(L4 promseries "$WORK/tel0.prom"); s_t1=$(L4 promseries "$WORK/tm")
s_e0=$(L4 promseries "$WORK/envoy0.prom"); s_e1=$(L4 promseries "$WORK/envoy1.prom")
[[ "$s_t0" == "$s_t1" && "$s_e0" == "$s_e1" ]] || fail "series grew: telemetry $s_t0 -> $s_t1, envoy $s_e0 -> $s_e1"
! grep -q 'rand-' "$WORK/tm" "$WORK/envoy1.prom" || fail "a path appears in the metrics"
pass "TEL-08: 10,000 distinct paths -> telemetry series $s_t0 -> $s_t1, Envoy series $s_e0 -> $s_e1, no path text in either"

# ------------------------------------------------- check 11 (TEL-12)
echo "== check 11 / TEL-12: receiver stopped -> traffic unaffected, loss counted by Envoy"
als() { local a b; a=$(sv 'access_logs\.grpc_access_log\.logs_dropped' || true); b=$(sv 'access_logs\.grpc_access_log\.grpc_entries_flush_failed' || true); echo "${a:-0} ${b:-0}"; }
read -r d0 f0 <<<"$(als)"
# Every access-log and telemetry-cluster counter, to find which ones record the loss.
alsdump() { admin /stats -G --data-urlencode 'filter=^(access_logs\.|cluster\.apishield_telemetry\.)' | sort; }
alsdump > "$WORK/als0"
dc stop -t 10 telemetry >/dev/null
out=$(L4 load 200 4 "$PORT" "$H4" "/p4/outage/{i}")
[[ "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["status"])' "$out")" == "{'200': 200}" ]] || { dc start telemetry >/dev/null; fail "receiver stopped: $out"; }
sleep 3
read -r d1 f1 <<<"$(als)"
alsdump > "$WORK/als1"
cx0=$(awk -F': ' '$1=="cluster.apishield_telemetry.upstream_cx_connect_fail"{print $2}' "$WORK/als0"); cx1=$(awk -F': ' '$1=="cluster.apishield_telemetry.upstream_cx_connect_fail"{print $2}' "$WORK/als1")
moved=$( { diff "$WORK/als0" "$WORK/als1" || true; } | awk '/^>/{print $2"="$3}' | tr '\n' ' ')
result "p4-ci-1-receiver-stopped-counters-that-moved: ${moved:-none}"
dc start telemetry >/dev/null
dc up -d --wait --wait-timeout 60 telemetry >/dev/null || fail "telemetry not healthy after start"
ok=0
for i in $(seq 1 10); do
  c=$(reqh "$H4" /v1/echo/after-outage) || true; r=$(hdr x-request-id)
  for j in $(seq 1 8); do [[ "$(rows_for "$r")" == 1 ]] && { ok=1; break; }; sleep 0.25; done
  [[ $ok == 1 ]] && break
done
[[ $ok == 1 ]] || fail "check 11: no request logged within 10 s after the receiver restarted"
sleep 5
late=$(q "SELECT count(*) FROM request_logs WHERE route_id = '$(R4 9)'")
result "p4-ci-1-receiver-stopped: 200/200 answered by the upstream; envoy logs_dropped $d0 -> $d1, grpc_entries_flush_failed $f0 -> $f1; after restart a new request was logged within 10 s; outage entries delivered later: $late/200"
# Loss signal: Envoy's ALS counters, or failed connections to the receiver's socket (an absent
# receiver never opens a stream, so the ALS counters may not move).
[[ $((d1 + f1)) -gt $((d0 + f0)) || ${cx1:-0} -gt ${cx0:-0} ]] || fail "check 11: no loss counter moved (logs_dropped+flush_failed $d0+$f0 -> $d1+$f1, upstream_cx_connect_fail ${cx0:-0} -> ${cx1:-0}); moved: ${moved:-none}"
pass "check 11: receiver stopped -> 200/200 requests answered; loss counted (logs_dropped+flush_failed $d0+$f0 -> $d1+$f1, telemetry upstream_cx_connect_fail ${cx0:-0} -> ${cx1:-0}); logging resumed after restart ($late/200 outage entries arrived later)"

# ------------------------------------------------- check 13 (TEL-06)
echo "== check 13 / TEL-06: queue capacity 100, 20,000 requests at concurrency 200"
SMOKE_TELEMETRY_QUEUE=100 dc up -d --wait --wait-timeout 60 telemetry >/dev/null || fail "telemetry (capacity 100) not healthy"
TC=$(dc ps -q telemetry)
tm; [[ "$(tv queue_capacity)" == 100 ]] || fail "queue_capacity $(tv queue_capacity)"
( for i in $(seq 1 120); do docker stats --no-stream --format '{{.MemUsage}}' "$TC" 2>/dev/null | head -1; sleep 0.5; done ) > "$WORK/mem" &
MEMPID=$!
out=$(L4 load 20000 200 "$PORT" "$H4" "/p4/outage/burst-{i}")
kill "$MEMPID" 2>/dev/null || true; wait "$MEMPID" 2>/dev/null || true
[[ "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["status"])' "$out")" == "{'200': 20000}" ]] || fail "TEL-06 load: $(python3 -c 'import json,sys; o=json.loads(sys.argv[1]); print(o["status"], o["elapsed_ms"])' "$out")"
tel_settle 1 || fail "TEL-06: invariant does not hold once the queue is empty"
qf=$(tv 'entries_dropped_total{reason="queue_full"}')
[[ "$qf" -gt 0 ]] || fail "TEL-06: entries_dropped_queue_full = 0 with capacity 100"
[[ "$(docker inspect -f '{{.State.OOMKilled}} {{.State.Running}} {{.RestartCount}}' "$TC")" == "false true 0" ]] || fail "telemetry OOM-killed or restarted"
peak=$(python3 - "$WORK/mem" <<'PY'
import re, sys
units = {"B": 1, "KiB": 1024, "MiB": 1024**2, "GiB": 1024**3, "kB": 1000, "MB": 1000**2, "GB": 1000**3}
peak = 0
for l in open(sys.argv[1]):
    m = re.match(r"\s*([\d.]+)\s*([A-Za-z]+)", l)
    if m and m.group(2) in units:
        peak = max(peak, float(m.group(1)) * units[m.group(2)])
print(int(peak))
PY
)
[[ "$peak" -gt 0 && "$peak" -lt $((256 * 1024 * 1024)) ]] || fail "TEL-06: peak memory $peak bytes (limit 256 MiB)"
pass "TEL-06 (check 13): 20,000/20,000 answered; dropped_queue_full=$qf; invariant received=$(tv entries_received_total) = written $(tv entries_written_total) + unattributed $(tv entries_unattributed_total) + invalid $(tv entries_invalid_total) + dropped $(dropped_all) with the queue empty; peak memory $((peak / 1024 / 1024)) MiB < 256 MiB, not OOM-killed"

# ------------------------------------------------- check 12 (TEL-13)
echo "== check 12 / TEL-13: Postgres paused 15 s under traffic (capacity still 100)"
st0=$(q "SELECT coalesce(sum(entries_dropped_db_error + entries_dropped_queue_full), 0) FROM telemetry_ingestion_stats")
tm; live0=$(dropped_all)
dc pause postgres >/dev/null
out=$(L4 load 300 2 "$PORT" "$H4" "/p4/outage/paused-{i}")
t_end=$(( $(date +%s) + 15 ))
while [[ $(date +%s) -lt $t_end ]]; do sleep 0.5; done
dc unpause postgres >/dev/null
[[ "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["status"])' "$out")" == "{'200': 300}" ]] || fail "Postgres paused: $out"
tel_settle 1 || fail "telemetry did not settle after unpause"
c=$(one "$H4" /v1/echo/after-pause); [[ "$c" == 200 ]] || fail "after unpause -> $c"
for i in $(seq 1 40); do [[ "$(rows_for "$(rid)")" == 1 ]] && break; sleep 0.25; done
st1=$(q "SELECT coalesce(sum(entries_dropped_db_error + entries_dropped_queue_full), 0) FROM telemetry_ingestion_stats")
dups=$(q "SELECT count(*) FROM (SELECT request_id FROM request_logs GROUP BY request_id HAVING count(*) > 1) d")
# No silent loss: every request sent during the pause is either written once or counted as dropped.
# (With 300 entries one in-flight batch can hold them all and commit after unpause: zero drops is valid.)
# Drops are read from the receiver's live counters (the stats table is written with the next batch).
paused_rows=$(q "SELECT count(*) FROM request_logs WHERE path LIKE '/p4/outage/paused-%'")
tm; live1=$(dropped_all)
[[ $((paused_rows + live1 - live0)) == 300 ]] || fail "TEL-13: written $paused_rows + dropped $((live1 - live0)) != 300 sent (silent loss or double count); stats table $st0 -> $st1"
[[ "$dups" == 0 ]] || fail "TEL-13: $dups duplicate request_id values in request_logs"
pass "check 12: Postgres paused 15 s -> 300/300 answered; written $paused_rows + counted dropped $((live1 - live0)) = 300 (no silent loss; stats table $st0 -> $st1); no duplicate request_id"
result "tel-13-pause: metrics dropped queue_full=$(tv 'entries_dropped_total{reason="queue_full"}') db_error=$(tv 'entries_dropped_total{reason="db_error"}') commit_unknown=$(tv 'entries_dropped_total{reason="commit_unknown"}')"
# The pause failed Postgres' healthchecks; its status turns healthy again only on the next passing
# check, and Compose refuses to (re)create a dependant while it is unhealthy.
for i in $(seq 1 60); do [[ "$(docker inspect -f '{{.State.Health.Status}}' "$(dc ps -q postgres)")" == healthy ]] && break; sleep 1; done
[[ "$(docker inspect -f '{{.State.Health.Status}}' "$(dc ps -q postgres)")" == healthy ]] || fail "postgres not healthy 60 s after unpause"
dc up -d --wait --wait-timeout 60 telemetry >/dev/null || fail "telemetry (default capacity) not healthy"
tm; [[ "$(tv queue_capacity)" == 10000 ]] || fail "queue capacity not restored"

# ------------------------------------------------- check 20 (TEL-21)
echo "== check 20 / TEL-21: observability profile"
svcs=$(dc config --services | sort | tr '\n' ' ')
[[ "$svcs" != *prometheus* && "$svcs" != *grafana* ]] || fail "prometheus/grafana without the profile: $svcs"
dc --profile observability config --format json > "$WORK/obs.json"
python3 - "$WORK/obs.json" <<'PY' || fail "grafana must publish only on 127.0.0.1 and prometheus nothing"
import json, sys
s = json.load(open(sys.argv[1]))["services"]
g = s["grafana"].get("ports", [])
ok = g and all(p.get("host_ip") == "127.0.0.1" for p in g) and not s["prometheus"].get("ports")
sys.exit(0 if ok else 1)
PY
GPORT=${SMOKE_GRAFANA_PORT:-3001}
grafana_up() {
  dc --profile observability up -d prometheus grafana >/dev/null 2>&1 || return 1
  local i; for i in $(seq 1 90); do
    [[ "$(curl -sS -o /dev/null -w '%{http_code}' --max-time 2 "http://127.0.0.1:$GPORT/login" 2>/dev/null)" == 200 ]] && return 0
    [[ -n "$(dc --profile observability ps --status exited -q grafana)" ]] && return 1
    sleep 1
  done
  return 1
}
if grafana_up; then
  gmode="contract block as written (read_only: true, cap_drop: [ALL], tmpfs /tmp, default GF_LOG_MODE)"
else
  result "grafana-contract-block-failure: $(dc --profile observability logs --no-color --tail=5 grafana 2>&1 | tr '\n' ' ' | cut -c1-600)"
  export SMOKE_GRAFANA_LOG_MODE=console
  dc --profile observability rm -sf grafana >/dev/null 2>&1 || true
  grafana_up || fail "Grafana does not serve /login with read_only even with GF_LOG_MODE=console: $(dc --profile observability logs --no-color --tail=20 grafana 2>&1)"
  gmode="read_only: true + cap_drop: [ALL] work ONLY with GF_LOG_MODE=console (default file logging needs a writable /var/log/grafana)"
fi
result "p4-ci-8-grafana-read-only: $gmode"
curl -sS --fail --max-time 5 -u "admin:$GRAFANA_PW" "http://127.0.0.1:$GPORT/api/datasources/uid/apishield-prometheus" > "$BODY" || fail "Grafana datasource not provisioned"
[[ "$(js "d['type'] + ' ' + d['url']")" == "prometheus http://prometheus:9090" ]] || fail "datasource: $(cat "$BODY")"
curl -sS --fail --max-time 5 -u "admin:$GRAFANA_PW" "http://127.0.0.1:$GPORT/api/dashboards/uid/apishield-gateway" > "$BODY" || fail "Grafana dashboard not provisioned"
c=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$GPORT/api/dashboards/uid/apishield-gateway") || true
[[ "$c" == 401 ]] || fail "anonymous dashboard API -> $c (anonymous access must be off)"
ok=0
for i in $(seq 1 60); do
  dc exec -T obs-client curl -sS --max-time 3 "http://prometheus:9090/api/v1/targets?state=active" > "$BODY" 2>/dev/null || true
  if [[ "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(sorted((t["labels"]["job"], t["health"]) for t in d["data"]["activeTargets"]))' "$BODY" 2>/dev/null)" == "[('envoy', 'up'), ('telemetry', 'up')]" ]]; then ok=1; break; fi
  sleep 1
done
[[ $ok == 1 ]] || fail "Prometheus targets not both up: $(cat "$BODY")"
oc "$OBS/stats/prometheus" >/dev/null; dc exec -T obs-client cat /tmp/o > "$WORK/envoy2.prom"
tm
missing=""
for m in $(L4 promnames infrastructure/docker/observability/grafana/provisioning/dashboards/apishield-gateway.json); do
  grep -q "^$m[ {]" "$WORK/envoy2.prom" "$WORK/tm" || missing+="$m "
done
[[ -z "$missing" ]] || fail "dashboard queries metrics that do not exist: $missing"
pass "check 20: without the profile no prometheus/grafana; with it Grafana publishes only on 127.0.0.1:$GPORT and serves /login (anonymous API 401), datasource + dashboard provisioned; Prometheus scrapes envoy and telemetry jobs (both up); every metric the dashboard queries exists"
dc --profile observability stop prometheus grafana >/dev/null 2>&1 || true

# ------------------------------------------------- TEL-02 whole run
echo "== TEL-02 / LEAK-01: canary scan over every Phase 4 table and the telemetry, Envoy and policy logs"
{ q "SELECT row_to_json(t) FROM request_logs t"; q "SELECT row_to_json(t) FROM metric_aggregates t"; q "SELECT row_to_json(t) FROM telemetry_ingestion_stats t"; } > "$WORK/tables.txt"
dc logs --no-color --no-log-prefix telemetry > "$WORK/telemetry.log"
dc logs --no-color --no-log-prefix envoy > "$WORK/envoy.log"
policy_logs > "$WORK/policy4.log"
python3 - "$WORK/telemetry.log" <<'PY' || fail "non-JSON telemetry log line"
import json, sys
for l in open(sys.argv[1]):
    if l.strip():
        d = json.loads(l)
        assert {"ts", "level", "msg"} <= set(d), l
PY
leaks=0
for f in tables.txt telemetry.log envoy.log policy4.log; do
  for s in "$P4CANARY" "$CJWT" "$TEL_PW" "$PG_PW" "$K_P4"; do
    if grep -qF -- "$s" "$WORK/$f"; then echo "LEAK in $f: ${s:0:12}…" >&2; leaks=$((leaks + 1)); fi
  done
done
for s in user-1 smoke-p4-agent /v1/echo "$RID4" "$C_P4"; do
  if grep -qF -- "$s" "$WORK/telemetry.log"; then echo "entry value in telemetry log: $s" >&2; leaks=$((leaks + 1)); fi
done
[[ $leaks == 0 ]] || fail "TEL-02: $leaks leaks"
pass "TEL-02: canaries (query, JWT, cookie, API key, body), the database passwords and the raw key absent from request_logs/metric_aggregates/telemetry_ingestion_stats and from the telemetry, Envoy and policy logs; no entry value (path, user agent, identity, request id) in $(wc -l < "$WORK/telemetry.log" | tr -d ' ') JSON telemetry log lines"
result "telemetry-log-sample: $(grep -m1 '"msg":"summary"' "$WORK/telemetry.log" || grep -m1 '"msg":"stream_opened"' "$WORK/telemetry.log")"
result "telemetry-ingestion-stats: $(q "SELECT json_build_object('received', sum(entries_received), 'written', sum(entries_written), 'unattributed', sum(entries_unattributed), 'invalid', sum(entries_invalid), 'dropped_queue_full', sum(entries_dropped_queue_full), 'dropped_db_error', sum(entries_dropped_db_error), 'commit_unknown', sum(entries_commit_unknown), 'messages_rejected', sum(messages_rejected), 'batches', sum(batches_written)) FROM telemetry_ingestion_stats")"

echo
echo "PHASE 4 GATEWAY SMOKE CHECKS PASSED"
