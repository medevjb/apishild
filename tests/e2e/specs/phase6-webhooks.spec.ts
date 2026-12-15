import { createHmac, randomBytes, randomUUID } from "node:crypto";
import { Agent, request as httpRequest } from "node:http";
import { expect, test, type APIRequestContext, type BrowserContext, type Page } from "@playwright/test";

// Phase 6 module 1 gate, WH-12 (TEST_MATRIX §4.17): webhook signature verification end to end.
// Dashboard UI → Laravel (policy, write-only secret, Redis record) → reconciler → Envoy
// (apishield.webhook_authz) → policy service → upstream, and back through the access-log stream
// into the request log. The spec creates its own environment, so counts are exact.

const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const BASE_URL = process.env.E2E_BASE_URL ?? "http://localhost:3000";
const GATEWAY_PORT = Number(process.env.E2E_GATEWAY_PORT ?? 8080);
const FIRST_PARTY = { Accept: "application/json", Origin: BASE_URL, Referer: `${BASE_URL}/` };
const DEADLINE_MS = 20_000;

type Json = Record<string, unknown>;
type Deployment = { id: string; state: string; reason: string | null; message: string | null };
type GatewayResponse = { status: number; body: string };
type RequestLog = { route: { id: string }; status: number; path: string };

test.describe.configure({ mode: "serial", timeout: 120_000 });
test.skip(({ isMobile }) => isMobile, "gateway gate runs once, on desktop");

const agent = new Agent({ keepAlive: true, maxSockets: 10 });

function gateway(path: string, host: string, body: string, headers: Record<string, string>): Promise<GatewayResponse> {
  return new Promise((resolve, reject) => {
    const req = httpRequest(
      {
        host: "127.0.0.1",
        port: GATEWAY_PORT,
        path,
        method: "POST",
        agent,
        headers: { Host: host, "Content-Type": "application/json", "Content-Length": Buffer.byteLength(body), ...headers },
        timeout: 10_000,
      },
      (res) => {
        let data = "";
        res.on("data", (chunk) => (data += chunk));
        res.on("end", () => resolve({ status: res.statusCode ?? 0, body: data }));
      },
    );
    req.on("error", reject);
    req.on("timeout", () => req.destroy(new Error("gateway request timed out")));
    req.write(body);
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

async function getJson<T = Json>(api: APIRequestContext, path: string): Promise<T> {
  const res = await api.get(path, { headers: FIRST_PARTY });
  expect(res.status(), `GET ${path}`).toBe(200);
  return (await res.json()) as T;
}

async function send<T = Json>(page: Page, context: BrowserContext, method: "POST" | "PATCH", path: string, data: unknown, status: number, extra: Record<string, string> = {}): Promise<T> {
  const res = await page.request.fetch(path, { method, headers: await writeHeaders(context, extra), data });
  expect(res.status(), `${method} ${path}: ${await res.text()}`).toBe(status);
  return (await res.json()) as T;
}

async function publish(page: Page, context: BrowserContext): Promise<Deployment> {
  const accepted = await send<{ data: Deployment }>(page, context, "POST", `/api/v1/environments/${environmentId}/configurations/publish`, {}, 202, { "Idempotency-Key": randomUUID() });
  const deadline = Date.now() + 90_000;
  for (;;) {
    const body = await getJson<{ data: Deployment }>(page.request, `/api/v1/deployments/${accepted.data.id}`);
    if (["applied", "failed", "superseded"].includes(body.data.state)) return body.data;
    if (Date.now() > deadline) throw new Error(`deployment stuck in ${body.data.state}`);
    await new Promise((r) => setTimeout(r, 1000));
  }
}

async function attach(page: Page, context: BrowserContext, routeId: string, policyId: string): Promise<void> {
  const route = await getJson<{ data: { version: number } }>(page.request, `/api/v1/routes/${routeId}`);
  await send(page, context, "PATCH", `/api/v1/routes/${routeId}`, { policy_ids: [policyId], version: route.data.version }, 200);
}

const hex = (key: string | Buffer, data: string) => createHmac("sha256", key).update(data).digest("hex");
const b64 = (key: Buffer, data: string) => createHmac("sha256", key).update(data).digest("base64");

let orgId = "";
let projectId = "";
let environmentId = "";
let host = "";
let githubRouteId = "";
let stdRouteId = "";
let githubSecret = "";
let stdSecret = "";

test("setup: a fresh environment with two webhook routes is published", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  const me = await getJson<{ data: { memberships: { organization: { id: string } }[] } }>(page.request, "/api/v1/me");
  orgId = me.data.memberships[0].organization.id;
  const projects = await getJson<{ data: { id: string; slug: string }[] }>(page.request, `/api/v1/organizations/${orgId}/projects`);
  projectId = projects.data.find((p) => p.slug === "storefront")!.id;

  const slug = `p6-${randomBytes(3).toString("hex")}`;
  const env = await send<{ data: { id: string; gateway_hostname: string } }>(page, context, "POST", `/api/v1/projects/${projectId}/environments`, { name: `Phase 6 webhooks ${slug}`, slug }, 201);
  environmentId = env.data.id;
  host = env.data.gateway_hostname;
  const base = `/api/v1/environments/${environmentId}`;
  const service = (await send<{ data: { id: string } }>(page, context, "POST", `${base}/services`, { name: "Webhooks", targets: [{ host: "upstream-webhook", port: 8080, weight: 100 }] }, 201)).data.id;
  githubRouteId = (await send<{ data: { id: string } }>(page, context, "POST", `${base}/routes`, { name: "github", service_id: service, methods: ["POST"], path_match: "prefix", path: "/webhooks/github" }, 201)).data.id;
  stdRouteId = (await send<{ data: { id: string } }>(page, context, "POST", `${base}/routes`, { name: "std", service_id: service, methods: ["POST"], path_match: "prefix", path: "/webhooks/std" }, 201)).data.id;

  const deployment = await publish(page, context);
  expect(deployment.state, `${deployment.reason}: ${deployment.message}`).toBe("applied");

  // DOC-01: before a policy is attached the route is plain routing and accepts unsigned posts.
  expect((await gateway("/webhooks/github", host, "{}", {})).status).toBe(202);
});

test("the dashboard creates a GitHub signed-webhook policy and shows a generated secret exactly once", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  await context.addCookies([
    { name: "apishield_org", value: orgId, url: BASE_URL },
    { name: "apishield_project", value: projectId, url: BASE_URL },
    { name: "apishield_env", value: environmentId, url: BASE_URL },
  ]);

  await page.goto("/policies/new?type=webhook_signature");
  await page.getByLabel("Name", { exact: true }).fill("GitHub deliveries");
  await page.getByLabel("Provider").selectOption("github");
  await page.getByRole("button", { name: "Create policy" }).click();
  await expect(page).toHaveURL(/\/policies\/[0-9a-f-]{36}$/, { timeout: 15_000 });
  await expect(page.getByText(/every delivery to attached routes is rejected/i).first()).toBeVisible();

  await page.getByRole("button", { name: "Add secret" }).first().click(); // header and empty-state buttons open the same dialog
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel(/Generate a secret/).check();
  await dialog.getByRole("button", { name: "Add secret" }).click();

  const reveal = page.getByRole("dialog", { name: "Copy the new signing secret" });
  await expect(reveal).toBeVisible();
  githubSecret = (await reveal.getByTestId("webhook-secret-value").innerText()).trim();
  expect(githubSecret).toMatch(/^[0-9a-f]{64}$/);
  await expect(reveal.getByRole("button", { name: "Done" })).toBeDisabled();
  await reveal.getByLabel("I have copied this secret and stored it safely.").check();
  await reveal.getByRole("button", { name: "Done" }).click();
  await expect(reveal).toBeHidden();

  // Show once: after a reload the page lists the secret's metadata, never its value.
  await page.reload();
  await expect(page.getByRole("button", { name: "Rotate secret" }).first()).toBeVisible({ timeout: 15_000 });
  expect(await page.content()).not.toContain(githubSecret);

  const policyId = page.url().split("/").pop()!;
  const listed = await page.request.get(`/api/v1/policies/${policyId}/webhook-secrets`, { headers: FIRST_PARTY });
  expect(listed.status()).toBe(200);
  expect(await listed.text()).not.toContain(githubSecret);
  await attach(page, context, githubRouteId, policyId);

  // A Standard Webhooks policy (timestamped, so replay protection applies), created through the API.
  const std = await send<{ data: { id: string } }>(page, context, "POST", `/api/v1/environments/${environmentId}/policies`, { name: "Std deliveries", type: "webhook_signature", config: { provider: "standard_webhooks", tolerance_seconds: 300, max_body_bytes: 65536 } }, 201);
  const generated = await send<{ data: { secret: string } }>(page, context, "POST", `/api/v1/policies/${std.data.id}/webhook-secrets`, { generate: true }, 201);
  stdSecret = generated.data.secret;
  expect(stdSecret).toMatch(/^whsec_[A-Za-z0-9+/]+=*$/);
  await attach(page, context, stdRouteId, std.data.id);

  const deployment = await publish(page, context);
  expect(deployment.state, `${deployment.reason}: ${deployment.message}`).toBe("applied");
});

test("signed deliveries pass, unsigned, tampered, stale and replayed ones get 401 at the gateway", async () => {
  const body = `{"action":"opened","number":${Date.now()},"note":"exact bytes, two  spaces"}`;
  const good = { "X-Hub-Signature-256": `sha256=${hex(githubSecret, body)}` };

  expect((await gateway("/webhooks/github", host, body, good)).status).toBe(202);
  expect((await gateway("/webhooks/github", host, body, {})).status).toBe(401);
  expect((await gateway("/webhooks/github", host, `${body} `, good)).status).toBe(401);
  const unsigned = await gateway("/webhooks/github", host, body, { "X-Hub-Signature-256": `sha256=${"0".repeat(64)}` });
  expect(unsigned.status).toBe(401);
  expect(JSON.parse(unsigned.body)).toMatchObject({ error: { code: expect.any(String) } });

  const key = Buffer.from(stdSecret.slice("whsec_".length), "base64");
  const id = `msg_${randomBytes(8).toString("hex")}`;
  const now = Math.floor(Date.now() / 1000);
  const std = (ts: number) => ({ "webhook-id": id, "webhook-timestamp": String(ts), "webhook-signature": `v1,${b64(key, `${id}.${ts}.${body}`)}` });

  expect((await gateway("/webhooks/std", host, body, std(now))).status).toBe(202);
  expect((await gateway("/webhooks/std", host, body, std(now))).status).toBe(401); // exact resend → replay
  expect((await gateway("/webhooks/std", host, body, std(now + 1))).status).toBe(202); // re-signed retry, same id
  expect((await gateway("/webhooks/std", host, body, std(now - 3600))).status).toBe(401); // outside the tolerance
});

test("the request log shows exactly the accepted and rejected deliveries, and no secret", async ({ page }) => {
  await signIn(page, "owner@acme.test");
  const want = { [githubRouteId]: { 202: 2, 401: 3 }, [stdRouteId]: { 202: 2, 401: 2 } };
  const deadline = Date.now() + DEADLINE_MS;
  let rows: RequestLog[] = [];
  let raw = "";
  for (;;) {
    const res = await page.request.get(`/api/v1/environments/${environmentId}/request-logs?limit=100`, { headers: FIRST_PARTY });
    expect(res.status()).toBe(200);
    raw = await res.text();
    rows = (JSON.parse(raw) as { data: RequestLog[] }).data;
    if (rows.length >= 9) break;
    if (Date.now() > deadline) throw new Error(`request log has ${rows.length} of 9 rows after ${DEADLINE_MS} ms`);
    await new Promise((r) => setTimeout(r, 500));
  }
  const count = (route: string, status: number) => rows.filter((r) => r.route.id === route && r.status === status).length;
  for (const [route, statuses] of Object.entries(want)) {
    for (const [status, n] of Object.entries(statuses)) expect(count(route, Number(status)), `${route} ${status}`).toBe(n);
  }
  expect(rows.length).toBe(9); // github: 1 unsigned 202 before the policy + 4 deliveries; std: 4 deliveries
  expect(raw).not.toContain(githubSecret);
  expect(raw).not.toContain(stdSecret.slice("whsec_".length));
});
