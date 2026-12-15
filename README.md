# APIShield

APIShield is a self-hostable, local-first API management project: a **Laravel control plane** that renders, publishes, observes and rolls back the configuration of a **real Envoy Proxy data plane**. A Next.js dashboard drives it; a Go policy service enforces API keys and rate limits through Envoy's external authorization; a Go telemetry receiver turns Envoy's access logs into request logs and metrics in PostgreSQL.

It is a portfolio project that runs on a laptop with Docker Compose. There is no hosted version and no cloud deployment.

> **Not affiliated with Cloudflare.** "APIShield" is a project name. This project is not affiliated with, endorsed by or related to Cloudflare or its "API Shield" product (see [NOTICE](NOTICE)).

**Status:** Phases 0–5 are complete; every gate passed in CI and was approved by the owner (Phase 5 on 2026-12-09). Phase 6 (optional modules) has started: module 1, webhook signature verification for GitHub, Stripe, Slack and Standard Webhooks, is complete, green in CI and approved by the owner (2026-12-09). Further modules each need the owner's approval. [docs/PROGRESS.md](docs/PROGRESS.md) is the record of what works, with evidence, and what does not.

## Contents
- [Features](#features)
- [Architecture](#architecture)
- [Screenshots](#screenshots)
- [Quick start](#quick-start)
- [Make targets](#make-targets)
- [Tech stack](#tech-stack)
- [Security model](#security-model)
- [Testing and CI](#testing-and-ci)
- [Benchmarks](#benchmarks)
- [Known limitations](#known-limitations)
- [Repository layout](#repository-layout)
- [License](#license)

## Features

Each item below is covered by tests recorded in [docs/PROGRESS.md](docs/PROGRESS.md). Scope limits are stated next to the feature.

**Workspaces and access**
- Organizations, projects and environments; roles owner, admin, editor and viewer, enforced server-side. Another tenant's resources return 404.
- Dashboard sign-in with Laravel Sanctum cookie sessions behind one browser origin (no tokens in browser storage). No public signup; local demo accounts are seeded.
- Append-only audit log (application code plus a PostgreSQL trigger), readable by owners and admins through the API and dashboard.

**Routing and configuration**
- Services with weighted upstream targets, optional active health checks, and retries only on GET/HEAD/OPTIONS routes.
- Routes per environment with collision checks (409 `route_conflict`), prefix rewrite, and one gateway host per environment: `{environment}.{project}.{organization}.localhost`.
- Configuration lifecycle: validate, publish, immutable versions with SHA-256 digests, diff, and rollback (a rollback publishes a new version derived from an earlier one).
- Publishing is observed: a deployment is `applied` only after Envoy reports the new version. If Envoy rejects it, the last known good files are restored and the deployment is `failed` with a reason.
- Gateway node health: desired versus applied version, heartbeat every 15 s, stale detection.
- Upstream destinations are limited to an exact-hostname allowlist plus SSRF checks.

**Gateway security and traffic**
- API keys: shown once, stored as an HMAC-SHA256 digest, rotated and revoked; revocation reaches the gateway through Redis without a publish (target 5 s).
- JWT verification in Envoy (`jwt_authn`) with JWKS stored by Laravel and embedded in the config; Envoy never fetches JWKS.
- Rate limits per consumer or per client IP (Redis fixed windows), IP allow/deny (`rbac`) and CORS policies.
- Security-required checks fail closed: if the policy service or Redis is unavailable, protected routes answer 503 while public routes keep working.

**Observability and protocols**
- Request logs and metrics from real traffic only: Envoy gRPC access logs → Go receiver → PostgreSQL. Query strings are stored as a flag only; request headers and bodies are never stored.
- Analytics with bucket-based p50/p95/p99, shown only above 100 samples; request inspector with filters by request id, status, route and method.
- Telemetry never blocks traffic; dropped log entries are counted and shown.
- GraphQL: HTTP **passthrough only** (no depth or complexity limits; that is V2).
- Inbound webhooks: routing and byte-for-byte passthrough. **Signature verification is not implemented** (V2).
- OpenAPI 3 import (upload or paste) that creates draft routes only and never publishes.
- Optional `observability` Compose profile with Prometheus and Grafana, off by default; core analytics do not depend on it.

Out of scope: billing, cloud hosting, Kubernetes, WAF/DDoS protection, TLS termination, outbound webhook delivery. See [docs/MVP_SCOPE.md](docs/MVP_SCOPE.md).

## Architecture

```mermaid
flowchart LR
  Browser([Browser]) --> Dash[Next.js dashboard :3000]
  Dash -->|same-origin proxy /api, /sanctum| API[Laravel API]
  API --> PG[(PostgreSQL)]
  API --> RD[(Redis)]
  API -->|queue| Hz[Horizon worker: reconciler]
  Hz -->|atomic writes cds/rds/jwt.json| Vol[[envoy-config volume]]
  Hz -->|admin unix socket: stats, config_dump| Envoy
  Vol -->|filesystem xDS, read-only| Envoy[Envoy gateway :8080]
  Client([API client]) --> Envoy
  Envoy -->|ext_authz, unix socket| Policy[Go policy service]
  Policy --> RD
  Envoy --> Up[Sample upstreams: REST, GraphQL, webhook]
  Envoy -->|gRPC access logs, unix socket| Tel[Go telemetry receiver]
  Tel --> PG
```

The data plane never queries PostgreSQL per request. Envoy, the policy service and the telemetry receiver talk over unix sockets in dedicated volumes; none of them listens on a TCP port for those APIs. Details, network isolation and sequence diagrams: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

**Request path.** A client calls `127.0.0.1:8080` with the environment's host. Envoy strips client-supplied `x-apishield-*` and `x-envoy-*` headers, then runs `rbac` (IP policy) → `cors` → `jwt_authn` → `ext_authz` (API key and rate limit, via the policy service and Redis) → router to the upstream. The access log entry goes to the telemetry receiver asynchronously.

**Publish and rollback.** Validate checks the draft in Laravel (schema, references, collisions, destination rules). Publish stores an immutable version and queues a deployment. The reconciler takes one global lock, composes this version with every other environment's applied version, writes the files atomically, and polls Envoy's admin socket until Envoy reports the new version (`applied`) or a rejection (LKG restore, `failed`). Rollback publishes a new version from an earlier snapshot through the same path.

## Screenshots

Captured from the running stack by `tests/e2e/specs/zz-screenshots.spec.ts` in CI run 48122041621 (all 60 images are in that run's `screenshots` artifact):

| | |
|---|---|
| Overview (dark) ![Overview, dark, 1440 px](docs/screenshots/overview-dark-1440.png) | Overview (light) ![Overview, light, 1440 px](docs/screenshots/overview-light-1440.png) |
| Analytics ![Analytics, dark, 1440 px](docs/screenshots/analytics-dark-1440.png) | Request inspector ![Requests, dark, 1440 px](docs/screenshots/requests-dark-1440.png) |
| Routes ![Routes, dark, 1440 px](docs/screenshots/routes-dark-1440.png) | Configuration diff ![Configurations diff, dark, 1440 px](docs/screenshots/configurations-diff-dark-1440.png) |
| Analytics on a 390 px screen ![Analytics, dark, 390 px](docs/screenshots/analytics-dark-390.png) | |

## Quick start

Requirements: Docker with Compose v2 (on macOS the project uses [OrbStack](https://orbstack.dev), ADR-0003), `make`, `openssl`, `curl`. `make setup` also installs host tooling dependencies, which needs PHP 8.4, Composer 2 and Node 24 or newer. Free host ports 3000, 8000 and 8080 (or change them in `.env`, see [docs/LOCAL_STARTUP.md](docs/LOCAL_STARTUP.md)).

```bash
make setup   # .env + Redis ACL with generated local secrets; backend/dashboard deps for tooling
make up      # build and start the stack, wait until services are healthy
make seed    # two demo tenants (Acme, Globex), one user per role
```

Then open <http://localhost:3000> and sign in as `owner@acme.test`. Every seeded user (`owner|admin|editor|viewer@acme.test`, the same at `globex.test`) uses the local demo password from `.env.example` (`DEMO_USER_PASSWORD`, default `password`). These accounts exist only in your local database.

In the dashboard, select **Acme → Storefront API → Development**, open **Configurations**, then **Validate** and **Publish**. When the deployment shows **Applied**, send traffic:

```bash
make demo    # REST, GraphQL and webhook requests through Envoy, some failing on purpose
curl -H 'Host: dev.storefront.acme.localhost' http://127.0.0.1:8080/v1/items
```

The request inspector and analytics pages show those requests within a few seconds. `make down` stops the stack and keeps all data. Full guide, ports, profiles and troubleshooting: [docs/LOCAL_STARTUP.md](docs/LOCAL_STARTUP.md).

## Make targets

| Target | What it does |
|---|---|
| `make help` | List targets |
| `make secrets` | Create `.env` and `.secrets/redis.acl` with generated secrets (never overwrites existing values) |
| `make setup` | `secrets`, then `composer install` and `npm ci` for host tooling |
| `make up` | `docker compose up -d --build --wait` |
| `make down` | Stop the stack; volumes and data are kept |
| `make ps` / `make logs` | Service status and health / follow logs |
| `make seed` | Seed the demo tenants (refuses to run with `APP_ENV=production`) |
| `make demo` | Send demo traffic through the gateway (`scripts/demo-traffic.sh`; needs a published dev config) |
| `make e2e` | Playwright tests against the running stack (they create and publish their own data) |
| `make lint` / `make typecheck` / `make test` / `make build` | Pint + ESLint / Larastan + tsc / Pest + Vitest / Next.js build |
| `make check` | `lint`, `typecheck`, `test` and `build` |

There is deliberately no target that deletes volumes.

## Tech stack

Laravel 13 on PHP 8.4 (FrankenPHP), Horizon, Sanctum · PostgreSQL 18 · Redis 8 · Envoy v1.40.2 · Go (policy service, telemetry receiver, sample upstreams, probe) · Next.js 16, React 19, TypeScript, Tailwind CSS 4, TanStack Query/Table, Recharts · Pest, Larastan, Pint, Vitest, ESLint, Playwright · Docker Compose. Exact pins: [docs/VERSIONS.md](docs/VERSIONS.md); decisions: [docs/adr/](docs/adr/README.md).

## Security model

- Tenant identity comes only from authenticated membership; cross-tenant access is 404, roles are enforced server-side.
- Host ports bind to `127.0.0.1` only. PostgreSQL, Redis, the Envoy admin API, the policy service and the telemetry receiver are not published; Envoy admin is a unix socket shared only with the reconciler.
- Each component gets only the network and credentials it needs: separate Postgres roles for migrations, the app and the telemetry receiver; Redis ACL users for the app, health check and policy service; Docker networks per tier.
- Envoy config is rendered from validated data, never from string templates; Envoy rejection triggers a last-known-good restore.
- Client-supplied identity and forwarding headers are stripped or ignored; identity in logs comes only from verified metadata.
- Fail closed for security checks; telemetry never blocks traffic.

Not production-hardened: plain HTTP on loopback, no TLS, no external audit. Threat model with trust boundaries and residual risks: [docs/THREAT_MODEL.md](docs/THREAT_MODEL.md). Reporting and limitations: [SECURITY.md](SECURITY.md).

## Testing and CI

GitHub Actions runs every check as a parallel job, with `ci-success` as the single gate: Pint, Larastan (level 8), `composer audit`, Pest on PostgreSQL and Redis, ESLint, `tsc`, Vitest, the Next.js build, an OpenAPI type contract check, `npm audit`, Go (gofmt, vet, race tests, build, govulncheck) for five modules, a gateway smoke suite against a real Envoy, and a full-stack job that runs Playwright, live gateway tests, outage and redaction checks and `make demo` against `docker compose`. How to run each layer locally and what each phase gate proved: [docs/TESTING.md](docs/TESTING.md). Run ids and results: [docs/PROGRESS.md](docs/PROGRESS.md).

## Benchmarks

See [docs/BENCHMARKS.md](docs/BENCHMARKS.md). No performance figures are stated anywhere else.

## Known limitations

Condensed from [docs/PROGRESS.md](docs/PROGRESS.md):
- Every gate was proven on GitHub's Ubuntu runner; `make up` / `make demo` have not yet been run on the owner's Mac (OrbStack not installed).
- Log entries produced while the telemetry receiver is down are lost (counted, not re-delivered).
- Request bodies are capped at 10 MiB gateway-wide; per-route limits are not configurable yet. A body without Content-Length is buffered (up to 10 MiB) before it is forwarded.
- Behind Docker's port forwarding every browser shares one client IP, so per-IP login limits are shared by all local users (a per-email limit also applies).
- Rate limiting uses fixed windows: up to twice the limit can pass across a window boundary.
- Percentiles are histogram bucket estimates (24 fixed bounds from 0.25 ms to 30 s).
- Health-check failover at runtime has local evidence only; no CI job stops an upstream yet.
- `X-Forwarded-For` is never trusted (0 trusted hops); on macOS, Docker port forwarding means Envoy sees a NAT address for host traffic.
- Dashboard gaps: no consumer name, path search or live tail in request logs; time ranges are presets only.
- The observability profile is proven in the gateway smoke stack, not yet in the full Compose stack.
- GraphQL is passthrough only; webhook signature verification is V2.

## Repository layout

| Path | What |
|---|---|
| `apps/backend` | Laravel control plane (API, reconciler, heartbeat, retention) |
| `apps/dashboard` | Next.js console |
| `gateway/envoy` | Envoy bootstrap and the gateway smoke suite (`ci/smoke.sh`) |
| `gateway/policy` | Go ext_authz policy service (API keys, rate limits) |
| `gateway/telemetry` | Go access-log receiver (request logs, metrics) |
| `examples/upstream` | Go sample upstream (REST, GraphQL, webhook modes) |
| `infrastructure/docker` | Dockerfiles, Postgres init, observability config, health probe |
| `scripts/` | `setup-secrets.sh`, `demo-traffic.sh`, `wait-healthy.sh`, `db/` |
| `tests/e2e` | Playwright gate specs per phase |
| `docs/` | [PRD](docs/APIShield-CLAUDE-PRD.md), [architecture](docs/ARCHITECTURE.md), [ADRs](docs/adr/README.md), [API conventions](docs/API.md), [OpenAPI](docs/openapi.yaml), [gateway contract](docs/GATEWAY_CONTRACT.md), [domain model](docs/DOMAIN_MODEL.md), [threat model](docs/THREAT_MODEL.md), [test matrix](docs/TEST_MATRIX.md), [testing](docs/TESTING.md), [local startup](docs/LOCAL_STARTUP.md), [design system](docs/design/DESIGN_SYSTEM.md), [versions](docs/VERSIONS.md) |

## License

Apache License 2.0; see [LICENSE](LICENSE) and [NOTICE](NOTICE). Third-party components keep their own licenses: [docs/THIRD_PARTY_LICENSES.md](docs/THIRD_PARTY_LICENSES.md).
