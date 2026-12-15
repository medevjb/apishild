// @vitest-environment jsdom
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { ENV_ID, ORG_ID, renderWithWorkspace } from "@/test/harness";
import { REQUEST_ID, auditLog, auditSummary } from "@/test/telemetry-fixtures";

import { AuditView } from "./audit-view";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

const cursorMeta = (next: string | null = null) => ({ limit: 50, next_cursor: next, prev_cursor: null });
const member = {
  id: "m1",
  organization_id: ORG_ID,
  role: "admin" as const,
  user: { id: "0193a6b2-0000-7000-8000-0000000u0002".replace("u", "a"), name: "Grace", email: "grace@example.com" },
  version: 1,
  created_at: "2026-12-01T00:00:00Z",
  updated_at: "2026-12-01T00:00:00Z",
};

beforeEach(() => {
  vi.spyOn(api, "listAuditLogs").mockResolvedValue({ data: [auditSummary()], meta: cursorMeta() });
  vi.spyOn(api, "getAuditLog").mockResolvedValue({ data: auditLog() });
  vi.spyOn(api, "listMemberships").mockResolvedValue({ data: [member], meta: cursorMeta() });
});

const lastQuery = () => {
  const calls = vi.mocked(api.listAuditLogs).mock.calls;
  return calls[calls.length - 1][1]!;
};

describe("AuditView", () => {
  it.each(["editor", "viewer"] as const)("shows a no-permission state to %s and makes no request", (role) => {
    renderWithWorkspace(<AuditView />, { role });
    expect(screen.getByText("You don't have permission")).toBeInTheDocument();
    expect(screen.getByText(/Only owners and admins can read the audit log/)).toBeInTheDocument();
    expect(api.listAuditLogs).not.toHaveBeenCalled();
  });

  it("lists the organization's audit log for owners, newest first, without a window", async () => {
    renderWithWorkspace(<AuditView />, { role: "owner" });
    const table = within(await screen.findByRole("table", { name: "Audit log for Acme" }));
    expect(table.getByText("route.updated")).toBeInTheDocument();
    expect(table.getByText("Ada")).toBeInTheDocument();
    expect(table.getByText("Staging")).toBeInTheDocument();
    expect(api.listAuditLogs).toHaveBeenCalledWith(ORG_ID, { limit: 50 }, expect.anything());
  });

  it("filters by actor, action, resource, environment and time", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<AuditView />, { role: "admin" });
    await screen.findByRole("table");
    await user.selectOptions(screen.getByLabelText("Actor"), member.user.id);
    await user.type(screen.getByLabelText("Action"), "route.created,route.deleted");
    await user.type(screen.getByLabelText("Resource type"), "route");
    await user.selectOptions(screen.getByLabelText("Environment"), ENV_ID);
    await user.selectOptions(screen.getByLabelText("Time range"), "7d");
    await waitFor(() =>
      expect(lastQuery()).toMatchObject({
        actor_user_id: member.user.id,
        action: "route.created,route.deleted",
        resource_type: "route",
        environment_id: ENV_ID,
      }),
    );
    const query = lastQuery();
    expect(Date.parse(query.to!) - Date.parse(query.from!)).toBe(7 * 86_400_000);
    await user.selectOptions(screen.getByLabelText("Actor"), "system");
    await waitFor(() => expect(lastQuery()).toMatchObject({ actor_type: "system" }));
    expect(lastQuery().actor_user_id).toBeUndefined();
  });

  it("flags a malformed action and does not send it", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<AuditView />, { role: "owner" });
    await screen.findByRole("table");
    await user.type(screen.getByLabelText("Action"), "Route Created");
    expect(await screen.findByText(/Use exact action names/)).toBeInTheDocument();
    await new Promise((resolve) => setTimeout(resolve, 300));
    expect(lastQuery().action).toBeUndefined();
  });

  it("pages with the cursor", async () => {
    const user = userEvent.setup();
    vi.mocked(api.listAuditLogs).mockResolvedValue({ data: [auditSummary()], meta: cursorMeta("c2") });
    renderWithWorkspace(<AuditView />, { role: "owner" });
    await screen.findByRole("table");
    await user.click(screen.getByRole("button", { name: /Next/ }));
    await waitFor(() => expect(lastQuery()).toEqual({ limit: 50, cursor: "c2" }));
  });

  it("opens a drawer with the redacted before/after as a structured diff", async () => {
    const user = userEvent.setup();
    vi.mocked(api.getAuditLog).mockResolvedValue({
      data: auditLog({ user_agent: "<img src=x onerror=alert(1)>\r\nUA", after: { name: "<script>alert(1)</script>", methods: ["GET"], priority: 0, auth: "none" } }),
    });
    vi.mocked(api.listAuditLogs).mockResolvedValue({
      data: [auditSummary({ user_agent: "<img src=x onerror=alert(1)>\r\nUA" })],
      meta: cursorMeta(),
    });
    renderWithWorkspace(<AuditView />, { role: "owner" });
    await screen.findByRole("table");
    await user.click(screen.getAllByRole("button", { name: /View audit entry route\.updated/ })[0]);
    const sheet = await screen.findByRole("dialog");
    expect(within(sheet).getByText(REQUEST_ID)).toBeInTheDocument();
    expect(within(sheet).getByRole("button", { name: "Copy request ID" })).toBeInTheDocument();
    expect(within(sheet).getByText("192.0.2.10")).toBeInTheDocument();
    expect(within(sheet).getByText("<img src=x onerror=alert(1)>\\r\\nUA")).toBeInTheDocument();
    const diff = within(await within(sheet).findByRole("table", { name: /Field changes/ }));
    expect(diff.getByText("<script>alert(1)</script>")).toBeInTheDocument();
    expect(diff.getByText("Changed:")).toBeInTheDocument();
    expect(diff.getByText("Added:")).toBeInTheDocument();
    expect(diff.getByText("Removed:")).toBeInTheDocument();
    expect(diff.queryByText("priority")).toBeNull();
    await user.click(within(sheet).getByLabelText("Show unchanged fields"));
    expect(diff.getByText("priority")).toBeInTheDocument();
    expect(document.body.querySelector("img")).toBeNull();
    expect(api.getAuditLog).toHaveBeenCalledWith(auditSummary().id, expect.anything());
  });

  it("reflects a server 403 as the no-permission state", async () => {
    vi.mocked(api.listAuditLogs).mockRejectedValue(new ApiError({ status: 403, code: "forbidden", message: "Owners and admins only." }));
    renderWithWorkspace(<AuditView />, { role: "admin" });
    expect(await screen.findByText("You don't have permission")).toBeInTheDocument();
    expect(screen.getByText(/Owners and admins only\./)).toBeInTheDocument();
  });

  it("shows empty states", async () => {
    const user = userEvent.setup();
    vi.mocked(api.listAuditLogs).mockResolvedValue({ data: [], meta: cursorMeta() });
    renderWithWorkspace(<AuditView />, { role: "owner" });
    expect(await screen.findByText("No audit entries yet.")).toBeInTheDocument();
    await user.type(screen.getByLabelText("Resource type"), "route");
    expect(await screen.findByText("No audit entries match these filters.")).toBeInTheDocument();
  });
});
