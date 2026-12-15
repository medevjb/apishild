import { mkdirSync, writeFileSync } from "node:fs";
import { Agent, request as httpRequest } from "node:http";
import { randomBytes, randomUUID } from "node:crypto";
import { expect, test, type APIRequestContext, type BrowserContext, type Page } from "@playwright/test";

// Phase 4 gate (PRD §11): a real request produces matching logs and counters; sensitive
// fields are redacted; metrics and filters are accurate; the demo works end to end.
// Everything goes through the dashboard proxy → Laravel → reconciler → Envoy → upstreams,
// and back through Envoy's access-log stream → telemetry receiver → Postgres → Laravel.
// Nothing here writes request logs or metrics directly.
//
// The spec creates its own environment (unique slug per run), so its counts are exact and
// it can run against a stack that is not fresh. The CI step after it greps the database and
// the container logs for the canary written to .state/phase4.json (TEL-02/03).

const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const BASE_URL = process.env.E2E_BASE_URL ?? "http://localhost:3000";
const GATEWAY_PORT = Number(process.env.E2E_GATEWAY_PORT ?? 8080);
const FIRST_PARTY = { Accept: "application/json", Origin: BASE_URL, Referer: `${BASE_URL}/` };
const INGEST_DEADLINE_MS = 20_000; // API.md §15.2: 1–3 s lag; tests poll, never sleep a fixed time

type Json = Record<string, unknown>;
type Deployment = { id: string; state: string; reason: string | null; message: string | null };
type GatewayResponse = { status: number; headers: Record<string, string | string[] | undefined>; body: string };
type StatusClass = "1xx" | "2xx" | "3xx" | "4xx" | "5xx" | "none";
type Percentile = { value_ms: number | null; lower_ms: number | null; upper_ms: number | null; reason: string | null };
type Totals = {
  requests: number;
  by_status_class: Record<StatusClass, number>;
  errors: number;
  client_errors: number;
  error_rate: number | null;
  client_error_rate: number | null;
  mean_ms: number | null;
  latency: { p50: Percentile; p95: Percentile; p99: Percentile };
};
type Metrics = { min_samples: number; totals: Totals; groups: { route: { id: string }; totals: Totals }[] };
type RequestLog = {
  id: string;
  environment_id: string;
  route: { id: string; name: string };
  consumer_id: string | null;
  request_id: string;
  method: string;
  path: string;
  has_query: boolean;
  status: number;
  status_class: StatusClass;
  duration_ms: number;
  request_bytes: number;
  response_bytes: number;
};
type LogPage = { data: RequestLog[]; meta: { next_cursor: string | null; telemetry: { status: string; loss_detected: boolean } } };

test.describe.configure({ mode: "serial", timeout: 120_000 }); // publishes wait up to 90 s for the reconciler
test.skip(({ isMobile }) => isMobile, "gateway gate runs once, on desktop");

const agent = new Agent({ keepAlive: true, maxSockets: 50 });

function gateway(path: string, host: string, opts: { method?: string; headers?: Record<string, string>; body?: string } = {}): Promise<GatewayResponse> {
  const { method = "GET", headers = {}, body } = opts;
  return new Promise((resolve, reject) => {
    const req = httpRequest(
      {
        host: "127.0.0.1",
        port: GATEWAY_PORT,
        path,
        method,
        agent,
        headers: { Host: host, ...(body !== undefined ? { "Content-Length": Buffer.byteLength(body) } : {}), ...headers },
        timeout: 10_000,
      },
      (res) => {
        let data = "";
        res.on("data", (chunk) => (data += chunk));
        res.on("end", () => resolve({ status: res.statusCode ?? 0, headers: res.headers, body: data }));
      },
    );
    req.on("error", reject);
    req.on("timeout", () => req.destroy(new Error("gateway request timed out")));
    if (body !== undefined) req.write(body);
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
  expect(res.status(), `GET ${path}: ${res.status() === 200 ? "" : await res.text()}`).toBe(200);
  return (await res.json()) as T;
}

async function post<T = Json>(page: Page, context: BrowserContext, path: string, data: unknown, status: number, extra: Record<string, string> = {}): Promise<T> {
  const res = await page.request.post(path, { headers: await writeHeaders(context, extra), data });
  expect(res.status(), `POST ${path}: ${await res.text()}`).toBe(status);
  return (await res.json()) as T;
}

async function publish(page: Page, context: BrowserContext, environmentId: string): Promise<Deployment> {
  const accepted = await post<{ data: Deployment }>(
    page, context, `/api/v1/environments/${environmentId}/configurations/publish`, {}, 202, { "Idempotency-Key": randomUUID() },
  );
  const deadline = Date.now() + 90_000;
  for (;;) {
    const body = await getJson<{ data: Deployment }>(page.request, `/api/v1/deployments/${accepted.data.id}`);
    if (["applied", "failed", "superseded"].includes(body.data.state)) return body.data;
    if (Date.now() > deadline) throw new Error(`deployment stuck in ${body.data.state}`);
    await new Promise((r) => setTimeout(r, 1000));
  }
}

/** Every request log of the environment (follows the cursor). */
async function allLogs(api: APIRequestContext, environmentId: string, query = ""): Promise<{ rows: RequestLog[]; raw: string; last: LogPage }> {
  const rows: RequestLog[] = [];
  let raw = "";
  let cursor: string | null = null;
  let last: LogPage;
  do {
    const qs = new URLSearchParams(query);
    qs.set("limit", "100");
    if (cursor) qs.set("cursor", cursor);
    const res = await api.get(`/api/v1/environments/${environmentId}/request-logs?${qs}`, { headers: FIRST_PARTY });
    expect(res.status()).toBe(200);
    const text = await res.text();
    raw += text;
    last = JSON.parse(text) as LogPage;
    rows.push(...last.data);
    cursor = last.meta.next_cursor;
  } while (cursor);
  return { rows, raw, last };
}

// --- state shared across the serial tests ---
let orgId = "";
let projectId = "";
let environmentId = "";
let host = "";
let restServiceId = "";
const routeIds: Record<string, string> = {};
const CANARY = `cnry${randomBytes(12).toString("hex")}`; // fake secret; must never be stored anywhere
const expected: Record<StatusClass, number> = { "1xx": 0, "2xx": 0, "3xx": 0, "4xx": 0, "5xx": 0, none: 0 };
const perRoute: Record<string, number> = {};
let echoRequestId = "";
let echoUpstreamRequestId = "";

/** Sends a request through Envoy and records what the logs and metrics must show. */
async function send(route: string, path: string, want: number, opts: Parameters<typeof gateway>[2] = {}): Promise<GatewayResponse> {
  const res = await gateway(path, host, opts);
  expect(res.status, `${opts.method ?? "GET"} ${path}`).toBe(want);
  expected[`${String(want)[0]}xx` as StatusClass]++;
  perRoute[route] = (perRoute[route] ?? 0) + 1;
  return res;
}

async function waitForMetrics(api: APIRequestContext, total: number): Promise<Metrics> {
  const deadline = Date.now() + INGEST_DEADLINE_MS;
  let last: Metrics | null = null;
  for (;;) {
    last = (await getJson<{ data: Metrics }>(api, `/api/v1/environments/${environmentId}/metrics?range=1h&group_by=route`)).data;
    if (last.totals.requests >= total) return last;
    if (Date.now() > deadline) throw new Error(`metrics show ${last.totals.requests} of ${total} requests after ${INGEST_DEADLINE_MS} ms`);
    await new Promise((r) => setTimeout(r, 500));
  }
}

test("setup: a fresh environment with REST, keyed, GraphQL and webhook routes is published", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  const me = await getJson<{ data: { memberships: { organization: { id: string } }[] } }>(page.request, "/api/v1/me");
  orgId = me.data.memberships[0].organization.id;
  const projects = await getJson<{ data: { id: string; slug: string }[] }>(page.request, `/api/v1/organizations/${orgId}/projects`);
  projectId = projects.data.find((p) => p.slug === "storefront")!.id;

  const slug = `p4-${randomBytes(3).toString("hex")}`;
  const env = await post<{ data: { id: string; gateway_hostname: string } }>(
    page, context, `/api/v1/projects/${projectId}/environments`, { name: `Phase 4 gate ${slug}`, slug }, 201,
  );
  environmentId = env.data.id;
  host = env.data.gateway_hostname;
  const base = `/api/v1/environments/${environmentId}`;

  const service = async (name: string, upstream: string) =>
    (await post<{ data: { id: string } }>(page, context, `${base}/services`, { name, targets: [{ host: upstream, port: 8080, weight: 100 }] }, 201)).data.id;
  restServiceId = await service("REST", "upstream-rest-a");
  const graphqlServiceId = await service("GraphQL", "upstream-graphql");
  const webhookServiceId = await service("Webhooks", "upstream-webhook");

  const route = async (key: string, body: Json) => {
    routeIds[key] = (await post<{ data: { id: string } }>(page, context, `${base}/routes`, { name: key, ...body }, 201)).data.id;
  };
  await route("open", { service_id: restServiceId, methods: ["GET", "POST"], path_match: "prefix", path: "/open", prefix_rewrite: "/v1" });
  await route("keyed", { service_id: restServiceId, methods: ["GET"], path_match: "prefix", path: "/keyed", prefix_rewrite: "/v1", auth: "api_key" });
  await route("graphql", { service_id: graphqlServiceId, methods: ["GET", "POST"], path_match: "exact", path: "/graphql" });
  await route("webhooks", { service_id: webhookServiceId, methods: ["POST"], path_match: "prefix", path: "/webhooks" });

  const deployment = await publish(page, context, environmentId);
  expect(deployment.state, `${deployment.reason}: ${deployment.message}`).toBe("applied");

  // E2E-06: before any traffic the analytics page shows the empty state, not zeros or fake data.
  await context.addCookies([
    { name: "apishield_org", value: orgId, url: BASE_URL },
    { name: "apishield_project", value: projectId, url: BASE_URL },
    { name: "apishield_env", value: environmentId, url: BASE_URL },
  ]);
  await page.goto("/analytics");
  await expect(page.getByText("No traffic in this time range.")).toBeVisible({ timeout: 15_000 });

  mkdirSync(".state", { recursive: true });
  writeFileSync(".state/phase4.json", JSON.stringify({ canary: CANARY, host }));
});

test("real traffic: REST, GraphQL and webhook requests pass through unchanged", async () => {
  // GW-FWD-04: GraphQL GET and POST passthrough; the upstream answers the real operation.
  const gqlPost = await send("graphql", "/graphql", 200, {
    method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ query: "query Items { items { id name } }" }),
  });
  expect((JSON.parse(gqlPost.body) as { data: { items: unknown[] } }).data.items.length).toBeGreaterThan(0);
  const gqlGet = await send("graphql", `/graphql?query=${encodeURIComponent("{ __typename }")}`, 200);
  expect((JSON.parse(gqlGet.body) as { data: { __typename: string } }).data.__typename).toBe("Query");

  // GW-FWD-05 (end to end): the webhook upstream receives the raw body byte-for-byte.
  const raw = `{"event":"order.paid","amount":  12.50,\n "note":"spaces and newline kept"}`;
  const hook = await send("webhooks", "/webhooks/shop", 202, { method: "POST", headers: { "Content-Type": "application/json" }, body: raw });
  expect(JSON.parse(hook.body)).toMatchObject({ bytes: Buffer.byteLength(raw) });

  // TEL-11: one request id in the response header, the upstream-received header and (later) the log.
  const echo = await send("open", "/open/echo", 200);
  echoRequestId = String(echo.headers["x-request-id"]);
  echoUpstreamRequestId = (JSON.parse(echo.body) as { headers: Record<string, string> }).headers["x-request-id"];
  expect(echoRequestId).toMatch(/^[0-9a-f-]{36}$/);
  expect(echoUpstreamRequestId).toBe(echoRequestId);

  // TEL-09: a known mix, so the counters must equal exactly what was sent.
  for (let i = 0; i < 100; i++) await send("open", "/open/items", 200);
  for (let i = 0; i < 20; i++) await send("open", "/open/status/503", 503);
  for (let i = 0; i < 17; i++) await send("open", "/open/items/does-not-exist", 404);

  // TEL-02/03: the canary in an API-key header, a query string, a bearer token and a body.
  await send("keyed", "/keyed/items", 401, { headers: { "X-API-Key": `ask_${CANARY}` } });
  await send("open", `/open/items?api_key=${CANARY}&token=${CANARY}`, 200);
  await send("open", "/open/echo", 200, { headers: { Authorization: `Bearer ${CANARY}` } });
  await send("open", "/open/echo", 200, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ password: CANARY }) });

  // TEL-07: a request for a host no tenant owns is answered by Envoy and attributed to nobody.
  expect((await gateway("/open/items", "unrouted.example.localhost")).status).toBe(404);
});

test("metrics equal the requests actually sent, with percentiles only above the minimum sample", async ({ page }) => {
  await signIn(page, "owner@acme.test");
  const total = Object.values(expected).reduce((a, b) => a + b, 0);
  const metrics = await waitForMetrics(page.request, total);

  expect(metrics.totals.requests).toBe(total);
  expect(metrics.totals.by_status_class).toEqual(expected);
  expect(metrics.totals.errors).toBe(expected["5xx"] + expected.none);
  expect(metrics.totals.client_errors).toBe(expected["4xx"]);
  expect(metrics.totals.error_rate).toBeCloseTo((expected["5xx"] + expected.none) / total, 10);

  // ≥ 100 observations: percentiles are estimates inside their bucket bounds, ordered.
  expect(metrics.min_samples).toBe(100);
  const { p50, p95, p99 } = metrics.totals.latency;
  for (const p of [p50, p95, p99]) {
    expect(p.reason).toBeNull();
    expect(p.value_ms).not.toBeNull();
    expect(p.value_ms!).toBeGreaterThanOrEqual(p.lower_ms!);
    if (p.upper_ms !== null) expect(p.value_ms!).toBeLessThanOrEqual(p.upper_ms);
  }
  expect(p50.value_ms!).toBeLessThanOrEqual(p95.value_ms!);
  expect(p95.value_ms!).toBeLessThanOrEqual(p99.value_ms!);

  // Per-route counts are exact; a route with fewer than 100 requests shows "not enough data".
  for (const [key, count] of Object.entries(perRoute)) {
    const group = metrics.groups.find((g) => g.route.id === routeIds[key]);
    expect(group?.totals.requests, `route ${key}`).toBe(count);
  }
  const graphql = metrics.groups.find((g) => g.route.id === routeIds.graphql)!;
  expect(graphql.totals.latency.p95).toEqual({ value_ms: null, lower_ms: null, upper_ms: null, reason: "insufficient_samples" });
});

test("request logs match the traffic, filters are exact, and no secret is stored", async ({ page }) => {
  await signIn(page, "owner@acme.test");
  const total = Object.values(expected).reduce((a, b) => a + b, 0);
  const { rows, raw, last } = await allLogs(page.request, environmentId);
  expect(rows.length).toBe(total);
  expect(last.meta.telemetry.status).toBe("ok");
  expect(last.meta.telemetry.loss_detected).toBe(false);

  // TEL-11: the logged request id equals the response header and the upstream-received header.
  const byId = await allLogs(page.request, environmentId, `request_id=${echoRequestId}`);
  expect(byId.rows).toHaveLength(1);
  expect(byId.rows[0]).toMatchObject({
    request_id: echoUpstreamRequestId, environment_id: environmentId, method: "GET", path: "/open/echo", status: 200, status_class: "2xx", has_query: false,
  });
  expect(byId.rows[0].route.id).toBe(routeIds.open);
  const detail = await getJson<{ data: RequestLog }>(page.request, `/api/v1/request-logs/${byId.rows[0].id}`);
  expect(detail.data.request_id).toBe(echoRequestId);

  // TEL-10: filters return exactly the matching rows.
  expect((await allLogs(page.request, environmentId, "status_class=5xx")).rows).toHaveLength(expected["5xx"]);
  expect((await allLogs(page.request, environmentId, "status=404")).rows).toHaveLength(17);
  expect((await allLogs(page.request, environmentId, `route_id=${routeIds.graphql}`)).rows).toHaveLength(perRoute.graphql);
  expect((await allLogs(page.request, environmentId, "method=POST")).rows).toHaveLength(3); // GraphQL, webhook, body canary

  // TEL-01/02/03: query strings are a flag only; header, query, token and body canaries are absent.
  const queried = rows.filter((r) => r.has_query);
  expect(queried.length).toBe(2); // GraphQL GET + the canary query
  expect(queried.every((r) => !r.path.includes("?"))).toBe(true);
  expect(raw).not.toContain(CANARY);
  expect(JSON.stringify(detail)).not.toContain(CANARY);
  const denied = rows.find((r) => r.route.id === routeIds.keyed)!;
  expect(denied).toMatchObject({ status: 401, consumer_id: null });
});

test("another tenant cannot read this environment's logs or metrics", async ({ browser }) => {
  // TEN-10: tenant B (globex) gets 404 for tenant A's environment, not an empty list.
  const context = await browser.newContext();
  const page = await context.newPage();
  await signIn(page, "owner@globex.test");
  for (const path of [`/request-logs`, `/metrics?range=1h`]) {
    const res = await page.request.get(`/api/v1/environments/${environmentId}${path}`, { headers: FIRST_PARTY });
    expect(res.status(), path).toBe(404);
  }
  await context.close();
});

test("the request inspector and analytics pages show the real traffic", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  await context.addCookies([
    { name: "apishield_org", value: orgId, url: BASE_URL },
    { name: "apishield_project", value: projectId, url: BASE_URL },
    { name: "apishield_env", value: environmentId, url: BASE_URL },
  ]);
  await page.goto(`/requests?request_id=${echoRequestId}`);
  await expect(page.getByRole("heading", { name: "Request inspector" })).toBeVisible();
  await expect(page.getByText("/open/echo").first()).toBeVisible({ timeout: 15_000 });

  const total = Object.values(expected).reduce((a, b) => a + b, 0);
  await page.goto("/analytics");
  await expect(page.getByRole("list", { name: "Totals for the time range" })).toContainText(String(total), { timeout: 15_000 });
});

test("OpenAPI import previews inert text and applies routes to the draft only", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  const base = `/api/v1/environments/${environmentId}`;
  const document = JSON.stringify({
    openapi: "3.1.0",
    info: { title: "<script>alert(1)</script> Inventory", version: "1.0.0" },
    paths: {
      "/imported/items": { get: { operationId: "listImported", summary: "<img src=x onerror=alert(1)>" } },
      "/imported/items/{id}": { get: { operationId: "getImported" }, delete: { operationId: "deleteImported" } },
    },
  });

  const preview = await post<{ data: { document_sha256: string; title: string; routes: { key: string; status: string; path: string; path_match: string }[] } }>(
    page, context, `${base}/openapi-imports/preview`, { document }, 200,
  );
  expect(preview.data.title).toBe("<script>alert(1)</script> Inventory"); // returned verbatim, rendered as text
  expect(preview.data.routes.map((r) => [r.path_match, r.path, r.status]).sort()).toEqual([
    ["exact", "/imported/items", "ready"],
    ["prefix", "/imported/items", "ready"],
  ]);

  const applied = await post<{ data: { routes: { id: string }[] } }>(page, context, `${base}/openapi-imports/apply`, {
    document, document_sha256: preview.data.document_sha256, service_id: restServiceId, routes: preview.data.routes.map((r) => ({ key: r.key })),
  }, 201);
  expect(applied.data.routes).toHaveLength(2);

  // OAS-08: the routes exist in the draft, but nothing was published.
  expect((await gateway("/imported/items", host)).status).toBe(404);

  // AUD-06: the owner sees the import in the audit log; a viewer may not read it (403).
  const audit = await getJson<{ data: { action: string; resource_id: string | null }[] }>(
    page.request, `/api/v1/organizations/${orgId}/audit-logs?action=openapi_import.applied&limit=10`,
  );
  expect(audit.data.length).toBeGreaterThanOrEqual(1);
});

test("a viewer cannot read the audit log", async ({ browser }) => {
  const context = await browser.newContext();
  const page = await context.newPage();
  await signIn(page, "viewer@acme.test");
  const res = await page.request.get(`/api/v1/organizations/${orgId}/audit-logs`, { headers: FIRST_PARTY });
  expect(res.status()).toBe(403);
  await context.close();
});
