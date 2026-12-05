# APIShield backend (Laravel control plane)

Laravel 13 / PHP 8.4 management API for APIShield. Contract: [`docs/openapi.yaml`](../../docs/openapi.yaml)
and [`docs/API.md`](../../docs/API.md). Phase 1: identity, tenancy, projects, environments, audit.
Phase 2: gateway configuration (services, routes, versions, deployments) reconciled into a real
Envoy through files ([`docs/GATEWAY_CONTRACT.md`](../../docs/GATEWAY_CONTRACT.md), ADR-0015).

## Requirements

PostgreSQL 18 and Redis 8 (no SQLite, also not for tests). PHP extensions: `pdo_pgsql`, `redis`,
`pcntl`, `posix` (the last two are used by the concurrency test).

## Setup (host, without Compose)

```sh
cp .env.example .env && php artisan key:generate
# point DB_* at your database, then:
php artisan migrate --database=pgsql_migrator   # DDL as the schema owner role
php artisan db:seed                              # demo tenants (refuses APP_ENV=production)
php artisan serve --port=8001
php artisan horizon                              # queue workers (incl. the single gateway reconciler)
php artisan schedule:work                        # heartbeat every 15 s, recovery, key purge
```

Probes: `GET /up` (liveness, no dependencies) and `GET /ready` (PostgreSQL `select 1`, Redis
`PING`, no pending migrations; `200 {"status":"ok"}` or `503 {"status":"unavailable"}`).
`php artisan horizon:status` exits non-zero when Horizon is inactive.

## Demo accounts

Seeded by `php artisan db:seed` with fixed UUIDv7 IDs (re-running is idempotent). Password: the
value of `DEMO_USER_PASSWORD` (`password` by default in local/testing only).

| Tenant | Organization slug | Users (one per role) | Project | Environments |
|---|---|---|---|---|
| Acme | `acme` | `owner@acme.test`, `admin@acme.test`, `editor@acme.test`, `viewer@acme.test` | Storefront API (`storefront`) | `dev`, `staging` |
| Globex | `globex` | `owner@globex.test`, `admin@globex.test`, `editor@globex.test`, `viewer@globex.test` | Payments API (`payments`) | `dev`, `staging` |

Each tenant's `dev` environment also gets a **draft** gateway config (never auto-published):
`REST API` → `upstream-rest-a:8080` (weight 75) + `upstream-rest-b:8080` (weight 25),
`GraphQL API` → `upstream-graphql:8080`, `Webhook receiver` → `upstream-webhook:8080`; routes
`/v1` prefix (any method) → REST, `/graphql` exact `POST` → GraphQL, `/webhooks` prefix `POST` →
webhooks. Publish it from the dashboard or the API to make `dev.<project>.<org>.localhost` serve.

The two tenants share nothing; each user belongs to exactly one organization. Seeded rows are not
written to `audit_logs` (there is no API actor); every API mutation is.

## Authentication (Sanctum SPA cookies)

The browser talks to the dashboard origin (`http://localhost:3000`), which proxies `/api/*` and
`/sanctum/*` here. Session auth only applies to requests whose `Origin`/`Referer` is listed in
`SANCTUM_STATEFUL_DOMAINS`. With curl against the API port, send that header yourself:

```sh
J=jar.txt; O='Origin: http://localhost:3000'
curl -c $J -b $J -H "$O" http://127.0.0.1:8001/sanctum/csrf-cookie
T=$(grep XSRF-TOKEN $J | awk '{print $7}' | python3 -c 'import sys,urllib.parse;print(urllib.parse.unquote(sys.stdin.read().strip()))')
curl -c $J -b $J -H "$O" -H "X-XSRF-TOKEN: $T" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"owner@acme.test","password":"password"}' http://127.0.0.1:8001/api/v1/auth/login
curl -b $J -H "$O" -H 'Accept: application/json' http://127.0.0.1:8001/api/v1/organizations
```

Failed logins return 422 `invalid_credentials`; after 5 failures per (email, client IP) per minute,
429 with `Retry-After`. There is also a per-IP cap across emails (`AUTH_LOGIN_PER_IP_PER_MINUTE`).

## Design notes

- **Tenancy:** route-bound models are resolved through membership-scoped queries
  (`AppServiceProvider`), so another tenant's ID is a 404 identical to a missing one. Policies give
  403 only to members whose role is insufficient. Tenant IDs are never read from the request body.
- **Last owner:** membership changes lock the organization's owner rows (`SELECT … FOR UPDATE`,
  ordered by id) before anything else and re-read the actor's role inside the transaction.
- **Optimistic concurrency:** `version` in PATCH bodies; `UPDATE … WHERE id = ? AND version = ?`;
  stale → 409 `stale_version` with `details.current_version`.
- **Audit:** `App\Domain\Audit\AuditLogger` writes inside the change's transaction (it refuses to
  run outside one), with allow-list redaction, request ID, IP and user agent. `audit_logs` is
  append-only: the model refuses update/delete and a Postgres trigger rejects UPDATE, DELETE and
  TRUNCATE. With `DB_APP_ROLE` set, the migration also revokes those privileges from that role.
  Grant the runtime role its table privileges with `ALTER DEFAULT PRIVILEGES` **before** running
  migrations; a later blanket `GRANT ALL ON ALL TABLES` would re-grant them.
- **Errors:** every error (any path) uses the envelope from API.md §5; 5xx bodies are generic
  regardless of `APP_DEBUG`. `X-Request-Id` is accepted if it matches `^[A-Za-z0-9._-]{8,64}$`,
  otherwise a UUIDv7 is generated; it is echoed, logged (Laravel Context) and audited.
- **Horizon:** `/horizon` requires an authenticated owner of at least one organization in every
  environment, including local.

## Gateway (Phase 2)

Flow: edit the draft (`/environments/{id}/services`, `/routes`) → `POST …/configurations/validate`
(no side effects) → `POST …/configurations/publish` with an `Idempotency-Key` header → **202** with a
`queued` deployment → poll `GET /deployments/{id}` (`Retry-After: 1` while active) until `applied`
or `failed`. Rollback copies an old version's spec into a new version and deploys it the same way.

- **Domain** (`app/Domain/Gateway`): `Spec` (snapshot + validation, limits 50/16/200/256 KiB),
  `Destinations` (SSRF rules, contract §9: allowlist, internal names, denied ports/ranges incl.
  IPv6 forms, live DNS with a 2 s budget, no cache), `Rendering` (pure canonical renderer, golden
  tests), `Composition`, `Publishing` (one transaction under the environment publish lock:
  validate → render → version → queued deployment → audit; idempotency keys), `Reconciler`,
  `Health`. Every write is audited; route collisions are serialised by a per-environment advisory
  lock.
- **Reconciler** (`ReconcileGateway` job on the `gateway` queue, one Horizon process, global
  `gateway:reconcile` lock with fencing): supersede older queued deployments → render-time
  checks (digest, limits, fresh DNS) → compose all environments' applied fragments → atomic
  temp+fsync+rename of `cds.json`/`rds.json` in CDS/RDS order → observe Envoy's subscription
  stats over the admin unix socket (15 s deadline) → `applied`, or `failed` with LKG restore.
- **Commands:** `php artisan gateway:sync-files` (boot-time, idempotent: deletes temp files,
  recovers an interrupted deployment, writes the last-known-good composition or the empty §6.1
  documents; works with Envoy down) and `php artisan gateway:recover` (scheduled every minute).
- **Heartbeat:** `RecordGatewayHeartbeat` is scheduled with `everyFifteenSeconds()` on the default
  queue (the horizon container mounts the socket; the scheduler does not). Sub-minute scheduling was
  chosen over a self-rescheduling job: one lost job would silently stop heartbeats, which is exactly
  what `stale` must detect.
- **Only the horizon container** needs `APISHIELD_ENVOY_CONFIG_DIR` and `APISHIELD_ENVOY_ADMIN_SOCKET`
  mounted; backend, scheduler and horizon all need the same `APISHIELD_UPSTREAM_*` values.

### Tests without Envoy, and the live gateway tests

Feature tests replace only Envoy's admin API and DNS with in-process doubles
(`tests/Support/Gateway/FakeEnvoyAdmin`, which watches the files in a private temp directory like
Envoy's file subscription, and `FakeDnsResolver`); renderer, composer, lock, writer and state
machine are the production classes.

The contract §10 hook `tests/Support/Gateway/BrokenFragmentRenderer` (autoload-dev only; modes
`rds_invalid_regex`, `cds_invalid_cluster`) is used by `tests/Gateway` (Pest group `gateway`), which
runs against a real Envoy in the CI Compose project's `horizon` container and is skipped unless
`APISHIELD_GATEWAY_LIVE=1`:

```sh
# dedicated database, owned by the migrator role
docker compose -p apishield-ci exec -T postgres psql -U postgres -c 'CREATE DATABASE apishield_gateway_test OWNER apishield_migrator'
# nothing else may write the gateway files while the test owns them
docker compose -p apishield-ci stop scheduler horizon
# same image, volumes and socket as horizon (`run` instead of `exec`, so the real worker is stopped)
docker compose -p apishield-ci run --rm --no-deps \
  -e APP_ENV=testing -e DB_DATABASE=apishield_gateway_test \
  -e DB_USERNAME=apishield_migrator -e DB_PASSWORD="$DB_MIGRATION_PASSWORD" -e DB_APP_ROLE= \
  -e APISHIELD_GATEWAY_LIVE=1 -e APISHIELD_GATEWAY_PROBE_URL=http://envoy:8080 \
  horizon php artisan test --group=gateway
# OUT-ENVOY-02: Envoy restarts from the LKG files left by the test and the route still serves
docker compose -p apishield-ci restart envoy
docker compose -p apishield-ci exec -T envoy /apishield-probe http --url http://127.0.0.1:8080/v1/items \
  --header 'Host: dev.storefront.acme.localhost' --expect-status 200
# back to the stack's own state (horizon's boot runs gateway:sync-files)
docker compose -p apishield-ci start horizon scheduler
```

`APISHIELD_GATEWAY_PROBE_URL` must be reachable from that container: in the CI project only,
give `horizon` the `edge` network (or point the URL at a host-published Envoy port). The test
database is rolled back after each test, but the files on the volume keep the last applied
composition until horizon restarts and re-syncs from its own database.

## Quality gates

```sh
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G   # Larastan level 8, no baseline
vendor/bin/pest                                 # needs PostgreSQL (database name *_test) + Redis
composer audit
```

`phpunit.xml` defaults to `apishield_test` on `127.0.0.1` as `postgres` (Redis DB 15); environment
variables override it (CI). The run aborts unless the connection is PostgreSQL with a database name
ending in `_test` and Redis answers `PING`. Test names start with their `docs/TEST_MATRIX.md` ID, so
`vendor/bin/pest --filter=RBAC-05` works. Responses to contract paths are validated against
`docs/openapi.yaml` (opis/json-schema, JSON Schema 2020-12) by `tests/Support/ApiClient`.
