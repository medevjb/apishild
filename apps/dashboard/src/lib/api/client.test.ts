// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { apiRequest, buildUrl, setUnauthorizedHandler } from "./client";
import { ApiError } from "./errors";

type Call = { url: string; init: RequestInit };

function json(status: number, body: unknown, extra: Record<string, string> = {}) {
  return new Response(body === undefined ? null : JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json", ...extra },
  });
}

function clearCookies() {
  for (const c of document.cookie.split(";")) {
    const name = c.split("=")[0]?.trim();
    if (name) document.cookie = `${name}=; Max-Age=0; Path=/`;
  }
}

let calls: Call[];
let responses: Array<(call: Call) => Response>;

beforeEach(() => {
  clearCookies();
  calls = [];
  responses = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (url: string, init: RequestInit) => {
      const call = { url, init };
      calls.push(call);
      const next = responses.shift();
      if (!next) throw new Error(`Unexpected fetch ${url}`);
      return next(call);
    }),
  );
});

afterEach(() => {
  vi.unstubAllGlobals();
  setUnauthorizedHandler(null);
});

const header = (call: Call, name: string) => (call.init.headers as Record<string, string>)[name];

describe("apiRequest", () => {
  it("sends Accept: application/json, same-origin credentials and no XSRF header on GET", async () => {
    document.cookie = "XSRF-TOKEN=abc";
    responses.push(() => json(200, { data: { ok: true } }));
    await expect(apiRequest("/api/v1/me")).resolves.toEqual({ data: { ok: true } });
    expect(calls[0].url).toBe("/api/v1/me");
    expect(header(calls[0], "Accept")).toBe("application/json");
    expect(header(calls[0], "X-XSRF-TOKEN")).toBeUndefined();
    expect(calls[0].init.credentials).toBe("same-origin");
  });

  it("sends the decoded XSRF-TOKEN cookie as X-XSRF-TOKEN on mutations", async () => {
    document.cookie = `XSRF-TOKEN=${encodeURIComponent("tok+en/=")}`;
    responses.push(() => json(201, { data: { id: "1" } }));
    await apiRequest("/api/v1/organizations/o/projects", { method: "POST", body: { name: "A", slug: "a" } });
    expect(header(calls[0], "X-XSRF-TOKEN")).toBe("tok+en/=");
    expect(header(calls[0], "Content-Type")).toBe("application/json");
    expect(calls[0].init.body).toBe(JSON.stringify({ name: "A", slug: "a" }));
  });

  it("fetches /sanctum/csrf-cookie first when no XSRF cookie exists", async () => {
    responses.push(() => {
      document.cookie = "XSRF-TOKEN=fresh";
      return new Response(null, { status: 204 });
    });
    responses.push(() => new Response(null, { status: 204 }));
    await apiRequest("/api/v1/memberships/m", { method: "DELETE" });
    expect(calls.map((c) => c.url)).toEqual(["/sanctum/csrf-cookie", "/api/v1/memberships/m"]);
    expect(header(calls[1], "X-XSRF-TOKEN")).toBe("fresh");
  });

  it("on 419 refreshes the CSRF cookie and retries exactly once", async () => {
    document.cookie = "XSRF-TOKEN=old";
    responses.push(() => json(419, { error: { code: "csrf_token_mismatch", message: "x", request_id: "r" } }));
    responses.push(() => {
      document.cookie = "XSRF-TOKEN=new";
      return new Response(null, { status: 204 });
    });
    responses.push(() => json(200, { data: { id: "p" } }));
    await expect(
      apiRequest("/api/v1/projects/p", { method: "PATCH", body: { name: "B", version: 1 } }),
    ).resolves.toEqual({ data: { id: "p" } });
    expect(calls.map((c) => c.url)).toEqual(["/api/v1/projects/p", "/sanctum/csrf-cookie", "/api/v1/projects/p"]);
    expect(header(calls[2], "X-XSRF-TOKEN")).toBe("new");
  });

  it("does not loop: a second 419 is thrown as an ApiError", async () => {
    document.cookie = "XSRF-TOKEN=old";
    const mismatch = () => json(419, { error: { code: "csrf_token_mismatch", message: "x", request_id: "r" } });
    responses.push(mismatch, () => new Response(null, { status: 204 }), mismatch);
    await expect(apiRequest("/api/v1/projects/p", { method: "DELETE" })).rejects.toMatchObject({
      status: 419,
      code: "csrf_token_mismatch",
    });
    expect(calls).toHaveLength(3);
  });

  it("calls the unauthorized handler on 401 and throws", async () => {
    const handler = vi.fn();
    setUnauthorizedHandler(handler);
    responses.push(() => json(401, { error: { code: "unauthenticated", message: "Unauthenticated.", request_id: "r" } }));
    await expect(apiRequest("/api/v1/me")).rejects.toBeInstanceOf(ApiError);
    expect(handler).toHaveBeenCalledTimes(1);
    expect(handler.mock.calls[0][0]).toMatchObject({ status: 401, code: "unauthenticated" });
  });

  it("skips the unauthorized handler when asked (login/logout)", async () => {
    const handler = vi.fn();
    setUnauthorizedHandler(handler);
    document.cookie = "XSRF-TOKEN=t";
    responses.push(() => json(401, { error: { code: "unauthenticated", message: "x", request_id: "r" } }));
    await expect(
      apiRequest("/api/v1/auth/logout", { method: "POST", skipUnauthorizedHandler: true }),
    ).rejects.toMatchObject({ status: 401 });
    expect(handler).not.toHaveBeenCalled();
  });

  it("does not call the unauthorized handler for 403", async () => {
    const handler = vi.fn();
    setUnauthorizedHandler(handler);
    responses.push(() => json(403, { error: { code: "forbidden", message: "No.", request_id: "r" } }));
    await expect(apiRequest("/api/v1/organizations/o")).rejects.toMatchObject({ status: 403, code: "forbidden" });
    expect(handler).not.toHaveBeenCalled();
  });

  it("returns undefined for 204", async () => {
    document.cookie = "XSRF-TOKEN=t";
    responses.push(() => new Response(null, { status: 204 }));
    await expect(apiRequest("/api/v1/projects/p", { method: "DELETE" })).resolves.toBeUndefined();
  });

  it("wraps transport failures as network_error", async () => {
    responses.push(() => {
      throw new TypeError("Failed to fetch");
    });
    await expect(apiRequest("/api/v1/me")).rejects.toMatchObject({ status: 0, code: "network_error" });
  });
});

describe("buildUrl", () => {
  it("adds defined query parameters only", () => {
    expect(buildUrl("/api/v1/x", { limit: 25, cursor: undefined, q: "", role: "owner" })).toBe(
      "/api/v1/x?limit=25&role=owner",
    );
  });

  it("rejects non same-origin paths", () => {
    expect(() => buildUrl("https://evil.example/api")).toThrow();
    expect(() => buildUrl("//evil.example/api")).toThrow();
  });
});
