# shellcheck shell=bash
# Phase 6 module 1 gateway smoke: webhook signature verification (GATEWAY_CONTRACT §16,
# ADR-0019; TEST_MATRIX §4.17 WH-01/03/04/05/07/08/13, PS-08 additions, GW-KEY-09 header set).
# Sourced by smoke.sh after smoke-p5.sh, on the same running stack, with the same helpers
# (dc, admin, sv, publish, wait_version, wait_version_cds, pass, result, fail, js; from
# smoke-p3.sh: L, rcli, reqh, want, hdr, kind, masked, compdigest, policy_logs, ecds; from
# smoke-p5.sh: L5, jp) and the published fragments of environments X, S, B and P4.
#
# The stand-alone stack has no backend, so this script plays its part: it publishes a smoke
# environment P6 with hand-written §16.2 webhook routes (p6lib.py fragment) and writes the §16.5
# whsec:* records itself, sealed by gateway/envoy/ci/whseal (a stdlib-only Go program run with
# `go run` in the pinned Go image, no network) under the APISHIELD_WEBHOOK_SECRET_KEY the policy
# service was started with (smoke.sh). Signatures come from p6lib.py (Python hmac), independent
# of the policy service. The upstream-webhook receipt sequence (GET /webhooks/_receipts) is the
# upstream request counter.

H6=smoke6.gateway.ci.localhost
ENV_P6=01938f4e-1a00-7000-8000-00000000a0f6
P6SIGS="$WORK/p6sigs"
: > "$P6SIGS"
declare -A RP=([1]=/webhooks/github [2]=/webhooks/stripe [3]=/webhooks/slack [4]=/webhooks/standard [5]=/webhooks/small [8]=/webhooks/big)

L6() { python3 "$CI/p6lib.py" "$@"; }
pcli() { dc exec -T redis redis-cli --no-auth-warning --user apishield_policy --pass "$POLICY_PW" "$@" 2>&1 || true; }
# sigh N FILE TS VARIANT [WEBHOOK_ID] — signature headers for route N into $WORK/p6h
sigh() {
  L6 sign "$WORK" "$@" > "$WORK/p6h" || fail "p6lib sign $*"
  cut -d' ' -f2- "$WORK/p6h" >> "$P6SIGS"
}
# post6 PATH FILE [curl args...] — POST FILE with the headers in $WORK/p6h; prints the status
post6() {
  local p=$1 f=$2 args=() h; shift 2
  while IFS= read -r h; do args+=(-H "$h"); done < "$WORK/p6h"
  reqh "$H6" "$p" -X POST -H 'Content-Type: application/octet-stream' --data-binary "@$f" "${args[@]}" "$@" || true
}
# hook6 WANT N FILE TS VARIANT [WEBHOOK_ID] — sign for route N, POST to its path, assert the status
hook6() {
  local w=$1 n=$2 got; shift 2
  sigh "$n" "$@"
  got=$(post6 "${RP[$n]}" "$1")
  [[ "$got" == "$w" ]] || fail "POST ${RP[$n]} ($*) -> $got, want $w: $(cat "$BODY")"
}
# useq — newest upstream-webhook receipt seq (the upstream request counter)
useq() { reqh "$H6" /webhooks/_receipts >/dev/null || true; L6 receipt_seq "$BODY"; }
plines() { policy_logs | wc -l | tr -d ' '; }
# since N — policy log lines after line N as JSON: {"reasons": [deny reasons...], "allows": n,
# "checks": n, "names": [[Check header names]...]} (the smoke policy service logs at debug level,
# so allows and check_request lines are present)
since() {
  policy_logs | tail -n +"$(( $1 + 1 ))" | python3 -c '
import json, sys
out = {"reasons": [], "allows": 0, "checks": 0, "names": []}
for l in sys.stdin:
    try:
        d = json.loads(l)
    except ValueError:
        continue
    if d.get("msg") == "decision" and d.get("decision") == "allow":
        out["allows"] += 1
    elif d.get("msg") == "decision":
        out["reasons"].append(d["reason"])
    elif d.get("msg") == "check_request":
        out["checks"] += 1
        out["names"].append(d["header_names"])
print(json.dumps(out))'
}
sj() { python3 -c "import json,sys; d=json.loads(sys.argv[1]); print($2)" "$1"; }
NOW() { date +%s; }

echo
echo "################ Phase 6 module 1: webhook signature verification (GATEWAY_CONTRACT §16) ################"

echo "== P6 setup: smoke environment P6 with §16.2 webhook routes"
L6 fragment "$WORK/frag-p6.json"
L6 secrets "$WORK" >> "$SECRETS"
VALL6=$(compdigest "$ENV_X" "$FX" "$ENV_S" "$WORK/frag-s.json" "$ENV_B" "$WORK/frag-b.json" "$ENV_P4" "$WORK/frag-p4.json" "$ENV_P6" "$WORK/frag-p6.json")
mkdir -p "$WORK/all6"
L compose "$FX" "$WORK/frag-s.json" "$WORK/frag-b.json" "$WORK/frag-p4.json" "$WORK/frag-p6.json" "$WORK/all6" "$VALL6"
R0=$(sv "$RDS\.update_rejected")
publish "$WORK/all6/cds.json" cds.json
wait_version_cds "$VALL6" || fail "P6 CDS not accepted"
LJ6=$(ecds config_reload)
publish "$WORK/all6/jwt.json" jwt.json
for i in $(seq 1 60); do [[ "$(ecds config_reload)" -gt "$LJ6" ]] && break; sleep 0.25; done
publish "$WORK/all6/rds.json" rds.json
wait_version "$VALL6" || fail "P6 RDS (per-route check_settings.with_request_body) not accepted: update_rejected $R0 -> $(sv "$RDS\.update_rejected")"
admin /config_dump -G --data-urlencode resource=dynamic_route_configs > "$BODY"
python3 - "$BODY" "$(L6 rid 1)" <<'PY' > "$WORK/p6cd" || fail "P6 config_dump: $(cat "$WORK/p6cd")"
import json, sys
d = json.load(open(sys.argv[1]))
name = "rt_" + sys.argv[2].replace("-", "")
for c in d["configs"]:
    for vh in c["route_config"].get("virtual_hosts", []):
        for r in vh.get("routes", []):
            if r.get("name") == name:
                cs = r["typed_per_filter_config"]["envoy.filters.http.ext_authz"]["check_settings"]
                wrb = cs["with_request_body"]
                if wrb.get("max_request_bytes") != 1048576 or wrb.get("pack_as_bytes") is not True or wrb.get("allow_partial_message"):
                    print("with_request_body as loaded:", wrb); sys.exit(1)
                print("loaded with_request_body=" + json.dumps(wrb, sort_keys=True) + " context=" + json.dumps(cs["context_extensions"], sort_keys=True))
                sys.exit(0)
print("route", name, "not in the config dump"); sys.exit(1)
PY
want 200 "$H6" /webhooks/_receipts
pass "P6 composition $VALL6 applied (§13.3 order); RDS with per-route check_settings.with_request_body accepted, no update_rejected"
result "p6-config-dump: $(cat "$WORK/p6cd")"

echo "== P6 setup: §16.5 records sealed by whseal under APISHIELD_WEBHOOK_SECRET_KEY"
OTHERKEY=$(openssl rand -hex 32)
L6 sealspec "$WORK" "$WHKEY" "$OTHERKEY" > "$WORK/p6spec.json"
docker run --rm -i --network none --user 1000:1000 -e HOME=/tmp -e GOCACHE=/tmp/gocache -e GOTOOLCHAIN=local \
  -v "$PWD/$CI/whseal:/whseal:ro" -w /whseal golang:1.27.4-trixie go run . < "$WORK/p6spec.json" > "$WORK/p6rec.json" \
  || fail "whseal failed"
rec6() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$WORK/p6rec.json" "$1"; }
seed6() {
  local n r
  for n in 1 2 3 4 5 8; do
    r=$(rcli SET "whsec:$ENV_P6:$(L6 pid "$n")" "$(rec6 "$n")")
    [[ "$r" == OK ]] || fail "redis SET whsec:…:$(L6 pid "$n") -> $r"
  done
}
seed6
python3 - "$WORK/p6rec.json" "$WORK/p6secrets.json" <<'PY' || fail "records leak a secret or break the §16.5 shape"
import json, sys
recs, secs = json.load(open(sys.argv[1])), json.load(open(sys.argv[2]))
blob = json.dumps(recs)
for s in secs.values():
    assert s not in blob and s[6:] not in blob, "plaintext secret in a record"
for r in recs.values():
    d = json.loads(r)
    assert list(d) == ["env", "policy", "provider", "secrets", "v"] and d["v"] == 1, d
    assert all(list(s) == ["id", "key", "not_after"] for s in d["secrets"]), d
PY
pass "whsec:* records for 6 webhook policies written (canonical §16.5 shape; no plaintext secret in any record)"

# ------------------------------------------------------------------ GW-KEY-09
echo "== GW-KEY-09 (§16.1): the Check carries exactly the allowed headers the client sent, plus x-request-id"
printf 'gw-key-09 %s' "$(openssl rand -hex 8)" > "$WORK/k09body"
N0=$(plines)
sigh 1 "$WORK/k09body" "$(NOW)" plain
code=$(post6 /webhooks/github "$WORK/k09body" -H 'X-API-Key: CANARYk09' -H 'Stripe-Signature: t=1,v1=CANARYk09' \
  -H 'X-Slack-Signature: CANARYk09' -H 'X-Slack-Request-Timestamp: 1' -H 'Webhook-Id: CANARYk09' -H 'Webhook-Timestamp: 1' \
  -H 'Webhook-Signature: v1,CANARYk09' -H 'Cookie: c=CANARYk09' -H 'Authorization: Bearer CANARYk09' -H 'X-Foo: CANARYk09')
[[ "$code" == 202 ]] || fail "GW-KEY-09: github delivery with every allowed header -> $code"
sleep 1
S=$(since "$N0")
[[ "$(sj "$S" "d['checks']")" == 1 ]] || fail "GW-KEY-09: expected one Check, got $S"
[[ "$(sj "$S" "','.join(sorted(d['names'][0]))")" == "stripe-signature,webhook-id,webhook-signature,webhook-timestamp,x-api-key,x-hub-signature-256,x-request-id,x-slack-request-timestamp,x-slack-signature" ]] \
  || fail "GW-KEY-09: Check header names $(sj "$S" "d['names'][0]")"
N0=$(plines)
hook6 202 2 "$WORK/k09body" "$(NOW)" plain
sleep 1
S=$(since "$N0")
[[ "$(sj "$S" "','.join(sorted(d['names'][0]))")" == "stripe-signature,x-request-id" ]] || fail "GW-KEY-09: Stripe-only Check header names $S"
pass "GW-KEY-09: all nine §16.1 headers sent -> the Check has exactly those nine (no cookie, authorization, x-foo, pseudo-headers); Stripe-Signature only -> stripe-signature + x-request-id"
result "gw-key-09-p6-header-names: $(sj "$S" "d['names'][0]")"

# ------------------------------------------------------------------ WH-01
echo "== WH-01: raw bytes verified through Envoy (binary/non-UTF-8, CRLF, trailing whitespace); one byte changed -> 401"
{ head -c 4096 /dev/urandom; printf '\xff\xfe\x00\x80\xc3\x28'; } > "$WORK/wh-bin"
printf 'P6BODYCANARY line one\r\nline two\r\n\r\n' > "$WORK/wh-crlf"
printf '{"P6BODYCANARY":1}  \t \n  ' > "$WORK/wh-ws"
for n in 1 2 3 4; do
  for b in bin crlf ws; do
    S0=$(useq)
    hook6 202 "$n" "$WORK/wh-$b" "$(NOW)" plain
    [[ "$(js "d['sha256'] + ' ' + str(d['bytes'])")" == "$(sha256sum "$WORK/wh-$b" | cut -d' ' -f1) $(wc -c < "$WORK/wh-$b" | tr -d ' ')" ]] \
      || fail "WH-01: ${RP[$n]} $b body not byte-exact upstream: $(cat "$BODY")"
    [[ "$(useq)" == $((S0 + 1)) ]] || fail "WH-01: upstream count after ${RP[$n]} $b"
  done
done
pass "WH-01 / §16.2 [CI]: 4 providers x 3 bodies (4 KiB random + non-UTF-8 bytes, CRLF, trailing whitespace) verify through Envoy (202) and reach upstream-webhook byte-exact (sha256): per-route with_request_body buffers and pack_as_bytes delivers raw_body with the filter-level field unset"
result "p6-ci-per-route-with-request-body: buffering enabled by ExtAuthzPerRoute.check_settings.with_request_body alone (filter-level with_request_body unset): every signed non-empty body verified; fallback not needed"
sigh 1 "$WORK/wh-bin" "$(NOW)" plain
code=$(post6 /webhooks/github "$WORK/wh-bin" -H 'Transfer-Encoding: chunked')
[[ "$code" == 202 && "$(js "d['sha256']")" == "$(sha256sum "$WORK/wh-bin" | cut -d' ' -f1)" ]] || fail "WH-01: chunked binary body -> $code $(cat "$BODY")"
pass "WH-01: the same binary body sent chunked verifies (202) and arrives byte-exact"
for n in 1 2 3 4; do
  sigh "$n" "$WORK/wh-bin" "$(NOW)" plain
  python3 -c 'import sys; b=bytearray(open(sys.argv[1],"rb").read()); b[100]^=1; open(sys.argv[2],"wb").write(b)' "$WORK/wh-bin" "$WORK/wh-bin1"
  S0=$(useq)
  N0=$(plines)
  code=$(post6 "${RP[$n]}" "$WORK/wh-bin1")
  [[ "$code" == 401 ]] || fail "WH-01: ${RP[$n]} one byte changed -> $code"
  [[ "$(useq)" == "$S0" ]] || fail "WH-01: a tampered body reached the upstream"
  sleep 0.5
  [[ "$(sj "$(since "$N0")" "d['reasons'][0]")" == wh_signature_mismatch ]] || fail "WH-01: reason $(since "$N0")"
done
pass "WH-01: one body byte flipped after signing -> 401 (wh_signature_mismatch) for every provider, upstream count unchanged"

# ------------------------------------------------------------------ WH-13
echo "== WH-13: Stripe and Standard Webhooks signatures from Python hmac, with extra entries / unknown versions"
printf '{"id":"evt_P6BODYCANARY","object":"event"}' > "$WORK/wh13"
hook6 202 2 "$WORK/wh13" "$(NOW)" plain
hook6 202 2 "$WORK/wh13" "$(( $(NOW) + 1 ))" extra
grep -q ',v0=.*,secret=.*,destination=' "$WORK/p6h" || fail "WH-13: stripe extra variant not sent"
hook6 202 4 "$WORK/wh13" "$(NOW)" plain
hook6 202 4 "$WORK/wh13" "$(( $(NOW) + 1 ))" extra
grep -q 'Webhook-Signature: v2,.* v1a,.* v1,.* v1,' "$WORK/p6h" || fail "WH-13: standard extra variant not sent"
pass "WH-13: Python-hmac Stripe (t,v1; and v0, a wrong v1, secret=, destination= ignored) and Standard Webhooks (v1; and v2, v1a and a wrong v1 ignored) signatures verify through Envoy"

# ------------------------------------------------------------------ WH-04
echo "== WH-04: missing / malformed / invalid signature -> 401, uniform body, upstream untouched"
printf 'P6BODYCANARY wh-04' > "$WORK/wh04"
S0=$(useq)
N0=$(plines)
: > "$WORK/p6h"
c1=$(post6 /webhooks/stripe "$WORK/wh04"); b1=$(masked); k1=$(kind 401)
printf 'Stripe-Signature: t=abc,v1=zz\n' > "$WORK/p6h"
c2=$(post6 /webhooks/stripe "$WORK/wh04"); b2=$(masked)
sigh 2 "$WORK/wh04" "$(NOW)" wrongsecret
c3=$(post6 /webhooks/stripe "$WORK/wh04"); b3=$(masked)
: > "$WORK/p6h"
c4=$(post6 /webhooks/github "$WORK/wh04"); b4=$(masked)
printf 'X-Hub-Signature-256: sha256=%s\n' "$(openssl rand -hex 32)" > "$WORK/p6h"
c5=$(post6 /webhooks/github "$WORK/wh04"); b5=$(masked)
[[ "$c1 $c2 $c3 $c4 $c5" == "401 401 401 401 401" ]] || fail "WH-04: statuses $c1 $c2 $c3 $c4 $c5"
[[ "$b1" == "$b2" && "$b1" == "$b3" && "$b1" == "$b4" && "$b1" == "$b5" ]] || fail "WH-04: bodies differ: $b1 | $b2 | $b3 | $b4 | $b5"
[[ "$k1" == gateway_error || "$k1" == policy:unauthorized ]] || fail "WH-04: undocumented 401 body $k1"
[[ "$(useq)" == "$S0" ]] || fail "WH-04: upstream count moved"
sleep 0.5
R=$(sj "$(since "$N0")" "','.join(d['reasons'])")
[[ "$R" == "wh_signature_missing,wh_signature_malformed,wh_signature_mismatch,wh_signature_missing,wh_signature_mismatch" ]] || fail "WH-04: reasons $R"
pass "WH-04: missing, malformed and wrong-secret Stripe signatures and missing/wrong GitHub signatures -> 401 with one identical body ($k1); upstream receipt count unchanged; reasons only in the policy log ($R)"
result "p6-wh04-401-body: $k1 $b1"

# ------------------------------------------------------------------ WH-03
echo "== WH-03: timestamp window, exact resend, re-signed retry; GitHub has no replay check"
printf '{"P6BODYCANARY":"wh-03"}' > "$WORK/wh03"
N0=$(plines)
hook6 401 2 "$WORK/wh03" "$(( $(NOW) - 400 ))" plain
hook6 401 3 "$WORK/wh03" "$(( $(NOW) + 400 ))" plain
hook6 401 4 "$WORK/wh03" "$(( $(NOW) - 400 ))" plain
S0=$(useq)
for n in 2 3 4; do
  hook6 202 "$n" "$WORK/wh03" "$(NOW)" plain wh03-id-$n
  code=$(post6 "${RP[$n]}" "$WORK/wh03")
  [[ "$code" == 401 ]] || fail "WH-03: exact resend on ${RP[$n]} -> $code"
done
[[ "$(useq)" == $((S0 + 3)) ]] || fail "WH-03: resends reached the upstream"
hook6 202 4 "$WORK/wh03" "$(( $(NOW) + 1 ))" plain wh03-id-4
hook6 202 2 "$WORK/wh03" "$(( $(NOW) + 1 ))" plain
sleep 0.5
R=$(sj "$(since "$N0")" "','.join(d['reasons'])")
[[ "$R" == "wh_timestamp_out_of_window,wh_timestamp_out_of_window,wh_timestamp_out_of_window,wh_replayed,wh_replayed,wh_replayed" ]] \
  || fail "WH-03: deny reasons $R"
pass "WH-03: |now-ts| = 400 s > 300 -> 401 (stripe, slack, standard); exact resend -> 401 wh_replayed (stripe, slack, standard; upstream saw each once); re-signed retry with the same webhook-id and a new timestamp -> 202"
sigh 1 "$WORK/wh03" "$(NOW)" plain
c1=$(post6 /webhooks/github "$WORK/wh03"); c2=$(post6 /webhooks/github "$WORK/wh03")
[[ "$c1 $c2" == "202 202" ]] || fail "WH-03: github resend -> $c1 $c2"
pass "WH-03: github (no signed timestamp) has no replay check: the same delivery twice -> 202 202 (documented, ADR-0019 §6)"

# ------------------------------------------------------------------ WH-05
echo "== WH-05: bodies over max_body_bytes (1024 on /webhooks/small) -> 413 before any Check; other routes stream"
head -c 1024 /dev/urandom > "$WORK/wh05-1024"
head -c 1025 /dev/urandom > "$WORK/wh05-1025"
head -c 4096 /dev/urandom > "$WORK/wh05-4096"
hook6 202 5 "$WORK/wh05-1024" "$(NOW)" plain
pass "WH-05: a signed body of exactly max_body_bytes (1024) verifies (202)"
S0=$(useq)
N0=$(plines)
sigh 5 "$WORK/wh05-1025" "$(NOW)" plain
c1=$(post6 /webhooks/small "$WORK/wh05-1025"); k1=$(kind 413)
sigh 5 "$WORK/wh05-4096" "$(NOW)" plain
c2=$(post6 /webhooks/small "$WORK/wh05-4096" -H 'Transfer-Encoding: chunked'); k2=$(kind 413)
[[ "$c1 $c2" == "413 413" ]] || fail "WH-05: Content-Length 1025 / chunked 4096 -> $c1 $c2"
[[ "$k1" == gateway_error && "$k2" == gateway_error ]] || fail "WH-05: 413 bodies $k1 / $k2 (want the gateway_error envelope)"
sleep 0.5
[[ "$(sj "$(since "$N0")" "d['checks']")" == 0 ]] || fail "WH-05: the policy service saw a Check for an oversized body: $(since "$N0")"
[[ "$(useq)" == "$S0" ]] || fail "WH-05: an oversized body reached the upstream"
pass "WH-05: Content-Length 1025 and chunked 4096 (signed) -> 413 {gateway_error, 413, request_id}; no Check reached the policy service; upstream count unchanged"
result "p6-ci-413-body: Content-Length=$k1 chunked=$k2 (§16.2 [CI]: the §3 local_reply body format applies to ext_authz's 413)"
L5 send "$PORT" "$H6" /webhooks/small cl 4096 0 0 5 > "$WORK/wh05-decl"
result "p6-wh05-declared-only: Content-Length 4096 with no body sent -> $(jp "$WORK/wh05-decl" "d['status'] + ' after ' + str(d['elapsed_ms']) + ' ms, upstream=' + str(d['upstream'])")"
[[ "$(jp "$WORK/wh05-decl" "d['upstream']")" == None ]] || fail "WH-05: declared-only oversized request answered by the upstream"
L5 send "$PORT" "$H6" /webhooks/github cl 1048576 524288 0 3 > "$BODY"
[[ "$(jp "$BODY" "d['status']")" == none ]] || fail "WH-05: webhook route answered before its body was complete: $(cat "$BODY") (want no answer: buffered for the Check)"
L5 send "$PORT" "$H6" /webhooks/plain cl $((2 * 1048576)) $((1048576 + 131072)) 0 10 > "$BODY"
[[ "$(jp "$BODY" "d['status'] + ' ' + str(d['upstream'])")" == "413 webhook" ]] || fail "WH-05: /webhooks/plain did not stream: $(cat "$BODY")"
pass "WH-05: a webhook route holds an unfinished 1 MiB body (buffered for the Check); the route without the policy streams (upstream-webhook answered its own 413 after 1.125 MiB of a 2 MiB body)"

echo "== §16.1: a 4 MiB body reaches the policy service (MaxRecvMsgSize 4 MiB + 64 KiB)"
head -c 4194304 /dev/urandom > "$WORK/wh-4m"
N0=$(plines)
sigh 8 "$WORK/wh-4m" "$(NOW)" plain
code=$(post6 /webhooks/big "$WORK/wh-4m")
sleep 0.5
S=$(since "$N0")
R="denies=$(sj "$S" "','.join(d['reasons'])") allows=$(sj "$S" "d['allows']")"
[[ "$code" == 413 && "$(hdr x-upstream-instance)" == webhook && "$R" == "denies= allows=1" ]] \
  || fail "§16.1: 4 MiB signed body -> $code upstream=$(hdr x-upstream-instance) reasons=$R (want the policy to allow it and upstream-webhook to answer its own 413)"
pass "§16.1: a signed 4,194,304-byte body on a route with max_body_bytes 4 MiB is verified (decision ok) and forwarded (upstream-webhook answers its own 1 MiB 413)"

# ------------------------------------------------------------------ PS-08
echo "== PS-08 additions (§16.6): ACL as apishield_policy"
r1=$(pcli SET whsec:x v); r2=$(pcli SET apikey:x v); r3=$(pcli SET whreplay:x 1 NX PX 1000); r4=$(pcli GET "whsec:$ENV_P6:$(L6 pid 1)")
[[ "$r1" == *NOPERM* && "$r2" == *NOPERM* ]] || fail "PS-08: SET whsec:x -> $r1; SET apikey:x -> $r2 (want NOPERM)"
[[ "$r3" == OK ]] || fail "PS-08: SET whreplay:x 1 NX PX 1000 -> $r3"
[[ "$r4" == "$(rec6 1)" ]] || fail "PS-08: GET whsec:* as apishield_policy"
pass "PS-08: as apishield_policy, SET whsec:x and SET apikey:x -> NOPERM; SET whreplay:x 1 NX PX 1000 -> OK; GET whsec:* works"

# ------------------------------------------------------------------ WH-08
echo "== WH-08: undecryptable record -> 503; record copied to another policy -> 401; Redis down -> 503"
printf '{"P6BODYCANARY":"wh-08"}' > "$WORK/wh08"
S0=$(useq)
N0=$(plines)
[[ "$(rcli SET "whsec:$ENV_P6:$(L6 pid 2)" "$(rec6 foreign)")" == OK ]] || fail "WH-08: SET foreign record"
sigh 2 "$WORK/wh08" "$(NOW)" plain
code=$(post6 /webhooks/stripe "$WORK/wh08"); k503=$(kind 503)
[[ "$code" == 503 ]] || fail "WH-08: record sealed under another key -> $code"
[[ "$(rcli SET "whsec:$ENV_P6:$(L6 pid 5)" "$(rec6 2)")" == OK ]] || fail "WH-08: copy route 2's record under policy 5's key"
code=$(post6 /webhooks/small "$WORK/wh08")
[[ "$code" == 401 ]] || fail "WH-08: route-2 record copied under policy 5's key, request signed with route 2's secret -> $code"
sleep 0.5
R=$(sj "$(since "$N0")" "','.join(d['reasons'])")
[[ "$R" == "wh_secret_undecryptable,wh_record_invalid" ]] || fail "WH-08: reasons $R"
[[ "$(useq)" == "$S0" ]] || fail "WH-08: upstream reached"
seed6
hook6 202 2 "$WORK/wh08" "$(( $(NOW) + 1 ))" plain
pass "WH-08: stripe record sealed under another APISHIELD_WEBHOOK_SECRET_KEY -> 503 wh_secret_undecryptable ($k503); stripe record copied to policy 5's key -> 401 wh_record_invalid even with the right secret; reseeded -> 202"
N0=$(plines)
dc pause redis >/dev/null
sigh 2 "$WORK/wh08" "$(( $(NOW) + 2 ))" plain
read -r c t <<<"$(curl -sS -o "$BODY" -w '%{http_code} %{time_total}' --max-time 5 -H "Host: $H6" -X POST --data-binary "@$WORK/wh08" \
  -H "$(sed -n 1p "$WORK/p6h")" "$GW/webhooks/stripe" || true)"
dc unpause redis >/dev/null
[[ "$c" == 503 ]] || fail "WH-08: Redis paused -> $c"
dc stop -t 2 redis >/dev/null
sigh 2 "$WORK/wh08" "$(( $(NOW) + 3 ))" plain
c2=$(post6 /webhooks/stripe "$WORK/wh08")
dc start redis >/dev/null
dc up -d --wait --wait-timeout 60 redis >/dev/null || fail "redis not healthy after restart"
[[ "$c2" == 503 ]] || fail "WH-08: Redis stopped -> $c2"
sleep 0.5
R=$(sj "$(since "$N0")" "','.join(d['reasons'])")
[[ "$R" == "redis_unavailable,redis_unavailable" ]] || fail "WH-08: Redis-down reasons $R"
seed6
hook6 202 2 "$WORK/wh08" "$(( $(NOW) + 4 ))" plain
pass "WH-08: Redis paused (hung) -> 503 in ${t}s, Redis stopped -> 503 (redis_unavailable both); Redis back and records rewritten -> 202"

# ------------------------------------------------------------------ WH-07
echo "== WH-07 (gateway side): no secret, signature, key or body in logs, config or Redis plaintext"
policy_logs > "$WORK/p6-policy.log"
dc logs --no-color --no-log-prefix envoy > "$WORK/p6-envoy.log" 2>&1
admin /config_dump > "$WORK/p6-dump.json"
# Pure decimal values (signed timestamps) are not secrets and could occur by chance in hex digests.
{ cat "$WORK/p6sigs"; python3 -c 'import json,sys; [print(v) for v in json.load(open(sys.argv[1])).values()]' "$WORK/p6secrets.json"; printf '%s\n' "$WHKEY" "$OTHERKEY" P6BODYCANARY CANARYk09; } \
  | grep -vE '^[0-9]*$' | sort -u > "$WORK/p6canaries"
leaks=0
while IFS= read -r s; do
  for f in "$WORK/p6-policy.log" "$WORK/p6-envoy.log" "$WORK/p6-dump.json"; do
    if grep -qF -- "$s" "$f"; then echo "LEAK in $(basename "$f"): ${s:0:12}…" >&2; leaks=$((leaks + 1)); fi
  done
done < "$WORK/p6canaries"
for k in $(rcli --scan --pattern 'whsec:*'); do rcli GET "$k"; done > "$WORK/p6-redis.txt"
python3 -c 'import json,sys; [print(v) for v in json.load(open(sys.argv[1])).values()]' "$WORK/p6secrets.json" > "$WORK/p6plain"
while IFS= read -r s; do grep -qF -- "$s" "$WORK/p6-redis.txt" && { echo "LEAK in Redis: ${s:0:12}…" >&2; leaks=$((leaks + 1)); }; done < "$WORK/p6plain"
[[ $leaks == 0 ]] || fail "WH-07: $leaks canary values found"
grep -q '"wh_provider":"stripe"' "$WORK/p6-policy.log" || fail "WH-07: wh_provider not logged"
pass "WH-07 (gateway): $(wc -l < "$WORK/p6canaries" | tr -d ' ') canaries (secrets, signature header values, APISHIELD_WEBHOOK_SECRET_KEY, body markers) absent from policy logs, Envoy logs and the config dump; whsec:* values in Redis hold no plaintext secret; decision lines carry wh_provider"

echo "== P6 end: Envoy still healthy"
admin /ready >/dev/null || fail "Envoy /ready"
[[ -z "$(dc ps --status exited -q envoy policy)" ]] || fail "envoy or policy exited"
pass "Envoy /ready and the policy service still running after the Phase 6 checks"

echo
echo "PHASE 6 GATEWAY SMOKE CHECKS PASSED"
