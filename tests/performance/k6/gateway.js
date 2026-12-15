// APIShield gateway benchmark (k6, image grafana/k6:2.4.0 — docs/VERSIONS.md).
//
// One scenario per k6 run, chosen with -e SCENARIO=<name> (scripts/benchmark.sh runs them in
// turn so every run gets its own docker stats snapshots and raw output):
//
//   upstream_direct   GET upstream-rest-a:8080/v1/items, bypassing Envoy (baseline)
//   open              GET /open/items through Envoy, no auth
//   api_key           GET /keyed/items with X-API-Key (ext_authz → policy service → Redis)
//   jwt               GET /jwt/items with a RS256 bearer token (Envoy jwt_authn, inline JWKS)
//   rate_limit        GET /limited/items, one consumer, limit L per W s: exactly L × 200, rest 429
//   open_telemetry_stopped   same as open; benchmark.sh stops the telemetry receiver first
//   open_experiment   open route at EXPERIMENT_RATE (default 1000/s); recorded, never gating
//
// Load model: constant-arrival-rate (open model, requests are not throttled by latency), a
// warm-up scenario followed by the measured scenario. Every number in the report is taken
// from the "measure" scenario only. Thresholds encode correctness (status codes, no failed
// requests, exact 429 count); latency thresholds are always-true so the submetrics appear in
// the end-of-test summary without ever failing a run.

import http from "k6/http";
import { check, sleep } from "k6";
import { Counter } from "k6/metrics";

const SCENARIO = __ENV.SCENARIO || "open";
const GATEWAY_URL = __ENV.GATEWAY_URL || "http://envoy:8080";
const UPSTREAM_URL = __ENV.UPSTREAM_URL || "http://upstream-rest-a:8080";
const STATE_PATH = __ENV.STATE_PATH || "/perf/.state/bench.json";

const RATE = Number(__ENV.RATE || 200);
const WARMUP = __ENV.WARMUP || "15s";
const DURATION = __ENV.DURATION || "60s";
const EXPERIMENT_RATE = Number(__ENV.EXPERIMENT_RATE || 1000);
const EXPERIMENT_DURATION = __ENV.EXPERIMENT_DURATION || "30s";
const RL_RATE = Number(__ENV.RL_RATE || 50);
const RL_DURATION_S = Number(__ENV.RL_DURATION_S || 20);

const KNOWN = ["upstream_direct", "open", "api_key", "jwt", "rate_limit", "open_telemetry_stopped", "open_experiment"];
if (!KNOWN.includes(SCENARIO)) throw new Error(`unknown SCENARIO ${SCENARIO}; one of ${KNOWN.join(", ")}`);

// open() works only in the init context; the direct-upstream baseline needs no state.
const state = SCENARIO === "upstream_direct" ? null : JSON.parse(open(STATE_PATH));

const rlOk = new Counter("rl_ok");
const rl429 = new Counter("rl_429");
const rlOther = new Counter("rl_other");
const rlBadRetryAfter = new Counter("rl_bad_retry_after");

function target() {
  switch (SCENARIO) {
    case "upstream_direct":
      return { url: `${UPSTREAM_URL}/v1/items`, headers: {} };
    case "api_key":
      return { url: `${GATEWAY_URL}${state.paths.api_key}`, headers: { Host: state.host, "X-API-Key": state.api_key } };
    case "jwt":
      return { url: `${GATEWAY_URL}${state.paths.jwt}`, headers: { Host: state.host, Authorization: `Bearer ${state.jwt}` } };
    case "rate_limit":
      return { url: `${GATEWAY_URL}${state.paths.rate_limit}`, headers: { Host: state.host, "X-API-Key": state.rl_key } };
    default: // open, open_telemetry_stopped, open_experiment
      return { url: `${GATEWAY_URL}${state.paths.open}`, headers: { Host: state.host } };
  }
}

const TARGET = target();

function arrival(rate, duration, startTime) {
  return {
    executor: "constant-arrival-rate",
    exec: "run",
    rate,
    timeUnit: "1s",
    duration,
    startTime,
    preAllocatedVUs: Math.max(20, Math.ceil(rate / 10)),
    maxVUs: Math.max(200, rate),
    gracefulStop: "10s",
  };
}

function buildOptions() {
  const trendStats = ["avg", "min", "med", "max", "p(50)", "p(90)", "p(95)", "p(99)", "count"];
  const base = {
    discardResponseBodies: true,
    summaryTrendStats: trendStats,
    userAgent: "apishield-bench/k6",
    setupTimeout: "120s",
  };
  const latencyOnly = { "http_req_duration{scenario:measure}": ["max>=0"], "http_reqs{scenario:measure}": ["count>=0"] };

  if (SCENARIO === "rate_limit") {
    // No warm-up: it would spend the window's budget. The api_key run already warmed this path.
    return {
      ...base,
      scenarios: { measure: arrival(RL_RATE, `${RL_DURATION_S}s`, "0s") },
      thresholds: {
        ...latencyOnly,
        rl_ok: [`count==${state.rl_limit}`], // exactly the limit is allowed …
        rl_429: ["count>0"], // … the rest is rejected …
        rl_other: ["count==0"], // … and nothing else happens
        rl_bad_retry_after: ["count==0"],
        "http_req_failed{scenario:measure}": ["rate==0"], // 200 and 429 are the expected statuses
      },
    };
  }
  if (SCENARIO === "open_experiment") {
    return {
      ...base,
      scenarios: { warmup: arrival(Math.ceil(EXPERIMENT_RATE / 4), "10s", "0s"), measure: arrival(EXPERIMENT_RATE, EXPERIMENT_DURATION, "10s") },
      // Experiment only (PRD §12): the observed error rate is reported, never enforced.
      thresholds: { ...latencyOnly, "http_req_failed{scenario:measure}": ["rate>=0"] },
    };
  }
  return {
    ...base,
    scenarios: { warmup: arrival(Math.ceil(RATE / 2), WARMUP, "0s"), measure: arrival(RATE, DURATION, WARMUP) },
    thresholds: {
      ...latencyOnly,
      "checks{scenario:measure}": ["rate==1"], // every measured request answered 200
      "http_req_failed{scenario:measure}": ["rate==0"],
    },
  };
}

export const options = buildOptions();

export function setup() {
  if (SCENARIO !== "rate_limit") return {};
  // The policy service uses epoch-aligned fixed windows (gateway/policy/ratelimit.go). Start
  // the measured burst 1 s into a fresh window so all of it lands in a single window: the
  // exact-count assertion holds only then. The window must outlast the burst with margin.
  const windowMs = state.rl_window_seconds * 1000;
  if (RL_DURATION_S * 1000 + 15_000 > windowMs) throw new Error("RL_DURATION_S too long for the rate-limit window");
  const waitMs = windowMs - (Date.now() % windowMs) + 1000;
  console.log(`rate_limit: waiting ${waitMs} ms for a fresh ${state.rl_window_seconds}s window`);
  sleep(waitMs / 1000);
  return { windowStart: Math.floor(Date.now() / windowMs) * windowMs };
}

export function run() {
  const res = http.get(TARGET.url, {
    headers: TARGET.headers,
    responseCallback: SCENARIO === "rate_limit" ? http.expectedStatuses(200, 429) : http.expectedStatuses(200),
    timeout: "10s",
  });
  if (SCENARIO === "rate_limit") {
    // Zero samples first, so every counter threshold is evaluated even if it never increments.
    rlOk.add(0);
    rl429.add(0);
    rlOther.add(0);
    rlBadRetryAfter.add(0);
    if (res.status === 200) rlOk.add(1);
    else if (res.status === 429) {
      rl429.add(1);
      const retryAfter = Number(res.headers["Retry-After"]);
      if (!Number.isInteger(retryAfter) || retryAfter < 1 || retryAfter > state.rl_window_seconds) rlBadRetryAfter.add(1);
    } else rlOther.add(1);
    return;
  }
  check(res, { "status is 200": (r) => r.status === 200 });
}
