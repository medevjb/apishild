import { describe, expect, it } from "vitest";

import {
  ROUTE_PATH_PATTERN,
  gatewayUrl,
  isValidRoutePath,
  prefixRewriteProblems,
  rewriteExample,
  routePathProblems,
} from "./route-path";

describe("routePathProblems (RoutePath grammar)", () => {
  it.each([
    ["/", "prefix"],
    ["/", "exact"],
    ["/api", "prefix"],
    ["/api/users", "prefix"],
    ["/v1/orders/a.b_c~d-e", "exact"],
    ["/api/users/", "exact"],
    ["/.well-known", "prefix"],
    ["/a..b", "exact"],
  ] as const)("accepts %s with %s", (path, match) => {
    expect(routePathProblems(path, match)).toEqual([]);
    expect(ROUTE_PATH_PATTERN.test(path)).toBe(true);
  });

  it.each([
    ["", "Enter a path."],
    ["api", "must start with “/”"],
    ["/api users", "a space is not allowed"],
    ["/api%20x", "“%” is not allowed"],
    ["/api?x=1", "“?” is not allowed"],
    ["/api#frag", "“#” is not allowed"],
    ["/api;x", "“;” is not allowed"],
    ["/a\\b", "“\\” is not allowed"],
    ["/a//b", "empty segment"],
    ["/a/./b", "“.” or “..” segments"],
    ["/a/..", "“.” or “..” segments"],
    ["/..", "“.” or “..” segments"],
  ])("rejects %j", (path, message) => {
    const problems = routePathProblems(path, "exact");
    expect(problems.length).toBeGreaterThan(0);
    expect(problems.join(" ")).toContain(message);
  });

  it("rejects a trailing slash only for prefix matching", () => {
    expect(isValidRoutePath("/api/", "exact")).toBe(true);
    expect(routePathProblems("/api/", "prefix")[0]).toContain("must not end with “/”");
  });

  it("rejects paths longer than 512 characters", () => {
    const path = `/${"a".repeat(512)}`;
    expect(routePathProblems(path, "exact")[0]).toContain("at most 512");
    expect(isValidRoutePath(`/${"a".repeat(511)}`, "exact")).toBe(true);
  });

  it("is case-sensitive and allows upper case", () => {
    expect(isValidRoutePath("/API/Users", "prefix")).toBe(true);
  });
});

describe("prefixRewriteProblems (PrefixRewrite grammar)", () => {
  it("accepts an empty rewrite (not set)", () => {
    expect(prefixRewriteProblems("", "/api", "prefix")).toEqual([]);
  });

  it("only allows rewrites with prefix matching", () => {
    expect(prefixRewriteProblems("/v2", "/api", "exact")[0]).toContain("only be used with prefix");
  });

  it("accepts '/' (strip) and plain paths", () => {
    expect(prefixRewriteProblems("/", "/api", "prefix")).toEqual([]);
    expect(prefixRewriteProblems("/internal/v2", "/api", "prefix")).toEqual([]);
  });

  it("rejects trailing slashes, equality with the path and bad characters", () => {
    expect(prefixRewriteProblems("/v2/", "/api", "prefix")[0]).toContain("must not end with “/”");
    expect(prefixRewriteProblems("/api", "/api", "prefix")[0]).toContain("must differ");
    expect(prefixRewriteProblems("/v2?x", "/api", "prefix")[0]).toContain("not allowed");
    expect(prefixRewriteProblems("/a/../b", "/api", "prefix")[0]).toContain("segments");
  });
});

describe("gateway URL preview", () => {
  it("uses the environment's gateway hostname and port 8080", () => {
    expect(gatewayUrl("dev.payments.acme.localhost", "/api/users")).toBe(
      "http://dev.payments.acme.localhost:8080/api/users",
    );
  });

  it("rewrites the matched prefix", () => {
    expect(rewriteExample("/api", "/", "/api/x")).toBe("/x");
    expect(rewriteExample("/api", "/", "/api")).toBe("/");
    expect(rewriteExample("/api", "/internal", "/api/x")).toBe("/internal/x");
    expect(rewriteExample("/api", "/internal", "/api")).toBe("/internal");
    expect(rewriteExample("/", "/v1", "/x")).toBe("/v1/x");
  });
});
