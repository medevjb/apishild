# shellcheck shell=bash
# Phase 5 gateway smoke (hardening; gateway/COMPOSE_INTEGRATION.md "Phase 5").
# Sourced by smoke.sh after smoke-p4.sh, on the same running stack, with the same
# helpers (dc, admin, sv, pass, result, fail, js; from smoke-p3.sh: reqh, hdr,
# want; from smoke-p4.sh: H4, R4, q, received, tel_settle, rows_for, row_json, rj)
# and the published Phase 4 environment P4 (/webhooks -> upstream-webhook, /v1 ->
# upstream-rest-a). Both demo upstreams answer 413 themselves above 1 MiB, which
# is what tells a streamed body (upstream 413, x-upstream-instance set) from one
# the gateway holds back (no answer) or rejects (generic gateway_error JSON 413,
# no x-upstream-instance).
#
# P5-01..P5-12 below; each prints a PASS line, [CI] observations print RESULT.

CAP=10485760   # gateway-wide request-body cap (bootstrap: apishield.request_body_cap / apishield.chunked_body_cap)
L5() { python3 "$CI/p5lib.py" "$@"; }
# jp FILE PYTHON_EXPR — evaluate against the JSON in FILE as `d`
jp() { python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print($2)" "$1"; }
# stat REGEX — "name: value" lines of the Envoy stats whose name matches REGEX
stat() { admin /stats -G --data-urlencode "filter=$1"; }
statsum() { stat "$1" | awk -F': ' '{s += $2} END {print s + 0}'; }
# p5 OUT send-args... — one raw request (p5lib send) whose access-log entry we wait for
p5() {
  local out=$1 r0; shift; r0=$(received)
  L5 send "$PORT" "$H4" "$@" > "$out"
  tel_settle $((r0 + 1)) || true
}

echo
echo "################ Phase 5 (hardening) ################"

# The two timeout probes take ~10 s and ~120 s; they run in the background while
# the body-cap checks run, and are collected at the end.
TO0=$(sv 'http\.apishield_http\.downstream_rq_timeout' || true); TO0=${TO0:-0}
L5 drip "$PORT" "$H4" /webhooks/drip 10 150 > "$WORK/p5-drip.json" &
DRIP_PID=$!
L5 slowheaders "$PORT" "$H4" 30 > "$WORK/p5-slowhdr.json" &
SLOW_PID=$!

# ------------------------------------------------------------------ P5-01
echo "== P5-01: Content-Length above the cap -> 413 before any body byte is read, generic JSON, x-request-id, logged"
D0=$(statsum 'rbac\.body_cap\.+denied$')
p5 "$WORK/p5-cl.json" /webhooks/github cl $((CAP + 1)) 0 0 5
cat "$WORK/p5-cl.json"
[[ "$(jp "$WORK/p5-cl.json" "d['status']")" == 413 ]] || fail "P5-01: Content-Length $((CAP + 1)) -> $(cat "$WORK/p5-cl.json")"
[[ "$(jp "$WORK/p5-cl.json" "d['upstream']")" == None ]] || fail "P5-01: answered by an upstream, not the gateway"
[[ "$(jp "$WORK/p5-cl.json" "d['body']['error']['code'] + ' ' + str(d['body']['error']['status'])")" == "gateway_error 413" ]] || fail "P5-01: body"
RID5=$(jp "$WORK/p5-cl.json" "d['request_id']")
[[ -n "$RID5" && "$RID5" != None && "$(jp "$WORK/p5-cl.json" "d['body']['error']['request_id']")" == "$RID5" ]] || fail "P5-01: x-request-id header/body mismatch"
for i in $(seq 1 40); do [[ "$(rows_for "$RID5")" == 1 ]] && break; sleep 0.25; done
row=$(row_json "$RID5")
[[ -n "$row" && "$(rj "$row" "['status']") $(rj "$row" "['route_id']")" == "413 $(R4 6)" ]] || fail "P5-01: request_logs row: '$row'"
D1=$(statsum 'rbac\.body_cap\.+denied$')
[[ "$D1" -gt "$D0" ]] || fail "P5-01: body-cap RBAC denied counter did not move: $(stat 'rbac\.body_cap')"
pass "P5-01: Content-Length $((CAP + 1)) with no body sent -> 413 {gateway_error, 413, request_id} in $(jp "$WORK/p5-cl.json" "d['elapsed_ms']") ms, x-request-id = body request_id, one request_logs row (status 413, route /webhooks), body_cap denied $D0 -> $D1"
result "p5-body-cap-stats: $(stat 'rbac\.body_cap' | tr '\n' ' ')"

# ------------------------------------------------------------------ P5-02
echo "== P5-02: Content-Length exactly at the cap is not rejected at the headers"
L5 send "$PORT" "$H4" /webhooks/github cl "$CAP" 0 0 2 > "$BODY"
[[ "$(jp "$BODY" "d['status']")" == none ]] || fail "P5-02: Content-Length $CAP (no body yet) -> $(cat "$BODY") (want no answer: the request is forwarded and waits for its body)"
pass "P5-02: Content-Length = $CAP (cap) is accepted and forwarded (no local reply while the body is pending)"

# ------------------------------------------------------------------ P5-03
echo "== P5-03: a Content-Length body under the cap streams (the upstream answers before the client has finished)"
L5 send "$PORT" "$H4" /webhooks/github cl $((2 * 1048576)) $((1048576 + 131072)) 0 10 > "$BODY"
cat "$BODY"
[[ "$(jp "$BODY" "d['status'] + ' ' + str(d['upstream'])")" == "413 webhook" ]] || fail "P5-03: 2 MiB Content-Length body, 1.125 MiB sent and unfinished -> $(cat "$BODY") (want 413 from upstream-webhook: streamed)"
pass "P5-03: Content-Length 2 MiB, only 1.125 MiB sent: upstream-webhook already answered 413 (its 1 MiB cap) -> the gateway streamed the body, it did not buffer it"

# ------------------------------------------------------------------ P5-04
echo "== P5-04: a chunked body is held at the gateway until it ends (buffered, at most the cap)"
L5 send "$PORT" "$H4" /webhooks/github chunked 0 $((1048576 + 131072)) 0 3 > "$BODY"
[[ "$(jp "$BODY" "d['status']")" == none ]] || fail "P5-04: unfinished chunked 1.125 MiB -> $(cat "$BODY") (want no answer: buffered by apishield.chunked_body_cap)"
p5 "$WORK/p5-ch2.json" /webhooks/github chunked 0 $((2 * 1048576)) 1 10
[[ "$(jp "$WORK/p5-ch2.json" "d['status'] + ' ' + str(d['upstream'])")" == "413 webhook" ]] || fail "P5-04: finished chunked 2 MiB -> $(cat "$WORK/p5-ch2.json") (want 413 from upstream-webhook)"
pass "P5-04: unfinished chunked 1.125 MiB -> no answer within 3 s (upstream never saw it: buffered); finished chunked 2 MiB -> forwarded whole, upstream-webhook 413"

# ------------------------------------------------------------------ P5-05
echo "== P5-05: a chunked body above the cap -> 413 from the gateway once the cap is crossed"
T0=$(sv 'http\.apishield_http\.downstream_rq_too_large' || true); T0=${T0:-0}
p5 "$WORK/p5-ch.json" /webhooks/github chunked 0 $((CAP + 1048576)) 1 10
cat "$WORK/p5-ch.json"
[[ "$(jp "$WORK/p5-ch.json" "d['status'] + ' ' + str(d['upstream'])")" == "413 None" ]] || fail "P5-05: chunked $((CAP + 1048576)) bytes -> $(cat "$WORK/p5-ch.json") (want a gateway 413)"
[[ "$(jp "$WORK/p5-ch.json" "d['body']['error']['code'] + ' ' + str(d['body']['error']['status'])")" == "gateway_error 413" ]] || fail "P5-05: body"
RIDC=$(jp "$WORK/p5-ch.json" "d['request_id']")
[[ "$(jp "$WORK/p5-ch.json" "d['body']['error']['request_id']")" == "$RIDC" ]] || fail "P5-05: x-request-id header/body mismatch"
for i in $(seq 1 40); do [[ "$(rows_for "$RIDC")" == 1 ]] && break; sleep 0.25; done
[[ "$(rj "$(row_json "$RIDC")" "['status']")" == 413 ]] || fail "P5-05: request_logs row: $(row_json "$RIDC")"
T1=$(sv 'http\.apishield_http\.downstream_rq_too_large' || true); T1=${T1:-0}
[[ "$T1" -gt "$T0" ]] || fail "P5-05: downstream_rq_too_large $T0 -> $T1"
pass "P5-05: chunked body above $CAP bytes -> gateway 413 {gateway_error} with x-request-id, logged (status 413), downstream_rq_too_large $T0 -> $T1"
result "p5-chunked-over-cap: client had written $(jp "$WORK/p5-ch.json" "d['sent']") body bytes when the 413 arrived after $(jp "$WORK/p5-ch.json" "d['elapsed_ms']") ms (the gateway buffers up to the cap, then answers and closes)"

# ------------------------------------------------------------------ P5-06
echo "== P5-06: Content-Length beyond int64 and Content-Length + Transfer-Encoding"
L5 send "$PORT" "$H4" /webhooks/github cl 99999999999999999999 0 0 5 > "$BODY"
ovf=$(jp "$BODY" "d['status']")
[[ ( "$ovf" == 400 || "$ovf" == 413 || "$ovf" == closed ) && "$(jp "$BODY" "d['upstream']")" == None ]] || fail "P5-06: Content-Length 99999999999999999999 -> $(cat "$BODY")"
pass "P5-06: Content-Length 99999999999999999999 -> $ovf from the gateway (never forwarded)"
result "p5-content-length-overflow: $ovf"

# ------------------------------------------------------------------ P5-07
echo "== P5-07: the 64 KiB webhook still arrives byte-exact with Content-Length and chunked (GW-FWD-05 under the cap)"
head -c 65536 /dev/urandom > "$WORK/hook64k5"
w64=$(sha256sum "$WORK/hook64k5" | cut -d' ' -f1)
want 202 "$H4" /webhooks/github -H 'Content-Type: application/octet-stream' --data-binary "@$WORK/hook64k5"
[[ "$(js "d['sha256']")" == "$w64" ]] || fail "P5-07: Content-Length body changed"
want 202 "$H4" /webhooks/github -H 'Content-Type: application/octet-stream' -H 'Transfer-Encoding: chunked' --data-binary "@$WORK/hook64k5"
[[ "$(js "d['sha256'] + ' ' + str(d['bytes'])")" == "$w64 65536" ]] || fail "P5-07: chunked body changed"
pass "P5-07: 64 KiB random body sha256-identical upstream with Content-Length (streamed) and chunked (buffered, forwarded with Content-Length)"

# ------------------------------------------------------------------ P5-08
echo "== P5-08: no x-envoy-* header reaches the upstream (x-envoy-external-address removed)"
want 200 "$H4" /v1/echo
[[ "$(js "d['reserved_header_names']")" == "[]" ]] || fail "P5-08: reserved headers upstream: $(js "d['reserved_header_names']")"
xff=$(js "d['headers'].get('x-forwarded-for')")
[[ "$xff" != None && -n "$xff" ]] || fail "P5-08: x-forwarded-for missing upstream"
want 200 "$H4" /v1/echo -H 'X-Forwarded-For: 203.0.113.9'
xff2=$(js "[x.strip() for x in d['headers'].get('x-forwarded-for', '').split(',')]")
[[ "$xff2" == "['203.0.113.9', '$xff']" ]] || fail "P5-08: x-forwarded-for with a client value: $xff2 (want 203.0.113.9 then $xff)"
pass "P5-08: upstream receives no x-envoy-* header; x-forwarded-for = '$xff' (the peer address that x-envoy-external-address used to carry, appended as the last entry after any client value)"

# ------------------------------------------------------------------ P5-09
echo "== P5-09: a GET held by the upstream for longer than any request-phase limit still succeeds"
want 200 "$H4" /v1/delay/5000
[[ "$(js "d['delayed_ms']")" == 5000 ]] || fail "P5-09: delay"
pass "P5-09: GET /v1/delay/5000 -> 200 after 5 s (request_timeout is disarmed when the request ends; route timeout 15 s governs the response)"

# ------------------------------------------------------------------ P5-10 / P5-11
echo "== P5-10 / GW-DOS-02: incomplete request headers -> closed after request_headers_timeout (10 s)"
wait "$SLOW_PID" || true
cat "$WORK/p5-slowhdr.json"
s=$(jp "$WORK/p5-slowhdr.json" "d['status']"); e=$(jp "$WORK/p5-slowhdr.json" "d['elapsed_ms']")
[[ ( "$s" == 408 || "$s" == closed ) && "$e" -ge 9000 && "$e" -le 15000 ]] || fail "P5-10: incomplete headers -> $s after $e ms (want 408 or close at ~10 s)"
pass "P5-10 / GW-DOS-02: incomplete headers -> $s after $e ms (request_headers_timeout 10 s)"

echo "== P5-11: a chunked body that never ends (1 byte every 10 s, under stream_idle_timeout) -> 408 at request_timeout (120 s)"
wait "$DRIP_PID" || true
cat "$WORK/p5-drip.json"
s=$(jp "$WORK/p5-drip.json" "d['status']"); e=$(jp "$WORK/p5-drip.json" "d['elapsed_ms']")
[[ "$s" == 408 && "$e" -ge 115000 && "$e" -le 140000 ]] || fail "P5-11: drip-fed body -> $s after $e ms (want 408 at ~120 s)"
[[ "$(jp "$WORK/p5-drip.json" "d['upstream']")" == None && "$(jp "$WORK/p5-drip.json" "d['body']['error']['code']")" == gateway_error ]] || fail "P5-11: not a gateway local reply"
TO1=$(sv 'http\.apishield_http\.downstream_rq_timeout' || true); TO1=${TO1:-0}
[[ "$TO1" -gt "$TO0" ]] || fail "P5-11: downstream_rq_timeout $TO0 -> $TO1"
pass "P5-11: drip-fed chunked body ($(jp "$WORK/p5-drip.json" "d['sent']") bytes over $e ms) -> 408 {gateway_error} from the gateway; downstream_rq_timeout $TO0 -> $TO1"

# ------------------------------------------------------------------ GW-SMUG
echo "== GW-SMUG-01/02/03/05: ambiguous framing is answered by the gateway, never forwarded"
# smug ID WANT_REGEX PAYLOAD — WANT_REGEX over the status; the upstream must never answer.
smug() {
  local id=$1 want=$2 s
  L5 raw "$PORT" "$3" 3 > "$BODY"
  s=$(jp "$BODY" "d['status']")
  result "p5-$id: $s $(jp "$BODY" "d['body']")"
  [[ "$(jp "$BODY" "d['upstream']")" == None && "$s" =~ ^($want)$ ]] || fail "$id: $(cat "$BODY") (want $want, no upstream answer)"
}
RQ="POST /webhooks/github HTTP/1.1\\r\\nHost: $H4\\r\\n"
smug gw-smug-01-cl-te '400|closed' "${RQ}Content-Length: 5\\r\\nTransfer-Encoding: chunked\\r\\n\\r\\n0\\r\\n\\r\\n"
smug gw-smug-02-dup-cl '400|closed' "${RQ}Content-Length: 5\\r\\nContent-Length: 6\\r\\n\\r\\nabcdef"
smug gw-smug-03-xchunked '400|501|closed' "${RQ}Transfer-Encoding: xchunked\\r\\n\\r\\n0\\r\\n\\r\\n"
smug gw-smug-03-chunked-identity '400|501|closed' "${RQ}Transfer-Encoding: chunked, identity\\r\\n\\r\\n0\\r\\n\\r\\n"
smug gw-smug-03-bad-chunk-size '400|closed' "${RQ}Transfer-Encoding: chunked\\r\\n\\r\\nzz\\r\\nabc\\r\\n0\\r\\n\\r\\n"
smug gw-smug-05-nul-in-header '400|closed' "GET /v1/echo HTTP/1.1\\r\\nHost: $H4\\r\\nX-A: a\\x00b\\r\\n\\r\\n"
# Bare LF and obs-fold are recorded, not asserted: RFC 9112 lets a server either reject them or
# normalise them, and Envoy re-encodes whatever it accepts with CRLF framing upstream, so the
# upstream cannot see a different message boundary.
L5 raw "$PORT" "GET /v1/echo HTTP/1.1\\nHost: $H4\\n\\n" 3 > "$BODY"
result "p5-gw-smug-05-bare-lf: $(jp "$BODY" "d['status'] + ' upstream=' + str(d['upstream'])")"
L5 raw "$PORT" "GET /v1/echo HTTP/1.1\\r\\nHost: $H4\\r\\nX-A: a\\r\\n b\\r\\n\\r\\n" 3 > "$BODY"
result "p5-gw-smug-05-obs-fold: $(jp "$BODY" "d['status'] + ' upstream=' + str(d['upstream'])")"
pass "GW-SMUG-01/02/03/05: CL+TE, conflicting Content-Length, unknown/stacked transfer codings, an invalid chunk size and a NUL in a header -> answered by the gateway (400/501 or closed), never by an upstream"

# ------------------------------------------------------------------ P5-12
echo "== P5-12: Envoy still healthy after the Phase 5 checks"
admin /ready >/dev/null || fail "P5-12: Envoy /ready"
[[ -z "$(dc ps --status exited -q envoy)" ]] || fail "P5-12: envoy exited"
want 200 "$H4" /v1/echo
pass "P5-12: Envoy /ready, still serving"

echo
echo "PHASE 5 GATEWAY SMOKE CHECKS PASSED"
