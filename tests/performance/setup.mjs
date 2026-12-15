#!/usr/bin/env node
// Benchmark fixture: builds a dedicated environment through the real API, exactly like the
// Phase 3/4 Playwright specs do (dashboard same-origin proxy → Laravel → reconciler → Envoy).
// Never writes to the database directly.
//
//   node tests/performance/setup.mjs            create + publish, write .state/bench.json (0600)
//   node tests/performance/setup.mjs --teardown revoke the two keys, delete the state file
//
// The state file holds secrets (two API keys, one signed JWT). It lives in a gitignored
// directory (tests/performance/.gitignore) and the keys are revoked by --teardown.
//
// Environment: E2E_BASE_URL (http://localhost:3000), E2E_GATEWAY_PORT (8080),
// DEMO_USER_PASSWORD (password), BENCH_RL_LIMIT (300), BENCH_RL_WINDOW (60).
// No dependencies: Node >= 20 standard library only.

import { chmodSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { request as httpRequest } from "node:http";
import { createSign, generateKeyPairSync, randomBytes, randomUUID } from "node:crypto";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const HERE = dirname(fileURLToPath(import.meta.url));
const STATE_DIR = join(HERE, ".state");
const STATE_FILE = join(STATE_DIR, "bench.json");

const BASE_URL = new URL(process.env.E2E_BASE_URL ?? "http://localhost:3000");
const ORIGIN = BASE_URL.origin;
// The stack publishes on 127.0.0.1 only; "localhost" may resolve to ::1 first.
const CONNECT_HOST = BASE_URL.hostname === "localhost" ? "127.0.0.1" : BASE_URL.hostname;
const DASHBOARD_PORT = Number(BASE_URL.port || 80);
const GATEWAY_PORT = Number(process.env.E2E_GATEWAY_PORT ?? 8080);
const PASSWORD = process.env.DEMO_USER_PASSWORD ?? "password";
const OWNER = "owner@acme.test";
const RL_LIMIT = Number(process.env.BENCH_RL_LIMIT ?? 300);
const RL_WINDOW = Number(process.env.BENCH_RL_WINDOW ?? 60);
const JWT_ISSUER = "https://issuer.bench.apishield.test";
const JWT_AUDIENCE = "apishield-bench";
const JWT_LIFETIME_S = 2 * 3600; // the whole benchmark takes well under an hour

const jar = new Map();

function fail(message) {
  console.error(`setup: ${message}`);
  process.exit(1);
}

/** Plain HTTP request; resolves with status, headers and the body as text. */
function raw({ port, path, method = "GET", headers = {}, body }) {
  return new Promise((resolve, reject) => {
    const payload = body === undefined ? undefined : Buffer.from(body);
    const req = httpRequest(
      {
        host: port === GATEWAY_PORT ? "127.0.0.1" : CONNECT_HOST,
        port,
        path,
        method,
        headers: { ...(payload ? { "Content-Length": payload.length } : {}), ...headers },
        timeout: 15_000,
      },
      (res) => {
        let data = "";
        res.setEncoding("utf8");
        res.on("data", (chunk) => (data += chunk));
        res.on("end", () => resolve({ status: res.statusCode ?? 0, headers: res.headers, body: data }));
      },
    );
    req.on("error", reject);
    req.on("timeout", () => req.destroy(new Error(`${method} ${path} timed out`)));
    if (payload) req.write(payload);
    req.end();
  });
}

function storeCookies(headers) {
  for (const line of headers["set-cookie"] ?? []) {
    const [pair] = line.split(";");
    const eq = pair.indexOf("=");
    if (eq > 0) jar.set(pair.slice(0, eq).trim(), pair.slice(eq + 1).trim());
  }
}

/** First-party request through the dashboard proxy, with session cookie and CSRF header. */
async function api(method, path, data, { expect, headers = {} } = {}) {
  const xsrf = jar.get("XSRF-TOKEN");
  const res = await raw({
    port: DASHBOARD_PORT,
    path,
    method,
    headers: {
      Host: BASE_URL.host,
      Accept: "application/json",
      Origin: ORIGIN,
      Referer: `${ORIGIN}/`,
      Cookie: [...jar].map(([k, v]) => `${k}=${v}`).join("; "),
      ...(data !== undefined ? { "Content-Type": "application/json" } : {}),
      ...(method !== "GET" && xsrf ? { "X-XSRF-TOKEN": decodeURIComponent(xsrf) } : {}),
      ...headers,
    },
    body: data === undefined ? undefined : JSON.stringify(data),
  });
  storeCookies(res.headers);
  if (expect !== undefined && res.status !== expect) {
    fail(`${method} ${path} → ${res.status} (expected ${expect}): ${res.body.slice(0, 500)}`);
  }
  return res.body ? JSON.parse(res.body) : {};
}

async function signIn() {
  await api("GET", "/sanctum/csrf-cookie");
  if (!jar.has("XSRF-TOKEN")) fail("no XSRF-TOKEN cookie from /sanctum/csrf-cookie");
  await api("POST", "/api/v1/auth/login", { email: OWNER, password: PASSWORD, remember: false }, { expect: 200 });
}

const b64url = (input) => Buffer.from(input).toString("base64url");

function gatewayGet(host, path, headers = {}) {
  return raw({ port: GATEWAY_PORT, path, headers: { Host: host, ...headers } });
}

async function publish(environmentId) {
  const accepted = await api("POST", `/api/v1/environments/${environmentId}/configurations/publish`, {}, {
    expect: 202,
    headers: { "Idempotency-Key": randomUUID() },
  });
  const deadline = Date.now() + 90_000;
  for (;;) {
    const { data } = await api("GET", `/api/v1/deployments/${accepted.data.id}`, undefined, { expect: 200 });
    if (["applied", "failed", "superseded"].includes(data.state)) return data;
    if (Date.now() > deadline) fail(`deployment stuck in ${data.state}`);
    await new Promise((r) => setTimeout(r, 1000));
  }
}

async function setup() {
  await signIn();
  const me = await api("GET", "/api/v1/me", undefined, { expect: 200 });
  const orgId = me.data.memberships[0].organization.id;
  const projects = await api("GET", `/api/v1/organizations/${orgId}/projects`, undefined, { expect: 200 });
  const project = projects.data.find((p) => p.slug === "storefront");
  if (!project) fail("seeded acme storefront project not found (run the seeder first)");

  const slug = `bench-${randomBytes(3).toString("hex")}`;
  const env = await api("POST", `/api/v1/projects/${project.id}/environments`, { name: `Benchmark ${slug}`, slug }, { expect: 201 });
  const environmentId = env.data.id;
  const host = env.data.gateway_hostname;
  const base = `/api/v1/environments/${environmentId}`;

  // One target, so the gateway numbers compare directly with the direct-upstream baseline (rest-a).
  const service = await api("POST", `${base}/services`, {
    name: "REST (benchmark)",
    targets: [{ host: "upstream-rest-a", port: 8080, weight: 100 }],
  }, { expect: 201 });

  const createKey = async (name) => {
    const consumer = await api("POST", `${base}/consumers`, { name }, { expect: 201 });
    const key = await api("POST", `/api/v1/consumers/${consumer.data.id}/keys`, { name: "benchmark" }, { expect: 201 });
    if (key.meta?.propagation !== "synced") fail(`key propagation is ${key.meta?.propagation}, expected synced`);
    return { id: key.data.id, secret: key.data.secret };
  };
  const apiKey = await createKey("Benchmark api_key");
  const rlKey = await createKey("Benchmark rate limit");

  const policy = await api("POST", `${base}/policies`, {
    name: `benchmark ${RL_LIMIT} per ${RL_WINDOW}s per consumer`,
    type: "rate_limit",
    config: { requests: RL_LIMIT, window_seconds: RL_WINDOW, key_by: "consumer" },
  }, { expect: 201 });

  // Inline JWKS from a key pair generated for this run only.
  const { privateKey, publicKey } = generateKeyPairSync("rsa", { modulusLength: 2048 });
  const kid = `bench-${randomBytes(4).toString("hex")}`;
  const jwk = { ...publicKey.export({ format: "jwk" }), kid, alg: "RS256", use: "sig" };
  const issuer = await api("POST", `${base}/jwt-issuers`, {
    name: "Benchmark issuer", issuer: JWT_ISSUER, audiences: [JWT_AUDIENCE], algorithms: ["RS256"], clock_skew_seconds: 60,
    jwks_source: "inline", jwks: { keys: [jwk] },
  }, { expect: 201 });
  const now = Math.floor(Date.now() / 1000);
  const header = b64url(JSON.stringify({ alg: "RS256", typ: "JWT", kid }));
  const claims = b64url(JSON.stringify({ iss: JWT_ISSUER, aud: JWT_AUDIENCE, sub: "bench-user", iat: now, nbf: now - 5, exp: now + JWT_LIFETIME_S }));
  const jwt = `${header}.${claims}.${b64url(createSign("RSA-SHA256").update(`${header}.${claims}`).sign(privateKey))}`;

  const route = (name, path, extra) => api("POST", `${base}/routes`, {
    name, service_id: service.data.id, methods: ["GET"], path_match: "prefix", path, prefix_rewrite: "/v1", ...extra,
  }, { expect: 201 });
  await route("bench open", "/open", {});
  await route("bench api_key", "/keyed", { auth: "api_key" });
  await route("bench rate limited", "/limited", { auth: "api_key", policy_ids: [policy.data.id] });
  await route("bench jwt", "/jwt", { auth: "jwt", jwt_issuer_id: issuer.data.id });

  const deployment = await publish(environmentId);
  if (deployment.state !== "applied") fail(`publish ${deployment.state}: ${deployment.reason}: ${deployment.message}`);

  // Sanity through the real gateway (the rate-limited route is left untouched on purpose).
  const checks = [
    ["open", await gatewayGet(host, "/open/items"), 200],
    ["api_key valid", await gatewayGet(host, "/keyed/items", { "X-API-Key": apiKey.secret }), 200],
    ["api_key missing", await gatewayGet(host, "/keyed/items"), 401],
    ["jwt valid", await gatewayGet(host, "/jwt/items", { Authorization: `Bearer ${jwt}` }), 200],
    ["jwt missing", await gatewayGet(host, "/jwt/items"), 401],
  ];
  for (const [label, res, want] of checks) {
    if (res.status !== want) fail(`gateway check "${label}" → ${res.status}, expected ${want}`);
  }

  mkdirSync(STATE_DIR, { recursive: true, mode: 0o700 });
  writeFileSync(STATE_FILE, JSON.stringify({
    created_at: new Date().toISOString(),
    environment_id: environmentId,
    environment_slug: slug,
    host,
    paths: { open: "/open/items", api_key: "/keyed/items", rate_limit: "/limited/items", jwt: "/jwt/items" },
    api_key: apiKey.secret,
    api_key_id: apiKey.id,
    rl_key: rlKey.secret,
    rl_key_id: rlKey.id,
    rl_limit: RL_LIMIT,
    rl_window_seconds: RL_WINDOW,
    jwt,
  }, null, 2), { mode: 0o600 });
  chmodSync(STATE_FILE, 0o600);
  // Non-secret summary only.
  console.log(JSON.stringify({ environment: slug, host, deployment: deployment.state, rl_limit: RL_LIMIT, rl_window_seconds: RL_WINDOW }));
}

async function teardown() {
  if (!existsSync(STATE_FILE)) return console.log("setup: no state file, nothing to revoke");
  const state = JSON.parse(readFileSync(STATE_FILE, "utf8"));
  await signIn();
  for (const id of [state.api_key_id, state.rl_key_id]) {
    await api("POST", `/api/v1/keys/${id}/revoke`, {}, { expect: 200 });
  }
  rmSync(STATE_FILE);
  console.log(`setup: revoked both benchmark keys of ${state.environment_slug} and removed the state file`);
}

(process.argv.includes("--teardown") ? teardown() : setup()).catch((err) => fail(err?.stack ?? String(err)));
