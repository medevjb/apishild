import type { PathMatch } from "@/lib/api/types";

/**
 * Client-side mirror of the route path grammar in docs/openapi.yaml (`RoutePath`,
 * `PrefixRewrite`). UX only: it explains problems while typing; the API re-validates.
 */

export const ROUTE_PATH_MAX = 512;
export const ROUTE_PATH_PATTERN = /^(\/|(\/[A-Za-z0-9._~-]+)+\/?)$/;
export const PREFIX_REWRITE_PATTERN = /^(\/|(\/[A-Za-z0-9._~-]+)+)$/;
const DOT_SEGMENT = /(^|\/)\.\.?(\/|$)/;
const ALLOWED_CHAR = /[A-Za-z0-9._~\-/]/;

/** Port the gateway listens on (GATEWAY_CONTRACT §2). */
export const GATEWAY_PORT = 8080;

function firstInvalidChar(value: string): string | null {
  for (const char of value) {
    if (!ALLOWED_CHAR.test(char)) return char;
  }
  return null;
}

function describeChar(char: string): string {
  if (char === " ") return "a space";
  if (char === "\t") return "a tab";
  return `“${char}”`;
}

/** Problems shared by paths and rewrites, in the order a user would fix them. */
function commonProblems(value: string, label: string): string[] {
  if (value.length === 0) return [`Enter a ${label}.`];
  const problems: string[] = [];
  if (!value.startsWith("/")) problems.push(`The ${label} must start with “/”.`);
  if (value.length > ROUTE_PATH_MAX) problems.push(`The ${label} must be at most ${ROUTE_PATH_MAX} characters.`);
  const bad = firstInvalidChar(value);
  if (bad !== null) {
    problems.push(
      `${describeChar(bad)} is not allowed. Use letters, digits and . _ ~ - / only (no %-encoding, query string or fragment).`,
    );
  }
  if (value.includes("//")) problems.push(`The ${label} must not contain an empty segment (“//”).`);
  if (DOT_SEGMENT.test(value)) problems.push(`The ${label} must not contain “.” or “..” segments.`);
  return problems;
}

/** Problems with a route path for the given match type; empty when valid. */
export function routePathProblems(path: string, pathMatch: PathMatch): string[] {
  const problems = commonProblems(path, "path");
  if (problems.length === 0 && pathMatch === "prefix" && path !== "/" && path.endsWith("/")) {
    problems.push("A prefix path must not end with “/” (except the root path “/”).");
  }
  if (problems.length === 0 && !ROUTE_PATH_PATTERN.test(path)) problems.push("The path is not valid.");
  return problems;
}

/** Problems with a prefix rewrite; empty when valid or not set. */
export function prefixRewriteProblems(rewrite: string, path: string, pathMatch: PathMatch): string[] {
  if (rewrite === "") return [];
  if (pathMatch !== "prefix") return ["A prefix rewrite can only be used with prefix matching."];
  const problems = commonProblems(rewrite, "rewrite");
  if (problems.length === 0 && rewrite !== "/" && rewrite.endsWith("/")) {
    problems.push("The rewrite must not end with “/” (except “/”, which strips the prefix).");
  }
  if (problems.length === 0 && !PREFIX_REWRITE_PATTERN.test(rewrite)) problems.push("The rewrite is not valid.");
  if (problems.length === 0 && rewrite === path) problems.push("The rewrite must differ from the path.");
  return problems;
}

export function isValidRoutePath(path: string, pathMatch: PathMatch): boolean {
  return routePathProblems(path, pathMatch).length === 0;
}

/** Full gateway URL a client calls, e.g. `http://dev.payments.acme.localhost:8080/api/users`. */
export function gatewayUrl(hostname: string, path: string): string {
  return `http://${hostname}:${GATEWAY_PORT}${path}`;
}

/**
 * Upstream path for an example request path under a prefix rewrite (GATEWAY_CONTRACT §5.2):
 * the matched prefix is replaced; a rewrite of "/" strips it.
 */
export function rewriteExample(path: string, rewrite: string, requestPath: string): string {
  if (!requestPath.startsWith(path)) return requestPath;
  const rest = requestPath.slice(path === "/" ? 1 : path.length);
  if (rewrite === "/") return rest.startsWith("/") ? rest : `/${rest}`;
  if (rest === "") return rewrite;
  return `${rewrite}${rest.startsWith("/") ? rest : `/${rest}`}`;
}
