// @vitest-environment jsdom
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { consumer, ENV_ID, page, renderWithWorkspace, route } from "@/test/harness";
import { CONSUMER_ID, REQUEST_ID, logPage, requestLog } from "@/test/telemetry-fixtures";

import { RequestInspectorView } from "./request-inspector-view";

let searchParams = new URLSearchParams();
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useSearchParams: () => searchParams,
}));

const HOSTILE_PATH = '/v1/<img src=x onerror="alert(1)">\r\n\u001b[31mjavascript:alert(1)';

beforeEach(() => {
  searchParams = new URLSearchParams();
  vi.spyOn(api, "listRequestLogs").mockResolvedValue(logPage([requestLog()]));
  vi.spyOn(api, "getRequestLog").mockImplementation(async (id) => ({ data: requestLog({ id }) }));
  vi.spyOn(api, "listRoutes").mockResolvedValue(page([route()]));
  vi.spyOn(api, "listConsumers").mockResolvedValue(page([consumer({ id: CONSUMER_ID, name: "mobile-app" })]));
});

const lastQuery = () => {
  const calls = vi.mocked(api.listRequestLogs).mock.calls;
  return calls[calls.length - 1][1]!;
};

describe("RequestInspectorView", () => {
  it("lists request logs of the environment for the last 24 hours", async () => {
    renderWithWorkspace(<RequestInspectorView />, { role: "viewer" });
    const table = within(await screen.findByRole("table", { name: "Request logs for Staging" }));
    expect(table.getByText("/v1/items")).toBeInTheDocument();
    expect(table.getByText("200")).toBeInTheDocument();
    expect(table.getByText("3.3 ms")).toBeInTheDocument();
    const query = lastQuery();
    expect(api.listRequestLogs).toHaveBeenCalledWith(ENV_ID, expect.anything(), expect.anything());
    expect(query.limit).toBe(50);
    expect(Date.parse(query.to!) - Date.parse(query.from!)).toBe(24 * 3_600_000);
  });

  it("builds the query from the filters", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<RequestInspectorView />);
    await screen.findByRole("table");
    await user.selectOptions(screen.getByLabelText("Status class"), "5xx");
    await user.selectOptions(screen.getByLabelText("Method"), "POST");
    await user.selectOptions(screen.getByLabelText("Route"), route().id);
    await user.selectOptions(screen.getByLabelText("Consumer"), CONSUMER_ID);
    await user.type(screen.getByLabelText("Min duration (ms)"), "250");
    await user.type(screen.getByLabelText("Exact status"), "503");
    await user.selectOptions(screen.getByLabelText("Time range"), "1h");
    await waitFor(() =>
      expect(lastQuery()).toMatchObject({
        status_class: "5xx",
        method: "POST",
        route_id: route().id,
        consumer_id: CONSUMER_ID,
        min_duration_ms: 250,
        status: 503,
      }),
    );
    const query = lastQuery();
    expect(Date.parse(query.to!) - Date.parse(query.from!)).toBe(3_600_000);
  });

  it("collapses the filters behind a disclosure that counts active filters (narrow widths)", async () => {
    searchParams = new URLSearchParams({ status_class: "5xx", method: "POST" });
    const user = userEvent.setup();
    renderWithWorkspace(<RequestInspectorView />);
    await screen.findByRole("table");
    const toggle = screen.getByRole("button", { name: "Filters (2 active)" });
    const fields = document.getElementById(toggle.getAttribute("aria-controls")!)!;
    expect(fields).toContainElement(screen.getByLabelText("Status class"));
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(fields).toHaveClass("hidden", "sm:grid");

    toggle.focus();
    await user.keyboard("{Enter}");
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    expect(fields).not.toHaveClass("hidden");

    await user.selectOptions(screen.getByLabelText("Method"), "");
    expect(screen.getByRole("button", { name: "Filters (1 active)" })).toBe(toggle);
    await user.click(toggle);
    expect(toggle).toHaveAttribute("aria-expanded", "false");
  });

  it("validates the request ID and does not send a malformed one", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<RequestInspectorView />);
    await screen.findByRole("table");
    const input = screen.getByLabelText("Request ID");
    await user.type(input, "abc");
    expect(await screen.findByText(/A request ID is a UUID/)).toBeInTheDocument();
    expect(input).toHaveAttribute("aria-invalid", "true");
    await new Promise((resolve) => setTimeout(resolve, 300));
    expect(lastQuery().request_id).toBeUndefined();
    await user.clear(input);
    await user.type(input, REQUEST_ID);
    await waitFor(() => expect(lastQuery().request_id).toBe(REQUEST_ID));
  });

  it("starts from URL filters (links from Analytics and Overview)", async () => {
    searchParams = new URLSearchParams({ request_id: REQUEST_ID, status_class: "4xx" });
    renderWithWorkspace(<RequestInspectorView />);
    await screen.findByRole("table");
    expect(lastQuery()).toMatchObject({ request_id: REQUEST_ID, status_class: "4xx" });
    expect(screen.getByLabelText("Request ID")).toHaveValue(REQUEST_ID);
  });

  it("pages with the cursor and keeps the same window", async () => {
    const user = userEvent.setup();
    vi.mocked(api.listRequestLogs).mockResolvedValue(logPage([requestLog()], { next_cursor: "next-1" }));
    renderWithWorkspace(<RequestInspectorView />);
    await screen.findByRole("table");
    const first = lastQuery();
    await user.click(screen.getByRole("button", { name: /Next/ }));
    await waitFor(() => expect(lastQuery().cursor).toBe("next-1"));
    expect(lastQuery().from).toBe(first.from);
    expect(lastQuery().to).toBe(first.to);
  });

  it("opens the detail drawer with safe fields and a request ID copy button", async () => {
    const user = userEvent.setup();
    const row = requestLog({ consumer_id: CONSUMER_ID, has_query: true, response_flags: ["UF"], upstream_attempts: null });
    vi.mocked(api.listRequestLogs).mockResolvedValue(logPage([row]));
    vi.mocked(api.getRequestLog).mockResolvedValue({ data: row });
    renderWithWorkspace(<RequestInspectorView />);
    await screen.findByRole("table");
    await user.click(screen.getAllByRole("button", { name: `View request ${REQUEST_ID}` })[0]);
    const sheet = await screen.findByRole("dialog");
    expect(within(sheet).getByText(REQUEST_ID)).toBeInTheDocument();
    expect(within(sheet).getByRole("button", { name: "Copy request ID" })).toBeInTheDocument();
    expect(within(sheet).getByText("Present (never stored)")).toBeInTheDocument();
    expect(within(sheet).getByText("mobile-app")).toBeInTheDocument();
    expect(within(sheet).getByText("UF")).toBeInTheDocument();
    expect(within(sheet).getByText("Did not reach an upstream")).toBeInTheDocument();
    expect(within(sheet).getByText(/bodies, query strings, client IP addresses/i)).toBeInTheDocument();
    await waitFor(() => expect(api.getRequestLog).toHaveBeenCalledWith(requestLog().id, expect.anything()));
  });

  it("renders hostile paths, user agents and JWT subjects as inert literal text (TEL-04, FE-03)", async () => {
    const user = userEvent.setup();
    const alertSpy = vi.fn();
    window.alert = alertSpy;
    const hostile = requestLog({
      path: HOSTILE_PATH,
      user_agent: "<script>alert(2)</script>\r\nX-Evil: 1",
      jwt_sub: "javascript:alert(3)",
      response_code_details: "<b>bold</b>",
    });
    vi.mocked(api.listRequestLogs).mockResolvedValue(logPage([hostile]));
    vi.mocked(api.getRequestLog).mockResolvedValue({ data: hostile });
    const { container } = renderWithWorkspace(<RequestInspectorView />);
    await screen.findByRole("table");
    const escaped = '/v1/<img src=x onerror="alert(1)">\\r\\n\\x1b[31mjavascript:alert(1)';
    expect(screen.getAllByText(escaped).length).toBeGreaterThan(0);
    await user.click(screen.getAllByRole("button", { name: `View request ${REQUEST_ID}` })[0]);
    const sheet = await screen.findByRole("dialog");
    expect(within(sheet).getByText("<script>alert(2)</script>\\r\\nX-Evil: 1")).toBeInTheDocument();
    expect(within(sheet).getByText("<b>bold</b>")).toBeInTheDocument();
    for (const root of [container, document.body]) {
      expect(root.querySelector("img, script:not([src]), b")).toBeNull();
      for (const a of root.querySelectorAll("a")) expect(a.getAttribute("href") ?? "").not.toMatch(/^javascript:/i);
    }
    expect(alertSpy).not.toHaveBeenCalled();
  });

  it("shows the empty state for no traffic and for filters with no match", async () => {
    const user = userEvent.setup();
    vi.mocked(api.listRequestLogs).mockResolvedValue(logPage([]));
    renderWithWorkspace(<RequestInspectorView />);
    expect(await screen.findByText("No requests in this time range.")).toBeInTheDocument();
    expect(screen.getByText(/staging\.shop\.acme\.localhost:8080/)).toBeInTheDocument();
    await user.selectOptions(screen.getByLabelText("Method"), "DELETE");
    expect(await screen.findByText("No requests match these filters.")).toBeInTheDocument();
    await user.click(screen.getAllByRole("button", { name: "Clear filters" })[0]);
    expect(screen.getByLabelText("Method")).toHaveValue("");
  });

  it("warns when telemetry dropped entries in the window", async () => {
    vi.mocked(api.listRequestLogs).mockResolvedValue(
      logPage([requestLog()], { telemetry: { status: "degraded", last_write_at: "2026-12-06T10:00:00Z", loss_detected: true } }),
    );
    renderWithWorkspace(<RequestInspectorView />);
    expect(await screen.findByText("Logs and metrics for this window may be incomplete")).toBeInTheDocument();
  });

  it("shows API errors with the request ID and a retry", async () => {
    vi.mocked(api.listRequestLogs).mockRejectedValue(
      new ApiError({ status: 422, code: "invalid_time_range", message: "The window is too long.", requestId: "req-9" }),
    );
    renderWithWorkspace(<RequestInspectorView />);
    expect(await screen.findByText("Could not load request logs")).toBeInTheDocument();
    expect(screen.getByText("The window is too long.")).toBeInTheDocument();
    expect(screen.getByText("req-9")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Retry" })).toBeInTheDocument();
  });
});
