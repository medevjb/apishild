import { mkdirSync, writeFileSync } from "node:fs";
import { Agent, request as httpRequest } from "node:http";
import { createSign, generateKeyPairSync, randomBytes, randomUUID } from "node:crypto";
import { expect, test, type APIRequestContext, type BrowserContext, type Page } from "@playwright/test";

// Phase 3 gate (PRD §11): valid credential succeeds; invalid/revoked rejected;
// concurrent rate-limit test returns the expected 429s; no secret exposure;
// no policy bypass. Everything goes through the dashboard proxy → Laravel →
// reconciler → Envoy → policy service → Redis, against the sample upstreams.
// Outage behaviour (policy service stopped, Redis paused) is a CI shell step
// next to this spec, because it needs `docker compose`.
//
// The spec creates its own environment (unique slug per run), so it does not
// touch the Phase 2 gate data and can run against a stack that is not fresh.

const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const BASE_URL = process.env.E2E_BASE_URL ?? "http://localhost:3000";
const GATEWAY_PORT = Number(process.env.E2E_GATEWAY_PORT ?? 8080);
const FIRST_PARTY = { Accept: "application/json", Origin: BASE_URL, Referer: `${BASE_URL}/` };
const KEY_PATTERN = /^ask_[0-9a-f]{8}_[0-9A-Za-z]{8}_[0-9A-Za-z]{43}$/;
const REVOCATION_TARGET_MS = 5000;

type Json = Record<string, unknown>;
type Deployment = { id: string; state: string; reason: string | null; message: string | null };
type GatewayResponse = { status: number; headers: Record<string, string | string[] | undefined>; body: string };

test.describe.configure({ mode: "serial", timeout: 120_000 }); // publishes wait up to 90 s for the reconciler
test.skip(({ isMobile }) => isMobile, "gateway gate runs once, on desktop");

const agent = new Agent({ keepAlive: true, maxSockets: 200 });

function gateway(path: string, host: string, headers: Record<string, string> = {}, method = "GET"): Promise<GatewayResponse> {
  return new Promise((resolve, reject) => {
    const req = httpRequest(
      { host: "127.0.0.1", port: GATEWAY_PORT, path, method, agent, headers: { Host: host, ...headers }, timeout: 10_000 },
      (res) => {
        let data = "";
        res.on("data", (chunk) => (data += chunk));
        res.on("end", () => resolve({ status: res.statusCode ?? 0, headers: res.headers, body: data }));
      },
    );
    req.on("error", reject);
    req.on("timeout", () => req.destroy(new Error("gateway request timed out")));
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
    const body = (await getJson(page.request, `/api/v1/deployments/${accepted.data.id}`)) as { data: Deployment };
    if (["applied", "failed", "superseded"].includes(body.data.state)) return body.data;
    if (Date.now() > deadline) throw new Error(`deployment stuck in ${body.data.state}`);
    await new Promise((r) => setTimeout(r, 1000));
  }
}

// --- JWT helpers: RS256 signed with a key pair generated for this run only ---
const b64url = (input: Buffer | string) => Buffer.from(input).toString("base64url");
const { privateKey, publicKey } = generateKeyPairSync("rsa", { modulusLength: 2048 });
const KID = `e2e-${randomBytes(4).toString("hex")}`;
const ISSUER = "https://issuer.e2e.apishield.test";
const AUDIENCE = "apishield-e2e";

function signJwt(claims: Json, header: Json = { alg: "RS256", typ: "JWT", kid: KID }): string {
  const unsigned = `${b64url(JSON.stringify(header))}.${b64url(JSON.stringify(claims))}`;
  if (header.alg === "none") return `${unsigned}.`;
  const signature = createSign("RSA-SHA256").update(unsigned).sign(privateKey);
  return `${unsigned}.${b64url(signature)}`;
}

function claims(overrides: Json = {}): Json {
  const now = Math.floor(Date.now() / 1000);
  return { iss: ISSUER, aud: AUDIENCE, sub: "e2e-user-1", iat: now, nbf: now - 5, exp: now + 300, ...overrides };
}

// --- state shared across the serial tests ---
let environmentId = "";
let host = "";
let keyA = ""; // consumer A, used for auth checks and then revoked
let keyAId = "";
let keyB = ""; // consumer B, rate limit
let keyC = ""; // consumer C, independent bucket

test("setup: a fresh environment with key, rate-limit, IP and JWT routes is published", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  const me = (await getJson(page.request, "/api/v1/me")) as { data: { memberships: { organization: { id: string } }[] } };
  const orgId = me.data.memberships[0].organization.id;
  const projects = (await getJson(page.request, `/api/v1/organizations/${orgId}/projects`)) as { data: { id: string; slug: string }[] };
  const project = projects.data.find((p) => p.slug === "storefront")!;

  const slug = `p3-${randomBytes(3).toString("hex")}`;
  const env = await post<{ data: { id: string; gateway_hostname: string } }>(
    page, context, `/api/v1/projects/${project.id}/environments`, { name: `Phase 3 gate ${slug}`, slug }, 201,
  );
  environmentId = env.data.id;
  host = env.data.gateway_hostname;
  const base = `/api/v1/environments/${environmentId}`;

  const service = await post<{ data: { id: string } }>(page, context, `${base}/services`, {
    name: "REST",
    targets: [
      { host: "upstream-rest-a", port: 8080, weight: 50 },
      { host: "upstream-rest-b", port: 8080, weight: 50 },
    ],
  }, 201);

  const consumer = async (name: string) =>
    (await post<{ data: { id: string } }>(page, context, `${base}/consumers`, { name }, 201)).data.id;
  const createKey = async (consumerId: string) => {
    const body = await post<{ data: { id: string; secret: string; prefix: string; masked_key: string }; meta: { propagation: string } }>(
      page, context, `/api/v1/consumers/${consumerId}/keys`, { name: "e2e" }, 201,
    );
    expect(body.data.secret).toMatch(KEY_PATTERN);
    expect(body.data.masked_key).not.toContain(body.data.secret.slice(-43));
    expect(body.meta.propagation).toBe("synced");
    return body.data;
  };
  const a = await createKey(await consumer("Consumer A"));
  keyA = a.secret;
  keyAId = a.id;
  keyB = (await createKey(await consumer("Consumer B"))).secret;
  keyC = (await createKey(await consumer("Consumer C"))).secret;

  // No secret exposure: later reads never carry the secret.
  const keyRead = (await getJson(page.request, `/api/v1/keys/${keyAId}`)) as { data: Json };
  expect(JSON.stringify(keyRead)).not.toContain(keyA);
  expect(keyRead.data).not.toHaveProperty("secret");

  const rateLimit = await post<{ data: { id: string } }>(page, context, `${base}/policies`, {
    name: "100 per minute per consumer", type: "rate_limit", config: { requests: 100, window_seconds: 60, key_by: "consumer" },
  }, 201);
  const denyAll = await post<{ data: { id: string } }>(page, context, `${base}/policies`, {
    name: "deny everyone", type: "ip", config: { allow: [], deny: ["0.0.0.0/0", "::/0"] },
  }, 201);

  // Non-canonical CIDR is rejected with the canonical form, not silently rewritten.
  const bad = await page.request.post(`${base}/policies`, {
    headers: await writeHeaders(context),
    data: { name: "bad", type: "ip", config: { allow: ["10.0.0.1/8"], deny: [] } },
  });
  expect(bad.status()).toBe(422);
  expect(((await bad.json()) as { error: { code: string } }).error.code).toBe("cidr_not_canonical");

  const jwk = { ...(publicKey.export({ format: "jwk" }) as Json), kid: KID, alg: "RS256", use: "sig" };
  const issuer = await post<{ data: { id: string } }>(page, context, `${base}/jwt-issuers`, {
    name: "E2E issuer", issuer: ISSUER, audiences: [AUDIENCE], algorithms: ["RS256"], clock_skew_seconds: 60,
    jwks_source: "inline", jwks: { keys: [jwk] },
  }, 201);

  const route = (name: string, path: string, extra: Json) =>
    post(page, context, `${base}/routes`, {
      name, service_id: service.data.id, methods: ["GET"], path_match: "prefix", path, prefix_rewrite: "/v1", ...extra,
    }, 201);
  await route("open", "/open", {});
  await route("keyed", "/keyed", { auth: "api_key" });
  await route("limited", "/limited", { auth: "api_key", policy_ids: [rateLimit.data.id] });
  await route("ip denied", "/denied", { policy_ids: [denyAll.data.id] });
  await route("jwt", "/jwt", { auth: "jwt", jwt_issuer_id: issuer.data.id });

  const deployment = await publish(page, context, environmentId);
  expect(deployment.state, `${deployment.reason}: ${deployment.message}`).toBe("applied");
  expect((await gateway("/open/items", host)).status).toBe(200);

  // For the CI outage step (policy stopped, Redis paused): the host only, no secrets.
  mkdirSync(".state", { recursive: true });
  writeFileSync(".state/phase3.json", JSON.stringify({ host, env_tag: environmentId.replace(/-/g, "").slice(-8), protected_path: "/keyed/items", open_path: "/open/items" }));
});

test("API key: valid key passes with the verified consumer; missing, unknown and malformed keys get the same 401", async () => {
  const ok = await gateway("/keyed/echo", host, { "X-API-Key": keyA });
  expect(ok.status).toBe(200);
  const echoed = JSON.parse(ok.body) as { reserved_header_names: string[] };
  expect(echoed.reserved_header_names).toContain("x-apishield-consumer-id");

  const missing = await gateway("/keyed/echo", host);
  const unknown = await gateway("/keyed/echo", host, { "X-API-Key": keyA.replace(/.{43}$/, "A".repeat(43)) });
  const malformed = await gateway("/keyed/echo", host, { "X-API-Key": "not-a-key" });
  for (const res of [missing, unknown, malformed]) expect(res.status).toBe(401);
  // Uniform denial: no hint whether the prefix exists (request ids differ, so compare the code).
  const code = (r: GatewayResponse) => (JSON.parse(r.body) as { error: { code: string } }).error.code;
  expect(new Set([code(missing), code(unknown), code(malformed)]).size).toBe(1);
  expect(unknown.body).not.toContain(keyA.slice(0, 18));

  // A client cannot forge the identity header the gateway sets.
  const forged = await gateway("/keyed/echo", host, { "X-Apishield-Consumer-Id": randomUUID() });
  expect(forged.status).toBe(401);
});

test("rate limit: 150 concurrent requests in one window → exactly 100 allowed and 50 × 429 with Retry-After", async () => {
  // Start in a fresh epoch-aligned window with at least 20 s left.
  const secondsIntoWindow = Math.floor(Date.now() / 1000) % 60;
  if (secondsIntoWindow > 40) await new Promise((r) => setTimeout(r, (61 - secondsIntoWindow) * 1000));

  const results = await Promise.all(
    Array.from({ length: 150 }, () => gateway("/limited/items", host, { "X-API-Key": keyB })),
  );
  const ok = results.filter((r) => r.status === 200).length;
  const limited = results.filter((r) => r.status === 429);
  expect({ ok, limited: limited.length, other: results.length - ok - limited.length }).toEqual({ ok: 100, limited: 50, other: 0 });
  for (const r of limited) {
    const retryAfter = Number(r.headers["retry-after"]);
    expect(Number.isInteger(retryAfter)).toBe(true);
    expect(retryAfter).toBeGreaterThanOrEqual(1);
    expect(retryAfter).toBeLessThanOrEqual(60);
  }

  // Another consumer has its own bucket; spoofed XFF does not move B into a new one.
  expect((await gateway("/limited/items", host, { "X-API-Key": keyC })).status).toBe(200);
  expect((await gateway("/limited/items", host, { "X-API-Key": keyB, "X-Forwarded-For": "198.51.100.7" })).status).toBe(429);
});

test("IP policy: deny wins, and a spoofed X-Forwarded-For does not bypass it", async () => {
  expect((await gateway("/denied/items", host)).status).toBe(403);
  expect((await gateway("/denied/items", host, { "X-Forwarded-For": "203.0.113.10" })).status).toBe(403);
  expect((await gateway("/open/items", host)).status).toBe(200);
});

test("JWT: a valid RS256 token passes; missing, expired, wrong-audience, alg:none, tampered and query tokens do not", async () => {
  const valid = await gateway("/jwt/echo", host, { Authorization: `Bearer ${signJwt(claims())}` });
  expect(valid.status).toBe(200);
  expect((JSON.parse(valid.body) as { reserved_header_names: string[] }).reserved_header_names).toContain("x-apishield-jwt-sub");

  const denied = async (label: string, headers: Record<string, string>, path = "/jwt/echo") => {
    const res = await gateway(path, host, headers);
    expect([401, 403], `${label} → ${res.status}`).toContain(res.status);
  };
  await denied("missing", {});
  await denied("expired beyond skew", { Authorization: `Bearer ${signJwt(claims({ exp: Math.floor(Date.now() / 1000) - 600 }))}` });
  await denied("wrong audience", { Authorization: `Bearer ${signJwt(claims({ aud: "someone-else" }))}` });
  await denied("wrong issuer", { Authorization: `Bearer ${signJwt(claims({ iss: "https://evil.example" }))}` });
  await denied("alg none", { Authorization: `Bearer ${signJwt(claims(), { alg: "none", typ: "JWT" })}` });
  const [h, , s] = signJwt(claims()).split(".");
  await denied("tampered payload", { Authorization: `Bearer ${h}.${b64url(JSON.stringify(claims({ sub: "admin" })))}.${s}` });
  await denied("token in query", {}, `/jwt/echo?access_token=${signJwt(claims())}`);
  // Expired 30 s ago is inside the 60 s skew → still accepted.
  expect((await gateway("/jwt/echo", host, { Authorization: `Bearer ${signJwt(claims({ exp: Math.floor(Date.now() / 1000) - 30 }))}` })).status).toBe(200);
});

test("revocation: a revoked key is rejected by the gateway within 5 s, without a publish", async ({ page, context }) => {
  await signIn(page, "owner@acme.test");
  expect((await gateway("/keyed/items", host, { "X-API-Key": keyA })).status).toBe(200);

  const revoked = await post<{ data: { status: string }; meta: { propagation: string } }>(
    page, context, `/api/v1/keys/${keyAId}/revoke`, {}, 200,
  );
  const revokedAt = Date.now();
  expect(revoked.data.status).toBe("revoked");

  let elapsed = -1;
  while (Date.now() - revokedAt <= REVOCATION_TARGET_MS) {
    if ((await gateway("/keyed/items", host, { "X-API-Key": keyA })).status === 401) {
      elapsed = Date.now() - revokedAt;
      break;
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  console.log(`[evidence] revocation observed at the gateway after ${elapsed} ms (propagation: ${revoked.meta.propagation})`);
  expect(elapsed, "revoked key still accepted after 5 s").toBeGreaterThanOrEqual(0);

  // Idempotent: revoking again returns 200 and the key stays revoked.
  await post(page, context, `/api/v1/keys/${keyAId}/revoke`, {}, 200);
  expect((await gateway("/keyed/items", host, { "X-API-Key": keyA })).status).toBe(401);
});
