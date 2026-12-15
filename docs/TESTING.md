# Testing

How APIShield is tested, how to run each layer locally, and what each phase gate proved. Test case IDs (e.g. `TEL-02`, `GW-RL-04`) refer to [TEST_MATRIX.md](TEST_MATRIX.md); threats refer to [THREAT_MODEL.md](THREAT_MODEL.md). Counts and run ids come from [PROGRESS.md](PROGRESS.md), which stays the source of truth.

## 1. Layers

```mermaid
flowchart BT
  U["Unit: Pest Unit, Vitest, Go unit tests"]
  I["Integration: Pest Feature on PostgreSQL + Redis, Go redisintegration / pgintegration"]
  G["Gateway: Envoy smoke suite (Phases 2-4), live Pest group 'gateway'"]
  E["End to end: Playwright gate specs on the full Compose stack, CI outage / canary / demo steps"]
  U --> I --> G --> E
```

| Layer | Where | Runs against | In CI job |
|---|---|---|---|
| Pest unit | `apps/backend/tests/Unit` | PHP only (renderer, digests, redaction, percentiles, roles, architecture rules) | `backend / tests` |
| Pest feature | `apps/backend/tests/Feature/{Auth,Tenancy,Audit,Platform,Gateway,Security,Telemetry}`, `OpenApiImport*Test.php` | Real PostgreSQL and Redis (`TestDatabaseGuard` refuses SQLite and databases whose name does not end in `_test`) | `backend / tests` |
| Pest concurrency | `apps/backend/tests/Concurrency` (`GatewayRaceTest`, `LastOwnerRaceTest`) | Real PostgreSQL across connections | `backend / tests` |
| Pest live gateway | `apps/backend/tests/Gateway` (group `gateway`: CFG-17, CFG-06, HLTH-03) | Real Envoy, inside the stack via `compose.ci.yaml` service `gateway-tests`. Skipped unless `APISHIELD_GATEWAY_LIVE=1` (these are the 3 skips in a normal run) | `stack` |
| Vitest | `apps/dashboard/src/**/*.test.ts(x)` | Node environment, jsdom per file for component tests; API client, 401/403/419 handling, forms, views, hostile text rendering | `dashboard / test` |
| Contract | `npm run api:check` | Generated TypeScript types must equal `docs/openapi.yaml` | `dashboard / api-contract` |
| Go unit | `gateway/policy`, `gateway/telemetry`, `examples/upstream`, `infrastructure/docker/probe`, `infrastructure/docker/envoy/launcher` | `go test -race` | `go / <module>` |
| Go integration | `gateway/policy/redis_integration_test.go` (build tag `redisintegration`), `gateway/telemetry/pg_integration_test.go` (build tag `pgintegration`) | Real Redis with the contract ACL; real PostgreSQL with the telemetry role. Built into test images and run by the smoke suite, so they are never silently skipped | `gateway-smoke` |
| Gateway smoke | `gateway/envoy/ci/smoke.sh` (sources `smoke-p3.sh`, `smoke-p4.sh`; stack `compose.smoke.yaml`) | Real Envoy v1.40.2, policy service, telemetry receiver, Redis, PostgreSQL, sample upstreams, Prometheus and Grafana; no Laravel. `PASS` lines are hard assertions, `RESULT` lines record observations for GATEWAY_CONTRACT | `gateway-smoke` |
| Playwright | `tests/e2e/specs/phase{1..4}-*.spec.ts` | The full Compose stack through `http://localhost:3000` and `127.0.0.1:8080`; projects `desktop` (1440×900) and `mobile` (Pixel 7). Gateway specs run on desktop only | `stack` |
| Stack checks | Shell steps in `.github/workflows/ci.yml` job `stack` | Full Compose stack | `stack` |

Static checks: Pint, Larastan level 8, ESLint, `tsc` (strict), gofmt, `go vet`, `composer audit --locked`, `npm audit --audit-level=high`, `govulncheck` (policy and telemetry).

## 2. Running each layer locally

All commands from the repository root unless noted.

### Backend (host PHP 8.4)
Pest needs a real PostgreSQL and Redis on `127.0.0.1:5432` / `6379` (settings in `apps/backend/phpunit.xml`: database `apishield_test`, user `postgres`; CI uses its own service containers with these values overridden). The Compose stack does not publish its Postgres or Redis, so point the tests at a separate, disposable instance; never at the stack's data.

```bash
cd apps/backend
composer lint                  # Pint
composer analyse               # Larastan level 8
vendor/bin/pest                # Unit + Feature + Concurrency; the live gateway group skips
vendor/bin/pest --filter=OpenApi
composer audit --locked
```

The live gateway group only runs inside the stack (it writes the shared Envoy files, so horizon and scheduler must be stopped). This is what CI does; do it only on a disposable stack:

```bash
docker compose exec -T postgres psql -U postgres -c 'CREATE DATABASE apishield_gateway_test OWNER apishield_migrator'
docker compose stop scheduler horizon
docker compose -f compose.yaml -f compose.ci.yaml run --rm --no-deps --build gateway-tests
docker compose start horizon scheduler
```

### Dashboard (host Node 24+)
```bash
cd apps/dashboard
npm run lint
npm run typecheck              # next typegen && tsc --noEmit
npm test                       # Vitest
npm run build
npm run api:check              # types match docs/openapi.yaml
npm audit --audit-level=high
```

`make check` runs lint, typecheck, test and build for both apps.

### Go modules
Go is not required on the host; CI uses the `golang:1.27.4-trixie` image. For each of `gateway/policy`, `gateway/telemetry`, `examples/upstream`, `infrastructure/docker/probe`, `infrastructure/docker/envoy/launcher`:

```bash
test -z "$(gofmt -l .)" && go vet ./... && go test -race -count=1 ./...
CGO_ENABLED=0 GOOS=linux go build -trimpath -buildvcs=false ./...
go run golang.org/x/vuln/cmd/govulncheck@v1.10.0 ./...      # policy and telemetry in CI
```

Or without a host toolchain:
```bash
docker run --rm -v "$PWD":/src -w /src/gateway/policy golang:1.27.4-trixie go test -race ./...
```

### Gateway smoke (Docker)
```bash
gateway/envoy/ci/smoke.sh            # build, run all Phase 2-4 checks, tear down
KEEP=1 gateway/envoy/ci/smoke.sh     # leave the smoke stack (project apishield-gwsmoke) running
```
It uses its own Compose project and generates its secrets at runtime. It publishes the gateway on `GATEWAY_PORT` (default 8080), so stop the main stack or set another port first. The Phase 4 part sends tens of thousands of requests and pauses Postgres; CI allows 40 minutes.

### Playwright (full stack)
```bash
make up && make seed
make e2e                             # cd tests/e2e && npm ci && npx playwright test
cd tests/e2e && E2E_BASE_URL=http://localhost:3000 npx playwright test specs/phase1-auth-tenancy.spec.ts   # one spec
```
The first run needs a Chromium download (`npx playwright install chromium`). The gateway specs create their own environments through the real API, and `phase2-gateway.spec.ts` publishes the seeded Acme dev configuration and adds a `/v2` route to it. Specs write state for later CI steps to `tests/e2e/.state/` (no secrets are stored there; the Phase 4 file holds the random canary).

### Full-stack CI steps
The `stack` job in `.github/workflows/ci.yml` also runs these shell steps after `docker compose up`: smoke probes and loopback-only port check; gateway isolation (networks, volume mounts, admin socket reachable only from horizon); observability listener path allowlist; database role separation for `apishield_app` and `apishield_telemetry`; seed; Playwright; canary search over a full `pg_dump --data-only` and all container logs; `make demo` with an exact request-log count; policy-service and Redis outage (fail closed, bounded time); live gateway Pest group and an Envoy restart from LKG files. They can be copied and run against a disposable local stack; the outage step stops and pauses containers.

## 3. What each phase gate proved

| Phase | CI run | Jobs | Proved (summary; details and evidence in PROGRESS.md) |
|---|---|---|---|
| 0 | 47511423438 | 10/10 | Skeletons, lint/static/test/build green; Pest on Postgres 18.7 / Redis 8.12 in CI. Gate verdict PARTIAL: no container runtime on the owner's machine |
| 1 | 47515917782 | 12/12 | Compose stack healthy on the runner; real login/logout; two tenants isolated (404); 401/403/419 handled; forward-only migrate as `apishield_migrator` then seed on fresh volumes; app role cannot delete audit rows, drop the trigger or create tables; loopback-only bindings. Pest 165, Playwright 9 passed |
| 2 | 47531283633 | 16/16 | Upstream registered, route published, 40 real requests through Envoy to both weighted targets; 409 on route collision; invalid RDS/CDS rejected by Envoy with files restored to LKG byte-for-byte and the route still serving; Envoy restart serves from disk; rollback as a new version; node health honest. Pest 371 + 3 skipped, Vitest 198, Playwright 13 passed |
| 3 | 47619658285 | 17/17 | Valid key and RS256 JWT pass; missing/unknown/malformed keys share one 401; JWT `alg: none`, expired, wrong audience/issuer, tampered and query tokens rejected; revoked key rejected 2 ms after revoke; 150 concurrent requests on a 100/60 s limit → exactly 100×200 and 50×429 with `Retry-After`; spoofed XFF ignored; policy service and Redis outages → 503 on protected routes, open routes 200. Pest 427 + 3 skipped, Vitest 259, Playwright 19 passed |
| 4 | 47638625840 | 18/18 | A known request mix produces exactly matching logs and counters; one log row per request with the same request id at client, upstream and log; canary secret absent from API, database dump and all logs; filters and percentiles exact (≥ 100 samples); tenant isolation of logs and metrics; `make demo` logged exactly; GraphQL and webhook passthrough byte-for-byte; OpenAPI import hardening (58 tests); receiver outage and Postgres pause never block traffic and loss is counted; telemetry role least privilege. Pest 578 + 3 skipped, Vitest 345, Playwright 27 passed, smoke 116 PASS lines |

Mobile Playwright runs skip the gateway specs by design (they run once, on desktop).

## 4. Known gaps

From PROGRESS.md: health-check failover has only local evidence (no CI job stops an upstream); GW-UP-06 proves the rendering rule, not runtime retry behaviour; the observability profile is tested in the smoke stack, not the full stack; dashboard pages beyond the gate flows are covered by Vitest rather than click-through E2E; `make up` / `make demo` had not been run on the owner's Mac when Phase 4 closed. Benchmarks are reported separately in [BENCHMARKS.md](BENCHMARKS.md).
