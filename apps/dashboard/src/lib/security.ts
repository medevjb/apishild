import type {
  ApiKey,
  JwksFetchReason,
  JwtAlgorithm,
  Policy,
  PolicyType,
  Propagation,
  RouteAuth,
  WebhookProvider,
  WebhookSecret,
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
  webhook_signature: "Signed webhooks",
};

export const POLICY_TYPES: readonly PolicyType[] = ["rate_limit", "ip", "cors", "webhook_signature"] as const;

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
    case "webhook_signature": {
      const c = policy.config;
      const replay = c.tolerance_seconds === null ? "no replay protection" : `±${c.tolerance_seconds} s window`;
      return `${WEBHOOK_PROVIDER_LABELS[c.provider]}, ${replay}, body up to ${formatBytes(c.max_body_bytes)}`;
    }
  }
}

// ------------------------------------------------------------------ Phase 6: signed webhooks (ADR-0019)

export const WEBHOOK_PROVIDERS: readonly WebhookProvider[] = ["github", "stripe", "slack", "standard_webhooks"] as const;

export const WEBHOOK_PROVIDER_LABELS: Record<WebhookProvider, string> = {
  github: "GitHub",
  stripe: "Stripe",
  slack: "Slack",
  standard_webhooks: "Standard Webhooks",
};

/** Headers each provider signs with (docs/openapi.yaml `WebhookProvider`). */
export const WEBHOOK_PROVIDER_HEADERS: Record<WebhookProvider, string> = {
  github: "X-Hub-Signature-256",
  stripe: "Stripe-Signature",
  slack: "X-Slack-Signature and X-Slack-Request-Timestamp",
  standard_webhooks: "webhook-id, webhook-timestamp and webhook-signature",
};

/** GitHub signs no timestamp, so its policies have no timestamp window and no replay protection. */
export function providerSignsTimestamp(provider: WebhookProvider): boolean {
  return provider !== "github";
}

/** Only these providers let APIShield generate the secret; Stripe and Slack issue their own. */
export function providerCanGenerate(provider: WebhookProvider): boolean {
  return provider === "github" || provider === "standard_webhooks";
}

/** 1024 → "1 KiB", 1048576 → "1 MiB", 1500 → "1.46 KiB". */
export function formatBytes(bytes: number): string {
  if (!Number.isFinite(bytes)) return "";
  const units: [string, number][] = [
    ["MiB", 1024 * 1024],
    ["KiB", 1024],
  ];
  for (const [unit, size] of units) {
    if (bytes >= size) {
      const value = bytes / size;
      return `${Number.isInteger(value) ? value : Number(value.toFixed(2))} ${unit}`;
    }
  }
  return `${bytes} bytes`;
}

export function webhookSecretStatusPresentation(
  secret: Pick<WebhookSecret, "status" | "expires_at" | "revoked_reason">,
): StatusPresentation {
  if (secret.status === "revoked") {
    return {
      label: "Revoked",
      tone: "danger",
      icon: "x",
      description:
        secret.revoked_reason === "rotated"
          ? "Replaced by a newer secret. Signatures made with it are rejected."
          : secret.revoked_reason === "policy_deleted"
            ? "Revoked because its policy was deleted."
            : "Revoked. Signatures made with it are rejected.",
    };
  }
  if (secret.status === "expired") {
    return { label: "Expired", tone: "neutral", icon: "minus", description: "Its grace period ended. Signatures made with it are rejected." };
  }
  if (secret.expires_at) {
    return { label: "Active, grace period", tone: "warning", icon: "clock", description: "Still accepted until its expiry, then rejected." };
  }
  return { label: "Active", tone: "success", icon: "check", description: "Signatures made with it are accepted." };
}

/** Plain-language runtime propagation state of a signing secret change (docs/openapi.yaml `ApiKeyMutationMeta`). */
export function webhookPropagationText(propagation: Propagation, action: "create" | "revoke"): string {
  if (propagation === "synced") {
    return action === "revoke"
      ? "Propagated: the gateway rejects signatures made with this secret within about 5 seconds."
      : "Propagated: the gateway accepts signatures made with the new secret now.";
  }
  return action === "revoke"
    ? "Propagation pending: the gateway's secret store was not updated yet. A retrying job will apply the revoke; until then the gateway may still accept this secret."
    : "Propagation pending: the gateway's secret store was not updated yet. A retrying job will apply it; until then the gateway may reject deliveries signed with the new secret.";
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
