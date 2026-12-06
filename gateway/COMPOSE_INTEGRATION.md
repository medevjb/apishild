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
