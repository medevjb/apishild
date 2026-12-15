// @vitest-environment jsdom
import { screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { ENV_ID, page, renderWithWorkspace, service } from "@/test/harness";
import { NO_DATA, REQUEST_ID, emptyTotals, logPage, metrics, metricsResponse, point, requestLog, totals } from "@/test/telemetry-fixtures";

import { OverviewView } from "./overview-view";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

beforeEach(() => {
  vi.spyOn(api, "getEnvironmentMetrics").mockResolvedValue(metricsResponse(metrics({ granularity: "5m", granularity_seconds: 300 })));
  vi.spyOn(api, "listRequestLogs").mockResolvedValue(logPage([requestLog({ path: "/v1/<b>x</b>\r\n", status: 0, status_class: "none" })]));
  vi.spyOn(api, "listServices").mockResolvedValue(page([service(), service({ id: "s2", name: "billing" })]));
  vi.spyOn(api, "listGatewayNodes").mockResolvedValue({ data: [], meta: { limit: 100, next_cursor: null, prev_cursor: null } });
  vi.spyOn(api, "listDeployments").mockResolvedValue({ data: [], meta: { limit: 1, next_cursor: null, prev_cursor: null } });
});

describe("OverviewView traffic", () => {
  it("shows real requests, error rate, p95 and services from the 24 h metrics", async () => {
    renderWithWorkspace(<OverviewView />, { role: "viewer" });
    const kpis = within(await screen.findByRole("list", { name: "Traffic totals, last 24 hours" }));
    expect(await kpis.findByText("240")).toBeInTheDocument();
    expect(kpis.getByText("4.2%")).toBeInTheDocument();
    expect(kpis.getByText("6.1 ms")).toBeInTheDocument();
    expect(await kpis.findByText("2")).toBeInTheDocument();
    expect(api.getEnvironmentMetrics).toHaveBeenCalledWith(ENV_ID, { range: "24h" }, expect.anything());
    expect(screen.queryByText(/Phase 4/)).toBeNull();
  });

  it("lists recent requests as literal text with a link to the inspector", async () => {
    const { container } = renderWithWorkspace(<OverviewView />);
    expect(await screen.findByText("/v1/<b>x</b>\\r\\n")).toBeInTheDocument();
    expect(screen.getByText("No response")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: `Inspect request ${REQUEST_ID}` })).toHaveAttribute(
      "href",
      `/requests?request_id=${REQUEST_ID}`,
    );
    expect(container.querySelector("b")).toBeNull();
  });

  it("keeps honest empty states without traffic", async () => {
    vi.mocked(api.getEnvironmentMetrics).mockResolvedValue(
      metricsResponse(metrics({ totals: emptyTotals, series: [{ status_class: null, points: [point("2026-12-06T09:55:00Z", 0)] }] })),
    );
    vi.mocked(api.listRequestLogs).mockResolvedValue(logPage([]));
    renderWithWorkspace(<OverviewView />);
    expect(await screen.findByText("No traffic in the last 24 hours")).toBeInTheDocument();
    expect(screen.getByText("No requests in the last 24 hours.")).toBeInTheDocument();
    expect(screen.getByText("Not enough data (n < 100)")).toBeInTheDocument();
    expect(screen.getByText("No traffic yet")).toBeInTheDocument();
  });

  it("shows p95 as not enough data when the API withholds it", async () => {
    vi.mocked(api.getEnvironmentMetrics).mockResolvedValue(
      metricsResponse(metrics({ totals: totals({ requests: 12, latency: { p50: NO_DATA, p95: NO_DATA, p99: NO_DATA } }) })),
    );
    renderWithWorkspace(<OverviewView />);
    expect(await screen.findByText("Not enough data (n < 100)")).toBeInTheDocument();
  });

  it("shows a metrics error with retry", async () => {
    vi.mocked(api.getEnvironmentMetrics).mockRejectedValue(new ApiError({ status: 500, code: "server_error", message: "Boom." }));
    renderWithWorkspace(<OverviewView />);
    expect(await screen.findByText("Could not load traffic metrics")).toBeInTheDocument();
  });
});
