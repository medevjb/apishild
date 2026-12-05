import { describe, expect, it } from "vitest";

import { ApiError } from "./api/errors";
import { shouldRetry } from "./query-client";

const err = (status: number) => new ApiError({ status, code: "x", message: "x" });

describe("shouldRetry", () => {
  it("retries network and 5xx failures up to twice", () => {
    expect(shouldRetry(0, err(0))).toBe(true);
    expect(shouldRetry(1, err(503))).toBe(true);
    expect(shouldRetry(2, err(503))).toBe(false);
  });
  it.each([401, 403, 404, 409, 422, 429])("never retries %i", (status) => {
    expect(shouldRetry(0, err(status))).toBe(false);
  });
});
