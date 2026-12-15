import { NextRequest } from "next/server";
import { describe, expect, it } from "vitest";

import { STATIC_SECURITY_HEADERS, buildContentSecurityPolicy } from "@/lib/security-headers";
import { proxy } from "@/proxy";

import nextConfig from "../next.config";

function page(path: string, cookie?: string) {
  return proxy(new NextRequest(`http://localhost:3000${path}`, cookie ? { headers: { cookie } } : undefined));
}

function directives(csp: string): Map<string, string[]> {
  return new Map(
    csp.split(";").map((part) => {
      const [name, ...values] = part.trim().split(/\s+/);
      return [name, values];
    }),
  );
}

describe("security headers (P5-06)", () => {
  it.each(["/login", "/"])("%s gets a nonce CSP that is also passed to the renderer", (path) => {
    const response = page(path, "apishield_session=x");
    const csp = response.headers.get("content-security-policy");
    expect(csp).toBeTruthy();
    const nonce = /'nonce-([^']+)'/.exec(csp!)?.[1];
    expect(nonce).toMatch(/^[A-Za-z0-9+/]{22}==$/);
    // Next.js reads the nonce from the request's CSP header; the layout reads x-nonce.
    expect(response.headers.get("x-middleware-request-content-security-policy")).toBe(csp);
    expect(response.headers.get("x-middleware-request-x-nonce")).toBe(nonce);
  });

  it("uses a fresh nonce per request", () => {
    const a = page("/login").headers.get("content-security-policy");
    const b = page("/login").headers.get("content-security-policy");
    expect(a).not.toBe(b);
  });

  it("allows only nonce-bearing scripts and forbids framing, plugins and base rewriting", () => {
    const csp = directives(buildContentSecurityPolicy("abc"));
    expect(csp.get("script-src")).toEqual(["'self'", "'nonce-abc'", "'strict-dynamic'"]);
    expect(csp.get("script-src")).not.toContain("'unsafe-inline'");
    expect(csp.get("frame-ancestors")).toEqual(["'none'"]);
    expect(csp.get("object-src")).toEqual(["'none'"]);
    expect(csp.get("base-uri")).toEqual(["'none'"]);
    expect(csp.get("connect-src")).toEqual(["'self'"]);
    expect(csp.get("default-src")).toEqual(["'self'"]);
  });

  it("adds eval and the HMR socket only for next dev", () => {
    const csp = directives(buildContentSecurityPolicy("abc", { dev: true }));
    expect(csp.get("script-src")).toContain("'unsafe-eval'");
    expect(csp.get("connect-src")).toEqual(["'self'", "ws:", "wss:"]);
  });

  it("next.config sends the static headers on every path", async () => {
    const rules = await nextConfig.headers!();
    expect(rules).toEqual([{ source: "/:path*", headers: [...STATIC_SECURITY_HEADERS] }]);
    const byName = Object.fromEntries(STATIC_SECURITY_HEADERS.map(({ key, value }) => [key, value]));
    expect(byName).toMatchObject({
      "X-Content-Type-Options": "nosniff",
      "X-Frame-Options": "DENY",
      "Referrer-Policy": "strict-origin-when-cross-origin",
    });
    expect(byName["Permissions-Policy"]).toContain("camera=()");
  });
});

describe("session redirect", () => {
  it("sends visitors without a session cookie to /login", () => {
    const response = page("/routes?x=1");
    expect(response.status).toBe(307);
    expect(response.headers.get("location")).toBe("http://localhost:3000/login?next=%2Froutes%3Fx%3D1");
  });

  it("does not redirect API calls", () => {
    expect(page("/api/v1/me").headers.get("location")).toBeNull();
  });
});
