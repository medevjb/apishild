// @vitest-environment jsdom
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { corsPolicy, ENV_ID, ipPolicy, page, rateLimitPolicy, renderWithWorkspace, route } from "@/test/harness";

import { PolicyEditor } from "./policy-editor";

const nav = vi.hoisted(() => ({ params: {} as Record<string, string>, search: "", push: vi.fn() }));
vi.mock("next/navigation", () => ({
  useParams: () => nav.params,
  useSearchParams: () => new URLSearchParams(nav.search),
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
}));

beforeEach(() => {
  nav.params = {};
  nav.search = "";
  nav.push.mockReset();
  vi.spyOn(api, "listRoutes").mockResolvedValue(page([]));
});

describe("PolicyEditor: create", () => {
  it("creates a rate limit policy", async () => {
    const user = userEvent.setup();
    const create = vi.spyOn(api, "createPolicy").mockResolvedValue({ data: rateLimitPolicy({ name: "burst" }) });
    renderWithWorkspace(<PolicyEditor mode="create" />);
    expect(screen.getByRole("heading", { level: 1, name: "New policy" })).toBeInTheDocument();
    await user.type(screen.getByLabelText("Name"), "burst");
    await user.clear(screen.getByLabelText("Requests"));
    await user.type(screen.getByLabelText("Requests"), "20");
    await user.clear(screen.getByLabelText("Window (seconds)"));
    await user.type(screen.getByLabelText("Window (seconds)"), "1");
    await user.click(screen.getByLabelText(/^Client IP/));
    expect(screen.getByText("Allows 20 requests per second per client IP.")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    await waitFor(() =>
      expect(create).toHaveBeenCalledWith(ENV_ID, {
        type: "rate_limit",
        name: "burst",
        description: null,
        config: { requests: 20, window_seconds: 1, key_by: "ip" },
      }),
    );
    expect(nav.push).toHaveBeenCalledWith("/policies");
  });

  it("explains that per-consumer limits need authenticated routes", () => {
    renderWithWorkspace(<PolicyEditor mode="create" />);
    expect(screen.getAllByText(/needs routes with API key or JWT/).length).toBeGreaterThan(0);
    expect(screen.getByText(/twice the limit/)).toBeInTheDocument();
  });

  it("shows the server's canonical CIDR forms inline and applies them", async () => {
    const user = userEvent.setup();
    nav.search = "type=ip";
    const create = vi
      .spyOn(api, "createPolicy")
      .mockRejectedValueOnce(
        new ApiError({
          status: 422,
          code: "cidr_not_canonical",
          message: "CIDR entries must be canonical.",
          fields: { "config.allow.1": ["Not canonical."] },
          details: { entries: [{ field: "config.allow.1", value: "10.0.0.1/8", canonical: "10.0.0.0/8" }] },
        }),
      )
      .mockResolvedValueOnce({ data: ipPolicy() });
    renderWithWorkspace(<PolicyEditor mode="create" />);
    expect(screen.getByText(/Deny wins/)).toBeInTheDocument();
    expect(screen.getByText(/The allow list restricts/)).toBeInTheDocument();
    await user.type(screen.getByLabelText("Name"), "office");
    await user.type(screen.getByLabelText("Allow list"), "192.168.0.0/16\n10.0.0.1/8");
    await user.click(screen.getByRole("button", { name: "Create policy" }));

    expect(await screen.findByText("Line 2: 10.0.0.1/8 is not in canonical form. Use 10.0.0.0/8.")).toBeInTheDocument();
    expect(screen.getByLabelText("Allow list")).toHaveAttribute("aria-invalid", "true");
    expect(create.mock.calls[0][1]).toMatchObject({ type: "ip", config: { allow: ["192.168.0.0/16", "10.0.0.1/8"], deny: [] } });

    await user.click(screen.getByRole("button", { name: "Use canonical forms" }));
    expect(screen.getByLabelText("Allow list")).toHaveValue("192.168.0.0/16\n10.0.0.0/8");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
    expect(create.mock.calls[1][1]).toMatchObject({ config: { allow: ["192.168.0.0/16", "10.0.0.0/8"] } });
  });

  it("requires at least one CIDR and a prefix length", async () => {
    const user = userEvent.setup();
    nav.search = "type=ip";
    const create = vi.spyOn(api, "createPolicy");
    renderWithWorkspace(<PolicyEditor mode="create" />);
    await user.type(screen.getByLabelText("Name"), "office");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    expect(await screen.findByText("Add at least one CIDR to the allow or deny list.")).toBeInTheDocument();
    await user.type(screen.getByLabelText("Deny list"), "203.0.113.7");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    expect(await screen.findByText(/add a prefix length/)).toBeInTheDocument();
    expect(create).not.toHaveBeenCalled();
  });

  it("rejects * with credentials for CORS and explains CORS is not authentication", async () => {
    const user = userEvent.setup();
    nav.search = "type=cors";
    const create = vi.spyOn(api, "createPolicy");
    renderWithWorkspace(<PolicyEditor mode="create" />);
    expect(screen.getByText(/CORS is not authentication/)).toBeInTheDocument();
    expect(screen.getByText(/Routes must accept OPTIONS/)).toBeInTheDocument();
    await user.type(screen.getByLabelText("Name"), "web");
    await user.type(screen.getByLabelText("Allowed origins"), "*");
    await user.click(screen.getByLabelText(/Allow credentials/));
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    expect(await screen.findByText(/cannot be combined with credentials/)).toBeInTheDocument();
    expect(create).not.toHaveBeenCalled();
  });

  it("sends a CORS policy with normalised lists", async () => {
    const user = userEvent.setup();
    nav.search = "type=cors";
    const create = vi.spyOn(api, "createPolicy").mockResolvedValue({ data: corsPolicy() });
    renderWithWorkspace(<PolicyEditor mode="create" />);
    await user.type(screen.getByLabelText("Name"), "web");
    await user.type(screen.getByLabelText("Allowed origins"), "https://app.example.com\nhttps://admin.example.com:8443");
    await user.click(screen.getByRole("checkbox", { name: "OPTIONS" }));
    await user.type(screen.getByLabelText(/Allowed request headers/), ", Authorization");
    await user.clear(screen.getByLabelText(/Preflight max age/));
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    await waitFor(() => expect(create).toHaveBeenCalled());
    expect(create.mock.calls[0][1]).toEqual({
      type: "cors",
      name: "web",
      description: null,
      config: {
        allow_origins: ["https://app.example.com", "https://admin.example.com:8443"],
        allow_methods: ["GET", "POST", "OPTIONS"],
        allow_headers: ["content-type", "authorization"],
        expose_headers: [],
        allow_credentials: false,
        max_age_seconds: null,
      },
    });
  });

  it("shows the server's 422 cors_credentials_wildcard on the origins field", async () => {
    const user = userEvent.setup();
    nav.search = "type=cors";
    vi.spyOn(api, "createPolicy").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "cors_credentials_wildcard",
        message: "Invalid.",
        fields: { "config.allow_origins": ["The * origin cannot be used with credentials."] },
      }),
    );
    renderWithWorkspace(<PolicyEditor mode="create" />);
    await user.type(screen.getByLabelText("Name"), "web");
    await user.type(screen.getByLabelText("Allowed origins"), "https://app.example.com");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    expect(await screen.findByText("The * origin cannot be used with credentials.")).toBeInTheDocument();
  });
});

describe("PolicyEditor: edit", () => {
  beforeEach(() => {
    nav.params = { policyId: rateLimitPolicy().id };
  });

  it("lists the routes that use the policy", async () => {
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: rateLimitPolicy({ route_count: 1 }) });
    vi.spyOn(api, "listRoutes").mockResolvedValue(
      page([route({ policy_ids: [rateLimitPolicy().id], auth: "api_key" }), route({ id: "r2", path: "/other" })]),
    );
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    expect(await screen.findByRole("heading", { level: 1, name: "Edit policy per-consumer" })).toBeInTheDocument();
    expect(await screen.findByRole("link", { name: "/v1" })).toHaveAttribute("href", `/routes/${route().id}`);
    expect(screen.queryByRole("link", { name: "/other" })).not.toBeInTheDocument();
  });

  it("handles a 409 stale version", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: rateLimitPolicy() });
    const update = vi
      .spyOn(api, "updatePolicy")
      .mockRejectedValue(new ApiError({ status: 409, code: "stale_version", message: "Stale.", details: { current_version: 3 } }));
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    await user.click(await screen.findByRole("button", { name: "Save changes" }));
    await waitFor(() =>
      expect(update).toHaveBeenCalledWith(rateLimitPolicy().id, {
        name: "per-consumer",
        description: null,
        config: { requests: 100, window_seconds: 60, key_by: "consumer" },
        version: 2,
      }),
    );
    expect(await screen.findByText("This policy was changed by someone else.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Save changes" })).toBeDisabled();
  });

  it("names the routes an attachment rule would break", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: rateLimitPolicy({ config: { requests: 5, window_seconds: 1, key_by: "ip" }, route_count: 1 }) });
    vi.spyOn(api, "listRoutes").mockResolvedValue(page([route({ name: "public", policy_ids: [rateLimitPolicy().id] })]));
    vi.spyOn(api, "updatePolicy").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "rate_limit_requires_auth",
        message: "Routes without auth.",
        fields: { "config.key_by": ["A per-consumer rate limit needs authenticated routes."] },
        details: { route_ids: [route().id] },
      }),
    );
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    await user.click(await screen.findByLabelText(/^Consumer/));
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    const alert = await screen.findByRole("alert");
    expect(within(alert).getByText(/These routes have no authentication/)).toBeInTheDocument();
    expect(await within(alert).findByRole("link", { name: "public (/v1)" })).toBeInTheDocument();
    expect(screen.getByText("A per-consumer rate limit needs authenticated routes.")).toBeInTheDocument();
  });

  it("is read-only for viewers", async () => {
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: ipPolicy() });
    nav.params = { policyId: ipPolicy().id };
    renderWithWorkspace(<PolicyEditor mode="edit" />, { role: "viewer" });
    expect(await screen.findByLabelText("Allow list")).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Save changes" })).not.toBeInTheDocument();
  });
});
