// @vitest-environment jsdom
import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import type { Deployment } from "@/lib/api/types";

import { DeploymentProgress } from "./deployment-progress";

const base: Deployment = {
  id: "d1",
  organization_id: "o",
  environment_id: "e",
  configuration_version_id: "c",
  configuration_version_number: 4,
  kind: "publish",
  state: "observing",
  reason: null,
  message: null,
  rejected_resource: null,
  composition_digest: null,
  previous_applied_version_id: null,
  superseded_by_deployment_id: null,
  requested_by: { id: "u", name: "Ada" },
  queued_at: "2026-12-05T10:00:00Z",
  writing_at: "2026-12-05T10:00:01Z",
  observing_at: "2026-12-05T10:00:02Z",
  finished_at: null,
};

describe("DeploymentProgress", () => {
  it("announces the in-flight state as text", () => {
    render(<DeploymentProgress deployment={base} />);
    expect(screen.getByTestId("deployment-status")).toHaveTextContent("Deployment observing.");
    expect(screen.getByRole("heading", { name: "Publish of v4" })).toBeInTheDocument();
  });

  it("shows the failure reason and message", () => {
    render(
      <DeploymentProgress
        deployment={{ ...base, state: "failed", reason: "envoy_rejected", rejected_resource: "rds", message: "Duplicate domain." }}
      />,
    );
    expect(screen.getByTestId("deployment-status")).toHaveTextContent("Deployment failed: Envoy rejected the configuration.");
    expect(screen.getByText("Duplicate domain.")).toBeInTheDocument();
    expect(screen.getByText(/last known good/)).toBeInTheDocument();
  });

  it.each([
    ["applied", "Deployment applied."],
    ["superseded", "Deployment superseded."],
  ] as const)("shows %s", (state, text) => {
    render(<DeploymentProgress deployment={{ ...base, state, kind: "rollback" }} />);
    expect(screen.getByTestId("deployment-status")).toHaveTextContent(text);
    expect(screen.getByRole("heading", { name: "Rollback of v4" })).toBeInTheDocument();
  });

  it("reports a polling timeout honestly", () => {
    render(<DeploymentProgress deployment={base} timedOut />);
    expect(screen.getByTestId("deployment-status")).toHaveTextContent("Still in progress after 2 minutes");
  });
});
