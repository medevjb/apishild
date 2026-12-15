// @vitest-environment jsdom
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { corsPolicy, ENV_ID, ipPolicy, page, rateLimitPolicy, renderWithWorkspace, route, webhookPolicy } from "@/test/harness";

import { PoliciesView } from "./policies-view";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

beforeEach(() => {
  vi.spyOn(api, "listPolicies").mockResolvedValue(
    page([rateLimitPolicy({ route_count: 2 }), ipPolicy({ config: { allow: ["10.0.0.0/8"], deny: ["10.1.0.0/16"] } }), corsPolicy()]),
  );
  vi.spyOn(api, "listRoutes").mockResolvedValue(page([route({ name: "orders-read", policy_ids: [rateLimitPolicy().id] })]));
});

describe("PoliciesView", () => {
  it("lists policies with type and settings as text", async () => {
    renderWithWorkspace(<PoliciesView />);
    expect(screen.getByRole("heading", { level: 1, name: "Policies" })).toBeInTheDocument();
    const table = within(await screen.findByRole("table", { name: "Policies in Staging" }));
    expect(table.getByText("100 requests / minute per consumer")).toBeInTheDocument();
    expect(table.getByText("allow 1, deny 1 CIDRs")).toBeInTheDocument();
    expect(table.getByText("1 origin, GET POST")).toBeInTheDocument();
    expect(table.getByText("IP allow/deny")).toBeInTheDocument();
    expect(table.getAllByText("Not attached")).toHaveLength(2);
  });

  it("shows active signing secrets of signed-webhook policies and warns at zero", async () => {
    vi.spyOn(api, "listPolicies").mockResolvedValue(
      page([
        webhookPolicy({ active_secret_count: 2 }),
        webhookPolicy({ id: "p-wh-2", name: "stripe-hooks", active_secret_count: 0, config: { provider: "stripe", tolerance_seconds: 300, max_body_bytes: 1024 } }),
      ]),
    );
    renderWithWorkspace(<PoliciesView />);
    const table = within(await screen.findByRole("table", { name: "Policies in Staging" }));
    expect(table.getAllByText("Signed webhooks")).toHaveLength(2);
    expect(table.getByText("GitHub, no replay protection, body up to 1 MiB")).toBeInTheDocument();
    expect(table.getByText("2 active signing secrets")).toBeInTheDocument();
    expect(table.getByTestId("policy-no-secret-warning")).toHaveTextContent(
      "No active signing secret: every delivery to attached routes is rejected.",
    );
  });

  it("filters by type through the API", async () => {
    const user = userEvent.setup();
    const list = vi.spyOn(api, "listPolicies");
    renderWithWorkspace(<PoliciesView />);
    await screen.findByRole("table");
    await user.selectOptions(screen.getByLabelText("Type"), "cors");
    await waitFor(() =>
      expect(list).toHaveBeenLastCalledWith(ENV_ID, { limit: 25, cursor: undefined, q: undefined, type: "cors" }, expect.anything()),
    );
  });

  it("explains a 409 resource_in_use on delete with the routes that use the policy", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "deletePolicy").mockRejectedValue(
      new ApiError({ status: 409, code: "resource_in_use", message: "In use.", details: { route_ids: [route().id] } }),
    );
    renderWithWorkspace(<PoliciesView />);
    const table = within(await screen.findByRole("table"));
    await user.click(table.getByRole("button", { name: "Actions for per-consumer" }));
    await user.click(await screen.findByRole("menuitem", { name: "Delete" }));
    const dialog = await screen.findByRole("alertdialog", { name: "Delete policy per-consumer?" });
    await user.click(within(dialog).getByRole("button", { name: "Delete policy" }));
    expect(await within(dialog).findByText("This policy is still attached to routes.")).toBeInTheDocument();
    expect(await within(dialog).findByRole("link", { name: "orders-read (/v1)" })).toBeInTheDocument();
    expect(within(dialog).getByRole("button", { name: "Delete policy" })).toBeDisabled();
  });

  it("deletes after confirmation", async () => {
    const user = userEvent.setup();
    const remove = vi.spyOn(api, "deletePolicy").mockResolvedValue(undefined);
    renderWithWorkspace(<PoliciesView />);
    const table = within(await screen.findByRole("table"));
    await user.click(table.getByRole("button", { name: "Actions for web-app" }));
    await user.click(await screen.findByRole("menuitem", { name: "Delete" }));
    const dialog = await screen.findByRole("alertdialog", { name: "Delete policy web-app?" });
    await user.click(within(dialog).getByRole("button", { name: "Delete policy" }));
    await waitFor(() => expect(remove).toHaveBeenCalledWith(corsPolicy().id));
  });

  it("hides mutating controls from viewers", async () => {
    renderWithWorkspace(<PoliciesView />, { role: "viewer" });
    await screen.findByRole("table");
    expect(screen.queryByRole("button", { name: "New policy" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Actions for/ })).not.toBeInTheDocument();
  });
});
