// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { api, deploymentPath } from "./endpoints";

const deployment = { id: "0193a6b2-0000-7000-8000-000000000001", state: "queued" };

beforeEach(() => {
  document.cookie = "XSRF-TOKEN=tok";
});
afterEach(() => vi.unstubAllGlobals());

describe("deploymentPath", () => {
  it("uses only the path of a deployment Location (absolute or relative)", () => {
    expect(deploymentPath("http://127.0.0.1:8000/api/v1/deployments/abc-1", "x")).toBe("/api/v1/deployments/abc-1");
    expect(deploymentPath("/api/v1/deployments/abc-1", "x")).toBe("/api/v1/deployments/abc-1");
  });

  it("ignores locations that are not deployment paths", () => {
    expect(deploymentPath("https://evil.example/steal", "d1")).toBe("/api/v1/deployments/d1");
    expect(deploymentPath("/api/v1/deployments/a/../../me", "d1")).toBe("/api/v1/deployments/d1");
    expect(deploymentPath(null, "d1")).toBe("/api/v1/deployments/d1");
  });
});

describe("publishConfiguration", () => {
  it("sends the Idempotency-Key and returns Location and Retry-After from the 202", async () => {
    const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>(async () =>
      new Response(JSON.stringify({ data: deployment }), {
        status: 202,
        headers: {
          "Content-Type": "application/json",
          Location: "/api/v1/deployments/0193a6b2-0000-7000-8000-000000000001",
          "Retry-After": "1",
        },
      }),
    );
    vi.stubGlobal("fetch", fetchMock);
    const result = await api.publishConfiguration("env-1", { note: "n" }, "key-123");
    const [url, init] = fetchMock.mock.calls[0];
    expect(url).toBe("/api/v1/environments/env-1/configurations/publish");
    const headers = init.headers as Record<string, string>;
    expect(headers["Idempotency-Key"]).toBe("key-123");
    expect(headers["X-XSRF-TOKEN"]).toBe("tok");
    expect(init.body).toBe(JSON.stringify({ note: "n" }));
    expect(result.retryAfterSeconds).toBe(1);
    expect(result.location).toBe("/api/v1/deployments/0193a6b2-0000-7000-8000-000000000001");
    expect(result.deployment.id).toBe(deployment.id);
  });
});
