import type { AuditActor, QueryOf } from "@/lib/api/types";
import { isUuid } from "@/lib/request-log-filters";

/**
 * Audit page filters → `GET /organizations/{id}/audit-logs` (openapi 0.4.0) and the structured
 * before/after diff for the detail drawer. Malformed filter values are reported, never sent.
 */

export type AuditRange = "all" | "24h" | "7d" | "30d" | "90d" | "365d";

export const AUDIT_RANGES: readonly { id: AuditRange; label: string; ms: number | null }[] = [
  { id: "all", label: "All time", ms: null },
  { id: "24h", label: "Last 24 hours", ms: 24 * 3_600_000 },
  { id: "7d", label: "Last 7 days", ms: 7 * 86_400_000 },
  { id: "30d", label: "Last 30 days", ms: 30 * 86_400_000 },
  { id: "90d", label: "Last 90 days", ms: 90 * 86_400_000 },
  { id: "365d", label: "Last 365 days", ms: 365 * 86_400_000 },
];

/** Action and resource names documented in DOMAIN_MODEL §4.11, §5.11, §6.11, §7.7 (suggestions only). */
export const KNOWN_RESOURCE_TYPES = [
  "organization",
  "membership",
  "project",
  "environment",
  "service",
  "route",
  "configuration_version",
  "configuration_deployment",
  "consumer",
  "api_key",
  "policy",
  "jwt_issuer",
  "webhook_secret",
] as const;

export const KNOWN_ACTIONS = [
  "project.created",
  "environment.created",
  "membership.role_changed",
  "service.created",
  "service.updated",
  "service.deleted",
  "route.created",
  "route.updated",
  "route.deleted",
  "configuration.published",
  "configuration.rolled_back",
  "deployment.applied",
  "deployment.failed",
  "consumer.created",
  "api_key.created",
  "api_key.rotated",
  "api_key.revoked",
  "policy.created",
  "jwt_issuer.created",
  "jwt_issuer.keys_refreshed",
  "openapi_import.applied",
  "webhook_secret.created",
  "webhook_secret.revoked",
] as const;

export interface AuditFilters {
  range: AuditRange;
  /** "" (anyone), "system", or a user id. */
  actor: string;
  action: string;
  resourceType: string;
  resourceId: string;
  environmentId: string;
}

export const DEFAULT_AUDIT_FILTERS: AuditFilters = {
  range: "all",
  actor: "",
  action: "",
  resourceType: "",
  resourceId: "",
  environmentId: "",
};

export type AuditFilterErrors = Partial<Record<"action" | "resourceType" | "resourceId", string>>;

const ACTIONS = /^[a-z_]+\.[a-z_]+(,[a-z_]+\.[a-z_]+){0,9}$/;
const RESOURCE_TYPE = /^[a-z_]{1,60}$/;

export function normalizeActions(value: string): string {
  return value
    .split(",")
    .map((part) => part.trim())
    .filter(Boolean)
    .join(",");
}

export function validateAuditFilters(filters: AuditFilters): AuditFilterErrors {
  const errors: AuditFilterErrors = {};
  const action = normalizeActions(filters.action);
  if (action && !ACTIONS.test(action)) {
    errors.action = "Use exact action names like route.created, separated by commas (at most 10).";
  }
  const type = filters.resourceType.trim();
  if (type && !RESOURCE_TYPE.test(type)) errors.resourceType = "Use a resource type like route or api_key.";
  const id = filters.resourceId.trim();
  if (id && !isUuid(id)) errors.resourceId = "A resource ID is a UUID.";
  return errors;
}

export type AuditQuery = QueryOf<"listAuditLogs">;

export function buildAuditQuery(
  filters: AuditFilters,
  options: { limit: number; cursor?: string | null; now: number },
): AuditQuery {
  const errors = validateAuditFilters(filters);
  const query: AuditQuery = { limit: options.limit };
  if (options.cursor) query.cursor = options.cursor;
  const range = AUDIT_RANGES.find((r) => r.id === filters.range);
  if (range?.ms) {
    const to = Math.floor(options.now / 1000) * 1000;
    query.from = new Date(to - range.ms).toISOString();
    query.to = new Date(to).toISOString();
  }
  if (filters.actor === "system") query.actor_type = "system";
  else if (filters.actor && isUuid(filters.actor)) query.actor_user_id = filters.actor;
  const action = normalizeActions(filters.action);
  if (action && !errors.action) query.action = action;
  if (filters.resourceType.trim() && !errors.resourceType) query.resource_type = filters.resourceType.trim();
  if (filters.resourceId.trim() && !errors.resourceId) query.resource_id = filters.resourceId.trim().toLowerCase();
  if (filters.environmentId && isUuid(filters.environmentId)) query.environment_id = filters.environmentId;
  return query;
}

export function actorLabel(actor: AuditActor): string {
  if (actor.type === "system") return "System";
  return actor.user ? actor.user.name : "Unknown user";
}

// ---------------------------------------------------------------- structured diff

export type DiffKind = "added" | "removed" | "changed" | "unchanged";

export interface DiffEntry {
  path: string;
  kind: DiffKind;
  before: unknown;
  after: unknown;
}

const isPlainObject = (value: unknown): value is Record<string, unknown> =>
  typeof value === "object" && value !== null && !Array.isArray(value);

/**
 * Flattens nested objects into dot paths (`config.allow.0`). Arrays of scalars stay whole so a list
 * change reads as one row; arrays containing objects are expanded by index.
 */
export function flatten(value: unknown, prefix = "", out = new Map<string, unknown>()): Map<string, unknown> {
  if (isPlainObject(value)) {
    const keys = Object.keys(value);
    if (keys.length === 0 && prefix) out.set(prefix, value);
    for (const key of keys) flatten(value[key], prefix ? `${prefix}.${key}` : key, out);
    return out;
  }
  if (Array.isArray(value) && value.some((item) => isPlainObject(item) || Array.isArray(item))) {
    value.forEach((item, index) => flatten(item, prefix ? `${prefix}.${index}` : String(index), out));
    if (value.length === 0 && prefix) out.set(prefix, value);
    return out;
  }
  if (prefix) out.set(prefix, value);
  return out;
}

const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

/** Field-level diff of a redacted before/after pair, sorted by path. */
export function diffSnapshots(before: Record<string, unknown> | null, after: Record<string, unknown> | null): DiffEntry[] {
  const left = before ? flatten(before) : new Map<string, unknown>();
  const right = after ? flatten(after) : new Map<string, unknown>();
  const paths = [...new Set([...left.keys(), ...right.keys()])].sort();
  return paths.map((path) => {
    const inLeft = left.has(path);
    const inRight = right.has(path);
    const b = left.get(path);
    const a = right.get(path);
    const kind: DiffKind = !inLeft ? "added" : !inRight ? "removed" : same(b, a) ? "unchanged" : "changed";
    return { path, kind, before: b, after: a };
  });
}

/** A snapshot value as display text (strings verbatim; everything else as compact JSON). */
export function snapshotText(value: unknown): string {
  if (value === undefined) return "";
  if (typeof value === "string") return value;
  return JSON.stringify(value);
}
