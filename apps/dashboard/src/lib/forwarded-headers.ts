/**
 * Client-IP integrity for the same-origin proxy to Laravel (security review P5-01).
 *
 * Laravel trusts the dashboard as a proxy and reads the client address from `X-Forwarded-For`.
 * Next.js only fills that header when it is absent and copies every inbound header onto the
 * rewritten request, so a browser-sent value would reach Laravel unchanged. Two layers stop it:
 *
 * 1. `installForwardedHeaderGuard` (run from `src/instrumentation.ts`) subscribes to Node's
 *    `http.server.request.start` diagnostics channel, which fires for every request before Next.js
 *    sees it. It drops every client forwarding header, sets `X-Forwarded-For` to the TCP peer and
 *    stamps the request with a per-process marker.
 * 2. `src/proxy.ts` rewrites the headers of `/api` and `/sanctum` requests with
 *    `backendRequestHeaders`: it removes the marker and, if the marker is missing or wrong (a
 *    request accepted before the guard was installed, or a forged marker), drops all forwarding
 *    headers so Laravel falls back to the dashboard's own address instead of a client-chosen one.
 */

import type { IncomingHttpHeaders } from "node:http";

/** Headers a client could use to claim another address, host or scheme. */
export const CLIENT_FORWARDING_HEADERS = [
  "forwarded",
  "x-forwarded-for",
  "x-forwarded-host",
  "x-forwarded-proto",
  "x-forwarded-port",
  "x-real-ip",
] as const;

/** Internal marker set by the guard; never forwarded to Laravel. */
export const PEER_MARKER_HEADER = "x-apishield-peer-verified";

const TOKEN_KEY = Symbol.for("apishield.forwardedHeaderGuard.token");
type GuardGlobal = typeof globalThis & { [TOKEN_KEY]?: string };

/** The per-process marker value, or undefined when the guard is not installed. */
export function guardToken(): string | undefined {
  return (globalThis as GuardGlobal)[TOKEN_KEY];
}

/** `::ffff:203.0.113.7` → `203.0.113.7`; other addresses are returned unchanged. */
export function normalisePeerAddress(address: string | undefined): string | undefined {
  if (!address) return undefined;
  const mapped = /^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i.exec(address);
  return mapped ? mapped[1] : address;
}

/**
 * Mutates Node's incoming headers in place: removes every client forwarding header and the marker,
 * then sets `x-forwarded-for` to the TCP peer and the marker to `token`.
 */
export function sanitiseIncomingHeaders(
  headers: IncomingHttpHeaders,
  remoteAddress: string | undefined,
  token: string,
): void {
  for (const name of CLIENT_FORWARDING_HEADERS) delete headers[name];
  delete headers[PEER_MARKER_HEADER];
  const peer = normalisePeerAddress(remoteAddress);
  if (!peer) return;
  headers["x-forwarded-for"] = peer;
  headers[PEER_MARKER_HEADER] = token;
}

/**
 * Headers for a request that Next.js rewrites to Laravel. Keeps `x-forwarded-for` only when the
 * guard verified it; otherwise every forwarding header is dropped. The marker never leaves.
 */
export function backendRequestHeaders(incoming: Headers, token: string | undefined = guardToken()): Headers {
  const headers = new Headers(incoming);
  const verified = token !== undefined && headers.get(PEER_MARKER_HEADER) === token;
  headers.delete(PEER_MARKER_HEADER);
  headers.delete("forwarded");
  headers.delete("x-real-ip");
  if (!verified) {
    for (const name of CLIENT_FORWARDING_HEADERS) headers.delete(name);
  }
  return headers;
}

/** True for paths that next.config rewrites to Laravel. */
export function isBackendPath(pathname: string): boolean {
  return /^\/(?:api|sanctum)(?:\/|$)/.test(pathname);
}
