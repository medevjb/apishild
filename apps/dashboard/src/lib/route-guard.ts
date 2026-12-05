/**
 * Decision used by `src/proxy.ts`. A UX optimisation only: it sends visitors without a session
 * cookie to /login before rendering the console. It cannot tell a valid session from an expired
 * one; the API's 401 handling and server-side authorization are the real controls (ADR-0006).
 */

export const DEFAULT_SESSION_COOKIE = "apishield_session";

const PUBLIC_EXACT = new Set(["/login", "/healthz", "/favicon.ico", "/robots.txt"]);
const PUBLIC_PREFIXES = ["/_next/", "/api/", "/sanctum/"];
const STATIC_FILE = /\.(?:svg|png|jpe?g|gif|webp|avif|ico|txt|xml|webmanifest|woff2?|css|js|map)$/i;

export function isPublicPath(pathname: string): boolean {
  if (PUBLIC_EXACT.has(pathname)) return true;
  if (PUBLIC_PREFIXES.some((prefix) => pathname.startsWith(prefix))) return true;
  return STATIC_FILE.test(pathname);
}

export type GuardDecision = { type: "next" } | { type: "redirect"; location: string };

export function guardRequest(pathname: string, search: string, hasSessionCookie: boolean): GuardDecision {
  if (hasSessionCookie || isPublicPath(pathname)) return { type: "next" };
  const target = `${pathname}${search}`;
  const location = target === "/" ? "/login" : `/login?next=${encodeURIComponent(target)}`;
  return { type: "redirect", location };
}
