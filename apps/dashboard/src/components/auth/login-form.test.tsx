// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { LoginForm } from "./login-form";

function renderForm() {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <LoginForm />
    </QueryClientProvider>,
  );
}

const respond = (status: number, body: unknown, headers: Record<string, string> = {}) =>
  new Response(body === undefined ? null : JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json", ...headers },
  });

let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
  fetchMock = vi.fn();
  vi.stubGlobal("fetch", fetchMock);
});
afterEach(() => vi.unstubAllGlobals());

describe("LoginForm", () => {
  it("validates on submit with accessible inline errors and makes no request", async () => {
    renderForm();
    await userEvent.click(screen.getByRole("button", { name: "Sign in" }));
    expect(await screen.findByText("Enter your email address.")).toBeInTheDocument();
    expect(screen.getByLabelText("Email")).toHaveAttribute("aria-invalid", "true");
    expect(screen.getByText("Enter your password.")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("shows invalid_credentials inline", async () => {
    fetchMock.mockImplementation(async (url: string) => {
      if (url === "/sanctum/csrf-cookie") {
        document.cookie = "XSRF-TOKEN=t";
        return new Response(null, { status: 204 });
      }
      return respond(422, {
        error: { code: "invalid_credentials", message: "These credentials do not match.", request_id: "r", fields: {} },
      });
    });
    renderForm();
    await userEvent.type(screen.getByLabelText("Email"), "ada@example.test");
    await userEvent.type(screen.getByLabelText("Password"), "wrong");
    await userEvent.click(screen.getByRole("button", { name: "Sign in" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Email or password is incorrect.");
    const loginCall = fetchMock.mock.calls.find(([url]) => url === "/api/v1/auth/login");
    expect(loginCall?.[1].headers["X-XSRF-TOKEN"]).toBe("t");
  });

  it("shows the throttle message on 429", async () => {
    fetchMock.mockImplementation(async (url: string) => {
      if (url === "/sanctum/csrf-cookie") return new Response(null, { status: 204 });
      return respond(429, { error: { code: "rate_limited", message: "Too many.", request_id: "r" } }, { "Retry-After": "60" });
    });
    renderForm();
    await userEvent.type(screen.getByLabelText("Email"), "ada@example.test");
    await userEvent.type(screen.getByLabelText("Password"), "pw");
    await userEvent.click(screen.getByRole("button", { name: "Sign in" }));
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("Too many sign-in attempts."));
    expect(screen.getByRole("alert")).toHaveTextContent("Try again in 60 seconds.");
  });
});
