import type { components } from "./schema";

export type ApiErrorBody = components["schemas"]["Error"];

/** Error codes from docs/API.md §5 plus two client-side codes for transport failures. */
export type KnownErrorCode =
  | "unauthenticated"
  | "forbidden"
  | "not_found"
  | "csrf_token_mismatch"
  | "validation_failed"
  | "invalid_credentials"
  | "stale_version"
  | "last_owner"
  | "resource_not_empty"
  | "conflict"
  | "rate_limited"
  | "server_error"
  | "idempotency_key_required"
  | "idempotency_key_in_flight"
  | "idempotency_key_reused"
  // Phase 2 (docs/API.md §13)
  | "route_conflict"
  | "destination_not_allowed"
  | "no_changes"
  | "configuration_invalid"
  | "limit_exceeded"
  | "resource_in_use"
  | "environment_published"
  // Phase 3 (docs/API.md §14)
  | "key_not_active"
  | "key_already_rotated"
  | "retries_require_safe_methods"
  | "rate_limit_requires_auth"
  | "cors_requires_options"
  | "policy_type_conflict"
  | "cidr_not_canonical"
  | "cors_credentials_wildcard"
  | "jwks_fetch_failed"
  | "jwks_invalid"
  | "jwks_source_inline"
  // Phase 4 (docs/API.md §15)
  | "invalid_time_range"
  | "too_many_points"
  | "document_too_large"
  | "payload_too_large"
  | "yaml_alias_not_allowed"
  | "yaml_tag_not_allowed"
  | "document_too_deep"
  | "too_many_operations"
  | "external_ref_not_allowed"
  | "invalid_openapi"
  | "document_digest_mismatch"
  | "network_error"
  | "invalid_response";

/** A failed API call, parsed from the error envelope (docs/API.md §5). */
export class ApiError extends Error {
  readonly status: number;
  readonly code: KnownErrorCode | (string & {});
  readonly requestId: string | null;
  readonly fields: Record<string, string[]>;
  readonly details: Record<string, unknown>;
  /** Seconds from `Retry-After` (429 only). */
  readonly retryAfter: number | null;

  constructor(init: {
    status: number;
    code: string;
    message: string;
    requestId?: string | null;
    fields?: Record<string, string[]>;
    details?: Record<string, unknown>;
    retryAfter?: number | null;
  }) {
    super(init.message);
    this.name = "ApiError";
    this.status = init.status;
    this.code = init.code;
    this.requestId = init.requestId ?? null;
    this.fields = init.fields ?? {};
    this.details = init.details ?? {};
    this.retryAfter = init.retryAfter ?? null;
  }

  /** `details.current_version` of a 409 `stale_version`, if present. */
  get currentVersion(): number | null {
    const value = this.details.current_version;
    return typeof value === "number" ? value : null;
  }
}

export function isApiError(value: unknown): value is ApiError {
  return value instanceof ApiError;
}

/** One entry of `details.conflicts` on a 409 `route_conflict` (docs/API.md §13). */
export interface RouteConflictDetail {
  route_id: string;
  name: string;
  priority: number;
  path_match: string;
  path: string;
  overlapping_methods: string[];
}

/** One entry of `details.targets` on a 422 `destination_not_allowed`. */
export interface DestinationDetail {
  index: number;
  reason: string;
}

export function routeConflicts(error: ApiError): RouteConflictDetail[] {
  const list = error.details.conflicts;
  if (!Array.isArray(list)) return [];
  return list.filter(
    (item): item is RouteConflictDetail =>
      isRecord(item) && typeof item.route_id === "string" && typeof item.path === "string",
  );
}

export function destinationDetails(error: ApiError): DestinationDetail[] {
  const list = error.details.targets;
  if (!Array.isArray(list)) return [];
  return list.filter(
    (item): item is DestinationDetail =>
      isRecord(item) && typeof item.index === "number" && typeof item.reason === "string",
  );
}

/** `details.route_ids` of a 409 `resource_in_use`. */
export function inUseRouteIds(error: ApiError): string[] {
  const list = error.details.route_ids;
  return Array.isArray(list) ? list.filter((id): id is string => typeof id === "string") : [];
}

/** One entry of `details.entries` on a 422 `cidr_not_canonical` (docs/API.md §14). */
export interface CidrEntryDetail {
  /** Field path, e.g. `config.allow.0`. */
  field: string;
  value: string;
  /** The canonical form, or null when none exists. */
  canonical: string | null;
}

export function cidrEntries(error: ApiError): CidrEntryDetail[] {
  const list = error.details.entries;
  if (!Array.isArray(list)) return [];
  return list
    .filter((item): item is Record<string, unknown> => isRecord(item) && typeof item.field === "string")
    .map((item) => ({
      field: item.field as string,
      value: typeof item.value === "string" ? item.value : "",
      canonical: typeof item.canonical === "string" ? item.canonical : null,
    }));
}

/** `details.reason` (string) of Phase 3 errors such as `jwks_fetch_failed` and `jwks_invalid`. */
export function detailReason(error: ApiError): string | null {
  return typeof error.details.reason === "string" ? error.details.reason : null;
}

const FALLBACK_CODE_BY_STATUS: Record<number, string> = {
  401: "unauthenticated",
  403: "forbidden",
  404: "not_found",
  409: "conflict",
  419: "csrf_token_mismatch",
  422: "validation_failed",
  429: "rate_limited",
};

const FALLBACK_MESSAGE_BY_CODE: Record<string, string> = {
  unauthenticated: "Your session has ended. Sign in again.",
  forbidden: "You don't have permission to do this.",
  not_found: "This resource was not found.",
  conflict: "This request conflicts with the current state. Reload and try again.",
  csrf_token_mismatch: "Your security token expired. Try again.",
  validation_failed: "Some fields are invalid.",
  rate_limited: "Too many requests. Wait a moment and try again.",
  server_error: "The server could not complete the request.",
};

export function parseRetryAfter(header: string | null): number | null {
  if (!header) return null;
  const seconds = Number.parseInt(header, 10);
  if (Number.isFinite(seconds) && seconds >= 0) return seconds;
  const date = Date.parse(header);
  if (Number.isNaN(date)) return null;
  return Math.max(0, Math.ceil((date - Date.now()) / 1000));
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function parseFields(value: unknown): Record<string, string[]> {
  if (!isRecord(value)) return {};
  const fields: Record<string, string[]> = {};
  for (const [key, messages] of Object.entries(value)) {
    if (Array.isArray(messages)) {
      fields[key] = messages.filter((m): m is string => typeof m === "string");
    } else if (typeof messages === "string") {
      fields[key] = [messages];
    }
  }
  return fields;
}

/**
 * Builds an ApiError from a non-2xx response. Accepts the documented envelope and degrades
 * gracefully for anything else (an HTML 502 from a proxy, an empty body), so callers can always
 * branch on `status` and `code`.
 */
export function apiErrorFromResponse(
  status: number,
  body: unknown,
  headers: { get(name: string): string | null },
): ApiError {
  const requestIdHeader = headers.get("x-request-id");
  const retryAfter = parseRetryAfter(headers.get("retry-after"));
  const envelope = isRecord(body) && isRecord(body.error) ? body.error : null;

  const fallbackCode = FALLBACK_CODE_BY_STATUS[status] ?? (status >= 500 ? "server_error" : "invalid_response");
  const code = envelope && typeof envelope.code === "string" && envelope.code ? envelope.code : fallbackCode;
  const message =
    envelope && typeof envelope.message === "string" && envelope.message
      ? envelope.message
      : (FALLBACK_MESSAGE_BY_CODE[code] ?? `Request failed with status ${status}.`);

  return new ApiError({
    status,
    code,
    message,
    requestId:
      envelope && typeof envelope.request_id === "string" ? envelope.request_id : requestIdHeader,
    fields: envelope ? parseFields(envelope.fields) : {},
    details: envelope && isRecord(envelope.details) ? envelope.details : {},
    retryAfter,
  });
}

export function networkError(cause: unknown): ApiError {
  const error = new ApiError({
    status: 0,
    code: "network_error",
    message: "Could not reach the APIShield API. Check that the backend is running and try again.",
  });
  (error as { cause?: unknown }).cause = cause;
  return error;
}
