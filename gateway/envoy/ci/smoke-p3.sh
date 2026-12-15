# shellcheck shell=bash
# Phase 3 gateway smoke (GATEWAY_CONTRACT §13). Sourced by smoke.sh after the
# Phase 2 checks, on the same running stack and with the same helpers
# (dc, admin, sv, publish, wait_version, wait_version_cds, pass, result, fail).
#
# Item ids refer to docs/TEST_MATRIX.md and the §13.13 [CI] checklist.

HX=dev.storefront.acme.localhost    # §13.11 worked-example environment
HS=smoke3.gateway.ci.localhost      # smoke environment S
HB=envb.gateway.ci.localhost        # smoke environment B
ENV_X=01938f4e-1a00-7000-8000-00000000a003
ENV_S=01938f4e-1a00-7000-8000-00000000a0f1
ENV_B=01938f4e-1a00-7000-8000-00000000a0f2
ECDS='extension_config_discovery\.http_filter\.envoy\.filters\.http\.jwt_authn'
SECRETS="$WORK/secrets.txt"
: > "$SECRETS"

L() { python3 "$CI/p3lib.py" "$@"; }
LOAD() { python3 "$CI/p3load.py" "$@"; }
tok() { local t; t=$(L token "$WORK" "$1"); echo "$t" >> "$SECRETS"; echo "$t"; }
ecds() { local v; v=$(sv "$ECDS\.$1" || true); echo "${v:-0}"; }
rcli() { dc exec -T redis redis-cli --no-auth-warning --user smoke_admin --pass "$ADMIN_PW" "$@"; }
# reqh HOST PATH [curl args...] — prints the status; body in $BODY, headers in $WORK/hdr
reqh() { local h=$1 p=$2; shift 2; curl -sS -D "$WORK/hdr" -o "$BODY" -w '%{http_code}' --max-time 10 -H "Host: $h" "$@" "$GW$p"; }
want() { local w=$1; shift; local got; got=$(reqh "$@") || true; [[ "$got" == "$w" ]] || fail "$* -> $got, want $w"; }
hdr() { { grep -i "^$1:" "$WORK/hdr" || true; } | head -1 | cut -d' ' -f2- | tr -d '\r'; }
hdrcount() { grep -ci "^$1:" "$WORK/hdr" || true; }
# timed HOST PATH [curl args] — prints "status seconds"
timed() { local h=$1 p=$2; shift 2; curl -sS -o "$BODY" -w '%{http_code} %{time_total}' --max-time 10 -H "Host: $h" "$@" "$GW$p" || true; }
# creq CLIENT [curl args...] URL — request from a client container; status printed, body in $BODY, headers in $WORK/hdr
creq() {
  local c=$1; shift
  dc exec -T "$c" curl -sS --max-time 5 -D /tmp/h -o /tmp/b -w '%{http_code}' "$@" || true
  dc exec -T "$c" cat /tmp/b > "$BODY" 2>/dev/null || true
  dc exec -T "$c" cat /tmp/h > "$WORK/hdr" 2>/dev/null || true
}
masked() { python3 -c 'import json,sys; b=json.load(open(sys.argv[1])); e=b.get("error",{}); e.pop("request_id",None); print(json.dumps(b,sort_keys=True))' "$BODY"; }
# kind STATUS — "gateway_error" (§3 local_reply_config body), "policy:<code>"
# (§13.7.4 body kept), or OTHER (fails the caller's assertion)
kind() {
  python3 - "$BODY" "$1" <<'PY'
import json, sys
try:
    b = json.load(open(sys.argv[1]))
except Exception:
    print("OTHER:non-json"); sys.exit()
e = b.get("error", {}) if isinstance(b, dict) else {}
if (isinstance(b, dict) and set(b) == {"error"} and e.get("code") == "gateway_error"
        and str(e.get("status")) == sys.argv[2] and set(e) == {"code", "status", "request_id"}):
    print("gateway_error")
elif b in ({"error": {"code": "unauthorized"}}, {"error": {"code": "rate_limited"}}, {"error": {"code": "unavailable"}}):
    print("policy:" + e["code"])
else:
    print("OTHER:" + json.dumps(b)[:200])
PY
}
# deny_body STATUS LABEL — the body must be one of the two documented shapes
# (§13.7.4); records which one and whether it leaks anything internal.
deny_body() {
  local k; k=$(kind "$1")
  [[ "$k" == gateway_error || "$k" == policy:* ]] || fail "$2: undocumented $1 body: $k"
  ! grep -qiE 'svc_|iss_|rt_|env_|jwt|upstream|policy|redis|grpc|envoy' "$BODY" || fail "$2: body leaks internal detail: $(cat "$BODY")"
  result "body-$2: status=$1 body=$k content-type-headers=$(hdrcount content-type) retry-after=$(hdr retry-after)"
}
# local_reply STATUS LABEL — Envoy-generated replies must carry the §3 body
local_reply() {
  local k; k=$(kind "$1")
  [[ "$k" == gateway_error ]] || fail "$2: local reply not rewritten by local_reply_config: $k"
  result "body-$2: status=$1 body=gateway_error www-authenticate=$(hdr www-authenticate)"
}
compdigest() { # ENV FRAG [ENV FRAG]... — §5.4 composition digest
  python3 - "$@" <<'PY'
import hashlib, sys
a = sys.argv[1:]
pairs = sorted(zip(a[0::2], a[1::2]))
print(hashlib.sha256("".join(e + ":" + hashlib.sha256(open(f, "rb").read()).hexdigest() + "\n"
                             for e, f in pairs).encode()).hexdigest())
PY
}
# newkey ENV CONSUMER EXPIRES|null [exat] — generate a key, write its §13.5.3 record, print the key
newkey() {
  local j k p d rec
  j=$(L apikey "$1" "$PEPPER")
  read -r k p d < <(python3 -c 'import json,sys; d=json.loads(sys.argv[1]); print(d["key"], d["prefix"], d["digest"])' "$j")
  rec=$(L record "$2" "$1" "$d" "$3")
  printf '%s\n%s\n' "$k" "$d" >> "$SECRETS"
  if [[ "${4:-}" == exat ]]; then r=$(rcli SET "apikey:$1:$p" "$rec" EXAT "$3"); else r=$(rcli SET "apikey:$1:$p" "$rec"); fi
  [[ "$r" == OK ]] || fail "redis SET apikey:$1:$p -> $r"
  echo "$k"
}
keyprefix() { cut -d_ -f3 <<<"$1"; }
policy_logs() { dc logs --no-color --no-log-prefix policy 2>/dev/null; }
cid() { printf '01938f4e-1a00-7000-8000-0000000f%04x' "$1"; }
hits() { want 200 "$HS" "/s/hitcount/$1"; js "d['count']"; }

echo
echo "################ Phase 3 (GATEWAY_CONTRACT §13) ################"

echo "== P3 setup: runtime RSA keys, smoke fragments, §13.11 worked example"
L smoke "$WORK" "fd00:a5:6::"
FX=$FIX/p3-example-fragment.json
[[ "$(L digest "$FX")" == af3f8f69e23ba81ad7d095d9dcedd540d8390595e5ee6b5456abcd676713d43c && "$(wc -c < "$FX" | tr -d ' ')" == 4396 ]] \
  || fail "fixtures/p3-example-fragment.json is not the §13.11 fragment"
pass "§13.11 fragment fixture: 4,396 canonical bytes, digest af3f8f69…"
[[ "$(L digest gateway/envoy/empty/jwt.json)" == ccf76d1ba7bd973200c476f799ab564746078293662f0cde5ea46cdc4d159273 ]] \
  || fail "gateway/envoy/empty/jwt.json is not the §13.3 empty file"
pass "empty/jwt.json is byte-exact (§13.3, sha256 ccf76d1b…)"
VX=$(compdigest "$ENV_X" "$FX")
[[ "$VX" == f4a8d07b5a228be10d47718bec864e670e0d4bfcee5d6bc014f27746d94ba7eb ]] || fail "composition digest $VX"
mkdir -p "$WORK/x" "$WORK/all"
L compose "$FX" "$WORK/x" "$VX"
[[ "$(L digest "$WORK/x/jwt.json")" == d573a29b8772671e34bfa5d359a99d6817c649b9dc301d330d1bbb2af306c291 ]] \
  || fail "composed jwt.json differs from §13.11"
pass "composition digest f4a8d07b… and jwt.json sha256 d573a29b… match §13.11"
VALL=$(compdigest "$ENV_X" "$FX" "$ENV_S" "$WORK/frag-s.json" "$ENV_B" "$WORK/frag-b.json")
L compose "$FX" "$WORK/frag-s.json" "$WORK/frag-b.json" "$WORK/all" "$VALL"

# ---------------------------------------------------------------- ECDS
echo "== GW-ECDS-01 / §13.13 item 1: jwt_authn over filesystem ECDS"
admin /stats -G --data-urlencode "filter=^extension_config_discovery\." > "$BODY"
result "ecds-stats-at-boot: $(tr '\n' ' ' < "$BODY")"
L0=$(ecds config_reload); F0=$(ecds config_fail)
[[ "$F0" == 0 ]] || fail "config_fail=$F0 at boot with the empty jwt.json"
admin /config_dump -G --data-urlencode resource=ecds_filters > "$WORK/ecds0.json" || true
ecds_version() {
  python3 - "$1" <<'PY'
import json, sys
try:
    d = json.load(open(sys.argv[1]))
except Exception:
    print("UNAVAILABLE"); sys.exit()
def walk(o):
    if isinstance(o, dict):
        if "version_info" in o and "envoy.filters.http.jwt_authn" in json.dumps(o):
            yield o["version_info"]
        for v in o.values():
            yield from walk(v)
    elif isinstance(o, list):
        for v in o:
            yield from walk(v)
v = list(walk(d))
print(v[0] if v else "NONE")
PY
}
result "ecds-config-dump-resource: /config_dump?resource=ecds_filters -> version_info=$(ecds_version "$WORK/ecds0.json") keys=$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print([sorted(c.keys()) for c in d.get("configs",[])][:1])' "$WORK/ecds0.json" 2>/dev/null || echo n/a)"
result "ecds-version_text-or-update_rejected: $(admin /stats -G --data-urlencode "filter=(ecds|extension_config_discovery).*(version_text|update_rejected|update_success)" | tr '\n' ' ' || true)<end>"
pass "Envoy booted and is ready with the empty jwt.json via ECDS (config_reload=$L0, config_fail=0): an empty JwtAuthentication is valid"

echo "== GW-UP-08 / §13.13 item 13: CDS with a health-checked cluster is observed within the 15 s deadline"
t0=$(date +%s%N)
publish "$WORK/x/cds.json" cds.json
wait_version_cds "$VX" || fail "CDS with health_checks not accepted within 15 s"
warm_ms=$(( ($(date +%s%N) - t0) / 1000000 ))
pass "CDS (§13.11 cluster, health check interval 10 s) accepted in ${warm_ms} ms (< 15000)"
result "gw-up-08-warming-ms: $warm_ms"

echo "== GW-JWT-13: a jwt route whose requirement is not loaded (default/empty jwt.json) -> 403"
# Deliberately RDS before jwt.json (the reverse of §13.3 ordering) to observe the fail-closed default.
publish "$WORK/x/rds.json" rds.json
wait_version "$VX" || fail "§13.11 RDS not accepted"
VTOK=$(tok valid)
want 403 "$HX" /v1/echo
want 403 "$HX" /v1/echo -H "Authorization: Bearer $VTOK"
local_reply 403 jwt-requirement-not-loaded
pass "GW-JWT-13: requirement absent from the loaded config -> 403 (never 2xx)"

publish "$WORK/x/jwt.json" jwt.json
for i in $(seq 1 60); do [[ "$(ecds config_reload)" -gt "$L0" ]] && break; sleep 0.25; done
[[ "$(ecds config_reload)" -gt "$L0" ]] || fail "jwt.json rename not observed (config_reload stayed $L0): ECDS path_config_source does not reload -> LDS fallback (§13.3)"
[[ "$(ecds config_fail)" == "$F0" ]] || fail "valid jwt.json counted as config_fail"
admin /config_dump -G --data-urlencode resource=ecds_filters > "$WORK/ecds1.json" || true
ev=$(ecds_version "$WORK/ecds1.json")
result "ecds-config-dump-version-after-load: $ev (expected $VX)"
if [[ "$ev" != UNAVAILABLE && "$ev" != NONE ]]; then [[ "$ev" == "$VX" ]] || fail "ECDS config_dump version_info $ev != $VX"; fi
want 401 "$HX" /v1/echo
local_reply 401 jwt-missing-token
want 401 "$HX" /v1/echo -H "Authorization: Bearer $VTOK"
pass "GW-ECDS-01: rename of jwt.json reloads ECDS (config_reload $L0 -> $(ecds config_reload), config_fail 0); per-route key envoy.filters.http.jwt_authn selects iss_…e001 (401, no longer 403)"

echo "== publish the smoke composition (§13.11 env + smoke envs S and B), §13.3 order: CDS, JWT, RDS"
publish "$WORK/all/cds.json" cds.json
wait_version_cds "$VALL" || fail "smoke CDS not accepted"
L1=$(ecds config_reload)
publish "$WORK/all/jwt.json" jwt.json
for i in $(seq 1 60); do [[ "$(ecds config_reload)" -gt "$L1" ]] && break; sleep 0.25; done
[[ "$(ecds config_reload)" -gt "$L1" && "$(ecds config_fail)" == "$F0" ]] || fail "smoke jwt.json not reloaded"
publish "$WORK/all/rds.json" rds.json
wait_version "$VALL" || fail "smoke RDS not accepted"
VTOK=$(tok valid)
want 200 "$HS" /s/jwt -H "Authorization: Bearer $VTOK"
pass "smoke composition applied (version $VALL); a runtime-signed RS256 token is accepted"

echo "== GW-ECDS-01: invalid jwt.json is rejected (config_fail +1) and the previous config is kept"
python3 - "$WORK/all/jwt.json" "$WORK" <<'PY'
import json, sys, os
src, work = sys.argv[1], sys.argv[2]
d = json.load(open(src))
tc = d["resources"][0]["typed_config"]
bad1 = json.loads(json.dumps(d)); p = next(iter(bad1["resources"][0]["typed_config"]["providers"].values()))
p["clock_skew_seconds"] = "not-a-number"
bad2 = json.loads(json.dumps(d)); bad2["resources"][0]["typed_config"]["requirement_map"]["iss_deadbeef"] = {"provider_name": "iss_deadbeef"}
for n, b in (("jwt-bad-type.json", bad1), ("jwt-bad-provider.json", bad2)):
    b["version_info"] = "bad-" + n
    open(os.path.join(work, n), "w").write(json.dumps(b, sort_keys=True, separators=(",", ":")))
PY
for bad in jwt-bad-type.json jwt-bad-provider.json; do
  f1=$(ecds config_fail)
  publish "$WORK/$bad" jwt.json
  for i in $(seq 1 60); do [[ "$(ecds config_fail)" -gt "$f1" ]] && break; sleep 0.25; done
  [[ "$(ecds config_fail)" -gt "$f1" ]] || fail "$bad not counted as config_fail"
  want 200 "$HS" /s/jwt -H "Authorization: Bearer $VTOK"
  want 401 "$HS" /s/jwt
  [[ -z "$(dc ps --status exited -q envoy)" ]] || fail "envoy exited after $bad"
  pass "GW-ECDS-01: $bad -> config_fail +1, previous providers still enforced (valid token 200, no token 401)"
done
publish "$WORK/all/jwt.json" jwt.json   # LKG bytes back on disk (§7.3 invariant)
sleep 1
want 200 "$HS" /s/jwt -H "Authorization: Bearer $VTOK"

# ------------------------------------------------------------- API keys
echo "== PS-03: policy service has no TCP listener; policy-socket mounted only in policy (rw) and envoy (ro)"
PC=$(dc ps -q policy)
# Same netns and pid namespace, same uid as the service (no extra capabilities):
# /proc/net/* lists every socket in the netns; /proc/1/fd maps the policy
# process's own sockets. Docker's embedded DNS (127.0.0.11) lives in every
# user-network netns but belongs to dockerd, not to the policy process.
docker run --rm --user 65532:65532 --network "container:$PC" --pid "container:$PC" golang:1.27.4-trixie \
  sh -c 'for f in tcp tcp6 udp udp6; do sed "1d;s/^/$f /" /proc/net/$f; done; echo FD; ls -l /proc/1/fd' > "$WORK/net" \
  || fail "PS-03: could not inspect the policy netns"
python3 - "$WORK/net" <<'PY' > "$WORK/ps03" || fail "PS-03: $(cat "$WORK/ps03")"
import re, sys
net, fd = open(sys.argv[1]).read().split("FD\n", 1)
own = set(re.findall(r"socket:\[(\d+)\]", fd))
if not own:
    print("no sockets visible in /proc/1/fd (wrong pid namespace?)"); sys.exit(1)
listen, mine = [], []
for l in net.splitlines():
    f = l.split()
    kind, local, st, inode = f[0], f[2], f[4], f[10]
    is_listen = (kind.startswith("tcp") and st == "0A") or (kind.startswith("udp") and st == "07")
    if is_listen:
        listen.append(kind + " " + local)
        if inode in own:
            mine.append(kind + " " + local)
    elif inode in own and kind.startswith("tcp") and st == "0A":
        mine.append(kind + " " + local)
others = [x for x in listen if not x.split()[1].startswith("0B00007F:")]
if mine or others:
    print("policy-owned listeners", mine, "non-Docker-DNS listeners", others); sys.exit(1)
print("netns listeners=%s (all 127.0.0.11, Docker DNS); policy process sockets=%d, none listening on TCP/UDP" % (listen, len(own)))
PY
result "ps-03-netns: $(cat "$WORK/ps03")"
mounts=$(for c in $(dc ps -aq); do docker inspect -f '{{.Name}} {{range .Mounts}}{{if eq .Name "'"${P}"'_policy-socket"}}rw={{.RW}}{{end}}{{end}}' "$c"; done | grep 'rw=' | sort)
echo "$mounts"
[[ "$mounts" == "/${P}-envoy-1 rw=false"$'\n'"/${P}-policy-1 rw=true" ]] || fail "policy-socket mounts: $mounts"
sockperm=$(docker run --rm -v "${P}_policy-socket:/v:ro" golang:1.27.4-trixie stat -c '%u:%g %a' /v /v/policy.sock)
[[ "$sockperm" == $'65532:65532 755\n65532:65532 666' ]] || fail "policy-socket owner/mode: $sockperm"
pass "PS-03: no TCP/UDP listener in the policy netns; policy-socket only in policy (rw) + envoy (ro); dir 65532 0755 (copy-up), socket 0666"

echo "== GW-KEY-01 / GW-KEY-10: valid key -> 200, upstream sees the verified consumer id and never x-api-key"
N0=$(policy_logs | wc -l | tr -d " ")
C_S1=$(cid 1); K_S1=$(newkey "$ENV_S" "$C_S1" null)
want 200 "$HS" /s/key -H "X-API-Key: $K_S1" -H "X-APIShield-Consumer-Id: $(cid 999)" \
  -H "Cookie: c=CANARYCOOKIE" -H "Authorization: Bearer CANARYAUTH" -H "X-Foo: CANARYFOO" -H "X-Request-Id: client-supplied-0001"
[[ "$(js "d['headers'].get('x-apishield-consumer-id')")" == "$C_S1" ]] || fail "consumer id header: $(js "d['headers']")"
[[ "$(js "d['api_key_present']")" == False ]] || fail "x-api-key reached the upstream"
[[ "$(js "d['reserved_header_names']")" == "['x-apishield-consumer-id']" ]] || fail "reserved headers upstream: $(js "d['reserved_header_names']")"
RID=$(js "d['headers']['x-request-id']")
[[ "$RID" != client-supplied-0001 ]] || fail "client x-request-id preserved"
pass "GW-KEY-01/GW-KEY-10/§13.13 item 12: 200; x-apishield-consumer-id = verified consumer (client copy replaced); no x-api-key upstream"

echo "== GW-KEY-09 / §13.13 item 4: what the Check carries"
sleep 1
policy_logs > "$WORK/policy.log"
python3 - "$WORK/policy.log" "$RID" "$N0" <<'PY' > "$WORK/k09" || fail "GW-KEY-09: $(cat "$WORK/k09")"
import json, sys
rid, n0 = sys.argv[2], int(sys.argv[3])
lines = []
for l in open(sys.argv[1]).readlines()[n0:]:
    try:
        lines.append(json.loads(l))
    except Exception:
        pass
cr = [d for d in lines if d.get("msg") == "check_request"]
dec = [d for d in lines if d.get("msg") == "decision"]
# smoke requests are sequential: the request above is the only Check since N0
if len(cr) != 1 or len(dec) != 1:
    print("expected exactly one check_request and one decision line since the request, got", len(cr), len(dec)); sys.exit(1)
cr, dec = cr[0], dec[0]
names = cr["header_names"]
for bad in ("cookie", "authorization", "x-foo", "x-apishield-consumer-id"):
    if bad in names:
        print("client header", bad, "reached the Check:", names); sys.exit(1)
if sorted(names) != ["x-api-key", "x-request-id"]:
    print("Check headers are not exactly x-api-key + the gateway x-request-id:", names); sys.exit(1)
if cr["request_id"] != rid:
    print("policy request_id", cr["request_id"], "!= gateway x-request-id", rid); sys.exit(1)
if "x-api-key" not in names:
    print("x-api-key missing from the Check:", names); sys.exit(1)
if dec["decision"] != "allow" or dec["status"] != 200 or dec["request_id"] != cr["request_id"]:
    print("decision", dec); sys.exit(1)
print("header_names=" + ",".join(names) + " source_present=" + str(cr["source_present"]) +
      " metadata_ns=" + ",".join(cr["metadata_namespaces"]) +
      " policy_request_id=" + cr["request_id"] + " gateway_x_request_id=" + rid)
PY
pass "GW-KEY-09: Check headers are exactly x-api-key + the gateway-generated x-request-id (no pseudo-headers, cookie, authorization, x-foo, client x-apishield-consumer-id); policy request_id == gateway x-request-id, client-supplied x-request-id replaced"
result "gw-key-09-check-headers: $(cat "$WORK/k09")"

echo "== GW-KEY-02: unknown / malformed / missing key -> 401 with identical bodies"
ETAG_S=${ENV_S: -8}
want 401 "$HS" /s/key; b_missing=$(masked); deny_body 401 key-missing
want 401 "$HS" /s/key -H "X-API-Key: ask_${ETAG_S}_ZZZZZZZZ_$(printf 'A%.0s' $(seq 1 43))"; b_unknown=$(masked)
want 401 "$HS" /s/key -H "X-API-Key: not-a-key"; b_malformed=$(masked)
want 401 "$HS" /s/key -H "X-API-Key: $K_S1, $K_S1"; b_dup=$(masked)
want 401 "$HS" /s/key -H "X-API-Key: ${K_S1:0:64}"; b_short=$(masked)
[[ "$b_missing" == "$b_unknown" && "$b_unknown" == "$b_malformed" && "$b_malformed" == "$b_dup" && "$b_dup" == "$b_short" ]] \
  || fail "401 bodies differ: $b_missing | $b_unknown | $b_malformed | $b_dup | $b_short"
[[ "$(hdrcount content-type)" == 1 ]] || fail "401 has $(hdrcount content-type) content-type headers"
pass "GW-KEY-02: missing, unknown, malformed, comma-duplicated and truncated keys -> 401, identical bodies (request_id masked)"

echo "== GW-KEY-03 (revoked = record deleted), KEY-06 (expired), revoked flag"
C_S2=$(cid 2); K_S2=$(newkey "$ENV_S" "$C_S2" null)
want 200 "$HS" /s/key -H "X-API-Key: $K_S2"
[[ "$(rcli DEL "apikey:$ENV_S:$(keyprefix "$K_S2")")" == 1 ]] || fail "DEL record"
want 401 "$HS" /s/key -H "X-API-Key: $K_S2"
pass "GW-KEY-03: record deleted (revoke) -> next request 401 (no cache)"
C_S3=$(cid 3); K_S3=$(newkey "$ENV_S" "$C_S3" null)
rec3=$(rcli GET "apikey:$ENV_S:$(keyprefix "$K_S3")")
rcli SET "apikey:$ENV_S:$(keyprefix "$K_S3")" "${rec3/\"revoked\":false/\"revoked\":true}" >/dev/null
want 401 "$HS" /s/key -H "X-API-Key: $K_S3"
pass "record with revoked=true -> 401 (row 7)"
C_S4=$(cid 4); K_S4=$(newkey "$ENV_S" "$C_S4" "$(( $(date +%s) - 10 ))")
want 401 "$HS" /s/key -H "X-API-Key: $K_S4"
pass "KEY-06/GW-KEY-04: expires_at in the past (record still in Redis) -> 401 (policy checks expires_at itself)"
C_S5=$(cid 5); EXP5=$(( $(date +%s) + 3 )); K_S5=$(newkey "$ENV_S" "$C_S5" "$EXP5" exat)
want 200 "$HS" /s/key -H "X-API-Key: $K_S5"
while [[ $(date +%s) -le $EXP5 ]]; do sleep 0.2; done
sleep 0.3
want 401 "$HS" /s/key -H "X-API-Key: $K_S5"
[[ "$(rcli EXISTS "apikey:$ENV_S:$(keyprefix "$K_S5")")" == 0 ]] || fail "EXAT record not dropped by Redis"
pass "KEY-06: SET … EXAT expires_at -> 200 before, 401 after expiry (Redis dropped the record)"

echo "== GW-KEY-07: environment A key on environment B -> 401"
want 401 "$HB" /s/key -H "X-API-Key: $K_S1"
C_B1=$(cid 11); K_B1=$(newkey "$ENV_B" "$C_B1" null)
want 200 "$HB" /s/key -H "X-API-Key: $K_B1"
want 401 "$HS" /s/key -H "X-API-Key: $K_B1"
pass "GW-KEY-07: env-S key on env-B route -> 401 and env-B key on env-S route -> 401 (each works in its own env)"

echo "== GW-KEY-06 (informational): latency unknown prefix vs known prefix + wrong secret"
lat() { local i; for i in $(seq 1 25); do curl -sS -o /dev/null -w '%{time_total}\n' -H "Host: $HS" -H "X-API-Key: $1" "$GW/s/key"; done | sort -n | sed -n 13p; }
m_unknown=$(lat "ask_${ETAG_S}_YYYYYYYY_$(printf 'B%.0s' $(seq 1 43))")
m_wrong=$(lat "${K_S1:0:22}$(printf 'C%.0s' $(seq 1 43))")
result "gw-key-06-median-seconds: unknown_prefix=$m_unknown known_prefix_wrong_secret=$m_wrong (not gated)"

echo "== GW-EXT-01: a route rendered WITHOUT ExtAuthzPerRoute is denied 503 and never forwarded"
want 503 "$HS" /s/noext
deny_body 503 no-ext-authz-per-route
[[ "$(hits noext)" == 0 ]] || fail "route without ExtAuthzPerRoute reached the upstream"
pass "GW-EXT-01: 503 (policy: context_invalid), upstream count 0"

# ------------------------------------------------------------------ JWT
echo "== GW-JWT-01..11, 14 (runtime RSA key, issuer $(python3 -c 'import sys; sys.path.insert(0,"'"$CI"'"); import p3lib; print(p3lib.SMOKE_ISS)'))"
want 200 "$HS" /s/jwt -H "Authorization: Bearer $VTOK" -H "X-APIShield-Jwt-Sub: forged"
[[ "$(js "d['headers'].get('x-apishield-jwt-sub')")" == user-1 ]] || fail "x-apishield-jwt-sub: $(js "d['headers']")"
[[ "$(js "d['authorization_present']")" == False ]] || fail "Authorization forwarded after verification (forward: false)"
[[ "$(js "d['reserved_header_names']")" == "['x-apishield-jwt-sub']" ]] || fail "reserved headers: $(js "d['reserved_header_names']")"
pass "GW-JWT-11: valid RS256 token -> 200; upstream sees only gateway-set x-apishield-jwt-sub=user-1 (forged copy replaced), no Authorization"
want 401 "$HS" /s/jwt; local_reply 401 jwt-no-token
pass "GW-JWT-01: no token -> 401"
for t in none hs256_pubkey hs256_n; do want 401 "$HS" /s/jwt -H "Authorization: Bearer $(tok $t)"; local_reply 401 "jwt-$t"; done
pass "GW-JWT-02/03: alg=none and HS256 signed with the RSA public key (PEM and modulus) -> 401"
for t in unknown_kid kid_traversal kid_sql attacker_kid_s1 jku x5u jwk_embedded; do want 401 "$HS" /s/jwt -H "Authorization: Bearer $(tok $t)"; local_reply 401 "jwt-$t"; done
pass "GW-JWT-04: unknown kid, traversal/SQL kid, attacker key under kid s1, jku, x5u, embedded jwk -> 401, generic body"
want 401 "$HS" /s/jwt -H "Authorization: Bearer $(tok wrong_iss)"
pass "GW-JWT-05: wrong iss -> 401"
for t in wrong_aud missing_aud; do
  c=$(reqh "$HS" /s/jwt -H "Authorization: Bearer $(tok $t)") || true
  [[ "$c" == 401 || "$c" == 403 ]] || fail "$t -> $c (must be 401 or 403, never 2xx)"
  local_reply "$c" "jwt-$t"
  result "gw-jwt-05-$t-status: $c"
done
pass "GW-JWT-05: wrong/missing aud -> 4xx (status recorded above), never 2xx"
IFS=. read -r th tp ts <<<"$VTOK"
tp2=$(python3 -c 'import base64,json,sys; p=json.loads(base64.urlsafe_b64decode(sys.argv[1]+"==")); p["sub"]="admin"; print(base64.urlsafe_b64encode(json.dumps(p,separators=(",",":")).encode()).rstrip(b"=").decode())' "$tp")
want 401 "$HS" /s/jwt -H "Authorization: Bearer $th.$tp2.$ts"
c10=${ts:10:1}; [[ "$c10" == A ]] && r10=B || r10=A
want 401 "$HS" /s/jwt -H "Authorization: Bearer $th.$tp.${ts:0:10}$r10${ts:11}"
want 401 "$HS" "/s/jwt?access_token=$VTOK"
want 401 "$HS" /s/jwt -H "Authorization: $VTOK"
pass "GW-JWT-09: tampered payload / tampered signature -> 401; token in ?access_token= or without 'Bearer ' -> 401 (only from_headers Authorization: Bearer)"
for t in expired_30 expired_50 nbf_30; do want 200 "$HS" /s/jwt -H "Authorization: Bearer $(tok $t)"; done
for t in expired_70 expired_120 nbf_120; do want 401 "$HS" /s/jwt -H "Authorization: Bearer $(tok $t)"; done
pass "GW-JWT-06: clock_skew_seconds=60: exp 30 s/50 s ago and nbf 30 s ahead -> 200; exp 70 s/120 s ago and nbf 120 s ahead -> 401"
want 401 "$HS" /s/jwt -H "Authorization: Bearer $(tok rs384)"
want 401 "$HS" /s/jwt -H "Authorization: Bearer $(tok ps256)"
want 200 "$HS" /s/jwtpin -H "Authorization: Bearer $VTOK"
want 200 "$HS" /s/jwtpin -H "Authorization: Bearer $(tok ps256)"
want 401 "$HS" /s/jwtpin -H "Authorization: Bearer $(tok rs384)"
pass "GW-JWT-14/§13.13 item 7: key alg=RS256 rejects RS384/PS256 tokens with the same key; duplicate kid with alg RS256+PS256 accepts both and still rejects RS384"
want 200 "$HS" /s/open -H "Authorization: Bearer $VTOK"
[[ "$(js "d['authorization_present']")" == True ]] || fail "Authorization stripped on a non-jwt route"
want 200 "$HS" /s/open -H "Authorization: Bearer not.a.jwt"
[[ "$(js "d['authorization_present']")" == True ]] || fail "Authorization stripped on a non-jwt route"
pass "GW-JWT-12/§13.13 item 5: route without jwt per-route config passes jwt_authn untouched (even an invalid bearer is forwarded)"
want 403 "$HS" /s/jwtmissing -H "Authorization: Bearer $VTOK"
pass "GW-JWT-13: route naming a requirement absent from requirement_map -> 403"

# ---------------------------------------------------------- rate limits
echo "== GW-RL-01/02: limit 100/60 s (§13.11 route c010), 150 concurrent requests in a fresh window"
C_X1=$(cid 21); K_X1=$(newkey "$ENV_X" "$C_X1" null)
C_X2=$(cid 22); K_X2=$(newkey "$ENV_X" "$C_X2" null)
LOAD wait_window 60 25
out=$(LOAD burst 150 "$PORT" "$HX" /v1/items "X-API-Key: $K_X1")
echo "$out"
python3 - "$out" <<'PY' || fail "GW-RL-02 counts not exact: $out"
import json, sys
o = json.loads(sys.argv[1])
s = o["status"]
ok = s == {"200": 100, "429": 50} and o["bad_retry_after"] == 0 and all(1 <= r <= 60 for r in o["retry_after"])
sys.exit(0 if ok else 1)
PY
pass "GW-RL-02: exactly 100 x 200 and 50 x 429 (tolerance 0); every 429 has an integer Retry-After in 1..60"
rem=$(python3 -c 'import time; print(60 - int(time.time()) % 60)')
want 429 "$HX" /v1/items -H "X-API-Key: $K_X1" -H "X-APIShield-Consumer-Id: $C_X2"
ra=$(hdr retry-after)
[[ "$ra" =~ ^[0-9]+$ && "$ra" -ge 1 && "$ra" -le "$rem" ]] || fail "Retry-After '$ra' not within 1..$rem"
deny_body 429 rate-limited
pass "GW-RL-01/§13.13 item 10: 429 keeps Retry-After=$ra (<= $rem s left in the window) through local_reply_config; spoofed consumer header did not change the bucket (GW-RL-03)"
result "gw-rl-02-burst: $out"
LOAD wait_window 60 10
out=$(LOAD seq 100 "$PORT" "$HX" /v1/items "X-API-Key: $K_X2")
[[ "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["status"])' "$out")" == "{'200': 100}" ]] || fail "second consumer quota: $out"
want 429 "$HX" /v1/items -H "X-API-Key: $K_X2"
pass "GW-RL-03: a second consumer gets its own full quota (100 x 200, then 429)"

echo "== GW-RL-04 / §13.13 item 11: IP-keyed limit ignores X-Forwarded-For; source = downstream address"
LOAD wait_window 60 10
for i in 1 2 3 4 5; do
  want 200 "$HS" /s/iprl -H "X-Forwarded-For: 198.51.100.$i"
  [[ $i == 1 ]] && REMOTE=$(js "d['headers']['x-forwarded-for'].split(',')[-1].strip()")
done
want 429 "$HS" /s/iprl -H "X-Forwarded-For: 198.51.100.99"
hash=$(printf '%s' "$REMOTE" | sha256sum | cut -d' ' -f1)
nkeys=$(rcli --scan --pattern "rl:v1:$ENV_S:01938f4e-1a00-7000-8000-0000000c0008:01938f4e-1a00-7000-8000-00000000d0f2:ip:$hash:*" | grep -c . || true)
[[ "$nkeys" == 1 ]] || fail "no rl key for sha256(remote $REMOTE): $(rcli --scan --pattern 'rl:v1:*' | head)"
pass "GW-RL-04: 5 requests with 5 different XFF share one bucket (6th -> 429); the bucket is sha256($REMOTE) = the TCP peer Envoy sees"
result "gw-ip-01-client-address-behind-port-mapping: $REMOTE"

echo "== GW-RL-05: path variants of one route share a counter (limit 5)"
C_S6=$(cid 6); K_S6=$(newkey "$ENV_S" "$C_S6" null)
LOAD wait_window 60 10
for p in /s/rlpath /s/rlpath/ //s/rlpath /s/./rlpath /s/x/../rlpath; do want 200 "$HS" "$p" --path-as-is -H "X-API-Key: $K_S6"; done
c_upper=$(reqh "$HS" /S/rlpath --path-as-is -H "X-API-Key: $K_S6") || true
want 429 "$HS" /s//rlpath/extra --path-as-is -H "X-API-Key: $K_S6"
pass "GW-RL-05: /s/rlpath, /s/rlpath/, //s/rlpath, /s/./rlpath, /s/x/../rlpath share one bucket; the 6th variant -> 429"
result "gw-rl-05-upper-case-path: /S/rlpath -> $c_upper (case-sensitive match: a different (no) route, never the same bucket)"

echo "== GW-RL-06: window boundary burst semantics (limit 3 per 5 s)"
C_S7=$(cid 7); K_S7=$(newkey "$ENV_S" "$C_S7" null)
LOAD wait_phase 5 3.0 3.6
t_a=$(date +%s%N)
for i in 1 2 3; do want 200 "$HS" /s/burst -H "X-API-Key: $K_S7"; done
LOAD wait_boundary 5 0.15
for i in 1 2 3; do want 200 "$HS" /s/burst -H "X-API-Key: $K_S7"; done
t_b=$(date +%s%N)
want 429 "$HS" /s/burst -H "X-API-Key: $K_S7"
span=$(( (t_b - t_a) / 1000000 ))
[[ $span -lt 5000 ]] || fail "burst span ${span} ms"
pass "GW-RL-06: 3 requests before an epoch-aligned boundary + 3 after all pass (6 = 2 x limit within ${span} ms < 5 s); the next -> 429"

echo "== GW-RL-07: same policy in two environments has independent counters"
LOAD wait_window 60 10
for i in 1 2 3; do want 200 "$HS" /s/iprl2; done
want 429 "$HS" /s/iprl2
want 200 "$HB" /s/iprl2
pass "GW-RL-07: env S bucket exhausted (429) while env B (same policy id, same client) -> 200"

echo "== GW-RL-09 / §13.13 item 6: JWT-keyed limit (limit 3), metadata path envoy.filters.http.jwt_authn/jwt_payload"
V2TOK=$(tok valid2)
LOAD wait_window 60 10
for i in 1 2 3; do want 200 "$HS" /s/jwtrl -H "Authorization: Bearer $VTOK"; done
want 429 "$HS" /s/jwtrl -H "Authorization: Bearer $VTOK"
want 200 "$HS" /s/jwtrl -H "Authorization: Bearer $V2TOK"
want 429 "$HS" /s/jwtrl -H "Authorization: Bearer $VTOK" -H "X-APIShield-Jwt-Sub: user-2"
want 401 "$HS" /s/jwtrl -H "Authorization: Bearer $(tok nosub)"
deny_body 401 jwt-rl-no-sub
pass "GW-RL-09: verified payload reaches the policy service (no 503 jwt_metadata_missing); sub user-1 and user-2 have separate buckets; forged x-apishield-jwt-sub ignored; token without sub -> 401"

# --------------------------------------------------------------- IP / CORS
echo "== GW-IP-01..03: allow/deny precedence from fixed client addresses (§13.11 route c012)"
c=$(creq client-allow -H "Host: $HS" http://10.1.2.10:8080/s/open)
[[ "$c" == 200 && "$(js "d['headers']['x-forwarded-for']")" == 10.1.2.3 ]] || fail "client-allow seen as $(js "d['headers'].get('x-forwarded-for')") ($c)"
c=$(creq client-allow -H "Host: $HX" http://10.1.2.10:8080/v1/status/200); [[ "$c" == 200 ]] || fail "GW-IP-01 10.1.2.3 -> $c"
pass "GW-IP-01: 10.1.2.3 (inside allow 10.0.0.0/8) -> 200"
c=$(creq client-deny -H "Host: $HX" http://172.30.1.10:8080/v1/status/200); [[ "$c" == 403 ]] || fail "GW-IP-02 172.30.1.5 -> $c"
local_reply 403 rbac-deny
pass "GW-IP-02: 172.30.1.5 (in allow 172.16.0.0/12 AND deny 172.30.1.0/24) -> 403, deny wins"
c=$(creq client-deny -H "Host: $HX" -H "X-Forwarded-For: 10.1.2.3" -H "X-Real-IP: 10.1.2.3" http://172.30.1.10:8080/v1/status/200); [[ "$c" == 403 ]] || fail "GW-IP-03 spoof -> $c"
pass "GW-IP-03: X-Forwarded-For/X-Real-IP naming an allowed address from a denied peer -> 403"
c=$(reqh "$HX" /v1/status/200) || true
result "gw-ip-host-port-mapping: request from the runner host is seen as $REMOTE -> c012 status $c"

echo "== GW-IP-04: IPv6 rules (dual-stack network, IPv6 listener variant of the bootstrap)"
dc --profile ipv6 up -d client-6 >/dev/null || fail "could not create the IPv6 test network"
python3 - "$WORK/bootstrap-noobs.json" "$WORK/bootstrap-v6.json" <<'PY'
import json, sys
b = json.load(open(sys.argv[1]))
l = b["static_resources"]["listeners"][0]
l["additional_addresses"] = [{"address": {"socket_address": {"address": "::", "port_value": 8080}}}]
json.dump(b, open(sys.argv[2], "w"), indent=2)
PY
chmod 0644 "$WORK/bootstrap-v6.json"
docker run -d --rm --name "${P}-envoy6" --network "${P}_ip6net" --ip6 fd00:a5:6::20 --read-only --cap-drop ALL \
  --tmpfs /var/run/apishield:uid=65532,gid=65532,mode=0755 \
  -v "${P}_envoy-config:/var/lib/apishield/envoy-config:ro" \
  -v "$WORK/bootstrap-v6.json:/ci/bootstrap.json:ro" -e ENVOY_BOOTSTRAP=/ci/bootstrap.json "$IMG" >/dev/null
docker network connect "${P}_upstreams" "${P}-envoy6"
ok=0
for i in $(seq 1 40); do
  c=$(creq client-6 -g -H "Host: $HS" "http://[fd00:a5:6::20]:8080/s/open"); [[ "$c" == 200 ]] && { ok=1; break; }; sleep 0.5
done
[[ $ok == 1 ]] || fail "IPv6 Envoy not reachable from client-6 (last $c)"
[[ "$(js "d['headers']['x-forwarded-for']")" == fd00:a5:6::10 ]] || fail "client-6 seen as $(js "d['headers']['x-forwarded-for']")"
c=$(creq client-6 -g -H "Host: $HS" "http://[fd00:a5:6::20]:8080/s/ip6allow"); [[ "$c" == 200 ]] || fail "ip6allow -> $c"
c=$(creq client-6 -g -H "Host: $HS" "http://[fd00:a5:6::20]:8080/s/ip6deny"); [[ "$c" == 403 ]] || fail "ip6deny -> $c"
c=$(creq client-6 -g -H "Host: $HS" "http://[fd00:a5:6::20]:8080/s/ip4only"); [[ "$c" == 403 ]] || fail "ip4only from IPv6 -> $c"
c=$(creq client-allow -H "Host: $HS" http://10.1.2.10:8080/s/ip4only); [[ "$c" == 200 ]] || fail "ip4only from 10.1.2.3 -> $c"
c=$(creq client-allow -H "Host: $HS" http://10.1.2.10:8080/s/ip6allow); [[ "$c" == 403 ]] || fail "ip6allow from IPv4 -> $c"
pass "GW-IP-04: fd00:a5:6::10 -> allow fd00:a5:6::/64 200, deny fd00:a5:6::10/128 403, IPv4-only allow 403; IPv4 client -> IPv6-only allow 403"
docker rm -f "${P}-envoy6" >/dev/null

echo "== GW-CORS-01/03/04/06 (upstream request counts via /v1/hits)"
C_S8=$(cid 8); K_S8=$(newkey "$ENV_S" "$C_S8" null)
O=https://app.example.com
want 200 "$HS" /s/hits/cors1 -X OPTIONS -H "Origin: $O" -H "Access-Control-Request-Method: GET"
[[ "$(hdr access-control-allow-origin)" == "$O" ]] || fail "allowed preflight ACAO='$(hdr access-control-allow-origin)'"
result "gw-cors-01-preflight-headers: allow-methods=$(hdr access-control-allow-methods) allow-headers=$(hdr access-control-allow-headers) max-age=$(hdr access-control-max-age)"
[[ "$(hits cors1)" == 0 ]] || fail "allowed preflight reached the upstream"
pass "GW-CORS-01: allowed-origin preflight on a protected route answered by the cors filter (200, exact ACAO), upstream count 0"
c=$(reqh "$HS" /s/hits/cors2 -X OPTIONS -H "Origin: https://evil.example" -H "Access-Control-Request-Method: GET") || true
[[ "$c" == 401 && -z "$(hdr access-control-allow-origin)" ]] || fail "disallowed-origin preflight -> $c ACAO='$(hdr access-control-allow-origin)'"
[[ "$(hits cors2)" == 0 ]] || fail "disallowed preflight reached the upstream"
c=$(reqh "$HS" /s/hits/cors3 -X OPTIONS -H "Origin: $O") || true
[[ "$c" == 401 && "$(hits cors3)" == 0 ]] || fail "non-preflight OPTIONS -> $c"
pass "GW-CORS-04: disallowed-origin preflight and non-preflight OPTIONS on a protected route -> 401, no ACAO, upstream count 0"
want 401 "$HS" /s/hits/cors4 -H "Origin: $O"
[[ "$(hits cors4)" == 0 ]] || fail "unauthenticated CORS GET reached the upstream"
pass "GW-CORS-03: allowed Origin without credentials on a protected route -> 401"
want 200 "$HS" /s/hits/cors5 -H "Origin: $O" -H "X-API-Key: $K_S8"
[[ "$(hdr access-control-allow-origin)" == "$O" && "$(hits cors5)" == 1 ]] || fail "authenticated CORS GET"
pass "authenticated CORS GET -> 200 with ACAO, upstream count 1 (counter sanity)"
c=$(creq client-allow -X OPTIONS -H "Host: $HX" -H "Origin: $O" -H "Access-Control-Request-Method: GET" http://10.1.2.10:8080/v1/status/200)
[[ "$c" == 200 && "$(hdr access-control-allow-origin)" == "$O" ]] || fail "c012 allowed preflight -> $c"
c=$(creq client-allow -X OPTIONS -H "Host: $HX" -H "Origin: https://evil.example" -H "Access-Control-Request-Method: GET" http://10.1.2.10:8080/v1/status/200)
[[ -z "$(hdr access-control-allow-origin)" && -n "$(hdr x-upstream-instance)" ]] || fail "c012 disallowed preflight -> $c (should be forwarded, no CORS headers)"
pass "§13.11 c012: allowed preflight 200 from cors; evil origin forwarded to the upstream (status $c) without CORS headers"
want 200 "$HS" /s/openhits/cors6 -X OPTIONS -H "Origin: $O" -H "Access-Control-Request-Method: GET"
[[ -z "$(hdr access-control-allow-origin)" && "$(hits cors6)" == 1 ]] || fail "route without cors policy altered the preflight"
pass "GW-CORS-06/§13.13 item 9: route without a cors policy: preflight forwarded to the upstream (count 1), no CORS headers added"

# ------------------------------------------------------------- upstreams
echo "== GW-UP-06: GET retried per policy, POST exactly once"
want 200 "$HS" "/s/retry?key=p3r1&fail_first=2"
[[ "$(js "d['call']")" == 3 ]] || fail "GET retries: upstream call $(js "d['call']")"
want 503 "$HS" "/s/mut?fail=1" -X POST -H "Idempotency-Key: p3m1" -H "Content-Type: application/json" --data '{}'
want 200 "$HS" /s/mut/p3m1
[[ "$(js "d['count']")" == 1 ]] || fail "POST invoked $(js "d['count']") times"
pass "GW-UP-06: GET /v1/flaky (fail_first=2) -> 200 on the 3rd upstream call (2 retries); failing POST /v1/mutations invoked exactly once (POST route rendered without retry_policy, §13.4.3: retries only when methods ⊆ GET/HEAD/OPTIONS)"

echo "== GW-UP-01: upstream slower than the route timeout -> 504"
read -r c t <<<"$(timed "$HS" /s/slow/3000)"
[[ "$c" == 504 ]] || fail "slow upstream -> $c"
python3 -c "import sys; t=float('$t'); sys.exit(0 if 0.95 <= t <= 1.10 else 1)" || fail "504 after ${t}s (timeout 1 s + 10%)"
local_reply 504 upstream-timeout
pass "GW-UP-01: 504 after ${t}s (route timeout 1 s, within +10%)"

echo "== GW-UP-03: weighted 80/20 over 1,000 requests"
out=$(LOAD seq 1000 "$PORT" "$HS" /s/weighted)
echo "$out"
python3 - "$out" <<'PY' || fail "GW-UP-03 share outside 80±5 pp: $out"
import json, sys
o = json.loads(sys.argv[1])
a = o["instance"].get("rest-a", 0)
sys.exit(0 if o["status"] == {"200": 1000} and 750 <= a <= 850 else 1)
PY
pass "GW-UP-03: rest-a share $(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["instance"].get("rest-a",0)/10)' "$out") % (80 ± 5 pp)"

echo "== GW-UP-02: active health check marks an unresponsive upstream unhealthy; traffic shifts"
# pause (not stop): the container keeps its DNS record and TCP address, so only the
# active health check (interval 1 s, unhealthy_threshold 2) can take it out of rotation.
HCN=svc_01938f4e1a007000800000000000b0c1
out=$(LOAD seq 20 "$PORT" "$HS" /s/hc)
[[ "$out" == *rest-a* && "$out" == *rest-b* ]] || fail "both targets expected before the pause: $out"
dc pause upstream-rest-b >/dev/null
t0=$(date +%s%N); ok=0
for i in $(seq 1 60); do
  if admin /clusters | grep "^$HCN::" | grep -q 'health_flags::/failed_active_hc'; then ok=1; break; fi
  sleep 0.25
done
hc_ms=$(( ($(date +%s%N) - t0) / 1000000 ))
result "gw-up-02-clusters-after-pause: $(admin /clusters | grep "^$HCN::.*health_flags" | tr '\n' ' ')"
[[ $ok == 1 ]] || { dc unpause upstream-rest-b >/dev/null; fail "active health check did not mark the paused target failed_active_hc within 15 s"; }
out=$(LOAD seq 40 "$PORT" "$HS" /s/hc)
dc unpause upstream-rest-b >/dev/null
[[ "$out" == '{"instance": {"rest-a": 40}, "status": {"200": 40}}' ]] || fail "traffic did not shift: $out"
pass "GW-UP-02: paused rest-b marked failed_active_hc after ${hc_ms} ms (interval 1 s x 2); 40/40 requests -> 200 from rest-a"
dc stop -t 2 upstream-rest-b >/dev/null
c=000
for i in $(seq 1 40); do c=$(reqh "$HS" /s/onlyb) || true; [[ "$c" == 503 ]] && break; sleep 0.25; done
[[ "$c" == 503 ]] || fail "route whose only target is stopped -> $c"
local_reply 503 no-healthy-upstream
pass "GW-UP-02: route whose only target is stopped -> 503 with the generic local reply"
dc start upstream-rest-b >/dev/null
dc up -d --wait --wait-timeout 60 upstream-rest-b >/dev/null || fail "rest-b not healthy again"

# ------------------------------------------------------ failure handling
echo "== GW-RL-08 / OUT-REDIS: Redis paused -> 503 within the bounded timeout; other routes unaffected"
dc pause redis >/dev/null
worst=0
for i in $(seq 1 10); do
  read -r c t <<<"$(timed "$HS" /s/key -H "X-API-Key: $K_S1")"
  [[ "$c" == 503 ]] || { dc unpause redis >/dev/null; fail "Redis paused: api_key route -> $c"; }
  worst=$(python3 -c "print(max($worst, $t))")
done
deny_body 503 redis-unavailable
read -r c t <<<"$(timed "$HS" /s/iprl)"; [[ "$c" == 503 ]] || { dc unpause redis >/dev/null; fail "Redis paused: rate-limited route -> $c"; }
want 200 "$HS" /s/open
want 200 "$HS" /s/jwt -H "Authorization: Bearer $VTOK"
dc exec -T policy /usr/local/bin/apishield-policy healthcheck || { dc unpause redis >/dev/null; fail "PS-07: health not SERVING while Redis is paused"; }
dc unpause redis >/dev/null
python3 -c "import sys; sys.exit(0 if $worst <= 0.30 else 1)" || fail "Redis-down 503 took ${worst}s (> 250 ms + 50 ms)"
want 200 "$HS" /s/key -H "X-API-Key: $K_S1"
pass "GW-RL-08: Redis paused -> api_key and rate-limited routes 503 (worst ${worst}s <= 0.30 s); open and jwt-only routes 200; policy health stays SERVING (PS-07); recovers on unpause"
result "gw-rl-08-worst-latency-seconds: $worst"

echo "== OUT-PS-02 / §13.13 item 2: policy service hung (paused) -> ext_authz timeout -> status_on_error 503"
dc pause policy >/dev/null
read -r c t <<<"$(timed "$HS" /s/key -H "X-API-Key: $K_S1")"
c_open=$(reqh "$HS" /s/open) || true
dc unpause policy >/dev/null
[[ "$c" == 503 ]] || fail "policy hung -> $c (status_on_error ServiceUnavailable not applied?)"
python3 -c "import sys; t=float('$t'); sys.exit(0 if 0.2 <= t <= 0.6 else 1)" || fail "hung policy 503 after ${t}s (timeout 0.250s)"
[[ "$c_open" == 200 ]] || fail "public route while policy hung -> $c_open"
pass "OUT-PS-02: hung policy service -> 503 after ${t}s (grpc timeout 0.250s; status_on_error {\"code\":\"ServiceUnavailable\"} works, not 403); public route 200"
want 200 "$HS" /s/key -H "X-API-Key: $K_S1"

echo "== OUT-PS-01 / OUT-PS-03 / PS-07: policy service stopped, then restarted"
EST=$(docker inspect -f '{{.State.StartedAt}}' "$(dc ps -q envoy)")
dc stop -t 5 policy >/dev/null
read -r c t <<<"$(timed "$HS" /s/key -H "X-API-Key: $K_S1")"
[[ "$c" == 503 ]] || fail "policy stopped -> $c"
python3 -c "import sys; sys.exit(0 if float('$t') <= 0.30 else 1)" || fail "policy-down 503 took ${t}s"
local_reply 503 ext-authz-unreachable
want 200 "$HS" /s/open
want 200 "$HS" /s/jwt -H "Authorization: Bearer $VTOK"
set +e; docker run --rm -v "${P}_policy-socket:/var/run/apishield-policy:ro" "$PIMG" healthcheck >/dev/null 2>&1; hc=$?; set -e
[[ $hc == 1 ]] || fail "healthcheck CLI exit $hc with the service stopped (want 1)"
pass "OUT-PS-01: policy stopped -> protected route 503 in ${t}s, public and jwt-only routes 200; healthcheck CLI exits 1"
dc start policy >/dev/null
dc up -d --wait --wait-timeout 60 policy >/dev/null || fail "policy not healthy after restart"
want 200 "$HS" /s/key -H "X-API-Key: $K_S1"
[[ "$(docker inspect -f '{{.State.StartedAt}}' "$(dc ps -q envoy)")" == "$EST" ]] || fail "Envoy restarted"
pass "OUT-PS-03: policy restarted -> protected route 200 again without restarting Envoy; healthcheck CLI exits 0 (compose healthy)"

echo "== PS-07: refuses to start without a valid pepper / Redis password"
ps07() { set +e; docker run --rm --read-only --cap-drop ALL "$@" "$PIMG" > "$WORK/ps07" 2>&1; local rc=$?; set -e; echo $rc; }
[[ "$(ps07 -e APISHIELD_POLICY_REDIS_PASSWORD=x)" != 0 ]] && grep -q APISHIELD_API_KEY_PEPPER "$WORK/ps07" || fail "started without a pepper: $(cat "$WORK/ps07")"
[[ "$(ps07 -e APISHIELD_POLICY_REDIS_PASSWORD=x -e "APISHIELD_API_KEY_PEPPER=${PEPPER:0:63}")" != 0 ]] || fail "started with a 63-char pepper"
! grep -q "${PEPPER:0:63}" "$WORK/ps07" || fail "error output echoes the pepper"
[[ "$(ps07 -e APISHIELD_POLICY_REDIS_PASSWORD=x -e "APISHIELD_API_KEY_PEPPER=$(openssl rand -base64 32)")" != 0 ]] || fail "started with a base64 pepper"
[[ "$(ps07 -e "APISHIELD_API_KEY_PEPPER=$PEPPER")" != 0 ]] && grep -q APISHIELD_POLICY_REDIS_PASSWORD "$WORK/ps07" || fail "started without a Redis password"
[[ "$(ps07 -e APISHIELD_POLICY_REDIS_PASSWORD=x -e "APISHIELD_API_KEY_PEPPER=$PEPPER" -e "APISHIELD_WEBHOOK_SECRET_KEY=$WHKEY" -e APISHIELD_POLICY_REDIS_TIMEOUT_MS=5000)" != 0 ]] && grep -q APISHIELD_POLICY_REDIS_TIMEOUT_MS "$WORK/ps07" || fail "started with timeout 5000"
# §16.6: APISHIELD_WEBHOOK_SECRET_KEY is required, 64 lower-case hex.
[[ "$(ps07 -e APISHIELD_POLICY_REDIS_PASSWORD=x -e "APISHIELD_API_KEY_PEPPER=$PEPPER")" != 0 ]] && grep -q APISHIELD_WEBHOOK_SECRET_KEY "$WORK/ps07" || fail "started without a webhook secret key: $(cat "$WORK/ps07")"
for bad in "${WHKEY:0:63}" "$(tr 'a-f' 'A-F' <<<"$WHKEY")" "$(openssl rand -base64 32)"; do
  [[ "$(ps07 -e APISHIELD_POLICY_REDIS_PASSWORD=x -e "APISHIELD_API_KEY_PEPPER=$PEPPER" -e "APISHIELD_WEBHOOK_SECRET_KEY=$bad")" != 0 ]] || fail "started with an invalid webhook secret key"
  ! grep -qF -- "${bad:0:16}" "$WORK/ps07" || fail "error output echoes the webhook secret key"
done
pass "PS-07: exits non-zero with a missing, short or base64 pepper, a missing Redis password, a missing/short/upper-case/base64 APISHIELD_WEBHOOK_SECRET_KEY, or an out-of-range timeout; errors never echo the pepper or the webhook key"

echo "== RL-U-02 / PS-08: Lua script and ACL against the real Redis (redistest image)"
set +e
docker run --rm --network "${P}_cache" -e APISHIELD_TEST_REDIS_ADDR=redis:6379 \
  -e APISHIELD_TEST_REDIS_POLICY_PASSWORD="$POLICY_PW" -e APISHIELD_TEST_REDIS_MIN_PASSWORD="$MIN_PW" \
  -e APISHIELD_TEST_REDIS_ADMIN_USER=smoke_admin -e APISHIELD_TEST_REDIS_ADMIN_PASSWORD="$ADMIN_PW" \
  apishield/policy-redistest:local -test.v -test.count=1 -test.run '^Test(RLU02|PS08|WHReplay)' > "$WORK/redistest.log" 2>&1
rc=$?
set -e
grep -E '^(=== RUN|--- |RESULT|PASS|FAIL|ok)' "$WORK/redistest.log" || true
[[ $rc == 0 ]] || { cat "$WORK/redistest.log"; fail "redisintegration tests failed"; }
for t in TestRLU02FirstHitSetsTTL TestRLU02RepairsLostTTL TestRLU02ConcurrentExactCounts TestRLU02NoScriptFallback TestPS08ACL TestPS08HelloSetinfoNeeded TestWHReplaySetNX; do
  grep -q -- "--- PASS: $t " "$WORK/redistest.log" || fail "$t did not pass"
done
pass "RL-U-02: PTTL set on first hit, lost TTL repaired, 1,000 concurrent EVALSHA -> counts 1..1000 exactly once, NOSCRIPT -> EVAL; PS-08: §16.6 ACL allows GET apikey:*/whsec:*, the script, PING and SET whreplay:* NX PX; forbidden calls (incl. SET whsec:x, SET apikey:x, SET rl:x) -> NOPERM; WH replay SET NX PX against the real Redis"

echo "== PS-05: policy-service log canary (whole run, debug level)"
policy_logs > "$WORK/policy.log"
[[ -s "$WORK/policy.log" ]] || fail "no policy logs"
python3 - "$WORK/policy.log" <<'PY' || fail "non-JSON policy log line"
import json, sys
for l in open(sys.argv[1]):
    if l.strip():
        json.loads(l)
PY
{ cat "$SECRETS"; printf '%s\n' "$PEPPER" "$POLICY_PW" "$MIN_PW" "$ADMIN_PW" CANARYCOOKIE CANARYAUTH CANARYFOO user-1 user-2 smoke-idp "$REMOTE" 10.1.2.3 172.30.1.5 fd00:a5:6::10; } | sort -u > "$WORK/canaries"
leaks=0
while IFS= read -r s; do
  [[ -n "$s" ]] || continue
  if grep -qF -- "$s" "$WORK/policy.log"; then echo "LEAK: ${s:0:12}…" >&2; leaks=$((leaks+1)); fi
done < "$WORK/canaries"
[[ $leaks == 0 ]] || fail "PS-05: $leaks canary values found in policy logs"
pass "PS-05: $(wc -l < "$WORK/policy.log" | tr -d ' ') policy log lines, all JSON; zero matches for $(wc -l < "$WORK/canaries" | tr -d ' ') canaries (raw keys, digests, pepper, Redis passwords, header values, JWTs/claims, client IPs)"
result "policy-log-sample: $(grep -m1 '"msg":"decision"' "$WORK/policy.log")"

echo
echo "PHASE 3 GATEWAY SMOKE CHECKS PASSED"
