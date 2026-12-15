// @vitest-environment jsdom
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { QueryOf } from "@/lib/api/types";
import { ENV_ID, renderWithWorkspace } from "@/test/harness";
import { NO_DATA, ROUTE_ID, emptyTotals, metrics, metricsResponse, point, totals } from "@/test/telemetry-fixtures";

import { AnalyticsView } from "./analytics-view";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

const routeGroups = metrics({
  group_by: "route",
  series: [],
  groups: [
    {
      route: { id: ROUTE_ID, name: "orders", path_match: "prefix", path: "/v1/<img src=x onerror=alert(1)>", deleted: false },
      totals: totals({ requests: 180 }),
    },
    {
      route: { id: "0193a6b2-0000-7000-8000-0000000r0002", name: "legacy", path_match: "exact", path: "/old", deleted: true },
      totals: totals({ requests: 60, latency: { p50: NO_DATA, p95: NO_DATA, p99: NO_DATA } }),
    },
  ],
});

function mockMetrics(overall = metrics(), byRoute = routeGroups) {
  return vi
    .spyOn(api, "getEnvironmentMetrics")
    .mockImplementation(async (_env, query?: QueryOf<"getEnvironmentMetrics">) =>
      metricsResponse(query?.group_by === "route" ? byRoute : overall),
    );
}

beforeEach(() => {
  mockMetrics();
});

describe("AnalyticsView", () => {
  it("shows totals, error rate and 4xx rate separately, from one shared window", async () => {
    renderWithWorkspace(<AnalyticsView />, { role: "viewer" });
    const kpis = within(await screen.findByRole("list", { name: "Totals for the time range" }));
    expect(await kpis.findByText("240")).toBeInTheDocument();
    expect(kpis.getByText("4.2%")).toBeInTheDocument();
    expect(kpis.getByText("10 with 5xx or no response")).toBeInTheDocument();
    expect(kpis.getByText("12.5%")).toBeInTheDocument();
    expect(kpis.getByText("30 client errors, not counted as errors")).toBeInTheDocument();
    expect(kpis.getByText("6.1 ms")).toBeInTheDocument();
    expect(kpis.getByText("Estimate; true value between 5.0 ms and 7.5 ms")).toBeInTheDocument();
    const calls = vi.mocked(api.getEnvironmentMetrics).mock.calls;
    const overall = calls.find((c) => !c[1]?.group_by)![1]!;
    const byRoute = calls.find((c) => c[1]?.group_by === "route")![1]!;
    expect(calls[0][0]).toBe(ENV_ID);
    expect(Date.parse(overall.to!) - Date.parse(overall.from!)).toBe(3_600_000);
    expect(byRoute.from).toBe(overall.from);
    expect(byRoute.to).toBe(overall.to);
    expect(screen.getByText(/· 1 min buckets$/)).toBeInTheDocument();
  });

  it("shows 'Not enough data' instead of 0 when percentiles are null", async () => {
    mockMetrics(metrics({ totals: totals({ requests: 40, latency: { p50: NO_DATA, p95: NO_DATA, p99: NO_DATA } }) }));
    renderWithWorkspace(<AnalyticsView />);
    const kpis = within(await screen.findByRole("list", { name: "Totals for the time range" }));
    expect(await kpis.findAllByText("Not enough data (n < 100)")).toHaveLength(3);
    expect(kpis.queryByText("0 ms")).toBeNull();
  });

  it("offers every chart as an accessible table", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<AnalyticsView />);
    const panel = (await screen.findByRole("heading", { name: "Requests over time" })).closest("section")!;
    expect(await within(panel).findByText("240 requests in total; peak 140 in the bucket starting 09:58 UTC.")).toBeInTheDocument();
    await user.click(within(panel).getByRole("button", { name: "View as table" }));
    const table = within(within(panel).getByRole("table", { name: "Requests per bucket by status (counts)" }));
    expect(table.getByText("2026-12-06 09:58:00 UTC")).toBeInTheDocument();
    expect(table.getByText("116")).toBeInTheDocument();

    const latency = screen.getByRole("heading", { name: "Latency percentiles" }).closest("section")!;
    await user.click(within(latency).getByRole("button", { name: "View as table" }));
    const latencyTable = within(within(latency).getByRole("table", { name: "Latency percentiles per bucket (milliseconds)" }));
    expect(latencyTable.getByText("6.0 ms")).toBeInTheDocument();
    expect(latencyTable.getAllByText("Not enough data (n < 100)")).toHaveLength(3);

    const classes = screen.getByRole("heading", { name: "Status classes" }).closest("section")!;
    await user.click(within(classes).getByRole("button", { name: "View as table" }));
    const classTable = within(within(classes).getByRole("table", { name: "Requests by status class" }));
    expect(classTable.getByText("4xx client error").closest("tr")).toHaveTextContent("3012.5%");
    expect(classTable.getByText("No response").closest("tr")).toHaveTextContent("20.8%");
  });

  it("lists the route breakdown with literal paths and links to the inspector", async () => {
    const { container } = renderWithWorkspace(<AnalyticsView />);
    const table = within(await screen.findByRole("table", { name: "Traffic by route in Staging" }));
    expect(table.getByRole("link", { name: "orders" })).toHaveAttribute("href", `/requests?route_id=${ROUTE_ID}`);
    expect(table.getByText("/v1/<img src=x onerror=alert(1)>")).toBeInTheDocument();
    expect(table.getByText("(deleted)")).toBeInTheDocument();
    expect(table.getByText("Not enough data (n < 100)")).toBeInTheDocument();
    expect(container.querySelector("img")).toBeNull();
  });

  it("shows the no-traffic empty state (E2E-06)", async () => {
    mockMetrics(
      metrics({ totals: emptyTotals, series: [{ status_class: null, points: [point("2026-12-06T09:58:00Z", 0)] }] }),
      metrics({ group_by: "route", series: [], groups: [], totals: emptyTotals }),
    );
    renderWithWorkspace(<AnalyticsView />);
    expect(await screen.findByText("No traffic in this time range.")).toBeInTheDocument();
    expect(screen.getAllByText("No traffic in this time range")).toHaveLength(3);
    expect(screen.getByText("No route had traffic in this time range.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "View as table" })).toBeNull();
    const kpis = within(screen.getByRole("list", { name: "Totals for the time range" }));
    expect(kpis.getByText("0")).toBeInTheDocument();
    expect(kpis.getAllByText("—").length).toBeGreaterThan(0);
  });

  it("requests a new window when the range changes", async () => {
    const user = userEvent.setup();
    const spy = vi.mocked(api.getEnvironmentMetrics);
    renderWithWorkspace(<AnalyticsView />);
    await screen.findByRole("list", { name: "Totals for the time range" });
    await user.selectOptions(screen.getByLabelText("Time range"), "7d");
    await waitFor(() => {
      const last = spy.mock.calls[spy.mock.calls.length - 1][1]!;
      expect(Date.parse(last.to!) - Date.parse(last.from!)).toBe(7 * 86_400_000);
    });
  });

  it("shows API errors and the telemetry warning", async () => {
    vi.mocked(api.getEnvironmentMetrics).mockRejectedValue(
      new ApiError({ status: 422, code: "too_many_points", message: "Too many points.", requestId: "req-1" }),
    );
    renderWithWorkspace(<AnalyticsView />);
    expect(await screen.findByText("Could not load metrics")).toBeInTheDocument();
    expect(screen.getByText("Too many points.")).toBeInTheDocument();
  });

  it("says when telemetry is unavailable", async () => {
    vi.mocked(api.getEnvironmentMetrics).mockResolvedValue(
      metricsResponse(metrics(), { status: "unavailable", last_write_at: null, loss_detected: false }),
    );
    renderWithWorkspace(<AnalyticsView />);
    expect(await screen.findByText("Telemetry is not reporting")).toBeInTheDocument();
  });
});
