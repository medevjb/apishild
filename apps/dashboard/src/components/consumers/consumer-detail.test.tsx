// @vitest-environment jsdom
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { isoToLocalInput } from "@/lib/security";
import { apiKey, consumer, page, renderWithWorkspace } from "@/test/harness";

import { ConsumerDetail } from "./consumer-detail";

vi.mock("next/navigation", () => ({
  useParams: () => ({ consumerId: "0193a6b2-0000-7000-8000-0000000c0001" }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

const SECRET = "ask_0000e001_NewPrefx_" + "s".repeat(43);

function cacheContents(queryClient: import("@tanstack/react-query").QueryClient): string {
  return JSON.stringify({
    queries: queryClient.getQueryCache().getAll().map((q) => q.state.data),
    mutations: queryClient.getMutationCache().getAll().map((m) => [m.state.data, m.state.variables]),
  });
}

beforeEach(() => {
  vi.spyOn(api, "getConsumer").mockResolvedValue({ data: consumer() });
  vi.spyOn(api, "listApiKeys").mockResolvedValue(page([apiKey()]));
});

async function openKeysTable() {
  return within(await screen.findByRole("table", { name: "API keys of mobile-app" }));
}

describe("ConsumerDetail keys", () => {
  it("lists key metadata with status as text", async () => {
    renderWithWorkspace(<ConsumerDetail />);
    expect(await screen.findByRole("heading", { level: 1, name: "mobile-app" })).toBeInTheDocument();
    const table = await openKeysTable();
    expect(table.getByText("ask_0000e001_Xk3d9QaZ_…")).toBeInTheDocument();
    expect(table.getByText("Active")).toBeInTheDocument();
    expect(table.getByText("Never")).toBeInTheDocument();
  });

  it("creates a key and shows the secret once, only in the reveal dialog, never in the cache", async () => {
    const user = userEvent.setup();
    const create = vi.spyOn(api, "createApiKey").mockResolvedValue({
      data: { ...apiKey({ id: "k2", name: "ci", prefix: "NewPrefx", masked_key: "ask_0000e001_NewPrefx_…" }), secret: SECRET },
      meta: { propagation: "synced" },
    });
    const { queryClient } = renderWithWorkspace(<ConsumerDetail />);
    await openKeysTable();
    expect(screen.queryByText(SECRET)).not.toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Create key" }));
    const form = await screen.findByRole("dialog", { name: "Create key" });
    await user.type(within(form).getByLabelText("Key name"), "ci");
    await user.click(within(form).getByRole("button", { name: "Create key" }));

    await waitFor(() => expect(create).toHaveBeenCalledWith("0193a6b2-0000-7000-8000-0000000c0001", { name: "ci", expires_at: null }));
    const reveal = await screen.findByRole("dialog", { name: "Copy your new API key" });
    expect(within(reveal).getByTestId("api-key-secret")).toHaveTextContent(SECRET);
    expect(screen.getAllByText(SECRET)).toHaveLength(1);
    expect(within(reveal).getByText(/only time the key is shown/)).toBeInTheDocument();
    expect(within(reveal).getByTestId("key-propagation")).toHaveTextContent("Propagated");

    await user.click(within(reveal).getByRole("button", { name: "Copy key" }));
    expect(await navigator.clipboard.readText()).toBe(SECRET);
    expect(within(reveal).getByText("Copied to the clipboard.")).toBeInTheDocument();

    expect(cacheContents(queryClient)).not.toContain(SECRET);

    const done = within(reveal).getByRole("button", { name: "Done" });
    expect(done).toBeDisabled();
    await user.click(within(reveal).getByLabelText("I have copied this key and stored it safely."));
    await user.click(done);

    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(screen.queryByText(SECRET)).not.toBeInTheDocument();
    expect(document.body.innerHTML).not.toContain(SECRET);
    expect(cacheContents(queryClient)).not.toContain(SECRET);
  });

  it("keeps the reveal dialog open on Escape until the key is acknowledged", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "createApiKey").mockResolvedValue({ data: { ...apiKey(), secret: SECRET }, meta: { propagation: "synced" } });
    renderWithWorkspace(<ConsumerDetail />);
    await openKeysTable();
    await user.click(screen.getByRole("button", { name: "Create key" }));
    const form = await screen.findByRole("dialog", { name: "Create key" });
    await user.type(within(form).getByLabelText("Key name"), "ci");
    await user.click(within(form).getByRole("button", { name: "Create key" }));
    await screen.findByTestId("api-key-secret");
    await user.keyboard("{Escape}");
    expect(screen.getByTestId("api-key-secret")).toBeInTheDocument();
  });

  it("states pending propagation honestly", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "createApiKey").mockResolvedValue({ data: { ...apiKey(), secret: SECRET }, meta: { propagation: "pending" } });
    renderWithWorkspace(<ConsumerDetail />);
    await openKeysTable();
    await user.click(screen.getByRole("button", { name: "Create key" }));
    const form = await screen.findByRole("dialog", { name: "Create key" });
    await user.type(within(form).getByLabelText("Key name"), "ci");
    await user.click(within(form).getByRole("button", { name: "Create key" }));
    expect(await screen.findByTestId("key-propagation")).toHaveTextContent("Propagation pending");
  });

  it("maps 422 field errors onto the create form", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "createApiKey").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "validation_failed",
        message: "The given data was invalid.",
        fields: { expires_at: ["The expiry must be at least 60 seconds in the future."] },
      }),
    );
    renderWithWorkspace(<ConsumerDetail />);
    await openKeysTable();
    await user.click(screen.getByRole("button", { name: "Create key" }));
    const form = await screen.findByRole("dialog", { name: "Create key" });
    await user.type(within(form).getByLabelText("Key name"), "ci");
    await user.click(within(form).getByRole("button", { name: "Create key" }));
    expect(await within(form).findByText("The expiry must be at least 60 seconds in the future.")).toBeInTheDocument();
    expect(within(form).getByLabelText(/Expires/)).toHaveAttribute("aria-invalid", "true");
  });

  it("revokes a key after confirmation and shows pending propagation", async () => {
    const user = userEvent.setup();
    const revoke = vi.spyOn(api, "revokeApiKey").mockResolvedValue({
      data: apiKey({ status: "revoked", revoked_at: "2026-12-06T11:00:00Z", revoked_reason: "user" }),
      meta: { propagation: "pending" },
    });
    renderWithWorkspace(<ConsumerDetail />);
    const table = await openKeysTable();
    await user.click(table.getByRole("button", { name: "Revoke key" }));
    const confirm = await screen.findByRole("alertdialog", { name: "Revoke key production?" });
    expect(within(confirm).getByText(/rejected with 401/)).toBeInTheDocument();
    expect(revoke).not.toHaveBeenCalled();
    await user.click(within(confirm).getByRole("button", { name: "Revoke key" }));
    await waitFor(() => expect(revoke).toHaveBeenCalledWith(apiKey().id));
    expect(await screen.findByTestId("key-propagation")).toHaveTextContent("Propagation pending");
  });

  it("rotates with a grace period and reveals the new key once", async () => {
    const user = userEvent.setup();
    const rotate = vi.spyOn(api, "rotateApiKey").mockResolvedValue({
      data: {
        key: { ...apiKey({ id: "k2", prefix: "NewPrefx", rotated_from_key_id: apiKey().id }), secret: SECRET },
        previous_key: apiKey({ expires_at: "2026-12-07T10:00:00Z", rotated_to_key_id: "k2" }),
      },
      meta: { propagation: "synced" },
    });
    renderWithWorkspace(<ConsumerDetail />);
    const table = await openKeysTable();
    await user.click(table.getByRole("button", { name: "Rotate key" }));
    const dialog = await screen.findByRole("dialog", { name: "Rotate key production?" });
    await user.click(within(dialog).getByLabelText(/Keep it working for a grace period/));
    const graceEnd = new Date(Date.now() + 2 * 60 * 60 * 1000);
    fireEvent.change(within(dialog).getByLabelText("Old key stops working at"), {
      target: { value: isoToLocalInput(graceEnd.toISOString()) },
    });
    await user.click(within(dialog).getByRole("button", { name: "Rotate key" }));

    await waitFor(() => expect(rotate).toHaveBeenCalledTimes(1));
    const [keyId, body] = rotate.mock.calls[0];
    expect(keyId).toBe(apiKey().id);
    expect(body.name).toBe("production");
    expect(body.expires_at).toBeNull();
    expect(typeof body.old_key_expires_at).toBe("string");
    expect(Math.abs(new Date(body.old_key_expires_at!).getTime() - graceEnd.getTime())).toBeLessThan(60_000);

    const reveal = await screen.findByRole("dialog", { name: "Copy the new key" });
    expect(within(reveal).getByTestId("api-key-secret")).toHaveTextContent(SECRET);
    expect(within(reveal).getByText(/keeps working until 2026-12-07 10:00:00 UTC/)).toBeInTheDocument();
  });

  it("rejects a grace period longer than 7 days before calling the API", async () => {
    const user = userEvent.setup();
    const rotate = vi.spyOn(api, "rotateApiKey");
    renderWithWorkspace(<ConsumerDetail />);
    const table = await openKeysTable();
    await user.click(table.getByRole("button", { name: "Rotate key" }));
    const dialog = await screen.findByRole("dialog", { name: "Rotate key production?" });
    await user.click(within(dialog).getByLabelText(/Keep it working for a grace period/));
    fireEvent.change(within(dialog).getByLabelText("Old key stops working at"), {
      target: { value: isoToLocalInput(new Date(Date.now() + 8 * 24 * 3600 * 1000).toISOString()) },
    });
    await user.click(within(dialog).getByRole("button", { name: "Rotate key" }));
    expect(await within(dialog).findByText("The grace period can be at most 7 days.")).toBeInTheDocument();
    expect(rotate).not.toHaveBeenCalled();
  });

  it("explains a 409 key_already_rotated", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "rotateApiKey").mockRejectedValue(
      new ApiError({ status: 409, code: "key_already_rotated", message: "Already rotated.", details: { rotated_to_key_id: "k2" } }),
    );
    renderWithWorkspace(<ConsumerDetail />);
    const table = await openKeysTable();
    await user.click(table.getByRole("button", { name: "Rotate key" }));
    const dialog = await screen.findByRole("dialog", { name: "Rotate key production?" });
    await user.click(within(dialog).getByRole("button", { name: "Rotate key" }));
    expect(await within(dialog).findByText(/already rotated/)).toBeInTheDocument();
  });

  it("shows no mutating controls to viewers", async () => {
    renderWithWorkspace(<ConsumerDetail />, { role: "viewer" });
    const table = await openKeysTable();
    expect(table.getByText("ask_0000e001_Xk3d9QaZ_…")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Create key" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Rotate key" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Revoke key" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Edit consumer/ })).not.toBeInTheDocument();
    expect(screen.getByText(/Only owners, admins and editors can create, rotate or revoke keys \(your role: Viewer\)/)).toBeInTheDocument();
  });

  it("offers no actions for revoked or expired keys", async () => {
    vi.spyOn(api, "listApiKeys").mockResolvedValue(
      page([apiKey({ status: "revoked", revoked_at: "2026-12-06T09:00:00Z", revoked_reason: "rotated" })]),
    );
    renderWithWorkspace(<ConsumerDetail />);
    const table = await openKeysTable();
    expect(table.getByText("Revoked by rotation. The gateway rejects it.")).toBeInTheDocument();
    expect(table.queryByRole("button", { name: "Revoke key" })).not.toBeInTheDocument();
  });
});
