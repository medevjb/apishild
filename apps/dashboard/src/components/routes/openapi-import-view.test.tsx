// @vitest-environment jsdom
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { ENV_ID, page, renderWithWorkspace, route, service } from "@/test/harness";
import { importPreview, proposal } from "@/test/telemetry-fixtures";

import { OpenApiImportView } from "./openapi-import-view";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

const DOC = "openapi: 3.1.0\ninfo: {title: Shop, version: '1'}\npaths: {}\n";

beforeEach(() => {
  vi.spyOn(api, "listServices").mockResolvedValue(page([service()]));
  vi.spyOn(api, "previewOpenApiImport").mockResolvedValue({ data: importPreview() });
  vi.spyOn(api, "applyOpenApiImport").mockResolvedValue({
    data: { document_sha256: "b".repeat(64), routes: [route({ id: "r-new", name: "listItems", path: "/v1/items", methods: ["GET", "POST"] })] },
  });
});

/** Pastes without per-key typing: the textarea value is set in one change event. */
function paste(text: string) {
  fireEvent.change(screen.getByLabelText("OpenAPI document (JSON or YAML)"), { target: { value: text } });
}

describe("OpenApiImportView", () => {
  it("is blocked for viewers", () => {
    renderWithWorkspace(<OpenApiImportView />, { role: "viewer" });
    expect(screen.getByText("You don't have permission")).toBeInTheDocument();
    expect(screen.queryByLabelText("OpenAPI document (JSON or YAML)")).toBeNull();
  });

  it("previews a pasted document and lists proposals with conflicts and problems", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<OpenApiImportView />, { role: "editor" });
    paste(DOC);
    await user.type(screen.getByLabelText(/Path prefix/), "/shop");
    await user.click(screen.getByRole("button", { name: "Preview routes" }));
    await waitFor(() =>
      expect(api.previewOpenApiImport).toHaveBeenCalledWith(ENV_ID, { document: DOC, format: "auto", path_prefix: "/shop" }),
    );
    const table = within(await screen.findByRole("table", { name: "Proposed routes" }));
    expect(table.getByText("Ready")).toBeInTheDocument();
    expect(table.getByText("Conflict")).toBeInTheDocument();
    expect(table.getByText("Unsupported")).toBeInTheDocument();
    expect(table.getByText("Template in the first path segment")).toBeInTheDocument();
    expect(table.getByRole("link", { name: "orders" })).toHaveAttribute("href", "/routes/0193a6b2-0000-7000-8000-0000000r0009");
    expect(table.getByRole("checkbox", { name: "Create route listItems" })).toBeChecked();
    expect(table.queryByRole("checkbox", { name: "Create route createOrder" })).toBeNull();
    expect(screen.getByText(/1 ready, 1 conflict, 0 invalid, 1 unsupported/)).toBeInTheDocument();
  });

  it("renders titles, summaries and names from the document as inert text (OAS-07)", async () => {
    const user = userEvent.setup();
    const alertSpy = vi.fn();
    window.alert = alertSpy;
    vi.mocked(api.previewOpenApiImport).mockResolvedValue({
      data: importPreview({
        title: "<script>alert('title')</script>",
        api_version: '<img src=x onerror="alert(1)">',
        routes: [
          proposal({
            name: "<img src=x onerror=alert(2)>",
            operations: [
              {
                method: "GET",
                path: "/v1/items",
                operation_id: "javascript:alert(3)",
                summary: '<img src=x onerror="alert(4)"><script>alert(5)</script> **bold** [link](javascript:alert(6))',
              },
            ],
          }),
        ],
      }),
    });
    const { container } = renderWithWorkspace(<OpenApiImportView />, { role: "editor" });
    paste(DOC);
    await user.click(screen.getByRole("button", { name: "Preview routes" }));
    expect(await screen.findByText("<script>alert('title')</script>")).toBeInTheDocument();
    expect(screen.getAllByText('<img src=x onerror="alert(4)"><script>alert(5)</script> **bold** [link](javascript:alert(6))').length).toBeGreaterThan(0);
    expect(screen.getAllByText("<img src=x onerror=alert(2)>").length).toBeGreaterThan(0);
    expect(container.querySelector("img, script")).toBeNull();
    for (const a of container.querySelectorAll("a")) expect(a.getAttribute("href") ?? "").not.toMatch(/^javascript:/i);
    expect(alertSpy).not.toHaveBeenCalled();
  });

  it("applies the selected ready routes to the draft with the preview digest", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<OpenApiImportView />, { role: "editor" });
    paste(DOC);
    await user.click(screen.getByRole("button", { name: "Preview routes" }));
    await screen.findByRole("table", { name: "Proposed routes" });
    const create = screen.getByRole("button", { name: "Create 1 draft route" });
    expect(create).toBeDisabled();
    await user.selectOptions(screen.getByLabelText("Upstream service"), service().id);
    await user.click(create);
    await waitFor(() =>
      expect(api.applyOpenApiImport).toHaveBeenCalledWith(ENV_ID, {
        document: DOC,
        format: "auto",
        path_prefix: null,
        document_sha256: "b".repeat(64),
        service_id: service().id,
        routes: [{ key: "prefix:/v1/items" }],
      }),
    );
    const result = await screen.findByRole("status", { name: "" });
    expect(within(result).getByText(/1 draft route was created\. Nothing is published yet\./)).toBeInTheDocument();
    expect(within(result).getByRole("link", { name: "Validate and publish" })).toHaveAttribute("href", "/configurations");
  });

  it("requires a new preview after the document changes", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<OpenApiImportView />, { role: "editor" });
    paste(DOC);
    await user.click(screen.getByRole("button", { name: "Preview routes" }));
    await screen.findByRole("table", { name: "Proposed routes" });
    await user.selectOptions(screen.getByLabelText("Upstream service"), service().id);
    paste(`${DOC}# edited\n`);
    expect(screen.getByText("The document or options changed since this preview.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Create 1 draft route" })).toBeDisabled();
  });

  it("shows the size hint and blocks documents above 1 MiB before sending", async () => {
    renderWithWorkspace(<OpenApiImportView />, { role: "admin" });
    expect(screen.getByText("0 B of 1 MiB maximum.")).toBeInTheDocument();
    paste("a".repeat(1_048_577));
    expect(screen.getByText(/larger than 1 MiB \(1,048,576 bytes\)/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Preview routes" })).toBeDisabled();
    expect(api.previewOpenApiImport).not.toHaveBeenCalled();
  });

  it("maps server error codes to clear messages", async () => {
    const user = userEvent.setup();
    vi.mocked(api.previewOpenApiImport).mockRejectedValue(
      new ApiError({
        status: 422,
        code: "external_ref_not_allowed",
        message: "External refs.",
        requestId: "req-7",
        details: { pointers: ["/paths/~1items/get/responses/200/$ref"] },
      }),
    );
    renderWithWorkspace(<OpenApiImportView />, { role: "editor" });
    paste(DOC);
    await user.click(screen.getByRole("button", { name: "Preview routes" }));
    expect(await screen.findByText("External references are not allowed.")).toBeInTheDocument();
    expect(screen.getByText(/Nothing was fetched or opened/)).toBeInTheDocument();
    expect(screen.getByText("$ref at /paths/~1items/get/responses/200/$ref")).toBeInTheDocument();
    expect(screen.getByText("req-7")).toBeInTheDocument();
  });

  it("explains an apply conflict and asks for a new preview", async () => {
    const user = userEvent.setup();
    vi.mocked(api.applyOpenApiImport).mockRejectedValue(
      new ApiError({
        status: 409,
        code: "route_conflict",
        message: "Conflict.",
        details: { conflicts: [{ route_id: "r9", name: "items", priority: 0, path_match: "prefix", path: "/v1/items", overlapping_methods: ["GET"] }] },
      }),
    );
    renderWithWorkspace(<OpenApiImportView />, { role: "editor" });
    paste(DOC);
    await user.click(screen.getByRole("button", { name: "Preview routes" }));
    await screen.findByRole("table", { name: "Proposed routes" });
    await user.selectOptions(screen.getByLabelText("Upstream service"), service().id);
    await user.click(screen.getByRole("button", { name: "Create 1 draft route" }));
    expect(await screen.findByText("A route collides with one created since the preview.")).toBeInTheDocument();
    expect(screen.getByText(/Nothing was created/)).toBeInTheDocument();
  });
});
