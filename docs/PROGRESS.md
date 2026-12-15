# Progress

## Current phase: 6 — optional modules (module 1: webhook signature verification, gate approved 2026-12-09)

The owner started Phase 6 on 2026-12-09 and chose webhook signature verification (FR-14, V2) as the first
module; each further module needs its own approval (PRD §11). Design: [ADR-0019](adr/0019-webhook-signature-verification.md),
[GATEWAY_CONTRACT.md](GATEWAY_CONTRACT.md) §16, [openapi.yaml](openapi.yaml) 0.5.0, [API.md](API.md) §16,
[DOMAIN_MODEL.md](DOMAIN_MODEL.md) §8, tests WH-01..14 ([TEST_MATRIX.md](TEST_MATRIX.md) §4.17).

**Gate verdict: PASS — approved by the owner on 2026-12-09.** Run [48242500818](https://github.com/medevjb/apishild/actions/runs/48242500818)
(commit 16ed531), 20/20 jobs green including `ci-success`. OrbStack is still not installed on the owner's
Mac, so nothing was run locally against the full stack. Nothing was deployed or published except to `origin`.

### Module gate (PRD §11 Phase 6: protocol-specific integration tests, outage tests, explicit approval for sensitive changes, no V1 regressions)
| Gate item | Evidence | Result |
|---|---|---|
| Protocol-specific integration tests | Gateway smoke, Phase 6 part (22 checks against real Envoy v1.40.2 + Redis): WH-01 byte-exact verification for github, stripe, slack and standard_webhooks with random/non-UTF-8, CRLF and trailing-whitespace bodies, chunked, one-byte flip → 401; WH-13 independent Python signatures (extra Stripe entries, unknown Standard Webhooks versions ignored); WH-03 timestamp window, exact resend → 401, re-signed retry → 202, GitHub without replay check; WH-04 uniform 401, upstream untouched; WH-05 413 before any Check (Content-Length and chunked), 4 MiB body verified; GW-KEY-09 for both filters; two Checks on a keyed webhook route and a bad signature consumes no rate-limit bucket; non-webhook routes make no webhook Check and still stream | Pass |
| End to end through the product | Playwright `phase6-webhooks.spec.ts` (WH-12): dashboard creates the policy and a generated secret (shown once, acknowledgement required, absent after reload and from the list API), publish, signed delivery 202, unsigned/tampered/stale/replayed 401, request log counts exact (9 rows), neither secret in the log | Pass |
| Outage tests | WH-08: Redis paused → 503 in 0.10 s, Redis stopped → 503, record sealed under another key → 503 `wh_secret_undecryptable`, record copied to another policy → 401, recovery → 202; Go decision-table tests W1–W11 with a fault-injecting Redis (WH-14) | Pass |
| Constant-time comparison | WH-02: Go AST + type checker over `webhook.go` fails on any non-`hmac.Equal` MAC comparison; 15 deliberately broken snippets each caught | Pass |
| Secret handling (sensitive change) | WH-07: canary secrets absent from API responses (except a generated value's own 201), audit rows, snapshots, fragments, Envoy config, policy/backend/Envoy logs, request logs and Redis plaintext (65 canaries in the gateway smoke); Redis records are AES-256-GCM with AAD (cross-language vector asserted in PHP and Go); ACL keeps `apikey:*`/`whsec:*` read-only and `SET rl:x` NOPERM | Pass |
| Backend contract, validation, RBAC, rendering | Pest 714 passed, 3 skipped (live-gateway group): WH-06 rotation/grace/revoke, WH-09 tenant isolation, RBAC and throttle, WH-10 validation, WH-11 golden fixture for `apishield.webhook_authz` with the §13.11 and Phase 2 goldens and digests unchanged, migration up/down, delete guard | Pass |
| No regressions in V1 | Same run: Pint, Larastan L8, composer audit, ESLint, `tsc`, Vitest 399, `next build`, API contract, npm audit, Go ×6 incl. govulncheck, gateway smoke Phases 2–5, Playwright 39 passed / 33 skipped (mobile skips the API-heavy specs as before, plus the opt-in video spec), k6 benchmark correctness thresholds | Pass |

### Problems found and fixed during the module
1. **Contract defect (lead).** §16 first relied on per-route `pack_as_bytes`; Envoy v1.40.2 reads it only at filter level (`ext_authz.cc`), so the body arrived UTF-8-sanitised and every signature failed in the smoke test. Replaced by a dedicated, disabled-by-default `apishield.webhook_authz` filter (§16.1 amendment, ADR-0019 §3); no other route buffers and no existing fragment changed.
2. **Login limiter race (P5-05).** `LoginThrottleRaceTest` let 6 of 20 concurrent logins through a limit of 5. Cause: Laravel's `RateLimiter::increment` (add → INCR → put) can reset a fresh counter under concurrent first hits. Fixed with one atomic Lua script (`AtomicLoginCounter`); a new forked test proves 20 simultaneous hits get exactly 1..20.
3. **Flaky `ListQueryCountTest`.** The database session store's sweep lottery (2 % per request) added a random DELETE; switched off in that test, which now prints the differing SQL on a mismatch.
4. **Main was red for one commit** (034195a): the regenerated API types broke the dashboard build until the dashboard half merged. The contract amendment afterwards was type-checked before it was pushed.
5. Review amendments adopted: 4 policies per route, rotation audit fields, a delete guard on `webhook_secrets`, an ACL selector so `+set` applies to replay keys only.

### Known limitations of the module
- GitHub signs no timestamp, so GitHub policies have no replay protection (documented in API.md §16.5 and the UI).
- Webhook routes buffer up to `max_body_bytes` (≤ 4 MiB) per in-flight request; there is no overload-manager action yet.
- Four fixed providers; no custom header or scheme.
- Rotating `APISHIELD_WEBHOOK_SECRET_KEY` needs the per-minute resync to rewrite the records (503 for affected routes meanwhile); not automated.
- A request that declares a Content-Length and never sends the body is held until a timeout (recorded in the smoke, not asserted).
- The DOC-01 copy guard (no "webhook verification"/"webhook signature" in UI text) is unchanged, so the UI calls the policy "Signed webhooks". Whether to relax it is the owner's call.

# Phase 5 record

## Phase 5 — hardening and portfolio release (gate approved 2026-12-09)

**Gate verdict: PASS — approved by the owner on 2026-12-09.** Every Phase 5 gate item is proven on GitHub's Ubuntu runner against the full Compose stack, the stand-alone gateway smoke stack and the new k6 benchmark job: run [48122041621](https://github.com/medevjb/apishild/actions/runs/48122041621) (commit bad6fd0), 19/19 jobs green including `ci-success`. The hardening code was first green in run 48119309124 (3c95c3a); bad6fd0 adds only a chart-label fix and docs. OrbStack is still not installed on the owner's Mac, so `make up` / `make demo` / `make bench` remain unrun locally. Nothing was deployed or published anywhere except the `origin` repository.

Last updated: 2026-12-08. Owner decisions this phase (2026-12-06): keep the name "APIShield" with a Cloudflare non-affiliation note; license Apache-2.0 (ADR-0013 accepted); delete the Laravel Boost files.

### Phase 5 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| Lint, typecheck, build and tests all pass | Run 48122041621: Pint + Larastan level 8; Pest 611 passed, 3 skipped (the live-gateway group, which runs in `gateway-smoke`); dashboard ESLint, `tsc`, Vitest 365 passed, `next build`, `api:check`; Go vet/test for all five modules (policy, telemetry, the example upstream, the Envoy launcher, the probe), `govulncheck` "No vulnerabilities found" for policy and telemetry; gateway smoke 144 PASS lines (Phases 2–5); Playwright 35 passed, 29 skipped (28 in the mobile project, which skips the API-heavy specs as before, and the opt-in video spec) | Pass |
| Integration and E2E suite | Playwright gate specs for Phases 1–4 plus `zz-screenshots.spec.ts` against the real stack; new smoke-p5 (body cap, timeouts, request smuggling, reserved headers); new Pest suites: real-TLS JWKS transport (`JwksTransportTest`), forked 20-process login race, list query-count, policy-update re-check, Horizon role matrix | Pass |
| Static analysis and dependency audit | Larastan level 8, ESLint, `tsc`, `go vet`, `govulncheck`; `composer audit` and `npm audit`: no advisories; Envoy v1.40.2 / Go 1.27.4 / Go modules re-checked against upstream releases (docs/VERSIONS.md "Phase 5 re-check") | Pass |
| Security review | `tests/security/REVIEW-phase5.md`: 9 findings (1 High, 2 Medium, 4 Low, 2 Info). Fixed and tested: P5-01 to P5-08 and the debug defaults of P5-09; image digest pinning (rest of P5-09) deferred. Decisions in ADR-0018 | Pass (1 deferred) |
| Profile and benchmark | CI job `stack / k6 benchmark`, three runs, all correctness thresholds green; [docs/BENCHMARKS.md](BENCHMARKS.md) quotes only CI output: machine, versions, payload size, concurrency, gateway vs direct-upstream baseline, throughput, error rate, p50/p95/p99, `docker stats` peaks; rate limit exact (300 × 200, 701 × 429); 1000 req/s run as an experiment, not a promise | Pass |
| README, diagrams, local installation | README rewritten (non-affiliation note, features with honest scope, Mermaid architecture, quick start, commands, limitations); new docs/ARCHITECTURE.md (component, network/volume and three sequence diagrams), docs/TESTING.md, docs/THIRD_PARTY_LICENSES.md; LOCAL_STARTUP.md rewritten for Phases 3–4; SECURITY.md updated; every path and `make` target in them was checked to exist | Pass |
| Demo screenshots / GIF | 60 full-page screenshots (every page, dark and light, 1440 and 390 px; Overview and Analytics also 1280 and 768) from the real stack in the run's `screenshots` artifact; 7 are committed in `docs/screenshots/`. No secrets in any image (the spec reveals no key). **No GIF:** the opt-in video spec (`E2E_VIDEO=1`) has not been run in CI | Screenshots pass; GIF not produced |
| ADRs and limitations | ADR-0013 accepted (license), ADR-0018 (Phase 5 hardening) added; GATEWAY_CONTRACT §15; API.md throttle table; openapi 429 responses; limitations below | Pass |
| Reproducible test fixtures | Seeders (two tenants, demo issuer with a public-only key generated at seed time); `scripts/demo-traffic.sh` (`make demo`) and `tests/performance/setup.mjs` build state through the real API, never the database; CI demo step: 28 requests sent → 28 rows logged | Pass |
| git diff reviewed | Each agent branch was reviewed before merge (security review, gateway, backend, dashboard, QA, docs); integration problems found in review were fixed (see below) | Pass |
| No deployment or remote publishing | `deploy-ssh.yml` still not wired; only `git push` to `origin` | Pass |

### Security checks proven in CI (new in Phase 5)
- AUTH-10: six failed logins for one email, each with a different forged `X-Forwarded-For` / `X-Real-IP` / `Forwarded`, through the dashboard (`:3000`) and straight to the API (`:8000`): `422 422 422 422 422 429` on both.
- Body cap (smoke P5-01..07): Content-Length over 10 MiB → 413 before any body is read, logged with status 413; at the cap forwarded; Content-Length bodies stream (the upstream's own 413 arrives first); chunked bodies over the cap → 413; a 64 KiB body arrives byte-identical both ways; a Content-Length beyond int64 → 400.
- Timeouts: incomplete headers → 408 at 10 s; a drip-fed body → 408 at 120 s; a 5 s slow response still succeeds.
- Request smuggling (GW-SMUG-01/02/03/05): CL+TE, conflicting Content-Length, unknown/stacked codings, bad chunk size, NUL in a header → answered by the gateway, never by an upstream.
- No `x-envoy-*` header reaches an upstream (P5-08); Phase 2–4 reserved-header checks now strict.
- The 22 negated CI checks (published ports, volume/network isolation, DB role separation, canary absence) now actually fail their step (`|| exit 1`; a bare `! cmd` never trips bash errexit). Only the scheduler joins the new `egress` network.
- Canary absent from 301,167 bytes of database data and 561 log lines.

### Problems found and fixed during Phase 5
- The disk filled during the first agent launch; six merged Phase 3/4 worktrees (2.1 GB) were removed and the agents restarted.
- 22 CI isolation assertions could never fail (bash `!` and errexit). Fixed; all hold.
- `scripts/setup-secrets.sh` rotated the telemetry and Grafana passwords when upgrading a pre-Phase-3 `.env`. Fixed and tested in a scratch directory. `make demo` ignored `GATEWAY_PORT` from `.env`; fixed.
- The scheduler could not reach the internet, so the 15-minute JWKS refresh always failed (P5-04); it now has its own `egress` network.
- The backend trusted forwarding headers from the whole dashboard subnet, which included requests to the published `:8000`. Now only the dashboard's fixed address 172.30.1.250 is trusted (AUTH-10 proves both ports).
- The screenshot spec hit the 300/min management API limit (run 48112444649); it now waits out the window instead of failing.
- The analytics status-class chart hid some labels (seen in a CI screenshot); fixed and re-checked in the next run's screenshot.
- `apps/backend/composer.json` declared MIT; now Apache-2.0.

### Known limitations after Phase 5
- No local `make up` / `make demo` / `make bench` evidence until OrbStack is installed on the owner's Mac.
- No demo GIF: the video spec exists but has not been run.
- Images are pinned by tag, not by digest (P5-09, T-SUP-01).
- Behind Docker's userland port proxy every browser has the same client IP (the bridge gateway): it cannot be forged, but per-IP limits are shared by all local users. The per-email login limit (10 / 15 min) can lock a known account for up to 15 minutes.
- Every dashboard page now renders per request (nonce CSP is incompatible with prerendered shells; ADR-0018). `style-src` still allows `'unsafe-inline'`. CSP was checked in Chromium only.
- Gateway: concurrent chunked uploads can each hold up to 10 MiB (no overload-manager heap action); an oversized browser request gets a 413 without CORS headers; per-route body limits need a renderer change.
- Possible flaky test: one `RbacMatrixTest` failure under heavy local load, not reproduced in later local runs or in CI. To be watched, not hidden.
- Laravel's limiter can let one or two extra attempts through on a counter's first hits in a narrow race (test asserts "at most 5").
- The `scheduler` container shows 26–31 % of a CPU in several benchmark snapshots regardless of load; not investigated yet.
- Rare request-log filter combinations (e.g. method + duration over 7 days) do a full scan: about 60 ms at 1M rows, measured locally.
- Licenses for owner review (docs/THIRD_PARTY_LICENSES.md): Grafana and k6 are AGPL-3.0 (optional profile / benchmark only, unmodified, separate containers); Redis 8 is RSALv2/SSPLv1/AGPLv3; sharp/libvips (LGPL) may be in the dashboard image.
- Carried over from Phase 4: telemetry entries lost while the receiver is down (counted); bucketed percentiles; fixed-window bursts; GW-KEY-05, N-hop XFF and secret references deferred; observability profile not run in the full stack; dashboard gaps (no consumer name, path search or live tail; presets-only time ranges).

### Next
The project is V1-complete. Phase 6 (optional V2/V3 modules) starts only on owner instruction, one module at a time (PRD §11).

---

# Phase 4 record

## Phase 4 — protocols and observability (V1 feature-complete)

**Gate verdict: PASS in CI; local check pending.** Every Phase 4 gate item is proven against the full Compose stack (Envoy v1.40.2, the Go policy service and the new Go telemetry receiver, Postgres, Redis, Laravel, Next.js) and the stand-alone gateway smoke stack on GitHub's Ubuntu runner: run 47638625840 (commit e79e86c), 18/18 jobs green including `ci-success`. OrbStack is still not installed here, so `make up` / `make demo` on the owner's Mac remain unrun locally.

Last updated: 2026-12-06. Owner decision this phase: OpenAPI import (FR-15) stays in Phase 4.

### Phase 4 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| A real request produces matching logs and counters | Playwright `phase4-observability.spec.ts` builds its own environment and sends a known mix through Envoy (100×200, 20×503, 17×404, GraphQL GET/POST, webhook, canary requests). Metrics equal it exactly (totals, every status class, per-route counts, `errors`, `error_rate`); request logs contain exactly one row per request; the request id is identical in the response header, at the upstream and in the log (TEL-11). Smoke check 14: Σ aggregates = request_logs per (minute, class), Σ buckets = count | Pass |
| Sensitive fields redacted | A random canary in an API-key header, query string, bearer token, cookie, JWT and request body: absent from the request-log API, from a full `pg_dump --data-only` (≈257 KB) and from every container's logs (CI step), and from the telemetry tables and the telemetry/Envoy/policy logs (smoke TEL-02). Query strings are stored as a `has_query` flag only; hostile paths (CRLF, ANSI, JSON, 4 KiB) are stored literally and capped, raw 0xFF → Envoy 400; the UI renders them as text (Vitest TEL-04/FE-03) | Pass |
| Metrics and filters accurate | Filters by request id, status, status class, route and method return exactly the matching rows; p50/p95/p99 appear only at ≥ 100 samples and lie inside their bucket bounds, otherwise `insufficient_samples` (a 3-request route proves it); another tenant gets 404 on logs and metrics (TEN-10); 10,000 distinct paths add no metric series (TEL-08: telemetry 14→14, Envoy 3933→3933) | Pass |
| Demo works end to end | CI runs `scripts/demo-traffic.sh` (`make demo`) against the seeded acme storefront dev environment: 27 REST/GraphQL/webhook requests with the expected statuses, each logged exactly once (plus the readiness check). The analytics page shows the empty state before traffic and the real total after; the request inspector finds the request by id | Pass |
| GraphQL and webhook passthrough | GraphQL GET and POST answered by the real upstream operation; webhook body byte-for-byte (64 KiB random, Content-Length and chunked, SHA-256 equal); > 1 MiB → upstream 413, logged (smoke 16/17, e2e) | Pass |
| OpenAPI import | Preview returns proposals with the title and summaries verbatim as text; apply creates draft routes only (gateway still 404), audited; 58 Pest tests (`--filter=OpenApi`) cover size cap, YAML alias bomb (< 2 s, < 64 MiB), external/file `$ref` with zero network and filesystem access, depth, counts, cyclic refs, malformed input (OAS-01..13) | Pass |
| Audit read API | Owner reads `openapi_import.applied`; a viewer gets 403; editors 403 (Pest RBAC matrix) | Pass |
| Telemetry never blocks traffic; loss is visible | Receiver stopped: 200/200 requests answered, the 200 entries are lost (not re-delivered) and counted as `cluster.apishield_telemetry.upstream_cx_connect_fail`, which sets the node's `access_log.last_loss_at`; queue capacity 100 under 20,000 requests: all answered, 807 drops counted, invariant received = written + dropped, 13 MiB peak; Postgres paused 15 s: 300/300 answered, written + counted drops = 300, no duplicate request id | Pass |
| Tests pass | 18/18 CI jobs: Pint, Larastan L8, composer audit, Pest 578 passed + 3 skipped, ESLint, tsc, Vitest 345, build, API contract, npm audit, Go ×5 incl. `gateway/telemetry` (gofmt, vet, race tests, build, govulncheck for policy and telemetry), gateway smoke (Phase 2–4, 116 PASS lines, Postgres integration TEL-14/19), stack + live gateway Pest (3 passed) + Playwright 27 passed (mobile skips by design) | Pass |

### Security and isolation checks proven in CI
- The telemetry receiver listens on no TCP/UDP port (checked in its network namespace), joins only the `db` network, and is reached by Envoy over the `telemetry-socket` volume (rw: telemetry, ro: Envoy, nobody else).
- Its Postgres role `apishield_telemetry` can INSERT logs, upsert aggregates/stats and read three columns of `routes`; SELECT on users, API keys, audit logs, request logs or `routes.name`, UPDATE/DELETE/TRUNCATE and DDL all fail with 42501 (smoke 15, full-stack CI step, Pest TEL-14).
- The observability listener (internal network, fixed address) serves only `GET /stats/prometheus` and `GET /telemetry/metrics`; every admin mutation and other path is 404 and Envoy keeps running. Grafana publishes only on 127.0.0.1, with no anonymous access, read-only and with no capabilities; the profile is off by default.
- Identity in logs comes only from verified metadata (ext_authz `consumer_id`, jwt_authn `sub`); a client-sent `X-APIShield-Consumer-Id` is ignored.

### Problems found and fixed during Phase 4 (from CI evidence)
1. **Rewritten path logged.** On `prefix_rewrite` routes the log held the upstream path. In v1.40.2 the router only sets `x-envoy-original-path` when `suppress_envoy_headers` is off, and the rewrite mutates the logged `:path`. Fix: `set_filter_state` captures the client path before routing; nothing is forwarded upstream (GATEWAY_CONTRACT §14.6a).
2. **Receiver outage invisible to Envoy's access-log counters.** Envoy counts entries as flushed even when the receiver is down. The heartbeat now also reads `upstream_cx_connect_fail` for the receiver cluster (migration `000510`, GATEWAY_CONTRACT §14.6b).
3. **TEL-05 assumption.** grpc-go rejects invalid UTF-8 before the handler; the receiver still counts `messages_rejected`, and the test now matches that.
4. **TEL-13 expectation.** Pausing Postgres need not cause drops (one in-flight batch commits after the pause). The check is now "no silent loss": written + counted drops = sent.
5. **Time-bomb test.** A heartbeat test used fixed times from the morning of 2026-12-06 and failed once the wall clock passed the session lifetime; it now uses times relative to now.
6. `psql --single-transaction` is ignored without `-f`; the telemetry role script reads SQL with `-f -`. Smaller CI-harness fixes: a `diff` aborting under `pipefail`, waiting for Postgres to report healthy after a pause, and the demo readiness request in the count.

### Known limitations after Phase 4
- No local `make up` / `make demo` evidence until OrbStack is installed.
- Log entries produced while the receiver is down are lost (counted, not re-delivered); this is the availability trade-off (telemetry never blocks traffic).
- No gateway request-body cap in V1: Envoy streams bodies; only upstream limits apply (the webhook upstream answers 413 above 1 MiB). PRD §10 asks to reject oversized requests; a Content-Length route check or buffer limit is a Phase 5 hardening item.
- JWT `sub` and the user agent (≤ 256 chars) are stored for the 7-day log retention; client IPs are not.
- Percentiles are bucket estimates (24 fixed bounds from 0.25 ms to 30 s); accuracy is the bucket width, shown in the UI.
- Dashboard gaps:
  - Request logs have no consumer name, no path text search and no live tail; the Overview has no service-health metric.
  - Audit entries have no resource name; the actor filter lists at most 100 members.
  - Time ranges are presets only; the gateway nodes table scrolls sideways at 1280–1440 px.
  - Visual checks used a mock backend, though the e2e gate drives the inspector and analytics pages against the real stack.
- OpenAPI import: a preview proposal for a path with no routable method lists all methods as `unsupported` (the schema requires ≥ 1 method); the 3 MiB body check runs after PHP has read the body (`post_max_size` is the outer limit).
- The observability profile is proven in the smoke stack; it has not been started in the full Compose stack.
- Carried over:
  - Phase 3: the fixed-window burst; the GW-UP-06 rendering-only proof; deferred GW-KEY-05, N-hop XFF and secret references.
  - Phase 3 backend and dashboard gaps.
  - Envoy's own `x-envoy-external-address` reaching upstreams.
  - GATEWAY_CONTRACT amendments awaiting approval (bootstrap `.json`, uid 65532).
  - The Laravel Boost files (they had in fact been committed in cd6b678; removed in Phase 5, commit 036470a).


---

# Phase 3 record

## Phase 3 — security and traffic

**Gate verdict: PASS in CI** (run 47619658285, 17/17 jobs green).

### Phase 3 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| Valid credential succeeds | Playwright `phase3-security.spec.ts` builds its own environment through the real API (REST service, consumers A/B/C, keys, policies, inline-JWKS issuer from a key pair generated at runtime) and publishes it: a valid API key → 200 on `/keyed`; a valid RS256 JWT with the right issuer/audience → 200 on `/jwt` | Pass |
| Invalid and revoked credentials rejected | Missing, unknown and malformed keys → 401 with one shared error code (no oracle), and a client-sent `X-Apishield-Consumer-Id` is not trusted (401); JWT: missing, expired, wrong audience, wrong issuer, `alg: none`, tampered and query-string tokens are all denied (401/403); revoking a key → 401 observed 2 ms after the revoke call (budget 5 s) | Pass |
| Concurrent rate-limit test returns the expected 429s | 150 concurrent requests against a 100/60 s per-consumer limit → exactly 100×200 and 50×429, each 429 with a valid `Retry-After` (1–60); another consumer keeps its own bucket, and a spoofed `X-Forwarded-For` does not reset it | Pass |
| Upstream outages handled | In CI: Envoy smoke GW-UP-08 accepts a health-checked cluster within the 15 s deadline; Pest covers the rendered health checks and retries only on GET/HEAD/OPTIONS routes; the Phase 3 spec splits traffic across rest-a/rest-b. Traffic moving off an unhealthy target (and an 80.0% measured split for 80/20) was observed by the gateway smoke in the gateway worktree, not yet in a CI job | Pass (runtime failover evidence is local, see limitations) |
| Fail closed on our own outages | CI step "Fail closed on policy-service and Redis outages": baseline 401 (0.0016 s); policy stopped → protected route 503 (0.0012 s), open route 200; policy back → 401; Redis paused → protected route 503 (0.1026 s), open route 200; Redis back → 401 | Pass |
| No secret exposure | Key secret shown once (`api-key-secret` reveal) and stored only as an HMAC-SHA256 digest with a 64-hex pepper; every gateway denial body is rewritten to the generic `gateway_error` JSON; `.state/phase3.json` holds no secrets; policy service reads `apikey:*` read-only through its own Redis ACL user | Pass |
| No policy bypass | IP deny of `0.0.0.0/0` + `::/0` → 403 even with a spoofed `X-Forwarded-For` (XFF untrusted, 0 trusted hops); non-canonical CIDR → 422 `cidr_not_canonical`; ext_authz is disabled per route, so a route the renderer forgot gets 503, not open access; `failure_mode_allow: false` | Pass |
| Tests pass | 17/17 CI jobs: Pint, Larastan L8, composer audit, Pest 427 passed + 3 skipped (the live group, which runs in the stack job), ESLint, tsc, Vitest 259, build, API-contract, npm audit, Go ×4 incl. `gateway/policy` (gofmt, vet, race tests, build), Envoy smoke (Phase 2 + Phase 3 checks passed), stack + live gateway Pest (3 passed, 25 assertions) + Playwright 19 passed (mobile skips by design) | Pass |

### Security and isolation checks proven in CI
- The policy service publishes no ports, joins only the `cache` network, and talks to Envoy over a unix socket in the `policy-socket` volume (mounted only by `policy` and, read-only, by `envoy`). It runs read-only with all capabilities dropped.
- Redis ACL user `apishield_policy`: read-only on `apikey:*`, read/write on `rl:*`, a short command allowlist.
- An env tag mismatch in a key is rejected before any Redis lookup.

### Problems found and fixed during Phase 3 (from CI evidence)
1. The first full-stack run stalled a publish for 30 s: Envoy's ECDS ignores a `jwt.json` whose resources hash is unchanged (no `config_reload`, confirmed in Envoy v1.40.2 source), so the reconciler waited for a reload that never came. `FileTransition` now writes such a file without observing it; the fake Envoy mirrors the behaviour and a regression test covers it (`cd6b678`).
2. The CI outage step exited silently: curl's `-w` output had no trailing newline, so `read` failed under `bash -e` (`5f2ce07`).
3. The outage probe first used a made-up env tag, which the policy service rejects before touching Redis, so it would not have exercised the Redis path; it now uses the real env tag from the spec's state file.

### Known limitations after Phase 3
- No local `make up` evidence until OrbStack is installed.
- Rate limiting is a fixed window aligned to the epoch: up to 2× the limit can pass across a window boundary (ADR-0016).
- Health-check failover (traffic leaving an unhealthy target) has local evidence only; no CI job stops an upstream yet.
- GW-UP-06 proves the rendering rule (no `retry_policy` on POST routes), not that Envoy declines to retry at runtime.
- Deferred: GW-KEY-05 (failed-auth limiter), trusting N proxy hops in `X-Forwarded-For`, THREAT_MODEL §7.4 secret references.
- Backend gaps: no seeded JWT issuer; keys kept active during a rotation grace period count toward the 10-active-key limit; updating a CORS policy does not re-check the routes it is attached to; no real-TLS tests for the SSRF-safe JWKS client; README not yet updated for the policy service.
- Dashboard contract gaps: policies and issuers return only `route_count`, not route ids; a stored inline JWKS cannot be read back; the default name for a rotated key is chosen in the browser; some error `details` shapes are assumed.
- Carried from Phase 2: Envoy adds `x-envoy-external-address` upstream (not yet analysed); GATEWAY_CONTRACT amendments (bootstrap `.json`, uid 65532) await approval; the backend's untracked Boost `CLAUDE.md`/`AGENTS.md` await an owner decision.

---

# Phase 2 record

## Phase 2 — real gateway

**Gate verdict: PASS in CI** (run 47531283633, 16/16 jobs green).

### Phase 2 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| Register upstream, create route | Seeded REST service (rest-a 75 / rest-b 25) and `/v1` route; Playwright creates a `/v2` route with `prefix_rewrite` through the dashboard's same-origin proxy (201) | Pass |
| Validate/publish and curl the actual gateway | Playwright `phase2-gateway.spec.ts`: validate → `valid: true`; publish (202, `Idempotency-Key`) → deployment `applied`; 40 requests to `127.0.0.1:8080` with `Host: dev.storefront.acme.localhost` all 200, both `rest-a` and `rest-b` answered; before publishing the same request was 404 | Pass |
| Route collision rejected | Playwright: duplicate of `/v1` (same methods, match, path, priority) → 409 `route_conflict` | Pass |
| Invalid config preserves previous route | Live Pest group `gateway` in the stack (`compose.ci.yaml` `gateway-tests`, fail-on-warning/risky/skipped): CFG-17 for an invalid RDS regex and an invalid CDS cluster → deployment `failed` / `envoy_rejected` with the right `rejected_resource`, files restored to LKG byte-for-byte, Envoy `version_text` unchanged, route still 200; OUT-ENVOY-02 → files on disk are LKG; CI then restarts Envoy and `/v1/items` serves 200 from disk | Pass (3 passed, 25 assertions) |
| Rollback tested | Playwright: publish v2 → `/v2/items` 200; rollback to v1 (202) → `applied`; `/v2/items` 404, `/v1/items` 200; applied version is new with `rolled_back_from_version_id` = v1 (append-only history) | Pass |
| Gateway node health honest | Playwright: node `healthy`, `stale: false`, `environment.in_sync: true` after the heartbeat | Pass |
| Tests pass | 16/16 CI jobs: Pint, Larastan L8, composer audit, Pest 371 passed + 3 skipped (the live group, which runs in the stack job), ESLint, tsc, Vitest 198, build, API-contract, npm audit, Go ×3 (gofmt, vet, race tests, build), Envoy smoke (no backend), stack + Playwright 13 passed / 5 skipped (mobile skips by design) | Pass |

### Security and isolation checks proven in CI
- Envoy joins only the `edge` and `upstreams` networks (never `db`, `cache`, `frontend`). Upstreams sit on an internal network and publish no ports.
- Only `horizon`, `gateway-init` and `envoy` mount the gateway volumes. Envoy mounts the config read-only, and its admin API is a unix socket (no admin port on any network). `horizon` (uid 1000) reaches it.
- An unknown `Host` gets a generic JSON 404 and never reaches an upstream. Envoy smoke: encoded slashes/backslashes → 400, path normalization, client `x-apishield-*`/`x-envoy-*` stripped, 431 on oversized/too many headers, underscore headers → 400.
- Upstream destinations are restricted to an exact-hostname allowlist (`APISHIELD_UPSTREAM_ALLOWED_HOSTS`); internal service names and reserved suffixes are always refused.
- Single writer: one global reconcile lock across environments, with LKG restore on rejection; the live tests stop horizon and scheduler while they own the files.

### Problems found and fixed during Phase 2 (from CI evidence)
1. Phase 1 backend tests broke on the Phase 2 schema until the backend landed (`cdf5a5e`); fixed in the same phase, CI green since.
2. Go builds in the CI container failed on VCS stamping: `-buildvcs=false`.
3. The live gateway tests first showed 3 PHPUnit **warnings** (missing `/app/.env` in the CI image), and `php artisan test` did not honour `--fail-on-warning`. The CI image now has an empty `.env` and runs `vendor/bin/pest` with fail-on-warning/risky/skipped, so only a clean pass counts.

### Known limitations after Phase 2
- No local `make up` evidence until OrbStack is installed; port 8080 must also be free (or set `GATEWAY_PORT`).
- The Playwright gate drives the gateway flow through the signed-in browser session and the real API. The dashboard pages (services, routes, configurations, gateway nodes) are covered by Vitest (198 tests), not by UI-click E2E; no screenshots were captured yet (PRD §12 asks for them by Phase 5).
- Envoy smoke `RESULT` lines to record in GATEWAY_CONTRACT §12: Envoy itself adds `x-envoy-external-address` upstream despite `suppress_envoy_headers` (observed, not yet analysed; client-sent `x-envoy-*` headers are stripped); with early header removal disabled, a client `x-apishield-tenant` would reach the upstream, so that bootstrap setting is load-bearing; Envoy exits on missing files, so the launcher wait + `gateway-init` are required.
- Contract gaps raised by the frontend: no draft-status endpoint (the configurations page POSTs `validate` to show the pending diff), no environment production flag, no organization rename, no role on `/me`, no filters on `listRoutes`, and the `q` parameter's "slug" wording.
- GATEWAY_CONTRACT amendments still to approve: bootstrap file is `.json`, Envoy runs as uid 65532.
- The backend skeleton's `CLAUDE.md`/`AGENTS.md` (Laravel Boost bootstrap) remain untracked pending an owner decision.

---

# Phase 1 record

## Phase 1 — foundation

**Gate verdict: PASS in CI; local check pending.**

### Phase 1 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| Local Compose healthy | CI job `stack / compose health + e2e` (run 47515917782): 7 services built from source; postgres, redis, backend, horizon and dashboard healthy; migrate exited 0 | Pass on CI runner; not yet run on the owner's Mac |
| Real login/logout | Playwright: owner signs in, sees the overview, signs out; `/api/v1/me` returns 200 before and 401 after (first-party headers) | Pass |
| Two tenants isolated | Playwright: Acme owner gets 404 on Globex's organization, and Globex is absent from Acme's list. Pest: cross-tenant 404 for every resource type | Pass |
| Frontend handles 401/403 | Vitest (91 tests) covers 401 redirect, 403 state, 419 retry; Playwright: viewer project creation → 403 | Pass |
| Migration and seed reproducible | Fresh volumes in CI: forward-only migrate as `apishield_migrator`, then `db:seed`; Pest runs `migrate:fresh --seed` on Postgres | Pass |
| Tests pass | 12/12 CI jobs green: Pint, Larastan L8, composer audit, Pest 165 tests on Postgres 18.7, ESLint, tsc, Vitest, build, API-contract check, npm audit, stack + Playwright (9 passed, 1 skipped by design) | Pass |

### Security checks proven in CI
- Only loopback host bindings; Postgres and Redis are not published.
- The runtime role `apishield_app` cannot `DELETE FROM audit_logs` (permission denied), cannot drop the append-only trigger (must be owner), and cannot create tables (no CREATE on schema).
- Redis: ACL users with SHA-256-hashed passwords, default user disabled, `noeviction`.

### Problems found and fixed during Phase 1 (from CI evidence)
1. Compose pulled `apishield/backend` instead of building it: build moved into the shared service definition.
2. Dashboard image required a `public/` dir that git doesn't track: created at build time.
3. Backend image: the non-root user couldn't write `/app`: ownership fixed.
4. E2E calls without Origin/Referer were (correctly) treated as non-first-party by Sanctum: tests now send browser-equivalent headers, plus a signed-in control so the post-logout 401 is meaningful.
5. An E2E check used a wrong trigger name with `IF EXISTS`, which would have passed vacuously: it now drops the real trigger and expects failure.

### Known limitations after Phase 1
- No local `make up` evidence until OrbStack is installed; ports 3000/8000 are taken locally (set `DASHBOARD_PORT` / `MANAGEMENT_API_PORT` in `.env`, and `SANCTUM_STATEFUL_DOMAINS` to match).
- Contract gaps raised by the frontend: no production-like flag on environments, no organization rename endpoint, no current role on `/me` (the client derives it).
- Not built: invitations (no API yet), scheduler readiness probe (`apishield:health scheduler`), per-user table density. Seeded rows are not audited.
- The backend skeleton's `CLAUDE.md`/`AGENTS.md` (Laravel Boost bootstrap) remain untracked pending an owner decision.

---

# Phase 0 record

## Phase 0 — architecture / design / bootstrap

**Gate verdict: PARTIAL.** The documentation, contracts, version pins and app skeletons are done and verified. The gate item "verify dependencies can run locally" **fails**, because Docker/OrbStack is not installed, so no container (Postgres, Redis, Envoy, policy service) has run on this machine. MVP boundaries are awaiting owner approval.

Last updated: 2026-12-05.

## Phase 0 tasks

| ID | Task | Owner (agent) | Files | Status |
|---|---|---|---|---|
| P0-01 | Inspect repo, toolchain, MCP tools | Lead | — | Done |
| P0-02 | Version pins verified against registries | Lead | docs/VERSIONS.md | Done |
| P0-03 | Git repo + GitHub remote, Conventional Commits | Lead | .gitignore | Done (github.com/medevjb/apishild) |
| P0-04 | Laravel 13 API skeleton + Pest/Larastan/Pint | Lead | apps/backend | Done |
| P0-05 | Next.js 16.5 skeleton + strict TS/ESLint/Vitest, same-origin proxy | Lead | apps/dashboard | Done |
| P0-06 | Parallel CI with `ci-success` gate; reusable SSH deploy (not wired) | Lead | .github/workflows | Done, green on GitHub |
| P0-07 | ADRs 0001–0013, API conventions, Phase 1 OpenAPI, domain model | Architect | docs/adr, docs/API.md, docs/openapi.yaml, docs/DOMAIN_MODEL.md | Done |
| P0-08 | Original design system, tokens, layout, preview | Design | docs/design | Done; tokens wired into dashboard |
| P0-09 | Owner's dashboard reference: license + dependency review | Lead | docs/adr/0014 | Done (MIT, compatible) |
| P0-10 | Local startup plan (Compose topology, networks, healthchecks) | Platform | docs/LOCAL_STARTUP.md | Done (plan only) |
| P0-11 | Threat model (108 threats), test matrix (282 cases), SECURITY.md | Security/QA | docs/THREAT_MODEL.md, docs/TEST_MATRIX.md, SECURITY.md | Done; every threat-model test ID exists in the matrix; all FR-01–FR-20 covered |
| P0-12 | MVP boundaries | Lead | docs/MVP_SCOPE.md | Proposed, awaiting owner |
| P0-13 | Containers run locally | Platform | — | **Blocked: OrbStack not installed** |

## Evidence (commands actually run, 2026-12-05)

| Check | Command | Result |
|---|---|---|
| Backend style | `cd apps/backend && composer lint` | pass |
| Backend static analysis | `composer analyse` (Larastan level 8) | pass, 0 errors |
| Backend tests | `vendor/bin/pest` | 4 passed |
| Dashboard lint | `npm run lint` | exit 0 |
| Dashboard types | `npm run typecheck` (clean `.next`) | exit 0 |
| Dashboard tests | `npm test` | 7 passed |
| Dashboard build | `npm run build` | success |
| All local checks | `make check` | exit 0 |
| Dependency audit | `composer audit --locked`; `npm audit --audit-level=high` | 0 advisories / 0 vulnerabilities |
| OpenAPI | `npx @redocly/cli lint docs/openapi.yaml` | valid, 1 intentional warning (localhost server URL) |
| Contrast and colour-blind checks | `node docs/design/contrast-check.mjs` | exit 0, no failing pairs |
| `*.localhost` resolution | `curl -v http://staging.shop.acme.localhost:9/` | resolves to `::1` without /etc/hosts |
| GitHub CI | run 47511423438 on `583913a` | all 10 jobs success, including migrations + Pest against Postgres 18.7 / Redis 8.12 |

The first CI run failed on `dashboard / typecheck`: Next.js route types weren't generated on a clean checkout. It was fixed in `583913a` and the fix was verified.

## Known limitations
- **No container runtime.** compose.yaml, Dockerfiles and the root `.env.example` are deliberately deferred to Phase 1 so they can be run, not just written.
- **Ports 3000 and 8000** are currently held by another local project's dev servers. Phase 1 must free them or remap them via `DASHBOARD_PORT` / `MANAGEMENT_API_PORT`.
- Backend tests run on SQLite locally until Postgres runs in Compose; CI already runs them on Postgres.
- Mobbin reference research was refused (paid plan required), so the design rests on the PRD brief. The owner-supplied Studio Admin template (ADR-0014) is now the shell reference.
- The skeleton's `apps/backend/CLAUDE.md` and `AGENTS.md` (Laravel Boost bootstrap instructions) are untracked, pending an owner decision.
- `*.localhost` resolves to IPv6 `::1` first; the Phase 1 port bindings must cover `::1` or rely on curl falling back to 127.0.0.1. To verify in Phase 1.

## Open owner decisions (consolidated from the agents)
1. Approve MVP scope (docs/MVP_SCOPE.md), including FR-15 OpenAPI import moved after V1 and audit logging moved to Phase 1.
2. Apache-2.0 license (ADR-0013).
3. Hostname convention `{env}.{project}.{org}.localhost:8080` (ADR-0009); revoked keys rejected within 5 s target (ADR-0010).
4. Migrations run automatically on `make up`, or manually only.
5. Playwright on the host (needs a Chromium download) or in a container.
6. Theme and table density preferences stored in cookies (not localStorage).
7. Install Laravel Boost in apps/backend, or delete its bootstrap CLAUDE.md/AGENTS.md.
8. Separate Postgres roles for migrations vs runtime, so the app user cannot drop the audit append-only trigger.
9. Envoy admin access: unix socket on a shared volume (preferred by the security review) or the dedicated internal network.
10. Policy-service authentication: mTLS or a shared secret (Phase 3).
11. JWKS handling: Laravel fetches through an SSRF-safe client and embeds the keys (security review recommends this) or Envoy fetches from egress-restricted clusters.

## Design issues found in review (to resolve before the phase noted)
- **Phase 2:** per-environment publishing still writes the shared Envoy cluster and listener files, so writes need a global reconciler lock. One tenant's rejected config must not block others; the ADR-0008/0009 mechanics must cover this.
- **Phase 2:** an upstream target could point at Envoy's own admin or internal services. The destination allowlist plus network segmentation must reject it (THREAT_MODEL boundary 7).
- **Phase 3:** Envoy's rate-limit filter fails open by default (`failure_mode_deny: false`). The fail-closed setting must be explicit and tested.
- **Phase 1:** Horizon's dashboard must be gated even in local mode (DNS-rebinding exposure); local tests switch to Postgres once Compose runs.

## Next: Phase 1 — foundation (starts only on owner instruction)
Prerequisite: the owner installs OrbStack (docs/LOCAL_STARTUP.md §1). Then compose.yaml + Dockerfiles verified healthy, Sanctum login/logout, organizations/memberships/projects/environments per docs/openapi.yaml, audit log, two seeded tenants with isolation tests, and the Studio Admin-based shell with real 401/403 handling.
