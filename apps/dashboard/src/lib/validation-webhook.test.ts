import { describe, expect, it } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { describeGatewayError, policyFieldResolver, routeFieldResolver } from "@/lib/form-errors";
import { formatBytes, policySummary, webhookSecretStatusPresentation } from "@/lib/security";
import { webhookGraceProblem, webhookPolicySchema, webhookSecretProblem } from "@/lib/validation-security";
import { webhookPolicy, webhookSecret } from "@/test/harness";

const base = { name: "hooks", description: "", max_body_bytes: 1_048_576 };

function issues(values: Record<string, unknown>): Record<string, string> {
  const result = webhookPolicySchema.safeParse(values);
  if (result.success) return {};
  return Object.fromEntries(result.error.issues.map((i) => [String(i.path[0]), i.message]));
}

describe("webhookPolicySchema", () => {
  it("ignores the tolerance for GitHub, which signs no timestamp", () => {
    expect(issues({ ...base, provider: "github", tolerance_seconds: Number.NaN })).toEqual({});
  });

  it("requires a 30–3600 s tolerance for Stripe, Slack and Standard Webhooks", () => {
    for (const provider of ["stripe", "slack", "standard_webhooks"]) {
      expect(issues({ ...base, provider, tolerance_seconds: 300 })).toEqual({});
      expect(issues({ ...base, provider, tolerance_seconds: 29 }).tolerance_seconds).toBe("Must be at least 30.");
      expect(issues({ ...base, provider, tolerance_seconds: 3601 }).tolerance_seconds).toBe("Must be at most 3600.");
      expect(issues({ ...base, provider, tolerance_seconds: Number.NaN }).tolerance_seconds).toBe("Enter a number.");
    }
  });

  it("bounds the body size to 1 KiB–4 MiB", () => {
    const github = { ...base, provider: "github", tolerance_seconds: 300 };
    expect(issues({ ...github, max_body_bytes: 1024 })).toEqual({});
    expect(issues({ ...github, max_body_bytes: 4_194_304 })).toEqual({});
    expect(issues({ ...github, max_body_bytes: 1023 }).max_body_bytes).toBe("Must be at least 1024.");
    expect(issues({ ...github, max_body_bytes: 4_194_305 }).max_body_bytes).toBe("Must be at most 4194304.");
  });
});

describe("webhookSecretProblem", () => {
  it("accepts 16–512 printable characters for GitHub and Slack", () => {
    expect(webhookSecretProblem("github", "x".repeat(16))).toBeNull();
    expect(webhookSecretProblem("slack", "x".repeat(512))).toBeNull();
    expect(webhookSecretProblem("github", "x".repeat(15))).toBe("The secret must be 16–512 characters long.");
    expect(webhookSecretProblem("slack", "x".repeat(513))).toBe("The secret must be 16–512 characters long.");
    expect(webhookSecretProblem("github", "with space inside xx")).toMatch(/spaces/);
    expect(webhookSecretProblem("github", "")).toBe("Paste the signing secret.");
  });

  it("requires whsec_ for Stripe", () => {
    expect(webhookSecretProblem("stripe", "whsec_" + "a".repeat(32))).toBeNull();
    expect(webhookSecretProblem("stripe", "a".repeat(32))).toBe("A Stripe signing secret starts with whsec_.");
  });

  it("requires whsec_ + standard base64 of 24–64 bytes for Standard Webhooks", () => {
    const b64 = (n: number) => Buffer.from("k".repeat(n)).toString("base64");
    expect(webhookSecretProblem("standard_webhooks", `whsec_${b64(32)}`)).toBeNull();
    expect(webhookSecretProblem("standard_webhooks", `whsec_${b64(24)}`)).toBeNull();
    expect(webhookSecretProblem("standard_webhooks", `whsec_${b64(64)}`)).toBeNull();
    expect(webhookSecretProblem("standard_webhooks", `whsec_${b64(23)}`)).toBe("The base64 part must decode to 24–64 bytes.");
    expect(webhookSecretProblem("standard_webhooks", `whsec_${b64(65)}`)).toBe("The base64 part must decode to 24–64 bytes.");
    expect(webhookSecretProblem("standard_webhooks", b64(32))).toBe("A Standard Webhooks secret starts with whsec_.");
    expect(webhookSecretProblem("standard_webhooks", "whsec_not-base64!")).toMatch(/standard base64/);
  });

  it("never repeats the value in its message", () => {
    const value = "whsec_Sup3rS3cretValue_but_too_short?";
    for (const provider of ["github", "stripe", "slack", "standard_webhooks"] as const) {
      expect(webhookSecretProblem(provider, value) ?? "").not.toContain(value);
    }
  });
});

describe("webhookGraceProblem", () => {
  const now = Date.parse("2026-12-09T12:00:00Z");
  it("allows more than 60 s and at most 7 days from now", () => {
    expect(webhookGraceProblem(new Date(now + 61_000).toISOString(), now)).toBeNull();
    expect(webhookGraceProblem(new Date(now + 7 * 86_400_000).toISOString(), now)).toBeNull();
    expect(webhookGraceProblem(new Date(now + 60_000).toISOString(), now)).toMatch(/more than 1 minute/);
    expect(webhookGraceProblem(new Date(now + 7 * 86_400_000 + 1000).toISOString(), now)).toMatch(/at most 7 days/);
    expect(webhookGraceProblem(null, now)).toMatch(/Choose when/);
  });
});

describe("presentation", () => {
  it("formats body sizes for people", () => {
    expect(formatBytes(1024)).toBe("1 KiB");
    expect(formatBytes(1_048_576)).toBe("1 MiB");
    expect(formatBytes(4_194_304)).toBe("4 MiB");
    expect(formatBytes(1536)).toBe("1.5 KiB");
    expect(formatBytes(512)).toBe("512 bytes");
  });

  it("summarises a policy, stating when there is no replay protection", () => {
    expect(policySummary(webhookPolicy())).toBe("GitHub, no replay protection, body up to 1 MiB");
    expect(
      policySummary(webhookPolicy({ config: { provider: "stripe", tolerance_seconds: 300, max_body_bytes: 65_536 } })),
    ).toBe("Stripe, ±300 s window, body up to 64 KiB");
  });

  it("presents secret status as text", () => {
    expect(webhookSecretStatusPresentation(webhookSecret()).label).toBe("Active");
    expect(webhookSecretStatusPresentation(webhookSecret({ expires_at: "2026-12-10T00:00:00Z" })).label).toBe("Active, grace period");
    expect(webhookSecretStatusPresentation(webhookSecret({ status: "revoked", revoked_reason: "rotated" })).description).toMatch(
      /Replaced by a newer secret/,
    );
  });
});

describe("error mapping", () => {
  it("maps config field errors onto the signed-webhook form", () => {
    const resolve = policyFieldResolver("webhook_signature");
    expect(resolve("config.provider")).toBe("provider");
    expect(resolve("config.tolerance_seconds")).toBe("tolerance_seconds");
    expect(resolve("config.max_body_bytes")).toBe("max_body_bytes");
    expect(resolve("config")).toBe("provider");
    expect(resolve("config.requests")).toBeNull();
  });

  it("maps a policy_type_conflict for two signed-webhook policies to that select", () => {
    const error = new ApiError({ status: 422, code: "policy_type_conflict", message: "x", details: { type: "webhook_signature" } });
    expect(routeFieldResolver(error)("policy_ids")).toBe("policy_webhook");
  });

  it("describes the signing secret limit", () => {
    const error = new ApiError({
      status: 422,
      code: "limit_exceeded",
      message: "Limit.",
      details: { limit: "webhook_secrets", max: 2 },
    });
    expect(describeGatewayError(error)).toBe("Limit reached: at most 2 active signing secrets per policy.");
  });
});
