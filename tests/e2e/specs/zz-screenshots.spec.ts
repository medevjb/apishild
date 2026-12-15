import { mkdirSync, statSync } from "node:fs";
import { Agent, request as httpRequest } from "node:http";
import { join } from "node:path";
import { expect, test, type APIRequestContext, type Browser, type BrowserContext, type Page } from "@playwright/test";

// Portfolio screenshots (PRD §8, §12, §13) of the real dashboard against the real stack.
// Runs last (file name), after the gate specs. It reads the seeded acme storefront dev
// environment that phase2-gateway.spec.ts published and only adds demo-like traffic through
// Envoy (the same mix as scripts/demo-traffic.sh), plus one OpenAPI *preview*, which writes
// nothing. It creates, publishes, rotates and reveals nothing, so no secret can appear in an
// image, and it waits until its own traffic is ingested so the CI "Demo traffic" step that
// counts dev request logs afterwards starts from a settled number.
//
// Output: tests/e2e/screenshots/<page>-<theme>-<width>.png (gitignored, uploaded by CI).

const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const BASE_URL = process.env.E2E_BASE_URL ?? "http://localhost:3000";
const GATEWAY_PORT = Number(process.env.E2E_GATEWAY_PORT ?? 8080);
const FIRST_PARTY = { Accept: "application/json", Origin: BASE_URL, Referer: `${BASE_URL}/` };
const DEV_HOST = "dev.storefront.acme.localhost";
const OUT_DIR = join(process.cwd(), "screenshots");
const TRAFFIC_ROUNDS = 12; // 9 requests per round → 108, above the 100-sample percentile minimum
const INGEST_DEADLINE_MS = 30_000;

type Theme = "dark" | "light";
type Shot = { name: string; path: string; heading: string; prepare?: (page: Page) => Promise<void> };

test.describe.configure({ mode: "serial", timeout: 480_000 }); // room for rate-limit waits (gotoPaced)
test.skip(({ isMobile }) => isMobile, "viewports are set per test; runs once, in the desktop project");

const agent = new Agent({ keepAlive: true, maxSockets: 10 });

function gateway(path: string, method = "GET", body?: string): Promise<number> {
  return new Promise((resolve, reject) => {
    const req = httpRequest(
      {
        host: "127.0.0.1",
        port: GATEWAY_PORT,
        path,
        method,
        agent,
        headers: { Host: DEV_HOST, ...(body !== undefined ? { "Content-Type": "application/json", "Content-Length": Buffer.byteLength(body) } : {}) },
        timeout: 10_000,
      },
      (res) => {
        res.resume();
        res.on("end", () => resolve(res.statusCode ?? 0));
      },
    );
    req.on("error", reject);
    req.on("timeout", () => req.destroy(new Error("gateway request timed out")));
    if (body !== undefined) req.write(body);
    req.end();
  });
}

async function getJson<T>(api: APIRequestContext, path: string): Promise<T> {
  const res = await api.get(path, { headers: FIRST_PARTY });
  expect(res.status(), `GET ${path}`).toBe(200);
  return (await res.json()) as T;
}

async function totalRequests(api: APIRequestContext, environmentId: string): Promise<number> {
  const body = await getJson<{ data: { totals: { requests: number } } }>(api, `/api/v1/environments/${environmentId}/metrics?range=1h`);
  return body.data.totals.requests;
}

// --- state prepared once ---
let storageState: Awaited<ReturnType<BrowserContext["storageState"]>>;
let orgId = "";
let projectId = "";
let environmentId = "";
let diffVersionId = "";

test.beforeAll(async ({ browser }, testInfo) => {
  if (testInfo.project.use.isMobile) return;
  test.setTimeout(180_000);
  mkdirSync(OUT_DIR, { recursive: true });

  const context = await browser.newContext({ baseURL: BASE_URL });
  const page = await context.newPage();
  await page.goto("/login");
  await page.getByLabel("Email").fill("owner@acme.test");
  await page.getByLabel("Password").fill(PASSWORD);
  await page.getByRole("button", { name: "Sign in" }).click();
  await expect(page).not.toHaveURL(/\/login/);

  const api = page.request;
  const me = await getJson<{ data: { memberships: { organization: { id: string; slug?: string } }[] } }>(api, "/api/v1/me");
  orgId = me.data.memberships[0].organization.id;
  const projects = await getJson<{ data: { id: string; slug: string }[] }>(api, `/api/v1/organizations/${orgId}/projects`);
  projectId = projects.data.find((p) => p.slug === "storefront")!.id;
  const envs = await getJson<{ data: { id: string; slug: string }[] }>(api, `/api/v1/projects/${projectId}/environments`);
  environmentId = envs.data.find((e) => e.slug === "dev")!.id;

  // A version with a predecessor gives a non-empty structured diff (phase 2 publishes v1, v2 and a rollback).
  const versions = await getJson<{ data: { id: string; number: number }[] }>(api, `/api/v1/environments/${environmentId}/configurations`);
  expect(versions.data.length, "dev has published versions (phase2-gateway.spec.ts)").toBeGreaterThan(0);
  diffVersionId = (versions.data.find((v) => v.number === 2) ?? [...versions.data].sort((a, b) => b.number - a.number)[0]).id;

  // Demo-like traffic through Envoy, so analytics and the inspector show requests that happened.
  expect(await gateway("/v1/items"), "dev configuration is published").toBe(200);
  const before = await totalRequests(api, environmentId);
  let sent = 1; // the readiness request above
  const expectStatus = async (want: number, path: string, method = "GET", body?: string) => {
    expect(await gateway(path, method, body), `${method} ${path}`).toBe(want);
    sent++;
  };
  for (let i = 1; i <= TRAFFIC_ROUNDS; i++) {
    await expectStatus(200, "/v1/items");
    await expectStatus(200, `/v1/items?page=${i}`);
    await expectStatus(200, `/v1/delay/${(i % 5) * 20}`);
    await expectStatus(200, "/graphql", "POST", JSON.stringify({ query: "query Items { items { id name } }" }));
    await expectStatus(200, "/graphql?query=%7B__typename%7D");
    await expectStatus(202, "/webhooks/demo", "POST", JSON.stringify({ event: "demo.ping", n: i }));
    await expectStatus(503, "/v1/status/503");
    await expectStatus(404, "/v1/items/does-not-exist");
    await expectStatus(400, "/graphql", "POST", JSON.stringify({ query: "{ unknownField }" }));
  }
  const deadline = Date.now() + INGEST_DEADLINE_MS;
  let after = before;
  while ((after = await totalRequests(api, environmentId)) < before + sent) {
    if (Date.now() > deadline) throw new Error(`metrics show ${after - before} of ${sent} screenshot requests after ${INGEST_DEADLINE_MS} ms`);
    await new Promise((r) => setTimeout(r, 500));
  }
  console.log(`[evidence] screenshot traffic: ${sent} requests to ${DEV_HOST}, ingested (${before} → ${after} in the last hour)`);

  storageState = await context.storageState();
  await context.close();
});

async function openContext(browser: Browser, theme: Theme, width: number): Promise<BrowserContext> {
  const mobile = width < 768;
  const height = width === 390 ? 844 : width === 768 ? 1024 : width === 1280 ? 800 : 900;
  const context = await browser.newContext({
    baseURL: BASE_URL,
    storageState,
    viewport: { width, height },
    deviceScaleFactor: mobile ? 2 : 1,
    isMobile: mobile,
    hasTouch: mobile,
    colorScheme: theme,
    reducedMotion: "reduce",
  });
  await context.addCookies([
    { name: "apishield_org", value: orgId, url: BASE_URL },
    { name: "apishield_project", value: projectId, url: BASE_URL },
    { name: "apishield_env", value: environmentId, url: BASE_URL },
    { name: "apishield_theme", value: theme, url: BASE_URL },
  ]);
  return context;
}

/**
 * The management API allows 300 requests per minute per user (API_RATE_LIMIT_PER_MINUTE), and
 * every spec signs in as the same owner. A full page load makes many API calls, so a fast run
 * of screenshots can hit 429. That is the product working as designed, not a page bug: wait
 * out the one-minute window and load the page again (at most twice).
 */
async function gotoPaced(page: Page, path: string): Promise<void> {
  for (let attempt = 1; attempt <= 3; attempt++) {
    let limited = false;
    const onResponse = (res: { status(): number; url(): string }) => {
      if (res.status() === 429 && new URL(res.url()).pathname.startsWith("/api/")) limited = true;
    };
    page.on("response", onResponse);
    await page.goto(path);
    await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => undefined);
    page.off("response", onResponse);
    if (!limited) return;
    test.info().annotations.push({ type: "rate-limited", description: `${path}: 429 on attempt ${attempt}, waiting 61 s` });
    await page.waitForTimeout(61_000);
  }
  throw new Error(`${path}: the management API still returned 429 after two one-minute waits`);
}

/** Waits for the page heading, then for skeletons and busy regions to clear and fonts to load. */
async function settle(page: Page, heading: string): Promise<void> {
  await expect(page.getByRole("heading", { level: 1, name: heading, exact: true })).toBeVisible({ timeout: 20_000 });
  try {
    await expect(page.locator('[data-slot="skeleton"], [aria-busy="true"]')).toHaveCount(0, { timeout: 15_000 });
  } catch {
    test.info().annotations.push({ type: "warning", description: `${page.url()}: loading placeholders still visible` });
  }
  await page.evaluate(() => document.fonts.ready.then(() => undefined));
  await page.waitForLoadState("networkidle", { timeout: 5_000 }).catch(() => undefined); // the overview polls
}

async function capture(page: Page, file: string): Promise<void> {
  const path = join(OUT_DIR, file);
  await page.screenshot({ path, fullPage: true, animations: "disabled", caret: "hide" });
  expect(statSync(path).size, file).toBeGreaterThan(5_000);
}

const OPENAPI_SAMPLE = JSON.stringify({
  openapi: "3.1.0",
  info: { title: "Catalog API", version: "1.0.0" },
  paths: {
    "/catalog/products": { get: { operationId: "listProducts", summary: "List products" }, post: { operationId: "createProduct", summary: "Create a product" } },
    "/catalog/products/{id}": { get: { operationId: "getProduct", summary: "Get a product" } },
  },
});

function shots(): Shot[] {
  return [
    { name: "overview", path: "/", heading: "Overview" },
    { name: "services", path: "/services", heading: "Services" },
    { name: "routes", path: "/routes", heading: "Routes" },
    { name: "consumers", path: "/consumers", heading: "Consumers" },
    { name: "policies", path: "/policies", heading: "Policies" },
    { name: "requests", path: "/requests", heading: "Request inspector" },
    {
      name: "requests-detail",
      path: "/requests",
      heading: "Request inspector",
      prepare: async (page) => {
        await page.getByRole("button", { name: /^View request / }).first().click();
        await expect(page.getByRole("dialog")).toBeVisible();
        await page.waitForTimeout(300); // sheet slide-in, even with reduced motion
      },
    },
    {
      name: "analytics",
      path: "/analytics",
      heading: "Analytics",
      prepare: async (page) => {
        await expect(page.getByRole("list", { name: "Totals for the time range" })).toBeVisible({ timeout: 15_000 });
      },
    },
    { name: "gateway-nodes", path: "/gateway-nodes", heading: "Gateway nodes" },
    { name: "configurations", path: "/configurations", heading: "Configurations" },
    {
      name: "configurations-diff",
      path: `/configurations/${diffVersionId}`,
      heading: "", // "Configuration vN", matched below
      prepare: async (page) => {
        await expect(page.getByRole("heading", { level: 2, name: "Compare" })).toBeVisible();
      },
    },
    { name: "audit", path: "/audit", heading: "Audit" },
    {
      name: "openapi-import-preview",
      path: "/routes/import",
      heading: "Import OpenAPI",
      prepare: async (page) => {
        await page.getByLabel("OpenAPI document (JSON or YAML)").fill(OPENAPI_SAMPLE);
        await page.getByRole("button", { name: "Preview routes" }).click();
        await expect(page.getByRole("checkbox", { name: /^Create route / }).first()).toBeVisible({ timeout: 15_000 });
      },
    },
  ];
}

const MATRIX: { width: number; pages: "all" | string[] }[] = [
  { width: 1440, pages: "all" },
  { width: 390, pages: "all" },
  { width: 1280, pages: ["overview", "analytics"] },
  { width: 768, pages: ["overview", "analytics"] },
];

for (const theme of ["dark", "light"] as const) {
  for (const { width, pages } of MATRIX) {
    test(`screenshots: ${theme} at ${width}px`, async ({ browser }) => {
      const context = await openContext(browser, theme, width);
      const page = await context.newPage();
      for (const shot of shots().filter((s) => pages === "all" || pages.includes(s.name))) {
        await gotoPaced(page, shot.path);
        if (shot.heading) await settle(page, shot.heading);
        else {
          await expect(page.getByRole("heading", { level: 1, name: /^Configuration / })).toBeVisible({ timeout: 20_000 });
          await settle(page, (await page.getByRole("heading", { level: 1 }).first().textContent())!.trim());
        }
        // The selection cookies and the theme cookie are what the page actually used.
        await expect(page.locator("html")).toHaveClass(theme === "dark" ? /\bdark\b/ : /^(?!.*\bdark\b)/);
        if (shot.prepare) await shot.prepare(page);
        await capture(page, `${shot.name}-${theme}-${width}.png`);
      }
      await context.close();
    });
  }
}
