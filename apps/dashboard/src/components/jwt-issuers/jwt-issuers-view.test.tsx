// @vitest-environment jsdom
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { issuer, page, renderWithWorkspace, route } from "@/test/harness";

import { JwtIssuersView } from "./jwt-issuers-view";

const nav = vi.hoisted(() => ({ push: vi.fn() }));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
}));

beforeEach(() => {
  nav.push.mockReset();
  vi.spyOn(api, "listJwtIssuers").mockResolvedValue(
    page([issuer(), issuer({ id: "j2", name: "Broken", jwks_last_error: "tls_failed", issuer: "https://broken.example.com/" })]),
  );
  vi.spyOn(api, "listRoutes").mockResolvedValue(page([route({ name: "orders-jwt", auth: "jwt", jwt_issuer_id: issuer().id })]));
});

describe("JwtIssuersView", () => {
  it("lists issuers with key counts and fetch failures as text", async () => {
    renderWithWorkspace(<JwtIssuersView />);
    expect(screen.getByRole("heading", { level: 1, name: "JWT issuers" })).toBeInTheDocument();
    const table = within(await screen.findByRole("table", { name: "JWT issuers in Staging" }));
    expect(table.getAllByText("1 key")).toHaveLength(2);
    expect(table.getByText("Last fetch failed")).toBeInTheDocument();
    expect(table.getByText("https://idp.example.com/")).toBeInTheDocument();
  });

  it("opens the editor from New issuer", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<JwtIssuersView />);
    await screen.findByRole("table");
    await user.click(screen.getByRole("button", { name: "New issuer" }));
    expect(nav.push).toHaveBeenCalledWith("/jwt-issuers/new");
  });

  it("explains a 409 resource_in_use on delete", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "deleteJwtIssuer").mockRejectedValue(
      new ApiError({ status: 409, code: "resource_in_use", message: "In use.", details: { route_ids: [route().id] } }),
    );
    renderWithWorkspace(<JwtIssuersView />);
    const table = within(await screen.findByRole("table"));
    await user.click(table.getByRole("button", { name: "Actions for Auth0" }));
    await user.click(await screen.findByRole("menuitem", { name: "Delete" }));
    const dialog = await screen.findByRole("alertdialog", { name: "Delete issuer Auth0?" });
    await user.click(within(dialog).getByRole("button", { name: "Delete issuer" }));
    expect(await within(dialog).findByRole("link", { name: "orders-jwt (/v1)" })).toBeInTheDocument();
    await waitFor(() => expect(within(dialog).getByRole("button", { name: "Delete issuer" })).toBeDisabled());
  });

  it("hides mutating controls from viewers", async () => {
    renderWithWorkspace(<JwtIssuersView />, { role: "viewer" });
    await screen.findByRole("table");
    expect(screen.queryByRole("button", { name: "New issuer" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Actions for/ })).not.toBeInTheDocument();
  });
});
