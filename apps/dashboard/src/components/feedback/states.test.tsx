// @vitest-environment jsdom
import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import { ApiError } from "@/lib/api/errors";

import { ErrorState } from "./states";

describe("ErrorState", () => {
  it("renders an explicit permission state for 403", () => {
    render(
      <ErrorState
        error={new ApiError({ status: 403, code: "forbidden", message: "You do not have permission to perform this action." })}
        role="viewer"
      />,
    );
    expect(screen.getByRole("alert")).toHaveTextContent("You don't have permission");
    expect(screen.getByRole("alert")).toHaveTextContent("Your role: Viewer.");
  });

  it("renders a not-found state for 404", () => {
    render(<ErrorState error={new ApiError({ status: 404, code: "not_found", message: "Resource not found." })} />);
    expect(screen.getByRole("alert")).toHaveTextContent("Not found");
  });

  it("shows the API message, request ID and a retry button otherwise", () => {
    render(
      <ErrorState
        error={new ApiError({ status: 500, code: "server_error", message: "Server error.", requestId: "req-12345678" })}
        onRetry={() => {}}
      />,
    );
    expect(screen.getByText("Server error.")).toBeInTheDocument();
    expect(screen.getByText("req-12345678")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /retry/i })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Copy request ID" })).toBeInTheDocument();
  });
});
