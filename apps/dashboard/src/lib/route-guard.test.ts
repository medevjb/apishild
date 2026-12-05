import { describe, expect, it } from "vitest";

import { guardRequest, isPublicPath } from "./route-guard";

describe("guardRequest", () => {
  it("redirects protected pages to /login with next when there is no session cookie", () => {
    expect(guardRequest("/settings/members", "?a=1", false)).toEqual({
      type: "redirect",
      location: "/login?next=%2Fsettings%2Fmembers%3Fa%3D1",
    });
    expect(guardRequest("/", "", false)).toEqual({ type: "redirect", location: "/login" });
  });

  it("lets requests with a session cookie through (the API still authorizes)", () => {
    expect(guardRequest("/settings", "", true)).toEqual({ type: "next" });
  });

  it.each(["/login", "/healthz", "/_next/static/chunk.js", "/api/v1/me", "/sanctum/csrf-cookie", "/favicon.ico", "/logo.svg"])(
    "never guards public path %s",
    (path) => {
      expect(isPublicPath(path)).toBe(true);
      expect(guardRequest(path, "", false)).toEqual({ type: "next" });
    },
  );
});
