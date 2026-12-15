import { describe, expect, it } from "vitest";

import type { GatewayNodeStatus } from "@/lib/api/types";

import {
  deploymentStatePresentation,
  deploymentSteps,
  environmentConfigStatus,
  nodeStatusPresentation,
} from "./gateway-status";

function node(status: GatewayNodeStatus["status"], stale: boolean, inSync = true): GatewayNodeStatus {
  return {
    node_id: "apishield-gateway-1",
    cluster: "apishield",
    envoy_version: "1.40.2",
    server_state: "LIVE",
    last_seen_at: "2026-12-05T10:00:00Z",
    last_attempt_at: "2026-12-05T10:00:00Z",
    stale,
    stale_after_seconds: 30,
    status,
    applied_composition_digest: null,
    access_log: { last_loss_at: null },
    environment: {
      desired_configuration_version_id: null,
      desired_digest: null,
      serving_configuration_version_id: null,
      serving_digest: null,
      in_sync: inSync,
      latest_deployment_id: null,
      latest_deployment_state: null,
    },
  };
}

describe("nodeStatusPresentation", () => {
  it("labels every status with text", () => {
    for (const status of ["healthy", "stale", "unreachable", "config_pending", "config_rejected"] as const) {
      expect(nodeStatusPresentation({ status, stale: false }).label.length).toBeGreaterThan(0);
    }
  });

  it("never shows a stale node as healthy", () => {
    expect(nodeStatusPresentation({ status: "healthy", stale: true }).label).toBe("Stale");
    expect(nodeStatusPresentation({ status: "stale", stale: true }).tone).toBe("warning");
  });
});

describe("environmentConfigStatus", () => {
  it("derives the environment status from nodes", () => {
    expect(environmentConfigStatus([])).toBe("no_gateway");
    expect(environmentConfigStatus([node("healthy", false)])).toBe("in_sync");
    expect(environmentConfigStatus([node("healthy", true)])).toBe("stale");
    expect(environmentConfigStatus([node("config_pending", false, false)])).toBe("pending");
    expect(environmentConfigStatus([node("config_rejected", false, false)])).toBe("failed");
    expect(environmentConfigStatus([node("healthy", false, false)])).toBe("drifted");
  });
});

describe("deploymentSteps", () => {
  const base = { writing_at: null, observing_at: null };
  it("marks progress for in-flight states", () => {
    expect(deploymentSteps({ ...base, state: "writing" }).map((s) => s.status)).toEqual([
      "done",
      "current",
      "upcoming",
      "upcoming",
    ]);
  });

  it("marks the failed step from the timestamps", () => {
    expect(
      deploymentSteps({ state: "failed", writing_at: "t", observing_at: "t" }).map((s) => s.status),
    ).toEqual(["done", "done", "failed", "skipped"]);
    expect(deploymentSteps({ ...base, state: "failed" }).map((s) => s.status)).toEqual([
      "failed",
      "skipped",
      "skipped",
      "skipped",
    ]);
  });

  it("marks everything done when applied and skipped when superseded", () => {
    expect(deploymentSteps({ ...base, state: "applied" }).every((s) => s.status === "done")).toBe(true);
    expect(deploymentSteps({ ...base, state: "superseded" }).map((s) => s.status)).toEqual([
      "done",
      "skipped",
      "skipped",
      "skipped",
    ]);
  });

  it("has a text label for every deployment state", () => {
    expect(deploymentStatePresentation("observing").label).toBe("Observing");
    expect(deploymentStatePresentation("superseded").label).toBe("Superseded");
  });
});
