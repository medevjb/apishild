import { createServer, request as httpRequest, type IncomingHttpHeaders, type Server } from "node:http";
import type { AddressInfo } from "node:net";

import { NextRequest } from "next/server";
import { afterEach, describe, expect, it } from "vitest";

import { installForwardedHeaderGuard, uninstallForwardedHeaderGuard } from "@/lib/forwarded-header-guard";
import {
  PEER_MARKER_HEADER,
  backendRequestHeaders,
  guardToken,
  isBackendPath,
  normalisePeerAddress,
  sanitiseIncomingHeaders,
} from "@/lib/forwarded-headers";
import { proxy } from "@/proxy";

const SPOOFED = {
  "x-forwarded-for": "6.6.6.6, 10.0.0.1",
  "x-forwarded-host": "evil.example",
  "x-forwarded-proto": "https",
  "x-forwarded-port": "443",
  "x-real-ip": "7.7.7.7",
  forwarded: "for=8.8.8.8",
};

/** What NextResponse.next({ request: { headers } }) tells Next.js to send onward. */
function forwardedRequestHeaders(response: Response): Record<string, string> {
  const names = (response.headers.get("x-middleware-override-headers") ?? "").split(",").filter(Boolean);
  return Object.fromEntries(names.map((name) => [name, response.headers.get(`x-middleware-request-${name}`) ?? ""]));
}

describe("sanitiseIncomingHeaders", () => {
  it("replaces every client forwarding header with the TCP peer and the marker", () => {
    const headers: IncomingHttpHeaders = { ...SPOOFED, [PEER_MARKER_HEADER]: "forged", host: "localhost:3000" };
    sanitiseIncomingHeaders(headers, "::ffff:172.30.1.1", "tok");
    expect(headers).toEqual({ host: "localhost:3000", "x-forwarded-for": "172.30.1.1", [PEER_MARKER_HEADER]: "tok" });
  });

  it("sets nothing when the peer address is unknown", () => {
    const headers: IncomingHttpHeaders = { ...SPOOFED };
    sanitiseIncomingHeaders(headers, undefined, "tok");
    expect(headers).toEqual({});
  });

  it("normalises IPv4-mapped IPv6 only", () => {
    expect(normalisePeerAddress("::ffff:203.0.113.7")).toBe("203.0.113.7");
    expect(normalisePeerAddress("2001:db8::1")).toBe("2001:db8::1");
    expect(normalisePeerAddress("127.0.0.1")).toBe("127.0.0.1");
  });
});

describe("backendRequestHeaders", () => {
  it("keeps a verified X-Forwarded-For and never forwards the marker", () => {
    const out = backendRequestHeaders(new Headers({ "x-forwarded-for": "172.30.1.1", [PEER_MARKER_HEADER]: "tok" }), "tok");
    expect(out.get("x-forwarded-for")).toBe("172.30.1.1");
    expect(out.has(PEER_MARKER_HEADER)).toBe(false);
  });

  it.each([
    ["no guard installed", undefined, undefined],
    ["missing marker", "tok", undefined],
    ["forged marker", "tok", "guess"],
  ])("drops every forwarding header with %s", (_label, token, marker) => {
    const incoming = new Headers({ ...SPOOFED, ...(marker ? { [PEER_MARKER_HEADER]: marker } : {}) });
    const out = backendRequestHeaders(incoming, token);
    for (const name of [...Object.keys(SPOOFED), PEER_MARKER_HEADER]) expect(out.has(name)).toBe(false);
  });

  it("matches only the rewritten prefixes", () => {
    expect(isBackendPath("/api/v1/me")).toBe(true);
    expect(isBackendPath("/sanctum/csrf-cookie")).toBe(true);
    expect(isBackendPath("/api")).toBe(true);
    expect(isBackendPath("/apis")).toBe(false);
    expect(isBackendPath("/routes/api")).toBe(false);
  });
});

describe("forwarding-header guard end to end (P5-01)", () => {
  let server: Server | undefined;

  afterEach(async () => {
    uninstallForwardedHeaderGuard();
    await new Promise<void>((resolve) => (server ? server.close(() => resolve()) : resolve()));
    server = undefined;
  });

  /** Sends `headers` to a real Node server and returns the headers its request listener saw. */
  async function headersSeenByServer(headers: Record<string, string>): Promise<IncomingHttpHeaders> {
    let seen: IncomingHttpHeaders = {};
    server = createServer((req, res) => {
      seen = { ...req.headers };
      res.end();
    });
    await new Promise<void>((resolve) => server!.listen(0, "127.0.0.1", resolve));
    const { port } = server.address() as AddressInfo;
    await new Promise<void>((resolve, reject) => {
      const req = httpRequest({ host: "127.0.0.1", port, path: "/api/v1/auth/login", method: "POST", headers }, (res) => {
        res.resume();
        res.on("end", resolve);
      });
      req.on("error", reject);
      req.end();
    });
    return seen;
  }

  it("a client X-Forwarded-For never reaches the backend; the real peer does", async () => {
    installForwardedHeaderGuard();
    const seen = await headersSeenByServer({ ...SPOOFED, [PEER_MARKER_HEADER]: "guess" });

    expect(seen["x-forwarded-for"]).toBe("127.0.0.1");
    for (const name of ["x-forwarded-host", "x-forwarded-proto", "x-forwarded-port", "x-real-ip", "forwarded"]) {
      expect(seen[name]).toBeUndefined();
    }
    expect(seen[PEER_MARKER_HEADER]).toBe(guardToken());

    // The proxy then builds the headers Next.js sends to Laravel.
    const request = new NextRequest("http://localhost:3000/api/v1/auth/login", {
      method: "POST",
      headers: seen as Record<string, string>,
    });
    const onward = forwardedRequestHeaders(proxy(request));
    expect(onward["x-forwarded-for"]).toBe("127.0.0.1");
    expect(onward).not.toHaveProperty(PEER_MARKER_HEADER);
    expect(Object.values(onward)).not.toContain("6.6.6.6, 10.0.0.1");
  });

  it("without the guard the proxy drops the client's X-Forwarded-For instead of trusting it", async () => {
    const seen = await headersSeenByServer({ ...SPOOFED });
    expect(seen["x-forwarded-for"]).toBe(SPOOFED["x-forwarded-for"]); // what Node delivers unguarded

    const request = new NextRequest("http://localhost:3000/sanctum/csrf-cookie", { headers: seen as Record<string, string> });
    const onward = forwardedRequestHeaders(proxy(request));
    for (const name of Object.keys(SPOOFED)) expect(onward).not.toHaveProperty(name);
  });
});
