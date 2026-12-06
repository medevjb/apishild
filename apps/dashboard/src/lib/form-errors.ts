import { ApiError, destinationDetails, isApiError } from "@/lib/api/errors";
import type { DestinationReason } from "@/lib/api/types";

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

/** Service form: top-level fields plus `targets.N.(host|port|weight)`; `targets.N` → host. */
export function resolveServiceField(path: string): string | null {
  if (SERVICE_FIELDS.has(path)) return path;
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

const LIMIT_TEXT: Record<string, string> = {
  services: "services per environment",
  targets: "targets per service",
  routes: "routes per environment",
  fragment_bytes: "bytes of rendered configuration",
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
