# APIShield architecture

This is an overview. The normative sources are the [gateway contract](GATEWAY_CONTRACT.md) (backend ↔ Envoy, §1–§14), the [domain model](DOMAIN_MODEL.md), [openapi.yaml](openapi.yaml), the [ADRs](adr/README.md) and [compose.yaml](../compose.yaml). If this page and those disagree, they win; please report the difference.

## 1. Components

```mermaid
flowchart TB
  subgraph host ["Host (127.0.0.1 only)"]
    B([Browser])
    C([API client])
  end
  B -->|:3000| dashboard
  C -->|:8080| envoy
  B -.->|:8000 direct API, optional| backend

  subgraph control [Control plane]
    dashboard[dashboard<br/>Next.js, same-origin proxy]
    backend[backend<br/>Laravel API on FrankenPHP]
    horizon[horizon<br/>queue worker, reconciler]
    scheduler[scheduler<br/>heartbeat, recovery, retention]
    migrate[[migrate<br/>one-shot]]
    gwinit[[gateway-init<br/>one-shot]]
  end

  subgraph data [State]
    postgres[(postgres)]
    redis[(redis)]
    telinit[[telemetry-db-init<br/>one-shot]]
  end

  subgraph dataplane [Data plane]
    envoy[envoy<br/>v1.40.2]
    policy[policy<br/>Go ext_authz]
    telemetry[telemetry<br/>Go ALS receiver]
    up[upstream-rest-a / -b<br/>upstream-graphql<br/>upstream-webhook]
  end

  dashboard -->|/api, /sanctum rewrites| backend
  backend --> postgres
  backend --> redis
  horizon --> postgres
  horizon --> redis
  scheduler --> postgres
  scheduler --> redis
  horizon -->|writes cds/rds/jwt.json| cfg[[envoy-config]]
  gwinit -->|LKG files before Envoy starts| cfg
  cfg -->|read-only, filesystem xDS| envoy
  horizon <-->|admin socket| adm[[envoy-admin]]
  adm <--> envoy
  envoy -->|ext_authz gRPC| ps[[policy-socket]]
  ps --> policy
  policy --> redis
  envoy -->|ALS gRPC| ts[[telemetry-socket]]
  ts --> telemetry
  telemetry --> postgres
  telinit --> postgres
  envoy --> up
```

| Service | Role | Image / source |
|---|---|---|
| `dashboard` | Next.js console. The browser talks only to this origin; `/api/*` and `/sanctum/*` are rewritten to `http://backend:8000` (ADR-0006) | `infrastructure/docker/dashboard/Dockerfile`, `apps/dashboard` |
| `backend` | Laravel JSON API: tenancy, RBAC, services, routes, policies, keys, validation, publish/rollback, read APIs for logs, metrics and audit | `infrastructure/docker/backend/Dockerfile` (target `runtime`) |
| `horizon` | Queue worker. Runs `ReconcileGateway`, the only long-running writer of the Envoy files and the only client of the Envoy admin socket. Runs `gateway:sync-files` on start | same image |
| `scheduler` | `schedule:work`: heartbeat every 15 s, recovery and reconcile safety net every minute, `api-keys:resync` every minute, `telemetry:prune` hourly, `jwt-issuers:refresh` every 15 min (`apps/backend/routes/console.php`) | same image |
| `migrate` | One-shot forward-only `php artisan migrate` as the migration owner role | same image |
| `gateway-init` | One-shot `gateway:upgrade-renderer` then `gateway:sync-files`, so Envoy finds last-known-good (or empty) files at boot | same image |
| `telemetry-db-init` | One-shot `scripts/db/ensure-telemetry-role.sh`: creates or resyncs the least-privilege `apishield_telemetry` role after migrations | `postgres:18.7-trixie` |
| `envoy` | The gateway. Static bootstrap (`gateway/envoy/bootstrap.json`) plus CDS/RDS/ECDS from files | `infrastructure/docker/envoy/Dockerfile` (distroless Envoy + Go launcher + probe) |
| `policy` | ext_authz gRPC service over a unix socket: API keys and rate limits backed by Redis | `gateway/policy` on `scratch`, uid 65532 |
| `telemetry` | Envoy Access Log Service (gRPC) receiver over a unix socket; writes request logs, metric aggregates and ingestion stats | `gateway/telemetry` on `scratch`, uid 65532 |
| `upstream-*` | Sample upstreams in REST, GraphQL and webhook modes | `examples/upstream` on `scratch` |
| `postgres`, `redis` | State. Never published to the host | `postgres:18.7-trixie`, `redis:8.12.1-alpine` |
| `prometheus`, `grafana` | Optional `observability` profile; off by default | `prom/prometheus:v3.16.0-distroless`, `grafana/grafana:13.2.7` |

All long-running services drop all capabilities and set `no-new-privileges`; the gateway, policy, telemetry, upstream, dashboard and observability containers also run with a read-only root filesystem (`compose.yaml`).

## 2. Network and volume isolation

### Networks (`compose.yaml`)

| Network | Internal | Members | Purpose |
|---|---|---|---|
| `frontend` | no (fixed subnet `172.30.1.0/24`) | dashboard, backend | Dashboard → API. Laravel trusts forwarding headers only from this subnet |
| `db` | yes | backend, horizon, scheduler, migrate, gateway-init, postgres, telemetry, telemetry-db-init | PostgreSQL |
| `cache` | yes | backend, horizon, scheduler, migrate, gateway-init, redis, policy | Redis |
| `edge` | no | envoy | Publishes the gateway listener on `127.0.0.1:8080` |
| `upstreams` | yes | envoy, upstream-* | Upstreams are reachable only through Envoy and have no egress |
| `observability` | yes (fixed subnet `172.30.9.0/24`) | envoy (`172.30.9.2`), prometheus, grafana | Envoy's stats-only listener on port 9902 |
| `observability-ui` | no | grafana | Only to publish Grafana on loopback (`GRAFANA_PORT`, default 3001) |
| `egress` | no | scheduler | Outbound internet for the 15-minute `jwt-issuers:refresh` of URL-sourced JWKS; publishes nothing |

Envoy never joins `db`, `cache` or `frontend`. The policy service joins only `cache`; the telemetry receiver joins only `db`; only the scheduler joins `egress`. The backend containers never join `upstreams`; the upstream allowlist (`APISHIELD_UPSTREAM_ALLOWED_HOSTS`) is checked by name. CI asserts these memberships in the `stack` job ("Gateway isolation").

### Volumes

| Volume | Read-write | Read-only | Contents |
|---|---|---|---|
| `envoy-config` | horizon, gateway-init | envoy | `cds.json`, `rds.json`, `jwt.json` |
| `envoy-admin` | envoy, horizon | — | `envoy-admin.sock`. No TCP admin listener exists (ADR-0015) |
| `policy-socket` | policy | envoy | `policy.sock` (ext_authz gRPC) |
| `telemetry-socket` | telemetry | envoy | `als.sock` (ALS gRPC), `metrics.sock` (`GET /telemetry/metrics`) |
| `pgdata`, `redisdata` | postgres, redis | — | Data. `make down` keeps them |
| `prometheus-data`, `grafana-data` | prometheus, grafana | — | Observability profile only |

No service mounts the Docker socket. Access to each unix socket is controlled by who mounts its volume; CI checks that no other container mounts these volumes.

The observability listener on `172.30.9.2:9902` serves only `GET /stats/prometheus` (Envoy) and `GET /telemetry/metrics` (proxied to the receiver's metrics socket); every other path returns 404 (GATEWAY_CONTRACT §14.2.4, CI step "Observability listener").

## 3. Publish with observation and LKG restore

GATEWAY_CONTRACT §1.1–§1.2, §7, §8; ADR-0008, ADR-0015.

```mermaid
sequenceDiagram
  autonumber
  actor U as Editor (dashboard)
  participant API as Laravel API
  participant DB as PostgreSQL
  participant Q as Redis (queue, lock)
  participant W as horizon: ReconcileGateway
  participant F as envoy-config volume
  participant E as Envoy (admin socket)

  U->>API: POST /environments/{id}/configurations/validate
  API-->>U: valid / errors (schema, references, collisions, destinations)
  U->>API: POST …/configurations/publish (Idempotency-Key)
  API->>DB: insert immutable configuration_version (spec, SHA-256 digest) + deployment "queued" + audit row
  API->>Q: dispatch ReconcileGateway after commit
  API-->>U: 202 Accepted (deployment)
  W->>Q: acquire global lock gateway:reconcile
  W->>DB: newest queued deployment per environment (older ones "superseded")
  W->>W: render-time checks: digest, fresh DNS destination check, limits
  W->>DB: compose = this version + every other environment's applied version
  W->>E: baseline stats (update_rejected, update_attempt, version_text)
  W->>F: write temp file, fsync, rename (CDS before RDS when adding)
  W->>DB: deployment "observing"
  loop every 250 ms until the deadline (default 15 s)
    W->>E: GET /stats (and /config_dump)
  end
  alt Envoy reports the new version_text and no new rejection
    W->>DB: deployment "applied", environment's applied version = this one, audit deployment.applied
  else update_rejected increased, timeout, or socket unreachable
    W->>F: restore last-known-good composition (same ordering rules)
    W->>E: observe the restore (own deadline)
    W->>DB: deployment "failed" (envoy_rejected | observe_timeout | gateway_unreachable …), audit deployment.failed
  end
  W->>Q: release lock
  U->>API: GET /deployments/{id} (polling)
```

- Rollback (`POST …/configurations/rollback`) creates a new version from an earlier snapshot (`rolled_back_from_version_id`) and goes through the same deployment path. History is append-only.
- Invariant (§7.3): outside a lock-holding step, the disk holds either the LKG composition or a composition Envoy accepted and that is recorded as applied. Envoy restarts therefore load a working config (`OUT-ENVOY-02`, proven in CI).
- Crash recovery (§8.3): `gateway:recover` runs at horizon start (inside `gateway:sync-files`) and every minute. It marks an in-flight deployment `applied` only if Envoy already serves its digest, otherwise restores LKG and fails it with `reconciler_interrupted`.
- `jwt.json` is delivered through ECDS. If its resource hash is unchanged Envoy does not reload it, so such a write is not observed (PROGRESS, Phase 3 problem 1).
- The heartbeat job (every 15 s) records each gateway node's applied digest, last-seen time and access-log loss counters for the gateway-nodes view (§11, §14.8).

## 4. API-key request through ext_authz

GATEWAY_CONTRACT §3, §13.4–§13.10; ADR-0016.

```mermaid
sequenceDiagram
  autonumber
  participant C as Client
  participant E as Envoy
  participant P as policy service
  participant R as Redis
  participant U as Upstream
  participant T as telemetry receiver

  C->>E: GET /orders  Host: dev.storefront.acme.localhost  X-API-Key: ask_…
  E->>E: early header mutation: drop client x-apishield-*, x-envoy-*
  E->>E: set_filter_state (record client path for the log)
  E->>E: rbac (IP policy, remote address, XFF untrusted) → 403 on deny
  E->>E: cors
  E->>E: jwt_authn (only on auth=jwt routes)
  E->>P: ext_authz Check (unix socket): x-api-key + context_extensions {env, route, auth, rl_*}
  P->>P: parse key, env tag must match before any lookup
  P->>R: GET apikey:{prefix} (read-only ACL)
  P->>P: HMAC-SHA256(pepper, secret) vs stored digest, status, expiry
  opt rate-limit policy attached
    P->>R: atomic fixed-window counter rl:* (Lua script: INCR, PEXPIRE)
  end
  alt allowed
    P-->>E: OK, set x-apishield-consumer-id, remove x-api-key, dynamic_metadata consumer_id
    E->>U: forward (request id preserved)
    U-->>E: response
    E-->>C: response + x-request-id
  else unknown / revoked / expired key
    P-->>E: 401 {"error":{"code":"unauthorized"}}
    E-->>C: 401 (generic gateway_error body)
  else over the limit
    P-->>E: 429 + retry-after
    E-->>C: 429
  else Redis error or timeout, invalid context
    P-->>E: 503
    E-->>C: 503 (fail closed)
  end
  Note over E,P: policy service down or transport error → status_on_error 503 (failure_mode_allow: false)
  E--)T: access-log entry (asynchronous, never delays the response)
```

- Laravel writes the Redis key record after the database commit; revocation needs no publish. `api-keys:resync` repairs Redis every minute. The Phase 3 gate observed rejection 2 ms after the revoke call (target 5 s).
- Routes without a policy that needs ext_authz disable it per route; a route the renderer forgot gets 503, not open access.
- The policy service never reads `:path`, `:authority` or other headers to decide; route identity comes only from `context_extensions` rendered by Laravel (§13.7).

## 5. Log path: ALS → receiver → PostgreSQL → API

GATEWAY_CONTRACT §14.3–§14.10; ADR-0017; DOMAIN_MODEL §7.

```mermaid
sequenceDiagram
  autonumber
  participant E as Envoy
  participant T as telemetry receiver
  participant PG as PostgreSQL
  participant API as Laravel API
  participant D as Dashboard

  E->>E: request finishes, entry added to the in-memory buffer
  E--)T: StreamAccessLogs (gRPC over als.sock), batched flush, no ack
  T->>T: map entry (pure function): route id, status, timings, has_query flag, verified consumer / JWT sub
  T->>T: non-blocking enqueue (bounded), if full → entries_dropped_queue_full
  T->>PG: resolve unknown route ids (SELECT id, environment_id, organization_id FROM routes)
  T->>PG: one transaction: COPY request_logs, upsert metric_aggregates, upsert telemetry_ingestion_stats
  alt failure before COMMIT
    T->>PG: rollback, retry (250 ms, 1 s, 2 s), then count entries_dropped_db_error
  end
  D->>API: GET /environments/{id}/request-logs, /metrics
  API->>PG: tenant-scoped reads (environment_id leads every index)
  API-->>D: logs, counts, bucket-based percentiles (≥ 100 samples)
```

- The receiver connects as `apishield_telemetry`: INSERT on logs, upsert on aggregates and stats, SELECT on three `routes` columns, nothing else (§14.9, checked in CI).
- Stored: method, client path (capped, stored as text), `has_query` flag, status, timings, byte counts, upstream attempts, response flags, user agent (≤ 256 chars), content types, consumer id from ext_authz metadata, JWT `sub` from `jwt_authn`. Not stored: query strings, request headers, bodies, client IPs. A client-sent `X-APIShield-Consumer-Id` is ignored.
- Traffic that matches no route is not stored. Retention (`telemetry:prune`): request logs 7 days, aggregates and stats 30 days by default (DOMAIN_MODEL §7.6).
- Loss is visible: Envoy-side drops and connection failures reach the gateway node status through the heartbeat; receiver-side drops are in `telemetry_ingestion_stats` (§14.3).

## 6. Data model overview

Full columns, constraints and triggers: [DOMAIN_MODEL.md](DOMAIN_MODEL.md). IDs are UUIDv7 and times are `timestamptz` in UTC (ADR-0005).

| Area | Tables | Notes |
|---|---|---|
| Identity and tenancy | `users`, `organizations`, `memberships`, `projects`, `environments` | Role per membership; the last owner cannot be removed |
| Audit | `audit_logs` | Append-only; a trigger blocks UPDATE/DELETE and the app role cannot drop it |
| Routing | `services`, `upstream_targets`, `routes` | Environment-scoped; routes are never hard-deleted |
| Configuration | `configuration_versions`, `configuration_deployments`, `gateway_nodes`, `idempotency_keys` | Versions are immutable with SHA-256 digests; a partial unique index allows one deployment in `writing`/`observing` system-wide; a trigger enforces the deployment state machine |
| Security policies | `consumers`, `api_keys`, `jwt_issuers`, `policies`, `route_policies` | Keys stored as HMAC digest + prefix; policy types `rate_limit`, `ip`, `cors`; route auth `none`, `api_key` or `jwt` |
| Telemetry | `request_logs`, `metric_aggregates`, `telemetry_ingestion_stats` | Written only by the receiver; no foreign keys by design; retention-deleted |

```mermaid
erDiagram
  organizations ||--o{ memberships : has
  users ||--o{ memberships : has
  organizations ||--o{ projects : owns
  projects ||--o{ environments : has
  organizations ||--o{ audit_logs : scopes
  environments ||--o{ services : has
  services ||--o{ upstream_targets : has
  environments ||--o{ routes : has
  services ||--o{ routes : targets
  environments ||--o{ configuration_versions : has
  configuration_versions ||--o{ configuration_deployments : "deployed by"
  environments ||--o{ consumers : has
  consumers ||--o{ api_keys : has
  environments ||--o{ jwt_issuers : has
  environments ||--o{ policies : has
  policies ||--o{ route_policies : attached
  routes ||--o{ route_policies : uses
  environments ||--o{ request_logs : "written by receiver"
  environments ||--o{ metric_aggregates : "written by receiver"
```

Runtime state outside PostgreSQL: Redis holds the queue, cache, the `gateway:reconcile` lock, API-key records (`apikey:*`) and rate-limit counters (`rl:*`). Envoy's view of the world is the three files in `envoy-config`.

## 7. Credentials and roles

| Principal | Where defined | Can do |
|---|---|---|
| `apishield_migrator` (Postgres) | `infrastructure/docker/postgres/10-roles.sh` | Owns the schema; used only by `migrate` |
| `apishield_app` (Postgres) | same | Runtime DML; cannot create tables, delete audit rows or drop the audit trigger |
| `apishield_telemetry` (Postgres) | `scripts/db/ensure-telemetry-role.sh` | §5 above |
| `apishield_app` (Redis) | `scripts/setup-secrets.sh` | Laravel; dangerous commands removed |
| `apishield_health` (Redis) | same | `PING` only |
| `apishield_policy` (Redis) | same | Read `apikey:*`, read/write `rl:*`, short command allowlist |
| API-key pepper | `.env` `APISHIELD_API_KEY_PEPPER` | 64 hex chars shared by Laravel and the policy service |

All secrets are generated locally by `scripts/setup-secrets.sh` into `.env` (mode 600) and `.secrets/redis.acl`; neither is committed.
