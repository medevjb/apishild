import { describe, expect, it } from "vitest";

import { loginUrl, safeNextPath } from "./safe-next";

describe("safeNextPath", () => {
  it.each([
    ["/settings/members", "/settings/members"],
    ["/settings?tab=x#a", "/settings?tab=x#a"],
  ])("keeps same-origin path %s", (input, expected) => {
    expect(safeNextPath(input)).toBe(expected);
  });

  it.each([null, "", "https://evil.example", "//evil.example", "/\\evil.example", "javascript:alert(1)", "/login", "/login?next=/x", "relative", "/a\nb"])(
    "falls back to / for %j",
    (input) => {
      expect(safeNextPath(input)).toBe("/");
    },
  );
});

describe("loginUrl", () => {
  it("encodes the current location as next", () => {
    expect(loginUrl("/settings/projects?x=1")).toBe("/login?next=%2Fsettings%2Fprojects%3Fx%3D1");
  });
  it("omits next for the root and unsafe values", () => {
    expect(loginUrl("/")).toBe("/login");
    expect(loginUrl("//evil")).toBe("/login");
  });
});
