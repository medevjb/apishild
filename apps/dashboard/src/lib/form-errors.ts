import { ApiError, cidrEntries, destinationDetails, isApiError } from "@/lib/api/errors";
import type { DestinationReason, PolicyType } from "@/lib/api/types";

/**
 * Maps API 422 field errors (dot paths such as `targets.0.host`, docs/API.md §5) onto form
 * fields, and turns Phase 2 error details into plain language.
 */

export const DESTINATION_REASON_TEXT: Record<DestinationReason, string> = {
  port_denied: "This port is reserved and cannot be used as an upstream port.",
  internal_name: "Internal host names (for example the gateway, database or API containers) are not allowed.",
  not_on_allowlist: "This host is not on the upstream allowlist.",
  ip_denied_range: "This IP address is in a denied range (private, loopback, link-local or metadata).",
  resolves_to_denied_range: "This host resolves to a denied address range.",
  unresolvable: "This host name could not be resolved.",
};

export function destinationReasonText(reason: string): string {
  return DESTINATION_REASON_TEXT[reason as DestinationReason] ?? "This destination is not allowed.";
}

export interface MappedFieldError {
  field: string;
  message: string;
}

export interface FieldErrorMapping {
  mapped: MappedFieldError[];
  /** Messages for paths the form does not have (shown in the form-level alert). */
  unmapped: string[];
}

/**
 * Resolves each API field path to a form field via `resolve` (return null for unknown paths).
 * For `destination_not_allowed`, the per-target reason is appended to the host/port message.
 */
export function mapFieldErrors(error: ApiError, resolve: (path: string) => string | null): FieldErrorMapping {
  const mapped: MappedFieldError[] = [];
  const unmapped: string[] = [];
  const seen = new Set<string>();
  const reasons = new Map(destinationDetails(error).map((d) => [d.index, d.reason]));

  for (const [path, messages] of Object.entries(error.fields)) {
    const message = messages[0];
    if (!message) continue;
    const field = resolve(path);
    if (field === null) {
      unmapped.push(message);
      continue;
    }
    if (seen.has(field)) continue;
    seen.add(field);
    let text = message;
    const targetIndex = /^targets\.(\d+)\./.exec(path);
    if (error.code === "destination_not_allowed" && targetIndex) {
      const reason = reasons.get(Number(targetIndex[1]));
      if (reason) {
        const explanation = destinationReasonText(reason);
        if (!text.includes(explanation)) text = `${text} ${explanation}`;
      }
    }
    mapped.push({ field, message: text });
  }

  // destination_not_allowed with details but no matching field entries: map by index.
  if (error.code === "destination_not_allowed") {
    for (const [index, reason] of reasons) {
      const host = resolve(`targets.${index}.host`);
      if (host !== null && !seen.has(host)) {
        seen.add(host);
        mapped.push({ field: host, message: destinationReasonText(reason) });
      }
    }
  }
  return { mapped, unmapped };
}

const SERVICE_FIELDS = new Set(["name", "description", "connect_timeout_ms", "request_timeout_ms", "targets"]);
const TARGET_FIELDS = new Set(["host", "port", "weight"]);
const HEALTH_CHECK_FIELDS = new Set(["path", "interval_seconds", "timeout_ms", "healthy_threshold", "unhealthy_threshold"]);

/**
 * Service form: top-level fields, `targets.N.(host|port|weight)` (`targets.N` → host) and
 * `health_check.(path|interval_seconds|…)` (`health_check` → path).
 */
export function resolveServiceField(path: string): string | null {
  if (SERVICE_FIELDS.has(path)) return path;
  if (path === "health_check") return "health_check.path";
  const hc = /^health_check\.(\w+)$/.exec(path);
  if (hc) return HEALTH_CHECK_FIELDS.has(hc[1]) ? `health_check.${hc[1]}` : "health_check.path";
  const match = /^targets\.(\d+)(?:\.(\w+))?$/.exec(path);
  if (match) {
    const sub = match[2] && TARGET_FIELDS.has(match[2]) ? match[2] : "host";
    return `targets.${match[1]}.${sub}`;
  }
  return null;
}

const ROUTE_FIELDS = new Set([
  "name",
  "description",
  "service_id",
  "methods",
  "path_match",
  "path",
  "priority",
  "prefix_rewrite",
]);

/** Route form: top-level fields; `methods.N` → methods. */
export function resolveRouteField(path: string): string | null {
  if (ROUTE_FIELDS.has(path)) return path;
  if (/^methods\.\d+$/.test(path)) return "methods";
  return null;
}

/**
 * Route form with Phase 3 fields. `policy_ids` errors go to the select of the policy type the
 * error code names (`rate_limit_requires_auth` → rate limit, `cors_requires_options` → CORS,
 * `policy_type_conflict` → `details.type`, `webhook_signature` → `policy_webhook`), otherwise to the policies group (`root.policies`).
 * `retries` (e.g. `retries_require_safe_methods`) goes to the retries switch.
 */
export function routeFieldResolver(error: ApiError): (path: string) => string | null {
  return (path) => {
    const base = resolveRouteField(path);
    if (base) return base;
    if (path === "auth") return "auth";
    if (path === "jwt_issuer_id") return "jwt_issuer_id";
    if (path === "retries") return "retries_enabled";
    if (path === "retries.num_retries") return "num_retries";
    if (path === "retries.per_try_timeout_ms") return "per_try_timeout_ms";
    if (path.startsWith("retries.")) return "retries_enabled";
    if (path === "policy_ids" || /^policy_ids\.\d+$/.test(path)) {
      if (error.code === "rate_limit_requires_auth") return "policy_rate_limit";
      if (error.code === "cors_requires_options") return "policy_cors";
      if (error.code === "policy_type_conflict") {
        const type = error.details.type;
        if (type === "rate_limit" || type === "ip" || type === "cors") return `policy_${type}`;
        if (type === "webhook_signature") return "policy_webhook";
      }
      return "root.policies";
    }
    return null;
  };
}

/** Consumer and key forms: the named top-level fields. */
export function resolveFields(...fields: string[]): (path: string) => string | null {
  const set = new Set(fields);
  return (path) => (set.has(path) ? path : null);
}

const POLICY_CONFIG_FIELDS: Record<string, readonly string[]> = {
  rate_limit: ["requests", "window_seconds", "key_by"],
  ip: ["allow", "deny"],
  cors: ["allow_origins", "allow_methods", "allow_headers", "expose_headers", "max_age_seconds", "allow_credentials"],
  webhook_signature: ["provider", "tolerance_seconds", "max_body_bytes"],
};

/** Policy form of `type`: `name`, `description`, `config.X` and `config.X.N` → `X`; `config` → first field. */
export function policyFieldResolver(type: PolicyType): (path: string) => string | null {
  const fields = POLICY_CONFIG_FIELDS[type];
  return (path) => {
    if (path === "name" || path === "description") return path;
    if (path === "config") return fields[0];
    const match = /^config\.(\w+)(?:\.\d+)?$/.exec(path);
    if (match && fields.includes(match[1])) return match[1];
    return null;
  };
}

const ISSUER_FIELDS = new Set(["name", "description", "issuer", "clock_skew_seconds", "jwks_source", "jwks_url"]);

/** JWT issuer form: top-level fields; `audiences.N` → audiences, `algorithms.N` → algorithms, `jwks.*` → jwks. */
export function resolveIssuerField(path: string): string | null {
  if (ISSUER_FIELDS.has(path)) return path;
  const match = /^(audiences|algorithms|jwks)(?:\..*)?$/.exec(path);
  return match ? match[1] : null;
}

const LIMIT_TEXT: Record<string, string> = {
  services: "services per environment",
  targets: "targets per service",
  routes: "routes per environment",
  fragment_bytes: "bytes of rendered configuration",
  consumers: "consumers per environment",
  active_keys_per_consumer: "active keys per consumer",
  jwt_issuers: "JWT issuers per environment",
  policies: "policies per environment",
  cidrs: "CIDR entries",
  cors_origins: "CORS origins",
  jwks_keys: "keys in a JWKS",
  webhook_secrets: "active signing secrets per policy",
};

/** Plain-language form-level message for a failed gateway-resource mutation. */
export function describeGatewayError(error: unknown): string {
  if (!isApiError(error)) return error instanceof Error ? error.message : "Something went wrong.";
  if (error.code === "limit_exceeded") {
    const limit = typeof error.details.limit === "string" ? error.details.limit : null;
    const max = typeof error.details.max === "number" ? error.details.max : null;
    if (limit && max !== null) return `Limit reached: at most ${max} ${LIMIT_TEXT[limit] ?? limit}.`;
  }
  return error.message;
}

/**
 * Per-list messages for a 422 `cidr_not_canonical`: one line per rejected entry with its canonical
 * form from `details.entries` (the server's message is used when no details are present).
 */
export function cidrListMessages(error: ApiError): { allow: string[]; deny: string[] } {
  const result = { allow: [] as string[], deny: [] as string[] };
  const entries = cidrEntries(error);
  for (const entry of entries) {
    const match = /^config\.(allow|deny)\.(\d+)$/.exec(entry.field);
    if (!match) continue;
    const list = match[1] as "allow" | "deny";
    const line = Number(match[2]) + 1;
    result[list].push(
      entry.canonical
        ? `Line ${line}: ${entry.value} is not in canonical form. Use ${entry.canonical}.`
        : `Line ${line}: ${entry.value} is not a valid CIDR and has no canonical form.`,
    );
  }
  if (entries.length === 0) {
    for (const [path, messages] of Object.entries(error.fields)) {
      const match = /^config\.(allow|deny)(?:\.(\d+))?$/.exec(path);
      if (match && messages[0]) {
        result[match[1] as "allow" | "deny"].push(match[2] ? `Line ${Number(match[2]) + 1}: ${messages[0]}` : messages[0]);
      }
    }
  }
  return result;
}
