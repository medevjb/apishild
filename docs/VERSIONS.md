# Version pins

Checked on 2026-12-05 against the official package registries (Packagist, npm, Docker Hub, GitHub releases, go.dev, nodejs.org). Every Docker tag listed was confirmed to exist on Docker Hub on that date. Re-check before upgrading; do not float to `latest`.

## Runtime and images

| Component | Pin | Why this one |
|---|---|---|
| PHP | 8.4 (host: 8.4.27 via Herd) | PRD target; Laravel 13 needs `^8.3`, Pest 5 needs `^8.4` |
| FrankenPHP image | `dunglas/frankenphp:1.14.1-php8.4-trixie` | Latest FrankenPHP 1.14.1 on PHP 8.4 (see ADR-0004) |
| PostgreSQL | `postgres:18.7-trixie` | Latest patch of the mature 18.x line; 19.0 was just released and is not pinned yet |
| Redis | `redis:8.12.1-alpine` | Latest stable 8.12 |
| Envoy | `envoyproxy/envoy:v1.40.2` (`distroless-v1.40.2` for the final image) | Latest supported release (v1.40 line, 2026-10-27) |
| Node.js | 26 LTS "Lithium" (host: 26.13.1; image `node:26.14.0-trixie-slim`) | Current active LTS; Next.js 16.5 requires `>=20.9.0` |
| Go (policy service, built in Docker) | `golang:1.27.4-trixie` | Latest stable Go |
| k6 | `grafana/k6:2.4.0` | Latest k6 release; used by `scripts/benchmark.sh` (`make bench`, CI job `benchmark`) |
| Composer build stage | `composer:2.11.1` | Copies the Composer binary into the backend image |
| Container runtime | Docker Compose (OrbStack on macOS, ADR-0003) | Every stack check runs in CI (GitHub `ubuntu-24.04`, Docker 28.0.4, Compose 2.38.2); OrbStack is not installed on the development Mac yet |

## Policy service (Go module `gateway/policy`, Phase 3)

| Module | Pin (go.mod / go.sum) |
|---|---|
| github.com/envoyproxy/go-control-plane/envoy | v1.40.0 (ext_authz v3 API, matches Envoy v1.40) |
| google.golang.org/grpc | v1.85.0 |
| google.golang.org/protobuf | v1.36.12 |
| github.com/redis/go-redis/v9 | v9.24.1 (works without `HELLO`/`CLIENT SETINFO` ACL rights, proven in CI) |

Built as a static binary on a `scratch` image, uid 65532 (`infrastructure/docker/policy/Dockerfile`).

## Telemetry service (Go module `gateway/telemetry`, Phase 4)

Checked on proxy.golang.org and Docker Hub on 2026-12-06 (ADR-0017). Built, tested and scanned in CI run 47638625840 (go matrix, gateway smoke incl. the observability profile).

| Module / image | Pin |
|---|---|
| github.com/envoyproxy/go-control-plane/envoy | v1.40.0 (ALS v3 API, same as the policy service) |
| google.golang.org/grpc | v1.85.0 |
| google.golang.org/protobuf | v1.36.12 |
| github.com/jackc/pgx/v5 | v5.13.0 (COPY and batched upserts) |
| prom/prometheus (optional `observability` profile) | v3.16.0-distroless |
| grafana/grafana (optional `observability` profile) | 13.2.7 |
| golang.org/x/vuln/cmd/govulncheck (CI, policy + telemetry) | v1.10.0 |

Built as a static binary on a `scratch` image, uid 65532 (`infrastructure/docker/telemetry/Dockerfile`).

Backend addition for OpenAPI import: `symfony/yaml` ^8.2 (v8.2.0, a direct `require` since Phase 4).

## Backend (Composer)

| Package | Pin at scaffold time |
|---|---|
| laravel/laravel skeleton | v13.11.0 |
| laravel/framework | ^13 (v13.45.0 latest on 2026-12-05) |
| laravel/sanctum | v4.5.x (Phase 1) |
| laravel/horizon | v5.52.x (Phase 1) |
| pestphp/pest | v5.3.x |
| larastan/larastan | v3.16.x |
| laravel/pint | v1.32.x |

## Dashboard (npm)

| Package | Latest on 2026-12-05 |
|---|---|
| next | 16.5.0 |
| react | 19.3.1 |
| typescript | 7.0.2 latest; the scaffold uses the version `create-next-app` selects (see apps/dashboard/package.json) |
| tailwindcss | 4.3.3 (resolved in package-lock.json) |
| @tanstack/react-query | 5.108.4 (Phase 1) |
| @tanstack/react-table | 9.3.1 (Phase 2) |
| recharts | 3.11.3 (Phase 4) |
| lucide-react | 1.88.0 (Phase 1) |
| zod | 4.6.7 (Phase 1) |
| vitest | 5.1.2 |
| @playwright/test | 1.65.2 (Phase 1) |
| shadcn CLI | 4.24.1 (Phase 1) |

Exact resolved versions are in `apps/backend/composer.lock` and `apps/dashboard/package-lock.json`, which are the source of truth.

## Phase 5 re-check (2026-12-08)

Envoy v1.40.2 is still the newest v1.40.x release, Go 1.27.4 the newest 1.27.x (it includes the toolchain fixes
GO-2026-6853..6858 and stdlib GO-2026-6859), and grpc v1.85.0, protobuf v1.36.12, pgx v5.13.0, go-redis v9.24.1 and
go-control-plane v1.40.0 are the latest module versions. `golang.org/x/net` v0.63.0 exists; the only newer advisories
(GO-2026-6860, GO-2026-6866) are in `x/net/html`, which is not imported, and govulncheck passes. No pin changed.
`composer audit` and `npm audit` report no advisories.
