// @vitest-environment jsdom
import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { environment, renderWithWorkspace, service } from "@/test/harness";

import { ServiceSheet } from "./service-sheet";

function renderSheet(existing = service()) {
  const onSaved = vi.fn();
  renderWithWorkspace(<ServiceSheet open onOpenChange={() => {}} environment={environment} service={existing} onSaved={onSaved} />);
  return onSaved;
}

describe("ServiceSheet health check", () => {
  it("sends null when the health check is off", async () => {
    const user = userEvent.setup();
    const update = vi.spyOn(api, "updateService").mockResolvedValue({ data: service() });
    renderSheet();
    expect(screen.queryByLabelText("Interval (s)")).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][1]).toMatchObject({ health_check: null, version: 1 });
  });

  it("validates timeout < interval and sends the health check", async () => {
    const user = userEvent.setup();
    const update = vi.spyOn(api, "updateService").mockResolvedValue({ data: service() });
    renderSheet();
    await user.click(screen.getByRole("checkbox", { name: /Probe targets with HTTP GET/ }));
    await user.clear(screen.getByLabelText("Interval (s)"));
    await user.type(screen.getByLabelText("Interval (s)"), "5");
    await user.clear(screen.getByLabelText("Timeout (ms)"));
    await user.type(screen.getByLabelText("Timeout (ms)"), "5000");
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("The timeout must be shorter than the interval.")).toBeInTheDocument();
    expect(update).not.toHaveBeenCalled();

    await user.clear(screen.getByLabelText("Timeout (ms)"));
    await user.type(screen.getByLabelText("Timeout (ms)"), "1000");
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][1].health_check).toEqual({
      path: "/healthz",
      interval_seconds: 5,
      timeout_ms: 1000,
      healthy_threshold: 2,
      unhealthy_threshold: 3,
    });
  });

  it("rejects a health check path with a query string", async () => {
    const user = userEvent.setup();
    renderSheet();
    await user.click(screen.getByRole("checkbox", { name: /Probe targets with HTTP GET/ }));
    await user.clear(screen.getByLabelText("Path"));
    await user.type(screen.getByLabelText("Path"), "/health?full=1");
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText(/no empty segments or query string/)).toBeInTheDocument();
  });

  it("maps 422 health_check field errors to the fields", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "updateService").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "validation_failed",
        message: "Invalid.",
        fields: { "health_check.timeout_ms": ["The timeout must be less than the interval."] },
      }),
    );
    renderSheet(
      service({ health_check: { path: "/healthz", interval_seconds: 10, timeout_ms: 2000, healthy_threshold: 2, unhealthy_threshold: 3 } }),
    );
    expect(screen.getByLabelText("Path")).toHaveValue("/healthz");
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("The timeout must be less than the interval.")).toBeInTheDocument();
    expect(screen.getByLabelText("Timeout (ms)")).toHaveAttribute("aria-invalid", "true");
  });
});
