import { mkdirSync, renameSync } from "node:fs";
import { request as httpRequest } from "node:http";
import { randomBytes } from "node:crypto";
import { join } from "node:path";
import { expect, test, type APIRequestContext, type BrowserContext, type Page } from "@playwright/test";

// Optional demo recording (PRD §13): create a route in the UI → publish it in the UI → real
// traffic through Envoy → inspect the log in the request inspector. Opt-in with E2E_VIDEO=1.
// It builds its own environment (unique slug), so it never touches the gate specs' data, and
// it shows no secret (the route is unauthenticated; no key is created).
//
// Output: tests/e2e/screenshots/video/create-route-publish-inspect.webm (gitignored).
// GIF for the README (lead, locally):
//   ffmpeg -i create-route-publish-inspect.webm \
//     -vf "fps=10,scale=960:-1:flags=lanczos,split[a][b];[a]palettegen=stats_mode=diff[p];[b][p]paletteuse=dither=bayer:bayer_scale=5" \
//     -loop 0 apishield-demo.gif

const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const BASE_URL = process.env.E2E_BASE_URL ?? "http://localhost:3000";
const GATEWAY_PORT = Number(process.env.E2E_GATEWAY_PORT ?? 8080);
const FIRST_PARTY = { Accept: "application/json", Origin: BASE_URL, Referer: `${BASE_URL}/` };
const VIDEO_DIR = join(process.cwd(), "screenshots", "video");

test.describe.configure({ mode: "serial", timeout: 240_000 });
test.skip(({ isMobile }) => isMobile, "recorded once, in the desktop project");
test.skip(!process.env.E2E_VIDEO, "set E2E_VIDEO=1 to record the demo video");

function gateway(host: string, path: string): Promise<number> {
  return new Promise((resolve, reject) => {
    const req = httpRequest({ host: "127.0.0.1", port: GATEWAY_PORT, path, headers: { Host: host }, timeout: 10_000 }, (res) => {
      res.resume();
      res.on("end", () => resolve(res.statusCode ?? 0));
    });
    req.on("error", reject);
    req.on("timeout", () => req.destroy(new Error("gateway request timed out")));
    req.end();
  });
}

async function getJson<T>(api: APIRequestContext, path: string): Promise<T> {
  const res = await api.get(path, { headers: FIRST_PARTY });
  expect(res.status(), `GET ${path}`).toBe(200);
  return (await res.json()) as T;
}

async function post<T>(page: Page, context: BrowserContext, path: string, data: unknown): Promise<T> {
  const xsrf = (await context.cookies()).find((c) => c.name === "XSRF-TOKEN")!;
  const res = await page.request.post(path, { headers: { ...FIRST_PARTY, "X-XSRF-TOKEN": decodeURIComponent(xsrf.value) }, data });
  expect(res.status(), `POST ${path}: ${await res.text()}`).toBe(201);
  return (await res.json()) as T;
}

test("demo video: create route → publish → traffic → inspect", async ({ browser }) => {
  mkdirSync(VIDEO_DIR, { recursive: true });
  const context = await browser.newContext({
    baseURL: BASE_URL,
    viewport: { width: 1280, height: 800 },
    colorScheme: "dark",
    recordVideo: { dir: VIDEO_DIR, size: { width: 1280, height: 800 } },
  });
  await context.addCookies([{ name: "apishield_theme", value: "dark", url: BASE_URL }]);
  const page = await context.newPage();

  await page.goto("/login");
  await page.getByLabel("Email").fill("owner@acme.test");
  await page.getByLabel("Password").fill(PASSWORD);
  await page.getByRole("button", { name: "Sign in" }).click();
  await expect(page).not.toHaveURL(/\/login/);

  // Fixture through the API (not the subject of the video): a fresh environment and a service.
  const me = await getJson<{ data: { memberships: { organization: { id: string } }[] } }>(page.request, "/api/v1/me");
  const orgId = me.data.memberships[0].organization.id;
  const projects = await getJson<{ data: { id: string; slug: string }[] }>(page.request, `/api/v1/organizations/${orgId}/projects`);
  const projectId = projects.data.find((p) => p.slug === "storefront")!.id;
  const slug = `demo-${randomBytes(3).toString("hex")}`;
  const env = await post<{ data: { id: string; gateway_hostname: string } }>(page, context, `/api/v1/projects/${projectId}/environments`, { name: `Demo ${slug}`, slug });
  await post(page, context, `/api/v1/environments/${env.data.id}/services`, {
    name: "Catalog", targets: [{ host: "upstream-rest-a", port: 8080, weight: 100 }],
  });
  await context.addCookies([
    { name: "apishield_org", value: orgId, url: BASE_URL },
    { name: "apishield_project", value: projectId, url: BASE_URL },
    { name: "apishield_env", value: env.data.id, url: BASE_URL },
  ]);

  // 1. Create the route in the route editor.
  await page.goto("/routes/new");
  await page.getByLabel("Name", { exact: true }).fill("Catalog items");
  await page.getByLabel("Service").click();
  await page.getByRole("option", { name: "Catalog" }).click();
  await page.getByLabel("Path", { exact: true }).fill("/catalog");
  await page.getByLabel("Prefix rewrite").fill("/v1");
  await page.getByRole("button", { name: "Create route" }).click();
  await expect(page).toHaveURL(/\/routes$/);
  await expect(page.getByText("/catalog").first()).toBeVisible();

  // 2. Publish from the Configurations page.
  await page.goto("/configurations");
  await page.getByRole("button", { name: "Publish", exact: true }).click();
  const dialog = page.getByRole("dialog");
  await expect(dialog).toBeVisible();
  await dialog.getByRole("button", { name: "Publish", exact: true }).click();
  const deadline = Date.now() + 90_000;
  while ((await gateway(env.data.gateway_hostname, "/catalog/items")) !== 200) {
    if (Date.now() > deadline) throw new Error("route not live after 90 s");
    await page.waitForTimeout(1000);
  }
  await page.waitForTimeout(2000); // let the deployment progress settle on screen

  // 3. Real traffic through Envoy.
  for (let i = 0; i < 20; i++) expect(await gateway(env.data.gateway_hostname, "/catalog/items")).toBe(200);
  for (let i = 0; i < 3; i++) expect(await gateway(env.data.gateway_hostname, "/catalog/status/503")).toBe(503);
  const logDeadline = Date.now() + 20_000;
  for (;;) {
    const logs = await getJson<{ data: unknown[] }>(page.request, `/api/v1/environments/${env.data.id}/request-logs?limit=100`);
    if (logs.data.length >= 23) break;
    if (Date.now() > logDeadline) throw new Error(`only ${logs.data.length} of 23 logs ingested`);
    await page.waitForTimeout(500);
  }

  // 4. Inspect the log.
  await page.goto("/requests");
  await expect(page.getByText("/catalog/items").first()).toBeVisible({ timeout: 15_000 });
  await page.getByRole("button", { name: /^View request / }).first().click();
  await expect(page.getByRole("dialog")).toBeVisible();
  await page.waitForTimeout(2500);

  const video = page.video()!;
  await context.close();
  renameSync(await video.path(), join(VIDEO_DIR, "create-route-publish-inspect.webm"));
});
