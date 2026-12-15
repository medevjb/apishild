// @vitest-environment jsdom
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { consumer, ENV_ID, page, renderWithWorkspace } from "@/test/harness";

import { ConsumersView } from "./consumers-view";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

beforeEach(() => {
  vi.spyOn(api, "listConsumers").mockResolvedValue(page([consumer()]));
});

describe("ConsumersView", () => {
  it("lists consumers with a link to the detail page", async () => {
    renderWithWorkspace(<ConsumersView />);
    expect(screen.getByRole("heading", { level: 1, name: "Consumers" })).toBeInTheDocument();
    const table = within(await screen.findByRole("table", { name: "Consumers in Staging" }));
    expect(table.getByRole("link", { name: "mobile-app" })).toHaveAttribute(
      "href",
      "/consumers/0193a6b2-0000-7000-8000-0000000c0001",
    );
  });

  it("searches by name through the API", async () => {
    const user = userEvent.setup();
    const list = vi.spyOn(api, "listConsumers").mockResolvedValue(page([consumer()]));
    renderWithWorkspace(<ConsumersView />);
    await screen.findByRole("table");
    await user.type(screen.getByRole("searchbox", { name: "Search consumers" }), "mob");
    await waitFor(() =>
      expect(list).toHaveBeenLastCalledWith(ENV_ID, { limit: 25, cursor: undefined, q: "mob" }, expect.anything()),
    );
  });

  it("creates a consumer", async () => {
    const user = userEvent.setup();
    const create = vi.spyOn(api, "createConsumer").mockResolvedValue({ data: consumer({ id: "c2", name: "partner" }) });
    renderWithWorkspace(<ConsumersView />);
    await screen.findByRole("table");
    await user.click(screen.getByRole("button", { name: "New consumer" }));
    const sheet = await screen.findByRole("dialog", { name: "New consumer" });
    await user.type(within(sheet).getByLabelText("Name"), "partner");
    await user.click(within(sheet).getByRole("button", { name: "Create consumer" }));
    await waitFor(() => expect(create).toHaveBeenCalledWith(ENV_ID, { name: "partner", description: null }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  });

  it("maps a 422 duplicate name onto the name field", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "createConsumer").mockRejectedValue(
      new ApiError({ status: 422, code: "validation_failed", message: "Invalid.", fields: { name: ["The name has already been taken."] } }),
    );
    renderWithWorkspace(<ConsumersView />);
    await screen.findByRole("table");
    await user.click(screen.getByRole("button", { name: "New consumer" }));
    const sheet = await screen.findByRole("dialog", { name: "New consumer" });
    await user.type(within(sheet).getByLabelText("Name"), "mobile-app");
    await user.click(within(sheet).getByRole("button", { name: "Create consumer" }));
    expect(await within(sheet).findByText("The name has already been taken.")).toBeInTheDocument();
    expect(within(sheet).getByLabelText("Name")).toHaveAttribute("aria-invalid", "true");
  });

  it("handles a 409 stale version on edit with a reload", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "updateConsumer").mockRejectedValue(
      new ApiError({ status: 409, code: "stale_version", message: "Stale.", details: { current_version: 4 } }),
    );
    const get = vi.spyOn(api, "getConsumer").mockResolvedValue({ data: consumer({ name: "renamed", version: 4 }) });
    renderWithWorkspace(<ConsumersView />);
    const table = within(await screen.findByRole("table"));
    await user.click(table.getByRole("button", { name: "Actions for mobile-app" }));
    await user.click(await screen.findByRole("menuitem", { name: "Edit" }));
    const sheet = await screen.findByRole("dialog", { name: "Edit consumer mobile-app" });
    await user.click(within(sheet).getByRole("button", { name: "Save changes" }));
    expect(await within(sheet).findByText("This consumer was changed by someone else.")).toBeInTheDocument();
    expect(within(sheet).getByText(/now at version 4; you edited version 3/)).toBeInTheDocument();
    await user.click(within(sheet).getByRole("button", { name: "Reload latest" }));
    await waitFor(() => expect(get).toHaveBeenCalled());
    expect(await within(sheet).findByDisplayValue("renamed")).toBeInTheDocument();
  });

  it("hides mutating controls from viewers", async () => {
    renderWithWorkspace(<ConsumersView />, { role: "viewer" });
    await screen.findByRole("table");
    expect(screen.queryByRole("button", { name: "New consumer" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Actions for/ })).not.toBeInTheDocument();
  });

  it("shows the empty state with the next action", async () => {
    vi.spyOn(api, "listConsumers").mockResolvedValue(page([]));
    renderWithWorkspace(<ConsumersView />);
    expect(await screen.findByText("No consumers yet.")).toBeInTheDocument();
    expect(screen.getAllByRole("button", { name: "New consumer" })).toHaveLength(2);
  });
});
