import { request as httpRequest } from "node:http";
import { randomUUID } from "node:crypto";
import { expect, test, type APIRequestContext, type BrowserContext, type Page } from "@playwright/test";

// Phase 2 gate (PRD §11): register upstream, create route, validate/publish and
// send real traffic through Envoy; route collision rejected; rollback restores
// the previous routing. Everything goes through the real dashboard proxy,
// Laravel, the reconciler and Envoy. The "invalid config never replaces the
// working version" check runs in CI against the same Envoy via the backend's
// live gateway test group (see .github/workflows/ci.yml).
//
// Needs a freshly seeded stack with nothing published yet (CI always starts
// from empty volumes). It mutates the acme storefront dev environment.

const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const BASE_URL = process.env.E2E_BASE_URL ?? "http://localhost:3000";
const GATEWAY_PORT = Number(process.env.E2E_GATEWAY_PORT ?? 8080);
const FIRST_PARTY = { Accept: "application/json", Origin: BASE_URL, Referer: `${BASE_URL}/` };

type Json = Record<string, unknown>;
type Deployment = { id: string; state: string; reason: string | null; message: string | null };

test.describe.configure({ mode: "serial", timeout: 120_000 }); // publishes wait up to 90 s for the reconciler
test.skip(({ isMobile }) => isMobile, "gateway gate runs once, on desktop");

/** Sends a request to Envoy on loopback with an explicit Host header. */
function gateway(path: string, host: string, method = "GET", body?: string): Promise<{ status: number; body: string }> {
  return new Promise((resolve, reject) => {
    const req = httpRequest(
      {
        host: "127.0.0.1",
        port: GATEWAY_PORT,
        path,
        method,
        headers: { Host: host, ...(body ? { "Content-Type": "application/json", "Content-Length": Buffer.byteLength(body) } : {}) },
        timeout: 5000,
      },
      (res) => {
        let data = "";
        res.on("data", (chunk) => (data += chunk));
        res.on("end", () => resolve({ status: res.statusCode ?? 0, body: data }));
      },
    );
    req.on("error", reject);
    req.on("timeout", () => req.destroy(new Error("gateway request timed out")));
    if (body) req.write(body);
    req.end();
  });
}

async function signIn(page: Page, email: string): Promise<void> {
  await page.goto("/login");
  await page.getByLabel("Email").fill(email);
  await page.getByLabel("Password").fill(PASSWORD);
  await page.getByRole("button", { name: "Sign in" }).click();
  await expect(page).not.toHaveURL(/\/login/);
}

async function writeHeaders(context: BrowserContext, extra: Record<string, string> = {}): Promise<Record<string, string>> {
  const cookie = (await context.cookies()).find((c) => c.name === "XSRF-TOKEN");
  expect(cookie, "XSRF-TOKEN cookie").toBeDefined();
  return { ...FIRST_PARTY, "X-XSRF-TOKEN": decodeURIComponent(cookie!.value), ...extra };
}

async function getJson(api: APIRequestContext, path: string): Promise<Json> {
  const res = await api.get(path, { headers: FIRST_PARTY });
  expect(res.status(), `GET ${path}`).toBe(200);
  return (await res.json()) as Json;
}

async function waitForTerminal(api: APIRequestContext, deploymentId: string): Promise<Deployment> {
  const deadline = Date.now() + 90_000;
  for (;;) {
    const body = (await getJson(api, `/api/v1/deployments/${deploymentId}`)) as { data: Deployment };
    if (["applied", "failed", "superseded"].includes(body.data.state)) return body.data;
    if (Date.now() > deadline) throw new Error(`deployment ${deploymentId} stuck in ${body.data.state}`);
    await new Promise((r) => setTimeout(r, 1000));
  }
}

async function publish(page: Page, context: BrowserContext, environmentId: string): Promise<Deployment> {
  const res = await page.request.post(`/api/v1/environments/${environmentId}/configurations/publish`, {
    headers: await writeHeaders(context, { "Idempotency-Key": randomUUID() }),
    data: {},
  });
  expect(res.status(), await res.text()).toBe(202);
  const accepted = (await res.json()) as { data: Deployment };
  return waitForTerminal(page.request, accepted.data.id);
}

let environmentId = "";
let gatewayHost = "";
let restServiceId = "";
let firstVersionId = "";

test("owner publishes the seeded dev config and real traffic flows through Envoy", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  const me = (await getJson(page.request, "/api/v1/me")) as { data: { memberships: { organization: { id: string } }[] } };
  const orgId = me.data.memberships[0].organization.id;

  const projects = (await getJson(page.request, `/api/v1/organizations/${orgId}/projects`)) as { data: { id: string; slug: string }[] };
  const project = projects.data.find((p) => p.slug === "storefront");
  expect(project, "seeded storefront project").toBeDefined();

  const envs = (await getJson(page.request, `/api/v1/projects/${project!.id}/environments`)) as {
    data: { id: string; slug: string; gateway_hostname: string }[];
  };
  const dev = envs.data.find((e) => e.slug === "dev");
  expect(dev, "seeded dev environment").toBeDefined();
  environmentId = dev!.id;
  gatewayHost = dev!.gateway_hostname;
  expect(gatewayHost).toBe("dev.storefront.acme.localhost");

  const services = (await getJson(page.request, `/api/v1/environments/${environmentId}/services`)) as {
    data: { id: string; targets: { host: string }[] }[];
  };
  const rest = services.data.find((s) => s.targets.some((t) => t.host === "upstream-rest-a"));
  expect(rest, "seeded REST service targeting upstream-rest-a").toBeDefined();
  restServiceId = rest!.id;

  // Before publishing, the gateway has no route for this host.
  expect((await gateway("/v1/items", gatewayHost)).status).toBe(404);

  const validate = await page.request.post(`/api/v1/environments/${environmentId}/configurations/validate`, {
    headers: await writeHeaders(context),
    data: {},
  });
  expect(validate.status()).toBe(200);
  expect(((await validate.json()) as { data: { valid: boolean } }).data.valid).toBe(true);

  const deployment = await publish(page, context, environmentId);
  expect(deployment.state, `${deployment.reason}: ${deployment.message}`).toBe("applied");

  const versions = (await getJson(page.request, `/api/v1/environments/${environmentId}/configurations`)) as {
    data: { id: string; number: number; is_applied: boolean }[];
  };
  firstVersionId = versions.data.find((v) => v.is_applied)!.id;

  // Real forwarding, and both weighted targets receive traffic.
  const instances = new Set<string>();
  for (let i = 0; i < 40; i++) {
    const res = await gateway("/v1/items", gatewayHost);
    expect(res.status).toBe(200);
    instances.add((JSON.parse(res.body) as { instance: string }).instance);
  }
  expect([...instances].sort()).toEqual(["rest-a", "rest-b"]);
});

test("a colliding route is rejected with 409 route_conflict", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  const routes = (await getJson(page.request, `/api/v1/environments/${environmentId}/routes`)) as {
    data: { methods: string[]; path_match: string; path: string; priority: number; service_id: string }[];
  };
  const existing = routes.data.find((r) => r.path === "/v1");
  expect(existing, "seeded /v1 route").toBeDefined();

  const res = await page.request.post(`/api/v1/environments/${environmentId}/routes`, {
    headers: await writeHeaders(context),
    data: {
      name: "Duplicate of v1",
      service_id: existing!.service_id,
      methods: existing!.methods,
      path_match: existing!.path_match,
      path: existing!.path,
      priority: existing!.priority,
    },
  });
  expect(res.status()).toBe(409);
  expect(((await res.json()) as { error: { code: string } }).error.code).toBe("route_conflict");
});

test("a new version goes live, and rollback restores the previous routing", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");

  const created = await page.request.post(`/api/v1/environments/${environmentId}/routes`, {
    headers: await writeHeaders(context),
    data: {
      name: "v2 alias",
      service_id: restServiceId,
      methods: ["GET"],
      path_match: "prefix",
      path: "/v2",
      priority: 10,
      prefix_rewrite: "/v1",
    },
  });
  expect(created.status(), await created.text()).toBe(201);

  const v2 = await publish(page, context, environmentId);
  expect(v2.state, `${v2.reason}: ${v2.message}`).toBe("applied");
  expect((await gateway("/v2/items", gatewayHost)).status).toBe(200);

  const rollback = await page.request.post(`/api/v1/environments/${environmentId}/configurations/rollback`, {
    headers: await writeHeaders(context, { "Idempotency-Key": randomUUID() }),
    data: { configuration_version_id: firstVersionId },
  });
  expect(rollback.status(), await rollback.text()).toBe(202);
  const rolledBack = await waitForTerminal(page.request, ((await rollback.json()) as { data: Deployment }).data.id);
  expect(rolledBack.state, `${rolledBack.reason}: ${rolledBack.message}`).toBe("applied");

  // The v2 route is gone from the live gateway; the original route still serves.
  expect((await gateway("/v2/items", gatewayHost)).status).toBe(404);
  expect((await gateway("/v1/items", gatewayHost)).status).toBe(200);

  // History is append-only: rollback created a new version derived from v1.
  const versions = (await getJson(page.request, `/api/v1/environments/${environmentId}/configurations`)) as {
    data: { id: string; source: string; rolled_back_from_version_id: string | null; is_applied: boolean }[];
  };
  const applied = versions.data.find((v) => v.is_applied)!;
  expect(applied.id).not.toBe(firstVersionId);
  expect(applied.rolled_back_from_version_id).toBe(firstVersionId);
});

test("gateway node reports healthy and in sync, never stale-as-healthy", async ({ page }) => {
  await signIn(page, "owner@acme.test");
  // Heartbeat runs every 15 s; allow a couple of cycles.
  const deadline = Date.now() + 45_000;
  let last: Json = {};
  for (;;) {
    const body = (await getJson(page.request, `/api/v1/environments/${environmentId}/gateway-nodes`)) as {
      data: { status: string; stale: boolean; environment: { in_sync: boolean } }[];
    };
    last = body as unknown as Json;
    const node = body.data[0];
    if (node && node.status === "healthy" && node.environment.in_sync) {
      expect(node.stale).toBe(false);
      expect(node.environment.in_sync).toBe(true);
      return;
    }
    if (Date.now() > deadline) throw new Error(`gateway node not healthy: ${JSON.stringify(last)}`);
    await new Promise((r) => setTimeout(r, 3000));
  }
});
