"""Concurrency and volume helpers for the Phase 3 gateway smoke (stdlib only).

  burst N PORT HOST PATH [Header: value]...   N requests released at once (one
                                              connection each); prints JSON
                                              {"status": {code: n}, "retry_after": [...],
                                               "bad_retry_after": n, "elapsed_ms": n}
  seq   N PORT HOST PATH [Header: value]...   N sequential requests on one
                                              keep-alive connection; prints JSON
                                              {"status": {...}, "instance": {...}}
  wait_window WINDOW_S MIN_REMAINING_S        block until the epoch-aligned window
                                              has >= MIN_REMAINING_S left (waits for
                                              the next boundary if needed)
  wait_phase WINDOW_S LO_S HI_S               block until LO <= (now mod WINDOW) < HI
  wait_boundary WINDOW_S OFFSET_S             block until the next boundary + OFFSET
"""
import http.client
import json
import sys
import threading
import time


def headers_from(args):
    h = {}
    for a in args:
        k, v = a.split(":", 1)
        h[k.strip()] = v.strip()
    return h


def one(port, host, path, hdrs):
    c = http.client.HTTPConnection("127.0.0.1", port, timeout=10)
    try:
        c.request("GET", path, headers={"Host": host, **hdrs})
        r = c.getresponse()
        r.read()
        return r.status, r.getheader("retry-after"), r.getheader("x-upstream-instance")
    finally:
        c.close()


def burst(n, port, host, path, hdrs):
    results = [None] * n
    gate = threading.Barrier(n)

    def worker(i):
        gate.wait()
        try:
            results[i] = one(port, host, path, hdrs)
        except Exception as e:  # noqa: BLE001 - recorded as a failure status
            results[i] = ("error:" + type(e).__name__, None, None)

    t0 = time.time()
    ts = [threading.Thread(target=worker, args=(i,)) for i in range(n)]
    for t in ts:
        t.start()
    for t in ts:
        t.join()
    status, ras, bad = {}, [], 0
    for s, ra, _ in results:
        status[str(s)] = status.get(str(s), 0) + 1
        if s == 429:
            if ra is None or not ra.isdigit():
                bad += 1
            else:
                ras.append(int(ra))
    return {"status": status, "retry_after": sorted(set(ras)), "bad_retry_after": bad,
            "elapsed_ms": int((time.time() - t0) * 1000)}


def seq(n, port, host, path, hdrs):
    c = http.client.HTTPConnection("127.0.0.1", port, timeout=10)
    status, inst = {}, {}
    for _ in range(n):
        c.request("GET", path, headers={"Host": host, **hdrs})
        r = c.getresponse()
        r.read()
        status[str(r.status)] = status.get(str(r.status), 0) + 1
        i = r.getheader("x-upstream-instance") or "-"
        inst[i] = inst.get(i, 0) + 1
        if r.getheader("connection", "").lower() == "close":
            c.close()
            c = http.client.HTTPConnection("127.0.0.1", port, timeout=10)
    c.close()
    return {"status": status, "instance": inst}


def wait_window(w, min_remaining):
    rem = w - (time.time() % w)
    if rem < min_remaining:
        time.sleep(rem + 0.05)


def wait_phase(w, lo, hi):
    while True:
        p = time.time() % w
        if lo <= p < hi:
            return
        time.sleep(((lo - p) % w) if p >= hi or p < lo else 0.01)


def wait_boundary(w, off):
    time.sleep(w - (time.time() % w) + off)


def main():
    cmd = sys.argv[1]
    if cmd in ("burst", "seq"):
        n, port, host, path = int(sys.argv[2]), int(sys.argv[3]), sys.argv[4], sys.argv[5]
        f = burst if cmd == "burst" else seq
        print(json.dumps(f(n, port, host, path, headers_from(sys.argv[6:])), sort_keys=True))
    elif cmd == "wait_window":
        wait_window(float(sys.argv[2]), float(sys.argv[3]))
    elif cmd == "wait_phase":
        wait_phase(float(sys.argv[2]), float(sys.argv[3]), float(sys.argv[4]))
    elif cmd == "wait_boundary":
        wait_boundary(float(sys.argv[2]), float(sys.argv[3]))
    else:
        raise SystemExit(__doc__)


if __name__ == "__main__":
    main()
