"""Phase 3 gateway smoke helpers (GATEWAY_CONTRACT §13). Python 3 stdlib + the
openssl CLI only. Used by gateway/envoy/ci/smoke.sh; never by production code.

Subcommands (all output goes to files or stdout as JSON):
  compose  FRAGMENT_FILE... OUTDIR VERSION   cds/rds/jwt.json from fragments (§5.4, §13.3)
  digest   FILE                               sha256 hex of the file bytes
  smoke    WORKDIR                            runtime keys + the smoke environments' fragments
  token    WORKDIR NAME                       print one JWT (time-sensitive ones are minted now)
  apikey   ENV_UUID PEPPER_HEX                print {"key","prefix","digest"} for a fresh key
  record   CONSUMER ENV DIGEST EXPIRES|null   print the §13.5.3 Redis record (canonical JSON)
"""
import base64
import hashlib
import hmac
import json
import os
import secrets
import subprocess
import sys
import time


import utils.transport
import utils.session
def canon(o):
    """§5.1 canonical JSON (sorted keys, no whitespace, unescaped / and non-ASCII)."""
    return json.dumps(o, sort_keys=True, separators=(",", ":"), ensure_ascii=False)


def sha(b):
    return hashlib.sha256(b).hexdigest()


def b64u(b):
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


# --------------------------------------------------------------- composition


def compose(fragments, version):
    """fragments: list of fragment dicts (§13.4.1). Returns (cds, rds, jwt) bytes."""
    clusters, vhosts, providers = [], [], {}
    for f in fragments:
        clusters += f["clusters"]
        if f.get("virtual_host") is not None:
            vhosts.append(f["virtual_host"])
        for p in f.get("jwt_providers", []):
            providers[p["name"]] = p["provider"]
    clusters.sort(key=lambda c: c["name"])
    vhosts.sort(key=lambda v: v["name"])
    cds = {"resources": clusters, "version_info": version}
    rds = {"resources": [{"@type": "type.googleapis.com/envoy.config.route.v3.RouteConfiguration",
                          "name": "apishield_routes", "virtual_hosts": vhosts}],
           "version_info": version}
    tc = {"@type": "type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication"}
    if providers:
        tc["providers"] = providers
        tc["requirement_map"] = {n: {"provider_name": n} for n in providers}
    jwt = {"resources": [{"@type": "type.googleapis.com/envoy.config.core.v3.TypedExtensionConfig",
                          "name": "envoy.filters.http.jwt_authn", "typed_config": tc}],
           "version_info": version}
    return canon(cds).encode(), canon(rds).encode(), canon(jwt).encode()


# ----------------------------------------------------------------- builders

EXT_DISABLED = {"@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute",
                "disabled": True}


def uuid_hex(u):
    return u.replace("-", "")


def cluster(svc, targets, connect_ms=2000, health=None):
    """targets: [(host, port, weight)]"""
    c = {"@type": "type.googleapis.com/envoy.config.cluster.v3.Cluster",
         "connect_timeout": dur(connect_ms),
         "dns_lookup_family": "V4_ONLY",
         "lb_policy": "ROUND_ROBIN",
         "load_assignment": {"cluster_name": "svc_" + uuid_hex(svc), "endpoints": [{"lb_endpoints": [
             {"endpoint": {"address": {"socket_address": {"address": h, "port_value": p}}},
              "load_balancing_weight": w} for h, p, w in sorted(targets)]}]},
         "name": "svc_" + uuid_hex(svc),
         "type": "STRICT_DNS"}
    if health:
        c["health_checks"] = [{"healthy_threshold": health["healthy_threshold"],
                               "http_health_check": {"path": health["path"]},
                               "interval": dur(health["interval_seconds"] * 1000),
                               "no_traffic_interval": dur(health["interval_seconds"] * 1000),
                               "timeout": dur(health["timeout_ms"]),
                               "unhealthy_threshold": health["unhealthy_threshold"]}]
    return c


def dur(ms):
    return f"{ms // 1000}s" if ms % 1000 == 0 else f"{ms // 1000}.{ms % 1000:03d}s"


def ext_ctx(env, route, auth, rl=None):
    ce = {"auth": auth, "env": env, "route": route}
    if rl:
        ce.update({"rl_key_by": rl["key_by"], "rl_limit": str(rl["requests"]),
                   "rl_policy": rl["id"], "rl_window_s": str(rl["window_seconds"])})
    return {"@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute",
            "check_settings": {"context_extensions": ce}}


def method_match(methods):
    if methods == ["*"]:
        return None
    ms = sorted(methods)
    m = {"exact": ms[0]} if len(ms) == 1 else {"safe_regex": {"regex": "^(" + "|".join(ms) + ")$"}}
    return [{"name": ":method", "string_match": m}]


def route(env, rid, svc, path, match="prefix", methods=("*",), timeout_ms=15000, rewrite=None,
          auth="none", rl=None, jwt_req=None, retries=None, ip=None, cors=None, ext=True, regex_rewrite=None):
    m = {}
    if match == "exact":
        m["path"] = path
    elif path == "/":
        m["prefix"] = "/"
    else:
        m["path_separated_prefix"] = path
    hm = method_match(list(methods))
    if hm:
        m["headers"] = hm
    r = {"match": m, "name": "rt_" + uuid_hex(rid),
         "route": {"cluster": "svc_" + uuid_hex(svc), "timeout": dur(timeout_ms)}}
    if rewrite is not None:
        r["route"]["prefix_rewrite"] = rewrite
    if regex_rewrite is not None:
        r["route"]["regex_rewrite"] = regex_rewrite
    if auth == "api_key":
        r["request_headers_to_remove"] = ["x-api-key"]
    if retries:
        r["route"]["retry_policy"] = {"num_retries": retries["num_retries"],
                                      "per_try_timeout": dur(retries["per_try_timeout_ms"]),
                                      "retry_on": "5xx,reset,connect-failure"}
    tpfc = {}
    if cors:
        tpfc["envoy.filters.http.cors"] = cors_policy(cors)
    if ext:
        tpfc["envoy.filters.http.ext_authz"] = (ext_ctx(env, rid, auth, rl) if (auth == "api_key" or rl)
                                                else EXT_DISABLED)
    if jwt_req:
        tpfc["envoy.filters.http.jwt_authn"] = {
            "@type": "type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.PerRouteConfig",
            "requirement_name": jwt_req}
    if ip:
        tpfc["envoy.filters.http.rbac"] = rbac_per_route(ip["allow"], ip["deny"])
    if tpfc:
        r["typed_per_filter_config"] = tpfc
    return r


def _p(cidr):
    a, l = cidr.split("/")
    return {"remote_ip": {"address_prefix": a, "prefix_len": int(l)}}


def rbac_per_route(allow, deny):
    allow, deny = sorted(allow), sorted(deny)
    if allow and not deny:
        rules = {"action": "ALLOW", "policies": {"ip": {"permissions": [{"any": True}],
                                                        "principals": [_p(a) for a in allow]}}}
    elif deny and not allow:
        rules = {"action": "DENY", "policies": {"ip": {"permissions": [{"any": True}],
                                                       "principals": [_p(d) for d in deny]}}}
    else:
        rules = {"action": "ALLOW", "policies": {"ip": {"permissions": [{"any": True}], "principals": [
            {"and_ids": {"ids": [{"or_ids": {"ids": [_p(a) for a in allow]}},
                                 {"not_id": {"or_ids": {"ids": [_p(d) for d in deny]}}}]}}]}}}
    return {"@type": "type.googleapis.com/envoy.extensions.filters.http.rbac.v3.RBACPerRoute",
            "rbac": {"rules": rules}}


def cors_policy(c):
    p = {"@type": "type.googleapis.com/envoy.extensions.filters.http.cors.v3.CorsPolicy",
         "allow_credentials": c["allow_credentials"],
         "allow_methods": ",".join(sorted(c["allow_methods"])),
         "allow_origin_string_match": ([{"safe_regex": {"regex": ".*"}}] if c["allow_origins"] == ["*"]
                                       else [{"exact": o} for o in sorted(c["allow_origins"])]),
         "forward_not_matching_preflights": True}
    if c.get("allow_headers"):
        p["allow_headers"] = ",".join(sorted(h.lower() for h in c["allow_headers"]))
    if c.get("expose_headers"):
        p["expose_headers"] = ",".join(sorted(h.lower() for h in c["expose_headers"]))
    if c.get("max_age_seconds") is not None:
        p["max_age"] = str(c["max_age_seconds"])
    return p


def provider(issuer, audiences, jwks, skew=60):
    return {"audiences": sorted(set(audiences)),
            "claim_to_headers": [{"claim_name": "sub", "header_name": "x-apishield-jwt-sub"}],
            "clock_skew_seconds": skew,
            "forward": False,
            "from_headers": [{"name": "Authorization", "value_prefix": "Bearer "}],
            "issuer": issuer,
            "local_jwks": {"inline_string": canon(jwks)},
            "payload_in_metadata": "jwt_payload"}


# --------------------------------------------------------------------- RSA/JWT


def openssl(*args, data=None):
    return subprocess.run(["openssl", *args], input=data, capture_output=True, check=True).stdout


def rsa_keygen(path):
    openssl("genpkey", "-algorithm", "RSA", "-pkeyopt", "rsa_keygen_bits:2048", "-out", path)
    os.chmod(path, 0o600)
    mod = openssl("rsa", "-in", path, "-noout", "-modulus").decode().strip().split("=", 1)[1]
    pub = openssl("rsa", "-in", path, "-pubout")
    return b64u(bytes.fromhex(mod)), pub


def sign(alg, key_path, signing_input, hmac_key=None):
    if alg == "none":
        return b""
    if alg.startswith("HS"):
        return hmac.new(hmac_key, signing_input, getattr(hashlib, "sha" + alg[2:])).digest()
    digest = "-sha" + alg[2:]
    extra = []
    if alg.startswith("PS"):
        extra = ["-sigopt", "rsa_padding_mode:pss", "-sigopt", "rsa_pss_saltlen:" + str(int(alg[2:]) // 8)]
    return openssl("dgst", digest, "-sign", key_path, *extra, data=signing_input)


def jwt(header, payload, key_path, hmac_key=None):
    si = (b64u(canon(header).encode()) + "." + b64u(canon(payload).encode())).encode()
    return si.decode() + "." + b64u(sign(header["alg"], key_path, si, hmac_key))


# ------------------------------------------------------------------- API keys

B62 = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz"


def b62(n):
    out = []
    while len(out) < n:
        b = secrets.token_bytes(1)[0]
        if b < 248:  # rejection sampling (§13.5.1)
            out.append(B62[b % 62])
    return "".join(out)


def apikey(env, pepper_hex):
    prefix = b62(8)
    key = "ask_" + uuid_hex(env)[-8:] + "_" + prefix + "_" + b62(43)
    digest = hmac.new(bytes.fromhex(pepper_hex), key.encode(), hashlib.sha256).hexdigest()
    return {"key": key, "prefix": prefix, "digest": digest}


def record(consumer, env, digest, expires):
    return canon({"consumer_id": consumer, "digest": digest, "env": env, "expires_at": expires,
                  "pepper_version": 1, "revoked": False, "v": 1})


# -------------------------------------------------------- smoke environments

ENV_S = "01938f4e-1a00-7000-8000-00000000a0f1"   # smoke3.gateway.ci.localhost
ENV_B = "01938f4e-1a00-7000-8000-00000000a0f2"   # envb.gateway.ci.localhost
SVC_A = "01938f4e-1a00-7000-8000-00000000b0a1"   # upstream-rest-a only (counters)
SVC_B = "01938f4e-1a00-7000-8000-00000000b0b1"   # upstream-rest-b only
SVC_W = "01938f4e-1a00-7000-8000-00000000b080"   # rest-a w80 / rest-b w20
SVC_H = "01938f4e-1a00-7000-8000-00000000b0c1"   # rest-a + rest-b, 1 s health check
SVC_EB = "01938f4e-1a00-7000-8000-00000000b0e1"  # env B: rest-a
ISS_S1 = "01938f4e-1a00-7000-8000-00000000e0f1"  # RS256 key s1
ISS_S2 = "01938f4e-1a00-7000-8000-00000000e0f2"  # same key as RS256 and PS256 (duplicate kid)
ISS_MISSING = "01938f4e-1a00-7000-8000-00000000e0ff"  # referenced but never rendered
P_RL_JWT = "01938f4e-1a00-7000-8000-00000000d0f1"
P_RL_IP = "01938f4e-1a00-7000-8000-00000000d0f2"
P_RL_BURST = "01938f4e-1a00-7000-8000-00000000d0f3"
P_RL_PATH = "01938f4e-1a00-7000-8000-00000000d0f4"
P_RL_IP2 = "01938f4e-1a00-7000-8000-00000000d0f5"  # same policy id in env S and env B
SMOKE_ISS = "https://smoke-idp.example/"
SMOKE_AUD = "smoke-api"
CORS = {"allow_origins": ["https://app.example.com"], "allow_methods": ["GET"],
        "allow_headers": ["content-type", "x-api-key"], "expose_headers": ["x-request-id"],
        "max_age_seconds": 600, "allow_credentials": False}


def rid(n):
    return f"01938f4e-1a00-7000-8000-0000000c{n:04x}"


def smoke_fragments(n, ipv6_prefix):
    """Two smoke environments (fragments) using runtime JWKS modulus n."""
    jwks1 = {"keys": [{"alg": "RS256", "e": "AQAB", "kid": "s1", "kty": "RSA", "n": n, "use": "sig"}]}
    jwks2 = {"keys": sorted([{"alg": a, "e": "AQAB", "kid": "s1", "kty": "RSA", "n": n, "use": "sig"}
                             for a in ("PS256", "RS256")], key=lambda k: (k["kid"], k["alg"]))}
    s1, s2 = "iss_" + uuid_hex(ISS_S1), "iss_" + uuid_hex(ISS_S2)
    E = ENV_S
    rl_jwt = {"id": P_RL_JWT, "requests": 3, "window_seconds": 60, "key_by": "consumer"}
    rl_ip = {"id": P_RL_IP, "requests": 5, "window_seconds": 60, "key_by": "ip"}
    rl_burst = {"id": P_RL_BURST, "requests": 3, "window_seconds": 5, "key_by": "consumer"}
    rl_path = {"id": P_RL_PATH, "requests": 5, "window_seconds": 60, "key_by": "consumer"}
    rl_ip2 = {"id": P_RL_IP2, "requests": 3, "window_seconds": 60, "key_by": "ip"}
    routes = [
        route(E, rid(1), SVC_A, "/s/open", rewrite="/v1/echo"),
        route(E, rid(2), SVC_A, "/s/noext", rewrite="/v1/hits/noext", ext=False),
        route(E, rid(3), SVC_A, "/s/key", rewrite="/v1/echo", auth="api_key"),
        route(E, rid(4), SVC_A, "/s/jwt", methods=["GET"], rewrite="/v1/echo", auth="jwt", jwt_req=s1),
        route(E, rid(5), SVC_A, "/s/jwtrl", methods=["GET"], rewrite="/v1/echo", auth="jwt", jwt_req=s1, rl=rl_jwt),
        route(E, rid(6), SVC_A, "/s/jwtpin", methods=["GET"], rewrite="/v1/echo", auth="jwt", jwt_req=s2),
        route(E, rid(7), SVC_A, "/s/jwtmissing", methods=["GET"], rewrite="/v1/echo", auth="jwt",
              jwt_req="iss_" + uuid_hex(ISS_MISSING)),
        route(E, rid(8), SVC_A, "/s/iprl", methods=["GET"], rewrite="/v1/echo", rl=rl_ip),
        route(E, rid(9), SVC_A, "/s/burst", methods=["GET"], rewrite="/v1/echo", auth="api_key", rl=rl_burst),
        route(E, rid(10), SVC_A, "/s/retry", methods=["GET"], rewrite="/v1/flaky",
              retries={"num_retries": 2, "per_try_timeout_ms": 2000}),
        route(E, rid(11), SVC_A, "/s/mut", methods=["GET", "POST"], rewrite="/v1/mutations"),
        route(E, rid(12), SVC_A, "/s/slow", methods=["GET"], rewrite="/v1/delay", timeout_ms=1000),
        route(E, rid(13), SVC_W, "/s/weighted", methods=["GET"], rewrite="/v1/echo"),
        route(E, rid(14), SVC_H, "/s/hc", methods=["GET"], rewrite="/v1/echo"),
        route(E, rid(15), SVC_B, "/s/onlyb", methods=["GET"], rewrite="/v1/echo"),
        route(E, rid(16), SVC_A, "/s/hits", methods=["GET", "OPTIONS"], rewrite="/v1/hits", auth="api_key", cors=CORS),
        route(E, rid(17), SVC_A, "/s/hitcount", methods=["GET"], rewrite="/v1/hitcount"),
        route(E, rid(18), SVC_A, "/s/rlpath", rewrite="/v1/echo", auth="api_key", rl=rl_path),
        route(E, rid(19), SVC_A, "/s/iprl2", methods=["GET"], rewrite="/v1/echo", rl=rl_ip2),
        route(E, rid(20), SVC_A, "/s/openhits", rewrite="/v1/hits"),
        route(E, rid(21), SVC_A, "/s/ip6allow", methods=["GET"], rewrite="/v1/echo",
              ip={"allow": [ipv6_prefix + "/64"], "deny": []}),
        route(E, rid(22), SVC_A, "/s/ip6deny", methods=["GET"], rewrite="/v1/echo",
              ip={"allow": [], "deny": [ipv6_prefix + "10/128"]}),
        route(E, rid(23), SVC_A, "/s/ip4only", methods=["GET"], rewrite="/v1/echo",
              ip={"allow": ["10.0.0.0/8"], "deny": []}),
    ]
    frag_s = {"clusters": sorted([
        cluster(SVC_A, [("upstream-rest-a", 8080, 100)]),
        cluster(SVC_B, [("upstream-rest-b", 8080, 100)]),
        cluster(SVC_W, [("upstream-rest-a", 8080, 80), ("upstream-rest-b", 8080, 20)]),
        cluster(SVC_H, [("upstream-rest-a", 8080, 50), ("upstream-rest-b", 8080, 50)],
                health={"path": "/healthz", "interval_seconds": 1, "timeout_ms": 500,
                        "healthy_threshold": 1, "unhealthy_threshold": 2}),
    ], key=lambda c: c["name"]),
        "jwt_providers": [
            {"name": s1, "provider": provider(SMOKE_ISS, [SMOKE_AUD], jwks1)},
            {"name": s2, "provider": provider(SMOKE_ISS, [SMOKE_AUD], jwks2)},
    ],
        "virtual_host": {"domains": ["smoke3.gateway.ci.localhost", "smoke3.gateway.ci.localhost:8080"],
                         "name": "env_" + uuid_hex(E), "routes": routes}}
    EB = ENV_B
    frag_b = {"clusters": [cluster(SVC_EB, [("upstream-rest-a", 8080, 100)])],
              "virtual_host": {"domains": ["envb.gateway.ci.localhost", "envb.gateway.ci.localhost:8080"],
                               "name": "env_" + uuid_hex(EB), "routes": [
                                   route(EB, rid(101), SVC_EB, "/s/key", rewrite="/v1/echo", auth="api_key"),
                                   route(EB, rid(102), SVC_EB, "/s/iprl2", methods=["GET"], rewrite="/v1/echo",
                                         rl=rl_ip2),
                               ]}}
    return frag_s, frag_b


TOKENS = {
    # name: (header overrides, payload overrides, signer)
    "valid": ({}, {}, "s1"),
    "valid2": ({}, {"sub": "user-2"}, "s1"),
    "nosub": ({}, {"sub": None}, "s1"),
    "none": ({"alg": "none"}, {}, "s1"),
    "hs256_pubkey": ({"alg": "HS256"}, {}, "hmac_pub"),
    "hs256_n": ({"alg": "HS256"}, {}, "hmac_n"),
    "unknown_kid": ({"kid": "nope"}, {}, "s1"),
    "kid_traversal": ({"kid": "../../../../etc/passwd"}, {}, "s1"),
    "kid_sql": ({"kid": "s1' OR '1'='1"}, {}, "s1"),
    "attacker_kid_s1": ({}, {}, "attacker"),
    "jku": ({"kid": "evil", "jku": "https://evil.example/jwks.json"}, {}, "attacker"),
    "x5u": ({"kid": "evil", "x5u": "https://evil.example/cert.pem"}, {}, "attacker"),
    "jwk_embedded": ({"kid": "evil", "jwk": "ATTACKER_JWK"}, {}, "attacker"),
    "wrong_iss": ({}, {"iss": "https://evil-idp.example/"}, "s1"),
    "wrong_aud": ({}, {"aud": "other-api"}, "s1"),
    "missing_aud": ({}, {"aud": None}, "s1"),
    "rs384": ({"alg": "RS384"}, {}, "s1"),
    "ps256": ({"alg": "PS256"}, {}, "s1"),
}
# Time-sensitive tokens: minted at the moment of the request (offsets in seconds).
TIMED = {
    "expired_120": {"exp": -120},
    "expired_70": {"exp": -70},
    "expired_50": {"exp": -50},
    "expired_30": {"exp": -30},
    "nbf_120": {"nbf": 120},
    "nbf_30": {"nbf": 30},
}


def make_token(work, name):
    now = int(time.time())
    st = json.load(open(os.path.join(work, "state.json")))
    header = {"alg": "RS256", "kid": "s1", "typ": "JWT"}
    payload = {"aud": SMOKE_AUD, "exp": now + 600, "iat": now, "iss": SMOKE_ISS, "sub": "user-1"}
    signer = "s1"
    if name in TOKENS:
        h, p, signer = TOKENS[name]
        header.update(h)
        payload.update(p)
    elif name in TIMED:
        for k, off in TIMED[name].items():
            payload[k] = now + off
            if k == "exp":
                payload["iat"] = now + off - 600
    else:
        raise SystemExit("unknown token " + name)
    if header.get("jwk") == "ATTACKER_JWK":
        header["jwk"] = {"e": "AQAB", "kid": "evil", "kty": "RSA", "n": st["attacker_n"]}
    payload = {k: v for k, v in payload.items() if v is not None}
    key_path = os.path.join(work, "attacker.pem" if signer == "attacker" else "s1.pem")
    hk = None
    if signer == "hmac_pub":
        hk = open(os.path.join(work, "s1.pub.pem"), "rb").read()
    elif signer == "hmac_n":
        hk = base64.urlsafe_b64decode(st["s1_n"] + "==")
    return jwt(header, payload, key_path, hk)


def main():
    cmd = sys.argv[1]
    if cmd == "compose":
        *frags, outdir, version = sys.argv[2:]
        fr = [json.load(open(f)) for f in frags]
        for name, b in zip(("cds", "rds", "jwt"), compose(fr, version)):
            with open(os.path.join(outdir, name + ".json"), "wb") as fh:
                fh.write(b)
    elif cmd == "digest":
        print(sha(open(sys.argv[2], "rb").read()))
    elif cmd == "smoke":
        work, ipv6_prefix = sys.argv[2], sys.argv[3]
        n, pub = rsa_keygen(os.path.join(work, "s1.pem"))
        open(os.path.join(work, "s1.pub.pem"), "wb").write(pub)
        an, _ = rsa_keygen(os.path.join(work, "attacker.pem"))
        fs, fb = smoke_fragments(n, ipv6_prefix)
        open(os.path.join(work, "frag-s.json"), "w").write(canon(fs))
        open(os.path.join(work, "frag-b.json"), "w").write(canon(fb))
        json.dump({"s1_n": n, "attacker_n": an}, open(os.path.join(work, "state.json"), "w"))
    elif cmd == "token":
        print(make_token(sys.argv[2], sys.argv[3]))
    elif cmd == "apikey":
        print(canon(apikey(sys.argv[2], sys.argv[3])))
    elif cmd == "record":
        exp = None if sys.argv[5] == "null" else int(sys.argv[5])
        print(record(sys.argv[2], sys.argv[3], sys.argv[4], exp))
    else:
        raise SystemExit(__doc__)


if __name__ == "__main__":
    main()
