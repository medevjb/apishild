import { randomBytes } from "node:crypto";
import diagnosticsChannel from "node:diagnostics_channel";
import type { IncomingMessage } from "node:http";

import { guardToken, sanitiseIncomingHeaders } from "@/lib/forwarded-headers";

const TOKEN_KEY = Symbol.for("apishield.forwardedHeaderGuard.token");
const CHANNEL = "http.server.request.start";

type RequestStart = { request: IncomingMessage };

function onRequestStart(message: unknown): void {
  const { request } = message as RequestStart;
  const token = guardToken();
  if (!token || !request?.headers) return;
  sanitiseIncomingHeaders(request.headers, request.socket?.remoteAddress, token);
}

/**
 * Installs the process-wide guard (see forwarded-headers.ts). Idempotent. Node publishes
 * `http.server.request.start` synchronously before the server's `request` listeners run, so
 * Next.js, the proxy and the rewrite only ever see the sanitised headers.
 */
export function installForwardedHeaderGuard(): void {
  const scope = globalThis as typeof globalThis & { [TOKEN_KEY]?: string };
  if (scope[TOKEN_KEY]) return;
  scope[TOKEN_KEY] = randomBytes(24).toString("base64url");
  diagnosticsChannel.subscribe(CHANNEL, onRequestStart);
}

/** Test hook: removes the guard and its token. */
export function uninstallForwardedHeaderGuard(): void {
  const scope = globalThis as typeof globalThis & { [TOKEN_KEY]?: string };
  diagnosticsChannel.unsubscribe(CHANNEL, onRequestStart);
  delete scope[TOKEN_KEY];
}
