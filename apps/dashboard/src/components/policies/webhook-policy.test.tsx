// @vitest-environment jsdom
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { QueryClient } from "@tanstack/react-query";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { isoToLocalInput } from "@/lib/security";
import { ENV_ID, page, renderWithWorkspace, webhookPolicy, webhookSecret } from "@/test/harness";

import { PolicyEditor } from "./policy-editor";

const nav = vi.hoisted(() => ({ params: {} as Record<string, string>, search: "", push: vi.fn() }));
vi.mock("next/navigation", () => ({
  useParams: () => nav.params,
  useSearchParams: () => new URLSearchParams(nav.search),
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
}));

const GENERATED = "9f".repeat(32);
const PASTED = "whsec_" + "P".repeat(40);
const POLICY_ID = webhookPolicy().id;

function cacheContents(queryClient: QueryClient): string {
  return JSON.stringify({
    queries: queryClient.getQueryCache().getAll().map((q) => q.state.data),
    mutations: queryClient.getMutationCache().getAll().map((m) => [m.state.data, m.state.variables]),
  });
}

beforeEach(() => {
  nav.params = {};
  nav.search = "";
  nav.push.mockReset();
  vi.spyOn(api, "listRoutes").mockResolvedValue(page([]));
});

describe("Signed-webhook policy: create", () => {
  beforeEach(() => {
    nav.search = "type=webhook_signature";
  });

  it("hides the tolerance for GitHub, says there is no replay protection and sends tolerance null", async () => {
    const user = userEvent.setup();
    const create = vi.spyOn(api, "createPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 0 }) });
    renderWithWorkspace(<PolicyEditor mode="create" />);
    expect(screen.getByLabelText("Provider")).toHaveValue("github");
    expect(screen.queryByLabelText("Timestamp tolerance (seconds)")).not.toBeInTheDocument();
    expect(screen.getByTestId("webhook-no-replay-note")).toHaveTextContent(/no replay protection/);
    expect(screen.getByTestId("webhook-max-body-human")).toHaveTextContent("= 1 MiB");
    expect(screen.getByText(/Webhook routes without this policy are plain routing/)).toBeInTheDocument();

    await user.type(screen.getByLabelText("Name"), "gh");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    await waitFor(() =>
      expect(create).toHaveBeenCalledWith(ENV_ID, {
        type: "webhook_signature",
        name: "gh",
        description: null,
        config: { provider: "github", tolerance_seconds: null, max_body_bytes: 1_048_576 },
      }),
    );
    // A new signed-webhook policy continues on its own page, where secrets are added.
    expect(nav.push).toHaveBeenCalledWith(`/policies/${POLICY_ID}`);
  });

  it("requires a tolerance of 30–3600 s for Stripe and shows the size in KiB/MiB", async () => {
    const user = userEvent.setup();
    const create = vi.spyOn(api, "createPolicy").mockResolvedValue({ data: webhookPolicy() });
    renderWithWorkspace(<PolicyEditor mode="create" />);
    await user.selectOptions(screen.getByLabelText("Provider"), "stripe");
    expect(screen.queryByTestId("webhook-no-replay-note")).not.toBeInTheDocument();
    const tolerance = screen.getByLabelText("Timestamp tolerance (seconds)");
    expect(tolerance).toHaveValue(300);
    await user.type(screen.getByLabelText("Name"), "stripe");
    await user.clear(tolerance);
    await user.type(tolerance, "10");
    await user.clear(screen.getByLabelText("Maximum body size (bytes)"));
    await user.type(screen.getByLabelText("Maximum body size (bytes)"), "65536");
    expect(screen.getByTestId("webhook-max-body-human")).toHaveTextContent("= 64 KiB");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    expect(await screen.findByText("Must be at least 30.")).toBeInTheDocument();
    expect(create).not.toHaveBeenCalled();

    await user.clear(tolerance);
    await user.type(tolerance, "600");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    await waitFor(() => expect(create).toHaveBeenCalled());
    expect(create.mock.calls[0][1]).toMatchObject({
      config: { provider: "stripe", tolerance_seconds: 600, max_body_bytes: 65_536 },
    });
  });

  it("puts server field errors on the matching fields", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "createPolicy").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "validation_failed",
        message: "The given data was invalid.",
        fields: {
          "config.tolerance_seconds": ["The tolerance must be between 30 and 3600 seconds."],
          "config.max_body_bytes": ["The body limit is too large."],
        },
      }),
    );
    renderWithWorkspace(<PolicyEditor mode="create" />);
    await user.selectOptions(screen.getByLabelText("Provider"), "slack");
    await user.type(screen.getByLabelText("Name"), "slack");
    await user.click(screen.getByRole("button", { name: "Create policy" }));
    expect(await screen.findByText("The tolerance must be between 30 and 3600 seconds.")).toBeInTheDocument();
    expect(screen.getByLabelText("Timestamp tolerance (seconds)")).toHaveAttribute("aria-invalid", "true");
    expect(screen.getByLabelText("Maximum body size (bytes)")).toHaveAttribute("aria-invalid", "true");
  });
});

describe("Signed-webhook policy: edit", () => {
  beforeEach(() => {
    nav.params = { policyId: POLICY_ID };
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([webhookSecret()]));
  });

  it("keeps the provider read-only and sends it unchanged with the version", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({
      data: webhookPolicy({ config: { provider: "standard_webhooks", tolerance_seconds: 120, max_body_bytes: 2048 } }),
    });
    const update = vi.spyOn(api, "updatePolicy").mockResolvedValue({ data: webhookPolicy() });
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    const provider = await screen.findByLabelText("Provider");
    expect(provider).toHaveAttribute("readonly");
    expect(provider).toHaveValue("Standard Webhooks");
    expect(screen.getByText("The provider cannot be changed after the policy is created.")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() =>
      expect(update).toHaveBeenCalledWith(POLICY_ID, {
        name: "github-hooks",
        description: null,
        config: { provider: "standard_webhooks", tolerance_seconds: 120, max_body_bytes: 2048 },
        version: 2,
      }),
    );
  });

  it("warns that every delivery is rejected when there is no active secret", async () => {
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 0 }) });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([webhookSecret({ status: "revoked", revoked_at: "2026-12-07T00:00:00Z", revoked_reason: "user" })]));
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    const warnings = await screen.findAllByTestId("webhook-no-secret-warning");
    expect(warnings[0]).toHaveTextContent(/Every delivery to attached routes is rejected/);
    expect(screen.getByRole("button", { name: "Add secret" })).toBeInTheDocument();
  });

  it("does not warn when a secret is active", async () => {
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 1 }) });
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    await screen.findByRole("table", { name: "Signing secrets of github-hooks" });
    expect(screen.queryByTestId("webhook-no-secret-warning")).not.toBeInTheDocument();
  });
});

describe("Signing secrets panel", () => {
  beforeEach(() => {
    nav.params = { policyId: POLICY_ID };
  });

  async function openTable() {
    return within(await screen.findByRole("table", { name: "Signing secrets of github-hooks" }));
  }

  it("lists metadata and pages with the cursor and status filter", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy() });
    const list = vi.spyOn(api, "listWebhookSecrets").mockResolvedValue({
      data: [webhookSecret({ source: "provided" })],
      meta: { limit: 25, next_cursor: "c2", prev_cursor: null },
    });
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    const table = await openTable();
    expect(table.getByText("a1b2c3d4")).toBeInTheDocument();
    expect(table.getByText("Pasted")).toBeInTheDocument();
    expect(table.getByText("Active")).toBeInTheDocument();
    expect(table.getByText("Never")).toBeInTheDocument();
    expect(table.getByText("by Ada")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: /Next/ }));
    await waitFor(() => expect(list).toHaveBeenLastCalledWith(POLICY_ID, { limit: 25, cursor: "c2", status: undefined }, expect.anything()));
    await user.selectOptions(screen.getByLabelText("Status"), "revoked");
    await waitFor(() =>
      expect(list).toHaveBeenLastCalledWith(POLICY_ID, { limit: 25, cursor: undefined, status: "revoked" }, expect.anything()),
    );
  });

  it("shows a generated secret once, only after the response, and drops it on close", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 0 }) });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([]));
    const create = vi.spyOn(api, "createWebhookSecret").mockResolvedValue({
      data: { ...webhookSecret({ id: "w2", fingerprint: "0badf00d" }), secret: GENERATED },
      meta: { propagation: "synced" },
    });
    const { queryClient } = renderWithWorkspace(<PolicyEditor mode="edit" />);
    await screen.findByText("No signing secrets yet.");
    expect(document.body.innerHTML).not.toContain(GENERATED);

    await user.click(screen.getAllByRole("button", { name: "Add secret" })[0]);
    const form = await screen.findByRole("dialog", { name: "Add signing secret" });
    expect(within(form).getByLabelText(/Generate a secret/)).toBeChecked();
    expect(document.body.innerHTML).not.toContain(GENERATED);
    await user.click(within(form).getByRole("button", { name: "Add secret" }));

    await waitFor(() => expect(create).toHaveBeenCalledWith(POLICY_ID, { generate: true }));
    const reveal = await screen.findByRole("dialog", { name: "Copy the new signing secret" });
    expect(within(reveal).getByTestId("webhook-secret-value")).toHaveTextContent(GENERATED);
    expect(screen.getAllByText(GENERATED)).toHaveLength(1);
    expect(within(reveal).getByText(/You won't see it again/)).toBeInTheDocument();
    expect(within(reveal).getByTestId("key-propagation")).toHaveTextContent("Propagated");

    await user.click(within(reveal).getByRole("button", { name: "Copy secret" }));
    expect(await navigator.clipboard.readText()).toBe(GENERATED);
    expect(cacheContents(queryClient)).not.toContain(GENERATED);

    // Escape does not close it before the acknowledgement.
    await user.keyboard("{Escape}");
    expect(screen.getByTestId("webhook-secret-value")).toBeInTheDocument();
    const done = within(reveal).getByRole("button", { name: "Done" });
    expect(done).toBeDisabled();
    await user.click(within(reveal).getByLabelText("I have copied this secret and stored it safely."));
    await user.click(done);

    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(document.body.innerHTML).not.toContain(GENERATED);
    expect(cacheContents(queryClient)).not.toContain(GENERATED);
  });

  it("never offers generation for Stripe and never displays a pasted value back", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({
      data: webhookPolicy({ active_secret_count: 0, config: { provider: "stripe", tolerance_seconds: 300, max_body_bytes: 1_048_576 } }),
    });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([]));
    const create = vi.spyOn(api, "createWebhookSecret").mockResolvedValue({
      data: webhookSecret({ id: "w3", fingerprint: "cafe0001", source: "provided" }),
      meta: { propagation: "pending" },
    });
    const { queryClient } = renderWithWorkspace(<PolicyEditor mode="edit" />);
    await screen.findByText("No signing secrets yet.");
    await user.click(screen.getAllByRole("button", { name: "Add secret" })[0]);
    const form = await screen.findByRole("dialog", { name: "Add signing secret" });
    expect(within(form).queryByLabelText(/Generate a secret/)).not.toBeInTheDocument();
    expect(within(form).getByText(/Stripe issues the signing secret itself/)).toBeInTheDocument();

    const input = within(form).getByLabelText("Signing secret");
    expect(input).toHaveAttribute("type", "password");
    await user.type(input, "sk_live_not_a_webhook_secret");
    await user.click(within(form).getByRole("button", { name: "Add secret" }));
    expect(await within(form).findByText("A Stripe signing secret starts with whsec_.")).toBeInTheDocument();
    expect(create).not.toHaveBeenCalled();

    await user.clear(input);
    fireEvent.change(input, { target: { value: PASTED } });
    await user.click(within(form).getByRole("button", { name: "Add secret" }));
    await waitFor(() => expect(create).toHaveBeenCalledWith(POLICY_ID, { secret: PASTED }));

    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(document.body.innerHTML).not.toContain(PASTED);
    expect(cacheContents(queryClient)).not.toContain(PASTED);
    expect(screen.getByTestId("key-propagation")).toHaveTextContent("Propagation pending");
    expect(screen.getByText("Secret cafe0001 was added.")).toBeInTheDocument();
  });

  it("rotates with a grace period for the current secret", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 1 }) });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([webhookSecret()]));
    const create = vi.spyOn(api, "createWebhookSecret").mockResolvedValue({
      data: { ...webhookSecret({ id: "w4", fingerprint: "feed0002" }), secret: GENERATED },
      meta: { propagation: "synced" },
    });
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    await openTable();
    await user.click(screen.getByRole("button", { name: "Rotate secret" }));
    const form = await screen.findByRole("dialog", { name: "Rotate signing secret" });
    await user.click(within(form).getByLabelText(/Keep it working for a grace period/));
    const graceInput = within(form).getByLabelText("Current secret stops working at");

    fireEvent.change(graceInput, { target: { value: isoToLocalInput(new Date(Date.now() + 8 * 86_400_000).toISOString()) } });
    await user.click(within(form).getByRole("button", { name: "Rotate secret" }));
    expect(await within(form).findByText("The grace period can be at most 7 days.")).toBeInTheDocument();
    expect(create).not.toHaveBeenCalled();

    const end = isoToLocalInput(new Date(Date.now() + 2 * 86_400_000).toISOString());
    fireEvent.change(graceInput, { target: { value: end } });
    await user.click(within(form).getByRole("button", { name: "Rotate secret" }));
    await waitFor(() => expect(create).toHaveBeenCalled());
    expect(create.mock.calls[0][1]).toEqual({ generate: true, previous_expires_at: new Date(end).toISOString() });
    expect(await screen.findByTestId("webhook-secret-value")).toHaveTextContent(GENERATED);
  });

  it("explains the 2-secret limit", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 2 }) });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([webhookSecret()]));
    vi.spyOn(api, "createWebhookSecret").mockRejectedValue(
      new ApiError({ status: 422, code: "limit_exceeded", message: "Limit.", details: { limit: "webhook_secrets", max: 2 } }),
    );
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    await openTable();
    await user.click(screen.getByRole("button", { name: "Rotate secret" }));
    const form = await screen.findByRole("dialog", { name: "Rotate signing secret" });
    await user.click(within(form).getByLabelText(/Keep it working for a grace period/));
    await user.click(within(form).getByRole("button", { name: "Rotate secret" }));
    const alert = await within(form).findByRole("alert");
    expect(alert).toHaveTextContent(/at most 2 active signing secrets/);
  });

  it("maps server field errors onto the dialog", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({
      data: webhookPolicy({ active_secret_count: 0, config: { provider: "slack", tolerance_seconds: 300, max_body_bytes: 1_048_576 } }),
    });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([]));
    vi.spyOn(api, "createWebhookSecret").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "validation_failed",
        message: "The given data was invalid.",
        fields: { secret: ["The secret format is invalid."] },
      }),
    );
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    await screen.findByText("No signing secrets yet.");
    await user.click(screen.getAllByRole("button", { name: "Add secret" })[0]);
    const form = await screen.findByRole("dialog", { name: "Add signing secret" });
    fireEvent.change(within(form).getByLabelText("Signing secret"), { target: { value: "s".repeat(32) } });
    await user.click(within(form).getByRole("button", { name: "Add secret" }));
    expect(await within(form).findByText("The secret format is invalid.")).toBeInTheDocument();
    expect(within(form).getByLabelText("Signing secret")).toHaveAttribute("aria-invalid", "true");
  });

  it("warns before revoking the last active secret and states propagation", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 1 }) });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([webhookSecret()]));
    const revoke = vi.spyOn(api, "revokeWebhookSecret").mockResolvedValue({
      data: webhookSecret({ status: "revoked", revoked_at: "2026-12-09T10:00:00Z", revoked_reason: "user" }),
      meta: { propagation: "pending" },
    });
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    const table = await openTable();
    await user.click(table.getByRole("button", { name: "Revoke secret" }));
    const dialog = await screen.findByRole("alertdialog", { name: "Revoke secret a1b2c3d4?" });
    expect(within(dialog).getByTestId("webhook-last-secret-warning")).toHaveTextContent(/last active secret/);
    await user.click(within(dialog).getByRole("button", { name: "Revoke secret" }));
    await waitFor(() => expect(revoke).toHaveBeenCalledWith(webhookSecret().id));
    expect(await screen.findByTestId("key-propagation")).toHaveTextContent(/Propagation pending.*may still accept this secret/);
  });

  it("does not show the last-secret warning when another secret stays active", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 2 }) });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([webhookSecret()]));
    renderWithWorkspace(<PolicyEditor mode="edit" />);
    const table = await openTable();
    await user.click(table.getByRole("button", { name: "Revoke secret" }));
    const dialog = await screen.findByRole("alertdialog", { name: "Revoke secret a1b2c3d4?" });
    expect(within(dialog).queryByTestId("webhook-last-secret-warning")).not.toBeInTheDocument();
  });

  it("is read-only for viewers", async () => {
    vi.spyOn(api, "getPolicy").mockResolvedValue({ data: webhookPolicy({ active_secret_count: 1 }) });
    vi.spyOn(api, "listWebhookSecrets").mockResolvedValue(page([webhookSecret()]));
    renderWithWorkspace(<PolicyEditor mode="edit" />, { role: "viewer" });
    const table = await openTable();
    expect(table.getByText("a1b2c3d4")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Rotate secret" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Add secret" })).not.toBeInTheDocument();
    expect(table.queryByRole("button", { name: "Revoke secret" })).not.toBeInTheDocument();
    expect(screen.getByText(/Only owners, admins and editors can add, rotate or revoke signing secrets/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Save changes" })).not.toBeInTheDocument();
  });
});
