import { expect, test, type BrowserContext, type Page } from "@playwright/test";

// Phase 1 gate (PRD §11): real login/logout, frontend handles 401/403,
// two tenants isolated. Runs against the real stack; accounts come from the
// backend's demo seeder (apps/backend/README.md).
const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const BASE_URL = process.env.E2E_BASE_URL ?? "http://localhost:3000";

// Sanctum only treats a request as a first-party (session) request when it
// carries the dashboard Origin/Referer, exactly as the browser's own fetch does.
// Raw API calls from the test must send them too, or every call is a 401.
const FIRST_PARTY = { Accept: "application/json", Origin: BASE_URL, Referer: `${BASE_URL}/` };

async function signIn(page: Page, email: string): Promise<void> {
  await page.goto("/login");
  await page.getByLabel("Email").fill(email);
  await page.getByLabel("Password").fill(PASSWORD);
  await page.getByRole("button", { name: "Sign in" }).click();
  await expect(page).not.toHaveURL(/\/login/);
}

type MeResponse = { data: { memberships: { role: string; organization: { id: string; slug: string } }[] } };

async function firstOrganizationId(page: Page): Promise<string> {
  const res = await page.request.get("/api/v1/me", { headers: FIRST_PARTY });
  expect(res.ok()).toBeTruthy();
  const me = (await res.json()) as MeResponse;
  expect(me.data.memberships).toHaveLength(1);
  return me.data.memberships[0].organization.id;
}

async function xsrfHeader(context: BrowserContext): Promise<Record<string, string>> {
  const cookie = (await context.cookies()).find((c) => c.name === "XSRF-TOKEN");
  expect(cookie, "XSRF-TOKEN cookie set by Sanctum").toBeDefined();
  return { ...FIRST_PARTY, "X-XSRF-TOKEN": decodeURIComponent(cookie!.value) };
}

test("unauthenticated visitors are sent to the sign-in page", async ({ page }) => {
  await page.goto("/");
  await expect(page).toHaveURL(/\/login/);
  await expect(page.getByRole("button", { name: "Sign in" })).toBeVisible();
});

test("wrong password is rejected with an inline error", async ({ page }) => {
  await page.goto("/login");
  await page.getByLabel("Email").fill("owner@acme.test");
  await page.getByLabel("Password").fill("definitely-not-the-password");
  await page.getByRole("button", { name: "Sign in" }).click();
  await expect(page.getByRole("alert")).toBeVisible();
  await expect(page).toHaveURL(/\/login/);
});

test("owner signs in, sees an honest empty overview, and signs out", async ({ page, isMobile }) => {
  test.skip(isMobile, "the account menu sign-out path is exercised on desktop");
  await signIn(page, "owner@acme.test");
  // Phase 4: the overview reads real metrics; before any traffic it says so instead of showing zeros.
  await expect(page.getByText("No traffic in the last 24 hours").first()).toBeVisible({ timeout: 15_000 });

  // Control: the same first-party request succeeds while signed in, so the 401
  // after sign-out below proves the session ended rather than a header problem.
  expect((await page.request.get("/api/v1/me", { headers: FIRST_PARTY })).status()).toBe(200);

  await page.getByRole("button", { name: /Account menu for/ }).click();
  await page.getByRole("menuitem", { name: "Sign out" }).click();
  await expect(page).toHaveURL(/\/login/);

  // The session is really gone server-side, not just in the UI.
  const me = await page.request.get("/api/v1/me", { headers: FIRST_PARTY });
  expect(me.status()).toBe(401);
});

test("tenants are isolated: another tenant's organization is a 404", async ({ browser }) => {
  const globex = await browser.newContext();
  const globexPage = await globex.newPage();
  await signIn(globexPage, "owner@globex.test");
  const globexOrgId = await firstOrganizationId(globexPage);
  await globex.close();

  const acme = await browser.newContext();
  const acmePage = await acme.newPage();
  await signIn(acmePage, "owner@acme.test");

  const orgs = await acmePage.request.get("/api/v1/organizations", { headers: FIRST_PARTY });
  expect(orgs.ok()).toBeTruthy();
  expect(JSON.stringify(await orgs.json())).not.toContain(globexOrgId);

  const crossTenant = await acmePage.request.get(`/api/v1/organizations/${globexOrgId}`, {
    headers: FIRST_PARTY,
  });
  expect(crossTenant.status()).toBe(404);
  const body = await crossTenant.json();
  expect(body.error?.request_id, "error envelope carries a request id").toBeTruthy();
  await acme.close();
});

test("a viewer cannot create projects: server returns 403", async ({ page, context }) => {
  await signIn(page, "viewer@acme.test");
  const orgId = await firstOrganizationId(page);

  const res = await page.request.post(`/api/v1/organizations/${orgId}/projects`, {
    headers: await xsrfHeader(context),
    data: { name: "Should not exist", slug: "should-not-exist" },
  });
  expect(res.status()).toBe(403);
});
