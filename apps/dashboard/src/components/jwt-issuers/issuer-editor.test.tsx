// @vitest-environment jsdom
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import { ENV_ID, issuer, page, renderWithWorkspace, route } from "@/test/harness";

import { IssuerEditor } from "./issuer-editor";

const nav = vi.hoisted(() => ({ params: {} as Record<string, string>, push: vi.fn() }));
vi.mock("next/navigation", () => ({
  useParams: () => nav.params,
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
}));

const JWKS = { keys: [{ kty: "RSA", kid: "k1", n: "abc", e: "AQAB" }] };

beforeEach(() => {
  nav.params = {};
  nav.push.mockReset();
  vi.spyOn(api, "listRoutes").mockResolvedValue(page([]));
});

async function fillBasics(user: ReturnType<typeof userEvent.setup>) {
  await user.type(screen.getByLabelText("Name"), "Auth0");
  await user.type(screen.getByLabelText("Issuer (iss)"), "https://idp.example.com/");
  await user.type(screen.getByLabelText("Audiences (aud)"), "orders-api");
}

describe("IssuerEditor: create", () => {
  it("creates an issuer from a pasted JWKS", async () => {
    const user = userEvent.setup();
    const create = vi.spyOn(api, "createJwtIssuer").mockResolvedValue({ data: issuer({ jwks_source: "inline" }) });
    renderWithWorkspace(<IssuerEditor mode="create" />);
    expect(screen.getByRole("heading", { level: 1, name: "New issuer" })).toBeInTheDocument();
    await fillBasics(user);
    await user.click(screen.getByRole("checkbox", { name: "ES256" }));
    await user.clear(screen.getByLabelText("Clock skew (seconds)"));
    await user.type(screen.getByLabelText("Clock skew (seconds)"), "30");
    await user.click(screen.getByLabelText(/Paste a JWKS/));
    fireEvent.change(screen.getByLabelText("JWKS JSON"), { target: { value: JSON.stringify(JWKS) } });
    await user.click(screen.getByRole("button", { name: "Create issuer" }));
    await waitFor(() =>
      expect(create).toHaveBeenCalledWith(ENV_ID, {
        name: "Auth0",
        description: null,
        issuer: "https://idp.example.com/",
        audiences: ["orders-api"],
        algorithms: ["RS256", "ES256"],
        clock_skew_seconds: 30,
        jwks_source: "inline",
        jwks: JWKS,
      }),
    );
    expect(nav.push).toHaveBeenCalledWith("/jwt-issuers");
  });

  it("validates the JWKS JSON and the clock skew range before calling the API", async () => {
    const user = userEvent.setup();
    const create = vi.spyOn(api, "createJwtIssuer");
    renderWithWorkspace(<IssuerEditor mode="create" />);
    await fillBasics(user);
    await user.clear(screen.getByLabelText("Clock skew (seconds)"));
    await user.type(screen.getByLabelText("Clock skew (seconds)"), "301");
    await user.click(screen.getByLabelText(/Paste a JWKS/));
    fireEvent.change(screen.getByLabelText("JWKS JSON"), { target: { value: "{not json" } });
    await user.click(screen.getByRole("button", { name: "Create issuer" }));
    expect(await screen.findByText("This is not valid JSON.")).toBeInTheDocument();
    expect(screen.getByText("Must be at most 300.")).toBeInTheDocument();
    expect(create).not.toHaveBeenCalled();
  });

  it("requires an https JWKS URL", async () => {
    const user = userEvent.setup();
    renderWithWorkspace(<IssuerEditor mode="create" />);
    await fillBasics(user);
    await user.type(screen.getByLabelText("JWKS URL"), "http://idp.example.com/jwks");
    await user.click(screen.getByRole("button", { name: "Create issuer" }));
    expect(await screen.findByText("The JWKS URL must start with https://.")).toBeInTheDocument();
  });

  it("maps jwks_fetch_failed to the URL field with the reason in plain language", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "createJwtIssuer").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "jwks_fetch_failed",
        message: "The JWKS could not be fetched.",
        fields: { jwks_url: ["The JWKS could not be fetched."] },
        details: { reason: "resolves_to_denied_range" },
      }),
    );
    renderWithWorkspace(<IssuerEditor mode="create" />);
    await fillBasics(user);
    await user.type(screen.getByLabelText("JWKS URL"), "https://internal.example.com/jwks");
    await user.click(screen.getByRole("button", { name: "Create issuer" }));
    expect(
      await screen.findByText("The JWKS could not be fetched. This host resolves to a denied address range."),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("JWKS URL")).toHaveAttribute("aria-invalid", "true");
  });
});

describe("IssuerEditor: edit", () => {
  beforeEach(() => {
    nav.params = { issuerId: issuer().id };
  });

  it("shows stored keys and refreshes them with a result", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getJwtIssuer").mockResolvedValue({ data: issuer() });
    const refresh = vi.spyOn(api, "refreshJwtIssuerKeys").mockResolvedValue({
      data: issuer({
        version: 5,
        jwks_digest: "b".repeat(64),
        jwks_key_count: 2,
        jwks: {
          keys: [
            { kty: "RSA", kid: "key-1", alg: "RS256", use: "sig", n: "abc", e: "AQAB" },
            { kty: "RSA", kid: "key-2", alg: "RS256", use: "sig", n: "def", e: "AQAB" },
          ],
        },
      }),
    });
    const update = vi.spyOn(api, "updateJwtIssuer").mockResolvedValue({ data: issuer({ version: 6 }) });
    renderWithWorkspace(<IssuerEditor mode="edit" />);
    const keys = within(await screen.findByRole("table", { name: "Signing keys of Auth0" }));
    expect(keys.getByText("key-1")).toBeInTheDocument();
    expect(keys.getByText("RS256")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Refresh keys" }));
    await waitFor(() => expect(refresh).toHaveBeenCalledWith(issuer().id));
    expect(await screen.findByTestId("refresh-result")).toHaveTextContent("Fetched 2 keys. The keys changed");
    expect(screen.getByText("key-2")).toBeInTheDocument();

    // The refresh bumped the version; a save uses it and does not resend the unchanged URL.
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(update).toHaveBeenCalled());
    const body = update.mock.calls[0][1];
    expect(body.version).toBe(5);
    expect(body).not.toHaveProperty("jwks_url");
    expect(body).not.toHaveProperty("jwks");
  });

  it("reports a failed refresh and keeps the stored keys", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getJwtIssuer").mockResolvedValue({ data: issuer() });
    vi.spyOn(api, "refreshJwtIssuerKeys").mockRejectedValue(
      new ApiError({
        status: 422,
        code: "jwks_fetch_failed",
        message: "The JWKS could not be fetched.",
        fields: { jwks_url: ["The JWKS could not be fetched."] },
        details: { reason: "timeout" },
      }),
    );
    renderWithWorkspace(<IssuerEditor mode="edit" />);
    await user.click(await screen.findByRole("button", { name: "Refresh keys" }));
    const result = await screen.findByTestId("refresh-result");
    expect(result).toHaveTextContent("Could not refresh the keys. The stored keys are kept.");
    expect(result).toHaveTextContent("did not answer within 5 seconds");
    expect(screen.getByText("key-1")).toBeInTheDocument();
  });

  it("offers no refresh for pasted JWKS and keeps them when the textarea is empty", async () => {
    const user = userEvent.setup();
    vi.spyOn(api, "getJwtIssuer").mockResolvedValue({ data: issuer({ jwks_source: "inline", jwks_url: null }) });
    const update = vi.spyOn(api, "updateJwtIssuer").mockResolvedValue({ data: issuer() });
    renderWithWorkspace(<IssuerEditor mode="edit" />);
    expect(await screen.findByText(/Leave empty to keep the 1 stored key/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Refresh keys" })).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(update).toHaveBeenCalled());
    expect(update.mock.calls[0][1]).not.toHaveProperty("jwks");
  });

  it("lists the routes that use the issuer", async () => {
    vi.spyOn(api, "getJwtIssuer").mockResolvedValue({ data: issuer({ route_count: 1 }) });
    vi.spyOn(api, "listRoutes").mockResolvedValue(page([route({ auth: "jwt", jwt_issuer_id: issuer().id })]));
    renderWithWorkspace(<IssuerEditor mode="edit" />);
    expect(await screen.findByRole("link", { name: "/v1" })).toBeInTheDocument();
  });

  it("is read-only for viewers", async () => {
    vi.spyOn(api, "getJwtIssuer").mockResolvedValue({ data: issuer() });
    renderWithWorkspace(<IssuerEditor mode="edit" />, { role: "viewer" });
    expect(await screen.findByLabelText("Issuer (iss)")).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Refresh keys" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Save changes" })).not.toBeInTheDocument();
  });
});
