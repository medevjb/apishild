import { readCookie } from "@/lib/cookies";
import { ApiError, apiErrorFromResponse, networkError } from "./errors";

/**
 * Same-origin client for the APIShield management API (ADR-0006).
 *
 * - Relative URLs only (`/sanctum/csrf-cookie`, `/api/v1/...`); Next.js rewrites them to Laravel,
 *   so the session cookie stays first-party and HttpOnly. Nothing is kept in localStorage.
 * - Mutations send `X-XSRF-TOKEN` with the decoded `XSRF-TOKEN` cookie.
 * - 419 refreshes the CSRF cookie and retries the request once.
 * - 401 notifies the registered handler (which clears client state and goes to /login).
 */

export const XSRF_COOKIE = "XSRF-TOKEN";
export const CSRF_COOKIE_PATH = "/sanctum/csrf-cookie";

export type HttpMethod = "GET" | "POST" | "PATCH" | "PUT" | "DELETE";

export type QueryValue = string | number | boolean | null | undefined;

export interface RequestOptions {
  method?: HttpMethod;
  query?: Record<string, QueryValue>;
  body?: unknown;
  signal?: AbortSignal;
  /**
   * Do not run the global 401 handler for this call (used by the session probe on /login).
   * The ApiError is still thrown.
   */
  skipUnauthorizedHandler?: boolean;
  /** Extra request headers (e.g. `Idempotency-Key`). Cannot override Accept/Content-Type/XSRF. */
  headers?: Record<string, string>;
}

/** A successful response with its status and headers (for 202 `Location` / `Retry-After`). */
export interface ApiResponse<T> {
  status: number;
  body: T;
  headers: Headers;
}

type UnauthorizedHandler = (error: ApiError) => void;

let unauthorizedHandler: UnauthorizedHandler | null = null;

/** Registers the app-wide reaction to a 401 (set once by the providers). Returns an unsubscribe. */
export function setUnauthorizedHandler(handler: UnauthorizedHandler | null): () => void {
  unauthorizedHandler = handler;
  return () => {
    if (unauthorizedHandler === handler) unauthorizedHandler = null;
  };
}

const MUTATING = new Set<HttpMethod>(["POST", "PATCH", "PUT", "DELETE"]);

export function buildUrl(path: string, query?: Record<string, QueryValue>): string {
  if (!path.startsWith("/") || path.startsWith("//")) {
    throw new Error(`API paths must be same-origin and absolute: ${path}`);
  }
  if (!query) return path;
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value === undefined || value === null || value === "") continue;
    params.set(key, String(value));
  }
  const qs = params.toString();
  return qs ? `${path}?${qs}` : path;
}

/** Fetches `/sanctum/csrf-cookie`, which sets `XSRF-TOKEN` (and the session cookie). */
export async function refreshCsrfCookie(signal?: AbortSignal): Promise<void> {
  let response: Response;
  try {
    response = await fetch(CSRF_COOKIE_PATH, {
      method: "GET",
      credentials: "same-origin",
      headers: { Accept: "application/json" },
      signal,
    });
  } catch (cause) {
    throw networkError(cause);
  }
  if (!response.ok) {
    throw apiErrorFromResponse(response.status, await readBody(response), response.headers);
  }
}

async function readBody(response: Response): Promise<unknown> {
  if (response.status === 204) return undefined;
  const text = await response.text();
  if (!text) return undefined;
  const type = response.headers.get("content-type") ?? "";
  if (!type.includes("json")) return text;
  try {
    return JSON.parse(text);
  } catch {
    return text;
  }
}

async function send(method: HttpMethod, url: string, options: RequestOptions): Promise<Response> {
  const headers: Record<string, string> = { ...options.headers, Accept: "application/json" };
  if (options.body !== undefined) headers["Content-Type"] = "application/json";
  if (MUTATING.has(method)) {
    const token = readCookie(XSRF_COOKIE);
    if (token) headers["X-XSRF-TOKEN"] = token;
  }
  try {
    return await fetch(url, {
      method,
      headers,
      credentials: "same-origin",
      body: options.body === undefined ? undefined : JSON.stringify(options.body),
      signal: options.signal,
      cache: "no-store",
    });
  } catch (cause) {
    if (cause instanceof DOMException && cause.name === "AbortError") throw cause;
    throw networkError(cause);
  }
}

/**
 * Performs one API call and returns the parsed JSON body (or `undefined` for 204).
 * Throws `ApiError` for every non-2xx response.
 */
export async function apiRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
  return (await apiRequestWithResponse<T>(path, options)).body;
}

/** Like `apiRequest`, but also returns the status and headers of the successful response. */
export async function apiRequestWithResponse<T>(path: string, options: RequestOptions = {}): Promise<ApiResponse<T>> {
  const method = options.method ?? "GET";
  const url = buildUrl(path, options.query);

  if (MUTATING.has(method) && !readCookie(XSRF_COOKIE)) {
    await refreshCsrfCookie(options.signal);
  }

  let response = await send(method, url, options);

  if (response.status === 419) {
    // CSRF token expired or rotated: refresh once and retry (docs/API.md §4).
    await refreshCsrfCookie(options.signal);
    response = await send(method, url, options);
  }

  const body = await readBody(response);

  if (!response.ok) {
    const error = apiErrorFromResponse(response.status, body, response.headers);
    if (error.status === 401 && !options.skipUnauthorizedHandler) {
      unauthorizedHandler?.(error);
    }
    throw error;
  }

  return { status: response.status, body: body as T, headers: response.headers };
}
