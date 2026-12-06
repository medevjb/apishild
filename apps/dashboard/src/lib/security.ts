import type {
  ApiKey,
  JwksFetchReason,
  JwtAlgorithm,
  Policy,
  PolicyType,
  Propagation,
  RouteAuth,
} from "@/lib/api/types";
import type { StatusPresentation } from "@/lib/gateway-status";

/**
 * Presentation rules for Phase 3 resources (DESIGN_SYSTEM §7): every status is icon + text +
 * tone, and the text alone carries the meaning.
 */

/** "Expires soon" threshold for active keys (DESIGN_SYSTEM §7: ≤ 7 days). */
export const KEY_EXPIRY_WARNING_MS = 7 * 24 * 60 * 60 * 1000;

export function keyStatusPresentation(key: Pick<ApiKey, "status" | "expires_at" | "revoked_reason">, now = Date.now()): StatusPresentation {
  if (key.status === "revoked") {
    return {
      label: "Revoked",
      tone: "danger",
      icon: "x",
      description:
        key.revoked_reason === "rotated"
          ? "Revoked by rotation. The gateway rejects it."
          : key.revoked_reason === "consumer_deleted"
            ? "Revoked because its consumer was deleted."
            : "Revoked. The gateway rejects it.",
    };
  }
  if (key.status === "expired") {
    return { label: "Expired", tone: "neutral", icon: "minus", description: "Past its expiry. The gateway rejects it." };
  }
  if (key.expires_at && new Date(key.expires_at).getTime() - now <= KEY_EXPIRY_WARNING_MS) {
    return { label: "Active, expires soon", tone: "warning", icon: "clock", description: "Expires within 7 days." };
  }
  return { label: "Active", tone: "success", icon: "check", description: "Accepted by the gateway." };
}

/** Plain-language runtime propagation state of a key mutation (docs/API.md §14). */
export function propagationText(propagation: Propagation, action: "create" | "rotate" | "revoke"): string {
  if (propagation === "synced") {
    return action === "revoke"
      ? "Propagated: the gateway rejects this key within about 5 seconds."
      : "Propagated: the gateway accepts the new key now.";
  }
  return action === "revoke"
    ? "Propagation pending: the gateway's key store was not updated yet. A retrying job will apply the revoke; until then the gateway may still accept this key."
    : "Propagation pending: the gateway's key store was not updated yet. A retrying job will apply it; until then the gateway may reject the new key.";
}

export const POLICY_TYPE_LABELS: Record<PolicyType, string> = {
  rate_limit: "Rate limit",
  ip: "IP allow/deny",
  cors: "CORS",
};

export const POLICY_TYPES: readonly PolicyType[] = ["rate_limit", "ip", "cors"] as const;

export function isPolicyType(value: unknown): value is PolicyType {
  return typeof value === "string" && (POLICY_TYPES as readonly string[]).includes(value);
}

/** One-line summary of a policy's config for tables and badges. */
export function policySummary(policy: Policy): string {
  switch (policy.type) {
    case "rate_limit": {
      const c = policy.config;
      return `${c.requests.toLocaleString("en")} requests / ${formatWindow(c.window_seconds)} per ${c.key_by === "ip" ? "client IP" : "consumer"}`;
    }
    case "ip": {
      const c = policy.config;
      const parts: string[] = [];
      if (c.allow.length > 0) parts.push(`allow ${c.allow.length}`);
      if (c.deny.length > 0) parts.push(`deny ${c.deny.length}`);
      return `${parts.join(", ")} CIDR${c.allow.length + c.deny.length === 1 ? "" : "s"}`;
    }
    case "cors": {
      const c = policy.config;
      const origins = c.allow_origins.includes("*") ? "any origin" : `${c.allow_origins.length} origin${c.allow_origins.length === 1 ? "" : "s"}`;
      return `${origins}, ${c.allow_methods.join(" ")}${c.allow_credentials ? ", credentials" : ""}`;
    }
  }
}

export function formatWindow(seconds: number): string {
  if (seconds % 86_400 === 0) return seconds === 86_400 ? "day" : `${seconds / 86_400} days`;
  if (seconds % 3_600 === 0) return seconds === 3_600 ? "hour" : `${seconds / 3_600} h`;
  if (seconds % 60 === 0) return seconds === 60 ? "minute" : `${seconds / 60} min`;
  return seconds === 1 ? "second" : `${seconds} s`;
}

export const ROUTE_AUTH_LABELS: Record<RouteAuth, string> = {
  none: "No auth",
  api_key: "API key",
  jwt: "JWT",
};

export const JWT_ALGORITHMS: readonly JwtAlgorithm[] = ["RS256", "RS384", "RS512", "ES256", "ES384", "PS256"] as const;

export const JWKS_REASON_TEXT: Record<JwksFetchReason, string> = {
  not_https: "The JWKS URL must use https.",
  port_not_allowed: "Only port 443 is allowed for JWKS URLs.",
  internal_name: "Internal host names are not allowed.",
  ip_denied_range: "This address is in a denied range (private, loopback, link-local or metadata).",
  resolves_to_denied_range: "This host resolves to a denied address range.",
  unresolvable: "The host name could not be resolved.",
  connect_failed: "Could not connect to the JWKS host.",
  tls_failed: "The TLS handshake failed (certificate not trusted or invalid).",
  timeout: "The JWKS host did not answer within 5 seconds.",
  redirect_not_allowed: "The JWKS URL redirected; redirects are not followed. Use the final URL.",
  http_status: "The JWKS URL did not answer with HTTP 200.",
  too_large: "The JWKS document is too large.",
  invalid_json: "The response is not valid JSON.",
  invalid_jwks: "The document is not a JWKS (an object with a \"keys\" array).",
  no_usable_keys: "The JWKS has no usable public signing key for the selected algorithms.",
  too_many_keys: "The JWKS has more keys than allowed.",
};

export function jwksReasonText(reason: string | null | undefined): string | null {
  if (!reason) return null;
  return JWKS_REASON_TEXT[reason as JwksFetchReason] ?? null;
}

/** Converts an `<input type="datetime-local">` value (local time) to RFC 3339 UTC, or null. */
export function localInputToIso(value: string): string | null {
  if (!value) return null;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

/** RFC 3339 → `datetime-local` value in local time (minutes precision). */
export function isoToLocalInput(iso: string): string {
  const date = new Date(iso);
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** Minimum lead time for key expiries (docs/openapi.yaml `ApiKeyExpiry`, `RotateApiKeyRequest`). */
export const KEY_EXPIRY_MIN_LEAD_MS = 60_000;
/** Maximum rotation grace period for the old key: 7 days. */
export const ROTATION_GRACE_MAX_MS = 7 * 24 * 60 * 60 * 1000;

/** Problem with an optional key expiry (`expires_at`), or null. */
export function keyExpiryProblem(iso: string | null, now = Date.now()): string | null {
  if (iso === null) return null;
  if (new Date(iso).getTime() <= now + KEY_EXPIRY_MIN_LEAD_MS) return "The expiry must be more than 1 minute in the future.";
  return null;
}

/** Problem with a rotation grace end (`old_key_expires_at`), or null. */
export function rotationGraceProblem(iso: string | null, currentExpiry: string | null, now = Date.now()): string | null {
  if (iso === null) return "Choose when the old key stops working.";
  const at = new Date(iso).getTime();
  if (at <= now + KEY_EXPIRY_MIN_LEAD_MS) return "The grace period must end more than 1 minute from now.";
  if (at > now + ROTATION_GRACE_MAX_MS) return "The grace period can be at most 7 days.";
  if (currentExpiry && at > new Date(currentExpiry).getTime()) {
    return "The grace period cannot end after the old key's current expiry.";
  }
  return null;
}

/** Splits a textarea into trimmed, non-empty lines (also accepts commas for header lists). */
export function splitLines(value: string, allowCommas = false): string[] {
  return value
    .split(allowCommas ? /[\n,]/ : /\n/)
    .map((line) => line.trim())
    .filter((line) => line.length > 0);
}
