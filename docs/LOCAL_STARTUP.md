# APIShield — local startup

How to run the full stack on your machine with Docker Compose. The runtime is Docker Compose (OrbStack on macOS, [ADR-0003](adr/0003-local-runtime-docker-compose-orbstack.md)); Laravel Herd, host PHP and host Node are only used for tooling (lint, tests).

Evidence status: everything below is what [`compose.yaml`](../compose.yaml), the [`Makefile`](../Makefile) and [`scripts/`](../scripts) do, and the same steps run in CI on every push (job `stack / compose health + e2e`, GitHub's Ubuntu runner). When Phase 4 closed, `make up` and `make demo` had not yet been run on the owner's Mac ([PROGRESS.md](PROGRESS.md)).

Architecture background: [ARCHITECTURE.md](ARCHITECTURE.md).

## 1. Prerequisites

| Need | Why |
|---|---|
| Docker with Compose v2 (OrbStack on macOS: <https://orbstack.dev/download>, or `brew install orbstack`, then open it once) | Runs every service |
| `make`, `openssl`, `curl` | `scripts/setup-secrets.sh` generates secrets with `openssl`; `make demo` uses `curl` |
| PHP 8.4, Composer 2, Node 24+ | Only for `make setup` (installs host tooling dependencies) and `make lint/typecheck/test/build/e2e`. Not needed to run the stack: `make secrets` + `make up` is enough |
| Free ports 3000, 8000, 8080 on 127.0.0.1 | Dashboard, management API, gateway (configurable, §6) |

The core images were checked for native `linux/arm64` builds on 2026-12-05 (Envoy, Postgres, Redis, FrankenPHP, Node, Go), so no emulation is needed on Apple Silicon.

## 2. First start

```bash
make setup     # or `make secrets` if you only want to run the stack
make up        # docker compose up -d --build --wait
make seed      # demo tenants; idempotent (fixed ids)
```

1. **Secrets.** `make secrets` (also run by `make setup` and `make up`) executes `scripts/setup-secrets.sh`. It copies `.env.example` to `.env` (mode 600) and fills in freshly generated values: `APP_KEY`, the Postgres superuser, app and migrator passwords, the three Redis passwords (app, health, policy), `DB_TELEMETRY_PASSWORD`, `GRAFANA_ADMIN_PASSWORD`, and `APISHIELD_API_KEY_PEPPER` (64 lowercase hex characters). It writes `.secrets/redis.acl` with SHA-256-hashed passwords and the default user disabled. It never overwrites an existing `.env` or ACL file; it only adds missing values from later phases. Changing the pepper invalidates every existing API key.
2. **Build and start.** `make up` builds the local images (`apishield/backend`, `dashboard`, `envoy`, `policy`, `telemetry`, `upstream`) and starts the core services. Startup order comes from `depends_on`:
   - `postgres`, `redis` become healthy;
   - `migrate` runs forward-only migrations as `apishield_migrator`, then exits 0;
   - `telemetry-db-init` creates or resyncs the `apishield_telemetry` role, then exits 0;
   - `backend`, `horizon`, `scheduler`, `gateway-init` start; `gateway-init` writes the last-known-good (or empty) Envoy files and exits 0;
   - `envoy` starts once `gateway-init` has finished. It does **not** wait for `policy` or `telemetry`: public routes are served even if they are down (protected routes answer 503);
   - `policy` (needs Redis), `telemetry` (needs Postgres and `telemetry-db-init`), the four `upstream-*` services and `dashboard` start in parallel.
3. **Seed.** `make seed` runs `php artisan db:seed --force` in the backend container. It refuses `APP_ENV=production`. It creates two organizations, Acme (`acme.test`) and Globex (`globex.test`), each with one user per role (`owner@`, `admin@`, `editor@`, `viewer@`), a project with `dev` and `staging` environments, REST/GraphQL/webhook services and routes; Acme also gets a demo consumer and two demo rate-limit policies. The password is `DEMO_USER_PASSWORD` from `.env` (local default `password`). Seeding does not publish anything and does not write request logs.

Check status with `make ps`. `scripts/wait-healthy.sh [seconds]` is the stricter check CI uses: it waits until the three one-shots exited 0 and every long-running service reports `healthy`.

## 3. Ports and endpoints

| Host address | Service | Notes |
|---|---|---|
| <http://localhost:3000> | Dashboard | The only browser origin. Liveness: `/healthz` |
| <http://127.0.0.1:8000> | Laravel API | `/up` (liveness), `/ready` (DB, Redis, migrations). The dashboard proxies `/api/*` and `/sanctum/*` here |
| `http://127.0.0.1:8080` | Envoy gateway | Requests need the environment host, e.g. `Host: dev.storefront.acme.localhost`. Unknown hosts get a JSON 404 |
| <http://127.0.0.1:3001> | Grafana | Only with the `observability` profile (§5) |

All bindings use `APISHIELD_BIND_ADDRESS` (default `127.0.0.1`). PostgreSQL, Redis, Prometheus, the Envoy admin API, the policy service and the telemetry receiver are not published. Do not change the bind address to a non-loopback address: there is no TLS.

Gateway hostnames follow `{environment}.{project}.{organization}.localhost`. Scripts send the `Host` header to `127.0.0.1:8080` instead of relying on `*.localhost` resolution.

## 4. Demo walkthrough

1. Open <http://localhost:3000>, sign in as `owner@acme.test`.
2. Select **Acme → Storefront API → Development** and open **Configurations**. Click **Validate**, then **Publish**. Wait until the deployment shows **Applied** (the reconciler has seen Envoy load the new version).
3. Send traffic:
   ```bash
   make demo                 # 20 rounds × 9 requests (REST, GraphQL GET/POST, webhook; 3 per round fail on purpose)
   ./scripts/demo-traffic.sh 3   # fewer rounds (1–1000)
   curl -i -H 'Host: dev.storefront.acme.localhost' http://127.0.0.1:8080/v1/items
   ```
   `make demo` first checks that `GET /v1/items` returns 200 and stops with a message if the configuration is not published.
4. Open **Requests** (request inspector) and **Analytics**. Entries appear within a few seconds; percentiles appear once a route has at least 100 samples.
5. Try a rollback from **Configurations**, create a consumer and API key (the secret is shown once), or attach a rate-limit policy and publish again.

`make e2e` runs the Playwright gate specs against this stack. They create their own environments and also publish the seeded Acme dev configuration and add routes to it, so run them only against data you do not mind changing.

## 5. Optional observability profile

Off by default. Core analytics never read it.

```bash
docker compose --profile observability up -d     # adds prometheus and grafana
docker compose --profile observability down       # stops them too (volumes kept)
```

Prometheus scrapes Envoy's stats-only listener (`172.30.9.2:9902`, `/stats/prometheus` and `/telemetry/metrics`) on the internal `observability` network and is not published. Grafana listens on `127.0.0.1:${GRAFANA_PORT:-3001}` with a provisioned Prometheus data source and an `apishield-gateway` dashboard. Sign in as `admin` with `GRAFANA_ADMIN_PASSWORD` from `.env`; anonymous access and sign-up are disabled. This profile has been proven in the gateway smoke stack but not yet in the full Compose stack.

## 6. Configuration (`.env`)

`.env.example` documents every variable. The ones you may change:

| Variable | Default | Notes |
|---|---|---|
| `DASHBOARD_PORT` | 3000 | If changed, also set `APP_URL` and `SANCTUM_STATEFUL_DOMAINS` to the new origin, or sign-in fails |
| `MANAGEMENT_API_PORT` | 8000 | |
| `GATEWAY_PORT` | 8080 | Also read by `scripts/demo-traffic.sh` (`make demo`) from `.env`; a value set in the shell wins |
| `GRAFANA_PORT` | 3001 | Observability profile |
| `ENVOY_LOG_LEVEL`, `APISHIELD_POLICY_LOG_LEVEL`, `APISHIELD_TELEMETRY_LOG_LEVEL`, `LOG_LEVEL` | info / info / info / info | `APP_DEBUG` defaults to `false`; set it to `true` only while debugging locally (debug pages show stack traces and config) |
| `DEMO_USER_PASSWORD` | `password` | Local demo accounts only |

Do not edit the generated secrets by hand. Re-running `make secrets` never rotates them.

## 7. Everyday commands

| Command | Effect |
|---|---|
| `make up` | Rebuild changed images and (re)start services |
| `make down` | Stop and remove containers; **volumes and data are kept** |
| `make ps`, `make logs` | Status / follow logs (`docker compose logs -f <service>` for one) |
| `make seed` | Re-apply the demo seed (idempotent) |
| `make demo` | Demo traffic |
| `make e2e` | Playwright against the running stack |

There is no Make target that deletes volumes, and that is deliberate.

## 8. Troubleshooting

| Symptom | Cause and fix |
|---|---|
| `make up` fails with "port is already allocated" for 8080 (or 3000/8000) | Another process holds the port (`lsof -nP -iTCP:8080 -sTCP:LISTEN`). Stop it, or set `GATEWAY_PORT` (or `DASHBOARD_PORT` + `APP_URL` + `SANCTUM_STATEFUL_DOMAINS`, or `MANAGEMENT_API_PORT`) in `.env` and run `make up` again |
| Compose says `run make setup` | A required secret is missing from `.env`. Run `make secrets` |
| `make up` (`--wait`) reports a one-shot container (`migrate`, `telemetry-db-init`, `gateway-init`) | Check `docker compose ps -a` and `docker compose logs <one-shot>`. Exit code 0 is expected; `./scripts/wait-healthy.sh` treats exit 0 as success |
| `make demo` says `GET … returned 404` | The dev configuration is not published yet (§4 step 2), or the Host header does not match |
| Protected routes return 503 | The policy service or Redis is down or unreachable; this is the intended fail-closed behaviour. Check `make ps` |
| No request logs appear | Check `docker compose logs telemetry` and the gateway node status in the dashboard. Entries produced while the receiver is down are lost and counted, not re-delivered |
| Sign-in loops back to the login page | The dashboard origin does not match `APP_URL` / `SANCTUM_STATEFUL_DOMAINS` (see §6) |
| IP-policy behaviour differs from expectations for host traffic | On macOS, Docker port forwarding hides the real client address; Envoy trusts no `X-Forwarded-For` hops |

**Never reset the database without the owner's explicit approval.** That includes `docker compose down -v`, `docker volume rm`, `php artisan migrate:fresh` / `migrate:refresh` / `db:wipe`, and pruning volumes. `make down` is always safe. Changing `APISHIELD_API_KEY_PEPPER` or `APP_KEY` in an existing `.env` breaks existing API keys and encrypted data.

## 9. Host tooling (no containers)

```bash
make check          # lint + typecheck + test + build
```

`make test` / `make check` run Pest, which needs a separate, disposable PostgreSQL and Redis on `127.0.0.1` (database name ending in `_test`, see `apps/backend/phpunit.xml`); the Compose stack does not publish its own. See [TESTING.md](TESTING.md) for each test layer, including the gateway smoke suite (`gateway/envoy/ci/smoke.sh`, needs Docker) and the Go modules (`go` 1.27, or the `golang:1.27.4-trixie` image).
