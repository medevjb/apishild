import { NextResponse, type NextRequest } from "next/server";

import { DEFAULT_SESSION_COOKIE, guardRequest } from "@/lib/route-guard";

/**
 * Sends visitors without a session cookie to /login before rendering the console.
 * UX optimisation only: authorization is enforced by the Laravel API (ADR-0006), and a stale
 * cookie is caught by the client's 401 handling.
 */
export function proxy(request: NextRequest) {
  const cookieName = process.env.SESSION_COOKIE_NAME?.trim() || DEFAULT_SESSION_COOKIE;
  const decision = guardRequest(
    request.nextUrl.pathname,
    request.nextUrl.search,
    request.cookies.has(cookieName),
  );
  if (decision.type === "redirect") {
    return NextResponse.redirect(new URL(decision.location, request.url));
  }
  return NextResponse.next();
}

export const config = {
  // Skip the API/CSRF rewrites, Next internals, the health probe, the login page and static files.
  matcher: [
    "/((?!api/|sanctum/|_next/static|_next/image|healthz$|login$|favicon\\.ico$|.*\\.(?:svg|png|jpg|jpeg|gif|webp|avif|ico|txt|xml|webmanifest|woff2?)$).*)",
  ],
};
