# Gateway Compose integration (Phase 2), for the lead

Owner: gateway engineer. The lead copies these blocks into `compose.yaml` and the CI
workflow; this file is not loaded by anything. Nothing here has run yet: no Docker on the
authoring machine. Everything Envoy-specific is **[CI]** until `gateway/envoy/ci/smoke.sh`
passes.

## 0. What exists

| Path | What |
|---|---|
| `gateway/envoy/bootstrap.json` | Static bootstrap (GATEWAY_CONTRACT §3, as JSON) |
| `gateway/envoy/empty/{cds,rds}.json` | §6.1 empty files, byte-exact canonical, no trailing newline |
| `gateway/envoy/ci/compose.smoke.yaml`, `smoke.sh`, `fixtures/` | Stand-alone gateway smoke stack and the §12 checks |
| `infrastructure/docker/envoy/Dockerfile` | `distroless-v1.40.2` + bootstrap + probe + launcher, `USER 65532:65532` |
| `infrastructure/docker/envoy/launcher/` | Go (stdlib) ENTRYPOINT: env → Envoy flags, waits for config files, then `execve`s Envoy |
| `infrastructure/docker/probe/` | `apishield-probe` (Go, stdlib) + standalone scratch image |
| `examples/upstream/` | Sample upstream (rest / graphql / webhook) + scratch Dockerfile |

### Deviations from GATEWAY_CONTRACT the architect should record

1. §3 names `gateway/envoy/bootstrap.yaml`. It is **`bootstrap.json`**: JSON everywhere, and Envoy picks the parser from the extension. Field values are identical to §3.
2. §1 says "Envoy user (uid 101 in the official image)". With the distroless image the user is **65532** (set explicitly by `USER`). This does not change anything for horizon: files stay `0644`, socket `0666`.
3. `node.id`/`node.cluster` stay in the bootstrap as the §3 defaults. The launcher always passes `--service-node "$ENVOY_NODE_ID" --service-cluster "$ENVOY_CLUSTER"`, which "will override any value set in bootstrap configuration" (CLI docs, below).
4. Fields **added** (allowed by §3): listener `per_connection_buffer_limit_bytes: 32768`; `common_http_protocol_options.idle_timeout: 300s`; `overload_manager` with `envoy.resource_monitors.global_downstream_max_connections` (`max_active_downstream_connections: 10000`). Pipe `mode` is written as decimal `438` (= 0666).

## 1. Prerequisite outside my ownership: backend image

The backend image has to own the config directory, so that the **first** mount of the empty
`envoy-config` volume (by `gateway-init`) gets uid 1000. Add this to
`infrastructure/docker/backend/Dockerfile`, stage `base`, in the root `RUN` (before any `USER app`):

```dockerfile
 && install -d -o app -g app -m 0755 /var/lib/apishield/envoy-config
```

## 2. Permissions, without root at runtime

| Object | Owner / mode | How it gets there |
|---|---|---|
| `envoy-config` volume root | `1000:1000 0755` | Docker copy-up from the backend image dir (§1) on the first mount. Envoy mounts it `read_only` + `nocopy`, so Envoy never seeds it |
| `cds.json`, `rds.json` | `1000:1000 0644` | Written by horizon (contract §1.1). Envoy (65532) reads via "other" r |
| `envoy-admin` volume root | `65532:65532 0755` | Copy-up from the Envoy image's `/var/run/apishield` (created `0755`, `--chown=65532:65532`). horizon mounts with **`nocopy: true`**, so it never seeds it, whichever container is created first |
| `envoy-admin.sock` | `65532 0666` | Envoy creates it with `Pipe.mode: 438`. horizon (1000) needs `x` on the dir (has it via "other") and `w` on the socket (0666) |

Copy-up only happens while the volume is empty, and it copies the image directory's owner
and mode. The smoke test asserts the result with `stat`. **Fallback** if CI shows copy-up does
not apply under `nocopy`/ordering: a one-shot `gateway-volumes-init` (`user: "0:0"`,
`cap_drop: [ALL]`, `cap_add: [CHOWN]`, `network_mode: none`) that runs
`chown 65532:65532 /var/run/apishield && chown 1000:1000 /var/lib/apishield/envoy-config`.
That is root only in a one-shot, never in a long-running service.

## 3. Startup order (recommendation: a `gateway-init` one-shot)

`horizon:status` does not prove that `gateway:sync-files` ran, so `depends_on: horizon:
service_healthy` is not a real guarantee. Recommended:

- `gateway-init`: backend image, `php artisan gateway:sync-files`, `restart: "no"`, networks
  `db` + `cache` (it builds LKG from the DB and needs the Redis lock), only the
  `envoy-config` volume. `envoy` depends on it with `service_completed_successfully`.
- horizon still runs `gateway:sync-files` at its own start (contract §8.3), so it is idempotent.
- Backstop: the Envoy launcher waits up to `ENVOY_WAIT_TIMEOUT_SECONDS` (60) for both
  files, then exits 1 so the restart policy retries. Envoy needs the files: "The path to the
  source must exist at config load time" (`PathConfigSource` docs).
- **Backend requirement:** `gateway-init` has no admin socket. `gateway:recover` (inside
  `sync-files`) must treat "socket missing/unreachable" as "Envoy not running": no in-flight
  evidence, write LKG files, exit 0. It must not fail the one-shot.

## 4. Compose additions (paste into `compose.yaml`)

```yaml
x-gateway-hardening: &gateway-hardening
  init: false                     # Go binaries / Envoy handle SIGTERM; Envoy is exec'd by the launcher
  restart: unless-stopped
  cap_drop: [ALL]
  security_opt: ["no-new-privileges:true"]
  read_only: true

x-upstream-service: &upstream-service
  <<: *gateway-hardening
  image: apishield/upstream:local
  pull_policy: build
  build:
    context: ./examples/upstream
    additional_contexts:
      probe: ./infrastructure/docker/probe
  networks: [upstreams]
  stop_grace_period: 15s          # server drains for up to 10 s
  healthcheck:
    <<: *healthcheck-defaults
    test: ["CMD", "/apishield-probe", "http", "--url", "http://127.0.0.1:8080/healthz", "--expect-status", "200"]

services:
  # --- add to the existing horizon service (keep everything else) ---
  horizon:
    # <<: *backend-service  (unchanged)
    environment:
      <<: *backend-env
      APISHIELD_UPSTREAM_ALLOWED_HOSTS: upstream-rest-a,upstream-rest-b,upstream-graphql,upstream-webhook
    volumes:
      - type: volume
        source: envoy-config
        target: /var/lib/apishield/envoy-config
      - type: volume
        source: envoy-admin
        target: /var/run/apishield
        volume:
          nocopy: true            # never seed envoy-admin from the backend image (see §2)
    # networks stay [db, cache]. Envoy's admin is a unix socket: no shared network.
    # No depends_on envoy: horizon must tolerate Envoy being down.
  # backend and scheduler also validate destinations, so they need the same
  # APISHIELD_UPSTREAM_ALLOWED_HOSTS. Simplest: put it in x-backend-env. They mount nothing.

  gateway-init:
    <<: *backend-service
    restart: "no"
    command: ["php", "artisan", "gateway:sync-files"]
    volumes:
      - type: volume
        source: envoy-config
        target: /var/lib/apishield/envoy-config
    # networks [db, cache] and depends_on (migrate, postgres, redis) come from *backend-service

  envoy:
    <<: *gateway-hardening
    image: apishield/envoy:local
    pull_policy: build
    build:
      context: ./infrastructure/docker/envoy
      additional_contexts:
        gateway: ./gateway/envoy
        probe: ./infrastructure/docker/probe
    environment:
      ENVOY_NODE_ID: ${ENVOY_NODE_ID:-apishield-gateway-1}
      ENVOY_CLUSTER: ${ENVOY_CLUSTER:-apishield-gateway}
      ENVOY_LOG_LEVEL: ${ENVOY_LOG_LEVEL:-info}
    tmpfs: [/tmp]
    ports:
      - "${APISHIELD_BIND_ADDRESS:-127.0.0.1}:${GATEWAY_PORT:-8080}:8080"
    networks: [edge, upstreams]   # never db, cache, frontend
    volumes:
      - type: volume
        source: envoy-config
        target: /var/lib/apishield/envoy-config
        read_only: true
        volume:
          nocopy: true
      - type: volume
        source: envoy-admin
        target: /var/run/apishield
    stop_grace_period: 15s
    depends_on:
      gateway-init:
        condition: service_completed_successfully
    healthcheck:
      <<: *healthcheck-defaults
      # Envoy /ready is 200 once initial CDS/RDS are loaded (state LIVE).
      test: ["CMD", "/usr/local/bin/apishield-probe", "http", "--unix-socket", "/var/run/apishield/envoy-admin.sock", "--url", "http://envoy/ready", "--expect-status", "200"]

  upstream-rest-a:
    <<: *upstream-service
    environment: { UPSTREAM_MODE: rest, UPSTREAM_INSTANCE: rest-a }
  upstream-rest-b:
    <<: *upstream-service
    environment: { UPSTREAM_MODE: rest, UPSTREAM_INSTANCE: rest-b }
  upstream-graphql:
    <<: *upstream-service
    environment: { UPSTREAM_MODE: graphql, UPSTREAM_INSTANCE: graphql }
  upstream-webhook:
    <<: *upstream-service
    environment: { UPSTREAM_MODE: webhook, UPSTREAM_INSTANCE: webhook }

networks:
  edge: {}                        # non-internal: needed to publish 127.0.0.1:8080
  upstreams:
    internal: true                # upstreams reach only Envoy; no egress

volumes:
  envoy-config: {}                # rw: horizon, gateway-init. ro: envoy. Nobody else.
  envoy-admin: {}                 # rw: envoy, horizon. Nobody else.
```

Notes:
- All upstreams listen on 8080 inside the `upstreams` network. Services in the API use
  `upstream-rest-a:8080` etc. (8080 is not in the §9 denied port set).
- Upstream containers need no volume or tmpfs (read-only friendly, uid 65532).
- `.env.example`: add `GATEWAY_PORT=8080`, `ENVOY_NODE_ID`, `ENVOY_CLUSTER`, `ENVOY_LOG_LEVEL`,
  and extend `make doctor`'s port preflight to 8080.

## 5. CI: exact commands

### 5.1 Go (no Docker-in-Docker needed; one job per module or a loop)
```bash
for m in infrastructure/docker/probe infrastructure/docker/envoy/launcher examples/upstream; do
  docker run --rm -v "$PWD/$m:/src" -w /src golang:1.27.4-trixie \
    sh -ec 'test -z "$(gofmt -l .)" || { gofmt -l .; exit 1; }; go vet ./...; go test -race -count=1 ./...'
done
```
(`actions/setup-go` with `go-version: 1.27.4` and the same three commands works too.)

### 5.2 Static config checks
```bash
python3 -m json.tool gateway/envoy/bootstrap.json >/dev/null
python3 -m json.tool gateway/envoy/empty/cds.json >/dev/null
python3 -m json.tool gateway/envoy/empty/rds.json >/dev/null
# §6.1 bytes must match exactly (no trailing newline):
test "$(sha256sum < gateway/envoy/empty/cds.json | cut -d' ' -f1)" = "$(printf '%s' '{"resources":[],"version_info":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}' | sha256sum | cut -d' ' -f1)"
docker compose -f gateway/envoy/ci/compose.smoke.yaml config -q
```

### 5.3 Gateway smoke (real Envoy, no backend): proves the §12 Envoy items
```bash
gateway/envoy/ci/smoke.sh
```
It builds the three images, runs `envoy --mode validate`, brings the smoke stack up, and
asserts each item below. `PASS` lines are hard assertions. `RESULT` lines record the open
[CI] outcomes; copy them into GATEWAY_CONTRACT §12.

| §12 item | Smoke step (what is asserted) |
|---|---|
| 1 inotify moves on a named volume | `writer` (uid 1000) does temp file + `mv` into `envoy-config`; CDS then RDS `version_text` become `ci-v1` within 15 s; a second move (`ci-v2`) also lands. Failure message points to the `poll_interval` fallback |
| 2 boots on empty files / missing files | `up --wait` with the §6.1 files → healthy, `version_text` = `e3b0…b855`. Missing files: Envoy run directly without the launcher, `RESULT item2-missing-files` |
| 3 `version_text` in `format=json` | `RESULT item3-version_text-in-json` (present, or fall back to text) |
| 4 `prefix_rewrite` + `path_separated_prefix`; `regex_rewrite` | `/api/echo` → upstream path `/v1/echo`; `/api` → `/v1`; `/apiv2/echo` → local 404; `/root/v1/echo` → `/v1/echo` |
| 5 `max_headers_count`, `suppress_envoy_headers`, `content_type`, stdout logger, `req_without_query` | 101 headers → 431; Envoy-added `x-envoy-*` seen upstream (`RESULT`); local reply `Content-Type: application/json`; JSON access log on stdout; `?secret=` absent from the log |
| 6 external `x-envoy-*` no effect even without early removal | Second Envoy with a bootstrap minus `early_header_mutation_extensions`: `x-envoy-upstream-rq-timeout-ms: 1` on `/api/delay/300` still gives 200 |
| 7 invalid RDS/CDS are rejections | `rds-invalid-regex.json` and `cds-invalid-cluster.json`: `update_rejected` +1, `version_text` unchanged, route still 200, Envoy not exited |
| 8 `strip_matching_host_port` with 127.0.0.1:8080→8080 | vhost listing only `strip.gateway.ci.localhost`; `Host: …:8080` → 200, `Host: …:9999` → 404 |
| also | `Host: localhost` / `127.0.0.1` → generic JSON 404 with `server: apishield`; `%2F` `%2f` `%5C` → 400; `/api/x/../echo` and `//api//echo` normalized; client `x-apishield-*` / `x-envoy-*` absent upstream, `x-request-id` regenerated; underscore header → 400; >32 KiB headers → 431; round robin hits rest-a and rest-b; GraphQL POST; webhook sha256 byte-exact; socket dir `65532 0755`, socket `0666`, reachable as uid 1000; `server_info` node id/cluster from env; config_dump `version_info` and cluster names; restart reuses the socket path and reloads from disk |

### 5.4 Full stack (after the lead integrates §4; the CI Compose project)
```bash
docker compose -p apishield-ci up -d --build --wait
# Envoy not on db/cache/frontend:
docker inspect -f '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$(docker compose -p apishield-ci ps -q envoy)"
# horizon (uid 1000) reaches the admin socket and sees our versions:
docker compose -p apishield-ci exec -T horizon curl -sS --max-time 2 --unix-socket /var/run/apishield/envoy-admin.sock http://envoy/server_info
docker compose -p apishield-ci exec -T horizon curl -sS --max-time 2 --unix-socket /var/run/apishield/envoy-admin.sock \
  -G --data-urlencode 'filter=^(cluster_manager\.cds|http\.apishield_http\.rds\.apishield_routes)\.version_text$' http://envoy/stats
# Nothing else mounts the volumes:
for s in $(docker compose -p apishield-ci ps -q); do docker inspect -f '{{.Name}} {{range .Mounts}}{{.Name}} {{end}}' "$s"; done | grep -E 'envoy-(config|admin)'
# Unknown host never reaches an upstream:
curl -sS -o /dev/null -w '%{http_code}\n' -H 'Host: localhost' http://127.0.0.1:8080/   # 404
# CFG-17 and friends (backend-owned tests, in-process in horizon):
docker compose -p apishield-ci exec -T horizon php artisan test --group=gateway
```
The horizon image has `curl` only if the backend Dockerfile installs it; otherwise use
`php -r` with `CURLOPT_UNIX_SOCKET_PATH`.

## 6. Envoy v1.40.2 doc URLs for fields not already cited in GATEWAY_CONTRACT §12

- CLI `--service-node`, `--service-cluster`, `--log-level`, `--mode validate` (override of bootstrap `node`): https://www.envoyproxy.io/docs/envoy/v1.40.2/operations/cli
- `PathConfigSource` (`path` must exist at load time; watches moves; `poll_interval` excludes `watched_directory`): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/core/v3/config_source.proto
- `DownstreamConnectionsConfig.max_active_downstream_connections`, extension `envoy.resource_monitors.global_downstream_max_connections`: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/resource_monitors/downstream_connections/v3/downstream_connections.proto
- `Listener.per_connection_buffer_limit_bytes` **[CI]**: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/listener/v3/listener.proto
- `HttpProtocolOptions.idle_timeout`, `max_headers_count`, `headers_with_underscores_action` **[CI]**: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/core/v3/protocol.proto
- `StdoutAccessLog` **[CI]**: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/access_loggers/stream/v3/stream.proto
- Edge-proxy hardening reference: https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/best_practices/edge

## 7. Risks and unknowns

- **Copy-up ownership** of `envoy-admin` and `nocopy` behaviour: asserted by the smoke test; fallback in §2.
- Distroless layout (`/usr/local/bin/envoy` path, `/var/run` → `/run` symlink handling in `COPY`) is **[CI]**. The smoke test's first `docker run --entrypoint /usr/local/bin/envoy` fails fast if the path is wrong.
- `envoy --mode validate` may not load the dynamic files. It checks the bootstrap only; the boot test covers the rest.
- With `suppress_envoy_headers`, the router may still add `x-envoy-original-path` on rewrites, and the access-log `path` may show the rewritten path. The smoke test prints both as `RESULT` lines rather than guessing.
- Compose builds `apishield/upstream:local` from four services; if the installed Compose builds it four times, put `build:` on one service only.

---

## 8. Phase 3: policy service, Redis ACL, jwt.json (GATEWAY_CONTRACT §13, ADR-0016)

### 8.1 What exists

| Path | What |
|---|---|
| `gateway/policy/` | Go ext_authz server (module `apishield.local/policy`), §13.5–§13.10; unit tests with `go test -race` |
| `infrastructure/docker/policy/Dockerfile` | `runtime` target: scratch, `/usr/local/bin/apishield-policy`, `USER 65532:65532`, `/var/run/apishield-policy` owned 65532 (copy-up seeds the volume). `redistest` target: the `redisintegration` test binary (CI only) |
| `gateway/envoy/bootstrap.json` | §13.2 `http_filters`: rbac, cors, jwt_authn (ECDS from `jwt.json`), ext_authz, router; static cluster `apishield_policy` (pipe, HTTP/2) |
| `gateway/envoy/empty/jwt.json` | §13.3 empty file, byte-exact (sha256 `ccf76d1b…9273`) |
| `infrastructure/docker/envoy/launcher` | Waits for **three** files: `cds.json`, `rds.json`, `jwt.json` |
| `gateway/envoy/ci/smoke-p3.sh`, `p3lib.py`, `p3load.py`, `fixtures/p3-example-fragment.json` | Phase 3 smoke checks (sourced by `smoke.sh`) |

`gateway-init` (`php artisan gateway:sync-files`) must also seed `jwt.json` (LKG or the §13.3
empty file) before Envoy starts; otherwise the launcher waits and Envoy never becomes ready.

### 8.2 Redis ACL line (`.secrets/redis.acl`)

Exactly one line, appended by `scripts/setup-secrets.sh`:

```
user apishield_policy on #<sha256 hex of REDIS_POLICY_PASSWORD> resetkeys %R~apikey:* ~rl:* resetchannels -@all +get +eval +evalsha +incr +pexpire +pttl +ping +hello +client|setinfo
```

In the script, next to the existing lines (same `sha` helper):

```bash
  set_var REDIS_POLICY_PASSWORD "$(rand)"
  # …
user apishield_policy on #$(sha "$REDIS_POLICY_PASSWORD") resetkeys %R~apikey:* ~rl:* resetchannels -@all +get +eval +evalsha +incr +pexpire +pttl +ping +hello +client|setinfo
```

`+hello +client|setinfo` cover go-redis v9's connection handshake. Keep them: the contract
line is what PS-08 proves in CI (allowed commands work, everything else gets NOPERM). CI
also ran a user without them (`apishield_policy_min`); go-redis v9.24.1 still worked
(`RESULT ps08-hello-setinfo: … NOT needed`), so they are not strictly required. The existing `.secrets/redis.acl` is never overwritten by
the script, so an existing install needs the line added by hand and Redis restarted
(`ACL LOAD` also works).

**Pepper format.** `setup-secrets.sh` currently generates `APISHIELD_API_KEY_PEPPER` with
`openssl rand -base64 32`. §13.5.2 requires **64 lowercase hex characters**
(`openssl rand -hex 32`); the policy service refuses to start otherwise (PS-07, proven in
CI). The backend must use the same bytes (hex-decoded) for the HMAC.

### 8.3 Compose additions

```yaml
  policy:
    image: apishield/policy:local
    pull_policy: build
    build:
      context: ./gateway/policy
      dockerfile: ../../infrastructure/docker/policy/Dockerfile
      target: runtime
    restart: unless-stopped
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    read_only: true
    environment:
      APISHIELD_API_KEY_PEPPER: ${APISHIELD_API_KEY_PEPPER:?run make setup}
      APISHIELD_POLICY_REDIS_ADDR: redis:6379
      APISHIELD_POLICY_REDIS_USERNAME: apishield_policy
      APISHIELD_POLICY_REDIS_PASSWORD: ${REDIS_POLICY_PASSWORD:?run make setup}
      APISHIELD_POLICY_LOG_LEVEL: ${APISHIELD_POLICY_LOG_LEVEL:-info}
      # Defaults: APISHIELD_POLICY_SOCKET=/var/run/apishield-policy/policy.sock,
      # APISHIELD_POLICY_REDIS_TIMEOUT_MS=100, APISHIELD_POLICY_REDIS_POOL_SIZE=64
    networks: [cache]          # Redis only; no TCP listener (PS-03)
    volumes:
      - type: volume
        source: policy-socket
        target: /var/run/apishield-policy   # rw; first mount copies up 65532:65532 0755
    stop_grace_period: 10s
    depends_on:
      redis:
        condition: service_healthy
    healthcheck:
      <<: *healthcheck-defaults
      test: ["CMD", "/usr/local/bin/apishield-policy", "healthcheck"]
```

Envoy: add one volume (and **no** `depends_on: policy`, OUT-PS-03: Envoy must start and serve
public routes while the policy service is down):

```yaml
  envoy:
    volumes:
      # … existing envoy-config and envoy-admin mounts …
      - type: volume
        source: policy-socket
        target: /var/run/apishield-policy
        read_only: true
        volume:
          nocopy: true
```

```yaml
volumes:
  policy-socket: {}               # rw: policy. ro: envoy. Nobody else.
```

Start `policy` before `envoy` the first time (or let `depends_on` on redis order it), so the
copy-up from the policy image sets the directory owner; Envoy's mount is `nocopy`.

`.env.example`: add `REDIS_POLICY_PASSWORD=` and `APISHIELD_POLICY_LOG_LEVEL=info`.

### 8.4 CI commands

- `go` job matrix: `gateway/policy` added (gofmt, `go vet`, `go test -race -count=1 ./...`).
- `gateway-smoke`: unchanged command, `gateway/envoy/ci/smoke.sh`. It now generates the
  pepper, the Redis passwords and the ACL file at runtime (nothing committed), builds
  `apishield/policy:local` and `apishield/policy-redistest:local`, and runs
  `smoke-p3.sh` after the Phase 2 checks. Phase 3 `PASS`/`RESULT` lines follow the
  `#### Phase 3` banner in the job log.
- Real-Redis tests (RL-U-02, PS-08) run inside the smoke job:
  `docker run --rm --network apishield-gwsmoke_cache -e APISHIELD_TEST_REDIS_ADDR=redis:6379 … apishield/policy-redistest:local -test.v`.

## 9. Phase 4: telemetry receiver, ALS, observability (GATEWAY_CONTRACT §14, ADR-0017)

### 9.1 What exists

| Path | What |
|---|---|
| `gateway/telemetry/` | Go ALS receiver (module `apishield.local/telemetry`): `StreamAccessLogs` on `als.sock`, §14.6 mapping, bounded queue, one transaction per batch (COPY + `metric_aggregates` upserts + `telemetry_ingestion_stats`), `GET /telemetry/metrics` on `metrics.sock`, `healthcheck` subcommand. Unit tests (`go test -race`) and `pg_integration_test.go` (build tag `pgintegration`) |
| `gateway/telemetry/testdata/` | `schema.sql` (DOMAIN_MODEL §7 tables + minimal `routes`/`users`/`api_keys`/`audit_logs` stand-ins, CI only), `role-cluster.sql` + `role-db.sql` (exactly the §14.9 SQL) |
| `infrastructure/docker/telemetry/Dockerfile` | `runtime` target: scratch, `/usr/local/bin/apishield-telemetry`, `USER 65532:65532`, `/var/run/apishield-telemetry` owned 65532 (copy-up). `pgtest` target: the `pgintegration` test binary (CI only) |
| `gateway/policy/response.go` | §14.13: `CheckResponse.dynamic_metadata = {"consumer_id": …}` on an `api_key` allow only |
| `gateway/envoy/bootstrap.json` | §14.2: request-id settings, `set_filter_state` client-path capture (9.5 item 7), `http_grpc` access log (the stdout logger is gone), static clusters `apishield_telemetry` / `apishield_admin` / `apishield_telemetry_metrics`, listener `apishield_observability` on `172.30.9.2:9902` |
| `infrastructure/docker/observability/` | `prometheus.yml`, Grafana provisioning (datasource `apishield-prometheus`, dashboard `apishield-gateway`) |
| `gateway/envoy/ci/smoke-p4.sh`, `p4lib.py`; `compose.smoke.yaml` (+ telemetry, postgres, smoke-db-init, obs-client, client-up, profile `observability`) | §14.14 checks 1–21, sourced by `smoke.sh` after Phase 3 |

**Land together.** The new bootstrap binds `172.30.9.2:9902`. Envoy refuses to start when that
address is not one of its own, so `compose.yaml` must give Envoy the `observability` network
with that fixed address (9.3) **in the same change** that brings this bootstrap to `main`.
`compose.ci.yaml` does not override Envoy's networks today, so it needs no change for this.
`docker run` variants of the bootstrap (smoke only) drop that listener (`bootstrap-noobs.json`).

### 9.2 `scripts/db/ensure-telemetry-role.sh` (lead-owned; this is the exact content)

Run by `telemetry-db-init` on every `up`, after `migrate`. Passwords come from the
environment through `\getenv`, never argv. `testdata/role-cluster.sql` and `role-db.sql`
contain the same statements and are what CI runs (smoke-db-init and TEL-14/TEL-19).

```bash
#!/usr/bin/env bash
# GATEWAY_CONTRACT §14.9: apishield_telemetry role and grants. Idempotent; resyncs the
# password from DB_TELEMETRY_PASSWORD. Run as the Postgres superuser (PGHOST/PGUSER/PGPASSWORD).
set -euo pipefail
: "${DB_TELEMETRY_PASSWORD:?DB_TELEMETRY_PASSWORD is required}"
: "${APISHIELD_DB:?APISHIELD_DB is required}"

psql -X -q -v ON_ERROR_STOP=1 -d postgres -f - <<'SQL'
\getenv telpw DB_TELEMETRY_PASSWORD
\getenv db APISHIELD_DB
SELECT format('CREATE ROLE apishield_telemetry LOGIN PASSWORD %L', :'telpw')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'apishield_telemetry') \gexec
ALTER ROLE apishield_telemetry WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT
  NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 8 PASSWORD :'telpw';
ALTER ROLE apishield_telemetry SET statement_timeout = '5s';
ALTER ROLE apishield_telemetry SET search_path = public;
GRANT CONNECT ON DATABASE :"db" TO apishield_telemetry;
SQL

psql -X -q -v ON_ERROR_STOP=1 --single-transaction -d "$APISHIELD_DB" -f - <<'SQL'
GRANT USAGE ON SCHEMA public TO apishield_telemetry;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM apishield_telemetry;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM apishield_telemetry;
GRANT INSERT ON request_logs TO apishield_telemetry;
GRANT SELECT, INSERT, UPDATE ON metric_aggregates, telemetry_ingestion_stats TO apishield_telemetry;
GRANT SELECT (id, environment_id, organization_id) ON routes TO apishield_telemetry;
SQL
echo "apishield_telemetry role and grants applied"
```

`--single-transaction` only applies together with `-c`/`-f`, hence `-f -` (stdin). The script is
mounted read-only and run with `bash`, so it does not need the executable bit.

`scripts/setup-secrets.sh` (same `set_var` pattern as `REDIS_POLICY_PASSWORD`, also for
existing `.env` files):

```bash
  set_var DB_TELEMETRY_PASSWORD "$(openssl rand -hex 24)"
  set_var GRAFANA_ADMIN_PASSWORD "$(openssl rand -hex 24)"
```

`.env.example`: `DB_TELEMETRY_PASSWORD=`, `GRAFANA_ADMIN_PASSWORD=`, `GRAFANA_PORT=3001`,
`APISHIELD_TELEMETRY_LOG_LEVEL=info`.

### 9.3 Compose additions (`compose.yaml`)

The §14.11 blocks, unchanged except for comments. Envoy's `networks` must become the map form
(the list form cannot carry `ipv4_address`).

```yaml
  telemetry:
    image: apishield/telemetry:local
    pull_policy: build
    build:
      context: ./gateway/telemetry
      dockerfile: ../../infrastructure/docker/telemetry/Dockerfile
      target: runtime
    restart: unless-stopped
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    read_only: true
    mem_limit: 256m
    environment:
      APISHIELD_TELEMETRY_DB_NAME: ${APISHIELD_DB:-apishield}
      APISHIELD_TELEMETRY_DB_PASSWORD: ${DB_TELEMETRY_PASSWORD:?run make setup}
      APISHIELD_TELEMETRY_LOG_LEVEL: ${APISHIELD_TELEMETRY_LOG_LEVEL:-info}
      # Defaults (§14.10.1): DB_HOST=postgres, DB_PORT=5432, DB_USER=apishield_telemetry,
      # QUEUE_CAPACITY=10000, BATCH_MAX_ENTRIES=1000, BATCH_MAX_WAIT_MS=1000, DB_RETRIES=3,
      # ROUTE_CACHE_SIZE=10000, EXPECTED_LOG_NAME=apishield_http, sockets under
      # /var/run/apishield-telemetry/.
    networks: [db]                # Postgres only; Envoy reaches it through the socket
    volumes:
      - type: volume
        source: telemetry-socket
        target: /var/run/apishield-telemetry   # first mount copies up 65532:65532 0755
    stop_grace_period: 10s
    depends_on:
      postgres:
        condition: service_healthy
      telemetry-db-init:
        condition: service_completed_successfully
    healthcheck:
      <<: *healthcheck-defaults
      test: ["CMD", "/usr/local/bin/apishield-telemetry", "healthcheck"]

  telemetry-db-init:
    image: postgres:18.7-trixie
    restart: "no"
    command: ["bash", "/scripts/ensure-telemetry-role.sh"]
    environment:
      PGHOST: postgres
      PGUSER: ${POSTGRES_USER:-postgres}
      PGPASSWORD: ${POSTGRES_PASSWORD:?run make setup}
      APISHIELD_DB: ${APISHIELD_DB:-apishield}
      DB_TELEMETRY_PASSWORD: ${DB_TELEMETRY_PASSWORD:?run make setup}
    volumes:
      - ./scripts/db:/scripts:ro
    networks: [db]
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    read_only: true
    tmpfs: [/tmp]
    depends_on:
      migrate:
        condition: service_completed_successfully

  envoy:
    # … everything else unchanged …
    networks:                     # replaces `networks: [edge, upstreams]`
      edge: {}
      upstreams: {}
      observability:
        ipv4_address: 172.30.9.2  # §14.2.4: the bootstrap binds 172.30.9.2:9902
    volumes:
      # … existing envoy-config, envoy-admin, policy-socket mounts …
      - type: volume
        source: telemetry-socket
        target: /var/run/apishield-telemetry
        read_only: true
        volume:
          nocopy: true
    # still no depends_on telemetry (traffic never waits for telemetry)

  prometheus:
    profiles: [observability]
    image: prom/prometheus:v3.16.0-distroless
    restart: unless-stopped
    command: ["--config.file=/etc/prometheus/prometheus.yml", "--storage.tsdb.path=/prometheus",
              "--storage.tsdb.retention.time=7d", "--web.listen-address=0.0.0.0:9090"]
    volumes:
      - ./infrastructure/docker/observability/prometheus.yml:/etc/prometheus/prometheus.yml:ro
      - prometheus-data:/prometheus
    networks: [observability]     # no published port
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    read_only: true

  grafana:
    profiles: [observability]
    image: grafana/grafana:13.2.7
    restart: unless-stopped
    environment:
      GF_SECURITY_ADMIN_PASSWORD: ${GRAFANA_ADMIN_PASSWORD:?run make setup}
      GF_AUTH_ANONYMOUS_ENABLED: "false"
      GF_ANALYTICS_REPORTING_ENABLED: "false"
      GF_ANALYTICS_CHECK_FOR_UPDATES: "false"
      GF_ANALYTICS_CHECK_FOR_PLUGIN_UPDATES: "false"
      GF_USERS_ALLOW_SIGN_UP: "false"
      # Add `GF_LOG_MODE: console` only if the smoke prints
      # "RESULT p4-ci-8-grafana-read-only: … ONLY with GF_LOG_MODE=console".
    volumes:
      - ./infrastructure/docker/observability/grafana/provisioning:/etc/grafana/provisioning:ro
      - grafana-data:/var/lib/grafana
    networks: [observability, observability-ui]
    ports:
      - "${APISHIELD_BIND_ADDRESS:-127.0.0.1}:${GRAFANA_PORT:-3001}:3000"
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    read_only: true
    tmpfs: [/tmp]
    depends_on:
      prometheus:
        condition: service_started

networks:                         # additions
  observability:
    internal: true
    ipam:
      config:
        - subnet: 172.30.9.0/24
  observability-ui: {}            # non-internal: needed only to publish Grafana on loopback

volumes:                          # additions
  telemetry-socket: {}            # rw: telemetry. ro: envoy. Nobody else.
  prometheus-data: {}
  grafana-data: {}
```

Envoy's mount is `nocopy`, so the copy-up from the telemetry image sets the directory owner
whichever container mounts first (same technique as `policy-socket`, proven in Phase 3).

### 9.4 CI additions (`.github/workflows/ci.yml`)

```yaml
  go:
    strategy:
      matrix:
        module: [examples/upstream, infrastructure/docker/probe, infrastructure/docker/envoy/launcher, gateway/policy, gateway/telemetry]
    steps:
      # … existing gofmt, go vet, go test (race), static linux build …
      - name: govulncheck
        if: matrix.module == 'gateway/telemetry' || matrix.module == 'gateway/policy'
        run: go run golang.org/x/vuln/cmd/govulncheck@v1.10.0 ./...

  gateway-smoke:
    timeout-minutes: 40           # was 20: Phase 4 adds ~31k requests, a 15 s Postgres pause,
                                  # the pgtest image and the observability profile images
    steps:
      # checkout unchanged
      - name: Envoy contract checks (GATEWAY_CONTRACT §12, §13, §14)
        run: gateway/envoy/ci/smoke.sh
```

`smoke.sh` already sources `smoke-p4.sh`; nothing else changes in the job. Phase 4 lines follow
the `#### Phase 4` banner; the eight §14.15 [CI] items print as `RESULT p4-ci-1-…` to
`RESULT p4-ci-8-…`. govulncheck v1.10.0 is the latest `golang.org/x/vuln` on the Go module
proxy (published 2026-11-17); add it to VERSIONS.md if you keep the pin.

Full-stack step (after 9.3 lands and the backend migration creates the §7 tables; add it to the
`stack` job after "Build and start the stack"). It proves the parts of §14.14 that depend on
the real Compose wiring rather than on the smoke stack:

```yaml
      - name: Phase 4 telemetry (full stack)
        run: |
          set -a; source .env; set +a
          P=${COMPOSE_PROJECT_NAME:-apishield}
          ./scripts/wait-healthy.sh 120
          # check 3: only envoy (ro) and telemetry (rw) mount telemetry-socket
          for c in $(docker compose ps -aq); do
            docker inspect -f '{{.Name}} {{range .Mounts}}{{if eq .Name "'"$P"'_telemetry-socket"}}rw={{.RW}}{{end}}{{end}}' "$c"
          done | grep 'rw=' | sort > /tmp/m
          cat /tmp/m
          test "$(cat /tmp/m)" = "/$P-envoy-1 rw=false"$'\n'"/$P-telemetry-1 rw=true"
          # check 2: telemetry only on db
          test "$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$(docker compose ps -q telemetry)")" = "${P}_db "
          # TEL-11 on a seeded route: exactly one row whose request_id is the response header
          rid=$(curl -sS -D - -o /dev/null -H 'Host: dev.storefront.acme.localhost' http://127.0.0.1:8080/v1/items \
                | awk -F': ' 'tolower($1)=="x-request-id"{print $2}' | tr -d '\r')
          for i in $(seq 1 40); do
            n=$(docker compose exec -T postgres psql -U "${POSTGRES_USER:-postgres}" -d "$APISHIELD_DB" -At \
                -c "SELECT count(*) FROM request_logs WHERE request_id = '$rid'")
            [ "$n" = 1 ] && break; sleep 0.25
          done
          test "$n" = 1
          # check 19: only the two read-only paths on 172.30.9.2:9902, from the observability network
          o() { docker run --rm --network "${P}_observability" golang:1.27.4-trixie \
                curl -sS -o /dev/null -w '%{http_code}' --max-time 5 "$@" || true; }
          test "$(o http://172.30.9.2:9902/stats/prometheus)" = 200
          test "$(o http://172.30.9.2:9902/telemetry/metrics)" = 200
          test "$(o -X POST http://172.30.9.2:9902/quitquitquit)" = 404
          test "$(o http://172.30.9.2:9902/config_dump)" = 404
          # TEL-14: the role created by telemetry-db-init cannot read users (SQLSTATE 42501)
          docker compose exec -T -e PGPASSWORD="$DB_TELEMETRY_PASSWORD" postgres \
            psql -h 127.0.0.1 -U apishield_telemetry -d "$APISHIELD_DB" -v VERBOSITY=verbose \
            -c 'SELECT 1 FROM users LIMIT 1' > /tmp/tel14 2>&1 && exit 1
          grep -q 42501 /tmp/tel14
```

### 9.5 Deviations and notes for the architect

1. **Probe subcommand.** §14.14 check 2 names `apishield-probe tcp-listeners --expect 0`. The
   probe lives in `infrastructure/docker/probe/` (not mine), so the smoke reads
   `/proc/net/{tcp,tcp6,udp,udp6}` and the receiver's own fds from a helper container in the
   telemetry netns, exactly like the Phase 3 PS-03 check. Same assertion, no new binary.
2. **`prometheus.yml`** adds `fallback_scrape_protocol: PrometheusText0.0.4` to both jobs.
   Prometheus 3 fails a scrape whose Content-Type it cannot map; the fallback only applies then.
   Smoke check 20 asserts both targets are `up`.
3. **Stats on an unknown COMMIT outcome.** When COMMIT fails (`commit_unknown`), the batch's
   stats delta is carried into the next transaction. If that COMMIT had in fact succeeded, the
   carried counters are written twice (stats only, never `request_logs` rows). The contract does
   not say which way to err; under-reporting loss seemed worse.
4. **Smoke stack Postgres** is not hardened (tmpfs data, root entrypoint): it is CI-only, like
   `smoke-init`. `smoke-db-init` is hardened and runs exactly the §14.9 SQL.
5. **Grafana `read_only`** is [CI] item 8: the smoke first runs the §14.11 block as written and,
   only if `/login` never answers, retries with `GF_LOG_MODE=console`, printing which one worked.
6. **Checks 4–18 run in the stand-alone smoke stack**, not only in the CI stack job: the smoke
   publishes its own environment P4 and inserts its `routes` rows (no backend needed). The
   full-stack step in 9.4 adds the Compose-wiring checks.
7. **Client path (CI run 47627506488, check 10).** With `suppress_envoy_headers: true` the router
   never sets `x-envoy-original-path` (v1.40.2 `router.cc`: `finalizeRequestHeaders(…,
   !config_->suppress_envoy_headers_)`), so ALS `original_path` is empty and `path` is the
   rewritten `:path`. The bootstrap now captures the client path before the router:
   - first HTTP filter `envoy.filters.http.set_filter_state`, `on_request_headers`:
     `object_key: apishield.client_path`, `factory_key: envoy.string`,
     `format_string.text_format_source.inline_string: "%PATH(NQ:PATH)%"`,
     `omit_empty_values: true`, `skip_if_empty: true`, `shared_with_upstream: NONE`;
   - `common_config.filter_state_objects_to_log: ["apishield.client_path"]`.
   Filter state is never turned into a header, so nothing new reaches the upstream and no
   Phase 2/3 reserved-header check changes. `envoy.string` is `Router::StringAccessorImpl`, whose
   `serializeAsProto()` is a `google.protobuf.StringValue`; the gRPC logger packs it into
   `AccessLogCommon.filter_state_objects["apishield.client_path"]` as an `Any`
   (`grpc_access_log_utils.cc`, `extractFilterStateData`). The receiver uses that value, then
   `original_path`, then `path`; it still cuts at `?` first. Because the value is captured without
   the query, `has_query` comes from the logged `:path` (a rewrite keeps the query). At Envoy
   `debug` log level, set_filter_state logs "Created the filter state … from value '<path>'"
   (path only, never the query); the stack runs at `info`.
8. **TEL-05 (go job).** grpc-go v1.85.0 `serverStream.RecvMsg` writes status `Internal` itself
   when the codec rejects invalid UTF-8, before the handler sees the error. The handler still
   counts `messages_rejected` and logs `stream_rejected` (`undecodable_message`), but the
   client sees `Internal`, not `InvalidArgument`. The unit test now asserts exactly that.

## 10. Phase 5: hardening (request-body cap, request timeouts, no `x-envoy-*` upstream)

### 10.1 What changed (all in `gateway/envoy/bootstrap.json`, listener `apishield_http`)

| Change | Where | Why |
|---|---|---|
| `apishield.request_body_cap`: an `envoy.filters.http.rbac` instance (2nd HTTP filter, after `set_filter_state`) with one DENY policy `request_body_over_cap`: principal `header content-length range_match [10485761, 2^63-1)`; `rules_stat_prefix: body_cap.` | `http_filters[1]` | PRD §10 "reject oversized requests" for bodies that declare their size: rejected at the headers, before auth, before any body byte is read or forwarded |
| `local_reply_config.mappers[0]`: status 403 **and** request `content-length` in the same range → status 413 | HCM | RBAC always answers 403; the mapper turns exactly that deny into 413 (the body stays the generic `gateway_error` JSON, `%RESPONSE_CODE%` is the mapped code, and `stream_info` carries 413, so the access log and `request_logs` say 413) |
| `apishield.chunked_body_cap`: `ExtensionWithMatcher` wrapping `envoy.filters.http.buffer` (`max_request_bytes: 10485760`); `SkipFilter` when the request has a `content-length` header | `http_filters`, just before the router | Bodies without a declared size (HTTP/1.1 chunked) are buffered and rejected with 413 once they exceed the cap. Bodies with `Content-Length` skip it and keep streaming |
| `apishield.strip_envoy_headers`: `envoy.filters.http.header_mutation`, request `remove_on_match` prefix `x-envoy-` | just before the buffer filter | Removes Envoy's own `x-envoy-external-address` (and any other `x-envoy-*`) before the router forwards the request |
| `request_timeout: 120s` | HCM | A request (headers + body) must be fully received within 120 s of its first byte; disarmed when the request ends or the response starts |
| `common_http_protocol_options.max_stream_duration: 600s` | HCM | Backstop for the whole stream: ≥ `request_timeout` 120 s + the largest route timeout 300 s (`services.request_timeout_ms ≤ 300000`, DOMAIN_MODEL) + margin |
| `common_http_protocol_options.max_connection_duration: 3600s` + `http1_safe_max_connection_duration: true` | HCM | Keep-alive connections are recycled hourly; HTTP/1 connections are closed only after the next response, with `connection: close` (never mid-request) |
| `http_protocol_options.allow_chunked_length: false`, `stream_error_on_invalid_http_message: false` | HCM | Both are Envoy's defaults; written explicitly because THREAT_MODEL T-GW-05 relies on them |

Unchanged: `request_headers_timeout: 10s` (slow headers; now proven by smoke P5-10 / GW-DOS-02),
`stream_idle_timeout: 60s`, `per_connection_buffer_limit_bytes: 32768`, `max_request_headers_kb: 32`.

Final `apishield_http` filter order: `set_filter_state` → `apishield.request_body_cap` → `rbac`
→ `cors` → `jwt_authn` → `ext_authz` → `apishield.strip_envoy_headers` →
`apishield.chunked_body_cap` → `router`. The per-route keys the renderer writes
(`envoy.filters.http.rbac|cors|jwt_authn|ext_authz`) are unchanged; per-route config is looked
up by the filter's configured name (v1.40.2 `filter_manager.cc`,
`mostSpecificPerFilterConfig(filter_context_.config_name)`), so the renderer's
`envoy.filters.http.rbac` entries never reach `apishield.request_body_cap`.

### 10.2 Body-cap design and trade-offs (Envoy v1.40.2 source)

- **No HCM body limit exists.** The HCM has `max_request_headers_kb` only; the only body limit is
  the per-stream buffer limit, which matters only when a filter buffers.
- **Buffer filter semantics** (`source/extensions/filters/http/buffer/buffer_filter.cc`):
  `decodeHeaders` calls `setBufferLimit(max_request_bytes)` and stops iteration;
  `decodeData` returns `StopIterationAndBuffer` until end of stream, then adds `content-length`.
  The 413 comes from the filter manager (`filter_manager.cc`
  `ActiveStreamDecoderFilter::requestDataTooLarge` → `sendLocalReply(PayloadTooLarge)`,
  details `request_payload_too_large`, HCM counter `downstream_rq_too_large`). It does **not**
  look at `Content-Length`: alone, it would read 10 MiB of an oversized body before answering,
  and it would buffer every body, i.e. no streaming and up to 10 MiB per in-flight request.
- **Chosen design:** declared sizes are checked at the headers (RBAC `range_match` on
  `content-length`; the HTTP/1 codec already rejects invalid, conflicting or CL+TE framing, so the
  header is a single integer), and only bodies of unknown size are buffered. Webhooks and
  ordinary API clients send `Content-Length` and keep full streaming (smoke P5-03 proves the
  upstream answers before the client has finished sending).
- **Chunked cost:** a chunked request is held at the gateway until it ends (smoke P5-04), at most
  10 MiB, then forwarded with `content-length` (Envoy's HTTP/1 encoder strips
  `transfer-encoding`, `codec_impl.cc` `ASSERT(!headers.TransferEncoding())`). Worst-case memory
  is 10 MiB × concurrent chunked uploads; the existing limits that bound it are
  `request_timeout` 120 s, `stream_idle_timeout` 60 s and the 10,000-connection overload
  monitor. No heap-based overload action is configured (follow-up below).
- **Why 10 MiB (10,485,760 bytes):** 10× the demo upstreams' 1 MiB limit, so upstream-level
  413s stay observable (GW-FWD-06); equal to the commonly used API-gateway payload limit (AWS API
  Gateway REST: 10 MB); bounded enough that the chunked worst case stays a local-dev concern.
- **CORS:** a browser request whose `Content-Length` exceeds the cap gets a 413 without CORS
  headers (the cap runs before `cors`); the browser reports a CORS error. Acceptable: the request
  could not succeed anyway.

### 10.3 `x-envoy-external-address` (Phase 2 finding)

Cause (v1.40.2 `source/common/http/conn_manager_utility.cc`, `mutateRequestHeaders`): for an
*edge* request (`use_remote_address: true` and the peer is not internal; no address is internal
since we leave `internal_address_config` unset) the HCM sets
`x-envoy-external-address = final_remote_address` ("our first ingress point into the trusted
network"). This runs in the HCM, not the router, so `suppress_envoy_headers` (router only) does
not cover it. Content: with `xff_num_trusted_hops: 0`, the final remote address is the TCP peer,
which is also the last entry Envoy appends to `x-forwarded-for`. It therefore leaks nothing that
`x-forwarded-for` does not already carry; it is removed so that the documented reserved prefix
`x-envoy-` never reaches an upstream. No gateway component reads it (ext_authz `allowed_headers`
is `x-api-key`, `x-request-id`; rbac uses `remote_ip` from stream info). Upstreams that want the
client address use the **last** `x-forwarded-for` entry (smoke P5-08; earlier entries are
client-supplied).

### 10.4 New and changed smoke checks

`gateway/envoy/ci/smoke-p5.sh` (sourced after `smoke-p4.sh`, uses environment P4) and
`gateway/envoy/ci/p5lib.py` (raw-socket client, stdlib only):

| Check | Assertion |
|---|---|
| P5-01 | `Content-Length: 10485761`, no body sent → 413 `{gateway_error, 413, request_id}`, `x-request-id` = body id, no `x-upstream-instance`, one `request_logs` row (status 413, route `/webhooks`), `rbac.body_cap.denied` +1 |
| P5-02 | `Content-Length: 10485760` (= cap) → not answered at the headers (forwarded) |
| P5-03 | `Content-Length: 2 MiB`, 1.125 MiB sent, unfinished → 413 **from upstream-webhook** (streamed) |
| P5-04 | chunked 1.125 MiB unfinished → no answer in 3 s (buffered); chunked 2 MiB finished → upstream-webhook 413 |
| P5-05 | chunked 11 MiB → gateway 413 `gateway_error` with `x-request-id`, logged 413, `downstream_rq_too_large` +1; RESULT: bytes written when the 413 arrived |
| P5-06 | `Content-Length: 99999999999999999999` → 400/413/closed, never forwarded (RESULT records which) |
| P5-07 | 64 KiB webhook sha256-identical with `Content-Length` and chunked (GW-FWD-05 under the cap) |
| P5-08 | no `x-envoy-*` upstream; `x-forwarded-for` = `<client value>, <peer>` |
| P5-09 | `GET /v1/delay/5000` → 200 (request-phase limits do not cut slow responses) |
| P5-10 | GW-DOS-02: incomplete headers → 408 or close at ~10 s (`request_headers_timeout`) |
| P5-11 | chunked body dripped 1 byte / 10 s (under `stream_idle_timeout`) → 408 `gateway_error` at ~120 s, `downstream_rq_timeout` +1 |
| GW-SMUG-01/02/03/05 | CL+TE, conflicting CL, `xchunked`, `chunked, identity`, bad chunk size, NUL in a header → 400/501/closed, never an upstream answer; bare LF and obs-fold recorded (RESULT) |
| P5-12 | Envoy `/ready` and serving afterwards |

Changed: `smoke.sh` now **asserts** `reserved_header_names == []` upstream (was a RESULT line) and
its no-early-mutation variant also drops `apishield.strip_envoy_headers`; `smoke-p3.sh` asserts the
full reserved list (`['x-apishield-consumer-id']`, `['x-apishield-jwt-sub']`); `smoke-p4.sh`
check 10 no longer excepts `x-envoy-external-address`.

### 10.5 Compose / CI / renderer changes for the lead

- **Compose:** none. The Envoy image copies `bootstrap.json`, so the full stack and the smoke
  stack pick the change up on rebuild.
- **CI:** none required. The Phase 5 checks add about 2.5 minutes to `gateway-smoke` (the
  request-timeout probe runs ~120 s in the background); raising its `timeout-minutes` from 40 to
  45 is recommended for headroom.
- **Renderer (follow-up, not needed for the default):** a per-route body limit *below* the
  default can be rendered as `typed_per_filter_config["apishield.request_body_cap"]` =
  `RBACPerRoute` with the same DENY policy and a smaller `range_match.start` (and the mapper's
  range must then match, so a per-route limit also needs a second mapper keyed on the route, or
  the mapper keyed on `rbac_access_denied_matched_policy[...]` once Envoy can filter on response
  code details). Chunked bodies cannot get a per-route limit with this design: the buffer filter
  sits inside `ExtensionWithMatcher`, whose per-route config (`ExtensionWithMatcherPerRoute`)
  replaces only the matcher.

### 10.6 Follow-ups and risks

1. Worst-case memory from concurrent chunked uploads (10 MiB each). Mitigation if needed: an
   overload-manager heap monitor with `envoy.overload_actions.reset_high_memory_stream`, or a
   lower cap for unknown-length bodies.
2. A `Content-Length` request dripped slowly reaches the upstream (streaming); the demo upstream's
   own 30 s `ReadTimeout` ends it before the gateway's 120 s `request_timeout`, so P5-11 proves
   the gateway timer with a chunked (buffered) body only.
3. Whether Envoy answers 408 or just closes on `request_headers_timeout`, and how it treats a
   `Content-Length` beyond int64, bare LF and obs-fold, are recorded as RESULT lines (CI only).
