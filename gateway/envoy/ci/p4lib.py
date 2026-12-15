"""Phase 4 gateway smoke helpers (GATEWAY_CONTRACT §14). Python 3 stdlib only.
Used by gateway/envoy/ci/smoke-p4.sh; never by production code.

  fragment OUT                         smoke environment P4 fragment (§13.4.1 shape)
  routes_sql                           INSERT for the P4 routes the receiver may
                                       attribute (every P4 route except /p4/unknown)
  rid N                                print the route uuid of P4 route N
  load N CONC PORT HOST PATH [METHOD]  N requests on CONC keep-alive connections;
                                       PATH may contain {i} (0..N-1) or {rand}
                                       (16 random hex chars); prints JSON
                                       {"status": {code: n}, "elapsed_ms": n}
  get PORT HOST PATH BODYFILE          one GET with PATH sent byte-for-byte (no client
                                       normalisation or encoding); prints
                                       "STATUS X-REQUEST-ID" (- if absent), body to BODYFILE
  raw PORT HOST                        send one request whose path holds a raw 0xFF
                                       byte; prints the status code (or "closed")
  canary_jwt                           a JWT-shaped string carrying the canary
  promseries FILE                      number of sample lines in a Prometheus text file
  promnames FILE                       metric names referenced by a Grafana dashboard
"""
import base64
import http.client
import json
import os
import re
import secrets
import socket
import sys
import threading
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import p3lib  # noqa: E402

CANARY = "CANARY7f3a"
ENV_P4 = "01938f4e-1a00-7000-8000-00000000a0f4"   # smoke4.gateway.ci.localhost
ORG_P4 = "01938f4e-1a00-7000-8000-00000000f0f4"
SVC_REST = "01938f4e-1a00-7000-8000-00000000b4a1"     # upstream-rest-a
SVC_GQL = "01938f4e-1a00-7000-8000-00000000b4c1"      # upstream-graphql
SVC_HOOK = "01938f4e-1a00-7000-8000-00000000b4d1"     # upstream-webhook
HOST = "smoke4.gateway.ci.localhost"
UNKNOWN = 7  # rendered and served, but never inserted into routes (TEL-07)


def rid(n):
    return f"01938f4e-1a00-7000-8000-0000004c{n:04x}"


def fragment():
    E = ENV_P4
    s1 = "iss_" + p3lib.uuid_hex(p3lib.ISS_S1)   # provider rendered by smoke env S
    route = p3lib.route
    routes = [
        route(E, rid(1), SVC_REST, "/p4/v1", rewrite="/v1"),                        # check 10
        route(E, rid(2), SVC_REST, "/v1"),                                          # checks 4-8, 21
        route(E, rid(3), SVC_REST, "/p4/key", rewrite="/v1/echo", auth="api_key"),  # check 9
        route(E, rid(4), SVC_REST, "/p4/jwt", methods=["GET"], rewrite="/v1/echo", auth="jwt", jwt_req=s1),
        route(E, rid(5), SVC_GQL, "/graphql", match="exact", methods=["GET", "POST"]),  # check 16
        route(E, rid(6), SVC_HOOK, "/webhooks", methods=["POST"]),                   # check 17
        route(E, rid(UNKNOWN), SVC_REST, "/p4/unknown", rewrite="/v1/echo"),
        route(E, rid(8), SVC_REST, "/p4/agg", methods=["GET"], rewrite="/v1/status"),   # check 14
        route(E, rid(9), SVC_REST, "/p4/outage", rewrite="/v1/echo"),               # checks 11-13
    ]
    return {"clusters": sorted([
        p3lib.cluster(SVC_REST, [("upstream-rest-a", 8080, 100)]),
        p3lib.cluster(SVC_GQL, [("upstream-graphql", 8080, 100)]),
        p3lib.cluster(SVC_HOOK, [("upstream-webhook", 8080, 100)]),
    ], key=lambda c: c["name"]),
        "virtual_host": {"domains": [HOST, HOST + ":8080"], "name": "env_" + p3lib.uuid_hex(E),
                         "routes": routes}}


def routes_sql():
    rows = ",".join(f"('{rid(n)}','{ORG_P4}','{ENV_P4}','p4-route-{n}')" for n in range(1, 10) if n != UNKNOWN)
    return "INSERT INTO routes (id, organization_id, environment_id, name) VALUES " + rows + ";"


def load(n, conc, port, host, path, method="GET"):
    status, lock = {}, threading.Lock()
    nxt = iter(range(n))

    def worker():
        c = http.client.HTTPConnection("127.0.0.1", port, timeout=15)
        while True:
            with lock:
                i = next(nxt, None)
            if i is None:
                break
            p = path.replace("{i}", str(i)).replace("{rand}", secrets.token_hex(8))
            try:
                c.request(method, p, headers={"Host": host})
                r = c.getresponse()
                r.read()
                s = str(r.status)
                if r.getheader("connection", "").lower() == "close":
                    c.close()
                    c = http.client.HTTPConnection("127.0.0.1", port, timeout=15)
            except Exception as e:  # noqa: BLE001 - recorded as a failure status
                s = "error:" + type(e).__name__
                c.close()
                c = http.client.HTTPConnection("127.0.0.1", port, timeout=15)
            with lock:
                status[s] = status.get(s, 0) + 1
        c.close()

    t0 = time.time()
    ts = [threading.Thread(target=worker) for _ in range(conc)]
    for t in ts:
        t.start()
    for t in ts:
        t.join()
    return {"status": status, "elapsed_ms": int((time.time() - t0) * 1000)}


def get(port, host, path, bodyfile):
    """http.client sends the request target as given (it only refuses CR/LF/space)."""
    s = socket.create_connection(("127.0.0.1", port), timeout=10)
    try:
        s.sendall(b"GET " + path.encode() + b" HTTP/1.1\r\nHost: " + host.encode() + b"\r\nConnection: close\r\n\r\n")
        data = b""
        while True:
            chunk = s.recv(65536)
            if not chunk:
                break
            data += chunk
    finally:
        s.close()
    head, _, body = data.partition(b"\r\n\r\n")
    lines = head.decode("latin-1").split("\r\n")
    m = re.match(r"HTTP/1\.[01] (\d{3})", lines[0]) if lines else None
    rid_ = "-"
    chunked = False
    for l in lines[1:]:
        k, _, v = l.partition(":")
        if k.strip().lower() == "x-request-id":
            rid_ = v.strip()
        if k.strip().lower() == "transfer-encoding" and "chunked" in v.lower():
            chunked = True
    if chunked:
        out, rest = b"", body
        while rest:
            size, _, rest = rest.partition(b"\r\n")
            n = int(size.split(b";")[0] or b"0", 16)
            if n == 0:
                break
            out, rest = out + rest[:n], rest[n + 2:]
        body = out
    open(bodyfile, "wb").write(body)
    return (m.group(1) if m else "closed") + " " + rid_


def raw(port, host):
    s = socket.create_connection(("127.0.0.1", port), timeout=5)
    try:
        s.sendall(b"GET /v1/echo/raw\xffbyte HTTP/1.1\r\nHost: " + host.encode() + b"\r\nConnection: close\r\n\r\n")
        data = b""
        while b"\r\n" not in data:
            chunk = s.recv(4096)
            if not chunk:
                break
            data += chunk
    except OSError:
        data = b""
    finally:
        s.close()
    m = re.match(rb"HTTP/1\.[01] (\d{3})", data)
    return m.group(1).decode() if m else "closed"


def canary_jwt():
    enc = lambda o: base64.urlsafe_b64encode(json.dumps(o).encode()).rstrip(b"=").decode()  # noqa: E731
    return enc({"alg": "RS256", "kid": CANARY}) + "." + enc({"sub": CANARY + "-sub"}) + "." + CANARY + "sig"


def promseries(path):
    return sum(1 for l in open(path) if l.strip() and not l.startswith("#"))


def promnames(path):
    d = json.load(open(path))
    names = set()
    for p in d["panels"]:
        for t in p.get("targets", []):
            expr = re.sub(r"by \([^)]*\)", "", re.sub(r"\{[^}]*\}", "", t["expr"]))  # labels are not metrics
            for m in re.findall(r"\b(envoy_[a-z_]+|apishield_[a-z_]+)\b", expr):
                names.add(m)
    return sorted(names)


def main():
    cmd = sys.argv[1]
    if cmd == "fragment":
        open(sys.argv[2], "w").write(p3lib.canon(fragment()))
    elif cmd == "routes_sql":
        print(routes_sql())
    elif cmd == "rid":
        print(rid(int(sys.argv[2])))
    elif cmd == "load":
        n, conc, port, host, path = int(sys.argv[2]), int(sys.argv[3]), int(sys.argv[4]), sys.argv[5], sys.argv[6]
        method = sys.argv[7] if len(sys.argv) > 7 else "GET"
        print(json.dumps(load(n, conc, port, host, path, method), sort_keys=True))
    elif cmd == "get":
        print(get(int(sys.argv[2]), sys.argv[3], sys.argv[4], sys.argv[5]))
    elif cmd == "raw":
        print(raw(int(sys.argv[2]), sys.argv[3]))
    elif cmd == "canary_jwt":
        print(canary_jwt())
    elif cmd == "promseries":
        print(promseries(sys.argv[2]))
    elif cmd == "promnames":
        print("\n".join(promnames(sys.argv[2])))
    else:
        raise SystemExit(__doc__)


if __name__ == "__main__":
    main()
