# ADR-0017: Phase 4 telemetry, audit and import mechanics

- Status: **Accepted** (lead, 2026-12-06). Settles [ADR-0011](0011-telemetry-and-metrics.md)
  (option "Envoy gRPC Access Log Service → small Go receiver") and the deferred read API of
  [ADR-0012](0012-audit-logging.md). Brings FR-15 (OpenAPI import) back into Phase 4 (owner
  decision 2026-12-06, [MVP_SCOPE.md](../MVP_SCOPE.md)). The exact contract is
  [GATEWAY_CONTRACT.md](../GATEWAY_CONTRACT.md) §14, [DOMAIN_MODEL.md](../DOMAIN_MODEL.md) §7,
  [API.md](../API.md) §15 and [openapi.yaml](../openapi.yaml) 0.4.0.
- Date: 2026-12-06

## Context
Phase 4 adds request logs, analytics, the audit read API, GraphQL and webhook passthrough,
OpenAPI import, an optional observability profile and a real-traffic demo (PRD FR-11 to FR-16,
FR-20, §11 Phase 4). Three implementers work in parallel: the Go/Envoy gateway engineer, the
Laravel backend engineer and the Next.js dashboard engineer. They need one set of mechanics,
fixed before code. ADR-0011 left the ingestion mechanism, partitioning and the percentile sample
minimum open. ADR-0012 deferred the audit read API.

## Decision

### Decided by the lead
1. **Ingestion pipeline.** Envoy's gRPC HTTP Access Log Service (`envoy.access_loggers.http_grpc`)
   streams entries to a new Go service `gateway/telemetry` (binary `apishield-telemetry`). Same
   pattern as the policy service: a gRPC server on a unix socket in the new named volume
   `telemetry-socket` (rw for telemetry, ro + `nocopy` for Envoy), reached through the static
   pipe cluster `apishield_telemetry` over HTTP/2. No TCP listener. Read-only container,
   `cap_drop: [ALL]`, scratch image, uid 65532. Envoy stays on `edge` + `upstreams` (it gains only
   the `observability` network, decision 11). Telemetry joins only `db`. Traffic is never blocked
   by telemetry; losses are counted where observable (Envoy access-log stats, receiver counters).
2. **Batching and storage.** The receiver batches (bounded batch size, bounded flush interval,
   bounded in-memory queue; overflow → drop and count) and writes with `COPY` plus multi-row
   upserts as a dedicated Postgres role `apishield_telemetry`.
3. **Attribution** from Envoy's route name and verified identity only (consumer id, JWT `sub`
   from dynamic metadata), never from client headers. Requests matching no route are never
   visible to any tenant (TEL-07).
4. **Redaction by construction**: an allow-listed field set; no bodies; no header values except
   a small allow-list; no query strings; paths length-capped and stored as data.
5. **Metrics**: `metric_aggregates` holds fixed histogram bucket counts per (environment, route,
   minute, status class) with one versioned bucket-boundary set, upsert-added by the receiver.
   Percentiles are computed at query time and shown only above a documented sample minimum.
   Labels are IDs and status classes only.
6. **Retention**: a scheduled Laravel command deletes request logs older than N days (default 7)
   and aggregates older than M days (default 30), in bounded batches.
7. **Audit read API**: `GET /organizations/{organization}/audit-logs` (filters, cursor
   pagination, stable sort) and `GET /audit-logs/{id}`.
8. **Request logs and metrics API**: `GET /environments/{environment}/request-logs`,
   `GET /request-logs/{id}`, `GET /environments/{environment}/metrics`. Tenant scoping as for
   existing endpoints; viewers can read.
9. **GraphQL and webhook passthrough** use the smallest honest change; raw bodies byte-for-byte;
   POST never retried; never called "GraphQL security" (DOC-01); seeded for the demo tenant.
10. **OpenAPI import** (FR-15): size cap before parsing, JSON or YAML, aliases and custom tags
    rejected, depth and count limits, only local `#/…` refs, preview then apply to the draft only,
    audited.
11. **Optional observability profile** `observability` (Prometheus + Grafana, pinned, loopback
    only), off by default; Envoy admin stays a unix socket; core analytics never depend on it.
12. **FR-20 demo traffic** is produced by sending real requests through Envoy
    (`scripts/demo-traffic.sh`, `make demo`), never by seeding `request_logs`.

### Decided by the architect while writing the contract
13. **ALS buffering and loss semantics (verified against v1.40.2 docs).** Access logging is
    asynchronous: the logger appends to an in-memory buffer that is flushed every
    `buffer_flush_interval` (default 1 s) or when `buffer_size_bytes` (soft limit, default
    16,384) is reached. When the stream cannot be created or is above its write-buffer high
    watermark, the batch counts in `access_logs.grpc_access_log.grpc_entries_flush_failed` and may
    be retried on the next interval; entries dropped because of back-up count in
    `access_logs.grpc_access_log.logs_dropped`. The response is never waited for (the ALS
    response message "will never be sent"). The exact drop threshold is not documented, so
    "traffic still flows with the receiver down, and drops are counted" is **[CI]** (TEL-12).
    No blocker was found, so the file + tail fallback is not used.
14. **Environment attribution needs one read grant.** The ALS entry carries `route_name`
    (`rt_<hex>`) but **not** the virtual-host name; v1.40.2 has no virtual-host-name field in
    `HTTPAccessLogEntry` and no such substitution operator. The receiver therefore resolves
    `route_id → (environment_id, organization_id)` with a column-level grant
    `SELECT (id, environment_id, organization_id) ON routes` and an in-memory cache. A route's
    environment never changes and route rows are never hard-deleted, so the mapping is immutable
    and the cache needs no invalidation. Rejected alternative: renderer version 3 adding route
    metadata read through ALS `custom_tags` (`%METADATA(ROUTE:…)%`): it changes every digest,
    forces a one-time republish of every environment, and whether ALS applies formatter-valued
    custom tags is unverified.
15. **Consumer identity through ext_authz dynamic metadata.** The policy service currently sets
    no dynamic metadata (GATEWAY_CONTRACT §13.7.4). It now adds `CheckResponse.dynamic_metadata
    = {"consumer_id": "<uuid>"}` on allowed `auth=api_key` checks. Envoy emits it in the namespace
    `envoy.filters.http.ext_authz` **[V]**; the ALS entry carries all dynamic metadata
    (`AccessLogCommon.metadata`). JWT `sub` comes from `envoy.filters.http.jwt_authn` /
    `jwt_payload` (path proven by GW-RL-09 in Phase 3). The receiver reads exactly these two
    values and discards the rest of the metadata, including the rest of the JWT payload.
16. **Unmatched requests are not stored.** Entries with no route name, a malformed route name,
    or a route id not found in `routes` are counted in `telemetry_ingestion_stats.entries_unattributed`
    and dropped. `request_logs.environment_id` and `organization_id` are `NOT NULL`.
17. **Query strings: a `has_query` flag only.** Parameter names are not stored either: names can
    carry data (`?token_abc=`), and a flag answers the inspector's question ("was there a
    query?"). Envoy's ALS `path` is the `:path` value, which includes the query; the receiver cuts
    at the first `?` before anything else touches the value.
18. **Stored header values**: `user-agent` (≤ 256 chars) and request and response
    `content-type` (≤ 128 chars). Nothing else. Client IP addresses, `referer` and
    `x-forwarded-for` are sent by Envoy in every entry but never stored or logged by the receiver
    (privacy; behind OrbStack's NAT the peer address is misleading anyway, R-10).
19. **Request ID (TEL-11).** The bootstrap adds `always_set_request_id_in_response: true` and a
    `request_id_extension` (UUID) with `pack_trace_reason: false`, so the gateway-generated
    `x-request-id` is returned to the client, forwarded upstream (Phase 2 already) and logged
    unchanged. `request_logs.request_id` is a `uuid`.
20. **One transaction per batch.** The `COPY` into `request_logs`, the `metric_aggregates`
    upserts computed from exactly those rows, and the ingestion-stats upsert commit together, so
    log counts and metric counts cannot diverge (TEL-09). A batch is retried (up to 3 times) only
    if it failed before `COMMIT` was sent. A failed `COMMIT` is never retried (no duplicates);
    its entries count as `entries_commit_unknown`.
21. **Role provisioning.** `scripts/setup-secrets.sh` adds `DB_TELEMETRY_PASSWORD`. A one-shot
    Compose service `telemetry-db-init` (postgres image, superuser connection, runs after
    `migrate`) creates or updates the role idempotently and applies the grants. Migrations do not
    touch roles: `apishield_migrator` has no `CREATEROLE`, and the Phase 1 init script runs only on
    a fresh volume. Exact SQL: GATEWAY_CONTRACT §14.9.
22. **Grants.** `INSERT` on `request_logs`; `SELECT, INSERT, UPDATE` on `metric_aggregates` and
    `telemetry_ingestion_stats` (Postgres requires `SELECT` on the columns an `ON CONFLICT DO
    UPDATE` reads); `SELECT (id, environment_id, organization_id)` on `routes`. Nothing else, no
    `DELETE`, no sequences, connection limit 8, `statement_timeout` 5 s.
23. **No time partitioning.** `request_logs` is a plain table with an `occurred_at` index and a
    batched `DELETE`. Local volumes are small, 7-day retention keeps the table bounded, and
    partition management would add a maintenance job and DDL rights. Revisit if the PERF-TEL-01
    rate makes the delete fall behind.
24. **No foreign keys on `request_logs` and `metric_aggregates`.** They are high-volume,
    insert-only, retention-deleted tables whose referenced rows are never hard-deleted. The ids
    come from the `routes` lookup, so they are valid by construction; an FK would let one bad row
    fail a whole `COPY` and adds a key-share lock per row. This is a documented exception to
    DOMAIN_MODEL §2 (composite tenant FKs).
25. **Bucket boundaries (set 1)**: 24 upper bounds from 0.25 ms to 30 s plus an overflow bucket
    (DOMAIN_MODEL §7.3). Local Envoy latency is sub-millisecond, so the first buckets are finer
    than typical defaults.
26. **Percentile minimum: 100 observations** per series and time range (and per point). Below
    100 samples p99 is simply the maximum observation, so it is not a percentile estimate; one
    threshold keeps p50/p95/p99 shown or hidden together, which is easier to read. Percentiles
    come back as `{value_ms, lower_ms, upper_ms}` so the UI can state the bucket accuracy; an
    observation in the overflow bucket returns its lower bound and `upper_ms: null`.
27. **Error rate** = (5xx + no response) / requests. 4xx is reported separately as
    `client_error_rate`. Counts per status class are always returned, so tests check exact
    numbers, not rates.
28. **Ingestion status in the API.** The receiver writes a stats row at least every 30 s (a
    heartbeat). Request-log and metric responses carry `meta.telemetry =
    {status: ok|degraded|unavailable, last_write_at, loss_detected}`. Envoy-side counters
    (`logs_dropped`, `grpc_entries_flush_failed`) are collected by the existing heartbeat job; the
    gateway node shows only `access_log.last_loss_at` (when either counter last increased).
    Gateway-wide **counts** are never shown to tenants (they reveal other tenants' volume); they
    stay in `gateway_nodes` and on the receiver's Prometheus endpoint for the operator.
29. **Audit read access: owner and admin only.** Audit rows include other members' IP addresses
    and user agents and membership changes. That is the same trust level as member management in
    API.md §11, not resource reading. Editors and viewers get 403. Rows with
    `organization_id IS NULL` (`auth.*`) are never returned by these endpoints. The PRD's
    `/environments/{id}/audit` is replaced by the `environment_id` filter.
30. **No overview-specific endpoint.** The Overview page uses
    `GET /environments/{id}/metrics?range=24h` plus existing endpoints (services, deployments,
    gateway nodes).
31. **GraphQL and webhooks are routes to `http1` services.** No `protocol`/`kind` value is
    added: the gateway does nothing protocol-specific, so a new enum value would claim more than
    exists. The seed changes only the GraphQL route's methods to `[GET, POST]` (both tenants
    already have GraphQL and webhook services and routes since Phase 2). No retries on either
    route (the Phase 3 CHECK already forbids retries on POST).
32. **No gateway request-body cap in V1.** Envoy streams bodies (no buffer filter, ext_authz
    `with_request_body` unset), so the body reaches the upstream byte-for-byte. A cap would need
    the `buffer` filter, which holds every request in memory and breaks streaming (V2 SSE). The
    demo upstreams cap bodies at 1 MiB and answer 413, which passes through the gateway and is
    logged (GW-FWD-06). GW-DOS-03 stays N/A because no route buffers.
33. **OpenAPI import is stateless with a digest.** `POST …/openapi-imports/preview` parses and
    returns proposals plus `document_sha256`; `POST …/openapi-imports/apply` re-sends the document,
    the digest and the selected proposal keys. The server re-parses, checks the digest, recomputes
    the proposals and creates the selected routes atomically. No table, no TTL, no stored
    attacker-controlled document; the cost is sending at most 1 MiB twice. DOMAIN_MODEL's planned
    `openapi_imports` table is therefore not created.
34. **YAML: `symfony/yaml` ^8.2 with `PARSE_EXCEPTION_ON_ALIAS`.** Aliases are rejected outright
    (`yaml_alias_not_allowed`); custom tags are rejected (the parser's default; mapped to
    `yaml_tag_not_allowed`); the parser's nesting limit and our own tree walk enforce depth 64.
    The package is currently a dev-only transitive dependency and becomes a direct production
    dependency (SUP-06 justification: the Symfony component Laravel itself uses for YAML, with a
    built-in alias kill switch, checked on 2026-12-06 against the installed v8.2.0).
35. **Parsing runs in the request**, not in a queued job: the 1 MiB cap, the alias ban, depth and
    count limits bound time and memory (OAS-02 measures < 2 s), and a synchronous preview is what
    the UI needs. Throttled to 10 import requests per minute per user.
36. **Route mapping from OpenAPI paths.** A path without templates becomes an `exact` route; a
    templated path becomes a `prefix` route on the literal segments before the first segment that
    contains `{`. Operations that map to the same (`path_match`, `path`) merge into one proposal
    with the union of methods. A template in the first segment, a method other than the seven
    route methods, or characters outside the `RoutePath` grammar make the proposal `unsupported`.
    `servers` are ignored; an optional `path_prefix` is prepended.
37. **Import RBAC and audit.** Preview and apply: owner, admin, editor (viewer 403). Apply writes
    one `route.created` row per created route (with `source: "openapi_import"`) and one
    `openapi_import.applied` row on the environment, in the same transaction.
38. **Observability listener.** Envoy gets a second static listener `apishield_observability`
    bound to its fixed address `172.30.9.2:9902` on the internal `observability` network. It
    routes only `GET /stats/prometheus` to the admin pipe and `GET /telemetry/metrics` to the
    receiver's HTTP metrics socket; everything else is a direct 404. Envoy always joins that
    network; with the profile off nothing else is on it. The receiver writes Prometheus text with
    the standard library (no `client_golang` dependency).
39. **Stdout access log removed.** The Phase 2 stdout logger is replaced by ALS (as §3 of the
    gateway contract announced). One sink fewer for the canary sweep; Envoy's own diagnostics
    stay on stderr.
40. **Demo traffic plan.** `scripts/demo-traffic.sh` signs in through the API, publishes the
    seeded draft if needed, creates a demo API key at runtime when a keyed route exists, sends a
    fixed plan of successful and failing requests through `127.0.0.1:8080`, prints each request
    id, then polls the metrics API until the counts equal what it sent (exit 1 otherwise).

### Implementer split (exclusive file ownership)

| Implementer | Owns | Builds against |
|---|---|---|
| **Gateway** | `gateway/**` (incl. new `gateway/telemetry/`, `gateway/envoy/bootstrap.json`, `gateway/envoy/ci/**`, `gateway/policy/**` for decision 15), `examples/upstream/**`, `infrastructure/docker/telemetry/**`, `infrastructure/docker/observability/**` (Prometheus config, Grafana provisioning), `gateway/COMPOSE_INTEGRATION.md` (Compose blocks handed to the lead) | GATEWAY_CONTRACT §14, DOMAIN_MODEL §7.1–§7.4 (columns it writes) |
| **Backend** | `apps/backend/**`: migrations for §7 tables and audit index, models, request-log/metrics/audit/import controllers, percentile computation, retention command and schedule, heartbeat additions (access-log counters), seed change (GraphQL methods), `symfony/yaml` dependency | openapi.yaml 0.4.0, API.md §15, DOMAIN_MODEL §7 |
| **Dashboard** | `apps/dashboard/**`: request inspector, analytics, audit, Overview metrics, OpenAPI import preview/apply, gateway-node access-log counters, regenerated `schema.d.ts` (`npm run api:types`) | openapi.yaml 0.4.0 only |
| **Lead** | `compose.yaml`, `compose.ci.yaml`, `.github/workflows/ci.yml`, `scripts/**` (incl. `setup-secrets.sh`, `demo-traffic.sh`, `db/ensure-telemetry-role.sh`), `Makefile`, `tests/e2e/**`, `docs/**`, `examples/openapi/**` | all of the above |

Integration points each side must honour:
- **Gateway ↔ backend (DB):** the receiver writes exactly the DOMAIN_MODEL §7.1–§7.4 columns;
  the backend migration creates them with those names, types and constraints. The receiver
  never writes anything else. Bucket boundary set 1 is a constant in both codebases and a
  shared test vector (DOMAIN_MODEL §7.3) must give identical bucket indexes in Go and PHP.
- **Gateway ↔ backend (heartbeat):** the backend reads the
  `access_logs.grpc_access_log.*` counters through the existing admin-socket stats query
  (GATEWAY_CONTRACT §14.8).
- **Gateway ↔ lead (Compose):** `telemetry`, `telemetry-db-init`, the `telemetry-socket` volume,
  the `observability` network with Envoy's fixed address, and the `observability` profile as in
  GATEWAY_CONTRACT §14.10–§14.11. The lead copies the blocks; the gateway engineer validates
  them in the smoke stack.
- **Policy service:** adds `dynamic_metadata.consumer_id` only; no other behaviour change.
  PS unit tests and GW-KEY-* stay green.
- **Backend ↔ dashboard:** openapi.yaml 0.4.0. The dashboard's `api:check` fails until it
  regenerates `schema.d.ts` from 0.4.0; that regeneration is part of the dashboard's first commit.
- **Lead:** `DB_TELEMETRY_PASSWORD` and `GRAFANA_ADMIN_PASSWORD` in `setup-secrets.sh`; the
  `telemetry-db-init` one-shot after `migrate`; CI jobs for `gateway/telemetry` (gofmt, vet, race
  tests, build, govulncheck) and the smoke checks in GATEWAY_CONTRACT §14.13.

## Consequences
- Telemetry has no network surface towards Envoy or clients: only processes that can open the
  socket in `telemetry-socket` (Envoy) can send entries. Its only network is `db`, with a role
  that cannot read tenant data beyond three id columns of `routes`.
- Analytics lag real traffic by about 1–3 s (Envoy flush ≤ 1 s, receiver flush ≤ 1 s).
- Under overload or with Postgres down, telemetry drops entries and says so; traffic is
  unaffected. Analytics are therefore a lower bound when `loss_detected` is true.
- The receiver holds full ALS entries in memory briefly, including fields that are never stored
  (query strings, IP, referer, JWT payload). The redaction boundary is the receiver's mapping
  code, covered by unit tests (TEL-18) and the canary sweep (TEL-02).
- `routes` gains one external reader (three columns). Any future change to route ↔ environment
  ownership must keep the route id → environment mapping immutable.
- No renderer change: renderer version stays 2 and no republish is needed. Only the static
  bootstrap changes, which needs an Envoy restart (no zero-downtime claim).
- The audit API exposes member IP addresses and user agents to owners and admins only.

## Alternatives considered
- **Vector tailing a JSON log file:** an extra container, file rotation and permissions, and a
  Postgres sink to verify; still needs attribution code. Kept as the fallback only if ALS had a
  blocker on v1.40.2 (none found).
- **OpenTelemetry access logger → Collector:** heaviest, and still needs a path into Postgres.
- **Route metadata + ALS `custom_tags`** for the environment: renderer v3, a republish of every
  environment, unverified formatter support in ALS (decision 14).
- **Stored `openapi_imports` table with TTL:** a cleanup job and stored hostile content for no
  user-visible gain over a digest (decision 33).
- **Daily partitions of `request_logs`:** cheaper deletes, but partition DDL needs owner rights in
  a scheduled job. Not justified at local volumes (decision 23).
- **Audit readable by all members:** viewers would see other members' IP addresses (decision 29).
- **Gateway `buffer` filter for a body cap:** memory per in-flight request and no streaming
  (decision 32).

## References (Envoy v1.40.2 docs, fetched 2026-12-06)
- gRPC access logger config (`CommonGrpcAccessLogConfig`, `buffer_flush_interval` 1 s,
  `buffer_size_bytes` 16384 soft limit, `grpc_stream_retry_policy`, `custom_tags`,
  `additional_request_headers_to_log`): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/access_loggers/grpc/v3/als.proto
- ALS service (`StreamAccessLogsMessage`, identifier only on the first message, response never sent):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/service/accesslog/v3/als.proto
- Entry fields (`HTTPAccessLogEntry`, `AccessLogCommon.metadata`, `route_name`, `duration`,
  `HTTPRequestProperties.path`, `original_path`, `request_id`): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/data/accesslog/v3/accesslog.proto
- Access log statistics (`logs_written`, `logs_dropped`, `grpc_entries_flushed`,
  `grpc_entries_flush_failed`): https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/observability/access_log/stats
- Substitution operators (no virtual-host-name operator; `%PATH%`, `%METADATA(ROUTE|VIRTUAL_HOST…)%`):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/advanced/substitution_formatter
- HCM (`always_set_request_id_in_response`, `request_id_extension`, one log per stream by default):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/network/http_connection_manager/v3/http_connection_manager.proto
- UUID request id (`pack_trace_reason` alters the UUID): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/request_id/uuid/v3/uuid.proto
- ext_authz `CheckResponse.dynamic_metadata` namespace: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/service/auth/v3/external_auth.proto
- CustomTag (`value` uses access-log specifiers): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/type/tracing/v3/custom_tag.proto
