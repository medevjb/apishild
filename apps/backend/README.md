# APIShield backend (Laravel control plane)

Laravel 13 / PHP 8.4 management API for APIShield. Contract: [`docs/openapi.yaml`](../../docs/openapi.yaml)
and [`docs/API.md`](../../docs/API.md). Phase 1 scope: identity, tenancy, projects, environments, audit.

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
php artisan horizon                              # queue worker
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
