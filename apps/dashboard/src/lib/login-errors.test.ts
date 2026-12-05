import { describe, expect, it } from "vitest";

import { ApiError } from "./api/errors";
import { describeLoginError } from "./login-errors";

describe("describeLoginError", () => {
  it("shows one generic message for invalid_credentials", () => {
    const view = describeLoginError(new ApiError({ status: 422, code: "invalid_credentials", message: "These credentials do not match." }));
    expect(view.summary).toBe("Email or password is incorrect.");
    expect(view.fields).toEqual({});
  });

  it("maps validation field errors to inputs", () => {
    const view = describeLoginError(
      new ApiError({ status: 422, code: "validation_failed", message: "x", fields: { email: ["Bad email."] } }),
    );
    expect(view.fields.email).toBe("Bad email.");
  });

  it("explains throttling with Retry-After", () => {
    const view = describeLoginError(new ApiError({ status: 429, code: "rate_limited", message: "x", retryAfter: 30 }));
    expect(view.summary).toMatch(/Too many/);
    expect(view.detail).toBe("Try again in 30 seconds.");
  });
});
