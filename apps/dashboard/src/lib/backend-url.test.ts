import { describe, expect, it } from "vitest";
import { resolveBackendUrl } from "./backend-url";

describe("resolveBackendUrl", () => {
  it("defaults to the loopback management port", () => {
    expect(resolveBackendUrl(undefined)).toBe("http://127.0.0.1:8000");
    expect(resolveBackendUrl("  ")).toBe("http://127.0.0.1:8000");
  });

  it("accepts a Docker DNS origin and normalises a trailing slash", () => {
    expect(resolveBackendUrl("http://backend:8000/")).toBe("http://backend:8000");
  });

  it.each([
    ["not a url", /not a valid URL/],
    ["file:///etc/passwd", /http or https/],
    ["http://user:pass@backend:8000", /credentials/],
    ["http://backend:8000/api", /origin without path/],
    ["http://backend:8000?x=1", /origin without path/],
  ])("rejects %s", (input, message) => {
    expect(() => resolveBackendUrl(input)).toThrow(message);
  });
});
