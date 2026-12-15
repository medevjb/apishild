"""Phase 6 module 1 gateway smoke helpers (webhook signature verification,
GATEWAY_CONTRACT §16). Python 3 stdlib only. Used by gateway/envoy/ci/smoke-p6.sh;
never by production code.

The signers below are an implementation independent of the policy service (Python
hmac/hashlib/base64 against the §16.4 table), which is what WH-13 asks for.

  fragment OUT                       smoke environment P6 fragment (§13.4.1 shape with the
                                     §16.2 webhook rendering)
  secrets WORK                       generate the runtime webhook secrets (WORK/p6secrets.json);
                                     prints them one per line (for the canary list)
  sealspec WORK KEYHEX OTHERKEYHEX   whseal input: one record per webhook policy sealed under
                                     KEYHEX, plus "foreign" (the stripe record sealed under
                                     OTHERKEYHEX, WH-08)
  sign WORK ROUTE BODYFILE TS VARIANT [WEBHOOK_ID]
                                     print the signature headers ("Name: value" per line) for
                                     ROUTE's provider; VARIANT: plain | extra (Stripe: extra
                                     v0/secret/destination entries and a wrong v1; Standard
                                     Webhooks: unknown versions and a wrong v1) | wrongsecret
  rid N | pid N                      route / webhook policy uuid N
  receipt_seq FILE                   newest upstream-webhook receipt seq in a _receipts body (0 if none)
"""
import base64
import hashlib
import hmac
import json
import os
import secrets
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import p3lib  # noqa: E402

ENV_P6 = "01938f4e-1a00-7000-8000-00000000a0f6"   # smoke6.gateway.ci.localhost
HOST = "smoke6.gateway.ci.localhost"
SVC_HOOK = "01938f4e-1a00-7000-8000-00000000b6d1"  # upstream-webhook
EXT = "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute"


def rid(n):
    return f"01938f4e-1a00-7000-8000-0000006c{n:04x}"


def pid(n):
    return f"01938f4e-1a00-7000-8000-0000006d{n:04x}"


def sid(n):
    return f"01938f4e-1a00-7000-8000-0000006e{n:04x}"


# route number -> (path, provider, max_body_bytes, tolerance_seconds); policy n = route n
WEBHOOK_ROUTES = {
    1: ("/webhooks/github", "github", 1048576, None),
    2: ("/webhooks/stripe", "stripe", 1048576, 300),
    3: ("/webhooks/slack", "slack", 1048576, 300),
    4: ("/webhooks/standard", "standard_webhooks", 1048576, 300),
    5: ("/webhooks/small", "stripe", 1024, 300),          # WH-05, WH-08 (copied record)
    8: ("/webhooks/big", "github", 4194304, None),        # 4 MiB Check (MaxRecvMsgSize)
    9: ("/webhooks/keyed", "stripe", 1048576, 300),       # auth=api_key + ip rate limit: two Checks
}
RECEIPTS, PLAIN, RLONLY = 6, 7, 10   # GET /webhooks/_receipts, POST /webhooks/plain (no policy),
#                                      POST /webhooks/rlonly (ip rate limit only: main ext_authz, no body)
KEYED_RL = {"id": "01938f4e-1a00-7000-8000-0000006f0009", "key_by": "ip", "requests": 100, "window_seconds": 3600}
RLONLY_RL = {"id": "01938f4e-1a00-7000-8000-0000006f000a", "key_by": "ip", "requests": 100000, "window_seconds": 60}
WH_FILTER = "apishield.webhook_authz"


def wh_route(n):
    path, provider, max_body, tol = WEBHOOK_ROUTES[n]
    if n == 9:
        r = p3lib.route(ENV_P6, rid(n), SVC_HOOK, path, methods=["POST"], auth="api_key", rl=KEYED_RL)
    else:
        r = p3lib.route(ENV_P6, rid(n), SVC_HOOK, path, methods=["POST"])
    ce = {"auth": "none", "env": ENV_P6, "route": rid(n), "wh_policy": pid(n), "wh_provider": provider}
    if provider != "github":
        ce["wh_tolerance_s"] = str(tol)
    # §16.2 renderer output: the main envoy.filters.http.ext_authz entry exactly as §13.4.4 (disabled
    # for auth=none without rl_*), plus the apishield.webhook_authz entry that enables the
    # disabled-by-default webhook filter: auth=none + wh_* context, per-route
    # with_request_body {max_request_bytes} only (no pack_as_bytes, no allow_partial_message).
    r["typed_per_filter_config"][WH_FILTER] = {
        "@type": EXT,
        "check_settings": {"context_extensions": ce,
                           "with_request_body": {"max_request_bytes": max_body}}}
    return r


def fragment():
    routes = [wh_route(n) for n in sorted(WEBHOOK_ROUTES)]
    routes.append(p3lib.route(ENV_P6, rid(RECEIPTS), SVC_HOOK, "/webhooks/_receipts", match="exact", methods=["GET"]))
    routes.append(p3lib.route(ENV_P6, rid(PLAIN), SVC_HOOK, "/webhooks/plain", methods=["POST"]))
    routes.append(p3lib.route(ENV_P6, rid(RLONLY), SVC_HOOK, "/webhooks/rlonly", methods=["POST"], rl=RLONLY_RL))
    # Most specific first is not needed: the paths do not overlap.
    return {"clusters": [p3lib.cluster(SVC_HOOK, [("upstream-webhook", 8080, 100)])],
            "virtual_host": {"domains": [HOST, HOST + ":8080"], "name": "env_" + p3lib.uuid_hex(ENV_P6),
                             "routes": routes}}


def gen_secrets():
    """Runtime secrets in each provider's format (canaries for WH-07)."""
    return {
        "github": "CANARYgh" + secrets.token_hex(16),
        "stripe": "whsec_CANARYst" + secrets.token_urlsafe(24),
        "slack": secrets.token_hex(16),
        "standard_webhooks": "whsec_" + base64.b64encode(secrets.token_bytes(32)).decode(),
        "small": "whsec_CANARYsm" + secrets.token_urlsafe(24),
    }


def route_secret(sec, n):
    if n == 5:
        return sec["small"]
    return sec[WEBHOOK_ROUTES[n][1]]


def sealspec(sec, key_hex, other_hex):
    specs = []
    for n in sorted(WEBHOOK_ROUTES):
        provider = WEBHOOK_ROUTES[n][1]
        specs.append({"name": str(n), "key_hex": key_hex, "env": ENV_P6, "policy": pid(n), "provider": provider,
                      "secrets": [{"id": sid(n), "secret": route_secret(sec, n), "not_after": None}]})
    specs.append({"name": "foreign", "key_hex": other_hex, "env": ENV_P6, "policy": pid(2), "provider": "stripe",
                  "secrets": [{"id": sid(2), "secret": sec["stripe"], "not_after": None}]})
    return specs


def mac(key, data):
    return hmac.new(key, data, hashlib.sha256).digest()


def sign(provider, secret, body, ts, variant, wid):
    if variant == "wrongsecret":
        secret = "whsec_" + base64.b64encode(secrets.token_bytes(32)).decode() if provider == "standard_webhooks" \
            else "wrong-" + secrets.token_hex(16)
    t = str(ts)
    if provider == "github":
        return ["X-Hub-Signature-256: sha256=" + mac(secret.encode(), body).hex()]
    if provider == "stripe":
        good = mac(secret.encode(), t.encode() + b"." + body).hex()
        if variant == "extra":
            wrong = secrets.token_hex(32)
            return ["Stripe-Signature: t=%s,v0=%s,v1=%s,secret=%s,destination=we_123,v1=%s"
                    % (t, secrets.token_hex(32), wrong, secrets.token_hex(8), good)]
        return ["Stripe-Signature: t=%s,v1=%s" % (t, good)]
    if provider == "slack":
        return ["X-Slack-Request-Timestamp: " + t,
                "X-Slack-Signature: v0=" + mac(secret.encode(), b"v0:" + t.encode() + b":" + body).hex()]
    key = base64.b64decode(secret[len("whsec_"):], validate=True)
    good = base64.b64encode(mac(key, wid.encode() + b"." + t.encode() + b"." + body)).decode()
    sig = "v1," + good
    if variant == "extra":
        sig = "v2,%s v1a,%s v1,%s v1,%s" % (secrets.token_hex(8), base64.b64encode(secrets.token_bytes(32)).decode(),
                                            base64.b64encode(secrets.token_bytes(32)).decode(), good)
    return ["Webhook-Id: " + wid, "Webhook-Timestamp: " + t, "Webhook-Signature: " + sig]


def main():
    cmd, a = sys.argv[1], sys.argv[2:]
    if cmd == "fragment":
        open(a[0], "w").write(p3lib.canon(fragment()))
    elif cmd == "secrets":
        sec = gen_secrets()
        json.dump(sec, open(os.path.join(a[0], "p6secrets.json"), "w"))
        print("\n".join(sec.values()))
    elif cmd == "sealspec":
        sec = json.load(open(os.path.join(a[0], "p6secrets.json")))
        print(json.dumps(sealspec(sec, a[1], a[2])))
    elif cmd == "sign":
        sec = json.load(open(os.path.join(a[0], "p6secrets.json")))
        n = int(a[1])
        body = open(a[2], "rb").read()
        wid = a[5] if len(a) > 5 else "msg_p6_" + secrets.token_hex(8)
        print("\n".join(sign(WEBHOOK_ROUTES[n][1], route_secret(sec, n), body, int(a[3]), a[4], wid)))
    elif cmd == "rid":
        print(rid(int(a[0])))
    elif cmd == "pid":
        print(pid(int(a[0])))
    elif cmd == "receipt_seq":
        d = json.load(open(a[0]))
        print(d["receipts"][0]["seq"] if d.get("receipts") else 0)
    else:
        raise SystemExit(__doc__)


if __name__ == "__main__":
    main()
