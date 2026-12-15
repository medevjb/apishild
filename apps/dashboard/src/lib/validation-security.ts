import { z } from "zod";

import type { CorsMethod, WebhookProvider } from "@/lib/api/types";
import {
  KEY_EXPIRY_MIN_LEAD_MS,
  keyExpiryProblem,
  localInputToIso,
  providerSignsTimestamp,
  ROTATION_GRACE_MAX_MS,
  splitLines,
  WEBHOOK_PROVIDERS,
} from "@/lib/security";
import { intRangeProblem } from "@/lib/validation";

/**
 * Phase 3 form schemas mirroring docs/openapi.yaml 0.3.0 constraints. Client-side UX only: the
 * API re-validates everything, and canonical-CIDR, JWKS and attachment rules are server-side.
 */

const name = z.string().trim().min(1, "Enter a name.").max(120, "Name must be at most 120 characters.");
const description = z.string().trim().max(1000, "Description must be at most 1000 characters.");

export const consumerSchema = z.object({ name, description });
export type ConsumerFormValues = z.infer<typeof consumerSchema>;

export const createKeySchema = z
  .object({
    name,
    /** `datetime-local` value, or "" for no expiry. */
    expires_at: z.string(),
  })
  .superRefine((value, ctx) => {
    if (!value.expires_at) return;
    const iso = localInputToIso(value.expires_at);
    const problem = iso === null ? "Enter a valid date and time." : keyExpiryProblem(iso);
    if (problem) ctx.addIssue({ code: "custom", path: ["expires_at"], message: problem });
  });
export type CreateKeyFormValues = z.infer<typeof createKeySchema>;

// ------------------------------------------------------------------ policies

export const RATE_LIMIT_LIMITS = {
  requests: { min: 1, max: 100_000 },
  window: { min: 1, max: 86_400 },
};

const numberish = z.union([z.number(), z.nan()]);

export const rateLimitSchema = z
  .object({
    name,
    description,
    requests: numberish,
    window_seconds: numberish,
    key_by: z.enum(["consumer", "ip"]),
  })
  .superRefine((value, ctx) => {
    const r = intRangeProblem(value.requests, RATE_LIMIT_LIMITS.requests.min, RATE_LIMIT_LIMITS.requests.max);
    if (r) ctx.addIssue({ code: "custom", path: ["requests"], message: r });
    const w = intRangeProblem(value.window_seconds, RATE_LIMIT_LIMITS.window.min, RATE_LIMIT_LIMITS.window.max);
    if (w) ctx.addIssue({ code: "custom", path: ["window_seconds"], message: w });
  });
export type RateLimitFormValues = z.infer<typeof rateLimitSchema>;

export const IP_LIMITS = { perList: 50 };

/** Shape check only (address + explicit prefix length). Canonical form is checked by the server. */
const CIDR_SHAPE = /^(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-fA-F:.]*:[0-9a-fA-F:.]*)\/\d{1,3}$/;

export function cidrShapeProblem(value: string): string | null {
  if (!value.includes("/")) return `${value}: add a prefix length, for example ${value}/32.`;
  if (!CIDR_SHAPE.test(value)) return `${value}: not an IPv4 or IPv6 CIDR (for example 10.0.0.0/8 or 2001:db8::/32).`;
  return null;
}

function checkCidrList(list: string[], field: "allow" | "deny", ctx: z.RefinementCtx) {
  if (list.length > IP_LIMITS.perList) {
    ctx.addIssue({ code: "custom", path: [field], message: `At most ${IP_LIMITS.perList} entries.` });
    return;
  }
  const seen = new Set<string>();
  for (const entry of list) {
    const problem = cidrShapeProblem(entry);
    if (problem) {
      ctx.addIssue({ code: "custom", path: [field], message: problem });
      return;
    }
    if (seen.has(entry)) {
      ctx.addIssue({ code: "custom", path: [field], message: `${entry} is listed twice.` });
      return;
    }
    seen.add(entry);
  }
}

export const ipPolicySchema = z
  .object({ name, description, allow: z.string(), deny: z.string() })
  .superRefine((value, ctx) => {
    const allow = splitLines(value.allow);
    const deny = splitLines(value.deny);
    if (allow.length + deny.length === 0) {
      ctx.addIssue({ code: "custom", path: ["allow"], message: "Add at least one CIDR to the allow or deny list." });
      return;
    }
    checkCidrList(allow, "allow", ctx);
    checkCidrList(deny, "deny", ctx);
  });
export type IpPolicyFormValues = z.infer<typeof ipPolicySchema>;

export const CORS_METHODS: readonly CorsMethod[] = ["GET", "HEAD", "POST", "PUT", "PATCH", "DELETE", "OPTIONS"] as const;
export const CORS_ORIGIN_PATTERN =
  /^(\*|https?:\/\/[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:[1-9][0-9]{0,4})?)$/;
export const HEADER_NAME_PATTERN = /^[A-Za-z0-9-]{1,64}$/;
export const CORS_LIMITS = { origins: 20, headers: 20, maxAge: { min: 0, max: 86_400 } };

export function corsOriginProblem(origin: string): string | null {
  if (origin === "*") return null;
  if (/[A-Z]/.test(origin)) return `${origin}: use lower case.`;
  if (/^https?:\/\/[^/]+\/.*/.test(origin) || origin.endsWith("/")) return `${origin}: remove the path; an origin is scheme://host[:port].`;
  if (/:(80|443)$/.test(origin)) {
    const scheme = origin.startsWith("https") ? "https" : "http";
    if ((scheme === "http" && origin.endsWith(":80")) || (scheme === "https" && origin.endsWith(":443"))) {
      return `${origin}: remove the default port.`;
    }
  }
  if (!CORS_ORIGIN_PATTERN.test(origin)) return `${origin}: enter an exact origin such as https://app.example.com.`;
  return null;
}

function checkHeaders(list: string[], field: string, ctx: z.RefinementCtx) {
  if (list.length > CORS_LIMITS.headers) {
    ctx.addIssue({ code: "custom", path: [field], message: `At most ${CORS_LIMITS.headers} headers.` });
    return;
  }
  const bad = list.find((h) => !HEADER_NAME_PATTERN.test(h));
  if (bad) ctx.addIssue({ code: "custom", path: [field], message: `${bad}: header names use letters, digits and hyphens only.` });
  const lower = list.map((h) => h.toLowerCase());
  if (new Set(lower).size !== lower.length) ctx.addIssue({ code: "custom", path: [field], message: "A header is listed twice." });
}

export const corsPolicySchema = z
  .object({
    name,
    description,
    allow_origins: z.string(),
    allow_methods: z.array(z.string()),
    allow_headers: z.string(),
    expose_headers: z.string(),
    allow_credentials: z.boolean(),
    /** "" = no max-age (null). */
    max_age_seconds: z.string().trim(),
  })
  .superRefine((value, ctx) => {
    const origins = splitLines(value.allow_origins);
    if (origins.length === 0) {
      ctx.addIssue({ code: "custom", path: ["allow_origins"], message: "Add at least one origin." });
    } else if (origins.length > CORS_LIMITS.origins) {
      ctx.addIssue({ code: "custom", path: ["allow_origins"], message: `At most ${CORS_LIMITS.origins} origins.` });
    } else {
      const problem = origins.map(corsOriginProblem).find((p) => p !== null);
      if (problem) ctx.addIssue({ code: "custom", path: ["allow_origins"], message: problem });
      else if (origins.includes("*") && origins.length > 1) {
        ctx.addIssue({ code: "custom", path: ["allow_origins"], message: "“*” must be the only origin." });
      } else if (origins.includes("*") && value.allow_credentials) {
        ctx.addIssue({
          code: "custom",
          path: ["allow_origins"],
          message: "“*” cannot be combined with credentials. List the exact origins instead.",
        });
      } else if (new Set(origins).size !== origins.length) {
        ctx.addIssue({ code: "custom", path: ["allow_origins"], message: "An origin is listed twice." });
      }
    }
    if (value.allow_methods.length === 0) {
      ctx.addIssue({ code: "custom", path: ["allow_methods"], message: "Choose at least one method." });
    }
    checkHeaders(splitLines(value.allow_headers, true), "allow_headers", ctx);
    checkHeaders(splitLines(value.expose_headers, true), "expose_headers", ctx);
    if (value.max_age_seconds !== "") {
      const n = Number(value.max_age_seconds);
      const problem = /^\d+$/.test(value.max_age_seconds)
        ? intRangeProblem(n, CORS_LIMITS.maxAge.min, CORS_LIMITS.maxAge.max)
        : "Enter a whole number of seconds, or leave empty.";
      if (problem) ctx.addIssue({ code: "custom", path: ["max_age_seconds"], message: problem });
    }
  });
export type CorsPolicyFormValues = z.infer<typeof corsPolicySchema>;

// ------------------------------------------------------------------ signed webhooks (Phase 6, ADR-0019)

/** docs/openapi.yaml 0.5.0 `WebhookSignatureConfig`. */
export const WEBHOOK_LIMITS = {
  tolerance: { min: 30, max: 3600, default: 300 },
  maxBody: { min: 1024, max: 4 * 1024 * 1024, default: 1024 * 1024 },
};

export const webhookPolicySchema = z
  .object({
    name,
    description,
    provider: z.enum(WEBHOOK_PROVIDERS as [WebhookProvider, ...WebhookProvider[]]),
    tolerance_seconds: numberish,
    max_body_bytes: numberish,
  })
  .superRefine((value, ctx) => {
    if (providerSignsTimestamp(value.provider)) {
      const t = intRangeProblem(value.tolerance_seconds, WEBHOOK_LIMITS.tolerance.min, WEBHOOK_LIMITS.tolerance.max);
      if (t) ctx.addIssue({ code: "custom", path: ["tolerance_seconds"], message: t });
    }
    const b = intRangeProblem(value.max_body_bytes, WEBHOOK_LIMITS.maxBody.min, WEBHOOK_LIMITS.maxBody.max);
    if (b) ctx.addIssue({ code: "custom", path: ["max_body_bytes"], message: b });
  });
export type WebhookPolicyFormValues = z.infer<typeof webhookPolicySchema>;

const STANDARD_BASE64 = /^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$/;

/**
 * Format problem with a pasted signing secret, or null (docs/openapi.yaml `createWebhookSecret`).
 * The message never contains the value itself.
 */
export function webhookSecretProblem(provider: WebhookProvider, secret: string): string | null {
  if (secret.length === 0) return "Paste the signing secret.";
  if (provider === "standard_webhooks") {
    if (!secret.startsWith("whsec_")) return "A Standard Webhooks secret starts with whsec_.";
    const encoded = secret.slice("whsec_".length);
    if (encoded.length === 0 || !STANDARD_BASE64.test(encoded)) return "After whsec_ the secret must be standard base64.";
    const bytes = (encoded.length / 4) * 3 - (encoded.endsWith("==") ? 2 : encoded.endsWith("=") ? 1 : 0);
    if (bytes < 24 || bytes > 64) return "The base64 part must decode to 24–64 bytes.";
    return null;
  }
  if (/\s/.test(secret)) return "The secret must not contain spaces or line breaks.";
  if (!/^[\x21-\x7E]+$/.test(secret)) return "The secret must use printable ASCII characters only.";
  if (secret.length < 16 || secret.length > 512) return "The secret must be 16–512 characters long.";
  if (provider === "stripe" && !secret.startsWith("whsec_")) return "A Stripe signing secret starts with whsec_.";
  return null;
}

/** Problem with the grace end of the current secret (`previous_expires_at`), or null. */
export function webhookGraceProblem(iso: string | null, now = Date.now()): string | null {
  if (iso === null) return "Choose when the current secret stops working.";
  const at = new Date(iso).getTime();
  if (at <= now + KEY_EXPIRY_MIN_LEAD_MS) return "The grace period must end more than 1 minute from now.";
  if (at > now + ROTATION_GRACE_MAX_MS) return "The grace period can be at most 7 days.";
  return null;
}

// ------------------------------------------------------------------ JWT issuers

export const ISSUER_LIMITS = {
  audiences: 5,
  clockSkew: { min: 0, max: 300, default: 60 },
  jwksBytes: 65_536,
  jwksKeys: 50,
  urlMax: 2048,
};

const PRINTABLE = /^[\x21-\x7E]+$/;

/** Parses a pasted JWKS. Returns the object or a problem; key-level checks are server-side. */
export function parseJwks(text: string): { jwks: { keys: Record<string, never>[] } } | { problem: string } {
  if (new TextEncoder().encode(text).length > ISSUER_LIMITS.jwksBytes) {
    return { problem: "The JWKS must be at most 64 KiB." };
  }
  let value: unknown;
  try {
    value = JSON.parse(text);
  } catch {
    return { problem: "This is not valid JSON." };
  }
  if (typeof value !== "object" || value === null || !Array.isArray((value as { keys?: unknown }).keys)) {
    return { problem: "Paste a JWKS: a JSON object with a \"keys\" array." };
  }
  const keys = (value as { keys: unknown[] }).keys;
  if (keys.length === 0) return { problem: "The JWKS has no keys." };
  if (keys.length > ISSUER_LIMITS.jwksKeys) return { problem: `At most ${ISSUER_LIMITS.jwksKeys} keys.` };
  if (!keys.every((k) => typeof k === "object" && k !== null && !Array.isArray(k))) {
    return { problem: "Every entry in \"keys\" must be a JSON object." };
  }
  return { jwks: { keys: keys as Record<string, never>[] } };
}

export function issuerSchema(options: { requireInlineJwks: boolean }) {
  return z
    .object({
      name,
      description,
      issuer: z.string().trim(),
      audiences: z.string(),
      algorithms: z.array(z.string()),
      clock_skew_seconds: numberish,
      jwks_source: z.enum(["inline", "url"]),
      jwks_url: z.string().trim(),
      jwks: z.string(),
    })
    .superRefine((value, ctx) => {
      if (value.issuer.length === 0) ctx.addIssue({ code: "custom", path: ["issuer"], message: "Enter the exact iss claim value." });
      else if (value.issuer.length > 512 || !PRINTABLE.test(value.issuer)) {
        ctx.addIssue({ code: "custom", path: ["issuer"], message: "Up to 512 printable characters, without spaces." });
      }
      const audiences = splitLines(value.audiences);
      if (audiences.length === 0) {
        ctx.addIssue({ code: "custom", path: ["audiences"], message: "Add at least one audience." });
      } else if (audiences.length > ISSUER_LIMITS.audiences) {
        ctx.addIssue({ code: "custom", path: ["audiences"], message: `At most ${ISSUER_LIMITS.audiences} audiences.` });
      } else if (audiences.some((a) => a.length > 256 || !PRINTABLE.test(a))) {
        ctx.addIssue({ code: "custom", path: ["audiences"], message: "Each audience is up to 256 printable characters, without spaces." });
      } else if (new Set(audiences).size !== audiences.length) {
        ctx.addIssue({ code: "custom", path: ["audiences"], message: "An audience is listed twice." });
      }
      if (value.algorithms.length === 0) {
        ctx.addIssue({ code: "custom", path: ["algorithms"], message: "Choose at least one algorithm." });
      }
      const skew = intRangeProblem(value.clock_skew_seconds, ISSUER_LIMITS.clockSkew.min, ISSUER_LIMITS.clockSkew.max);
      if (skew) ctx.addIssue({ code: "custom", path: ["clock_skew_seconds"], message: skew });
      if (value.jwks_source === "url") {
        if (value.jwks_url.length === 0) ctx.addIssue({ code: "custom", path: ["jwks_url"], message: "Enter the JWKS URL." });
        else if (!value.jwks_url.startsWith("https://")) {
          ctx.addIssue({ code: "custom", path: ["jwks_url"], message: "The JWKS URL must start with https://." });
        } else if (value.jwks_url.length > ISSUER_LIMITS.urlMax) {
          ctx.addIssue({ code: "custom", path: ["jwks_url"], message: `At most ${ISSUER_LIMITS.urlMax} characters.` });
        }
      } else if (value.jwks.trim() === "") {
        if (options.requireInlineJwks) ctx.addIssue({ code: "custom", path: ["jwks"], message: "Paste the issuer's public JWKS." });
      } else {
        const parsed = parseJwks(value.jwks);
        if ("problem" in parsed) ctx.addIssue({ code: "custom", path: ["jwks"], message: parsed.problem });
      }
    });
}
export type IssuerFormValues = z.infer<ReturnType<typeof issuerSchema>>;
