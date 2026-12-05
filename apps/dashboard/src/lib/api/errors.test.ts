import { describe, expect, it } from "vitest";

import { ApiError, apiErrorFromResponse } from "./errors";

const headers = (values: Record<string, string> = {}) => new Headers(values);

describe("apiErrorFromResponse", () => {
  it("parses the documented error envelope", () => {
    const error = apiErrorFromResponse(
      422,
      {
        error: {
          code: "validation_failed",
          message: "The given data was invalid.",
          request_id: "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11",
          fields: { slug: ["The slug has already been taken."] },
          details: {},
        },
      },
      headers(),
    );
    expect(error).toBeInstanceOf(ApiError);
    expect(error.status).toBe(422);
    expect(error.code).toBe("validation_failed");
    expect(error.message).toBe("The given data was invalid.");
    expect(error.requestId).toBe("0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11");
    expect(error.fields).toEqual({ slug: ["The slug has already been taken."] });
  });

  it("exposes current_version for stale_version conflicts", () => {
    const error = apiErrorFromResponse(
      409,
      { error: { code: "stale_version", message: "Changed.", request_id: "r-12345678", details: { current_version: 4 } } },
      headers(),
    );
    expect(error.code).toBe("stale_version");
    expect(error.currentVersion).toBe(4);
  });

  it("reads Retry-After seconds on 429", () => {
    const error = apiErrorFromResponse(
      429,
      { error: { code: "rate_limited", message: "Too many attempts.", request_id: "r-12345678" } },
      headers({ "Retry-After": "42" }),
    );
    expect(error.retryAfter).toBe(42);
  });

  it("falls back to status-based codes for non-envelope bodies (e.g. an HTML 502)", () => {
    const error = apiErrorFromResponse(502, "<html>Bad gateway</html>", headers({ "X-Request-Id": "abcdefgh" }));
    expect(error.code).toBe("server_error");
    expect(error.requestId).toBe("abcdefgh");
    expect(error.message).toMatch(/server/i);
  });

  it("maps a bare 419 to csrf_token_mismatch and 403 to forbidden", () => {
    expect(apiErrorFromResponse(419, undefined, headers()).code).toBe("csrf_token_mismatch");
    expect(apiErrorFromResponse(403, {}, headers()).code).toBe("forbidden");
  });

  it("ignores malformed fields entries", () => {
    const error = apiErrorFromResponse(
      422,
      { error: { code: "validation_failed", message: "x", request_id: "r", fields: { a: "one", b: [1, "two"] } } },
      headers(),
    );
    expect(error.fields).toEqual({ a: ["one"], b: ["two"] });
  });
});
