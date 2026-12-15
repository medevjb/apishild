import { NextResponse, type NextRequest } from "next/server";

import { backendRequestHeaders, isBackendPath } from "@/lib/forwarded-headers";
import { DEFAULT_SESSION_COOKIE, guardRequest } from "@/lib/route-guard";
import { buildContentSecurityPolicy, createNonce } from "@/lib/security-headers";

/**
 * 1. `/api` and `/sanctum` (rewritten to Laravel in next.config): forwarding headers are rebuilt so
 *    Laravel only ever sees the real peer address (P5-01, src/lib/forwarded-headers.ts).
 * 2. Pages: a per-request CSP nonce (P5-06), and visitors without a session cookie go to /login.
 *    The redirect is a UX optimisation only: authorization is enforced by the Laravel API
 *    (ADR-0006), and a stale cookie is caught by the client's 401 handling.
 */
export function proxy(request: NextRequest) {
  const { pathname, search } = request.nextUrl;

  if (isBackendPath(pathname)) {
    return NextResponse.next({ request: { headers: backendRequestHeaders(request.headers) } });
  }

  const cookieName = process.env.SESSION_COOKIE_NAME?.trim() || DEFAULT_SESSION_COOKIE;
  const decision = guardRequest(pathname, search, request.cookies.has(cookieName));
  if (decision.type === "redirect") {
    return NextResponse.redirect(new URL(decision.location, request.url));
  }

  const nonce = createNonce();
  const csp = buildContentSecurityPolicy(nonce, { dev: process.env.NODE_ENV === "development" });
  const headers = new Headers(request.headers);
  headers.set("x-nonce", nonce);
  headers.set("content-security-policy", csp);
  const response = NextResponse.next({ request: { headers } });
  response.headers.set("Content-Security-Policy", csp);
  return response;
}

export const config = {
  // Skip Next internals, the health probe and static files. /api and /sanctum are matched so their
  // forwarding headers can be rebuilt before the rewrite.
  matcher: [
    "/api/:path*",
    "/sanctum/:path*",
    "/((?!_next/static|_next/image|healthz$|favicon\\.ico$|.*\\.(?:svg|png|jpg|jpeg|gif|webp|avif|ico|txt|xml|webmanifest|woff2?)$).*)",
  ],
};
