import { describe, expect, it } from "vitest";

import { routeSchema, serviceSchema, upstreamHostProblem } from "./validation";

describe("upstreamHostProblem", () => {
  it.each(["upstream-rest", "api.example.com", "10.0.0.1", "8.8.8.8"])("accepts %s", (host) => {
    expect(upstreamHostProblem(host)).toBeNull();
  });
  it.each([
    ["", "Enter a host"],
    ["API.example.com", "lower-case"],
    ["http://x", "scheme"],
    ["x:80", "Port field"],
    ["x.", "trailing dot"],
    ["01.2.3.4", "IP address"],
    ["1.2.3", "IP address"],
    ["300.1.1.1", "IP address"],
    ["under_score", "lower-case host name"],
  ])("rejects %j", (host, text) => {
    expect(upstreamHostProblem(host)).toContain(text);
  });
});

const target = { host: "upstream-rest", port: 8080, weight: 100 };
const healthCheck = { path: "/healthz", interval_seconds: 10, timeout_ms: 2000, healthy_threshold: 2, unhealthy_threshold: 3 };
const service = {
  name: "orders",
  description: "",
  connect_timeout_ms: 2000,
  request_timeout_ms: 15000,
  targets: [target],
  health_check_enabled: false,
  health_check: healthCheck,
};

describe("serviceSchema", () => {
  it("accepts a valid service", () => {
    expect(serviceSchema.safeParse(service).success).toBe(true);
  });
  it("bounds timeouts, ports, weights and target count", () => {
    expect(serviceSchema.safeParse({ ...service, connect_timeout_ms: 99 }).success).toBe(false);
    expect(serviceSchema.safeParse({ ...service, request_timeout_ms: 300001 }).success).toBe(false);
    expect(serviceSchema.safeParse({ ...service, targets: [{ ...target, port: 5432 }] }).success).toBe(false);
    expect(serviceSchema.safeParse({ ...service, targets: [{ ...target, weight: 0 }] }).success).toBe(false);
    expect(serviceSchema.safeParse({ ...service, targets: [] }).success).toBe(false);
    expect(serviceSchema.safeParse({ ...service, targets: Array(17).fill(target).map((t, i) => ({ ...t, port: 9000 + i })) }).success).toBe(false);
  });
  it("rejects duplicate host:port pairs", () => {
    const result = serviceSchema.safeParse({ ...service, targets: [target, target] });
    expect(result.success).toBe(false);
    expect(result.error?.issues[0].path).toEqual(["targets", 1, "host"]);
  });
});

const route = {
  name: "users",
  description: "",
  service_id: "s1",
  methods: ["GET"],
  path_match: "prefix" as const,
  path: "/api",
  priority: 0,
  prefix_rewrite: "",
  auth: "none" as const,
  jwt_issuer_id: "",
  policy_rate_limit: "",
  policy_ip: "",
  policy_cors: "",
  policy_webhook: "",
  retries_enabled: false,
  num_retries: 2,
  per_try_timeout_ms: 2000,
};

describe("routeSchema", () => {
  it("accepts a valid route", () => {
    expect(routeSchema.safeParse(route).success).toBe(true);
    expect(routeSchema.safeParse({ ...route, methods: ["*"] }).success).toBe(true);
  });
  it("rejects Any combined with methods, bad paths, bad rewrites and priority out of range", () => {
    expect(routeSchema.safeParse({ ...route, methods: ["*", "GET"] }).success).toBe(false);
    expect(routeSchema.safeParse({ ...route, methods: [] }).success).toBe(false);
    expect(routeSchema.safeParse({ ...route, path: "/api/" }).success).toBe(false);
    expect(routeSchema.safeParse({ ...route, path_match: "exact", prefix_rewrite: "/v2" }).success).toBe(false);
    expect(routeSchema.safeParse({ ...route, priority: 1001 }).success).toBe(false);
  });
});
