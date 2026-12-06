// @vitest-environment jsdom
import { screen, within } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

import { api } from "@/lib/api/endpoints";
import type { GatewayNodeStatus } from "@/lib/api/types";
import { renderWithWorkspace } from "@/test/harness";

import { GatewayNodesView } from "./gateway-nodes-view";

function node(id: string, lastLossAt: string | null): GatewayNodeStatus {
  return {
    node_id: id,
    cluster: "apishield",
    envoy_version: "1.40.2",
    server_state: "LIVE",
    last_seen_at: "2026-12-06T10:00:00Z",
    last_attempt_at: "2026-12-06T10:00:00Z",
    stale: false,
    stale_after_seconds: 30,
    status: "healthy",
    applied_composition_digest: null,
    access_log: { last_loss_at: lastLossAt },
    environment: {
      desired_configuration_version_id: null,
      desired_digest: null,
      serving_configuration_version_id: null,
      serving_digest: null,
      in_sync: true,
      latest_deployment_id: null,
      latest_deployment_state: null,
    },
  };
}

describe("GatewayNodesView access-log telemetry", () => {
  it("shows whether Envoy dropped access-log entries and when", async () => {
    vi.spyOn(api, "listGatewayNodes").mockResolvedValue({
      data: [node("gw-ok", null), node("gw-loss", "2026-12-06T09:58:00Z")],
      meta: { limit: 100, next_cursor: null, prev_cursor: null },
    });
    renderWithWorkspace(<GatewayNodesView />, { role: "viewer" });
    const table = within(await screen.findByRole("table", { name: "Gateway nodes for Staging" }));
    expect(table.getByRole("columnheader", { name: "Access log" })).toBeInTheDocument();
    expect(table.getByText("gw-ok").closest("tr")).toHaveTextContent("No loss recorded");
    const lossRow = table.getByText("gw-loss").closest("tr")!;
    expect(lossRow).toHaveTextContent("Entries dropped");
    expect(lossRow).toHaveTextContent("2026-12-06 09:58:00 UTC");
  });
});
