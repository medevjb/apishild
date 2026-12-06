import { z } from "zod";

import { prefixRewriteProblems, routePathProblems } from "@/lib/route-path";

/** Form schemas mirroring docs/openapi.yaml constraints (client-side UX; the API re-validates). */

export const SLUG_PATTERN = /^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$/;

export const loginSchema = z.object({
  email: z
    .string()
    .trim()
    .min(1, "Enter your email address.")
    .max(254, "Email must be at most 254 characters.")
    .pipe(z.email("Enter a valid email address.")),
  password: z
    .string()
    .min(1, "Enter your password.")
    .max(1024, "Password must be at most 1024 characters."),
  remember: z.boolean(),
});
export type LoginValues = z.infer<typeof loginSchema>;

const name = z
  .string()
  .trim()
  .min(1, "Enter a name.")
  .max(120, "Name must be at most 120 characters.");

const slug = z
  .string()
  .trim()
  .min(1, "Enter a slug.")
  .max(40, "Slug must be at most 40 characters.")
  .regex(
    SLUG_PATTERN,
    "Use lower-case letters, numbers and hyphens; start and end with a letter or number.",
  );

const description = z.string().trim().max(1000, "Description must be at most 1000 characters.");

export const createResourceSchema = z.object({ name, slug, description });
export type CreateResourceValues = z.infer<typeof createResourceSchema>;

export const updateResourceSchema = z.object({ name, description });
export type UpdateResourceValues = z.infer<typeof updateResourceSchema>;

/** Suggests a slug from a name: "Payments API" → "payments-api". */
export function slugify(value: string): string {
  return value
    .normalize("NFKD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "")
    .slice(0, 40)
    .replace(/-+$/g, "");
}

/** Empty description → null, as the API stores "no description" as null. */
export function toNullableDescription(value: string): string | null {
  const trimmed = value.trim();
  return trimmed === "" ? null : trimmed;
}

// ------------------------------------------------------------------ Phase 2: services and routes

/** `UpstreamHost` pattern from docs/openapi.yaml. */
export const UPSTREAM_HOST_PATTERN = /^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/;
const IPV4_OCTET = /^(0|[1-9][0-9]{0,2})$/;

/** Ports the destination rules always deny (GATEWAY_CONTRACT §9, `UpstreamTarget.port`). */
export const DENIED_UPSTREAM_PORTS: readonly number[] = [22, 23, 25, 2375, 2376, 3000, 5432, 6379, 8000, 9901];

/** Problem with an upstream host, or null. Allowlist and DNS rules are server-side only. */
export function upstreamHostProblem(host: string): string | null {
  if (host.length === 0) return "Enter a host.";
  if (host.length > 253) return "The host must be at most 253 characters.";
  if (/[A-Z]/.test(host)) return "Use lower-case letters.";
  if (host.includes("://")) return "Enter a host name only, without a scheme (http://).";
  if (host.includes(":")) return "Enter the port in the Port field (IPv6 is not supported).";
  if (host.endsWith(".")) return "Remove the trailing dot.";
  if (!UPSTREAM_HOST_PATTERN.test(host)) {
    return "Use a lower-case host name (letters, digits, hyphens, dots) or an IPv4 address.";
  }
  const labels = host.split(".");
  if (/^[0-9]+$/.test(labels[labels.length - 1])) {
    const valid = labels.length === 4 && labels.every((l) => IPV4_OCTET.test(l) && Number(l) <= 255);
    if (!valid) return "An IP address must be four decimal numbers 0–255 without leading zeros.";
  }
  return null;
}

const intField = (label: string, min: number, max: number) =>
  z
    .number({ error: `Enter ${label}.` })
    .int(`${label[0].toUpperCase()}${label.slice(1)} must be a whole number.`)
    .min(min, `Must be at least ${min}.`)
    .max(max, `Must be at most ${max}.`);

export const targetSchema = z.object({
  host: z
    .string()
    .trim()
    .superRefine((value, ctx) => {
      const problem = upstreamHostProblem(value);
      if (problem) ctx.addIssue({ code: "custom", message: problem });
    }),
  port: intField("a port", 1, 65535).refine((p) => !DENIED_UPSTREAM_PORTS.includes(p), {
    message: "This port is reserved and cannot be used as an upstream port.",
  }),
  weight: intField("a weight", 1, 100),
});

export const SERVICE_LIMITS = {
  connectTimeout: { min: 100, max: 10_000, default: 2_000 },
  requestTimeout: { min: 100, max: 300_000, default: 15_000 },
  maxTargets: 16,
};

export const serviceSchema = z
  .object({
    name,
    description,
    connect_timeout_ms: intField("a timeout", SERVICE_LIMITS.connectTimeout.min, SERVICE_LIMITS.connectTimeout.max),
    request_timeout_ms: intField("a timeout", SERVICE_LIMITS.requestTimeout.min, SERVICE_LIMITS.requestTimeout.max),
    targets: z
      .array(targetSchema)
      .min(1, "Add at least one target.")
      .max(SERVICE_LIMITS.maxTargets, `At most ${SERVICE_LIMITS.maxTargets} targets.`),
  })
  .superRefine((value, ctx) => {
    const seen = new Map<string, number>();
    value.targets.forEach((target, index) => {
      const key = `${target.host.trim()}:${target.port}`;
      if (seen.has(key)) {
        ctx.addIssue({ code: "custom", path: ["targets", index, "host"], message: "This host and port is already listed." });
      } else {
        seen.set(key, index);
      }
    });
  });
export type ServiceFormValues = z.infer<typeof serviceSchema>;

export const ROUTE_METHODS = ["GET", "HEAD", "POST", "PUT", "PATCH", "DELETE", "OPTIONS"] as const;
export const ANY_METHOD = "*";

export const routeSchema = z
  .object({
    name,
    description,
    service_id: z.string().min(1, "Choose a service."),
    methods: z.array(z.string()).min(1, "Choose at least one method, or Any."),
    path_match: z.enum(["prefix", "exact"]),
    path: z.string(),
    priority: intField("a priority", 0, 1000),
    prefix_rewrite: z.string().trim(),
  })
  .superRefine((value, ctx) => {
    if (value.methods.includes(ANY_METHOD) && value.methods.length > 1) {
      ctx.addIssue({ code: "custom", path: ["methods"], message: "Any cannot be combined with other methods." });
    }
    const pathProblem = routePathProblems(value.path, value.path_match)[0];
    if (pathProblem) ctx.addIssue({ code: "custom", path: ["path"], message: pathProblem });
    const rewriteProblem = prefixRewriteProblems(value.prefix_rewrite, value.path, value.path_match)[0];
    if (rewriteProblem) ctx.addIssue({ code: "custom", path: ["prefix_rewrite"], message: rewriteProblem });
  });
export type RouteFormValues = z.infer<typeof routeSchema>;
