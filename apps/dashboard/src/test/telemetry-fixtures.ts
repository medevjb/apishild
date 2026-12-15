import type {
  AuditLog,
  AuditLogSummary,
  EnvironmentMetrics,
  MetricPoint,
  MetricTotals,
  OpenApiImportPreview,
  Percentile,
  ProposedRoute,
  RequestLog,
  TelemetryStatus,
} from "@/lib/api/types";

import { ENV_ID, ORG_ID } from "./harness";

/** Typed Phase 4 fixtures matching openapi 0.4.0 (RequestLog, EnvironmentMetrics, AuditLog, import preview). */

export const ROUTE_ID = "0193a6b2-0000-7000-8000-0000000r0001";
export const CONSUMER_ID = "0193a6b2-0000-7000-8000-0000000c0001";
export const REQUEST_ID = "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11";

export const telemetryOk: TelemetryStatus = { status: "ok", last_write_at: "2026-12-06T10:00:00Z", loss_detected: false };

export function requestLog(overrides: Partial<RequestLog> = {}): RequestLog {
  return {
    id: "0193a6b2-0000-7000-8000-0000000l0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    route: { id: ROUTE_ID, name: "orders", path_match: "prefix", path: "/v1", deleted: false },
    service: { id: "0193a6b2-0000-7000-8000-0000000s0001", name: "orders", deleted: false },
    consumer_id: null,
    jwt_sub: null,
    occurred_at: "2026-12-06T09:59:30Z",
    request_id: REQUEST_ID,
    method: "GET",
    path: "/v1/items",
    path_truncated: false,
    has_query: false,
    status: 200,
    status_class: "2xx",
    duration_ms: 3.25,
    request_bytes: 0,
    response_bytes: 1536,
    upstream_attempts: 1,
    response_flags: [],
    response_code_details: "via_upstream",
    user_agent: "curl/8.7.1",
    request_content_type: null,
    response_content_type: "application/json",
    ...overrides,
  };
}

export function logPage(data: RequestLog[], meta: Partial<{ next_cursor: string | null; prev_cursor: string | null; telemetry: TelemetryStatus }> = {}) {
  return {
    data,
    meta: {
      limit: 50,
      next_cursor: meta.next_cursor ?? null,
      prev_cursor: meta.prev_cursor ?? null,
      from: "2026-12-05T10:00:00Z",
      to: "2026-12-06T10:00:00Z",
      telemetry: meta.telemetry ?? telemetryOk,
    },
  };
}

export const NO_DATA: Percentile = { value_ms: null, lower_ms: null, upper_ms: null, reason: "insufficient_samples" };

export function percentile(value: number, lower: number, upper: number | null): Percentile {
  return { value_ms: value, lower_ms: lower, upper_ms: upper, reason: null };
}

export function totals(overrides: Partial<MetricTotals> = {}): MetricTotals {
  return {
    requests: 240,
    by_status_class: { "1xx": 0, "2xx": 200, "3xx": 0, "4xx": 30, "5xx": 8, none: 2 },
    errors: 10,
    client_errors: 30,
    error_rate: 10 / 240,
    client_error_rate: 30 / 240,
    mean_ms: 4.5,
    latency: { p50: percentile(2.6, 2, 3), p95: percentile(6.1, 5, 7.5), p99: percentile(12.4, 10, 15) },
    ...overrides,
  };
}

export const emptyTotals: MetricTotals = {
  requests: 0,
  by_status_class: { "1xx": 0, "2xx": 0, "3xx": 0, "4xx": 0, "5xx": 0, none: 0 },
  errors: 0,
  client_errors: 0,
  error_rate: null,
  client_error_rate: null,
  mean_ms: null,
  latency: { p50: NO_DATA, p95: NO_DATA, p99: NO_DATA },
};

export function point(t: string, requests: number, overrides: Partial<MetricPoint> = {}): MetricPoint {
  return {
    t,
    requests,
    errors: 0,
    client_errors: 0,
    error_rate: requests ? 0 : null,
    latency: { p50: NO_DATA, p95: NO_DATA, p99: NO_DATA },
    ...overrides,
  };
}

export function metrics(overrides: Partial<EnvironmentMetrics> = {}): EnvironmentMetrics {
  return {
    from: "2026-12-06T09:00:00Z",
    to: "2026-12-06T10:00:00Z",
    granularity: "1m",
    granularity_seconds: 60,
    group_by: "none",
    route_id: null,
    min_samples: 100,
    boundary_set: {
      version: 1,
      upper_bounds_ms: [0.25, 0.5, 1, 2, 3, 5, 7.5, 10, 15, 20, 30, 50, 75, 100, 150, 200, 300, 500, 750, 1000, 2000, 5000, 10000, 30000],
    },
    totals: totals(),
    series: [
      {
        status_class: null,
        points: [
          point("2026-12-06T09:58:00Z", 140, {
            errors: 4,
            client_errors: 20,
            latency: { p50: percentile(2.5, 2, 3), p95: percentile(6, 5, 7.5), p99: percentile(11, 10, 15) },
          }),
          point("2026-12-06T09:59:00Z", 100, { errors: 6, client_errors: 10 }),
        ],
      },
    ],
    groups: [],
    ...overrides,
  };
}

export function metricsResponse(data: EnvironmentMetrics, telemetry: TelemetryStatus = telemetryOk) {
  return { data, meta: { telemetry } };
}

export function auditSummary(overrides: Partial<AuditLogSummary> = {}): AuditLogSummary {
  return {
    id: "0193a6b2-0000-7000-8000-0000000a0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    actor: { type: "user", user: { id: "u1", name: "Ada", email: "ada@example.com" } },
    action: "route.updated",
    resource_type: "route",
    resource_id: ROUTE_ID,
    request_id: REQUEST_ID,
    ip_address: "192.0.2.10",
    user_agent: "Mozilla/5.0",
    occurred_at: "2026-12-06T09:30:00Z",
    ...overrides,
  };
}

export function auditLog(overrides: Partial<AuditLog> = {}): AuditLog {
  return {
    ...auditSummary(),
    before: { name: "orders", methods: ["GET"], priority: 0, retries: null },
    after: { name: "orders-v2", methods: ["GET", "HEAD"], priority: 0, auth: "none" },
    ...overrides,
  };
}

export function proposal(overrides: Partial<ProposedRoute> = {}): ProposedRoute {
  return {
    key: "prefix:/v1/items",
    name: "listItems",
    methods: ["GET", "POST"],
    path_match: "prefix",
    path: "/v1/items",
    status: "ready",
    problems: [],
    conflicts: [],
    operations: [{ method: "GET", path: "/v1/items/{id}", operation_id: "listItems", summary: "List items" }],
    ...overrides,
  };
}

export function importPreview(overrides: Partial<OpenApiImportPreview> = {}): OpenApiImportPreview {
  return {
    document_sha256: "b".repeat(64),
    format: "yaml",
    openapi_version: "3.1.0",
    title: "Shop API",
    api_version: "1.0.0",
    path_prefix: null,
    counts: { paths: 3, operations: 4, proposed_routes: 3, ready: 1, conflict: 1, invalid: 0, unsupported: 1 },
    routes: [
      proposal(),
      proposal({
        key: "exact:/v1/orders",
        name: "createOrder",
        methods: ["POST"],
        path_match: "exact",
        path: "/v1/orders",
        status: "conflict",
        conflicts: [
          {
            route_id: "0193a6b2-0000-7000-8000-0000000r0009",
            name: "orders",
            priority: 0,
            path_match: "prefix",
            path: "/v1",
            overlapping_methods: ["POST"],
          },
        ],
        operations: [{ method: "POST", path: "/v1/orders", operation_id: "createOrder", summary: null }],
      }),
      proposal({
        key: "prefix:{tenant}",
        name: "GET /{tenant}/x",
        methods: ["GET"],
        path: "/{tenant}/x",
        status: "unsupported",
        problems: [{ code: "template_in_first_segment", message: "The first segment is a template." }],
        operations: [{ method: "GET", path: "/{tenant}/x", operation_id: null, summary: null }],
      }),
    ],
    ...overrides,
  };
}
