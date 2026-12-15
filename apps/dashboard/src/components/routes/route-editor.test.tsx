// @vitest-environment jsdom
import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import {
  corsPolicy,
  ipPolicy,
  issuer,
  page,
  rateLimitPolicy,
  renderWithWorkspace,
  route,
  service,
  webhookPolicy,
} from "@/test/harness";

import { RouteEditor } from "./route-editor";

const nav = vi.hoisted(() => ({ push: vi.fn() }));
vi.mock("next/navigation", () => ({
  useParams: () => ({ routeId: "0193a6b2-0000-7000-8000-0000000r0001" }),
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
}));

const ipRateLimit = rateLimitPolicy({ id: "p-ip-rl", name: "per-ip", config: { requests: 10, window_seconds: 1, key_by: "ip" } });

beforeEach(() => {
  nav.push.mockReset();
  vi.spyOn(api, "getRoute").mockResolvedValue({ data: route({ policy_ids: [ipPolicy().id] }) });
  vi.spyOn(api, "listServices").mockResolvedValue(page([service()]));
  vi.spyOn(api, "listPolicies").mockResolvedValue(page([rateLimitPolicy(), ipRateLimit, ipPolicy(), corsPolicy()]));
  vi.spyOn(api, "listJwtIssuers").mockResolvedValue(page([issuer()]));
});

async function ready() {
  return screen.findByRole("heading", { level: 1, name: "Edit route orders" });
}

describe("RouteEditor security", () => {
  it("preselects attached policies by type and shows auth as text", async () => {
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    expect(screen.getByLabelText("IP policy")).toHaveValue(ipPolicy().id);
    expect(screen.getByLabelText("Rate limit policy")).toHaveValue("");
    expect(screen.getByRole("radio", { name: "None" })).toBeChecked();
  });

  it("requires an issuer for JWT auth and sends auth, issuer and policy ids", async () => {
    const user = userEvent.setup();
    const update = vi.spyOn(api, "updateRoute").mockResolvedValue({ data: route({ version: 6 }) });
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.click(screen.getByRole("radio", { name: "JWT" }));
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("Choose the JWT issuer that signs tokens for this route.")).toBeInTheDocument();
    expect(update).not.toHaveBeenCalled();

    await user.selectOptions(screen.getByLabelText("JWT issuer"), issuer().id);
    await user.selectOptions(screen.getByLabelText("Rate limit policy"), rateLimitPolicy().id);
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][1]).toMatchObject({
      auth: "jwt",
      jwt_issuer_id: issuer().id,
      policy_ids: [rateLimitPolicy().id, ipPolicy().id],
      retries: null,
      version: 5,
    });
    expect(nav.push).toHaveBeenCalledWith("/routes");
  });

  it("blocks a per-consumer rate limit on a route without auth", async () => {
    const user = userEvent.setup();
    const update = vi.spyOn(api, "updateRoute");
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.selectOptions(screen.getByLabelText("Rate limit policy"), rateLimitPolicy().id);
    expect(screen.getByRole("list", { name: "Policy problems" })).toHaveTextContent(/counts per consumer/);
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findAllByText(/counts per consumer, so the route needs API key or JWT/)).not.toHaveLength(0);
    expect(screen.getByLabelText("Rate limit policy")).toHaveAttribute("aria-invalid", "true");
    expect(update).not.toHaveBeenCalled();
  });

  it("enables retries only for GET/HEAD/OPTIONS routes and sends them", async () => {
    const user = userEvent.setup();
    const update = vi.spyOn(api, "updateRoute").mockResolvedValue({ data: route() });
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    const retries = screen.getByRole("checkbox", { name: /Retry failed requests/ });
    expect(retries).toBeEnabled();

    await user.click(screen.getByRole("checkbox", { name: "POST" }));
    expect(retries).toBeDisabled();
    expect(screen.getByText(/Unavailable for the selected methods/)).toBeInTheDocument();
    await user.click(screen.getByRole("checkbox", { name: "POST" }));

    await user.click(retries);
    await user.clear(screen.getByLabelText("Retries"));
    await user.type(screen.getByLabelText("Retries"), "3");
    await user.clear(screen.getByLabelText("Per-try timeout (ms)"));
    await user.type(screen.getByLabelText("Per-try timeout (ms)"), "1500");
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][1]).toMatchObject({ methods: ["GET"], retries: { num_retries: 3, per_try_timeout_ms: 1500 } });
  });

  it("surfaces 422 retries_require_safe_methods on the retries control", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getRoute").mockResolvedValue({ data: route({ retries: { num_retries: 2, per_try_timeout_ms: 1000 } }) });
    vi.spyOn(api, "updateRoute").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "retries_require_safe_methods",
        message: "Retries need safe methods.",
        fields: { retries: ["Retries are only allowed when the methods are GET, HEAD or OPTIONS."] },
      }),
    );
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("Retries are only allowed when the methods are GET, HEAD or OPTIONS.")).toBeInTheDocument();
    expect(screen.getByRole("checkbox", { name: /Retry failed requests/ })).toHaveAttribute("aria-invalid", "true");
  });

  it("maps 422 cors_requires_options to the CORS select", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "updateRoute").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "cors_requires_options",
        message: "CORS needs OPTIONS.",
        fields: { policy_ids: ["A CORS policy needs a route that accepts OPTIONS."] },
        details: { route_ids: [route().id] },
      }),
    );
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.click(screen.getByRole("checkbox", { name: "OPTIONS" }));
    await user.selectOptions(screen.getByLabelText("CORS policy"), corsPolicy().id);
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("A CORS policy needs a route that accepts OPTIONS.")).toBeInTheDocument();
    expect(screen.getByLabelText("CORS policy")).toHaveAttribute("aria-invalid", "true");
  });

  it("warns before saving a CORS policy on a route without OPTIONS", async () => {
    const user = userEvent.setup();
    const update = vi.spyOn(api, "updateRoute");
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.selectOptions(screen.getByLabelText("CORS policy"), corsPolicy().id);
    expect(screen.getByRole("list", { name: "Policy problems" })).toHaveTextContent(/needs OPTIONS/);
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText(/A CORS policy needs a route that accepts OPTIONS \(or Any\)/)).toBeInTheDocument();
    expect(update).not.toHaveBeenCalled();
  });

  it("handles a 409 stale version", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "updateRoute").mockRejectedValue(
      new ApiError({ status: 409, code: "stale_version", message: "Stale.", details: { current_version: 6 } }),
    );
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.selectOptions(screen.getByLabelText("Rate limit policy"), ipRateLimit.id);
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("This route was changed by someone else.")).toBeInTheDocument();
  });

  it("is read-only for viewers", async () => {
    renderWithWorkspace(<RouteEditor mode="edit" />, { role: "viewer" });
    await ready();
    expect(screen.getByLabelText("IP policy")).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Save changes" })).not.toBeInTheDocument();
  });
});

describe("RouteEditor signed webhooks", () => {
  const stripeHooks = webhookPolicy({
    id: "p-wh-stripe",
    name: "stripe-hooks",
    active_secret_count: 0,
    config: { provider: "stripe", tolerance_seconds: 300, max_body_bytes: 1_048_576 },
  });

  beforeEach(() => {
    vi.spyOn(api, "listPolicies").mockResolvedValue(page([rateLimitPolicy(), ipPolicy(), corsPolicy(), webhookPolicy(), stripeHooks]));
  });

  it("offers signed-webhook policies and sends the chosen one in policy_ids", async () => {
    const user = userEvent.setup();
    const update = vi.spyOn(api, "updateRoute").mockResolvedValue({ data: route() });
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    const select = screen.getByLabelText("Signed-webhook policy");
    expect(select).toHaveValue("");
    // DOC-01: without the policy a webhook route is plain routing, never described as verified.
    expect(screen.getByTestId("route-webhook-status")).toHaveTextContent(/plain routing and does not check signatures/);
    expect(screen.getByTestId("route-webhook-status")).not.toHaveTextContent(/Signature verified/);

    await user.selectOptions(select, webhookPolicy().id);
    expect(screen.getByTestId("route-webhook-status")).toHaveTextContent(/Signature verified\. Requests without a valid GitHub signature/);
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][1]).toMatchObject({ policy_ids: [ipPolicy().id, webhookPolicy().id] });
  });

  it("keeps an attached signed-webhook policy selected", async () => {
    vi.spyOn(api, "getRoute").mockResolvedValue({ data: route({ policy_ids: [webhookPolicy().id] }) });
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    expect(screen.getByLabelText("Signed-webhook policy")).toHaveValue(webhookPolicy().id);
  });

  it("warns when the chosen policy has no active signing secret", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.selectOptions(screen.getByLabelText("Signed-webhook policy"), stripeHooks.id);
    expect(screen.getByRole("list", { name: "Policy problems" })).toHaveTextContent(/stripe-hooks has no active signing secret/);
  });

  it("maps 422 policy_type_conflict for two signed-webhook policies to that select", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "updateRoute").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "policy_type_conflict",
        message: "Only one policy per type.",
        fields: { policy_ids: ["A route can have at most one webhook_signature policy."] },
        details: { type: "webhook_signature" },
      }),
    );
    renderWithWorkspace(<RouteEditor mode="edit" />);
    await ready();
    await user.selectOptions(screen.getByLabelText("Signed-webhook policy"), webhookPolicy().id);
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("A route can have at most one webhook_signature policy.")).toBeInTheDocument();
    expect(screen.getByLabelText("Signed-webhook policy")).toHaveAttribute("aria-invalid", "true");
  });
});
