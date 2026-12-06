# APIShield — Local Startup Plan (Phase 0)

Status: **PLAN, NOT VERIFIED.** No container runtime is installed on this machine (`docker: command not found`, checked 2026-12-05), so nothing in this document has run yet. `compose.yaml`, `compose.dev.yaml` and the Dockerfiles are written and verified in **Phase 1** (see [§10](#10-phase-1-handoff-checklist)). Every timing, memory figure and initial setting below is a **starting value to be checked in Phase 1**, not a measurement.

Owner-approved decisions (2026-12-05) are treated as fixed. Anything else here is a proposal and is marked **[proposal]**.

Sources: `docs/APIShield-CLAUDE-PRD.md` §2, §3, §9, §10, §12 and `docs/VERSIONS.md` (image pins).

Host facts observed 2026-12-05: macOS (Darwin 25.3.0), `uname -m` = `arm64`, 16 GiB RAM (`hw.memsize` = 17179869184), host curl 8.7.1, PHP 8.4.27, Node 26.13.1. Docker, Compose and Go are not installed.

---

## 1. Prerequisites and owner install steps

### 1.1 OrbStack (the owner installs it)

Agents are not allowed to install system software, so **the owner has to install OrbStack**.

- Official site and download: <https://orbstack.dev/download>
- Official docs: <https://docs.orbstack.dev/quick-start>
- Two ways to install, both documented by OrbStack:
  1. Download the app from <https://orbstack.dev/download>, open it and let it finish first-run setup.
  2. Or use Homebrew: `brew install orbstack`, then open OrbStack once.
- On first start, OrbStack installs `docker`, `docker compose` and `docker buildx`. It links them into `/usr/local/bin` and adds `~/.orbstack/bin` to `PATH` (per <https://docs.orbstack.dev/install>). Open a new terminal afterwards.
- Licence: OrbStack's terms decide whether this use is free. The owner should check <https://orbstack.dev/pricing> (PRD: no paid account required).

**OrbStack settings to set once [proposal]:**

| Setting | Value | Why |
|---|---|---|
| Docker → **Expose ports to LAN** (`docker.expose_ports_to_lan`) | **Off** | OrbStack docs say forwarded ports are reachable from other devices on the network by default. We also bind every port to `127.0.0.1`, so this is a second layer of protection. |
| System → Memory limit | See [§6](#6-profiles-and-memory-budget) | Keeps the VM within the lean or full budget |
| Rosetta / x86 emulation | Not needed | Every pinned image publishes `linux/arm64` ([§9.6](#96-apple-silicon-image-architectures-checked-2026-12-05)) |

### 1.2 Verify the install (owner runs these, then pastes the output to the lead)

```bash
docker version                     # Client AND Server sections; Server should say OrbStack
docker compose version             # Compose v2 plugin
docker context ls                  # the "orbstack" context should be active (*)
docker info --format '{{.Architecture}} {{.OSType}} {{.MemTotal}}'   # expect aarch64 linux <bytes>
docker buildx version
```

The lead records the versions it reports in `docs/VERSIONS.md`. The plan uses these Compose features. Phase 1 confirms the installed Compose supports them, and the plan is adjusted if not:

- `depends_on` with `condition: service_healthy | service_completed_successfully`
- healthcheck `start_period` and `start_interval`
- `up --wait --wait-timeout`
- profiles
- multiple `--env-file`
- static `ipv4_address` on user-defined networks with IPAM
- `internal: true` networks

### 1.3 Things that are NOT required

- No Laravel Herd for this project's runtime. Herd stays installed for other projects.
- No host Postgres or Redis.
- No Go toolchain on the host. Go builds and tests run in `golang:1.27.4-trixie`.
- No paid accounts or cloud services.
- Host PHP and Node are optional. They help editors (autocomplete, static analysis), but the authoritative commands run in containers.

### 1.4 Host port conflicts seen today

At the time of writing, these host ports were already in use by unrelated local processes:

- `*:3000`: another project's Next.js dev server (bound on all interfaces)
- `127.0.0.1:8000`: another project's `php -S` server
- `5432`: a host-native Postgres (DBngin)
- `6379`: a Homebrew Redis

APIShield publishes only 3000, 8000 and 8080, so **3000 and 8000 would clash** if those servers are still running. Mitigations:

- Host ports come from `.env` (`DASHBOARD_PORT`, `MANAGEMENT_API_PORT`, `GATEWAY_PORT`).
- `make setup` / `make doctor` run a preflight `lsof -nP -iTCP:<port> -sTCP:LISTEN` and refuse to start, with a clear message, rather than failing halfway through.
- 5432 and 6379 are never published, so they don't conflict.

---

## 2. Service inventory

Notes that apply to the whole table:

- **Compose project name:** `apishield`.
- **Restart policy:** `unless-stopped` for long-running services. One-shots use `restart: "no"`.
- **Hardening [proposal]:** custom images get `cap_drop: [ALL]`, `security_opt: [no-new-privileges:true]` and `read_only: true` with `tmpfs` where practical. Postgres and Redis keep their image defaults until Phase 1 shows which capabilities their entrypoints need, because they `chown` and then drop to their own user.
- **No Docker socket mounts anywhere.**
- **`init: true`** for PHP and Node containers, so signals are forwarded and zombie processes are reaped. Go binaries handle `SIGTERM` themselves.
- **Healthcheck timings:** `interval: 10s`, `timeout: 3s`, `retries: 5`, `start_period: 30s`, `start_interval: 2s` unless noted. These are starting values to tune in Phase 1.
- **`apishield-probe` [proposal]:** a tiny static Go binary (stdlib only) built from `infrastructure/docker/probe/`. It is copied into every image that has no shell or curl (scratch-based Go images and distroless Envoy). Subcommands:
  - `http --url U --expect-status N` (exit 0 or 1)
  - `tcp --addr H:P`
  - `idle`, used by the IP-test client containers

  One small tool replaces several separately pinned curl images.

### 2.1 Core services (no profile, always started)

| Service | Image / build | Purpose | Internal port(s) | Host binding | Networks | Volumes | depends_on | Healthcheck (exact planned probe) | Runs as |
|---|---|---|---|---|---|---|---|---|---|
| `dashboard` | build `infrastructure/docker/dashboard/Dockerfile` FROM `node:26.14.0-trixie-slim`; targets `dev` (`next dev`) and `prod` (`next build` standalone → `node server.js`) | Next.js 16.5 console. Rewrites `/api/*` and `/sanctum/*` to `http://backend:8000`, so the browser sees one origin | 3000 | `127.0.0.1:${DASHBOARD_PORT:-3000}:3000` | `frontend` | dev only: `dashboard-node-modules`, `dashboard-next-cache` (+ bind mount of `apps/dashboard`) | `backend: service_started` (the UI must render a "backend unavailable" state itself) | **Liveness = readiness:** `node -e "fetch('http://127.0.0.1:3000/healthz').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"`. `/healthz` is a Next route handler outside `/api` (because `/api/*` is rewritten), excluded from auth middleware, and does not call the backend | `node` (uid 1000, from the image) |
| `migrate` (one-shot) **[proposal]** | backend image | `php artisan migrate --force --isolated`: forward-only, never `fresh`, `reset` or `refresh` | none | none | `db`, `cache` | none | `postgres: service_healthy`, `redis: service_healthy` | n/a (exit code). `restart: "no"` | `app` (uid 1000) |
| `backend` | build `infrastructure/docker/backend/Dockerfile` FROM `dunglas/frankenphp:1.14.1-php8.4-trixie`, classic mode (Caddyfile `php_server`, `SERVER_NAME=:8000`, so HTTP only and no auto-HTTPS). Extensions: `pdo_pgsql`, `redis`, `pcntl`, `intl`, `zip`, `opcache`, `bcmath`. Targets `dev` (dev deps, `opcache.validate_timestamps=1`) and `prod` | Laravel 13 management API, Sanctum SPA auth, config generation | 8000 | `127.0.0.1:${MANAGEMENT_API_PORT:-8000}:8000` | `frontend`, `db`, `cache` | dev: bind mount `apps/backend` + `backend-vendor`. Caddy `/data` and `/config` on `tmpfs` | `migrate: service_completed_successfully`, `postgres: service_healthy`, `redis: service_healthy` | **Compose healthcheck = readiness:** `php -r "exit(@file_get_contents('http://127.0.0.1:8000/ready') === false ? 1 : 0);"`. `/ready` checks DB `select 1`, Redis `PING` and that migrations are applied, and returns 503 otherwise. It returns only `{"status":"ok"\|"unavailable"}` with no details. **Liveness:** Laravel's built-in `/up` (already configured in `apps/backend/bootstrap/app.php`); no dependency checks, used by `make doctor` and tests. The FrankenPHP image is not assumed to include curl, so the probe uses PHP | `app` (uid/gid 1000, created in the Dockerfile; port > 1024, so no `CAP_NET_BIND_SERVICE`) |
| `horizon` | backend image, `php artisan horizon` | Queue worker. **Also hosts the Envoy config reconciler** (owner decision) and, in Phase 4, possibly telemetry ingestion | none | none | `db`, `cache`, `gateway-admin` | `envoy-config` (rw) at `/var/lib/apishield/envoy-config`; Phase 4: `envoy-logs` | `migrate: service_completed_successfully`, `postgres: service_healthy`, `redis: service_healthy`. Deliberately **not** on `envoy` (it must tolerate Envoy being down) | **Readiness:** `php artisan horizon:status` (Phase 1 confirms it exits non-zero when inactive or paused; if not, add `php artisan apishield:health horizon`). **Liveness:** process exit leads to a restart policy restart. `stop_grace_period: 60s` (must exceed the longest job `timeout`) | `app` |
| `scheduler` | backend image, `php artisan schedule:work` | Periodic reconcile and heartbeat poll, retention, aggregates | none | none | `db`, `cache` | none | same as `horizon` | **Readiness [proposal]:** `php artisan apishield:health scheduler --max-age=150`. A scheduled task writes a heartbeat timestamp to Redis every minute, and the check fails if it is stale. **Liveness:** process exit leads to a restart | `app` |
| `postgres` | `postgres:18.7-trixie` | Source of truth | 5432 | **none** | `db` | `pgdata` at **`/var/lib/postgresql`** (the 18+ image changed `VOLUME`; `PGDATA` defaults to `/var/lib/postgresql/18/docker`, per Docker Hub docs). Init scripts at `/docker-entrypoint-initdb.d` (ro) | none | `pg_isready -h 127.0.0.1 -U "$POSTGRES_USER" -d postgres`. Using `-h 127.0.0.1` (TCP, not the socket) avoids reporting "ready" while the image's init phase is still running on the Unix socket only | `postgres` (the entrypoint starts as root, fixes ownership, then drops privileges) |
| `redis` | `redis:8.12.1-alpine` | Queues, cache, sessions (optional), API-key digest and revocation sync, rate-limit counters | 6379 | **none** | `cache` | `redisdata` at `/data`; ACL file (generated, gitignored) mounted ro as a Compose secret | none | `redis-cli --no-auth-warning --user apishield_health --pass "$REDIS_HEALTH_PASSWORD" ping \| grep -q PONG`. Server flags: `--aclfile /run/secrets/redis_acl --appendonly yes --maxmemory-policy noeviction`. **`noeviction` is required:** Horizon jobs share this Redis, and an evicting policy would silently drop jobs and rate-limit state | `redis` (the entrypoint drops privileges) |
| `gateway-init` (one-shot) **[proposal]** | backend image, `php artisan apishield:gateway:init-config --if-missing` | Renders Envoy `bootstrap.json` from env (admin IP, node id, file paths) and writes a baseline LDS/CDS **only if none exist**. Needs no database, so Envoy can always boot | none | none | `network_mode: none` | `envoy-config` (rw) | none | n/a (exit code) | `app` |
| `envoy` | build `infrastructure/docker/envoy/Dockerfile` FROM `envoyproxy/envoy:distroless-v1.40.2` + `COPY apishield-probe` (dev may use `envoyproxy/envoy:v1.40.2`) | Data plane | 8080 (data listener); admin `${ENVOY_ADMIN_IP}:9901` (only on `gateway-admin`); stats `${ENVOY_OBS_IP}:9903` (observability profile only) | `127.0.0.1:${GATEWAY_PORT:-8080}:8080` | `edge`, `gateway-admin`, `authz`, `upstreams`, `iptest`; `observability` (profile) | `envoy-config` **(ro)** at `/etc/apishield/envoy`; `envoy-logs` (rw) at `/var/log/apishield/envoy` | `gateway-init: service_completed_successfully`, `policy: service_healthy` | **Readiness:** `/usr/local/bin/apishield-probe http --url http://${ENVOY_ADMIN_IP}:9901/ready --expect-status 200`. Envoy's `/ready` returns 200 only after initial LDS/CDS load. **Liveness:** process. Command: `envoy -c /etc/apishield/envoy/bootstrap.json --service-node ${ENVOY_NODE_ID} --service-cluster ${ENVOY_CLUSTER} --log-level ${ENVOY_LOG_LEVEL}` | distroless `nonroot` (uid 65532). Phase 1 confirms with `docker inspect` |
| `policy` | build `gateway/policy/Dockerfile`: `golang:1.27.4-trixie` build stage → `FROM scratch` + static binary + `apishield-probe` | Envoy `ext_authz` v3 gRPC service: API-key digest lookup, revocation, rate-limit counters (Redis), policy decisions | 9001 (gRPC ext_authz + gRPC health), 9002 (HTTP `/livez`, `/readyz`, `/metrics`) | **none** | `authz`, `cache`; `observability` (profile) | none (`read_only: true`) | `redis: service_healthy` | **Readiness:** `/apishield-probe http --url http://127.0.0.1:9002/readyz --expect-status 200`. Redis reachable within a bounded timeout and the ACL user is authorised. **Liveness:** `/livez` (process loop only; used by tests, `make doctor` and Envoy's gRPC health check of the cluster) | `65532:65532` (`USER` in the Dockerfile) |
| `upstream-rest-a` | build `examples/upstream/Dockerfile` (Go, stdlib only, scratch), `UPSTREAM_MODE=rest`, `UPSTREAM_INSTANCE=rest-a` | Sample REST API, target A | 8080 | none | `upstreams` | none (`read_only`) | none (Envoy health-checks it; startup order is irrelevant) | `/apishield-probe http --url http://127.0.0.1:8080/healthz --expect-status 200` | `65532` |
| `upstream-rest-b` | same image, `UPSTREAM_INSTANCE=rest-b` | Second REST target for weighted routing, load balancing and outage tests (FR-09) | 8080 | none | `upstreams` | none | none | same | `65532` |
| `upstream-graphql` | same image, `UPSTREAM_MODE=graphql` | GraphQL-over-HTTP passthrough fixture (FR-13) | 8080 | none | `upstreams` | none | none | same | `65532` |
| `upstream-webhook` | same image, `UPSTREAM_MODE=webhook` | Inbound webhook receiver (FR-14) | 8080 | none | `upstreams` | none | none | same | `65532` |

### 2.2 Sample upstream design [proposal]

There is one Go module at `examples/upstream/` (stdlib `net/http` only, no third-party deps) and one binary. `UPSTREAM_MODE` selects the behaviour.

Why Go rather than Node:

- A static binary in a `scratch` image is tiny, non-root and read-only.
- It reuses the already-pinned `golang:1.27.4-trixie` toolchain (needed anyway for `policy`).
- It needs no npm dependency tree.
- The stdlib supports h2c, which helps V2 gRPC and HTTP/2 tests.

Every response includes `instance` and `mode`. Every endpoint is deterministic. All upstreams shut down gracefully on `SIGTERM` and cap request bodies (1 MiB starting value).

| Mode | Endpoints | What it lets tests prove |
|---|---|---|
| `rest` | `GET /healthz`; `GET /v1/items`, `GET /v1/items/{id}` (fixed fixture set); `POST /v1/items` (echoes the payload, stateless); `GET /v1/echo` (method, path, query and an **allowlist** of received headers: `x-request-id`, `x-forwarded-for`, `x-apishield-consumer-id`, and `authorization` reported only as **present or absent**, never its value); `GET /v1/status/{code}`; `GET /v1/delay/{ms}` (capped); `POST /v1/mutations` with an `Idempotency-Key` header and `GET /v1/mutations/{key}` (in-memory count); `GET /v1/flaky?key=K&fail_first=N` (first N calls per key return 503) | Real forwarding (FR-04); weighted distribution by `instance` (FR-09); header sanitisation and identity-header stripping (§3, §10); timeouts; retry safety and no duplicate mutation (FR-09); outage handling |
| `graphql` | `POST /graphql` (JSON `{query, variables, operationName}`), `GET /graphql?query=`. It answers a tiny fixed set of operations matched on a whitespace-normalised query string, for example `{ __typename }` and `query Items { items { id name } }`. Anything else gets 400 with a GraphQL `errors` array | POST passthrough and content-type handling. **It is explicitly not a GraphQL engine.** Depth and complexity limits are V2 and happen at the gateway, so the PRD's "do not market passthrough as GraphQL security" holds |
| `webhook` | `POST /webhooks/{source}` returns 202 with `{source, bytes, sha256(raw body), signature_header_present}`; `GET /webhooks/_receipts` returns the last 100 receipts (ring buffer) | The raw body arrives byte-exact (a prerequisite for V2 HMAC verification at the gateway); routing by source; size limits |

### 2.3 Optional profile services

| Service | Profile | Image | Purpose | Ports / binding | Networks | Volumes | depends_on | Healthcheck | Runs as |
|---|---|---|---|---|---|---|---|---|---|
| `prometheus` | `observability` | **Not pinned yet.** Pin in Phase 4 via the `docs/VERSIONS.md` process and check arm64 | Scrapes the Envoy stats listener (`${ENVOY_OBS_IP}:9903/stats/prometheus`, **never** the admin port) and `policy:9002/metrics` | 9090, no host binding | `observability` | `prometheus-data` | `envoy: service_healthy` | `wget -qO- http://127.0.0.1:9090/-/ready` (confirm the binary exists in the pinned image) | image default non-root (`nobody`), to confirm |
| `grafana` | `observability` | Not pinned yet (Phase 4) | Dashboards over Prometheus | 3000 → `127.0.0.1:${GRAFANA_PORT:-3001}:3000` | `observability`, `obs-ui` (non-internal, needed only to publish the port) | `grafana-data` | `prometheus: service_healthy` | `curl -fsS http://127.0.0.1:3000/api/health` (confirm in image) | image default (uid 472), to confirm |
| `otel-collector` | `observability` | Not pinned (only if Phase 4 chooses OTel) | Possible telemetry pipeline | none | `observability` | none | none | per image | non-root |
| `k6` | `benchmark` | `grafana/k6:2.4.0` | Load tests: **through the gateway** (`http://envoy:8080`) **and direct to upstream** (`http://upstream-rest-a:8080`) for the baseline (PRD §12) | none | `edge`, `upstreams` | bind mount `tests/performance` → `/scripts` (ro) and `tests/performance/results` → `/results` (write-only; no file watching involved) | `envoy: service_healthy` | n/a (one-shot `run --rm`) | image default (k6 user), to confirm |
| `iptest-client-a`, `iptest-client-b`, `iptest-client-denied` | `iptest` | probe image (`scratch` + `apishield-probe idle`) | Send IP-policy test traffic from **known, distinct source IPs** (see [§9.3](#93-source-ip-seen-by-envoy-for-host-originated-requests)) | none | `iptest` with static `ipv4_address` `.21`, `.22`, `.31` | none | `envoy: service_healthy` | `/apishield-probe tcp --addr ${ENVOY_IPTEST_IP}:8080` | `65532` |
| `go-tools` | `tools` | `golang:1.27.4-trixie` | `go test`, `go vet`, `gofmt` for `gateway/policy`, `examples/upstream` and `infrastructure/docker/probe` without Go on the host | none | `network_mode: none` for tests (`go mod download` happens in a separate step with network) | bind mount repo (ro except caches); `go-mod-cache`, `go-build-cache` | none | n/a | uid 1000 |
| `test-runner` **[proposal, owner/QA to confirm]** | `test` | backend `dev` image | Black-box integration and security suites (`tests/integration`, `tests/security`) hitting the **real** gateway and API | none | `edge`, `frontend`, `iptest` (static `.40`). **Not** `db` or `cache`, so it tests only through public interfaces | none | `envoy: service_healthy`, `backend: service_healthy` | n/a | `app` |

---

## 3. Network topology

**[proposal]** The networks follow the PRD's "separate internal networks". Each network exists for exactly one trust relationship. Docker publishes ports only for containers attached to at least one **non-internal** network, so `frontend`, `edge` and `obs-ui` are non-internal and every other network is `internal: true` (no egress, no publishing).

Static IPs are used only where an Envoy listener has to be **bound to one network's interface**: admin, stats and IP tests. They need fixed subnets, which are configurable in `.env` in case they collide with a VPN or OrbStack's own ranges.

| Network | internal | Subnet (default, configurable) | Members | Why it exists |
|---|---|---|---|---|
| `frontend` | no | Docker-assigned | dashboard, backend | Next.js rewrites to `backend:8000`; publishes 3000 and 8000 |
| `db` | **yes** | Docker-assigned | postgres, migrate, backend, horizon, scheduler | Only the control plane reaches Postgres |
| `cache` | **yes** | Docker-assigned | redis, migrate, backend, horizon, scheduler, policy | Policy reads digests and revocations and writes counters. **Policy is not on `db`** |
| `gateway-admin` | **yes** | `172.30.10.0/24`, Envoy fixed at `.10` | envoy, horizon | Envoy admin binds **only** to `${ENVOY_ADMIN_IP}:9901`, so only the reconciler (and Envoy's own probe) can reach it |
| `authz` | **yes** | Docker-assigned | envoy, policy | ext_authz gRPC. Upstreams and clients cannot reach the policy service |
| `upstreams` | **yes** | Docker-assigned | envoy, upstream-rest-a/b, upstream-graphql, upstream-webhook (+ k6 in `benchmark`) | Untrusted upstreams can reach **only** Envoy. They have no route to Postgres, Redis, policy, admin or the internet |
| `edge` | no | Docker-assigned | envoy (+ k6, test-runner) | Publishes gateway port 8080; containerised clients reach `envoy:8080` |
| `iptest` | **yes** | `172.30.99.0/24`, Envoy `.10`, clients `.21` `.22` `.31`, runner `.40` | envoy, iptest clients, test-runner | Deterministic source IPs for FR-08 |
| `observability` | **yes** | `172.30.20.0/24`, Envoy `.10` | envoy, policy, prometheus, grafana, otel-collector | The Envoy stats listener binds **only** here and routes **only** `/stats/prometheus` to the admin cluster |
| `obs-ui` | no | Docker-assigned | grafana | Needed only to publish Grafana on loopback |

```mermaid
flowchart LR
  host(["macOS host<br/>127.0.0.1 only"])

  subgraph svc[Services]
    dashboard[dashboard]
    backend[backend]
    migrate[migrate one-shot]
    horizon["horizon<br/>(reconciler)"]
    scheduler[scheduler]
    postgres[(postgres)]
    redis[(redis)]
    envoy[envoy]
    policy[policy]
    up_rest_a[upstream-rest-a]
    up_rest_b[upstream-rest-b]
    up_gql[upstream-graphql]
    up_wh[upstream-webhook]
    ipc["iptest clients<br/>(profile iptest)"]
    prom["prometheus/grafana<br/>(profile observability)"]
  end

  N_front{{frontend}}
  N_db{{"db (internal)"}}
  N_cache{{"cache (internal)"}}
  N_admin{{"gateway-admin (internal)"}}
  N_authz{{"authz (internal)"}}
  N_up{{"upstreams (internal)"}}
  N_edge{{edge}}
  N_ip{{"iptest (internal)"}}
  N_obs{{"observability (internal)"}}

  host -- ":3000" --> dashboard
  host -- ":8000" --> backend
  host -- ":8080" --> envoy

  dashboard --- N_front
  backend --- N_front
  backend --- N_db
  backend --- N_cache
  migrate --- N_db
  migrate --- N_cache
  horizon --- N_db
  horizon --- N_cache
  horizon --- N_admin
  scheduler --- N_db
  scheduler --- N_cache
  postgres --- N_db
  redis --- N_cache
  policy --- N_cache
  policy --- N_authz
  envoy --- N_admin
  envoy --- N_authz
  envoy --- N_up
  envoy --- N_edge
  envoy --- N_ip
  envoy -.- N_obs
  policy -.- N_obs
  prom -.- N_obs
  up_rest_a --- N_up
  up_rest_b --- N_up
  up_gql --- N_up
  up_wh --- N_up
  ipc -.- N_ip
```

### 3.1 Reachability matrix (what Phase 1 must prove)

| From ↓ / To → | postgres:5432 | redis:6379 | envoy admin :9901 | envoy :8080 | policy :9001 | upstreams :8080 | backend :8000 |
|---|---|---|---|---|---|---|---|
| backend | ✅ | ✅ | ❌ | ❌ | ❌ | ❌ | self |
| horizon | ✅ | ✅ | ✅ | ❌ | ❌ | ❌ | ❌ |
| scheduler | ✅ | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ |
| dashboard | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ |
| envoy | ❌ | ❌ | self | self | ✅ | ✅ | ❌ |
| policy | ❌ | ✅ (ACL-restricted) | ❌ | ❌ | self | ❌ | ❌ |
| upstreams | ❌ | ❌ | ❌ | ✅ (same as any client) | ❌ | ✅ (each other) | ❌ |
| iptest clients | ❌ | ❌ | ❌ | ✅ | ❌ | ❌ | ❌ |

Consequences worth calling out:

- **Laravel never connects to upstreams.** Upstream health comes from Envoy (`/clusters` via the reconciler). The control plane therefore has no SSRF path into upstream networks at runtime (PRD §10).
- **The Envoy data listener (0.0.0.0:8080) is reachable from the `upstreams` network.** That is equivalent to any client sending a request. Phase 3 hardening option: bind it only to the `edge` and `iptest` addresses using `additional_addresses`.
- **Egress:** containers on `frontend` and `edge` (dashboard, backend, envoy) still have outbound internet via NAT. Phase 3 (JWKS fetching, FR-06) must decide on egress control: an allowlisted egress network, or a local JWKS fixture. Disabling masquerade on the bridge (`com.docker.network.bridge.enable_ip_masquerade=false`) is an experiment to try under OrbStack.
- **OrbStack exception:** see [§9.4](#94-orbstack-makes-container-ips-reachable-from-the-mac). The Mac itself can reach container IPs directly. Internal networks isolate containers from **each other**, not from the host.

---

## 4. Volumes

All volumes are named and therefore live inside OrbStack's Linux VM. They are **never deleted by `make down`**. Compose prefixes them, for example `apishield_pgdata`.

| Volume | Mounted by | Path | Contents |
|---|---|---|---|
| `pgdata` | postgres | `/var/lib/postgresql` | Cluster data (`PGDATA=/var/lib/postgresql/18/docker` under the 18.x image layout) |
| `redisdata` | redis | `/data` | AOF and RDB files |
| `envoy-config` | gateway-init (rw), horizon (rw), envoy (**ro**) | `/var/lib/apishield/envoy-config` (writers), `/etc/apishield/envoy` (envoy) | See 4.1 |
| `envoy-logs` | envoy (rw); Phase 4 ingester (rw, to rename on rotation) | `/var/log/apishield/envoy` | See 4.2 |
| `prometheus-data`, `grafana-data` | observability profile | image defaults | Metrics and dashboards |
| dev only: `dashboard-node-modules`, `dashboard-next-cache`, `backend-vendor`, `go-mod-cache`, `go-build-cache` | dev containers | `node_modules`, `.next`, `vendor`, Go caches | **Linux/arm64** builds of dependencies. These deliberately mask the host's darwin `node_modules`/`vendor` ([§9.2](#92-native-dependencies-darwin-vs-linux)) |

**Ownership on first mount:** Docker copies the image directory's contents and ownership into an empty named volume. The backend Dockerfile therefore creates `/var/lib/apishield/envoy-config` owned by `app:app` (1000), and the Envoy Dockerfile creates `/var/log/apishield/envoy` with a shared group. Phase 1 must confirm this works under OrbStack. If it doesn't, `gateway-init` fixes ownership, which would need `CAP_CHOWN` only in that one-shot.

### 4.1 `envoy-config` layout and atomic write procedure [proposal; Gateway engineer finalises in Phase 2 / ADR]

```text
envoy-config/
├── bootstrap.json          # rendered once by gateway-init from env: node id, admin address (gateway-admin IP),
│                           # stats listener (observability IP), dynamic_resources → files below
├── dynamic/                # the directory Envoy watches (path_config_source.watched_directory)
│   ├── cds.json            # active clusters; top-level version_info = configuration digest (sha256)
│   └── lds.json            # active listeners (route config inline or via a sibling rds file)
├── staging/                # temp files; SAME volume as dynamic/, so rename(2) is atomic
└── last-known-good/        # copies of the last files Envoy confirmed as applied
    ├── cds.json
    └── lds.json
```

Decisions behind the layout:

- **JSON, not YAML.** Files are serialised with `json_encode(..., JSON_THROW_ON_ERROR)`. Envoy chooses the parser by file extension, and JSON serialisation removes the YAML-injection class of bugs (PRD §10: "no user input directly interpolated into … YAML without safe serialization").
- **Bootstrap** (`bootstrap.json`):

  ```json
  "dynamic_resources": {
    "cds_config": {"resource_api_version": "V3",
      "path_config_source": {"path": "/etc/apishield/envoy/dynamic/cds.json",
                             "watched_directory": {"path": "/etc/apishield/envoy/dynamic"}}},
    "lds_config": { …same shape with lds.json… }
  }
  ```

  With `watched_directory` set, Envoy reloads when a file is **moved into** the directory. That is exactly the atomic-rename pattern.

The reconciler runs as a Horizon job, serialised per gateway or environment with a lock:

1. Acquire the publication lock (Redis lock keyed by environment, plus the DB state transition `publishing`).
2. Render deterministic JSON from the validated snapshot. Compute the SHA-256 digest and set `version_info` to it in both files.
3. Validate in the app (schema plus domain checks). *Option for Phase 2:* copy the `envoy` binary into the horizon image (multi-stage `COPY --from=envoyproxy/envoy:v1.40.2`) and run `envoy --mode validate` on a temporary bootstrap. This avoids any Docker socket.
4. Write `staging/cds.<digest>.json` and `staging/lds.<digest>.json`, then `fflush` and `fsync` each, with mode `0644` (Envoy needs read access only).
5. **Ordering, make-before-break:**
   - When adding or changing clusters: `rename(staging/cds.<d>.json → dynamic/cds.json)`, then `rename(staging/lds.<d>.json → dynamic/lds.json)`.
   - When removing clusters: LDS first, then CDS.
   - `fsync` the `dynamic/` directory after each rename.
6. Confirm: poll the admin API on the `gateway-admin` network (`GET http://${ENVOY_ADMIN_IP}:9901/config_dump?resource=dynamic_active_clusters` and `…dynamic_listeners`) until `version_info == digest`, with a bounded timeout (10 s starting value). Also read `/stats?filter=update_rejected` (`cluster_manager.cds.update_rejected`, `listener_manager.lds.update_rejected`).
7. On success: mark the deployment `applied`, record the applied version (desired and applied kept separately, PRD §3), and copy the files to `last-known-good/` (staging write, then rename).
8. On rejection or timeout: mark it `failed` with the reason. **Restore `last-known-good/` into `dynamic/` with the same rename procedure.** Envoy keeps the previous config in memory after a NACK, but the files on disk must also be good, or the next Envoy restart would load the bad version.
9. On Envoy restart, Envoy loads `dynamic/*.json`. The scheduler's periodic reconcile then re-confirms `version_info` against the DB's desired version.

Watching works reliably because the volume is on the VM's native Linux filesystem, so Envoy's inotify watch fires. This is the owner's reason for avoiding host bind mounts here.

### 4.2 Access-log path for telemetry (pipeline chosen in Phase 4)

- Envoy writes newline-delimited JSON access logs to `/var/log/apishield/envoy/access.log` on `envoy-logs`.
- Envoy's own server logs go to stderr, so they show up in `make logs`.
- Planned fields:
  - `start_time`, `request_id` (`%REQ(X-REQUEST-ID)%`), `route_name`, `upstream_cluster`
  - `response_code`, `response_flags`, `duration`, `bytes_received`, `bytes_sent`
  - `downstream_remote_address` (needed for IP-policy evidence)
  - environment and route metadata
  - **No request or response headers or bodies beyond an allowlist** (FR-11, redaction by default)
- Planned rotation:
  1. The ingester renames `access.log` to `pending/<timestamp>.log`.
  2. It calls Envoy admin `POST /reopen_logs` (only reachable from `gateway-admin`).
  3. It ingests pending files in batches, idempotent on `request_id`, and deletes a file only after its rows are committed.
- Permissions: the directory gets mode `2775` with a shared group (for example gid 10001) added via `group_add` to Envoy and the ingester.
- **Risk:** Compose cannot cap the size of a local named volume, so the log grows without bound while the ingester is down. Phase 4 must add an ingestion-lag signal to gateway health (FR-17) and a hard cap or drop policy.
- Phase 4 alternatives to evaluate: Envoy gRPC Access Log Service to the Go service, or an OTel collector.

---

## 5. Startup ordering and resilience

```mermaid
flowchart TD
  pg[postgres healthy] --> mig[migrate completed]
  rd[redis healthy] --> mig
  mig --> be[backend healthy]
  mig --> hz[horizon healthy]
  mig --> sch[scheduler healthy]
  rd --> pol[policy healthy]
  init[gateway-init completed] --> env[envoy healthy]
  pol --> env
  be -. service_started .-> dash[dashboard healthy]
  ups[upstreams healthy] ~~~ env
```

The upstreams have no edge into Envoy because Envoy does not wait for them: its active health checks handle them at runtime.

Principles:

1. **`depends_on: condition: service_healthy` only gates the first boot.** Compose does not restart dependents if a dependency fails later. Every service must therefore also tolerate dependencies disappearing at runtime (PRD §9).
2. **A Compose healthcheck reports health; it does not restart anything.** Liveness in this stack means the process exits and `restart: unless-stopped` brings it back, with Docker's increasing restart delay. Readiness endpoints exist for `--wait`, for `make doctor`, and for tests.
3. **The data plane never depends on the control plane at request time** (PRD §3). Envoy and the policy service keep serving the last applied config and the Redis state while backend, horizon or scheduler are down.

| Dependency slow or down **at boot** | What happens | Same dependency failing **after boot** |
|---|---|---|
| postgres slow | `migrate`, backend, horizon and scheduler wait. If it never becomes healthy, `make up` (`--wait --wait-timeout 300`) fails and names postgres | Backend `/ready` returns 503 and the container shows unhealthy; API requests return a 503 error envelope with `request_id`. Classic-mode FrankenPHP opens connections per request, so it recovers by itself. Horizon jobs fail and retry with backoff (each job sets explicit `tries`, `backoff` and `timeout`), and Laravel's lost-connection detection reconnects. Gateway traffic is unaffected |
| redis slow | Same gate for `migrate` (`--isolated` needs the cache lock), backend, horizon, scheduler and policy | Horizon's supervisor exits and the restart policy brings it back. Cache and queue calls error and the API returns 503s. **Policy fails closed:** it can't verify keys or counters, so routes with required policies return **503** (Envoy `ext_authz` `failure_mode_allow: false`, `status_on_error: 503`, bounded `timeout`, 250 ms starting value). Routes without policies keep working |
| migrate fails | Backend, horizon and scheduler don't start; `make up` reports the failed one-shot and its logs | n/a |
| policy slow | Envoy waits (`service_healthy`) for a clean first boot | Envoy returns 503 on protected routes (fail closed, documented availability trade-off, PRD §10). Envoy's gRPC health check marks the cluster unhealthy |
| gateway-init fails | Envoy doesn't start; `make up` fails naming it | n/a |
| envoy down | The control plane works fully. Publications end `failed` with reason "gateway unreachable" after the confirm timeout (or stay `publishing` and retry, decided in Phase 2). Gateway node status turns **stale** once the heartbeat window passes (FR-17 must distinguish stale from healthy) | On restart Envoy loads `dynamic/` (last applied or last-known-good) and the reconciler re-confirms |
| horizon down | Publish returns 202 and stays `pending`; jobs queue durably in Redis (AOF + `noeviction`) | Same, and it resumes when horizon returns |
| scheduler down | No periodic reconcile, heartbeat poll or retention | The heartbeat goes stale and the scheduler shows unhealthy; the UI shows stale gateway status |
| upstream down | Not a dependency; Envoy boots anyway | Envoy's active health check gives 503 with `UH`/`no_healthy_upstream` on that route only, and FR-17 shows the unhealthy target. Weighted routing shifts to the healthy target |
| backend down | The dashboard boots (only `service_started`) and must render a "management API unavailable" error state (no fake data) | Same. The gateway is unaffected |
| dashboard down | Nothing else depends on it | The API and gateway are unaffected |

**Known Compose behaviour to check in Phase 1:** whether `up --wait` treats one-shots that exit 0 (`migrate`, `gateway-init`) as success under the installed Compose. If it doesn't, `make up` runs `docker compose run --rm migrate` and `docker compose run --rm gateway-init` first, then `up --wait` for the long-running services.

---

## 6. Profiles and memory budget

**Profiles (Compose):**

| Profile | Adds | Use |
|---|---|---|
| *(none)*, core | Every service in §2.1 | Always |
| `observability` | prometheus, grafana (+ otel-collector if chosen) | Phase 4+, full preset |
| `benchmark` | k6 | `make benchmark` only (one-shot) |
| `iptest` | iptest clients | IP-policy tests (Phase 3) |
| `test` | test-runner | Integration and security suites (Phase 2+) |
| `tools` | go-tools | Go lint and test |

**Presets [proposal].** Compose profiles can only *add* services, so "lean" and "full" are presets rather than profiles. A preset is a profile set plus an env overlay, passed with a second `--env-file`; later env files override earlier ones:

| Preset | Command | Profiles | Tuning overlay (`infrastructure/presets/<name>.env`) |
|---|---|---|---|
| **lean** (8 GB hosts) | `make up PRESET=lean` | core only. Run `benchmark` or `observability` alone, never together with dev servers | `DASHBOARD_TARGET=prod` (prebuilt `next start`; `next dev` is the heaviest single process) unless editing the UI; `HORIZON_MAX_PROCESSES=1`; Postgres `shared_buffers`/`work_mem` lowered; Redis `maxmemory` set (with `noeviction`, so writes fail loudly instead of evicting); `NODE_OPTIONS=--max-old-space-size` capped |
| **full** (16 GB hosts, this machine) | `make up PRESET=full` (default) | core + `observability` (from Phase 4) | Dev targets (hot reload), `HORIZON_MAX_PROCESSES` from config defaults |

**Per-service memory: ESTIMATES ONLY.** These are unmeasured guesses for sizing the OrbStack VM, not facts. Phase 1 replaces them with `docker stats --no-stream` readings (idle and under the e2e suite) recorded in this file.

| Service | ESTIMATE, idle (unmeasured) | Note |
|---|---|---|
| dashboard (`next dev`) | ~400–900 MB | Grows with compiled routes |
| dashboard (`next start`, prod) | ~150–300 MB | Lean default |
| backend (FrankenPHP classic) | ~100–250 MB | Depends on worker thread count |
| horizon | ~100–300 MB | Scales with `HORIZON_MAX_PROCESSES` |
| scheduler | ~60–120 MB | |
| postgres | ~50–200 MB | Depends on `shared_buffers` |
| redis | ~10–50 MB | Dataset is small locally |
| envoy | ~30–80 MB | |
| policy | ~10–30 MB | |
| 4 × upstream | ~5–15 MB each | |
| prometheus + grafana | ~200–500 MB | Observability profile |
| k6 | ~100–500 MB+ | Scales with VUs; only while benchmarking |
| **Lean total (ESTIMATE)** | **~0.7–1.5 GB** + OrbStack VM overhead | |
| **Full total (ESTIMATE)** | **~1.5–3 GB** + VM overhead | |

Starting suggestion, also to be revisited: an OrbStack memory limit of about 4 GB (lean) or 6–8 GB (full). **No `mem_limit` values go into compose.yaml until they are measured.** Limits based on guesses would cause OOM kills that look like application bugs.

---

## 7. Commands (planned Makefile targets)

**Nothing in this table works today.** No `Makefile` exists yet (the lead owns it, Phase 1), and every target needs Docker. Helper scripts live in `infrastructure/scripts/` **[proposal]**. `DC` means `docker compose --env-file .env --env-file infrastructure/presets/$(PRESET).env -f compose.yaml $(if dev,-f compose.dev.yaml)`.

| Target | Exact planned command(s) | Becomes real | Works today? |
|---|---|---|---|
| `setup` | `infrastructure/scripts/setup.sh`, which:<br>1. Checks `docker version`/`docker compose version` and arm64.<br>2. Runs the port preflight (`lsof`).<br>3. `cp -n .env.example .env` (**never overwrites**).<br>4. Generates **only missing** secrets with `openssl rand -base64 32` (`APP_KEY` as `base64:` + 32 random bytes; DB, Redis and Grafana passwords; `APISHIELD_API_KEY_PEPPER`) and writes them to `.env` (mode 600).<br>5. Renders `.secrets/redis-users.acl` with SHA-256-hashed passwords (`#<hash>` syntax) (gitignored).<br>6. `$(DC) pull --ignore-buildable && $(DC) build`.<br><br>**Never rotates existing secrets:** changing `APP_KEY` or the pepper would break encrypted data and every issued API key | Phase 1 | No |
| `up` | `$(DC) up -d --build --wait --wait-timeout 300` (`COMPOSE_PROFILES` from the preset). `migrate` runs as a one-shot (§5) | Phase 1 | No |
| `down` | `$(DC) --profile observability --profile benchmark --profile iptest --profile test --profile tools down --remove-orphans`. **No `-v` or `--volumes`, ever.** The recipe greps its own command and fails if `-v` appears | Phase 1 | No |
| `seed` | `$(DC) exec -T backend php artisan db:seed --class='Database\Seeders\DemoSeeder'`. Seeders are idempotent (upserts on stable ULIDs), so re-running never duplicates or deletes. Phase 1: two tenants and users. Phase 4: services, routes and policies for FR-20 | Phase 1 (tenants), Phase 4 (full demo) | No |
| `test` | 1. `$(DC) run --rm --no-deps -e APP_ENV=testing -e DB_DATABASE=apishield_test backend php artisan test`. Pest runs against **real Postgres and Redis** in a separate `apishield_test` database and Redis DB index; a guard in `tests/Pest.php` aborts unless the DB name ends in `_test`, so the dev DB can never be wiped.<br>2. `$(DC) run --rm --no-deps dashboard npm run test -- --run` (Vitest).<br>3. `$(DC) --profile tools run --rm go-tools sh -c 'cd gateway/policy && go test -race ./... && cd ../../examples/upstream && go test ./...'`.<br>4. From Phase 2: `$(DC) --profile test --profile iptest run --rm test-runner php artisan test --testsuite=Integration,Security` | Phase 1 (1–3), Phase 2+ (4) | No |
| `lint` | 1. `$(DC) config --quiet`.<br>2. `$(DC) run --rm --no-deps backend sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --memory-limit=1G'`.<br>3. `$(DC) run --rm --no-deps dashboard sh -c 'npm run lint && npm run typecheck'`.<br>4. `$(DC) --profile tools run --rm go-tools sh -c 'test -z "$(gofmt -l gateway examples infrastructure/docker/probe)" && go vet ./...'` (per module).<br>5. From Phase 2: `$(DC) run --rm --no-deps --entrypoint envoy envoy --mode validate -c /etc/apishield/envoy/bootstrap.json` | Phase 1 (Envoy validate: Phase 2) | No |
| `e2e` | `cd apps/dashboard && E2E_BASE_URL=http://localhost:$(DASHBOARD_PORT) npx playwright test` **on the host**, against the running stack. Needs `npx playwright install chromium`, a browser download the owner approves. A containerised Playwright is an open question (§10) | Phase 1 (login and logout, 401/403 handling), Phase 5 (the full PRD §12 journey) | No |
| `benchmark` | `$(DC) --profile benchmark run --rm k6 run --summary-export=/results/gateway-$$(date -u +%Y%m%dT%H%M%SZ).json /scripts/gateway-baseline.js`, then the same with `/scripts/direct-upstream.js`. `infrastructure/scripts/bench-env.sh` records machine, versions, payload, concurrency and the digest into the results folder. **No targets are claimed**; results go into `docs/BENCHMARKS.md` as observed | Phase 2 (smoke), Phase 5 (recorded baseline) | No |
| `logs` | `$(DC) logs -f --tail=200 $(s)` (for example `make logs s=envoy`) | Phase 1 | No |
| `demo` | `make up && make seed && $(DC) exec -T backend php artisan apishield:demo:publish && infrastructure/scripts/demo-requests.sh`. The script sends real successful and failing requests to `127.0.0.1:$(GATEWAY_PORT)` with explicit `Host:` headers and prints status codes and request IDs | Phase 4 | No |
| *extra* `ps` / `doctor` **[proposal]** | `$(DC) ps` + `infrastructure/scripts/doctor.sh` (versions, port owners, health of each service, `/up` vs `/ready`, Envoy desired vs applied version) | Phase 1 | No |
| *extra* `db-dump` **[proposal]** | `$(DC) exec -T postgres pg_dump -U "$$POSTGRES_USER" -Fc apishield > backups/apishield-<ts>.dump` (`backups/` gitignored). Non-destructive; recommended before risky migrations | Phase 1 | No |

**There is deliberately no `reset`, `fresh` or `nuke` target.** Resetting the database needs explicit owner approval (PRD §9). If one is ever added, it must ask interactively for the database name to be typed, and agents must never run it.

---

## 8. Environment variable inventory (for `.env.example`)

Rules:

- `.env` is gitignored.
- **Secrets are never committed and never given values in `.env.example`.** They are generated locally by `make setup`. Only safe, non-secret defaults are filled in.
- The Redis ACL file and any Phase 3 certificates go in `.secrets/` (gitignored) and are mounted as Compose `secrets:`.

| Name | Consumed by | Description | Secret? | `.env.example` value |
|---|---|---|---|---|
| `COMPOSE_PROJECT_NAME` | compose | Prefix for volumes and networks | no | `apishield` |
| `APISHIELD_BIND_ADDRESS` | compose | Host bind address for all published ports | no | `127.0.0.1` |
| `DASHBOARD_PORT` | compose | Host port → dashboard:3000 | no | `3000` |
| `MANAGEMENT_API_PORT` | compose | Host port → backend:8000 | no | `8000` |
| `GATEWAY_PORT` | compose | Host port → envoy:8080 | no | `8080` |
| `GRAFANA_PORT` | compose (observability) | Host port → grafana:3000 | no | `3001` |
| `PRESET` | Makefile | `lean` or `full` | no | `full` |
| `APISHIELD_NET_GATEWAY_ADMIN_SUBNET` / `ENVOY_ADMIN_IP` | compose, gateway-init, horizon, envoy probe | Fixed subnet and Envoy admin address | no | `172.30.10.0/24` / `172.30.10.10` |
| `APISHIELD_NET_OBSERVABILITY_SUBNET` / `ENVOY_OBS_IP` | compose, gateway-init | Stats-listener network | no | `172.30.20.0/24` / `172.30.20.10` |
| `APISHIELD_NET_IPTEST_SUBNET` / `ENVOY_IPTEST_IP` | compose, tests | IP-policy test network | no | `172.30.99.0/24` / `172.30.99.10` |
| `APP_NAME` | backend, horizon, scheduler | | no | `APIShield` |
| `APP_ENV` | backend\* | | no | `local` |
| `APP_KEY` | backend\* | Laravel encryption key (encrypts sensitive config, sessions) | **yes** | *(generated)* |
| `APP_DEBUG` | backend\* | | no | `true` |
| `APP_URL` | backend\* | Browser-facing origin (the single origin via Next rewrites) | no | `http://localhost:3000` |
| `LOG_CHANNEL` / `LOG_LEVEL` | backend\* | Logs go to stderr so `make logs` shows them | no | `stderr` / `debug` |
| `SERVER_NAME` | backend (FrankenPHP/Caddy) | `:8000` means plain HTTP, no auto-HTTPS | no | `:8000` |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` | backend\*, migrate | App role (non-superuser) | no | `pgsql`, `postgres`, `5432`, `apishield`, `apishield` |
| `DB_PASSWORD` | backend\*, migrate, postgres init script | App role password | **yes** | *(generated)* |
| `DB_TEST_DATABASE` | test runs, postgres init | Separate test DB (the guard requires a `_test` suffix) | no | `apishield_test` |
| `POSTGRES_USER` | postgres | Superuser, used only by init scripts and owner maintenance | no | `postgres` |
| `POSTGRES_PASSWORD` | postgres | Superuser password | **yes** | *(generated)* |
| `REDIS_CLIENT`, `REDIS_HOST`, `REDIS_PORT` | backend\*, migrate | | no | `phpredis`, `redis`, `6379` |
| `REDIS_USERNAME` | backend\* | ACL user for the control plane | no | `apishield_app` |
| `REDIS_PASSWORD` | backend\*, setup (ACL render) | | **yes** | *(generated)* |
| `REDIS_POLICY_PASSWORD` | policy, setup | ACL user `apishield_policy`, restricted to key patterns (digests, revocations, rate-limit keys) and the commands it needs | **yes** | *(generated)* |
| `REDIS_HEALTH_PASSWORD` | redis healthcheck, setup | ACL user `apishield_health`, allowed `+ping` only | **yes** | *(generated)* |
| `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER` | backend\* | | no | `redis`, `redis`, `database` (sessions survive Redis restarts) |
| `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE`, `SESSION_SAME_SITE` | backend | Host-only cookie on localhost; HTTP only on loopback (PRD §10) | no | *(empty)*, `false`, `lax` |
| `SANCTUM_STATEFUL_DOMAINS` | backend | First-party SPA origins | no | `localhost:3000,127.0.0.1:3000` |
| `TRUSTED_PROXIES` | backend | Trust forwarding headers only from the `frontend` network (the Next proxy) | no | *(set in Phase 1 once the subnet is known, or fix the `frontend` subnet)* |
| `HORIZON_MAX_PROCESSES` | horizon | Preset tuning | no | `3` (lean overlay: `1`). Starting value |
| `APISHIELD_API_KEY_PEPPER` | backend\*, **policy** (as `POLICY_API_KEY_PEPPER`) | HMAC key for keyed API-key digests (FR-05). Both sides must compute the same digest | **yes** | *(generated; never rotated by setup)* |
| `APISHIELD_ENVOY_CONFIG_DIR` | gateway-init, horizon | Writer-side mount path | no | `/var/lib/apishield/envoy-config` |
| `APISHIELD_ENVOY_ADMIN_URL` | horizon (reconciler) | | no | `http://172.30.10.10:9901` |
| `ENVOY_NODE_ID` / `ENVOY_CLUSTER` | envoy, gateway-init, horizon | Gateway node identity (FR-17) | no | `apishield-gateway-local` / `apishield-gateway` |
| `ENVOY_LOG_LEVEL` | envoy | | no | `info` |
| `APISHIELD_UPSTREAM_ALLOWED_HOSTS` | backend\* | SSRF allowlist for the **isolated demo targets only** (PRD §10 explicit exception) | no | `upstream-rest-a,upstream-rest-b,upstream-graphql,upstream-webhook` |
| `APISHIELD_ACCESS_LOG_DIR` | envoy (via bootstrap), Phase 4 ingester | | no | `/var/log/apishield/envoy` |
| `POLICY_GRPC_ADDR` / `POLICY_HEALTH_ADDR` | policy | | no | `:9001` / `:9002` |
| `POLICY_REDIS_ADDR`, `POLICY_REDIS_USERNAME` | policy | | no | `redis:6379`, `apishield_policy` |
| `POLICY_REDIS_TIMEOUT_MS` | policy | Bounded Redis timeout. **Starting value, to be tuned** | no | `100` |
| `POLICY_LOG_LEVEL` | policy | | no | `info` |
| `NODE_ENV`, `PORT`, `HOSTNAME` | dashboard | Must listen on `0.0.0.0` inside the container | no | `development`, `3000`, `0.0.0.0` |
| `NEXT_TELEMETRY_DISABLED` | dashboard | | no | `1` |
| `APISHIELD_BACKEND_INTERNAL_URL` | dashboard (**build arg and runtime**) | Rewrite destination. **Next resolves rewrites at build time**, so the prod image bakes this in; the Docker DNS name is stable | no | `http://backend:8000` |
| `DASHBOARD_TARGET` | compose | `dev` or `prod` image target | no | `dev` |
| `WATCHPACK_POLLING` | dashboard (dev) | Fallback only if file events don't arrive (§9.1) | no | *(unset)* |
| `UPSTREAM_MODE`, `UPSTREAM_INSTANCE`, `UPSTREAM_ADDR` | upstreams | Set per service in compose, not in `.env` | no | per service, `:8080` |
| `GF_SECURITY_ADMIN_USER` | grafana | | no | `admin` |
| `GF_SECURITY_ADMIN_PASSWORD` | grafana | | **yes** | *(generated)* |
| `K6_GATEWAY_URL`, `K6_DIRECT_URL`, `K6_VUS`, `K6_DURATION` | k6 | Experiment parameters, recorded with the results. The 1,000 RPS figure in PRD §12 is an experiment, not a default promise | no | `http://envoy:8080`, `http://upstream-rest-a:8080`, *(set per run)* |

\* "backend\*" means backend, horizon, scheduler, migrate and gateway-init, which share one env block (YAML anchor) in compose.

Phase 3 additions (names only, decided with the gateway engineer and ADR):

- `POLICY_TLS_CERT_FILE`, `POLICY_TLS_KEY_FILE`, `POLICY_TLS_CA_FILE`: Envoy↔policy mTLS, with certs generated by `make setup` into `.secrets/`. Until then, policy authentication relies on network isolation (`authz` is internal and has two members).
- JWT/JWKS settings.

---

## 9. macOS / OrbStack concerns and mitigations

### 9.1 File-change events on bind mounts

- **Envoy config uses the named volume `envoy-config`, never a host bind mount** (owner decision). inotify on the VM's native filesystem is what makes `watched_directory` reloads reliable.
- Source code bind mounts (dev only: `apps/backend`, `apps/dashboard`):
  - **PHP:** classic-mode FrankenPHP re-reads files per request with `opcache.validate_timestamps=1` in the dev target, so it needs no watcher.
  - **Next dev:** relies on file events through OrbStack's file sharing. If hot reload misses changes, set `WATCHPACK_POLLING=true`. That costs CPU, so it stays off by default.
  - **Go:** rebuilt explicitly (`make up` rebuilds); no watcher needed.
- **Prod targets** (`make demo`, `e2e`, `benchmark`) use baked images with no bind mounts.

### 9.2 Native dependencies (darwin vs linux)

The host's `apps/backend/vendor` (and a future `apps/dashboard/node_modules`) were installed for macOS. Next.js, SWC, lightningcss and similar ship platform-specific binaries.

- In dev, `node_modules`, `.next` and `vendor` are masked by named volumes populated **inside** the Linux/arm64 container (the volumes in §4). The image build runs `npm ci` and `composer install` for production.
- Lockfiles stay the source of truth (`apps/backend/composer.lock`, `apps/dashboard/package-lock.json`).

### 9.3 Source IP seen by Envoy for host-originated requests

Requests from macOS to `127.0.0.1:8080` pass through OrbStack's port forwarding. The source IP Envoy sees is therefore **not** the client's real address. It is likely a VM or bridge-gateway address, but OrbStack's networking docs do not say which, so Phase 1 **measures and records** it (`downstream_remote_address` in the access log).

**Impact:** IP allow and deny tests (FR-08) must not rely on host-originated traffic.

**Plan:**

- IP-policy tests send traffic from `iptest-client-a` (`.21`), `-b` (`.22`) and `-denied` (`.31`) on the internal `iptest` network.
- On a single bridge network, Envoy sees their real container IPs with no NAT. Example: `docker compose exec iptest-client-a /apishield-probe http --url http://172.30.99.10:8080/... --header 'Host: rest.localhost' --expect-status 200`.
- Envoy uses `use_remote_address: true` and `xff_num_trusted_hops: 0`. A test from these clients sends a **forged `X-Forwarded-For`** and asserts that it is ignored (PRD §10, FR-08 trusted proxy chain).
- Host-originated traffic is still used for the demo and Playwright. It is simply not used to assert IP policy.

### 9.4 OrbStack makes container IPs reachable from the Mac

OrbStack's docs say the Mac can connect to containers **by IP, directly**, and that containers get `<name>.orb.local` domains. So on OrbStack, "no published port" means unreachable from the LAN and from other containers (with `internal` networks), **but still reachable from the macOS host itself**. The docs list no setting to disable this.

**Mitigations:**

- The Mac is treated as the trusted single-user developer machine.
- Every service still requires authentication: Postgres role passwords, Redis ACL with the default user disabled, and Envoy admin bound to the internal-network IP.
- "Expose ports to LAN" is turned off (§1.1).
- Phase 1 records the observed behaviour (for example, `nc -vz <postgres-container-ip> 5432` from the host). The threat model owner should note this.

### 9.5 `*.localhost` hostnames

Demo routes use hosts like `rest.localhost`, `graphql.localhost` and `hooks.localhost`, plus path-based fallbacks.

| Client | Behaviour | Plan |
|---|---|---|
| Browsers | Modern Chromium and Firefox resolve `*.localhost` to loopback. Safari behaviour is to be verified in Phase 1 | Docs show the URLs, but Playwright e2e uses `localhost:3000` (dashboard) only |
| curl on the host (8.7.1 observed) | Recent curl resolves `localhost` and `*.localhost` to loopback internally without DNS. To verify in Phase 1 with `curl -v http://rest.localhost:8080/` | Scripts **always** use `curl -H 'Host: rest.localhost' http://127.0.0.1:8080/...` or `--resolve rest.localhost:8080:127.0.0.1`, so they're deterministic regardless of resolver |
| Other host tools (Go, Python, k6 on host) | Use the macOS system resolver; don't rely on `*.localhost` | Use `Host` headers |
| Inside containers (glibc and musl resolvers) | `*.localhost` is **not** guaranteed to resolve | Containers address `envoy:8080` (or a static IP) and set the `Host` header |

### 9.6 Apple Silicon image architectures (checked 2026-12-05)

Checked via `https://hub.docker.com/v2/repositories/<repo>/tags/<tag>`, field `images[].architecture`. Results are as returned, not assumed. `unknown/unknown` entries are attestation manifests and not runnable images.

| Image | linux/arm64 | Other platforms published | Index digest (2026-12-05) | Tag last_updated |
|---|---|---|---|---|
| `dunglas/frankenphp:1.14.1-php8.4-trixie` | ✅ `arm64` | 386, amd64, arm/v7 | `sha256:0cc79768c49b8e9a7696cdc7acce50357bb9f8b97bf75bdeedebf9b740b2a39a` | 2026-12-03 |
| `postgres:18.7-trixie` | ✅ `arm64/v8` | 386, amd64, arm/v5, arm/v7, ppc64le, riscv64, s390x | `sha256:64c8b0d31e4ab6ea665e8426ea406a94bf52de3c05b3a4a8bf713704eefa9328` | 2026-11-26 |
| `redis:8.12.1-alpine` | ✅ `arm64/v8` | 386, amd64, arm/v6, arm/v7, ppc64le, riscv64, s390x | `sha256:87c61606a75b9881ae72965b6c1e3a6d676294877cad108035812c34b06b7434` | 2026-12-05 (rebuilt today) |
| `envoyproxy/envoy:v1.40.2` | ✅ `arm64` | amd64 | `sha256:8de97e654644827d62afdbf7e1d3dc9fee01a8690d410dd1c63a30dc6b6cecbb` | 2026-10-27 |
| `envoyproxy/envoy:distroless-v1.40.2` | ✅ `arm64` | amd64 | `sha256:09ca6f2140a61ad8df11779a4a30d52b48433d444466328494f9188c9c35eded` | 2026-10-27 |
| `node:26.14.0-trixie-slim` | ✅ `arm64/v8` | amd64, ppc64le, s390x | `sha256:0266f6c9d930c7e62881a56f737231ea23fc02b0e96703da0784a09032f71389` | 2026-12-01 |
| `golang:1.27.4-trixie` | ✅ `arm64/v8` | 386, amd64, arm/v7, ppc64le, riscv64, s390x | `sha256:0265811751813d84b20ece57dc7af6c2f9832595c5e8dc3d138f05aca9f9bf28` | 2026-12-01 |
| `grafana/k6:2.4.0` | ✅ `arm64` | amd64 | `sha256:d41bb79cd8de5a7ad619b53570e3712633e8bff0937010a5c6c57a4747e7a276` | 2026-11-12 |
| `scratch` (Go runtime images) | n/a (no layers) | n/a | n/a | n/a |
| Prometheus, Grafana, OTel collector, Playwright | **not checked: not pinned yet** | | | |

Every pinned image runs natively, so no `platform:` overrides or Rosetta are needed. Two consequences:

- Official images are **rebuilt under the same tag** (Redis's tag was updated today). For reproducibility, Phase 1 should pin `image: tag@sha256:<index digest>`, re-reading the digest at that time, and record it in `docs/VERSIONS.md`.
- If a future image lacks arm64, OrbStack can emulate amd64, but **benchmarks run under emulation are invalid** and must be flagged.

### 9.7 Other

- **Clock:** containers run in UTC (PRD §6). The VM clock follows the host, but drift after the Mac sleeps is possible. JWT expiry and skew tests (FR-06) should use an injected clock where possible, and Phase 1 checks `date -u` inside a container against the host.
- **Benchmarks on a laptop:** k6 and the stack share the same VM, so CPU contention and thermal throttling affect results. `bench-env.sh` records the machine, preset, versions and whether the Mac was on power. Results are reported as observed (PRD §12).
- **Disk:** images and volumes accumulate. `docker system df` is reported by `make doctor`. There is no automatic `prune`; pruning volumes would be destructive.
- **Herd coexistence:** Herd's nginx (`*.test`) is not used. See §1.4 for live port conflicts.

---

## 10. Phase 1 handoff checklist

Phase 1 can start once the owner has installed OrbStack (§1). "Compose healthy" means **every item marked ★ passes, with output pasted into `docs/PROGRESS.md`**.

**Toolchain and pins**

1. ★ Record `docker version`, `docker compose version`, `docker info --format '{{.Architecture}}'` → `aarch64` in `docs/VERSIONS.md`. Confirm the Compose features listed in §1.2.
2. Re-read the index digests for each pinned image (`docker buildx imagetools inspect <image>`) and pin `tag@sha256:…` in compose and the Dockerfiles.

**Write the files** (lead owns compose; platform owns `infrastructure/`)

3. Write the Dockerfiles: `infrastructure/docker/backend` (targets `dev`/`prod`, `app` uid 1000, envoy-config dir ownership), `infrastructure/docker/dashboard`, `infrastructure/docker/envoy` (+ probe), `infrastructure/docker/probe`, `gateway/policy/Dockerfile`, `examples/upstream/Dockerfile`.
4. Write the Postgres init script `infrastructure/docker/postgres/init/01-roles.sh`: non-superuser `apishield` role, `apishield` and `apishield_test` databases. Runs only on an empty volume.
5. Write `compose.yaml` and `compose.dev.yaml` exactly as in §2–§4. Write `.env.example` from §8. Write `infrastructure/scripts/{setup,doctor}.sh` and the Makefile targets from §7.
6. Implement the minimum app endpoints the healthchecks need:
   - backend `/ready`
   - `apishield:health scheduler` heartbeat
   - dashboard `/healthz`
   - policy `/livez` and `/readyz`
   - upstream `/healthz`
   - `apishield:gateway:init-config`

**Verification (★ = gate evidence)**

7. ★ `docker compose config --quiet` exits 0.
8. ★ `make setup` is idempotent: run it twice, and the second run changes no secrets (`shasum .env` is identical).
9. ★ `make up` (`up -d --wait --wait-timeout 300`) exits 0. `docker compose ps --format '{{.Service}} {{.State}} {{.Health}}'` shows every long-running service `running healthy`, and `docker compose ps -a` shows `migrate` and `gateway-init` `exited (0)`.
10. ★ **Published ports:**
    - `docker compose ps --format '{{.Service}} {{.Ports}}'` shows only `127.0.0.1:3000`, `127.0.0.1:8000` and `127.0.0.1:8080`.
    - `lsof -nP -iTCP -sTCP:LISTEN | grep -E ':(3000|8000|8080) '` shows only loopback.
    - Nothing is published for 5432, 6379, 9901 or 9903.
11. ★ **Smoke tests from the host:**
    - `curl -fsS http://127.0.0.1:3000/healthz` returns 200.
    - `curl -si http://127.0.0.1:3000/sanctum/csrf-cookie` returns 204 with `XSRF-TOKEN` and session `Set-Cookie`, which proves the rewrite and single origin work.
    - `curl -fsS http://127.0.0.1:8000/up` returns 200.
    - `curl -fsS http://127.0.0.1:8000/ready` returns 200.
    - `curl -si http://127.0.0.1:8080/` returns the baseline config's defined response (JSON 404 from Envoy's `direct_response`).
12. ★ **Network isolation:** `infrastructure/scripts/verify-network.sh` asserts the §3.1 matrix with `apishield-probe tcp` from each container. Examples: `docker compose exec upstream-rest-a /apishield-probe tcp --addr postgres:5432` **must fail** (name unresolvable); `docker compose exec horizon php -r "…fsockopen('172.30.10.10',9901)…"` must succeed, while the same from `backend` must fail.
13. ★ **Non-root:** `docker compose exec backend id -u` is `1000`. For distroless and scratch images, `docker inspect --format '{{.Config.User}}' <image>` is non-root and `docker top <container>` agrees. Any root exception (Postgres and Redis entrypoints before they drop privileges) is documented.
14. ★ **Volumes survive `down`:** create a row (or a seeded user), `make down`, `make up`, and the row still exists. `docker volume ls | grep apishield_` is unchanged.
15. ★ **Envoy file-delivery mechanism (smoke; the full flow is the Phase 2 gate):**
    - Horizon writes a new baseline version through the §4.1 procedure, and `config_dump` `version_info` changes within the confirm timeout.
    - An intentionally invalid `lds.json` increments `listener_manager.lds.update_rejected`, Envoy keeps serving the previous version, and the reconciler restores `last-known-good/`.
    - `docker compose restart envoy` comes back on the last good version.
16. ★ **Resilience smoke:**
    - `docker compose stop postgres`: backend `/ready` returns 503 and `/up` stays 200. `start` again and `/ready` returns 200 without restarting backend.
    - `docker compose stop redis`: policy `/readyz` fails and Horizon restarts, then recovers after `start`.
    - `docker compose stop upstream-rest-a`: Envoy health check marks it unhealthy (visible in `/clusters` via the reconciler).
17. ★ `make lint` and `make test` (Phase 1 parts) exit 0 inside containers. Record the commands and exit codes.
18. ★ `make e2e`: Playwright login and logout plus 401/403 handling against the running stack. The browser download is approved first.

**Measurements (replace estimates in this file)**

19. `docker stats --no-stream` idle and during e2e, for both lean and full presets. Replace the §6 estimates with measured values (date, preset, versions) and only then decide on `mem_limit`.
20. Record the host-originated source IP Envoy sees (§9.3), confirm the OrbStack container-IP reachability behaviour (§9.4), check `*.localhost` with host curl and Safari (§9.5), check container clock vs host (§9.7), and check whether `up --wait` handles one-shots (§5).
21. Update this document: change **PLAN** markers to **VERIFIED (date, evidence link)** section by section, and list anything that changed.

### Open questions for the owner

1. **Auto-migrate on `up`:** the `migrate` one-shot runs forward-only `migrate --force --isolated` on every `up`. It never resets anything. Is that acceptable, or should migrations be manual only (`make migrate`)?
2. **Playwright location:** host (needs a Chromium download via `npx playwright install chromium`, needs approval) or a container (`mcr.microsoft.com/playwright`, which is on MCR rather than Docker Hub, so its arm64 availability is not yet checked)?
3. **Integration test runner as a black-box `test-runner` container** (on `edge`/`frontend`/`iptest`, not `db`/`cache`). Agree, or should Pest integration tests also make direct DB assertions?
4. **Egress control for Phase 3 JWKS:** a local JWKS fixture only (the simplest and most isolated option), or an allowlisted egress network?
5. **Dev vs prod default for `make up`:** dev targets with bind mounts (proposed for the full preset) and prod dashboard on lean. Acceptable?
