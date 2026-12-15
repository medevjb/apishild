"""Phase 5 gateway smoke helpers (request-body cap, request timeouts). Python 3 stdlib only.
Used by gateway/envoy/ci/smoke-p5.sh; never by production code.

Every command talks raw HTTP/1.1 over one TCP connection to 127.0.0.1:PORT, so the
exact framing (Content-Length vs chunked, how much of the body is sent, whether the
request is finished) is under the test's control. A reader thread runs while the
body is being sent, so a response the gateway writes before the request is complete
(413, 408, an early upstream answer) is captured even if the gateway then closes the
connection. Each command prints one JSON object:

  {"status": "413" | ... | "none" (no response within WAIT) | "closed" (closed, no response),
   "elapsed_ms": time from the first byte sent to the response status line,
   "sent": body bytes the client managed to write,
   "request_id": x-request-id response header or null,
   "upstream": x-upstream-instance response header or null (set only by the demo upstreams),
   "body": response body (parsed JSON if it is JSON, else at most 300 characters of text)}

  send PORT HOST PATH MODE DECLARED SEND FINISH WAIT
       MODE cl: headers carry Content-Length: DECLARED; MODE chunked: Transfer-Encoding: chunked.
       Sends SEND random body bytes (64 KiB pieces / chunks); FINISH=1 ends the request
       (chunked: the terminating chunk), FINISH=0 leaves it open. Waits at most WAIT
       seconds after the last byte for the response.
  drip PORT HOST PATH INTERVAL MAXWAIT
       chunked request that sends a 1-byte chunk every INTERVAL seconds and never ends;
       stops at the first response or after MAXWAIT seconds.
  slowheaders PORT HOST MAXWAIT
       sends an incomplete header block and nothing more; reports when the gateway answers
       or closes the connection.
  raw PORT PAYLOAD WAIT
       sends PAYLOAD byte-for-byte (backslash escapes such as \\r\\n and \\x00 are decoded,
       every other character is one Latin-1 byte) and waits at most WAIT seconds for an answer.
"""
import codecs
import json
import os
import re
import socket
import sys
import threading
import time

PIECE = 65536


class Conn:
    def __init__(self, port):
        self.s = socket.create_connection(("127.0.0.1", port), timeout=5)
        self.s.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
        self.buf = b""
        self.closed_at = None
        self.head_at = None
        self.t0 = time.monotonic()
        self.lock = threading.Lock()
        self.head_seen = threading.Event()
        self.done = threading.Event()
        threading.Thread(target=self._read, daemon=True).start()

    def _read(self):
        # The socket timeout (5 s) also bounds each sendall, so a gateway that stops
        # reading cannot hang the sender; the reader just keeps waiting.
        try:
            while True:
                try:
                    d = self.s.recv(65536)
                except socket.timeout:
                    continue
                if not d:
                    break
                with self.lock:
                    self.buf += d
                    if self.head_at is None and re.search(rb"HTTP/1\.[01] [2-9]\d\d ", self.buf):
                        self.head_at = time.monotonic()
                    if self.head_at is not None and self._complete():
                        break
                if self.head_at is not None:
                    self.head_seen.set()
        except OSError:
            pass
        self.closed_at = time.monotonic()
        if self.head_at is not None:
            self.head_seen.set()
        self.done.set()

    def _final(self):
        # Skip interim 1xx responses (100 Continue).
        b = self.buf
        while True:
            m = re.match(rb"HTTP/1\.[01] 1\d\d [^\r\n]*\r\n(?:[^\r\n]+\r\n)*\r\n", b)
            if not m:
                return b
            b = b[m.end():]

    def _complete(self):
        b = self._final()
        i = b.find(b"\r\n\r\n")
        if i < 0:
            return False
        m = re.search(rb"(?im)^content-length:\s*(\d+)\r$", b[:i + 2])
        return m is not None and len(b) - i - 4 >= int(m.group(1))

    def send(self, data):
        try:
            self.s.sendall(data)
            return True
        except OSError:
            return False

    def responded(self):
        with self.lock:
            return self.head_at is not None and re.match(rb"HTTP/1\.[01] [2-9]", self._final()) is not None

    def result(self, sent, wait):
        deadline = time.monotonic() + wait
        while time.monotonic() < deadline and not self.responded() and not self.done.is_set():
            time.sleep(0.05)
        if self.responded():
            self.done.wait(3)
        with self.lock:
            b = self._final()
        closed_at = self.closed_at
        try:
            self.s.close()
        except OSError:
            pass
        m = re.match(rb"HTTP/1\.[01] (\d{3})", b)
        out = {"status": None, "elapsed_ms": None, "sent": sent, "request_id": None, "upstream": None, "body": None}
        if not m:
            out["status"] = "closed" if closed_at is not None else "none"
            out["elapsed_ms"] = int(((closed_at or time.monotonic()) - self.t0) * 1000)
            return out
        out["status"] = m.group(1).decode()
        out["elapsed_ms"] = int((self.head_at - self.t0) * 1000)
        i = b.find(b"\r\n\r\n")
        head, body = (b[:i], b[i + 4:]) if i >= 0 else (b, b"")
        for line in head.split(b"\r\n")[1:]:
            k, _, v = line.partition(b":")
            k = k.strip().lower()
            if k == b"x-request-id":
                out["request_id"] = v.strip().decode("latin-1")
            elif k == b"x-upstream-instance":
                out["upstream"] = v.strip().decode("latin-1")
        try:
            out["body"] = json.loads(body.decode("utf-8"))
        except ValueError:
            out["body"] = body[:300].decode("latin-1")
        return out


def head(host, path, extra):
    return ("POST %s HTTP/1.1\r\nHost: %s\r\nContent-Type: application/octet-stream\r\n%s\r\n"
            % (path, host, "".join(h + "\r\n" for h in extra))).encode()


def send(port, host, path, mode, declared, nsend, finish, wait):
    if mode == "cl":
        extra = ["Content-Length: %d" % declared]
    elif mode == "chunked":
        extra = ["Transfer-Encoding: chunked"]
    else:
        raise SystemExit("mode must be cl or chunked")
    c = Conn(port)
    sent = 0
    ok = c.send(head(host, path, extra))
    while ok and sent < nsend and not c.responded():
        n = min(PIECE, nsend - sent)
        data = os.urandom(n)
        if mode == "chunked":
            data = b"%x\r\n" % n + data + b"\r\n"
        ok = c.send(data)
        if ok:
            sent += n
    if ok and finish and not c.responded() and mode == "chunked":
        c.send(b"0\r\n\r\n")
    return c.result(sent, wait)


def drip(port, host, path, interval, maxwait):
    c = Conn(port)
    sent = 0
    ok = c.send(head(host, path, ["Transfer-Encoding: chunked"]))
    end = time.monotonic() + maxwait
    while ok and time.monotonic() < end and not c.responded() and not c.done.is_set():
        ok = c.send(b"1\r\nx\r\n")
        if ok:
            sent += 1
        nxt = time.monotonic() + interval
        while time.monotonic() < min(nxt, end) and not c.responded() and not c.done.is_set():
            time.sleep(0.05)
    return c.result(sent, 1)


def slowheaders(port, host, maxwait):
    c = Conn(port)
    c.send(("GET /v1/echo HTTP/1.1\r\nHost: %s\r\nX-Slow: " % host).encode())
    return c.result(0, maxwait)


def raw(port, payload, wait):
    c = Conn(port)
    c.send(codecs.decode(payload, "unicode_escape").encode("latin-1"))
    return c.result(0, wait)


def main():
    cmd, a = sys.argv[1], sys.argv[2:]
    if cmd == "send":
        r = send(int(a[0]), a[1], a[2], a[3], int(a[4]), int(a[5]), a[6] == "1", float(a[7]))
    elif cmd == "drip":
        r = drip(int(a[0]), a[1], a[2], float(a[3]), float(a[4]))
    elif cmd == "raw":
        r = raw(int(a[0]), a[1], float(a[2]))
    elif cmd == "slowheaders":
        r = slowheaders(int(a[0]), a[1], float(a[2]))
    else:
        raise SystemExit("unknown command " + cmd)
    print(json.dumps(r))


if __name__ == "__main__":
    main()
