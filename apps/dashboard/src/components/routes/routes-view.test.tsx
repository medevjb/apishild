// @vitest-environment jsdom
import { screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { api } from "@/lib/api/endpoints";
import { corsPolicy, issuer, page, rateLimitPolicy, renderWithWorkspace, route, service } from "@/test/harness";

import { RoutesView } from "./routes-view";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));

beforeEach(() => {
  vi.spyOn(api, "listServices").mockResolvedValue(page([service()]));
  vi.spyOn(api, "listPolicies").mockResolvedValue(page([rateLimitPolicy(), corsPolicy()]));
  vi.spyOn(api, "listJwtIssuers").mockResolvedValue(page([issuer()]));
  vi.spyOn(api, "listRoutes").mockResolvedValue(
    page([
      route({
        id: "r1",
        name: "secured",
        auth: "jwt",
        jwt_issuer_id: issuer().id,
        policy_ids: [rateLimitPolicy().id, corsPolicy().id],
        methods: ["GET", "OPTIONS"],
        retries: { num_retries: 2, per_try_timeout_ms: 1000 },
      }),
      route({ id: "r2", name: "open", path: "/public" }),
    ]),
  );
});

describe("RoutesView security column", () => {
  it("shows auth, policy and retry badges as text", async () => {
    renderWithWorkspace(<RoutesView />);
    const table = within(await screen.findByRole("table", { name: "Routes in Staging" }));
    const [, securedRow, openRow] = table.getAllByRole("row");
    expect(await within(securedRow).findByText("Rate limit")).toBeInTheDocument();
    expect(within(securedRow).getByText("JWT")).toBeInTheDocument();
    expect(within(securedRow).getByText(", issuer Auth0")).toBeInTheDocument();
    expect(within(securedRow).getByText("CORS")).toBeInTheDocument();
    expect(within(securedRow).getByText("2 retries")).toBeInTheDocument();
    expect(within(openRow).getByText("No auth")).toBeInTheDocument();
  });

  it("links to the OpenAPI import for editors only (docs/API.md §15.7)", async () => {
    const { unmount } = renderWithWorkspace(<RoutesView />, { role: "editor" });
    await screen.findByRole("table", { name: "Routes in Staging" });
    expect(screen.getByRole("link", { name: "Import OpenAPI" })).toHaveAttribute("href", "/routes/import");
    unmount();
    renderWithWorkspace(<RoutesView />, { role: "viewer" });
    await screen.findByRole("table", { name: "Routes in Staging" });
    expect(screen.queryByRole("link", { name: "Import OpenAPI" })).toBeNull();
  });
});
