import type { LoggedMethod, QueryOf, StatusClass } from "@/lib/api/types";
import { STATUS_CLASSES, isRangePreset, type RangePreset } from "@/lib/telemetry";

/**
 * Request inspector filters → `GET /environments/{id}/request-logs` query (openapi 0.4.0). Values
 * the API would reject as malformed (422) are reported as field errors and never sent.
 */

export const LOGGED_METHODS: readonly LoggedMethod[] = [
  "GET",
  "HEAD",
  "POST",
  "PUT",
  "PATCH",
  "DELETE",
  "OPTIONS",
  "CONNECT",
  "TRACE",
  "OTHER",
] as const;

/** The request-log window may span at most 31 days, so the 30-day preset is the longest. */
export const REQUEST_LOG_RANGES: readonly RangePreset[] = ["15m", "1h", "6h", "24h", "7d", "30d"] as const;

export interface RequestLogFilters {
  range: RangePreset;
  routeId: string;
  consumerId: string;
  method: string;
  statusClass: string;
  status: string;
  requestId: string;
  minDurationMs: string;
}

export const DEFAULT_REQUEST_LOG_FILTERS: RequestLogFilters = {
  range: "24h",
  routeId: "",
  consumerId: "",
  method: "",
  statusClass: "",
  status: "",
  requestId: "",
  minDurationMs: "",
};

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function isUuid(value: string): boolean {
  return UUID.test(value);
}

export type RequestLogFilterErrors = Partial<Record<"status" | "requestId" | "minDurationMs", string>>;

export function validateRequestLogFilters(filters: RequestLogFilters): RequestLogFilterErrors {
  const errors: RequestLogFilterErrors = {};
  const status = filters.status.trim();
  if (status && (!/^\d{1,3}$/.test(status) || Number(status) > 599)) {
    errors.status = "Enter a status code from 0 to 599 (0 = no response).";
  }
  const requestId = filters.requestId.trim();
  if (requestId && !isUuid(requestId)) {
    errors.requestId = "A request ID is a UUID, as in the x-request-id response header.";
  }
  const min = filters.minDurationMs.trim();
  if (min && (!/^\d{1,6}$/.test(min) || Number(min) > 300_000)) {
    errors.minDurationMs = "Enter whole milliseconds from 0 to 300000.";
  }
  return errors;
}

export function activeFilterCount(filters: RequestLogFilters): number {
  return [filters.routeId, filters.consumerId, filters.method, filters.statusClass, filters.status, filters.requestId, filters.minDurationMs].filter(
    (value) => value.trim() !== "",
  ).length;
}

export type RequestLogQuery = QueryOf<"listRequestLogs">;

/** Builds the API query; invalid fields (see `validateRequestLogFilters`) are left out. */
export function buildRequestLogQuery(
  filters: RequestLogFilters,
  window: { from: string; to: string },
  options: { limit: number; cursor?: string | null },
): RequestLogQuery {
  const errors = validateRequestLogFilters(filters);
  const query: RequestLogQuery = { limit: options.limit, from: window.from, to: window.to };
  if (options.cursor) query.cursor = options.cursor;
  if (filters.routeId) query.route_id = filters.routeId;
  if (filters.consumerId) query.consumer_id = filters.consumerId;
  if (filters.method && (LOGGED_METHODS as readonly string[]).includes(filters.method)) {
    query.method = filters.method as LoggedMethod;
  }
  if (filters.statusClass && (STATUS_CLASSES as readonly string[]).includes(filters.statusClass)) {
    query.status_class = filters.statusClass as StatusClass;
  }
  if (filters.status.trim() && !errors.status) query.status = Number(filters.status.trim());
  if (filters.requestId.trim() && !errors.requestId) query.request_id = filters.requestId.trim().toLowerCase();
  if (filters.minDurationMs.trim() && !errors.minDurationMs) query.min_duration_ms = Number(filters.minDurationMs.trim());
  return query;
}

/** Initial filters from the page URL (links from Analytics and Overview). Unknown values are dropped. */
export function filtersFromSearchParams(params: { get(name: string): string | null }): RequestLogFilters {
  const pick = (name: string, ok: (value: string) => boolean) => {
    const value = params.get(name);
    return value && ok(value) ? value : "";
  };
  const range = params.get("range");
  return {
    ...DEFAULT_REQUEST_LOG_FILTERS,
    range: isRangePreset(range) ? range : DEFAULT_REQUEST_LOG_FILTERS.range,
    routeId: pick("route_id", isUuid),
    consumerId: pick("consumer_id", isUuid),
    requestId: pick("request_id", isUuid),
    statusClass: pick("status_class", (v) => (STATUS_CLASSES as readonly string[]).includes(v)),
    method: pick("method", (v) => (LOGGED_METHODS as readonly string[]).includes(v)),
  };
}
