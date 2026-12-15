# APIShield gateway contract (backend ↔ Envoy), Phases 2, 3 and 4

Status: **Phase 2 contract, locked before implementation.** The backend (renderer, reconciler,
heartbeat) and the gateway (Envoy bootstrap, Compose wiring) both build against this document.
If this document and code disagree, the code is wrong until this document is changed by the
architect. Related: [ADR-0008](adr/0008-config-delivery-and-reconciliation.md),
[ADR-0009](adr/0009-gateway-multi-tenancy.md), [ADR-0015](adr/0015-phase2-gateway-mechanics.md),
[DOMAIN_MODEL.md](DOMAIN_MODEL.md) §5, [openapi.yaml](openapi.yaml) (Configurations, Deployments,
Gateway nodes).

Envoy version: `envoyproxy/envoy:v1.40.2` ([VERSIONS.md](VERSIONS.md)). Field names marked
**[V]** were checked on 2026-12-05 against the v1.40.2 API docs (URLs in §12). Items marked
**[CI]** are not verified and must be confirmed by a gateway integration test before Phase 2
passes its gate. Do not "fix" a [CI] item by guessing. Write the test, then update this file.

Scope (Phase 2): HTTP/1.1 only, downstream and upstream. No auth policies, rate limits, health
checks or retries (Phase 3). One Envoy node.

Scope (Phase 3, **§13**, [ADR-0016](adr/0016-phase3-enforcement-mechanics.md)): API keys through
ext_authz and the Go policy service, JWT through `jwt_authn` (providers delivered by ECDS from a
third file, `jwt.json`), Redis fixed-window rate limits, IP (`rbac`) and CORS policies, health
checks and retries. §13 amends §1.2 (write ordering), §3 (bootstrap filters and the policy
cluster), §5 (renderer version 2), §7 (ECDS observation) and §8.3 (recovery). Where they differ,
§13 wins for Phase 3.

Scope (Phase 4, **§14**, [ADR-0017](adr/0017-phase4-telemetry-audit-import.md)): request logs and
metrics through Envoy's gRPC Access Log Service and the Go telemetry receiver, the request-id rule,
GraphQL and webhook passthrough, the optional observability listener, and a one-field policy-service
change. §14 amends §3 (access log, request id), §11 (heartbeat), §13.1 (volumes), §13.2 (static
clusters) and §13.7.4 (CheckResponse). There is no renderer change.

---

## 1. Processes, volumes, sockets

| Item | Value |
|---|---|
| Config volume | named volume `envoy-config`, mounted at `/var/lib/apishield/envoy-config` |
| Files | `/var/lib/apishield/envoy-config/cds.json`, `/var/lib/apishield/envoy-config/rds.json` |
| Writer | `horizon` container (queue worker running the reconciler), mount **rw** |
| Reader | `envoy` container, mount **ro**. No other service mounts this volume. |
| Admin socket volume | named volume `envoy-admin`, mounted at `/var/run/apishield` in `envoy` (rw, Envoy creates the socket) and `horizon` (rw, connect needs write permission on the socket) |
| Admin socket | `/var/run/apishield/envoy-admin.sock` |
| Envoy networks | `edge` (published listener) and `upstreams` only. Never `db`, `cache`, `frontend`. |
| Published port | host `127.0.0.1:8080` → container `0.0.0.0:8080` |

Nothing else (backend web container, dashboard, upstreams) mounts `envoy-config` or
`envoy-admin`. No service mounts `docker.sock` (OPS-04).

File ownership and modes: files are created by the horizon user with mode `0644`. The Envoy user
(uid 101 in the official image) only needs read. The socket mode is in §3.

### 1.1 Atomic write procedure (one file)
1. Build the full document bytes in memory (canonical JSON, §5).
2. Open `/var/lib/apishield/envoy-config/.<name>.tmp-<deployment_id>` with `O_CREAT|O_EXCL|O_WRONLY`, mode `0644`.
3. Write all bytes, then `fflush` and `fsync(fd)`, then close.
4. `rename(tmp, /var/lib/apishield/envoy-config/<name>)`. This is atomic on the same filesystem.
5. `fsync` the directory (open the directory read-only and fsync it). Where PHP cannot fsync a
   directory, record that as a known limitation in the reconciler code comment. It affects
   durability across a host crash, not atomicity.
6. Before step 2, verify the global lock is still owned (§8.1). If it is not owned, abort with no write.

Envoy watches the path for move events (inotify) **[V, ADR-0008]**. In-place edits are ignored,
so writes **must** use rename. Leftover `.*.tmp-*` files are deleted by the recovery routine (§8.3).

Whether inotify move events cross the container boundary on an OrbStack named volume is
**[CI]** (ADR-0008 spike). Fallback, if the test shows no reload: add `poll_interval` to both
`path_config_source` blocks. It is mutually exclusive with `watched_directory` **[V]**. Do not use both.

### 1.2 Write ordering (CDS before RDS when adding, RDS before CDS when removing)
Let `C_old` be the set of cluster names on disk (LKG), and `C_new` the set in the candidate.

| Case | Steps |
|---|---|
| `C_new ⊇ C_old` (pure add or no cluster change) | 1. write CDS(new) → observe CDS. 2. write RDS(new) → observe RDS. |
| `C_new ⊂ C_old` (pure removal) | 1. write RDS(new) → observe RDS. 2. write CDS(new) → observe CDS. |
| mixed (some added, some removed) | 1. write CDS(**union** of old and new clusters; for a name in both, the new definition) with `version_info = "t:" + composition_digest` → observe. 2. write RDS(new) → observe. 3. write CDS(new) → observe. |

Every step that changes nothing is skipped: if the CDS bytes would be identical to the file on
disk, do not write it. LKG restore (§7.3) is a transition from the candidate back to LKG and uses
the same table.

---

## 2. Gateway hostnames

`{environment.slug}.{project.slug}.{organization.slug}.localhost` (ADR-0015 §5). All slugs are
immutable DNS labels of at most 40 characters, so a hostname is at most 132 characters. It is
globally unique by construction: organization slugs are globally unique, project slugs are
unique per organization, and environment slugs are unique per project. A soft-deleted
environment cannot still be served, because deletion requires that it be unpublished
(DOMAIN_MODEL §5.8). So a re-created slug never duplicates a domain in RDS. Duplicate domains
would make Envoy reject the whole RDS update **[V]**.

Rendered `domains` per virtual host, sorted: `["<host>", "<host>:8080"]`. With
`strip_matching_host_port: true` the `:8080` entry is redundant but harmless. It stays so that
matching does not depend on the port-strip behaviour. That behaviour is **[CI]** (GW-HDR-05).

There is **no catch-all (`*`) virtual host.** A Host that matches no environment gets Envoy's
local 404 (rewritten by `local_reply_config`, §3). `localhost`, `127.0.0.1` and the dashboard
or API hosts therefore never reach an upstream (T-WEB-09, GW-HDR-06).

---

## 3. Static bootstrap (`gateway/envoy/bootstrap.yaml`, owned by the gateway engineer)

Requirements. The YAML below is normative for every field it lists. The gateway engineer may add
fields, but must not change these.

```yaml
node:
  id: apishield-gateway-1          # [V] Bootstrap.node.id; reported in gateway_nodes.node_id
  cluster: apishield-gateway       # [V]

admin:
  address:
    pipe:
      path: /var/run/apishield/envoy-admin.sock   # [V] core.v3.Pipe.path
      mode: 0666   # [V] Pipe.mode (uint32, file mode). Write it as decimal 438 in YAML if the
                   # parser does not take octal. Access is restricted by the volume, which is
                   # mounted only into envoy and horizon, not by the mode. 0660 with a shared
                   # gid is acceptable if platform sets one up.
  # No socket_address. No TCP admin listener exists (ADR-0015 §2).

dynamic_resources:
  cds_config:
    resource_api_version: V3
    path_config_source:
      path: /var/lib/apishield/envoy-config/cds.json        # [V] PathConfigSource.path

static_resources:
  listeners:
  - name: apishield_http
    address:
      socket_address: { address: 0.0.0.0, port_value: 8080 }
    filter_chains:
    - filters:
      - name: envoy.filters.network.http_connection_manager
        typed_config:
          "@type": type.googleapis.com/envoy.extensions.filters.network.http_connection_manager.v3.HttpConnectionManager
          stat_prefix: apishield_http                        # [V] required
          codec_type: HTTP1                                  # Phase 2: HTTP/1.1 only (GW-SMUG-06 = N/A)
          rds:
            route_config_name: apishield_routes              # [V]
            config_source:
              resource_api_version: V3
              path_config_source:
                path: /var/lib/apishield/envoy-config/rds.json
          # --- client address and request id ---
          use_remote_address: true                           # [V]
          xff_num_trusted_hops: 0                            # [V]
          # internal_address_config: leave unset. Since v1.33 no IP is trusted as internal by
          # default [V]. Do NOT add RFC1918 ranges: Docker peers are RFC1918, and trusting them
          # would make client requests "internal".
          generate_request_id: true                          # [V] default true, set explicitly
          preserve_external_request_id: false                # [V] client x-request-id replaced (GW-HDR-07)
          # --- path handling (T-GW-03) ---
          normalize_path: true                               # [V] BoolValue
          merge_slashes: true                                # [V]
          path_with_escaped_slashes_action: REJECT_REQUEST   # [V] enum; %2F %2f %5C %5c → 400
          strip_matching_host_port: true                     # [V]
          # --- limits (T-GW-05/06) ---
          max_request_headers_kb: 32                         # [V] default 60; oversize → 431
          request_headers_timeout: 10s                       # [V] slowloris (GW-DOS-02)
          stream_idle_timeout: 60s                           # [V]
          common_http_protocol_options:
            headers_with_underscores_action: REJECT_REQUEST  # [V via HCM docs example] (GW-HDR-09)
            max_headers_count: 100                           # [CI] field of core.v3.HttpProtocolOptions
          # --- response headers (T-GW-09) ---
          server_name: apishield                             # [V]
          server_header_transformation: OVERWRITE            # [V] enum OVERWRITE|APPEND_IF_ABSENT|PASS_THROUGH
          # --- strip reserved client headers before any filter (T-GW-01) ---
          early_header_mutation_extensions:                  # [V] runs before routing and all filters
          - name: envoy.http.early_header_mutation.header_mutation
            typed_config:
              "@type": type.googleapis.com/envoy.extensions.http.early_header_mutation.header_mutation.v3.HeaderMutation  # [V]
              mutations:                                     # [V] repeated mutation_rules.v3.HeaderMutation
              - remove_on_match:                             # [V] oneof remove|append|remove_on_match
                  key_matcher: { prefix: "x-apishield-", ignore_case: true }   # [V] RemoveOnMatch.key_matcher (StringMatcher)
              - remove_on_match:
                  key_matcher: { prefix: "x-envoy-", ignore_case: true }       # defence in depth for GW-HDR-03
          # --- generic local replies, no internal names (GW-LEAK-01) ---
          local_reply_config:                                # [V] mappers + body_format
            body_format:
              json_format:
                error:
                  code: gateway_error
                  status: "%RESPONSE_CODE%"
                  request_id: "%REQ(X-REQUEST-ID)%"
              content_type: application/json                 # [CI] SubstitutionFormatString.content_type
          # --- access log: stdout JSON (replaced in Phase 4 by gRPC ALS, §14.2.2) ---
          access_log:
          - name: envoy.access_loggers.stdout
            typed_config:
              "@type": type.googleapis.com/envoy.extensions.access_loggers.stream.v3.StdoutAccessLog   # [CI]
              log_format:
                json_format:
                  ts: "%START_TIME%"
                  request_id: "%REQ(X-REQUEST-ID)%"
                  authority: "%REQ(:AUTHORITY)%"
                  method: "%REQ(:METHOD)%"
                  path: "%REQ_WITHOUT_QUERY(X-ENVOY-ORIGINAL-PATH?:PATH)%"   # [CI] needs the formatter below; never log query strings
                  status: "%RESPONSE_CODE%"
                  flags: "%RESPONSE_FLAGS%"
                  duration_ms: "%DURATION%"
                  bytes_in: "%BYTES_RECEIVED%"
                  bytes_out: "%BYTES_SENT%"
                  route: "%ROUTE_NAME%"
                  cluster: "%UPSTREAM_CLUSTER%"
                formatters:
                - name: envoy.formatter.req_without_query
                  typed_config:
                    "@type": type.googleapis.com/envoy.extensions.formatter.req_without_query.v3.ReqWithoutQuery  # [CI]
          http_filters:
          - name: envoy.filters.http.router
            typed_config:
              "@type": type.googleapis.com/envoy.extensions.filters.http.router.v3.Router
              suppress_envoy_headers: true                   # [CI] (GW-HDR-03)
  clusters: []   # no static clusters; all clusters come from CDS
```

Rules:
- No listener comes from LDS. The listener is static.
- No header other than the reserved prefixes is removed in Phase 2. The reserved prefixes
  `x-apishield-` and `x-envoy-` are documented as reserved for upstream authors.
- Phase 3 adds filters **after** the early header mutation, so they never see client-supplied
  identity headers (T-GW-01).
- If Envoy does not start when `cds.json` or `rds.json` is missing (**[CI]**), the writer must
  create them first. In either case, `horizon` runs `php artisan gateway:sync-files` at
  container start (§8.3). Compose makes `envoy` depend on `horizon` being healthy, or on a
  one-shot `gateway-init` service that runs the same command. Platform chooses which.

---

## 4. Resource naming

| Envoy object | Name | Example |
|---|---|---|
| Cluster (one per service) | `svc_` + service UUID lower-case hex without hyphens (32 chars) | `svc_01938f4e1a007000800000000000b001` |
| Virtual host (one per environment) | `env_` + environment UUID hex | `env_01938f4e1a007000800000000000a001` |
| Route entry | `rt_` + route UUID hex | `rt_01938f4e1a007000800000000000c001` |
| Route configuration (single) | `apishield_routes` | |
| Listener (static) | `apishield_http` | |

User-chosen text (service and route names, descriptions) **never** appears in rendered Envoy
config. The only user-controlled values in a fragment are target `host`/`port`/`weight`,
timeouts, route `path`, `prefix_rewrite`, `methods` and `priority` (as order). Each one has a
strict grammar ([openapi.yaml](openapi.yaml) schemas `UpstreamTarget`, `RoutePath`). That
grammar is the defence against config injection (T-CFG-01, CFG-01).

---

## 5. Canonical serialization and digests

### 5.1 Canonical JSON
- UTF-8. Object keys sorted ascending by byte value at every level (`@type` sorts first). No
  whitespace outside strings. `/` is not escaped, and non-ASCII is not escaped as `\u` (PHP:
  `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, after a recursive `ksort(SORT_STRING)`).
  Output is byte-identical to Python's `json.dumps(o, sort_keys=True, separators=(',', ':'), ensure_ascii=False)` for these documents. CFG-04 golden tests compare the two.
- Integers only. No floats anywhere. Durations are strings, as proto3 JSON requires.
- Duration format from milliseconds: `ms % 1000 == 0` → `"{ms/1000}s"`, otherwise
  `"{floor(ms/1000)}.{ms%1000 zero-padded to 3}s"`. Examples: 2000 → `"2s"`, 1500 → `"1.500s"`,
  250 → `"0.250s"`.
- No empty JSON objects (`{}`) are emitted. Optional fields are omitted, not null, with one
  exception: `virtual_host` in a fragment (§5.2). Arrays may be empty.
- No timestamps, request IDs, user names or random values.
- Files on disk contain exactly the canonical bytes, with no trailing newline.

### 5.2 Environment fragment (stored in `configuration_versions.fragment`)
```json
{"clusters":[<Cluster>...], "virtual_host": <VirtualHost> | null}
```
- `clusters`: one per non-deleted service of the environment, sorted by `name`. Each includes `"@type"`.
- `virtual_host`: `null` iff the environment has no routes.
- An environment with neither services nor routes has the **empty fragment**
  `{"clusters":[],"virtual_host":null}`, digest
  `274c17c4ccae342d484f4e823249dd118b08f49b44c0dffff97a02d9805d5b1c`.

**Cluster** (exact keys):
```json
{"@type":"type.googleapis.com/envoy.config.cluster.v3.Cluster",
 "connect_timeout":"<dur(connect_timeout_ms)>",
 "dns_lookup_family":"V4_ONLY",
 "lb_policy":"ROUND_ROBIN",
 "load_assignment":{"cluster_name":"<name>","endpoints":[{"lb_endpoints":[
    {"endpoint":{"address":{"socket_address":{"address":"<host>","port_value":<port>}}},
     "load_balancing_weight":<weight>} ...sorted by (host, port)...]}]},
 "name":"svc_<hex>",
 "type":"STRICT_DNS"}
```
**VirtualHost**: `{"domains":[host, host+":8080"], "name":"env_<hex>", "routes":[<Route>...]}`.

**Route**:
- `match`:
  - `path_match = exact` → `{"path": P}`
  - `path_match = prefix` and `P == "/"` → `{"prefix": "/"}`
  - `path_match = prefix` otherwise → `{"path_separated_prefix": P}`. `/api` matches `/api`,
    `/api/` and `/api/x`, never `/apiv2` **[V]**. The value must not end in `/`, which is
    guaranteed by the grammar.
  - `methods != ["*"]` adds `"headers":[{"name":":method","string_match":M}]` **[V]**, where
    methods are sorted alphabetically (`DELETE, GET, HEAD, OPTIONS, PATCH, POST, PUT`). One
    method → `M = {"exact":"GET"}`. Several → `M = {"safe_regex":{"regex":"^(GET|POST)$"}}`.
    `methods == ["*"]` → no `headers` key.
  - `case_sensitive` is not emitted (default true **[V]**). Matching is case-sensitive in Phase 2.
- `name`: `rt_<hex>`.
- `route`: `{"cluster":"svc_<hex>","timeout":"<dur(service.request_timeout_ms)>"}` plus the rewrite:

| `path` | `prefix_rewrite` R | Rendered | Upstream path for `/p`, `/p/x` |
|---|---|---|---|
| any | null | none | unchanged |
| `/` | R ≠ `/` | `"prefix_rewrite": R + "/"` | `/x` → `R/x` |
| ≠ `/` | `/` | `"regex_rewrite":{"pattern":{"regex":"^" + re2_escape(P) + "/?"},"substitution":"/"}` **[CI]** | `/p` → `/`, `/p/x` → `/x` |
| ≠ `/` | R ≠ `/` | `"prefix_rewrite": R` | `/p` → `R`, `/p/x` → `R/x` |

`re2_escape` only has to escape `.`, because the path character set is `[A-Za-z0-9._~/-]`.
`prefix_rewrite == path` is rejected at validation (no-op). Whether `prefix_rewrite` is
honoured with `path_separated_prefix` is **[CI]** (GW-PATH-10). If it is not, the renderer
switches to `regex_rewrite` for every rewrite. That change bumps `renderer_version` and is a
contract amendment.

Route order inside a virtual host (total and deterministic):
1. `priority` descending;
2. `exact` before `prefix`;
3. longer `path` first (character length);
4. route `id` ascending (lower-case string compare, which for UUIDv7 means oldest first).

### 5.3 Snapshot digest
`snapshot_digest = lower_hex(sha256(canonical_bytes(fragment)))`, stored as
`configuration_versions.digest`. The reconciler recomputes it from the stored bytes before
every compose. A mismatch fails the deployment with reason `digest_mismatch` (CFG-15).

### 5.4 Composition and `version_info`
- **Included environments**: every non-deleted environment whose *current applied* version
  (DOMAIN_MODEL §5.6) has a non-empty fragment, plus the environment being deployed with its
  candidate fragment. If the candidate is the empty fragment, that environment is excluded.
- **Composition digest** = `lower_hex(sha256(concat over included envs sorted by environment_id
  (lower-case hyphenated UUID string) of "<environment_id>:<snapshot_digest>\n"))`.
  With no environments: `sha256("") = e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.
- `version_info` of **both** `cds.json` and `rds.json` = composition digest. The only exception
  is the transitional union CDS (§1.2), which uses `"t:" + composition digest`.
- `cds.json` = `{"resources":[all clusters of all included fragments, sorted by name],"version_info":V}`.
- `rds.json` = `{"resources":[{"@type":"type.googleapis.com/envoy.config.route.v3.RouteConfiguration","name":"apishield_routes","virtual_hosts":[all non-null virtual hosts, sorted by name]}],"version_info":V}`.
- `type_url` is not emitted. The file-based examples in the Envoy quick-start omit it **[V]**.
- `configuration_deployments.composition` stores the included `(environment_id, snapshot_digest)`
  list. It is internal and never serialized by the API. `composition_digest` is exposed.

---

## 6. Worked examples

### 6.1 Empty gateway (fresh install, nothing published)
`cds.json`:
```json
{"resources":[],"version_info":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}
```
`rds.json`:
```json
{"resources":[{"@type":"type.googleapis.com/envoy.config.route.v3.RouteConfiguration","name":"apishield_routes","virtual_hosts":[]}],"version_info":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}
```
Every request gets a 404 local reply. Envoy must boot with these files (**[CI]**, part of GW-ADM-03).

### 6.2 Two environments in two organizations
Input (spec level):

Environment A `01938f4e-1a00-7000-8000-00000000a001`, host `dev.payments.acme.localhost`:
- service `…b001`: connect 2000 ms, request 15000 ms, targets `upstream-rest:8080` w80 and `upstream-rest-canary:8080` w20.
- route `…c001`: methods `[POST, GET]`, prefix `/api/users`, priority 10, prefix_rewrite `/users` → service b001.
- route `…c002`: methods `["*"]`, exact `/health`, priority 0 → service b001.

Environment B `01938f4e-1a00-7000-8000-00000000a002`, host `staging.shop.globex.localhost`:
- service `…b002`: connect 1500 ms, request 30000 ms, target `upstream-graphql:4000` w100.
- route `…c003`: methods `[POST]`, prefix `/gql`, priority 0, prefix_rewrite `/` → service b002.

Fragment A, canonical bytes (digest `a3f77cb6180ab0d1fc19b77b7f2dc75df3eb2afdf8c6ca55bdfa927b8a31ea92`):
```
{"clusters":[{"@type":"type.googleapis.com/envoy.config.cluster.v3.Cluster","connect_timeout":"2s","dns_lookup_family":"V4_ONLY","lb_policy":"ROUND_ROBIN","load_assignment":{"cluster_name":"svc_01938f4e1a007000800000000000b001","endpoints":[{"lb_endpoints":[{"endpoint":{"address":{"socket_address":{"address":"upstream-rest","port_value":8080}}},"load_balancing_weight":80},{"endpoint":{"address":{"socket_address":{"address":"upstream-rest-canary","port_value":8080}}},"load_balancing_weight":20}]}]},"name":"svc_01938f4e1a007000800000000000b001","type":"STRICT_DNS"}],"virtual_host":{"domains":["dev.payments.acme.localhost","dev.payments.acme.localhost:8080"],"name":"env_01938f4e1a007000800000000000a001","routes":[{"match":{"headers":[{"name":":method","string_match":{"safe_regex":{"regex":"^(GET|POST)$"}}}],"path_separated_prefix":"/api/users"},"name":"rt_01938f4e1a007000800000000000c001","route":{"cluster":"svc_01938f4e1a007000800000000000b001","prefix_rewrite":"/users","timeout":"15s"}},{"match":{"path":"/health"},"name":"rt_01938f4e1a007000800000000000c002","route":{"cluster":"svc_01938f4e1a007000800000000000b001","timeout":"15s"}}]}}
```
Fragment B digest: `ede4045cc5238317ccb350fc84b4cdad5f64c9071274edb298bcd727d7ca339f`.

Composition input (two lines, each ending in `\n`):
```
01938f4e-1a00-7000-8000-00000000a001:a3f77cb6180ab0d1fc19b77b7f2dc75df3eb2afdf8c6ca55bdfa927b8a31ea92
01938f4e-1a00-7000-8000-00000000a002:ede4045cc5238317ccb350fc84b4cdad5f64c9071274edb298bcd727d7ca339f
```
Composition digest = `version_info` = `ed87c9f89dbe9a0ccbd134ade25887ff8973acedaa9fb3aa176d4d761d32ce09`.

`cds.json` (pretty-printed here for reading; on disk it is canonical compact, sha256 of the canonical bytes `333aeb453d7e53a8171868ee077fb842e755237980b89cdc9d83ac3a0e7c3f59`):
```json
{
  "resources": [
    {
      "@type": "type.googleapis.com/envoy.config.cluster.v3.Cluster",
      "connect_timeout": "2s",
      "dns_lookup_family": "V4_ONLY",
      "lb_policy": "ROUND_ROBIN",
      "load_assignment": {
        "cluster_name": "svc_01938f4e1a007000800000000000b001",
        "endpoints": [{ "lb_endpoints": [
          { "endpoint": { "address": { "socket_address": { "address": "upstream-rest", "port_value": 8080 } } }, "load_balancing_weight": 80 },
          { "endpoint": { "address": { "socket_address": { "address": "upstream-rest-canary", "port_value": 8080 } } }, "load_balancing_weight": 20 }
        ] }]
      },
      "name": "svc_01938f4e1a007000800000000000b001",
      "type": "STRICT_DNS"
    },
    {
      "@type": "type.googleapis.com/envoy.config.cluster.v3.Cluster",
      "connect_timeout": "1.500s",
      "dns_lookup_family": "V4_ONLY",
      "lb_policy": "ROUND_ROBIN",
      "load_assignment": {
        "cluster_name": "svc_01938f4e1a007000800000000000b002",
        "endpoints": [{ "lb_endpoints": [
          { "endpoint": { "address": { "socket_address": { "address": "upstream-graphql", "port_value": 4000 } } }, "load_balancing_weight": 100 }
        ] }]
      },
      "name": "svc_01938f4e1a007000800000000000b002",
      "type": "STRICT_DNS"
    }
  ],
  "version_info": "ed87c9f89dbe9a0ccbd134ade25887ff8973acedaa9fb3aa176d4d761d32ce09"
}
```
`rds.json`:
```json
{
  "resources": [{
    "@type": "type.googleapis.com/envoy.config.route.v3.RouteConfiguration",
    "name": "apishield_routes",
    "virtual_hosts": [
      {
        "domains": ["dev.payments.acme.localhost", "dev.payments.acme.localhost:8080"],
        "name": "env_01938f4e1a007000800000000000a001",
        "routes": [
          {
            "match": {
              "headers": [{ "name": ":method", "string_match": { "safe_regex": { "regex": "^(GET|POST)$" } } }],
              "path_separated_prefix": "/api/users"
            },
            "name": "rt_01938f4e1a007000800000000000c001",
            "route": { "cluster": "svc_01938f4e1a007000800000000000b001", "prefix_rewrite": "/users", "timeout": "15s" }
          },
          {
            "match": { "path": "/health" },
            "name": "rt_01938f4e1a007000800000000000c002",
            "route": { "cluster": "svc_01938f4e1a007000800000000000b001", "timeout": "15s" }
          }
        ]
      },
      {
        "domains": ["staging.shop.globex.localhost", "staging.shop.globex.localhost:8080"],
        "name": "env_01938f4e1a007000800000000000a002",
        "routes": [
          {
            "match": {
              "headers": [{ "name": ":method", "string_match": { "exact": "POST" } }],
              "path_separated_prefix": "/gql"
            },
            "name": "rt_01938f4e1a007000800000000000c003",
            "route": {
              "cluster": "svc_01938f4e1a007000800000000000b002",
              "regex_rewrite": { "pattern": { "regex": "^/gql/?" }, "substitution": "/" },
              "timeout": "30s"
            }
          }
        ]
      }
    ]
  }],
  "version_info": "ed87c9f89dbe9a0ccbd134ade25887ff8973acedaa9fb3aa176d4d761d32ce09"
}
```
Note: route c001 (priority 10) comes before c002 (priority 0) even though c002 is an exact
match, because priority is the first sort key.

These values are the CFG-04 golden fixture. `apps/backend/tests` should assert these exact
digests. If the renderer changes, the fixture and this section change together.

---

## 7. Observation protocol (proving applied vs rejected)

Filesystem subscriptions have no ACK/NACK. Envoy keeps the last valid config on rejection, and
only stats and logs report it **[V, ADR-0008]**. All admin calls use HTTP over the unix socket
(`curl --unix-socket /var/run/apishield/envoy-admin.sock http://envoy/<path>`, or PHP
`CURLOPT_UNIX_SOCKET_PATH`), with a 2 s timeout per call and GET only. The reconciler calls
nothing except `/stats`, `/config_dump`, `/server_info` and `/ready`.

### 7.1 Signals
Subscription stats: `update_attempt`, `update_success`, `update_rejected`, `update_failure`
(counters), `version` (gauge, a content hash), `version_text` (text readout: "the version text
from the last successful API fetch") **[V]**.

| Resource | Stat prefix | Source |
|---|---|---|
| CDS | `cluster_manager.cds.` | [V] CDS stats page |
| RDS | `http.apishield_http.rds.apishield_routes.` | [V] RDS stats page: `http.<stat_prefix>.rds.<route_config_name>.` |

Request:
`GET /stats?format=json&filter=^(cluster_manager\.cds|http\.apishield_http\.rds\.apishield_routes)\.(update_attempt|update_success|update_rejected|update_failure|version_text)$`
(URL-encode the regex). `filter` is RE2 with partial matching, so anchor it **[V]**. Whether text
readouts (`version_text`) appear in `format=json` output is **[CI]**. Fallback: request the same
filter without `format=json` and parse `name: value` lines.

Confirmation (secondary, not required for `applied`): `GET /config_dump?resource=dynamic_route_configs`.
The entry whose `route_config.name == "apishield_routes"` carries a per-resource `version_info`
**[V]** (`RoutesConfigDump` has no top-level version). Clusters:
`GET /config_dump?resource=dynamic_active_clusters&mask=cluster.name` gives the set of active
cluster names **[V]**. The `config_dump` proto is not guaranteed stable **[V]**, so never make it
the only signal.

### 7.2 Per-step algorithm (one file write)
1. **Baseline** before writing: read `update_rejected` (R0), `update_attempt` (A0), `version_text` (T0) for the resource.
2. Write the file (§1.1). The deployment is `writing` from lock acquisition through composing
   and revalidation. It moves to `observing` immediately after the **first** rename of the
   deployment, and `observing_at` records that moment. Later steps stay `observing`.
3. Poll every 250 ms until the deployment deadline:
   - **accepted**: `version_text == expected_version` **and** `update_rejected == R0`.
   - **rejected**: `update_rejected > R0`. The reason is `envoy_rejected`, with `rejected_resource` = `cds` | `rds`.
   - Still `update_attempt == A0` at the deadline means Envoy never noticed the file. The reason is `observe_timeout` (likely an inotify problem, see §1.1).
   - The admin socket is unreachable for the whole step: the reason is `gateway_unreachable`.
4. Deadline: `APISHIELD_RECONCILE_OBSERVE_TIMEOUT_SECONDS` (default **15**), measured once per
   deployment from `observing_at` and shared by all steps.

`applied` requires every executed step to be accepted. If CDS was accepted and RDS was rejected
(HLTH-03), the deployment is `failed`, never `applied`.

### 7.3 LKG restore (on any failure after the first write)
1. LKG = the composition built from every environment's *current applied* version (unchanged
   by this failed deployment), with the same canonical bytes as before (fragments are read from
   the DB, not re-rendered).
2. Transition the disk from the candidate back to LKG using the §1.2 table.
3. Observe the restore like any write, with its own 15 s deadline. If the restore is not
   accepted, the deployment is still `failed`. `message` says the restore was not confirmed, and
   the next heartbeat shows the node as `config_rejected` or `unreachable`. The disk holds LKG
   bytes either way, so an Envoy restart loads LKG (OUT-ENVOY-02).
4. Then mark the deployment `failed` with `reason`, `message` and `rejected_resource`, and write
   an audit row (`deployment.failed`, actor `system`) in the same transaction.

Invariant: **outside a lock-holding reconciler step, the disk holds either the LKG composition
or a composition that Envoy has accepted and that has been recorded as applied.**

---

## 8. Locking, the state machine, crash recovery

### 8.1 Global lock
- One Redis lock `gateway:reconcile` (Laravel `Cache::lock`, TTL 60 s, owner token stored by the
  worker). It is held for a whole deployment, including LKG restore, and renewed by re-acquiring
  with the same owner every 10 s while observing. Worst case per deployment: 15 s observe + 15 s
  restore + about 5 s of I/O, well under the TTL.
- The reconcile job (`ReconcileGateway`) is `ShouldBeUnique` with no payload (it processes the
  queue). Publish and rollback dispatch it after commit. `tries = 1`, `timeout = 120`. The
  scheduler also dispatches it every minute, as a safety net.
- Before every file write the worker checks it still owns the lock (fencing). If it does not, it aborts without writing. Recovery handles the deployment (§8.3).
- DB backstop: a partial unique index allows at most one deployment in `writing` or `observing` across the whole system (DOMAIN_MODEL §5.6).

### 8.2 Processing loop (while holding the lock)
1. Select the oldest `queued` deployment (`queued_at`, then `id`). Let E be its environment.
2. **Supersede**: if E has newer `queued` deployments, mark all but the newest `superseded`
   (`superseded_by_deployment_id` = newest), each with an audit row `deployment.superseded`.
   Continue with the newest. Only `queued` deployments can be superseded. A deployment in
   `writing` or `observing` always runs to a terminal state.
3. `queued → writing` (`writing_at`). Re-check that the environment still exists. If it was
   soft-deleted, fail with `environment_deleted` (TEN-11).
4. Render-time checks: recompute the digest (`digest_mismatch`), re-run destination validation
   with **fresh DNS resolution** (`destination_not_allowed`, §9), and check limits
   (`limit_exceeded`). Any failure → `failed` with no write. The disk is untouched.
5. Compose (§5.4), store `composition` and `composition_digest`. If the composition digest
   equals what Envoy already serves (`version_text` for both resources), skip the writes and go
   to `applied`. This happens after an LKG-equivalent republish, or after recovery.
6. Write and observe (§1.2, §7.2) → `applied`, or LKG restore → `failed`.
7. On `applied`: set `finished_at`. In the same transaction, write audit `deployment.applied`
   (actor `system`). The deployment's version becomes E's current applied version.
8. Repeat until no `queued` rows remain, then release the lock.

States: `queued → writing → observing → applied | failed`; `queued → superseded`;
`queued → failed` (environment deleted); `writing → failed` (render-time check). A trigger
enforces this (DOMAIN_MODEL §5.6). FR-10 lifecycle mapping for the UI: *draft* = unpublished
edits in services/routes; *validated* = a successful `POST …/configurations/validate`;
*publishing* = `queued`, `writing` or `observing`; *applied* / *failed* as named.

### 8.3 Crash recovery
`php artisan gateway:recover` runs at horizon container start (as part of
`gateway:sync-files`) and every minute from the scheduler. It works only if it can take the
lock without waiting:
1. Delete leftover `.*.tmp-*` files.
2. For every deployment in `writing` or `observing` (at most one, enforced by the index), check whether its `observing_at`/`writing_at` is older than deadline + 30 s, or whether the lock was free:
   - if Envoy's CDS and RDS `version_text` both equal its `composition_digest` → `applied`
     (the worker died after Envoy accepted);
   - otherwise → LKG restore (§7.3), then `failed` with reason `reconciler_interrupted`.
3. If `cds.json` or `rds.json` is missing, or its `version_info` differs from the LKG
   composition digest and no deployment is in flight, rewrite both files with LKG (CDS/RDS
   ordering per §1.2). This covers fresh install (the §6.1 empty files) and a DB restore.
4. Dispatch `ReconcileGateway` if any `queued` rows exist.

A deployment is never applied twice. Steps are idempotent because the decision is based on
what Envoy reports, compared with the stored composition digest (OUT-WORKER-01, OUT-RECON-01).

---

## 9. Upstream destination rules (SSRF), write time vs render time

Configuration (platform-owned, not editable through any API, SSRF-05):

| Env var | Default | Meaning |
|---|---|---|
| `APISHIELD_UPSTREAM_ALLOWED_HOSTS` | `` (empty) | Comma-separated exact hostnames (lower-case, no port, no wildcard), e.g. `upstream-rest,upstream-graphql,upstream-webhook`. An allowlisted host is accepted **without** IP-range checks, because demo upstreams resolve to private Docker addresses. |
| `APISHIELD_UPSTREAM_ALLOW_PUBLIC` | `false` | When `true`, a non-allowlisted hostname or IPv4 literal is accepted only if it (or every A record it resolves to) is a public unicast address. When `false` (local default, matches THREAT_MODEL T-UP-01 and SSRF-05), only allowlisted hosts are accepted. |

The app refuses to boot (config exception) if an allowlist entry is invalid hostname syntax,
or is one of the internal names below.

Checks, in this order. The first failure determines `reason`:

| # | Check | Reason code | Write time (API create/update service) | Validate / publish / rollback (sync) | Render time (reconciler, §8.2 step 4) |
|---|---|---|---|---|---|
| 1 | Syntax: lower-case RFC 1123 hostname (labels 1–63, total ≤ 253, no trailing dot), or a canonical dotted-quad IPv4 literal. A host whose last label is all digits is parsed as IPv4 and must be exactly four decimal octets 0–255 without leading zeros, so `127.1`, `0177.0.0.1` and `0x7f.1` are rejected (SSRF-02). A single label such as `2130706433` falls under check 3. IPv6 literals, userinfo, scheme, path, `%`, non-ASCII and IDN are rejected. | `validation_failed` (field error, not SSRF) | yes | yes | yes |
| 2 | Port 1–65535 and not in the denied set `{22, 23, 25, 2375, 2376, 3000, 5432, 6379, 8000, 9901}` | `port_denied` | yes | yes | yes |
| 3 | Internal names: `localhost`, `*.localhost` (also the gateway's own hosts), `*.local`, `*.internal` (incl. `host.docker.internal`, `metadata.google.internal`), Compose service names `backend`, `horizon`, `scheduler`, `dashboard`, `postgres`, `redis`, `envoy`, `policy`, and **any single-label name not on the allowlist** | `internal_name` | yes | yes | yes |
| 4 | On the allowlist → accept (skip 5–7) | n/a | yes | yes | yes |
| 5 | `ALLOW_PUBLIC=false` → reject | `not_on_allowlist` | yes | yes | yes |
| 6 | IPv4 literal in a denied range: `0/8, 10/8, 100.64/10, 127/8, 169.254/16, 172.16/12, 192.0.0/24, 192.0.2/24, 192.168/16, 198.18/15, 198.51.100/24, 203.0.113/24, 224/4, 240/4, 255.255.255.255` | `ip_denied_range` | yes | yes | yes |
| 7 | Hostname resolution (A records; AAAA ignored because clusters are `V4_ONLY`): every record must pass check 6. NXDOMAIN, SERVFAIL or a timeout (2 s) count as failure. | `resolves_to_denied_range` / `unresolvable` | yes | yes | **yes, fresh lookup, no cache** |

Notes:
- Render-time re-resolution catches rebinding between write and publish, and catches rows
  inserted directly into the DB (SSRF-12). It does **not** bind Envoy, which re-resolves
  `STRICT_DNS` names on its own schedule. Rebinding *after* publish is mitigated only by
  network segmentation: Envoy is on `edge` and `upstreams` only (T-UP-02, R-01, SSRF-13).
- Error output never contains resolved IP addresses. API shape: 422, `code =
  destination_not_allowed`, `fields["targets.N.host"]` or `["targets.N.port"]`, and
  `details.targets = [{"index": N, "reason": "<code>"}]`. At render time: deployment `failed`,
  `reason = destination_not_allowed`, with `message` naming the service ID and the reason code.
- Hostnames are compared after lower-casing. Mixed-case input is a 422 syntax error, not silently normalized (SSRF-07).

---

## 10. Deliberate-invalid-config test hook (CFG-17, CFG-06, HLTH-03, OUT-ENVOY-02)

**Problem.** Domain validation is meant to make Envoy-invalid config unreachable through the
API. To prove that "invalid config never replaces the working version", a test has to put an
Envoy-invalid document through the real write, observe and restore path anyway.

**Decision: a test-only renderer substitution, bound in the test process's container. No switch exists in application code.**

- Application code depends on the interface `App\Domain\Gateway\FragmentRenderer` (bound to the real `EnvoyFragmentRenderer` in `GatewayServiceProvider`).
- `apps/backend/tests/Support/Gateway/BrokenFragmentRenderer.php` (under `autoload-dev` only)
  decorates the real renderer and corrupts its output in one of two named ways:
  - `rds_invalid_regex`: the environment's first route header matcher becomes `{"safe_regex":{"regex":"^(GET$"}}`. RE2 compile fails, so Envoy rejects RDS (**[CI]** that this is a rejection rather than a crash).
  - `cds_invalid_cluster`: the first cluster's `connect_timeout` becomes `"-1s"`. Proto validation should reject CDS (**[CI]**).
- Gateway integration tests (`tests/Gateway`, Pest group `gateway`) run **inside the `horizon`
  container** of a dedicated CI Compose project, because only that container has the volume and
  socket: `docker compose -p apishield-ci exec horizon php artisan test --group=gateway`. The test
  binds the broken renderer with `$this->app->instance(FragmentRenderer::class, …)`, calls the
  real `PublishConfiguration` domain service, then runs `ReconcileGateway` synchronously in the
  same process. Lock, writer, observer, LKG restore and state machine are the production classes.
- Assertions (CFG-17): before the test, `curl` to an existing route returns 200; the deployment
  ends `failed` with reason `envoy_rejected` and the right `rejected_resource`; the route still
  returns 200; the bytes of `cds.json`/`rds.json` equal the LKG bytes; and `version_text` equals the LKG composition digest. OUT-ENVOY-02 then restarts Envoy and repeats the curl.

**Why this choice satisfies the PRD's no-fake-paths rule.**
- Production code contains no branch, env var, artisan command or HTTP endpoint that can emit
  invalid config. Production installs with `composer install --no-dev` do not even contain the
  class. An `APP_ENV=testing` switch inside `app/` would be a dormant production path. A CI-only
  artisan command that writes a hand-made file would be a second writer that bypasses the
  renderer, the digest and the state machine, so it would test less of the real path.
- Everything downstream of rendering (digest, composition, lock, atomic write, observation,
  restore, audit) is the real implementation against a real Envoy, so the test proves the
  behaviour the gate asks for.
- Cost: the gateway tests must run in-process in the horizon container, and they use the gateway
  exclusively. They need a dedicated Compose project in CI and must never run against a
  developer's live stack.

CFG-03 in TEST_MATRIX (`envoy --mode validate` on every candidate) is superseded by ADR-0015 §4,
which does not use that container. Its intent is covered by CFG-17 plus this hook. QA should
update the matrix row.

---

## 11. Heartbeat and node status (FR-17)

- `RecordGatewayHeartbeat` job, scheduled every **15 s**, runs without the reconcile lock (read-only). It calls `GET /server_info` and the §7.1 stats query.
- `server_info` provides `node.id`, `node.cluster`, `version` (build string) and `state` (`LIVE`, …) **[V]**.
- It upserts `gateway_nodes` by `node_id`: sets `last_attempt_at` always; on success sets
  `last_seen_at`, `server_state`, `envoy_version`, `cds_version`, `rds_version`, and clears
  `last_error`; on failure sets `last_error` (`socket_unreachable` | `timeout` | `bad_response`).
- **Applied composition digest** of a node = `rds_version` if `cds_version == rds_version`,
  otherwise `null` (a transition is in progress, or the two subscriptions disagree).
- Stale threshold `APISHIELD_GATEWAY_STALE_SECONDS` = **30** (THREAT_MODEL T-CFG-07).
  `stale = last_seen_at IS NULL OR now() - last_seen_at > 30 s`.

Per-environment status (`GET /environments/{id}/gateway-nodes`). Evaluate in order; the first match wins:

| Status | Condition |
|---|---|
| `unreachable` | `stale` and `last_attempt_at` within the threshold and `last_error` not null (the heartbeat ran and Envoy did not answer) |
| `stale` | `stale` (no fresh observation, and no fresh failed attempt: the heartbeat itself is not running) |
| `config_pending` | fresh, and *serving* ≠ *desired* for this environment, and the environment's latest deployment is `queued`, `writing` or `observing` (or the applied composition digest is `null`) |
| `config_rejected` | fresh, and *serving* ≠ *desired*, and the latest non-superseded deployment is `failed` |
| `healthy` | fresh, and *serving* == *desired* (including both being "nothing") |

Definitions:
- *desired* = the configuration version of the environment's latest deployment that is not
  `superseded`. A failed deployment stays desired until a newer publish. The digest of the empty
  fragment counts as "nothing".
- *serving* = the snapshot digest listed for this environment in the `composition` of any
  deployment whose `composition_digest` equals the node's applied composition digest. If no
  deployment has that digest, or the environment is absent from it, serving is "nothing". The
  §6.1 empty composition matches no deployment, so it means "nothing" for everyone.

A node is never reported `healthy` while `stale` (HLTH-02). `in_sync` in the API is
`serving == desired`.

---

## 12. Sources (Envoy v1.40.2 docs, fetched 2026-12-05)

- HCM fields (`normalize_path`, `merge_slashes`, `path_with_escaped_slashes_action`, `use_remote_address`, `xff_num_trusted_hops`, `internal_address_config` v1.33 note, `generate_request_id`, `preserve_external_request_id`, `server_header_transformation`, `server_name`, `max_request_headers_kb`, `request_headers_timeout`, `stream_idle_timeout`, `strip_matching_host_port`, `early_header_mutation_extensions`, `rds.route_config_name`, `local_reply_config`, `common_http_protocol_options`): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/network/http_connection_manager/v3/http_connection_manager.proto
- Early header mutation extension: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/http/early_header_mutation/header_mutation/v3/header_mutation.proto
- `HeaderMutation` / `RemoveOnMatch`: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/common/mutation_rules/v3/mutation_rules.proto
- RDS stats prefix: https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/http/http_conn_man/rds
- CDS stats prefix: https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/upstream/cluster_manager/cds
- Subscription stats (`update_rejected`, `version_text`, …): https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/overview/mgmt_server
- Admin (`/config_dump` `resource`/`mask`/`name_regex`, `/stats` `filter`/`format=json`, `/ready`, `/server_info`): https://www.envoyproxy.io/docs/envoy/v1.40.2/operations/admin
- Config dump shapes (`ClustersConfigDump.version_info`, `DynamicRouteConfig.version_info`, no top-level RDS version): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/admin/v3/config_dump_shared.proto
- `Pipe.path`, `Pipe.mode`: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/core/v3/address.proto
- Route matching (`path_separated_prefix`, `case_sensitive` default, `HeaderMatcher`/`:method`, `RouteAction.timeout` default 15 s, unique domains across virtual hosts): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/route/v3/route_components.proto
- Filesystem subscriptions and `path_config_source` (via ADR-0008): https://www.envoyproxy.io/docs/envoy/latest/api-docs/xds_protocol, https://www.envoyproxy.io/docs/envoy/latest/api-v3/config/core/v3/config_source.proto

**[CI] checklist** (each needs a gateway integration test before the Phase 2 gate):
1. inotify move events across the named volume on OrbStack (else `poll_interval`).
2. Envoy boots with the §6.1 empty files, and its behaviour when files are missing.
3. `version_text` appears in `/stats?format=json`.
4. `prefix_rewrite` with `path_separated_prefix`; `regex_rewrite` field shape.
5. `max_headers_count`, `suppress_envoy_headers`, `local_reply_config.body_format.content_type`, the stdout access logger `@type`, and the `req_without_query` formatter `@type`.
6. External `x-envoy-*` headers have no effect (GW-HDR-03), even without the early removal.
7. `rds_invalid_regex` and `cds_invalid_cluster` are rejections (stats `update_rejected` +1), not crashes.
8. `strip_matching_host_port` with the `127.0.0.1:8080 → 8080` port mapping.

---

## 13. Phase 3: security and traffic policies

Status: **Phase 3 contract, locked before implementation** (lead decisions in
[ADR-0016](adr/0016-phase3-enforcement-mechanics.md)). §1 to §12 still apply. Where this section
amends them (§1.2 ordering, §3 bootstrap, §5 rendering, §7 observation, §8.3 recovery), it says
so explicitly. Markers: **[V]** = checked on 2026-12-06 against the v1.40.2 docs listed in §13.13;
**[CI]** = not verified, so a gateway integration test must confirm it before the Phase 3 gate.
Each [CI] item names its fallback. Do not "fix" a [CI] item by guessing.

Owners: the **gateway engineer** owns `gateway/envoy/bootstrap.json`, `gateway/policy/` (Go
policy service), its Dockerfile and the Compose blocks (handed to the lead as in Phase 2). The
**backend engineer** owns the renderer (version 2), the reconciler changes, key lifecycle, the
JWKS fetcher and the Redis sync. The **dashboard engineer** builds against openapi.yaml 0.3.0 only.

### 13.1 Processes, volumes, sockets, networks (additions to §1)

| Item | Value |
|---|---|
| Policy service container | `policy` (image `apishield/policy:local`, Go static binary `/usr/local/bin/apishield-policy`, `USER 65532:65532`, `read_only: true`, `cap_drop: [ALL]`, `no-new-privileges`) |
| Policy socket volume | named volume `policy-socket`, mounted at `/var/run/apishield-policy` in `policy` (rw; the service creates the socket) and in `envoy` (**ro**, `nocopy: true`). No other service mounts it. |
| Policy socket | `/var/run/apishield-policy/policy.sock`, mode `0666` (access is restricted by the volume, the same pattern as the admin socket, §3). The volume root is `65532:65532 0755` through copy-up from the policy image (same technique as `envoy-admin`, COMPOSE_INTEGRATION §2). |
| Policy networks | `cache` only. **No TCP listener of any kind** (no gRPC port, no metrics port, no pprof). |
| Envoy networks | unchanged: `edge`, `upstreams`. Envoy never joins `cache`. |
| Third config file | `/var/lib/apishield/envoy-config/jwt.json` (ECDS, §13.3), written by horizon like `cds.json`/`rds.json` (§1.1 procedure unchanged) |
| Startup | `envoy` does **not** depend on `policy` (OUT-PS-03: Envoy must start and serve non-protected routes without it). The Envoy launcher waits for **three** files (`cds.json`, `rds.json`, `jwt.json`). `gateway-init` runs `php artisan gateway:upgrade-renderer` (§13.12) and then `php artisan gateway:sync-files`. |

That connecting to a unix socket on a read-only mount works is **[CI]** (PS-03). On Linux,
`connect(2)` needs write permission on the socket inode, and the read-only check does not apply
to sockets. Fallback: mount `policy-socket` rw in `envoy`.

### 13.2 Bootstrap additions (normative; amends §3)

The listener's `http_filters` list becomes exactly this, in this order (decision ADR-0016 §12).
The early header mutation (§3) still runs before all of them.

```json
"http_filters": [
  {"name": "envoy.filters.http.rbac",
   "typed_config": {"@type": "type.googleapis.com/envoy.extensions.filters.http.rbac.v3.RBAC"}},
  {"name": "envoy.filters.http.cors",
   "typed_config": {"@type": "type.googleapis.com/envoy.extensions.filters.http.cors.v3.Cors"}},
  {"name": "envoy.filters.http.jwt_authn",
   "config_discovery": {
     "config_source": {
       "resource_api_version": "V3",
       "path_config_source": {"path": "/var/lib/apishield/envoy-config/jwt.json"}
     },
     "default_config": {"@type": "type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication"},
     "apply_default_config_without_warming": false,
     "type_urls": ["type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication"]
   }},
  {"name": "envoy.filters.http.ext_authz",
   "typed_config": {
     "@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthz",
     "grpc_service": {"envoy_grpc": {"cluster_name": "apishield_policy"}, "timeout": "0.250s"},
     "transport_api_version": "V3",
     "failure_mode_allow": false,
     "status_on_error": {"code": "ServiceUnavailable"},
     "metadata_context_namespaces": ["envoy.filters.http.jwt_authn"],
     "allowed_headers": {"patterns": [{"exact": "x-api-key"}, {"exact": "x-request-id"}]},
     "include_peer_certificate": false,
     "clear_route_cache": false
   }},
  {"name": "envoy.filters.http.router",
   "typed_config": {"@type": "type.googleapis.com/envoy.extensions.filters.http.router.v3.Router",
                    "suppress_envoy_headers": true}}
]
```

`static_resources.clusters` gains exactly one cluster (Phase 2 had none):

```json
{"name": "apishield_policy",
 "type": "STATIC",
 "connect_timeout": "0.250s",
 "typed_extension_protocol_options": {
   "envoy.extensions.upstreams.http.v3.HttpProtocolOptions": {
     "@type": "type.googleapis.com/envoy.extensions.upstreams.http.v3.HttpProtocolOptions",
     "explicit_http_config": {"http2_protocol_options": {}}
   }},
 "load_assignment": {"cluster_name": "apishield_policy", "endpoints": [{"lb_endpoints": [
   {"endpoint": {"address": {"pipe": {"path": "/var/run/apishield-policy/policy.sock"}}}}]}]}}
```

Field notes:
- `failure_mode_allow` defaults to false; it is set explicitly so the CFG-16 invariant check can
  assert it **[V]**. `status_on_error` would default to 403 **[V]**. 503 separates "could not
  decide" from "decided no" (T-PS-01). The JSON enum spelling `"ServiceUnavailable"`
  (`envoy.type.v3.StatusCode`) is **[CI]** (OUT-PS-01). Fallback: the numeric value `503`.
- `grpc_service.timeout` defaults to 200 ms **[V]**; 250 ms is the lead's decision.
- `allowed_headers`: with a gRPC server, all client headers are sent when it is unset. The
  "additionally included" Host, Method, Path, Content-Length and Authorization apply to **HTTP**
  authorization servers only **[V]**. Whether the gRPC `CheckRequest` still carries pseudo-headers
  (`:path`, `:method`, `:authority`) in `attributes.request.http.headers` is **[CI]** (GW-KEY-09).
  The JSON shape `{"patterns":[…]}` (a `ListStringMatcher`) is **[CI]** (Envoy refuses to start on
  a wrong shape, so the smoke test catches it).
  The policy service ignores every header except `x-api-key` either way. `Authorization`,
  `Cookie` and every other client header must be absent from the Check; GW-KEY-09 asserts that.

> **Amendment (gateway, 2026-12-06):** `allowed_headers` also lists `x-request-id`. CI (GW-KEY-09) showed that
> `attributes.request.http.id` is Envoy's numeric stream id (e.g. `15883456591612287822`), not the
> `x-request-id` UUID, so the policy log could not be correlated with the access log. With
> `generate_request_id: true` and `preserve_external_request_id: false` the header is always the
> gateway-generated UUID (a client-supplied value is replaced; asserted in CI). It is used for the
> log only. CI also showed the gRPC Check carries **no** pseudo-headers: the header map is exactly
> `x-api-key` (when sent) and `x-request-id`.
- `metadata_context_namespaces` applies to the gRPC service only **[V]**. It carries the
  `jwt_authn` verified payload (§13.7.3).
- `with_request_body` is unset (no body buffering) **[V field]**. `clear_route_cache: false`, so
  the authorization decision can never change the matched route (T-GW-04) **[V]**.
- A `pipe` endpoint address in a `STATIC` cluster's `load_assignment` is **[CI]** (OUT-PS-01).
  `core.v3.Address` has a `pipe` member **[V, §12]**. There is deliberately no TCP fallback
  (ADR-0016 §1). If the test fails, the decision goes back to the lead.
- `jwt_authn` through ECDS is explained in §13.3.

**No-op behaviour of each filter when a route has no per-route config.** This is what makes the
filters safe for Phase 2-style routes:

| Filter | Filter-level config | Route without per-route config | Source |
|---|---|---|---|
| `rbac` | no `rules`, no `matcher` | "If absent, no RBAC enforcement occurs." **[V]** A per-route `RBACPerRoute` "overrides the global RBAC configuration" **[V]** | rbac.proto |
| `cors` | `Cors` (empty) | The filter acts on a route's `CorsPolicy` from `typed_per_filter_config`. With none, nothing is added and nothing is answered: "should be configured in the RouteConfiguration as typed_per_filter_config at some level" **[V]**. That a route without a policy passes untouched is **[CI]** (GW-CORS-06). | cors.proto, cors_filter |
| `jwt_authn` | providers + `requirement_map`, **no `rules`** | No rule and no `requirement_name` means no requirement, so the request passes and `Authorization` is untouched. **[CI]** (GW-JWT-12): the docs say only that the "first matched requirement will be applied". Fallback: the renderer emits `PerRouteConfig{"disabled": true}` on every non-jwt route, which is **[V]** ("Disable Jwt Authentication for this route"); that change bumps `renderer_version`. | config.proto |
| `ext_authz` | enabled for every route | **Not a no-op: the route is checked.** The renderer therefore emits `ExtAuthzPerRoute` on **every** route (§13.4.4). A route without it reaches the policy service with no context and is denied 503 (fail closed, GW-EXT-01). | ext_authz.proto |

`typed_per_filter_config` keys "should match the filter config name" **[V]**. They are therefore
the four `name` values above. That the key for the ECDS-delivered filter is its `HttpFilter.name`
(`envoy.filters.http.jwt_authn`) is **[CI]** (GW-ECDS-01).

### 13.3 JWT provider delivery: ECDS from `jwt.json` (amends §1.2, §7, §8.3)

**Problem.** `jwt_authn` providers live in the filter config (`JwtAuthentication.providers`,
`requirement_map`). The per-route `PerRouteConfig` only has `disabled` and `requirement_name`
**[V]**. A route cannot carry its own provider, so all environments' providers must be in the
listener's single `jwt_authn` config, and that config must change when a tenant publishes.

**Decision.** The filter is declared with `config_discovery` (ECDS, §13.2), and its config source
is a `path_config_source` on `jwt.json`. `ExtensionConfigSource.config_source` is an ordinary
`ConfigSource`, which "may either be sourced from the filesystem or from an xDS API source" **[V]**.
That ECDS actually accepts a `path_config_source` and reloads on rename in v1.40.2 is **[CI]**
(GW-ECDS-01). The docs only name a management server. **Fallback** (contract amendment, bump
`renderer_version`): the listener moves from `static_resources` to `dynamic_resources.lds_config`
with a `path_config_source` on `lds.json`. The reconciler then renders the full listener (§3 HCM
plus the composed `JwtAuthentication` inline) instead of `jwt.json`, with the same ordering slot as
`jwt.json` below. Every JWT change then drains listener connections.

**File format.** `jwt.json` is a `DiscoveryResponse`, canonical JSON (§5.1), with exactly one resource:
```json
{"resources":[{"@type":"type.googleapis.com/envoy.config.core.v3.TypedExtensionConfig",
  "name":"envoy.filters.http.jwt_authn",
  "typed_config":{"@type":"type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication",
    "providers":{"<provider name>":<JwtProvider>...},
    "requirement_map":{"<provider name>":{"provider_name":"<provider name>"}...}}}],
 "version_info":"<composition digest, or t:+digest for a union file>"}
```
- `providers` = the union of every included fragment's `jwt_providers` (§13.4.6), keyed by name.
  `requirement_map` has one entry per provider with the same name. Both keys are **omitted** when
  there are no providers (§5.1 forbids `{}`).
- The resource `name` equals the `HttpFilter.name`, because "the name field in the extension
  configuration acts as the resource identifier" **[V]**.
- Empty gateway (fresh install, add to `gateway/envoy/empty/`), byte-exact, sha256
  `ccf76d1ba7bd973200c476f799ab564746078293662f0cde5ea46cdc4d159273`:
  ```
  {"resources":[{"@type":"type.googleapis.com/envoy.config.core.v3.TypedExtensionConfig","name":"envoy.filters.http.jwt_authn","typed_config":{"@type":"type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication"}}],"version_info":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}
  ```
- That an empty `JwtAuthentication` (no providers) is a valid config is **[CI]** (GW-ECDS-01).
  `default_config` uses the same empty config, so a missing or not-yet-loaded `jwt.json` never
  produces the 500 that a missing ECDS config causes for HTTP filters **[V: "If the configuration
  is missing a local HTTP response with '500' status code will be returned"]**.
- **Fail closed when a requirement is missing.** If a route names a requirement that is not in the
  loaded `requirement_map` (for example the default config is active, or `jwt.json` was rejected),
  "the requests using this route will be rejected with 403" **[V]**. GW-JWT-13 asserts this.

**Write ordering (amends §1.2).** `jwt.json` is classified with the §1.2 table independently of
CDS, using **provider names** where §1.2 uses cluster names (`P_old` on disk, `P_new` in the
candidate). A provider whose definition changed but whose name did not (for example a JWKS change)
counts as `P_new ⊇ P_old`. The union file contains every provider of old and new, with the new
definition for names in both, and has `version_info = "t:" + composition digest`. Steps, each
skipped if its bytes equal the file on disk:

1. **pre-RDS**: CDS (new, or union when mixed), then JWT (new, or union when mixed). Each is written
   only if its own case is "⊇" or "mixed".
2. RDS (new).
3. **post-RDS**: CDS (new) if its case is "⊂" or "mixed", then JWT (new) if its case is "⊂" or "mixed".

Every write is observed (below) before the next. With no provider anywhere, the JWT file is the
empty file above and its steps are usually skipped. LKG restore (§7.3) transitions back to LKG
with the same procedure. The §7.3 invariant now covers all three files.

**Observation (amends §7).** ECDS stats are rooted at
`extension_config_discovery.http_filter.<extension_config_name>` with counters `config_reload`
("successful configuration updates") and `config_fail` ("failed configuration updates") **[V]**.
Here the full names are
`extension_config_discovery.http_filter.envoy.filters.http.jwt_authn.config_reload` and
`….config_fail`. The §7.2 algorithm applies with these signals:
- baseline `config_reload` (L0) and `config_fail` (F0);
- **accepted**: `config_reload > L0` and `config_fail == F0`. Where available, confirm with
  `GET /config_dump?resource=ecds_filters` that the `version_info` of the
  `envoy.filters.http.jwt_authn` entry equals the expected version (**[CI]**: resource name and
  shape of the ECDS dump);
- **rejected**: `config_fail > F0` → reason `envoy_rejected`, `rejected_resource = jwt` (new value
  of `configuration_deployments.rejected_resource`, DOMAIN_MODEL §6.8);
- neither counter moved by the deadline → `observe_timeout`.
Whether the ECDS subscription also exposes `update_rejected`/`version_text` is **[CI]**. If it
does, prefer those, exactly as for CDS/RDS. The stats regex of §7.1 is extended with
`|extension_config_discovery\.http_filter\.envoy\.filters\.http\.jwt_authn\.(config_reload|config_fail)`.

**Recovery and heartbeat (amends §8.3, §11).** `gateway:recover` treats `jwt.json` like the other
two files. If any of the three files is missing or has a `version_info` other than the LKG
composition digest (and nothing is in flight), it rewrites all three with LKG. A deployment found
in flight is `applied` only if CDS and RDS `version_text` equal its composition digest **and** the
bytes of `jwt.json` on disk equal its candidate JWT bytes. Otherwise LKG is restored. The heartbeat
(§11) is unchanged: the node's applied composition digest still comes from CDS and RDS. A JWT-only
rejection is caught and restored by the reconciler, so no separate node status is needed.

### 13.4 Rendering rules (renderer_version 2; amends §5.2)

`EnvoyFragmentRenderer::VERSION = 2`. Everything in §5.1 still applies (sorted keys, integers
only, no `{}`, optional fields omitted, canonical bytes). Phase 2 output changes in two ways: every
route gains `typed_per_filter_config` (§13.4.4), and the fragment may gain `jwt_providers`.

#### 13.4.1 Fragment
```json
{"clusters":[<Cluster>...], "jwt_providers":[{"name":"iss_<hex>","provider":<JwtProvider>}...], "virtual_host": <VirtualHost>|null}
```
- `jwt_providers` lists the issuers **referenced by at least one non-deleted route** of the
  environment, sorted by `name`. The key is **omitted** when the list would be empty, so the empty
  fragment and its digest `274c17c4…` (§5.2) are unchanged. Unreferenced issuers are never
  rendered, so a JWKS refresh of an unused issuer changes no digest.
- Provider and requirement name: `iss_` + issuer UUID hex (32 chars), the §4 naming pattern.
  Issuer UUIDs are unique, so names cannot collide across tenants (CFG-05).

New rows for the §4 naming table:

| Envoy object | Name |
|---|---|
| JWT provider and requirement (one per referenced issuer) | `iss_` + jwt_issuer UUID hex |
| RBAC policy name inside an `RBACPerRoute` | `ip` (fixed) |
| ECDS resource | `envoy.filters.http.jwt_authn` |
| Policy service cluster (static) | `apishield_policy` |

#### 13.4.2 Cluster additions (service `health_check`)
When `health_check` is non-null, the cluster gains (key order per §5.1):
```json
"health_checks":[{"healthy_threshold":<healthy_threshold>,
  "http_health_check":{"path":"<path>"},
  "interval":"<dur(interval_seconds*1000)>",
  "no_traffic_interval":"<same as interval>",
  "timeout":"<dur(timeout_ms)>",
  "unhealthy_threshold":<unhealthy_threshold>}]
```
- `timeout`, `interval`, `unhealthy_threshold`, `healthy_threshold` and `http_health_check.path`
  are required **[V]**. `expected_statuses` is omitted, so only 200 is healthy **[V]**. `host` is
  omitted, so the Host header is the cluster name `svc_<hex>` **[V]**. The sample upstream's
  `GET /healthz` ignores Host.
- `no_traffic_interval` defaults to 60 s **[V]** and replaces `interval` while a cluster has no
  traffic. It is pinned to `interval` so HLTH-05 ("unhealthy within interval × threshold") holds
  for idle clusters.
- Envoy panic mode is left at its default (50 % healthy panic threshold, not rendered). With two
  equal targets and one down, traffic shifts to the healthy one (GW-UP-02). If every target is
  unhealthy, Envoy still tries them all (panic). This is documented, not a bug.
- The interaction with CDS warming (initial health check before a new cluster becomes active) is
  **[CI]** (GW-UP-08). It must stay within the 15 s observe deadline for `interval_seconds ≤ 300`,
  because the first check runs immediately.

#### 13.4.3 Route additions
In key order inside a Route object: `match`, `name`, `request_headers_to_remove`, `route`,
`typed_per_filter_config`.
- `auth = api_key` adds `"request_headers_to_remove":["x-api-key"]`, so the key never reaches the
  upstream (T-UP-05, GW-KEY-10). The policy service also lists `x-api-key` in
  `OkHttpResponse.headers_to_remove` (§13.7.4), as defence in depth.
- `retries` non-null adds, inside `route`:
  `"retry_policy":{"num_retries":<n>,"per_try_timeout":"<dur(per_try_timeout_ms)>","retry_on":"5xx,reset,connect-failure"}`.
  `num_retries` "defaults to 1", `per_try_timeout` falls back to the route timeout when unset, and
  `retry_on` values follow `x-envoy-retry-on` **[V]**. Validation guarantees methods ⊆ {GET,
  HEAD, OPTIONS} (never `*`), so POST is never retried (GW-UP-06).

#### 13.4.4 `typed_per_filter_config` (every route)
Keys appear only when they have a value, sorted (§5.1). `envoy.filters.http.ext_authz` is
**always** present.

| Key | When | Value |
|---|---|---|
| `envoy.filters.http.cors` | a `cors` policy is attached | `CorsPolicy`, §13.4.8 |
| `envoy.filters.http.ext_authz` | always | `auth = api_key` **or** a `rate_limit` policy attached → `{"@type":"type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute","check_settings":{"context_extensions":{…§13.7.2…}}}`; otherwise `{"@type":"type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute","disabled":true}` |
| `envoy.filters.http.jwt_authn` | `auth = jwt` | `{"@type":"type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.PerRouteConfig","requirement_name":"iss_<issuer hex>"}` |
| `envoy.filters.http.rbac` | an `ip` policy is attached | `RBACPerRoute`, §13.4.7 |

Nothing is rendered at virtual-host level. `CheckSettings.context_extensions` merges "in order,
keys from more specific configs override" **[V]**, so with no vhost-level config the route's map
is the whole context.

#### 13.4.5 Invariants (CFG-16, enforced by a renderer self-check before the fragment is returned)
1. Every route has exactly one `envoy.filters.http.ext_authz` entry, and it is either
   `{"disabled":true}` or has `context_extensions` containing `env` = the fragment's environment
   ID and `route` = that route's ID.
2. `auth = jwt` ⇔ a `jwt_authn` `requirement_name` is present, and its provider is in this
   fragment's `jwt_providers`.
3. No output contains `failure_mode_allow`, `allow_missing`, `allow_missing_or_failed`,
   `from_params`, `forward: true`, `remote_jwks` or `bypass_cors_preflight`.
4. `retry_policy` only on routes whose methods are a non-empty subset of `GET`, `HEAD`, `OPTIONS`.
5. No API key, digest, pepper or consumer ID anywhere in the fragment (CFG-14 canary).

A failed invariant is a renderer bug: validate returns 500 and publish fails, never a silent write.

#### 13.4.6 JwtProvider
```json
{"audiences":[<sorted, unique>],
 "claim_to_headers":[{"claim_name":"sub","header_name":"x-apishield-jwt-sub"}],
 "clock_skew_seconds":<0..300>,
 "forward":false,
 "from_headers":[{"name":"Authorization","value_prefix":"Bearer "}],
 "issuer":"<issuer>",
 "local_jwks":{"inline_string":"<canonical JSON of the rendered JWKS>"},
 "payload_in_metadata":"jwt_payload"}
```
- `issuer` and non-empty `audiences` are always set; otherwise Envoy skips those checks **[V]**.
  `clock_skew_seconds` is always emitted (Envoy default 60 **[V]**).
- `from_headers` is explicit. Envoy's defaults (Bearer header **and** the `access_token` query
  parameter) apply only "if no explicit location is specified" **[V]**, so the query parameter is
  never read (GW-JWT-09). `from_params` is never emitted.
- `forward: false` removes the JWT after successful verification **[V]** (T-JWT-07).
- `payload_in_metadata` writes verified payloads to dynamic metadata **[V]**. The namespace being
  `envoy.filters.http.jwt_authn` and the key `jwt_payload` is **[CI]** (GW-RL-09). Fallback: the
  renderer and policy service switch to whatever namespace the test shows, through a contract
  amendment.
- `claim_to_headers` copies string claims verbatim **[V]**. A client-sent
  `x-apishield-jwt-sub` was removed by the early header mutation (§3). A token without `sub` sets
  no header.
- **Algorithm allowlist (ADR-0016 §18).** `jwt_authn` has no algorithm field **[V: none in
  config.proto]**. The renderer derives the rendered JWKS from the issuer's stored public keys
  (§13.4.6.1) and `algorithms`:
  - compatible algorithms: `kty=RSA` → {RS256, RS384, RS512, PS256}; `kty=EC, crv=P-256` → {ES256};
    `kty=EC, crv=P-384` → {ES384};
  - `allowed = issuer.algorithms ∩ compatible`;
  - a key that has `alg` is kept iff `alg ∈ allowed`; a key without `alg` is emitted once per
    algorithm in `allowed` (sorted), each copy with that `alg`;
  - result sorted by (`kid` or `""`, `alg`, `kty`, `n` or `x`), duplicates removed.
  If the result is empty, that is the configuration problem `jwks_no_usable_keys` on the issuer
  (validate shows it; publish → 422 `configuration_invalid`). That Envoy rejects a token whose
  header `alg` differs from the selected key's `alg`, and that duplicate `kid`s with different
  `alg` work, is **[CI]** (GW-JWT-03, GW-JWT-14). Fallback: require exactly one compatible
  algorithm per `kty` family in `algorithms` (422 otherwise), and document that RSA keys without
  `alg` accept every RSA algorithm Envoy supports.

##### 13.4.6.1 Stored JWKS (normalised by Laravel at write and refresh time, before storage)
Input: a JSON object with a `keys` array, ≤ 65,536 bytes raw, ≤ 50 entries. Each entry is
processed as follows, and dropped entries are counted in `details.dropped`:
- dropped unless `kty ∈ {RSA, EC}` (so `oct`, `OKP` and unknown key types are dropped, T-JWT-02);
- dropped if `use` is present and not `"sig"`, or `key_ops` is present and lacks `"verify"`;
- RSA: `n`, `e` must be unpadded base64url (`^[A-Za-z0-9_-]+$`), and `n` must decode to ≥ 256
  bytes (2048 bits), otherwise the key is dropped;
- EC: `crv ∈ {P-256, P-384}`, `x`, `y` unpadded base64url decoding to 32 or 48 bytes respectively;
- `kid` optional, kept if it is 1–128 printable ASCII (`^[\x21-\x7E]{1,128}$`), otherwise dropped;
- `alg` kept if it is one of the six supported values for that key type, otherwise the key is dropped;
- **every other member is removed**: `d`, `p`, `q`, `dp`, `dq`, `qi`, `oth`, `k`, `x5c`, `x5t`,
  `x5u`, `ext`, `key_ops`; `use` is set to `"sig"`.
Stored: `{"keys":[…]}` with RSA members `{alg?, e, kid?, kty, n, use}` and EC members
`{alg?, crv, kid?, kty, use, x, y}`, sorted as above, 1–20 keys. Zero keys → 422 `jwks_invalid`
(`details.reason = no_usable_keys`); more than 20 → 422 `jwks_invalid` (`too_many_keys`).
`jwks_digest` = sha256 of the canonical bytes of the stored object.

#### 13.4.7 RBACPerRoute (ip policy)
`allow` and `deny` are canonical CIDR lists (§13.4.9), each sorted by byte order of the string.
Let `P(c)` = `{"remote_ip":{"address_prefix":"<address>","prefix_len":<len>}}`. Use `remote_ip`,
not `direct_remote_ip`. The two are the same with `xff_num_trusted_hops: 0` **[V semantics]**, and
`remote_ip` stays correct if trusted hops are added later.

| allow | deny | `rbac.rules` |
|---|---|---|
| non-empty | empty | `{"action":"ALLOW","policies":{"ip":{"permissions":[{"any":true}],"principals":[P(a)…]}}}` |
| empty | non-empty | `{"action":"DENY","policies":{"ip":{"permissions":[{"any":true}],"principals":[P(d)…]}}}` |
| non-empty | non-empty | `{"action":"ALLOW","policies":{"ip":{"permissions":[{"any":true}],"principals":[{"and_ids":{"ids":[{"or_ids":{"ids":[P(a)…]}},{"not_id":{"or_ids":{"ids":[P(d)…]}}}]}}]}}}` |

Wrapped as `{"@type":"type.googleapis.com/envoy.extensions.filters.http.rbac.v3.RBACPerRoute","rbac":{"rules":…}}`.
Semantics **[V]**: ALLOW grants iff a policy matches and denies the rest; DENY denies iff a policy
matches; principals are OR'd; `and_ids` needs all; `not_id` negates. This implements "deny wins;
a non-empty allow list admits only listed addresses". `prefix_len` is a `UInt32Value` and is
always emitted, including `0`. An ip policy with both lists empty is a 422 (DOMAIN_MODEL §6.4).
The RBAC denial is a 403 local reply; its body is replaced by `local_reply_config` (§13.10).

#### 13.4.8 CorsPolicy
```json
{"@type":"type.googleapis.com/envoy.extensions.filters.http.cors.v3.CorsPolicy",
 "allow_credentials":<bool>,
 "allow_headers":"<sorted lower-case names joined by ','>",          (omitted if empty)
 "allow_methods":"<sorted methods joined by ','>",
 "allow_origin_string_match":[{"exact":"<origin>"}...sorted],        ("*" → [{"safe_regex":{"regex":".*"}}])
 "expose_headers":"<sorted lower-case names joined by ','>",         (omitted if empty)
 "forward_not_matching_preflights":true,
 "max_age":"<decimal seconds>"}                                       (omitted if null)
```
Field names and types are **[V]** (`max_age` is a string; `allow_credentials` and
`forward_not_matching_preflights` are BoolValue). `forward_not_matching_preflights: true` is the
documented default **[V]**, emitted explicitly: a preflight whose origin does not match is not
answered by the cors filter, falls through to `jwt_authn`/`ext_authz` and is authenticated like
any request (GW-CORS-04). Valid preflights are answered by the cors filter before authentication,
which is correct because browsers send preflights without credentials. Routes need `OPTIONS` in
their methods for preflights to match at all (ADR-0016 §23).

#### 13.4.9 Canonical CIDR
- IPv4: `a.b.c.d/len`, decimal octets without leading zeros, `0 ≤ len ≤ 32`, no host bits set.
- IPv6: RFC 5952 text (lower-case, longest zero run compressed, no leading zeros), `0 ≤ len ≤ 128`,
  no host bits set. IPv4-mapped (`::ffff:0:0/96` and inside it) and IPv4-compatible forms are
  rejected: use the IPv4 form.
- The prefix length is always explicit. Non-canonical input → 422 `cidr_not_canonical`,
  `details.entries[] = {field, value, canonical}` (canonical is `null` when no canonical form
  exists, for example mapped addresses). Duplicates → 422 `validation_failed`.

### 13.5 API keys: format, storage, Redis record, propagation

#### 13.5.1 Format and generation (KEY-01, KEY-10)
```
ask_{env_tag}_{prefix}_{secret}
regex: ^ask_[0-9a-f]{8}_[0-9A-Za-z]{8}_[0-9A-Za-z]{43}$      (exactly 65 ASCII characters)
```
- `env_tag` = the **last 8** lower-case hex characters of the environment UUID (the random
  `rand_b` part of a UUIDv7; the first 8 characters are a timestamp and would be shared by
  environments created close together). It is a hint for humans and secret scanners and a cheap
  early reject, not a security boundary.
- `prefix` = 8 characters, `secret` = 43 characters, both from the alphabet
  `0-9A-Za-z` (62 symbols), drawn uniformly from a CSPRNG by rejection sampling (`random_bytes`;
  reject bytes ≥ 248, use `byte % 62`). 43 × log2(62) ≈ 256.03 bits.
- `prefix` is unique per environment (DB unique index, never reused, even after revocation). On a
  collision the generator retries up to 3 times, then fails with 500. The probability is negligible.
- `digest` = lower-case hex `HMAC-SHA256(key = pepper bytes, message = the full 65-byte key string)`.
- The raw key exists only in memory during the create/rotate request and in that 201 response
  (`Cache-Control: no-store`). It is never logged, audited, stored or put in Redis (KEY-02).

#### 13.5.2 Pepper (KEY-09)
- `APISHIELD_API_KEY_PEPPER`: exactly 64 lower-case hex characters, decoded to 32 bytes, which are
  the HMAC key. Generated by `make setup` (`scripts/setup-secrets.sh`, `openssl rand -hex 32`) into
  `.env` and passed to `backend`, `horizon`, `scheduler` and `policy`. Never in the DB, snapshots,
  logs, Redis or API responses.
- Laravel (config boot) and the policy service (startup) **refuse to start** if it is missing or not
  64 hex characters. They never fall back to an unpeppered or empty key.
- Phase 3 has one pepper: every key is written with `pepper_version = 1`. A record whose
  `pepper_version` is not 1 is rejected (401). Pepper rotation (several versions) is deferred, and
  the column exists for it.

#### 13.5.3 Redis record (runtime state, never in snapshots)
- Key: `apikey:{environment_id}:{prefix}`, with `environment_id` as a lower-case hyphenated UUID
  and `prefix` as 8 base62 characters.
- Value: canonical JSON (§5.1) with **exactly** these 7 members:
```json
{"consumer_id":"<uuid>","digest":"<64 hex>","env":"<uuid>","expires_at":<unix seconds integer>|null,"pepper_version":1,"revoked":false,"v":1}
```
- Written with `SET key value` when `expires_at` is null, or `SET key value EXAT <expires_at>`
  otherwise, so Redis drops it at expiry. The policy service still checks `expires_at` itself
  (KEY-06).
- The policy service accepts a record only if it parses as a JSON object with exactly these member
  names and types: `v` = 1, `revoked` = false, `env` equal to the context `env`, `digest` 64
  lower-case hex characters, `consumer_id` a UUID, `pepper_version` = 1, `expires_at` null or an
  integer. Anything else is malformed → 401 (an allowlist, T-PS-02 / invariant 10).
- Laravel writes through a dedicated Redis connection `runtime` (`config/database.php`
  `redis.runtime`: same host and ACL user as `default`, database 0, **`prefix` = `''`**). The
  default connections add the `REDIS_PREFIX` (`apishield-database-`), which would put keys where
  the policy service never looks.

#### 13.5.4 Write paths (KEY-05, KEY-07, OUT-REDIS-03, OUT-WORKER-02)
| Event | DB (one transaction, with audit) | Redis (after commit) |
|---|---|---|
| create | insert `api_keys` row | `DB::afterCommit` → `SET` record, synchronously in the request |
| revoke | set `revoked_at`, `revoked_reason='user'` (no-op if already revoked) | `DEL` record |
| rotate | insert new key (`rotated_from_key_id` = old); old key gets `revoked_at` now (`revoked_reason='rotated'`), **or** `expires_at = least(old.expires_at, old_key_expires_at)` | `SET` new record; `DEL` old (revoked) or re-`SET` old with the new `expires_at` |
| consumer delete | soft-delete consumer; revoke all its active keys (`revoked_reason='consumer_deleted'`) | `DEL` each |

- If the synchronous Redis call fails (timeout 500 ms, error), the API still returns success,
  because the DB is the source of truth. It dispatches `SyncApiKeyRecord` (`afterCommit`, `tries =
  10`, backoff `[1, 2, 5, 10, 30, 60, 60, 60, 60, 60]` s, `timeout = 10`), which re-reads the row
  and writes or deletes accordingly (idempotent), and reports `meta.propagation = "pending"`. On
  success `meta.propagation = "synced"`.
- A rolled-back transaction runs no after-commit callback, so Redis is unchanged (KEY-05).
- **Full resync** `api-keys:resync`, scheduled every minute (`withoutOverlapping`): the desired
  set = keys with `revoked_at IS NULL AND (expires_at IS NULL OR expires_at > now())` whose consumer
  and environment are not deleted. `SET` every desired record (overwrite), then
  `SCAN 0 MATCH apikey:* COUNT 500` and `DEL` every key that is not desired. This repairs missed
  writes and removes injected stale records within 60 s (KEY-07).
- Target (ADR-0016 §7): a revoked key is rejected by the gateway ≤ 5 s after the revoke API returns
  2xx. In the normal path it is about one Redis round trip, because there is no cache. Measured by
  PERF-REV-01 / GW-KEY-03, and the observed p50/p95/max are recorded in PROGRESS.md.

#### 13.5.5 Rotation rules
- Request body (openapi `RotateApiKeyRequest`): `{"old_key_expires_at": <RFC 3339> | null,
  "expires_at": <RFC 3339> | null, "name": <string> | omitted}`. `old_key_expires_at` null (the
  default) revokes the old key immediately. Otherwise it must be > now + 60 s and ≤ now + 7 days,
  else 422 `validation_failed` on that field. `expires_at` applies to the new key (same rule as
  create). `name` defaults to the old key's name.
- Only an active key (not revoked, not expired) can be rotated (else 409 `key_not_active`), and only
  once (`rotated_from_key_id` is unique; a second rotate → 409 `key_already_rotated`).

### 13.6 Policy service runtime contract

#### 13.6.1 Configuration (environment variables; refuse to start on any invalid value)
| Variable | Required | Default | Meaning |
|---|---|---|---|
| `APISHIELD_POLICY_SOCKET` | no | `/var/run/apishield-policy/policy.sock` | Socket path. At start, an existing file at this path is removed only if it is a socket; then `listen("unix")` and `chmod 0666`. |
| `APISHIELD_API_KEY_PEPPER` | **yes** | none | §13.5.2 |
| `APISHIELD_POLICY_REDIS_ADDR` | no | `redis:6379` | `host:port` |
| `APISHIELD_POLICY_REDIS_USERNAME` | no | `apishield_policy` | ACL user |
| `APISHIELD_POLICY_REDIS_PASSWORD` | **yes** | none | From `.env` (`REDIS_POLICY_PASSWORD`, generated by `make setup`) |
| `APISHIELD_POLICY_REDIS_TIMEOUT_MS` | no | `100` | Dial, read, write and pool-wait timeout; `1..1000` |
| `APISHIELD_POLICY_REDIS_POOL_SIZE` | no | `64` | `1..1024` |
| `APISHIELD_POLICY_LOG_LEVEL` | no | `info` | `debug`, `info`, `warn`, `error` |

There are no Redis retries (`MaxRetries = 0`). Every Redis call uses
`min(APISHIELD_POLICY_REDIS_TIMEOUT_MS, remaining gRPC deadline)`. The server honours the gRPC
deadline Envoy sends (250 ms). Allowed Go dependencies: `google.golang.org/grpc` (with
`grpc/health`), `github.com/envoyproxy/go-control-plane/envoy` (protos), and
`github.com/redis/go-redis/v9`. Anything else needs the lead's approval (T-SUP-02).
`govulncheck` runs in CI.

#### 13.6.2 Health
- The server registers `grpc.health.v1.Health` on the same socket. Service `""` is `SERVING` once
  the listener is up and the configuration was validated, and `NOT_SERVING` during graceful shutdown
  (SIGTERM: stop accepting, drain for up to 5 s, exit). It does **not** depend on Redis (ADR-0016
  §20).
- `apishield-policy healthcheck` (CLI mode of the same binary, used as the Compose healthcheck):
  dials the socket, calls `Health/Check{service:""}` with a 1 s deadline, exits 0 iff `SERVING`,
  1 otherwise. Compose: `test: ["CMD", "/usr/local/bin/apishield-policy", "healthcheck"]`.

#### 13.6.3 Redis ACL (platform adds to `scripts/setup-secrets.sh`)
```
user apishield_policy on #<sha256 of REDIS_POLICY_PASSWORD> resetkeys %R~apikey:* ~rl:* resetchannels -@all +get +eval +evalsha +incr +pexpire +pttl +ping +hello +client|setinfo
```
- `GET` reads key records. `EVALSHA` runs the rate-limit script, with `EVAL` as the fallback on
  `NOSCRIPT`. Commands called **inside** the script (`INCR`, `PEXPIRE`, `PTTL`) are checked against
  the same ACL, so they are listed. `PING` is for diagnostics. `HELLO` and `CLIENT SETINFO` are
  sent by go-redis v9 during the connection handshake. Whether `+hello`/`+client|setinfo` are needed
  or harmless is **[CI]** (PS-08); the fallback is to set go-redis `DisableIndentity`/protocol 2
  and drop them.
- `%R~apikey:*` makes key records read-only for this user (Redis ≥ 7 key permissions) **[CI]**,
  checked by PS-08: `SET apikey:x …` as `apishield_policy` → NOPERM.
- Redis runs with `maxmemory-policy noeviction` (Phase 1), so counters can never evict key
  records (T-RL-06). When memory is full, `INCR` fails with OOM, which is a 503 (fail closed).

#### 13.6.4 Logging (PS-05, LEAK-02)
JSON lines on stdout, one per decision that is not an allow at `info` level (allows are logged at
`debug`). Fields, exactly: `ts` (RFC 3339 UTC), `level`, `msg` (`decision`), `request_id` (from
`attributes.request.http.id`, which Envoy fills from its generated `x-request-id`; **[CI]**, GW-KEY-09;
see the amendment below),
`env`, `route`, `decision` (`allow` | `deny`), `status` (200/401/403/429/503), `reason` (decision
table code, §13.9), `auth`, `key_prefix` (only when the key matched the §13.5.1 grammar; the 8-char
prefix and nothing more), `consumer_id` (only after successful verification), `identity_kind`
(`consumer` | `jwt` | `ip`, never the identity itself), `duration_us`.
**Never logged**: the raw key, any header value, the digest, the pepper, JWT claims or payload,
client IP addresses, the Redis record body, the Redis password.

> **Amendment (gateway, 2026-12-06):** `request_id` is the value of the Envoy-generated `x-request-id` header
> (sent through `allowed_headers`, §13.2), falling back to `attributes.request.http.id` only when the
> header is absent or fails `^[0-9A-Za-z-]{1,64}$`. `attributes.request.http.id` is Envoy's numeric
> stream id, not `x-request-id` (CI run evidence, GW-KEY-09). The gateway request id is the one value
> of a header that is logged; it is generated by Envoy, never by the client. In addition, at `debug`
> only, one `check_request` line per Check lists the header NAMES in the CheckRequest, whether a
> source address was present and the metadata namespaces (never values); it exists so GW-KEY-09 can
> be proven and is covered by the PS-05 canary.

### 13.7 ext_authz contract

#### 13.7.1 CheckRequest fields the policy service reads (and nothing else)
| Field | Use |
|---|---|
| `attributes.context_extensions` | route context, §13.7.2 |
| `attributes.request.http.headers["x-api-key"]` | the API key (the only header used) |
| `attributes.metadata_context.filter_metadata["envoy.filters.http.jwt_authn"].fields["jwt_payload"]` | verified JWT claims `iss`, `sub` (jwt routes with `rl_key_by=consumer` only) |
| `attributes.source.address.socket_address.address` | client IP for `rl_key_by=ip`. With `use_remote_address: true` and `xff_num_trusted_hops: 0` this is the TCP peer; client XFF is ignored (GW-RL-04). That `source` is the downstream remote address is **[CI]**. |
| `attributes.request.http.headers["x-request-id"]` | log correlation only (amendment, see §13.6.4) |
| `attributes.request.http.id` | log correlation fallback only (Envoy stream id) |

It **never** reads `:path`, `:authority`, `host`, the method or any other header to make a
decision (T-GW-04). Route identity comes only from `context_extensions.route`.

#### 13.7.2 `context_extensions` (rendered by Laravel; all values are strings)
| Key | Present | Grammar |
|---|---|---|
| `env` | always | lower-case hyphenated UUID: `^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$` |
| `route` | always | same UUID grammar |
| `auth` | always | `none` \| `api_key` \| `jwt` |
| `rl_policy` | iff a rate-limit policy is attached | UUID grammar |
| `rl_limit` | same | decimal, no leading zero, `1..100000` |
| `rl_window_s` | same | decimal, no leading zero, `1..86400` |
| `rl_key_by` | same | `consumer` \| `ip` |

The context is **invalid** (→ 503, reason `context_invalid`) if a key is missing or unknown, a value
breaks its grammar, only some of the four `rl_*` keys are present, `auth=none` comes without
`rl_*` (ext_authz should have been disabled), or `rl_key_by=consumer` comes with `auth=none`.
Laravel validation makes these states unreachable (422 `rate_limit_requires_auth`), so a hit
means a renderer bug, and failing closed is correct.

#### 13.7.3 JWT payload
`jwt_authn` writes the verified payload only after successful verification **[V: "successfully
verified JWT payloads will be written"]**, and clients cannot write dynamic metadata. Identity
`jwt` = (`iss`, `sub`), both non-empty JSON strings. Exact metadata path **[CI]** (GW-RL-09, see
§13.4.6).

#### 13.7.4 CheckResponse
The gRPC `status` code decides: `OK` allows; "any other status indicates the request should be
denied" **[V]**.

**Allow** (`status.code = 0`, `ok_response`):
- `headers`: on `auth=api_key` exactly one
  `{"header":{"key":"x-apishield-consumer-id","value":"<consumer uuid>"},"append_action":"OVERWRITE_IF_EXISTS_OR_ADD"}`.
  No other header is ever set. The name is fixed and the value is a validated UUID (PS-04, T-PS-09).
- `headers_to_remove`: `["x-api-key"]` on `auth=api_key` **[V field]**.
- No `response_headers_to_add`, no `dynamic_metadata`.
  > **Amendment (Phase 4, §14.13):** an allowed `auth=api_key` check also sets
  > `CheckResponse.dynamic_metadata = {"consumer_id": "<uuid>"}` for telemetry attribution.

**Deny** (`status.code = 7` PERMISSION_DENIED for 403/429, `16` UNAUTHENTICATED for 401, `14`
UNAVAILABLE for 503; `denied_response`):
| Case | `denied_response.status.code` | headers | body |
|---|---|---|---|
| unauthenticated (missing, malformed, unknown, revoked, expired key; token without `sub` where needed) | `Unauthorized` (401) | `content-type: application/json` | `{"error":{"code":"unauthorized"}}` |
| over rate limit | `TooManyRequests` (429) | `content-type: application/json`, `retry-after: <n>` | `{"error":{"code":"rate_limited"}}` |
| could not decide (Redis error or timeout, invalid context, missing JWT metadata, internal error) | `ServiceUnavailable` (503) | `content-type: application/json` | `{"error":{"code":"unavailable"}}` |

The default denied status would be 403 **[V]**, so the status is always set explicitly. The policy
service never returns 403 itself (403 comes from RBAC and from `jwt_authn`'s missing requirement).
Envoy turns the denial into a local reply. Whether the §3 `local_reply_config.body_format` then
replaces the body (expected: `{"error":{"code":"gateway_error","request_id":…,"status":…}}`), and
whether `retry-after` survives, is **[CI]** (GW-RL-01, GW-KEY-02). Tests accept exactly one of
the two bodies above per status and must record which one. Neither may contain internal detail.
A gRPC transport error or timeout is not a CheckResponse: Envoy answers `status_on_error` = 503.

### 13.8 Rate limiting (FR-07)

- **Algorithm**: fixed windows aligned to the Unix epoch. `window_ms = rl_window_s × 1000`,
  `now_ms` = policy-service wall clock (Unix ms), `window_start = floor(now_ms / window_ms) × window_ms`,
  `ttl_ms = window_start + window_ms − now_ms` (≥ 1).
- **Identity** (`identity_kind`, raw identity):
  - `rl_key_by=consumer`, `auth=api_key` → (`consumer`, consumer UUID string, lower-case hyphenated);
  - `rl_key_by=consumer`, `auth=jwt` → (`jwt`, `<decimal byte length of iss>:<iss><sub>`, which
    is length-prefixed, so no (iss, sub) pair can collide with another);
  - `rl_key_by=ip` → (`ip`, `netip.Addr.Unmap().String()` of the source address, so an
    IPv4-mapped IPv6 peer counts as its IPv4 address). An unparseable source → 503 `context_invalid`.
- **Key** (RL-U-01): `rl:v1:{env}:{route}:{rl_policy}:{identity_kind}:{hex(sha256(raw identity))}:{window_start}`.
  Every component is a fixed-grammar UUID, enum, 64-hex or decimal value containing no `:`, so the
  key is collision-proof without escaping. The route ID is part of the key, so path variants of one
  route share a bucket (GW-RL-05) and two routes sharing a policy do not.
- **Script** (loaded once, run with `EVALSHA`, falling back to `EVAL` on `NOSCRIPT`; `KEYS[1]` = key,
  `ARGV[1]` = `ttl_ms`):
```lua
local c = redis.call('INCR', KEYS[1])
if c == 1 then redis.call('PEXPIRE', KEYS[1], ARGV[1]) end
local t = redis.call('PTTL', KEYS[1])
if t < 0 then
  redis.call('PEXPIRE', KEYS[1], ARGV[1])
  t = tonumber(ARGV[1])
end
return {c, t}
```
  The script runs atomically, so concurrent requests get distinct counts (GW-RL-02, tolerance 0).
  The `t < 0` branch repairs a counter that lost its TTL (RL-U-02).
- **Decision**: allow iff `c ≤ rl_limit`. Otherwise 429 with
  `retry-after = max(1, ceil(t / 1000))` (integer seconds ≤ the remaining window, GW-RL-01).
  Denied requests still increment the counter (the counter counts attempts in the window), which
  keeps the script single-step. This is documented behaviour, not a refund scheme.
- **Burst semantics** (GW-RL-06, T-RL-04): a client can send `rl_limit` requests at the end of one
  window and `rl_limit` more at the start of the next, so **up to 2 × rl_limit within any interval
  of length `rl_window_s`**. Windows are aligned to the epoch, so all identities share boundaries.
- **Ordering**: authentication runs before counting, so unauthenticated requests never consume a
  consumer bucket. Failed authentication does not count against an IP bucket either. A
  failed-authentication limiter is out of scope (GW-KEY-05).
- **Clock**: a single policy-service instance uses one clock. Multiple instances would need synced
  clocks or Redis `TIME`; that is out of scope for Phase 3 and recorded here.

### 13.9 Policy service decision table (PS-01: one unit test per row, plus a fault-injecting Redis)

Evaluated top to bottom; the first terminal row wins.

| # | Condition | Status | `reason` (log) |
|---|---|---|---|
| 1 | `context_extensions` invalid (§13.7.2) | 503 | `context_invalid` |
| 2 | `auth=api_key` and `x-api-key` absent or empty | 401 | `key_missing` |
| 3 | `auth=api_key` and the value does not match the §13.5.1 regex (includes comma-joined duplicates, whitespace, wrong length) | 401 | `key_malformed` |
| 4 | `auth=api_key` and `env_tag` ≠ last 8 hex of context `env` | 401 | `key_wrong_environment` |
| 5 | `auth=api_key`: Redis `GET apikey:{env}:{prefix}` errors or times out | 503 | `redis_unavailable` |
| 6 | record absent | 401 | `key_unknown` |
| 7 | record malformed, `v` ≠ 1, `revoked` ≠ false, `env` ≠ context `env`, or `pepper_version` ≠ 1 | 401 | `key_record_invalid` |
| 8 | `ConstantTimeCompare(hmac(pepper, key), hexdecode(record.digest))` fails | 401 | `key_digest_mismatch` |
| 9 | `expires_at` not null and `expires_at ≤ now` (seconds) | 401 | `key_expired` |
| 10 | `auth=jwt` and `rl_key_by=consumer` and metadata payload missing | 503 | `jwt_metadata_missing` |
| 11 | `auth=jwt` and `rl_key_by=consumer` and `iss` or `sub` missing, empty or not a string | 401 | `jwt_identity_missing` |
| 12 | no `rl_*` keys (only `auth=api_key` gets here) | 200 allow | `ok` |
| 13 | `rl_key_by=ip` and the source address does not parse | 503 | `context_invalid` |
| 14 | rate-limit script error or timeout (including Redis OOM) | 503 | `redis_unavailable` |
| 15 | `c > rl_limit` | 429 | `rate_limited` |
| 16 | otherwise | 200 allow | `ok` |
| — | any panic or unexpected error (recovered per request) | 503 | `internal_error` |

Rows 2–9 return the **same** 401 response for every reason (GW-KEY-02, T-PS-04). The reason
appears only in the policy-service log. The HMAC is computed and compared even when the lookup is
the only remaining step, so rows 6–8 do not leak which part failed beyond timing at Redis-lookup
granularity (GW-KEY-06 records it).

### 13.10 Gateway responses that do not come from the policy service

| Situation | Status | Producer |
|---|---|---|
| IP denied by an ip policy | 403 | `rbac` |
| JWT missing, malformed, bad signature, expired beyond skew, `alg` not allowed, unknown `kid`, wrong `iss` | 401 (+ `www-authenticate: Bearer …`) | `jwt_authn` ("A request failing the verification process will receive a 401" **[V]**) |
| JWT audience not allowed | 401 or 403 **[CI]** (the docs do not say; GW-JWT-05 records which and asserts never 2xx) | `jwt_authn` |
| jwt route whose requirement is not loaded | 403 **[V]** | `jwt_authn` |
| valid CORS preflight | 200 with CORS headers, never reaches the upstream | `cors` |
| ext_authz unreachable or timed out (> 250 ms) | 503 | `ext_authz` `status_on_error` |
| no healthy upstream / connect failure | 503 | router |
| upstream slower than `request_timeout_ms` | 504 | router |

All local replies carry the §3 `local_reply_config` body. That `rbac`, `jwt_authn` and `cors`
denials are rewritten by it is **[CI]** (GW-LEAK-01 extended to Phase 3).

### 13.11 Worked example (CFG-04 golden fixture for renderer version 2)

One environment, three routes: an api_key route with a consumer rate limit, a jwt route with
retries, and an ip + cors route. All IDs below are fixture values.

Spec-level input:
- Environment `01938f4e-1a00-7000-8000-00000000a003`, host `dev.storefront.acme.localhost`.
- Service `…b003`: connect 2000 ms, request 15000 ms, targets `upstream-rest-a:8080` w50 and
  `upstream-rest-b:8080` w50, `health_check = {"path":"/healthz","interval_seconds":10,"timeout_ms":1000,"healthy_threshold":2,"unhealthy_threshold":3}`.
- JWT issuer `…e001`: issuer `https://idp.example.com/`, audiences `["storefront-api"]`,
  algorithms `["RS256"]`, clock skew 60, stored JWKS = one RSA key (`kid` `k1`, `alg` `RS256`,
  2048-bit modulus as below, `e` `AQAB`).
- Policy `…d001` rate_limit `{"requests":100,"window_seconds":60,"key_by":"consumer"}`.
- Policy `…d002` ip `{"allow":["10.0.0.0/8","172.16.0.0/12","192.168.0.0/16"],"deny":["172.30.1.0/24"]}`.
- Policy `…d003` cors `{"allow_origins":["https://app.example.com"],"allow_methods":["GET"],"allow_headers":["content-type"],"expose_headers":["x-request-id"],"max_age_seconds":600,"allow_credentials":false}`.
- Route `…c010`: methods `[GET, POST]`, prefix `/v1/items`, priority 0, `auth=api_key`, policies `[d001]`.
- Route `…c011`: methods `[GET]`, prefix `/v1/echo`, priority 0, `auth=jwt` (issuer e001), `retries = {"num_retries":2,"per_try_timeout_ms":2000}`.
- Route `…c012`: methods `[GET, OPTIONS]`, exact `/v1/status/200`, priority 0, `auth=none`, policies `[d002, d003]`.

Route order (§5.2): c012 (exact) first, then c010 (`/v1/items`, 9 characters) before c011
(`/v1/echo`, 8 characters).

Fragment (pretty-printed for reading; on disk and in `configuration_versions.fragment` it is
canonical compact JSON, 4,396 bytes, digest
`af3f8f69e23ba81ad7d095d9dcedd540d8390595e5ee6b5456abcd676713d43c`):
```json
{
  "clusters": [
    {
      "@type": "type.googleapis.com/envoy.config.cluster.v3.Cluster",
      "connect_timeout": "2s",
      "dns_lookup_family": "V4_ONLY",
      "health_checks": [
        {
          "healthy_threshold": 2,
          "http_health_check": {
            "path": "/healthz"
          },
          "interval": "10s",
          "no_traffic_interval": "10s",
          "timeout": "1s",
          "unhealthy_threshold": 3
        }
      ],
      "lb_policy": "ROUND_ROBIN",
      "load_assignment": {
        "cluster_name": "svc_01938f4e1a007000800000000000b003",
        "endpoints": [
          {
            "lb_endpoints": [
              {
                "endpoint": {
                  "address": {
                    "socket_address": {
                      "address": "upstream-rest-a",
                      "port_value": 8080
                    }
                  }
                },
                "load_balancing_weight": 50
              },
              {
                "endpoint": {
                  "address": {
                    "socket_address": {
                      "address": "upstream-rest-b",
                      "port_value": 8080
                    }
                  }
                },
                "load_balancing_weight": 50
              }
            ]
          }
        ]
      },
      "name": "svc_01938f4e1a007000800000000000b003",
      "type": "STRICT_DNS"
    }
  ],
  "jwt_providers": [
    {
      "name": "iss_01938f4e1a007000800000000000e001",
      "provider": {
        "audiences": [
          "storefront-api"
        ],
        "claim_to_headers": [
          {
            "claim_name": "sub",
            "header_name": "x-apishield-jwt-sub"
          }
        ],
        "clock_skew_seconds": 60,
        "forward": false,
        "from_headers": [
          {
            "name": "Authorization",
            "value_prefix": "Bearer "
          }
        ],
        "issuer": "https://idp.example.com/",
        "local_jwks": {
          "inline_string": "{\"keys\":[{\"alg\":\"RS256\",\"e\":\"AQAB\",\"kid\":\"k1\",\"kty\":\"RSA\",\"n\":\"sH3BW-jSMNJkcTMLzfbnU8Rgakmx6FnTxepgJnxyDYE2DuojPzhK0ThJsuAJrvTWqmhQJ-S2A3gV6-dW63C4yJahvuU1gxFzWtfKeaKPPXYPn0a6pCyOfSb8EfoXEGskSgN5apMTxGLCRBTRIja1uPLfQDnuHevZKnKRD9sTQXjSW4DDIlDKeVh2iZWvuiWlS-SPksZNaAkY6tZnilk45FoYW48uwgx7BNfthOsdG0oADoWkl2CflYvLSf99V2cEwzqqgsv9cte9Jvjry4UJaor8m4eOB9tzVZbJGQevesg-hpd8rmXKaXk_S_UeMR1LmImVoe-msHYjh5-2Q2GN9Q\",\"use\":\"sig\"}]}"
        },
        "payload_in_metadata": "jwt_payload"
      }
    }
  ],
  "virtual_host": {
    "domains": [
      "dev.storefront.acme.localhost",
      "dev.storefront.acme.localhost:8080"
    ],
    "name": "env_01938f4e1a007000800000000000a003",
    "routes": [
      {
        "match": {
          "headers": [
            {
              "name": ":method",
              "string_match": {
                "safe_regex": {
                  "regex": "^(GET|OPTIONS)$"
                }
              }
            }
          ],
          "path": "/v1/status/200"
        },
        "name": "rt_01938f4e1a007000800000000000c012",
        "route": {
          "cluster": "svc_01938f4e1a007000800000000000b003",
          "timeout": "15s"
        },
        "typed_per_filter_config": {
          "envoy.filters.http.cors": {
            "@type": "type.googleapis.com/envoy.extensions.filters.http.cors.v3.CorsPolicy",
            "allow_credentials": false,
            "allow_headers": "content-type",
            "allow_methods": "GET",
            "allow_origin_string_match": [
              {
                "exact": "https://app.example.com"
              }
            ],
            "expose_headers": "x-request-id",
            "forward_not_matching_preflights": true,
            "max_age": "600"
          },
          "envoy.filters.http.ext_authz": {
            "@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute",
            "disabled": true
          },
          "envoy.filters.http.rbac": {
            "@type": "type.googleapis.com/envoy.extensions.filters.http.rbac.v3.RBACPerRoute",
            "rbac": {
              "rules": {
                "action": "ALLOW",
                "policies": {
                  "ip": {
                    "permissions": [
                      {
                        "any": true
                      }
                    ],
                    "principals": [
                      {
                        "and_ids": {
                          "ids": [
                            {
                              "or_ids": {
                                "ids": [
                                  {
                                    "remote_ip": {
                                      "address_prefix": "10.0.0.0",
                                      "prefix_len": 8
                                    }
                                  },
                                  {
                                    "remote_ip": {
                                      "address_prefix": "172.16.0.0",
                                      "prefix_len": 12
                                    }
                                  },
                                  {
                                    "remote_ip": {
                                      "address_prefix": "192.168.0.0",
                                      "prefix_len": 16
                                    }
                                  }
                                ]
                              }
                            },
                            {
                              "not_id": {
                                "or_ids": {
                                  "ids": [
                                    {
                                      "remote_ip": {
                                        "address_prefix": "172.30.1.0",
                                        "prefix_len": 24
                                      }
                                    }
                                  ]
                                }
                              }
                            }
                          ]
                        }
                      }
                    ]
                  }
                }
              }
            }
          }
        }
      },
      {
        "match": {
          "headers": [
            {
              "name": ":method",
              "string_match": {
                "safe_regex": {
                  "regex": "^(GET|POST)$"
                }
              }
            }
          ],
          "path_separated_prefix": "/v1/items"
        },
        "name": "rt_01938f4e1a007000800000000000c010",
        "request_headers_to_remove": [
          "x-api-key"
        ],
        "route": {
          "cluster": "svc_01938f4e1a007000800000000000b003",
          "timeout": "15s"
        },
        "typed_per_filter_config": {
          "envoy.filters.http.ext_authz": {
            "@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute",
            "check_settings": {
              "context_extensions": {
                "auth": "api_key",
                "env": "01938f4e-1a00-7000-8000-00000000a003",
                "rl_key_by": "consumer",
                "rl_limit": "100",
                "rl_policy": "01938f4e-1a00-7000-8000-00000000d001",
                "rl_window_s": "60",
                "route": "01938f4e-1a00-7000-8000-00000000c010"
              }
            }
          }
        }
      },
      {
        "match": {
          "headers": [
            {
              "name": ":method",
              "string_match": {
                "exact": "GET"
              }
            }
          ],
          "path_separated_prefix": "/v1/echo"
        },
        "name": "rt_01938f4e1a007000800000000000c011",
        "route": {
          "cluster": "svc_01938f4e1a007000800000000000b003",
          "retry_policy": {
            "num_retries": 2,
            "per_try_timeout": "2s",
            "retry_on": "5xx,reset,connect-failure"
          },
          "timeout": "15s"
        },
        "typed_per_filter_config": {
          "envoy.filters.http.ext_authz": {
            "@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute",
            "disabled": true
          },
          "envoy.filters.http.jwt_authn": {
            "@type": "type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.PerRouteConfig",
            "requirement_name": "iss_01938f4e1a007000800000000000e001"
          }
        }
      }
    ]
  }
}
```

Composition with only this environment: input line
`01938f4e-1a00-7000-8000-00000000a003:af3f8f69e23ba81ad7d095d9dcedd540d8390595e5ee6b5456abcd676713d43c\n`,
composition digest = `version_info` of all three files =
`f4a8d07b5a228be10d47718bec864e670e0d4bfcee5d6bc014f27746d94ba7eb`.

`jwt.json` (pretty-printed; canonical bytes sha256 `d573a29b8772671e34bfa5d359a99d6817c649b9dc301d330d1bbb2af306c291`):
```json
{
  "resources": [
    {
      "@type": "type.googleapis.com/envoy.config.core.v3.TypedExtensionConfig",
      "name": "envoy.filters.http.jwt_authn",
      "typed_config": {
        "@type": "type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication",
        "providers": {
          "iss_01938f4e1a007000800000000000e001": {
            "audiences": [
              "storefront-api"
            ],
            "claim_to_headers": [
              {
                "claim_name": "sub",
                "header_name": "x-apishield-jwt-sub"
              }
            ],
            "clock_skew_seconds": 60,
            "forward": false,
            "from_headers": [
              {
                "name": "Authorization",
                "value_prefix": "Bearer "
              }
            ],
            "issuer": "https://idp.example.com/",
            "local_jwks": {
              "inline_string": "{\"keys\":[{\"alg\":\"RS256\",\"e\":\"AQAB\",\"kid\":\"k1\",\"kty\":\"RSA\",\"n\":\"sH3BW-jSMNJkcTMLzfbnU8Rgakmx6FnTxepgJnxyDYE2DuojPzhK0ThJsuAJrvTWqmhQJ-S2A3gV6-dW63C4yJahvuU1gxFzWtfKeaKPPXYPn0a6pCyOfSb8EfoXEGskSgN5apMTxGLCRBTRIja1uPLfQDnuHevZKnKRD9sTQXjSW4DDIlDKeVh2iZWvuiWlS-SPksZNaAkY6tZnilk45FoYW48uwgx7BNfthOsdG0oADoWkl2CflYvLSf99V2cEwzqqgsv9cte9Jvjry4UJaor8m4eOB9tzVZbJGQevesg-hpd8rmXKaXk_S_UeMR1LmImVoe-msHYjh5-2Q2GN9Q\",\"use\":\"sig\"}]}"
            },
            "payload_in_metadata": "jwt_payload"
          }
        },
        "requirement_map": {
          "iss_01938f4e1a007000800000000000e001": {
            "provider_name": "iss_01938f4e1a007000800000000000e001"
          }
        }
      }
    }
  ],
  "version_info": "f4a8d07b5a228be10d47718bec864e670e0d4bfcee5d6bc014f27746d94ba7eb"
}
```

What happens at the gateway (G-level expectations for the three routes):

| Request | Result |
|---|---|
| `GET /v1/items` with no `X-API-Key` | 401 (policy, row 2) |
| `GET /v1/items` with a valid key of a consumer in this environment | 200; upstream sees `x-apishield-consumer-id: <consumer>` and no `x-api-key` |
| the 101st valid request of that consumer within one aligned 60 s window | 429, `retry-after` = seconds left in the window |
| `GET /v1/items` with a key from another environment | 401 (row 4, `key_wrong_environment`) |
| Redis stopped, `GET /v1/items` with a valid key | 503 within about 250 ms |
| `GET /v1/echo` without `Authorization` | 401 (`jwt_authn`) |
| `GET /v1/echo` with a valid RS256 token for `storefront-api` | 200; upstream sees `x-apishield-jwt-sub`, no `Authorization`; ext_authz not called (disabled) |
| `GET /v1/echo?access_token=<valid token>` | 401 (query parameter never read) |
| the same retry policy on a GET route to `/v1/flaky?key=k&fail_first=2` | 200 after 2 retries; the upstream counts 3 calls (GW-UP-06) |
| `GET /v1/status/200` from 172.30.1.5 | 403 (deny wins) |
| `GET /v1/status/200` from 10.1.2.3 | 200 |
| `OPTIONS /v1/status/200` with `Origin: https://app.example.com`, `Access-Control-Request-Method: GET`, from an allowed IP | 200 from the cors filter with `access-control-allow-origin: https://app.example.com`; upstream request count unchanged |
| the same preflight with `Origin: https://evil.example` | not answered by cors; forwarded (route has `auth=none`), no CORS headers in the response |

Which client address the Docker port mapping presents to Envoy on OrbStack and on the CI runner
(bridge gateway, or the real loopback) decides which CIDRs a G test must use. **[CI]**: GW-IP-01
first records the observed `remote_ip`, then asserts against CIDRs built from it.

### 13.12 Renderer upgrade v1 → v2 (one time; UPG-01)

Phase 2 fragments (renderer 1) have no `ExtAuthzPerRoute`. Under the Phase 3 bootstrap their
routes would reach the policy service without context and be denied with 503 (fail closed,
§13.2). Therefore:

1. `php artisan gateway:upgrade-renderer` runs in `gateway-init` **before** `gateway:sync-files`,
   and is idempotent. Under the per-environment publish advisory lock, for every non-deleted
   environment whose **current applied** version has `renderer_version < 2`:
   - upgrade its `spec` to schema_version 2 (DOMAIN_MODEL §6.10 defaults: `auth=none`, no policies,
     no issuers, `health_check=null`, `retries=null`) and render with renderer 2;
   - insert a configuration version with `source='publish'`, `created_by_user_id = NULL` (system),
     `note = 'renderer upgrade to v2'`, and a `queued` deployment with `requested_by_user_id = NULL`;
   - write audit `configuration.published` with actor `system`.
   Draft state (services, routes) is not touched.
2. horizon then reconciles them normally (§8.2). Until each is applied, that environment's routes
   answer 503. This window is seconds and fail closed, and it is documented in PROGRESS.md.
3. Rollback to any version, including a schema_version 1 version, upgrades the spec the same way
   and renders with the **current** renderer. Rollback never re-uses old fragment bytes.
4. Environments whose applied version is the empty fragment need nothing.

### 13.13 Sources (Envoy v1.40.2 docs, fetched 2026-12-06) and [CI] checklist

- jwt_authn (`JwtProvider`, `JwtAuthentication`, `PerRouteConfig`, `from_headers` defaults,
  `payload_in_metadata`, `claim_to_headers`, `clock_skew_seconds`, 401 on failure, 403 on a missing
  requirement): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/jwt_authn/v3/config.proto
- ext_authz (`failure_mode_allow`, `status_on_error` default 403, `allowed_headers` gRPC vs HTTP,
  `metadata_context_namespaces`, `clear_route_cache`, `ExtAuthzPerRoute`, `CheckSettings` merge):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/ext_authz/v3/ext_authz.proto
- CheckResponse, `DeniedHttpResponse`, `OkHttpResponse.headers_to_remove`:
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/service/auth/v3/external_auth.proto
- AttributeContext (`context_extensions`, `metadata_context`, `source`, lower-case header keys):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/service/auth/v3/attribute_context.proto
- ECDS (stats `extension_config_discovery.http_filter.<name>.config_reload|config_fail`, 500 when
  the config is missing): https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/overview/extension
- `ExtensionConfigSource` (`default_config`, `apply_default_config_without_warming`, `type_urls`),
  `PathConfigSource`: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/core/v3/config_source.proto
- RBAC filter (absent `rules` = no enforcement, `RBACPerRoute`):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/rbac/v3/rbac.proto
- RBAC policy semantics (ALLOW/DENY, `and_ids`/`or_ids`/`not_id`, `remote_ip` vs `direct_remote_ip`):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/rbac/v3/rbac.proto
- CORS (`CorsPolicy` fields, per-route `typed_per_filter_config`, `forward_not_matching_preflights`
  default true): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/cors/v3/cors.proto,
  https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/http/http_filters/cors_filter
- Per-filter config keys = filter config name; disabling per route:
  https://www.envoyproxy.io/docs/envoy/v1.40.2/intro/arch_overview/http/http_filters
- Health checks (required fields, `expected_statuses` default 200, `host` default, `no_traffic_interval` 60 s):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/core/v3/health_check.proto
- `RetryPolicy` (`num_retries` default 1, `per_try_timeout`, `retry_on`), `typed_per_filter_config`,
  deprecated route-level `cors`: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/route/v3/route_components.proto

**Phase 3 [CI] checklist** (each needs a gateway integration test before the Phase 3 gate):
1. Filesystem ECDS: `config_discovery` with `path_config_source` loads `jwt.json`, reloads on
   rename, rejects an invalid file (`config_fail` +1) and keeps the previous config; the per-route
   key is `envoy.filters.http.jwt_authn`; an empty `JwtAuthentication` is valid; the ECDS
   `config_dump` resource name and `version_info`; whether ECDS has `version_text`. (GW-ECDS-01;
   fallback LDS, §13.3)
2. A `pipe` endpoint in a STATIC cluster with HTTP/2; `status_on_error` enum spelling. (OUT-PS-01)
3. A unix socket on a read-only mount accepts connections. (PS-03)
4. The gRPC Check carries only `x-api-key` among client headers (plus which pseudo-headers);
   `attributes.request.http.id` equals the gateway `x-request-id`. (GW-KEY-09)
   > **Amendment (gateway, 2026-12-06):** it does not: `http.id` is the numeric stream id. Fallback
   > applied: `x-request-id` added to `allowed_headers`; the item is now "the Check headers are exactly
   > `x-api-key` + the gateway `x-request-id`, no pseudo-headers, and the policy `request_id` equals the
   > gateway `x-request-id`".
5. `jwt_authn` with no rules and no per-route config is a pass-through. (GW-JWT-12)
6. The JWT payload metadata path `envoy.filters.http.jwt_authn` / `jwt_payload`. (GW-RL-09)
7. `alg` pinning on keys; duplicate `kid` with different `alg`. (GW-JWT-03, GW-JWT-14)
8. The audience-mismatch status (401 or 403). (GW-JWT-05)
9. A route without a CORS policy passes the cors filter untouched. (GW-CORS-06)
10. `local_reply_config` rewrites the bodies of ext_authz, rbac and jwt_authn denials and keeps
    `retry-after`. (GW-RL-01, GW-KEY-02, GW-LEAK-01)
11. `attributes.source` is the downstream remote address. (GW-RL-04)
12. Route-level `request_headers_to_remove` strips `x-api-key` before the upstream. (GW-KEY-10)
13. Health-check warming stays within the observe deadline. (GW-UP-08)
14. Redis ACL: `%R~` read-only key permission; whether `HELLO`/`CLIENT SETINFO` are needed. (PS-08)
15. The client address seen behind the Docker port mapping. (GW-IP-01)

---

## 14. Phase 4: telemetry, request IDs, passthrough, observability

Status: **Phase 4 contract, locked before implementation** (lead decisions in
[ADR-0017](adr/0017-phase4-telemetry-audit-import.md)). §1 to §13 still apply. Where this section
amends them (§3 access log and request id, §11 heartbeat, §13.1 volumes, §13.2 clusters,
§13.7.4 CheckResponse), it says so. Markers: **[V]** = checked on 2026-12-06 against the v1.40.2
docs listed in §14.15; **[CI]** = not verified, so a gateway smoke check (§14.14) must confirm it
before the Phase 4 gate. Each [CI] item names its fallback. Do not "fix" a [CI] item by guessing.

Owners: the **gateway engineer** owns `gateway/envoy/bootstrap.json`, `gateway/telemetry/` (Go
receiver, new module `apishield.local/telemetry`), the policy-service change (§14.13), the smoke
stack, `infrastructure/docker/telemetry/` and `infrastructure/docker/observability/`, and hands the
Compose blocks (§14.11) to the lead. The **backend engineer** owns the DOMAIN_MODEL §7 migrations,
the heartbeat additions (§14.8), the read APIs, retention and import. The **lead** owns
`compose.yaml`, `scripts/setup-secrets.sh` and `scripts/db/ensure-telemetry-role.sh` (§14.9).
There is **no renderer change**: `renderer_version` stays 2 and nothing is republished.

### 14.1 Processes, volumes, sockets, networks (additions to §1 and §13.1)

| Item | Value |
|---|---|
| Telemetry container | `telemetry` (image `apishield/telemetry:local`, static Go binary `/usr/local/bin/apishield-telemetry`, scratch, `USER 65532:65532`, `read_only: true`, `cap_drop: [ALL]`, `no-new-privileges`) |
| Telemetry socket volume | named volume `telemetry-socket`, mounted at `/var/run/apishield-telemetry` in `telemetry` (rw; copy-up gives `65532:65532 0755`, same technique as `policy-socket`) and in `envoy` (**ro**, `nocopy: true`). No other service mounts it. |
| ALS socket | `/var/run/apishield-telemetry/als.sock`, mode `0666` (gRPC, HTTP/2). Access is restricted by the volume. |
| Metrics socket | `/var/run/apishield-telemetry/metrics.sock`, mode `0666` (HTTP/1.1, `GET /telemetry/metrics` only, §14.10.4). Reached only through Envoy's observability listener (§14.2.4). |
| Telemetry networks | `db` only. **No TCP listener of any kind.** |
| Envoy networks | `edge`, `upstreams`, and **`observability`** with the fixed address `172.30.9.2` (§14.2.4). Envoy still never joins `db`, `cache` or `frontend`. |
| Startup | `envoy` does **not** depend on `telemetry` (traffic must never wait for telemetry). `telemetry` depends on `postgres` healthy and `telemetry-db-init` completed. |

### 14.2 Bootstrap changes (normative; amends §3 and §13.2)

#### 14.2.1 Request id (HCM `apishield_http`; adds two fields, keeps the §3 ones)
```json
"generate_request_id": true,
"preserve_external_request_id": false,
"always_set_request_id_in_response": true,
"request_id_extension": {
  "typed_config": {
    "@type": "type.googleapis.com/envoy.extensions.request_id.uuid.v3.UuidRequestIdConfig",
    "pack_trace_reason": false,
    "use_request_id_for_trace_sampling": false
  }
}
```
- Without `always_set_request_id_in_response` the id is returned "only if tracing is forced"
  **[V]**. `pack_trace_reason` "alters the UUID to contain the trace sampling decision" and defaults
  to true **[V]**; it is turned off so the id never changes after generation.
- Whether the response header is also set on local replies (404 unknown host, 401/403/429/503
  denials) is **[CI]** (smoke 18). Fallback: `local_reply_config` mappers add `x-request-id` from
  `%REQ(X-REQUEST-ID)%` (the body already carries it).

#### 14.2.2 Access log (replaces the §3 stdout logger; the `access_log` list is exactly this)
```json
"access_log": [
  {"name": "envoy.access_loggers.http_grpc",
   "typed_config": {
     "@type": "type.googleapis.com/envoy.extensions.access_loggers.grpc.v3.HttpGrpcAccessLogConfig",
     "common_config": {
       "log_name": "apishield_http",
       "transport_api_version": "V3",
       "grpc_service": {"envoy_grpc": {"cluster_name": "apishield_telemetry"}},
       "buffer_flush_interval": "1s",
       "buffer_size_bytes": 16384
     },
     "additional_request_headers_to_log": ["content-type"],
     "additional_response_headers_to_log": ["content-type"]
   }}
]
```
- `log_name` is "returned in `StreamAccessLogsMessage.Identifier`" **[V]**; the receiver rejects a
  stream with any other name (§14.4).
- `buffer_flush_interval` (default 1 s) and `buffer_size_bytes` (soft limit, default 16384; zero
  disables batching) are written explicitly with their default values **[V]**.
- `grpc_service.timeout` is **not** set: the access-log stream is long-lived, and a per-request
  timeout would cut it. `grpc_stream_retry_policy` is not set: it only governs stream
  establishment, and a failed batch is retried on the next flush anyway (§14.3).
- No `filter` (every request is logged once, at stream end: "the HCM will flush exactly one access
  log on stream close" **[V]**). `filter_state_objects_to_log` is exactly `["apishield.client_path"]` (amendment 14.6a); no `custom_tags`.
- `additional_request_headers_to_log` lists only `content-type`; `user_agent` is a built-in field
  **[V]**. `Authorization`, `Cookie`, `X-API-Key` and every other header value are never requested,
  so they never leave Envoy.
- Fields Envoy sends anyway and the receiver discards (§14.6): `downstream_remote_address`,
  `downstream_direct_remote_address`, `referer`, `forwarded_for`, `authority`, the query part of
  `path`, every metadata namespace except the two read in §14.6.
- The JSON shape `{"envoy_grpc":{"cluster_name":…}}` and `@type` are checked by Envoy at start
  (smoke 1).

#### 14.2.3 Static clusters (amends §13.2: `static_resources.clusters` becomes exactly these four)
`apishield_policy` (§13.2, unchanged) plus:
```json
{"name": "apishield_telemetry",
 "type": "STATIC",
 "connect_timeout": "0.250s",
 "typed_extension_protocol_options": {
   "envoy.extensions.upstreams.http.v3.HttpProtocolOptions": {
     "@type": "type.googleapis.com/envoy.extensions.upstreams.http.v3.HttpProtocolOptions",
     "explicit_http_config": {"http2_protocol_options": {}}
   }},
 "load_assignment": {"cluster_name": "apishield_telemetry", "endpoints": [{"lb_endpoints": [
   {"endpoint": {"address": {"pipe": {"path": "/var/run/apishield-telemetry/als.sock"}}}}]}]}},
{"name": "apishield_admin",
 "type": "STATIC",
 "connect_timeout": "0.250s",
 "load_assignment": {"cluster_name": "apishield_admin", "endpoints": [{"lb_endpoints": [
   {"endpoint": {"address": {"pipe": {"path": "/var/run/apishield/envoy-admin.sock"}}}}]}]}},
{"name": "apishield_telemetry_metrics",
 "type": "STATIC",
 "connect_timeout": "0.250s",
 "load_assignment": {"cluster_name": "apishield_telemetry_metrics", "endpoints": [{"lb_endpoints": [
   {"endpoint": {"address": {"pipe": {"path": "/var/run/apishield-telemetry/metrics.sock"}}}}]}]}}
```
- The pipe + HTTP/2 pattern is proven by `apishield_policy` in Phase 3 (OUT-PS-01, PS-03).
- Proxying from a listener to Envoy's **own** admin pipe is **[CI]** (smoke 19). Fallback: drop the
  `/stats/prometheus` route and scrape only `/telemetry/metrics`; Envoy stats stay available to the
  heartbeat job (§14.8).
- These clusters are static, so no rendered route can name them: `apishield_` is not a
  `svc_<hex>` name, and the renderer only emits `svc_` clusters (CFG-16).

#### 14.2.4 Observability listener (new static listener; ADR-0017 §38)
```json
{"name": "apishield_observability",
 "address": {"socket_address": {"address": "172.30.9.2", "port_value": 9902}},
 "per_connection_buffer_limit_bytes": 32768,
 "filter_chains": [{"filters": [{
   "name": "envoy.filters.network.http_connection_manager",
   "typed_config": {
     "@type": "type.googleapis.com/envoy.extensions.filters.network.http_connection_manager.v3.HttpConnectionManager",
     "stat_prefix": "apishield_observability",
     "codec_type": "HTTP1",
     "normalize_path": true,
     "merge_slashes": true,
     "path_with_escaped_slashes_action": "REJECT_REQUEST",
     "server_name": "apishield",
     "server_header_transformation": "OVERWRITE",
     "route_config": {
       "name": "apishield_observability_routes",
       "virtual_hosts": [{
         "name": "observability",
         "domains": ["*"],
         "routes": [
           {"name": "obs_envoy_stats",
            "match": {"path": "/stats/prometheus",
                      "headers": [{"name": ":method", "string_match": {"exact": "GET"}}]},
            "route": {"cluster": "apishield_admin", "timeout": "5s"}},
           {"name": "obs_telemetry_metrics",
            "match": {"path": "/telemetry/metrics",
                      "headers": [{"name": ":method", "string_match": {"exact": "GET"}}]},
            "route": {"cluster": "apishield_telemetry_metrics", "timeout": "5s"}},
           {"name": "obs_deny",
            "match": {"prefix": "/"},
            "direct_response": {"status": 404}}
         ]}]},
     "http_filters": [{"name": "envoy.filters.http.router",
                       "typed_config": {"@type": "type.googleapis.com/envoy.extensions.filters.http.router.v3.Router",
                                        "suppress_envoy_headers": true}}]
   }}]}]}
```
- The listener binds Envoy's fixed address on the internal `observability` network
  (`172.30.9.0/24`, §14.11), so peers on `edge` or `upstreams` cannot reach it. It has no access
  log (its requests never reach telemetry) and no tenant routes.
- `path` matches the path "once the query string is removed", so `/stats/prometheus?filter=…`
  still reaches the read-only stats handler. Admin mutations (`POST /quitquitquit`,
  `/runtime_modify`, `/healthcheck/fail`, …) and dumps (`/config_dump`, `/clusters`) are 404
  (smoke 19).
- Envoy cannot start if `172.30.9.2` is not one of its addresses. Every Compose file that runs
  this bootstrap (including `gateway/envoy/ci/compose.smoke.yaml`) must attach Envoy to the
  `observability` network with that address. That a listener bound to a fixed container address
  works under Docker/OrbStack is **[CI]** (smoke 1). Fallback: bind `0.0.0.0:9902` and add an
  `envoy.filters.network.rbac` filter allowing only `direct_remote_ip` `172.30.9.0/24`.

#### 14.2.5 Naming additions to §4

| Envoy object | Name |
|---|---|
| Access log `log_name` | `apishield_http` |
| Telemetry cluster (static) | `apishield_telemetry` |
| Admin proxy cluster (static) | `apishield_admin` |
| Telemetry metrics cluster (static) | `apishield_telemetry_metrics` |
| Observability listener / route config | `apishield_observability` / `apishield_observability_routes` |

### 14.3 ALS buffering, failure and loss accounting

What Envoy does **[V]** (gRPC access logger and access-log stats docs, §14.15):
- `log()` adds the entry to an in-memory buffer; the buffer is flushed every
  `buffer_flush_interval` or when `buffer_size_bytes` is reached, "whichever comes first". The
  request does not wait for the flush. The server's response "will never be sent", so Envoy never
  waits for an acknowledgement.
- Stats rooted at `access_logs.grpc_access_log.`: `logs_written` ("not dropped"; "does not imply
  the logs have been flushed"), `logs_dropped` ("dropped due to network or application level back
  up"), `grpc_entries_flushed` (written to the gRPC send buffer), `grpc_entries_flush_failed`
  ("stream creation failure or stream above write buffer high-watermark"; such entries "may later
  be counted in `grpc_entries_flushed` if the batch is retried successfully on the next flush
  interval").

What is not documented, and therefore **[CI]** (smoke 11, TEL-12): the size at which a backed-up
buffer starts dropping, and whether entries buffered during an outage are delivered after the
receiver returns. The smoke check records both. The contract does not depend on either: traffic
must keep flowing, and loss must show up in `logs_dropped` and/or `grpc_entries_flush_failed`.

Loss is counted in three places:

| Where | Counter | Visible as |
|---|---|---|
| Envoy | `logs_dropped`, `grpc_entries_flush_failed` | heartbeat → `gateway_nodes.als_*` (§14.8) → `GatewayNodeStatus.access_log.last_loss_at`; Prometheus `/stats/prometheus` |
| Receiver queue | `entries_dropped_queue_full` | `telemetry_ingestion_stats`; `TelemetryStatus.loss_detected`; `/telemetry/metrics` |
| Receiver → Postgres | `entries_dropped_db_error`, `entries_commit_unknown` | same |

Invariant per receiver process (asserted by TEL-06): `entries_received = entries_written +
entries_unattributed + entries_invalid + entries_dropped_queue_full + entries_dropped_db_error +
entries_commit_unknown + (entries still queued)`.

### 14.4 gRPC service contract (telemetry receiver)
- Service: `envoy.service.accesslog.v3.AccessLogService`, RPC `StreamAccessLogs(stream
  StreamAccessLogsMessage) returns (StreamAccessLogsResponse)`, Go package
  `github.com/envoyproxy/go-control-plane/envoy/service/accesslog/v3`. Entry type
  `envoy.data.accesslog.v3.HTTPAccessLogEntry` (`.../envoy/data/accesslog/v3`).
- Also registered on the same socket: `grpc.health.v1.Health` (§14.10.2).
- Per stream: the **first** message must carry `identifier` ("sent only on the first message"
  **[V]**) with `log_name == APISHIELD_TELEMETRY_EXPECTED_LOG_NAME` (default `apishield_http`) and a
  `node.id` matching `^[A-Za-z0-9._-]{1,128}$`. Every message must carry `http_logs`; `tcp_logs`
  is rejected. A violation ends the stream with `InvalidArgument` and `messages_rejected += 1`.
- A message that fails protobuf decoding (for example a string field with invalid UTF-8) ends the
  stream; `messages_rejected += 1`. Envoy opens a new stream on its next flush. Entries already
  enqueued from earlier messages are kept.
- The server never sends a response message. On SIGTERM it stops accepting new streams and closes
  open ones with `OK` after draining (§14.5).
- Server limits: `MaxRecvMsgSize` 4 MiB (Envoy batches are about 16 KiB), `MaxConcurrentStreams`
  64 (Envoy opens about one stream per worker thread).
- The receiver reads each entry once, maps it (§14.6) with a pure function, and then forgets the
  original message. It never logs, persists or forwards the original.

### 14.5 Receiver pipeline
1. **Receive.** For each entry: map (§14.6). Invalid → `entries_invalid += 1`. Otherwise try a
   **non-blocking** send into the bounded queue (capacity `APISHIELD_TELEMETRY_QUEUE_CAPACITY`,
   default 10,000 mapped rows); if full, `entries_dropped_queue_full += 1`. The stream goroutine
   never blocks on the database, so Envoy never sees back-pressure caused by Postgres.
2. **Batch.** One writer goroutine takes up to `APISHIELD_TELEMETRY_BATCH_MAX_ENTRIES` (default
   1,000) or whatever arrived within `APISHIELD_TELEMETRY_BATCH_MAX_WAIT_MS` (default 1,000) of the
   first entry of the batch.
3. **Attribute.** Route ids not in the cache are resolved in one query:
   `SELECT id, environment_id, organization_id FROM routes WHERE id = ANY($1)`. Hits are cached
   (LRU, `APISHIELD_TELEMETRY_ROUTE_CACHE_SIZE`, default 10,000; no expiry, because a route's
   environment never changes and rows are never hard-deleted). Misses are cached negatively for
   60 s. Entries whose route is unknown → `entries_unattributed += 1`, dropped.
4. **Write**, one transaction:
   `BEGIN` → `COPY request_logs (organization_id, environment_id, route_id, service_id, consumer_id,
   jwt_sub, occurred_at, request_id, method, path, path_truncated, has_query, status, status_class,
   duration_us, request_bytes, response_bytes, upstream_attempts, response_flags,
   response_code_details, user_agent, request_content_type, response_content_type) FROM STDIN`
   (binary, pgx `CopyFrom`) → `INSERT … ON CONFLICT … DO UPDATE` into `metric_aggregates` with rows
   pre-aggregated from exactly the copied rows (DOMAIN_MODEL §7.2, §7.3) → upsert-add into
   `telemetry_ingestion_stats` for the current minute (including counters carried over from
   failed attempts) → `COMMIT`.
5. **Failure.** If any step before `COMMIT` fails (or the route lookup fails): `ROLLBACK`, retry the
   same batch after 250 ms, 1 s, 2 s (`APISHIELD_TELEMETRY_DB_RETRIES`, default 3). After the last
   retry: `entries_dropped_db_error += n`, `batches_failed += 1`. If `COMMIT` itself returns an
   error or the connection drops after `COMMIT` was sent: no retry, `entries_commit_unknown += n`
   (a retry could duplicate rows). The queue keeps accepting (and dropping) while the writer
   retries.
6. **Heartbeat.** If no transaction committed in the last 30 s, the writer commits a stats-only
   transaction for the current minute.
7. **Shutdown.** SIGTERM: health `NOT_SERVING`, stop accepting streams, drain the queue for up to
   5 s, commit, exit 0. Entries still queued after 5 s are counted as `entries_dropped_queue_full`
   in the final transaction.

Database client: pgx v5 `pgxpool`, `MaxConns 2`, connect timeout 2 s, `application_name =
apishield-telemetry`, `statement_timeout` from the role (5 s), `sslmode=disable` (internal `db`
network, as for the app). Bucket times use UTC.

### 14.6 Entry → `request_logs` row (field by field)
`e` = `HTTPAccessLogEntry`, `c` = `e.common_properties`, `q` = `e.request`, `r` = `e.response`,
`md(ns)` = `c.metadata.filter_metadata[ns]`. "Truncate n" cuts at a rune boundary to at most n
characters. "Clean" replaces U+0000 with U+FFFD (Postgres text cannot hold NUL). Any value that
fails its rule makes the entry **invalid** unless the rule says NULL.

| Column | Source | Rule |
|---|---|---|
| route_id | `c.route_name` | `^rt_[0-9a-f]{32}$` → UUID (8-4-4-4-12). Empty or other → **unattributed** (not invalid) |
| environment_id, organization_id | `routes` lookup (§14.5 step 3) | unknown id → unattributed |
| service_id | `c.upstream_cluster` | `^svc_[0-9a-f]{32}$` → UUID, else NULL |
| consumer_id | `md("envoy.filters.http.ext_authz")["consumer_id"]` (string) | `^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`, else NULL |
| jwt_sub | `md("envoy.filters.http.jwt_authn")["jwt_payload"]` (struct) `["sub"]` (string) | non-empty → clean, truncate 256; else NULL. No other claim is read |
| occurred_at | `c.start_time` | required; within `[now − 24 h, now + 5 min]` |
| request_id | `q.request_id` | canonical UUID text (36 chars, any version), stored lower-case |
| method | `q.request_method` | `GET HEAD POST PUT DELETE CONNECT OPTIONS TRACE PATCH` → same; `METHOD_UNSPECIFIED` or other → `OTHER` |
| path, has_query | `q.original_path` if non-empty, else `q.path` | `has_query` = the value contains `?`; cut at the first `?` and discard the rest **before any other processing**; result must start with `/` |
| path_truncated | same | clean, truncate 1024; `true` iff truncated |
| status, status_class | `r.response_code` | absent or 0 → `0` / `0`; `100..599` → value / `value / 100`; other → invalid |
| duration_us | `c.duration` | µs, saturated at 2,147,483,647; absent → `c.time_to_last_downstream_tx_byte`; absent → 0 |
| request_bytes | `q.request_body_bytes` | as is |
| response_bytes | `r.response_body_bytes` | as is |
| upstream_attempts | `c.upstream_request_attempt_count` | 0 → NULL ("omitted if never attempted" **[V]**); > 100 → 100 |
| response_flags | `c.response_flags` | table below; codes of the true fields, sorted, comma-joined; none → `''` |
| response_code_details | `r.response_code_details` | empty → NULL; matches `^[A-Za-z0-9_.{}\[\]:,-]{1,128}$` → as is; otherwise `unrecognized` |
| user_agent | `q.user_agent` | empty → NULL; clean, truncate 256 |
| request_content_type | `q.request_headers["content-type"]` | empty → NULL; clean, truncate 128 |
| response_content_type | `r.response_headers["content-type"]` | empty → NULL; clean, truncate 128 |

Response flag codes (Envoy's access-log short codes): `failed_local_healthcheck` LH,
`no_healthy_upstream` UH, `upstream_request_timeout` UT, `local_reset` LR, `upstream_remote_reset`
UR, `upstream_connection_failure` UF, `upstream_connection_termination` UC, `upstream_overflow` UO,
`no_route_found` NR, `delay_injected` DI, `fault_injected` FI, `rate_limited` RL,
`unauthorized_details` (any reason) UAEX, `rate_limit_service_error` RLSE,
`downstream_connection_termination` DC, `upstream_retry_limit_exceeded` URX, `stream_idle_timeout`
SI, `invalid_envoy_request_headers` IH, `downstream_protocol_error` DPE,
`upstream_max_stream_duration_reached` UMSDR, `response_from_cache_filter` RFCF,
`no_filter_config_found` NFCF, `duration_timeout` DT, `upstream_protocol_error` UPE,
`no_cluster_found` NC, `overload_manager` OM, `dns_resolution_failure` DF,
`downstream_remote_reset` DR.

Notes:
- **Which path is logged.** `normalize_path`/`merge_slashes` rewrite `:path` before routing, and a
  route's `prefix_rewrite` rewrites it again before the upstream. `original_path` is the value of
  `x-envoy-original-path` **[V]**, which the router sets on a rewrite; client copies of `x-envoy-*`
  are removed by the early header mutation (§3), so a non-empty value is Envoy's. The logged path is
  therefore the normalized, client-facing path. That `x-envoy-original-path` is set on
  `prefix_rewrite` with `suppress_envoy_headers: true` is **[CI]** (smoke 10). Fallback: log `q.path`
  and document that rewritten routes show the upstream path.
- **Query strings.** The docs do not say whether `path` includes the query; Envoy's `:path` does, so
  the receiver always cuts. A GraphQL `GET /graphql?query=…` is logged as `/graphql` with
  `has_query = true`.
- **Identity.** `consumer_id` and `jwt_sub` come only from dynamic metadata, which clients cannot
  write. The `x-apishield-consumer-id` and `x-apishield-jwt-sub` request headers are never read by
  the receiver.
- **Discarded:** everything not in the table, in particular `downstream_remote_address`,
  `downstream_direct_remote_address`, `forwarded_for`, `referer`, `authority`, `scheme`,
  `tls_properties`, `filter_state_objects`, `custom_tags`, upstream addresses, every other metadata
  namespace and every other JWT claim.

#### 14.6a Amendment (lead, 2026-12-06, from CI run 47627506488): the client path
CI showed the logged path on a `prefix_rewrite` route was the **rewritten** upstream path
(`/v1/echo` for client `/open/echo`). Cause (v1.40.2 `source/common/router/router.cc`): the router
calls `finalizeRequestHeaders(…, !config_->suppress_envoy_headers_)`, so with
`suppress_envoy_headers: true` (§3, kept) `x-envoy-original-path` is never set and ALS
`original_path` is empty; the rewrite also mutates the `:path` the access log records.
- The first `apishield_http` HTTP filter is `envoy.filters.http.set_filter_state` with one value:
  `object_key: apishield.client_path`, `factory_key: envoy.string`,
  `format_string: %PATH(NQ:PATH)%` (path without the query, `omit_empty_values: true`),
  `skip_if_empty: true`, `shared_with_upstream: NONE`. Nothing from it is forwarded upstream.
- The access logger's `common_config.filter_state_objects_to_log` is `["apishield.client_path"]`;
  it arrives as an `Any` wrapping `google.protobuf.StringValue`.
- Path row of the table above becomes: `path` = that value if it is a `StringValue` starting with
  `/`, else `q.original_path`, else `q.path`; cut at the first `?` before anything else.
  `has_query` = the chosen value contained `?` or, when the filter-state value was used, `q.path`
  contains `?`. Every other filter-state object is discarded.
- Decoding failures (§14.4): grpc-go ends the stream with `Internal` (decoding) or
  `ResourceExhausted` (size) before the handler returns; the receiver still counts
  `messages_rejected` and logs `stream_rejected`.
- Proven by smoke check 10 (client path, `has_query`, no canary, no reserved header upstream) and
  the Phase 4 e2e (`/open/echo` logged for a `/v1` rewrite).

#### 14.6b Amendment (lead, 2026-12-06, from CI run 47635816377): how a receiver outage shows
Smoke check 11 stopped the receiver and sent 200 requests: all 200 were answered, none of their
entries arrived after the restart, and Envoy still counted them as
`access_logs.grpc_access_log.grpc_entries_flushed` / `logs_written`. `logs_dropped` and
`grpc_entries_flush_failed` stayed at 0. The counters that moved were the receiver cluster's:
`cluster.apishield_telemetry.upstream_cx_connect_fail` (+8) and `upstream_rq_503` (+8).
- §14.3 and §14.8 are amended: the loss signals are `logs_dropped`, `grpc_entries_flush_failed`
  **and** `cluster.apishield_telemetry.upstream_cx_connect_fail`. The heartbeat stores the third in
  `gateway_nodes.als_connect_fail` (migration `2026_12_06_000510`) and sets `als_last_loss_at` when
  any of the three increases (TEL-12, `GatewayHeartbeatTest`).
- Entries produced while the receiver is down are lost, not re-delivered (0/200 in CI). This is the
  documented availability trade-off: traffic is never blocked by telemetry.
- TEL-13 (Postgres paused) is checked as "no silent loss": rows written + drops counted by the
  receiver = requests sent, with no duplicate `request_id`. Zero drops is valid when one in-flight
  batch holds every entry and commits after the pause.

### 14.7 Request-id rule (TEL-11; amends §3)
One value per request, generated by Envoy (`generate_request_id: true`,
`preserve_external_request_id: false`, Phase 2): a client `x-request-id` is replaced (GW-HDR-07).
With §14.2.1 the same bytes appear in (a) the response header `x-request-id`, (b) the upstream
request header `x-request-id` (Phase 2 behaviour, shown by the REST upstream's `/v1/echo`), (c)
`q.request_id` in the ALS entry and therefore `request_logs.request_id`, (d) the policy-service log
(§13.6.4 amendment), and (e) `error.request_id` in local-reply bodies. TEL-11 asserts (a) = (b) = (c).

### 14.8 Heartbeat additions (backend; amends §11 and §7.1)
The heartbeat's stats query adds
`|access_logs\.grpc_access_log\.(logs_dropped|grpc_entries_flush_failed)` to its regex. On each
successful observation it stores the two values in `gateway_nodes.als_logs_dropped` /
`als_flush_failed`, and sets `als_last_loss_at = now()` when either value is greater than the stored
one. A smaller value (Envoy restarted) replaces the baseline without setting `als_last_loss_at`.
Absent counters (the logger has not been used since Envoy started) leave the columns unchanged.
`GET /environments/{id}/gateway-nodes` exposes only `access_log.last_loss_at` (DOMAIN_MODEL §7.5).

### 14.9 Postgres role `apishield_telemetry` (lead: `scripts/setup-secrets.sh`, `scripts/db/ensure-telemetry-role.sh`)
- `setup-secrets.sh` adds `DB_TELEMETRY_PASSWORD` (`openssl rand -hex 24`) to `.env` if missing,
  for new and existing `.env` files (same upgrade pattern as `REDIS_POLICY_PASSWORD`). It also adds
  `GRAFANA_ADMIN_PASSWORD` for the observability profile.
- The Compose one-shot `telemetry-db-init` (§14.11) runs `scripts/db/ensure-telemetry-role.sh` on
  every `up`, after `migrate` completed, as the Postgres superuser over the `db` network. The
  script reads the password with `\getenv` (never on a command line) and runs:
```sql
-- psql -v ON_ERROR_STOP=1 -d postgres   (\getenv telpw DB_TELEMETRY_PASSWORD; \getenv db APISHIELD_DB)
SELECT format('CREATE ROLE apishield_telemetry LOGIN PASSWORD %L', :'telpw')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'apishield_telemetry') \gexec
ALTER ROLE apishield_telemetry WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT
  NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 8 PASSWORD :'telpw';
ALTER ROLE apishield_telemetry SET statement_timeout = '5s';
ALTER ROLE apishield_telemetry SET search_path = public;
GRANT CONNECT ON DATABASE :"db" TO apishield_telemetry;
-- psql -v ON_ERROR_STOP=1 --single-transaction -d "$APISHIELD_DB"
GRANT USAGE ON SCHEMA public TO apishield_telemetry;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM apishield_telemetry;   -- also revokes column grants
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM apishield_telemetry;
GRANT INSERT ON request_logs TO apishield_telemetry;
GRANT SELECT, INSERT, UPDATE ON metric_aggregates, telemetry_ingestion_stats TO apishield_telemetry;
GRANT SELECT (id, environment_id, organization_id) ON routes TO apishield_telemetry;
```
- The script is idempotent: re-running it re-applies exactly this set and resyncs the password
  from `.env`. Migrations never create roles or grant to this role (`apishield_migrator` has no
  `CREATEROLE`), and `infrastructure/docker/postgres/10-roles.sh` is unchanged.
- `SELECT` on the two upsert tables is required because `ON CONFLICT DO UPDATE` reads the existing
  row (Postgres `INSERT` privileges). `COPY … FROM` needs only `INSERT`. The phase-1 default
  privileges give `apishield_app` `SELECT, INSERT, UPDATE, DELETE` on the new tables, which Laravel
  needs for reads and retention.
- TEL-14 asserts the resulting scope from inside the stack.

### 14.10 Telemetry runtime contract

#### 14.10.1 Configuration (environment variables; refuse to start on any invalid value)
| Variable | Required | Default | Meaning |
|---|---|---|---|
| `APISHIELD_TELEMETRY_ALS_SOCKET` | no | `/var/run/apishield-telemetry/als.sock` | gRPC socket. An existing file is removed only if it is a socket; then `listen("unix")`, `chmod 0666` |
| `APISHIELD_TELEMETRY_METRICS_SOCKET` | no | `/var/run/apishield-telemetry/metrics.sock` | HTTP metrics socket, same rules |
| `APISHIELD_TELEMETRY_DB_HOST` | no | `postgres` | |
| `APISHIELD_TELEMETRY_DB_PORT` | no | `5432` | `1..65535` |
| `APISHIELD_TELEMETRY_DB_NAME` | **yes** | none | `${APISHIELD_DB}` |
| `APISHIELD_TELEMETRY_DB_USER` | no | `apishield_telemetry` | |
| `APISHIELD_TELEMETRY_DB_PASSWORD` | **yes** | none | `${DB_TELEMETRY_PASSWORD}` |
| `APISHIELD_TELEMETRY_EXPECTED_LOG_NAME` | no | `apishield_http` | §14.4 |
| `APISHIELD_TELEMETRY_QUEUE_CAPACITY` | no | `10000` | `100..100000` |
| `APISHIELD_TELEMETRY_BATCH_MAX_ENTRIES` | no | `1000` | `1..5000` |
| `APISHIELD_TELEMETRY_BATCH_MAX_WAIT_MS` | no | `1000` | `100..10000` |
| `APISHIELD_TELEMETRY_DB_RETRIES` | no | `3` | `0..5` |
| `APISHIELD_TELEMETRY_ROUTE_CACHE_SIZE` | no | `10000` | `100..100000` |
| `APISHIELD_TELEMETRY_LOG_LEVEL` | no | `info` | `debug`, `info`, `warn`, `error` |

Allowed Go dependencies: `google.golang.org/grpc` (with `grpc/health`),
`github.com/envoyproxy/go-control-plane/envoy` (protos), `github.com/jackc/pgx/v5`. Pins in
VERSIONS.md (Phase 4). Prometheus text is written with the standard library. Anything else needs
the lead's approval (T-SUP-02). `govulncheck` runs in CI.

#### 14.10.2 Health
`grpc.health.v1.Health` on the ALS socket: service `""` is `SERVING` once both sockets listen and
the configuration is valid, `NOT_SERVING` during shutdown. Health does **not** depend on Postgres
(a database outage shows as `TelemetryStatus.unavailable` and drop counters, not a restart loop).
`apishield-telemetry healthcheck` dials the socket, calls `Health/Check{service:""}` with a 1 s
deadline and exits 0 iff `SERVING`. Compose: `test: ["CMD", "/usr/local/bin/apishield-telemetry", "healthcheck"]`.

#### 14.10.3 Logging (LEAK-01, TEL-02)
JSON lines on stdout: `ts`, `level`, `msg`, plus event fields. Events: `start` (the configuration
without the password), `stream_opened` / `stream_closed` (`node_id`, `entries`), `stream_rejected`
(`reason`), `batch_failed` (`attempt`, `sqlstate`, `constraint` — never the Postgres message or
detail, which can contain row values), `summary` every 60 s (all counters). **Never logged**: any
field of an entry (paths, user agents, identities, request ids), metadata, the password, DSNs.

#### 14.10.4 Metrics endpoint (`metrics.sock`, HTTP/1.1)
`GET /telemetry/metrics` → 200 `text/plain; version=0.0.4`; any other method or path → 404. Metrics,
none with labels except `reason`:
`apishield_telemetry_entries_received_total`, `…_entries_written_total`,
`…_entries_unattributed_total`, `…_entries_invalid_total`,
`…_entries_dropped_total{reason="queue_full"|"db_error"|"commit_unknown"}`,
`…_messages_rejected_total`, `…_batches_written_total`, `…_batches_failed_total`,
`…_queue_depth`, `…_queue_capacity`, `…_streams_active`, `…_last_write_timestamp_seconds`.
No tenant, route, path or identity label exists (TEL-08).

#### 14.10.5 Image (`infrastructure/docker/telemetry/Dockerfile`, build context `gateway/telemetry`)
Same structure as the policy image: `golang:1.27.4-trixie` build stage (`CGO_ENABLED=0`,
`-trimpath -ldflags="-s -w -buildid="`), `scratch` runtime, binary at
`/usr/local/bin/apishield-telemetry`, directory `/var/run/apishield-telemetry` created
`65532:65532 0755` for copy-up, `USER 65532:65532`, `STOPSIGNAL SIGTERM`, no shell, no `EXPOSE`.
A `pgtest` target (CI only) builds the real-Postgres integration test binary (TEL-19).

### 14.11 Compose blocks (gateway hands to the lead)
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

  envoy:                          # additions only
    volumes:
      - type: volume
        source: telemetry-socket
        target: /var/run/apishield-telemetry
        read_only: true
        volume:
          nocopy: true
    networks:
      edge: {}
      upstreams: {}
      observability:
        ipv4_address: 172.30.9.2
    # still no depends_on telemetry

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
`infrastructure/docker/observability/prometheus.yml` (gateway):
```yaml
global: {scrape_interval: 15s, scrape_timeout: 5s}
scrape_configs:
  - job_name: envoy
    metrics_path: /stats/prometheus
    static_configs: [{targets: ["172.30.9.2:9902"]}]
  - job_name: telemetry
    metrics_path: /telemetry/metrics
    static_configs: [{targets: ["172.30.9.2:9902"]}]
```
Grafana provisioning: one Prometheus datasource (`http://prometheus:9090`), one dashboard
(requests by Envoy cluster, telemetry received/written/dropped). Core analytics (dashboard pages,
API) never read Prometheus; with the profile off nothing changes for them (TEL-21).
Whether Grafana's image runs with `read_only: true` and `cap_drop: [ALL]` is **[CI]** (smoke 20);
fallback: drop `read_only` for Grafana only, recorded in COMPOSE_INTEGRATION.

### 14.12 GraphQL and webhook passthrough (FR-13, FR-14)
- GraphQL and webhook upstreams are `http1` services; their routes are ordinary routes (ADR-0017
  §31). Seed (both tenants' dev environments, Phase 2 rows): GraphQL route `/graphql` exact,
  methods `[GET, POST]` (Phase 4 change from `[POST]`); webhook route `/webhooks` prefix, methods
  `[POST]`. Neither has retries (the Phase 3 CHECK forbids retries on POST).
- **Bodies.** No filter reads or buffers request bodies (`ext_authz` `with_request_body` unset,
  §13.2; no `buffer` filter). The body reaches the upstream byte-for-byte for both `Content-Length`
  and `Transfer-Encoding: chunked` requests (GW-FWD-05).
- **Body size.** The gateway sets **no request-body cap** in V1 (ADR-0017 §32). The demo upstreams
  reject bodies over 1 MiB (1,048,576 bytes) with 413; that response passes through the gateway and
  is logged with `request_bytes` (GW-FWD-06). `per_connection_buffer_limit_bytes: 32768` stays a
  flow-control buffer, not a cap. GW-DOS-03 is N/A while no route buffers.
- **Wording (DOC-01).** Docs, seed descriptions and UI call this "GraphQL passthrough" or "HTTP
  routing for GraphQL". Never "GraphQL security", "GraphQL protection", or anything that suggests
  depth, complexity or schema checks (V2).

### 14.13 Policy service change (amends §13.7.4)
On **allow** with `auth=api_key`, the `CheckResponse` adds
`dynamic_metadata = {"consumer_id": "<consumer uuid>"}` (a `google.protobuf.Struct` with one string
field; the same validated UUID as the `x-apishield-consumer-id` header). Envoy emits it in the
namespace `envoy.filters.http.ext_authz` **[V]**. `OkHttpResponse.dynamic_metadata` (deprecated) is
not used. Nothing is added on deny or on other auth modes. That the metadata appears in
`AccessLogCommon.metadata` is **[CI]** (smoke 9). Fallback: add `x-apishield-consumer-id` to
`additional_request_headers_to_log` and read it from `q.request_headers` (safe because the early
header mutation removes client copies, §3); update §14.6 by amendment. PS-01 gains one row
asserting the metadata on allow and its absence on every deny.

### 14.14 Gateway smoke checks (gateway engineer adds `gateway/envoy/ci/smoke-p4.sh`; each prints a `RESULT` line)
Checks 1–3 and 19–21 can run in the stand-alone smoke stack (which must gain the `observability`
network, a Postgres and the telemetry service). Checks 4–18 need Postgres, published configuration
and the backend, so `smoke-p4.sh` also runs in the CI stack job (`compose.ci.yaml`, lead).
1. Envoy starts with the §14.2 bootstrap; `/ready` is 200; no access-log JSON appears on Envoy's
   stdout; the observability listener is bound on `172.30.9.2:9902`.
2. `telemetry` has no TCP listener (a new `apishield-probe tcp-listeners --expect 0` run in the
   container's network namespace reads `/proc/net/tcp` and `/proc/net/tcp6`) and is attached only
   to `db`.
3. Compose inspection: only `telemetry` (rw) and `envoy` (ro) mount `telemetry-socket`; a write
   from the Envoy container into it fails.
4. One request to a published route → within 10 s exactly one `request_logs` row; its `request_id`
   equals the response header and the upstream-echoed `x-request-id` (TEL-11, TEL-01).
5. `GET /v1/echo?api_key=CANARY7f3a…&q=1` → row `path = '/v1/echo'`, `has_query = true`; the canary
   is absent from `request_logs`, telemetry logs and Envoy logs (TEL-02, gateway part).
6. `Authorization: Bearer <canary JWT>`, `Cookie: s=CANARY…`, `X-API-Key: CANARY…` and a canary
   body → no canary in any table or log (TEL-02, TEL-03).
7. Paths with `%0d%0a`, `%1b[31m`, `"},{"x":` and a 4 KiB path → Envoy answers 400 or exactly one
   row per request; the stored path is the literal text, truncated at 1024 with
   `path_truncated = true` (TEL-04, gateway part). Record which encodings Envoy rejects.
8. Unknown Host → no `request_logs` row; `entries_unattributed` increased (TEL-07).
9. api_key route → `consumer_id` = the key's consumer; open route with a client
   `X-Apishield-Consumer-Id` → `consumer_id IS NULL`; jwt route → `jwt_sub` = the token's `sub`
   (TEL-23; [CI] §14.13).
10. `prefix_rewrite` route → logged path is the client path ([CI] §14.6).
11. `docker compose stop telemetry`; 200 requests → all answered by the upstream;
    `logs_dropped + grpc_entries_flush_failed > 0` in Envoy stats; start telemetry → a new request
    is logged within 10 s. Record whether outage entries arrived later (TEL-12; [CI] §14.3).
12. `docker compose pause postgres` for 15 s with traffic → all requests answered; after unpause,
    `entries_dropped_db_error + entries_dropped_queue_full > 0` in stats, no duplicate
    `request_id` in `request_logs` (TEL-13).
13. With `APISHIELD_TELEMETRY_QUEUE_CAPACITY=100`, 20,000 requests at concurrency 200 → receiver
    memory stays under `mem_limit`, `entries_dropped_queue_full > 0`, and the §14.3 invariant holds
    once the queue is empty (TEL-06).
14. 100 × 200 and 37 mixed 4xx/5xx (`/v1/status/{code}`) on one route → 137 rows; summed
    `metric_aggregates.request_count` = 137 with exact per-class counts; `Σ bucket_counts =
    request_count` per row (TEL-09, TEL-19).
15. As `apishield_telemetry`: `SELECT` on `users`, `api_keys`, `audit_logs`, `request_logs`,
    `routes.name` → SQLSTATE 42501; `SELECT id, environment_id, organization_id FROM routes` works;
    `UPDATE`/`DELETE`/`TRUNCATE request_logs` → 42501; `CREATE TABLE` → 42501 (TEL-14).
16. GraphQL `POST /graphql` `{"query":"{ __typename }"}` and `GET /graphql?query=%7B__typename%7D`
    → 200 from `upstream-graphql`; the GET row has `has_query = true` and no query text (GW-FWD-04).
17. `POST /webhooks/github` with a 64 KiB random binary body, once with `Content-Length` and once
    chunked → the upstream's `sha256` equals the client's; a 1 MiB + 1 byte body → 413 from the
    upstream, row `status = 413` (GW-FWD-05, GW-FWD-06).
18. A local reply (unknown Host 404) carries `x-request-id`, equal to `error.request_id` in its
    body ([CI] §14.2.1).
19. From a container on `observability`: `GET /stats/prometheus` → 200 Prometheus text;
    `GET /telemetry/metrics` → 200; `POST /stats/prometheus`, `GET /config_dump`,
    `POST /quitquitquit` → 404 and Envoy stays up. From an upstream container,
    `172.30.9.2:9902` and `envoy:9902` do not connect (TEL-21).
20. `docker compose config` without profiles lists no `prometheus`/`grafana`; with
    `--profile observability`, Grafana binds only `127.0.0.1` and serves its login page (TEL-21).
21. A request line with a raw `0xFF` byte in the path → Envoy 400, or an entry whose message is
    rejected (`messages_rejected + 1`); a following normal request is still logged (TEL-05,
    gateway part). Record which.

### 14.15 Sources (Envoy v1.40.2 docs, fetched 2026-12-06) and [CI] checklist
- gRPC access logger (`HttpGrpcAccessLogConfig`, `CommonGrpcAccessLogConfig`: `log_name`,
  `buffer_flush_interval` default 1 s, `buffer_size_bytes` default 16384 soft limit, zero disables
  batching, `grpc_stream_retry_policy` only for stream establishment, `custom_tags`,
  `additional_request_headers_to_log`): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/access_loggers/grpc/v3/als.proto
- ALS service (`StreamAccessLogsMessage`, identifier only on the first message,
  `StreamAccessLogsResponse` "will never be sent"): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/service/accesslog/v3/als.proto
- Entries (`HTTPAccessLogEntry`, `AccessLogCommon` incl. `metadata`, `route_name`, `duration`,
  `upstream_request_attempt_count`, `ResponseFlags`; `HTTPRequestProperties.path`, `original_path`
  = `x-envoy-original-path`, `request_id`, `request_headers`): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/data/accesslog/v3/accesslog.proto
- Access-log statistics (`access_logs.grpc_access_log.logs_written|logs_dropped|grpc_entries_flushed|grpc_entries_flush_failed`):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/observability/access_log/stats
- Substitution operators (`%PATH(NQ)%`, `%REQ_WITHOUT_QUERY%` deprecated, `%METADATA(ROUTE|VIRTUAL_HOST…)%`,
  no virtual-host-name operator): https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/advanced/substitution_formatter
- HCM (`always_set_request_id_in_response`, `request_id_extension`, `access_log_options`, one log at
  stream close by default): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/network/http_connection_manager/v3/http_connection_manager.proto
- UUID request id (`pack_trace_reason`, `use_request_id_for_trace_sampling`):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/request_id/uuid/v3/uuid.proto
- `CheckResponse.dynamic_metadata` (namespace `envoy.filters.http.ext_authz`; `OkHttpResponse.dynamic_metadata`
  deprecated): https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/service/auth/v3/external_auth.proto
- CustomTag (`value` uses access-log specifiers; considered and rejected for attribution):
  https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/type/tracing/v3/custom_tag.proto

**Phase 4 [CI] checklist** (each needs a smoke check before the Phase 4 gate):
1. Traffic is unaffected with the receiver stopped; which counters move; whether outage entries are
   delivered later. (smoke 11, TEL-12)
2. `always_set_request_id_in_response` on local replies. (smoke 18)
3. `x-envoy-original-path` with `prefix_rewrite` and `suppress_envoy_headers`. (smoke 10)
4. ext_authz dynamic metadata appears in the ALS entry under `envoy.filters.http.ext_authz`. (smoke 9)
5. A listener bound to a fixed container address on OrbStack and the CI runner. (smoke 1)
6. Proxying to Envoy's own admin pipe from a listener. (smoke 19)
7. Raw non-UTF-8 bytes in the path: rejected by Envoy, or a rejected ALS message. (smoke 21)
8. Grafana with `read_only` and no capabilities. (smoke 20)

## 15. Phase 5 amendments (gateway, 2026-12-08)

Implemented in `gateway/envoy/bootstrap.json`; checked by `gateway/envoy/ci/smoke-p5.sh`. Design notes and
sources: `gateway/COMPOSE_INTEGRATION.md` §10.

**15.1 Body cap** (amends §14.12 "Body size", ADR-0017 §32). The gateway rejects request bodies over
10,485,760 bytes (10 MiB).
- `apishield.request_body_cap` (`envoy.filters.http.rbac`, the second HTTP filter after `set_filter_state`)
  denies a request whose `content-length` is in [10485761, 2^63−1) (policy `request_body_over_cap`,
  `rules_stat_prefix: body_cap.`). `local_reply_config.mappers[0]` turns that 403 into 413.
- Bodies without Content-Length pass `apishield.chunked_body_cap` (an `ExtensionWithMatcher` around
  `envoy.filters.http.buffer` with `max_request_bytes: 10485760`, skipped when `content-length` is present,
  placed immediately before the router). They are buffered, then forwarded with Content-Length; over the
  cap the answer is 413 (`request_payload_too_large`).
- Content-Length bodies keep streaming.
- Oversized requests get the generic `gateway_error` 413 with `x-request-id` and are logged with status 413.
  The 413 carries no CORS headers.
- GW-DOS-03 is no longer N/A (smoke P5-01, P5-05). Per-route limits are a renderer follow-up
  (`gateway/COMPOSE_INTEGRATION.md` §10.5).

**15.2 No `x-envoy-*` upstream** (amends §3 Rules). `apishield.strip_envoy_headers`
(`envoy.filters.http.header_mutation`, request `remove_on_match` prefix `x-envoy-`, ignore case) runs after
ext_authz, before the buffer filter and the router. It removes the HCM-set `x-envoy-external-address` (the
TCP peer, equal to the last `x-forwarded-for` entry). Upstreams take the client address from the **last**
XFF entry; earlier entries are client-supplied. Smoke asserts that the reserved headers seen upstream are only
the gateway-set `x-apishield-*` names.

**15.3 Timeouts** (amends §3 limits; security review P5-07).
- HCM `request_timeout: 120s` (disarmed when the request ends or the response starts, so slow responses
  and route timeouts up to 300 s are unaffected).
- `common_http_protocol_options.max_stream_duration: 600s`, `max_connection_duration: 3600s`,
  `http1_safe_max_connection_duration: true`.
- `http_protocol_options.allow_chunked_length: false` and `stream_error_on_invalid_http_message: false`
  are written explicitly (Envoy defaults).
- `request_headers_timeout: 10s` and `stream_idle_timeout: 60s` are unchanged.
- Any increase of the 300 s route-timeout maximum must keep `max_stream_duration ≥ request_timeout +
  max route timeout`.

**15.4 HTTP filter order of `apishield_http`** (amends §13.2 and §14.6a): `set_filter_state`,
`apishield.request_body_cap`, `rbac`, `cors`, `jwt_authn`, `ext_authz`, `apishield.strip_envoy_headers`,
`apishield.chunked_body_cap`, `router`.

**Residual risks.** Concurrent chunked uploads can each hold up to 10 MiB (no overload-manager heap action
yet). A slowly sent Content-Length body streams to the upstream, so the gateway's 120 s timer is proven only
for chunked bodies (P5-11). Clients uploading close to 10 MiB below about 0.7 Mbit/s get 408.

## 16. Phase 6 module 1: webhook signature verification (lead, 2026-12-09)

Status: **locked before implementation** ([ADR-0019](adr/0019-webhook-signature-verification.md)).
§1–§15 still apply; this section amends §13.2 (`allowed_headers`), §13.4.4 (`ext_authz` per route),
§13.4.5 (invariants), §13.6.1 (configuration), §13.6.3 (ACL), §13.7 (Check fields and context) and §13.9
(decision table). Markers as in §13: **[V]** checked against the Envoy v1.40.2 docs on 2026-12-09,
**[CI]** must be proven by a gateway test before the module gate, with the fallback named.
`EnvoyFragmentRenderer::VERSION` stays **2**: a fragment without a `webhook_signature` policy is
byte-identical to before (WH-11 asserts the §13.11 golden fixture and its digest are unchanged).

### 16.1 Bootstrap: a second, dedicated ext_authz filter (amends §13.2 and §15.4)

> **Amendment (lead, 2026-12-09, from CI run 48232355390).** The first version of this section put the
> webhook check into the existing `envoy.filters.http.ext_authz` with a per-route
> `with_request_body {…, pack_as_bytes: true}`. Envoy v1.40.2 honours `pack_as_bytes` only at filter
> level: `ext_authz.cc` sets `pack_as_bytes_` from `config.with_request_body().pack_as_bytes()` and the
> per-route `check_settings.with_request_body` only switches buffering on and sets the size limit, so the
> body arrived in the UTF-8-sanitised `body` field and `raw_body` stayed empty (every delivery →
> `wh_signature_mismatch`). The filter-level fallback would have buffered every ext_authz route unless each
> route opted out. This version uses a separate filter that is disabled by default instead: nothing else
> buffers, and fragments without a webhook policy stay byte-identical.

The listener's `http_filters` gain one filter, **immediately before** `envoy.filters.http.ext_authz`
(§15.4 order becomes: `set_filter_state`, `apishield.request_body_cap`, `rbac`, `cors`, `jwt_authn`,
`apishield.webhook_authz`, `ext_authz`, `apishield.strip_envoy_headers`, `apishield.chunked_body_cap`,
`router`):
```json
{"name": "apishield.webhook_authz",
 "disabled": true,
 "typed_config": {
   "@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthz",
   "grpc_service": {"envoy_grpc": {"cluster_name": "apishield_policy"}, "timeout": "0.250s"},
   "transport_api_version": "V3",
   "failure_mode_allow": false,
   "status_on_error": {"code": "ServiceUnavailable"},
   "allowed_headers": {"patterns": [
     {"exact": "x-request-id"}, {"exact": "x-hub-signature-256"}, {"exact": "stripe-signature"},
     {"exact": "x-slack-signature"}, {"exact": "x-slack-request-timestamp"},
     {"exact": "webhook-id"}, {"exact": "webhook-timestamp"}, {"exact": "webhook-signature"}]},
   "with_request_body": {"max_request_bytes": 4194304, "pack_as_bytes": true},
   "include_peer_certificate": false,
   "clear_route_cache": false
 }}
```
- `disabled: true`: "the filter is disabled by default and must be explicitly enabled by setting per
  filter configuration in the route configuration"; a route-specific config is "a valid way to enable" it
  **[V]** (HCM `HttpFilter.disabled`; arch overview "Route based filter chain"). A route without the key
  never runs it, never buffers and makes no Check.
- `pack_as_bytes: true` at filter level fills `attributes.request.http.raw_body` with the exact bytes
  **[V, source]**. The filter-level `max_request_bytes` is the 4 MiB ceiling; each route lowers it.
- The main `envoy.filters.http.ext_authz` is **unchanged** from §13.2: `allowed_headers` stays exactly
  `x-api-key`, `x-request-id`, no `with_request_body`. GW-KEY-09 is unchanged for it.
- GW-KEY-09 for the webhook filter: the Check's header map is exactly the subset of its
  `allowed_headers` the client sent, plus `x-request-id`, plus `x-envoy-auth-partial-body` (added by Envoy
  on buffered checks **[V, source]**; the policy service ignores it). `x-api-key`, `Authorization`,
  `Cookie` and every other header are absent.
- The policy service's gRPC server sets `MaxRecvMsgSize = 4 259 840` (4 MiB + 64 KiB).
- Order rationale: the signature is checked before the API key and the rate limit, so a bad signature
  never consumes a rate-limit bucket and needs no Redis key lookup (ADR-0019 §9).

### 16.2 Rendering (amends §13.4.4 and §13.4.5)
`EnvoyFragmentRenderer::VERSION` stays 2. The main `envoy.filters.http.ext_authz` entry is rendered
exactly as in §13.4.4 (a webhook policy does not enable it and adds nothing to it). A route with an
attached `webhook_signature` policy `P` additionally gets this `typed_per_filter_config` entry (keys sorted
per §5.1, so it comes first):
```json
"apishield.webhook_authz": {
  "@type": "type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute",
  "check_settings": {
    "context_extensions": {"auth": "none", "env": "<env id>", "route": "<route id>",
                           "wh_policy": "<P id>", "wh_provider": "<provider>", "wh_tolerance_s": "<n>"},
    "with_request_body": {"max_request_bytes": <max_body_bytes>}
  }
}
```
- `wh_tolerance_s` is present iff `provider` ≠ `github`. `auth` is always `"none"` in this context: the
  route's real auth mode is enforced by the main ext_authz / `jwt_authn` as before.
- Per-route `with_request_body` overrides the size (and keeps `allow_partial_message` false) **[V]**;
  `pack_as_bytes` is not rendered per route (ignored there **[V, source]**).
- Over `max_body_bytes` Envoy answers 413 and never calls the policy service **[V]**. Which body the §3
  local reply produces for that 413 is **[CI]** (WH-05; tests accept the `gateway_error` envelope with
  status 413).

New invariants (CFG-16, renderer self-check):
6. `apishield.webhook_authz` present ⇔ a `webhook_signature` policy is attached. Its value has exactly
   `@type` and `check_settings`; `check_settings` has exactly `context_extensions` (exactly `auth` =
   `none`, `env`, `route`, `wh_policy`, `wh_provider` and, iff provider ≠ github, `wh_tolerance_s`) and
   `with_request_body` (exactly `max_request_bytes`, integer 1024..4194304). The main ext_authz entry never
   contains a `wh_*` key or `with_request_body`.
7. `wh_provider` ∈ {`github`, `stripe`, `slack`, `standard_webhooks`}; `wh_tolerance_s` decimal 30..3600.
8. No webhook secret, ciphertext, fingerprint or secret id anywhere in the fragment (WH-07 canary).

### 16.3 Context additions (amends §13.7.2)
| Key | Present | Grammar |
|---|---|---|
| `wh_policy` | in the webhook filter's context only | UUID grammar |
| `wh_provider` | same | `github` \| `stripe` \| `slack` \| `standard_webhooks` |
| `wh_tolerance_s` | iff `wh_policy` present and `wh_provider` ≠ `github` | decimal, no leading zero, `30..3600` |

Invalid (→ 503 `context_invalid`) additionally if: only some `wh_*` keys are present;
`wh_tolerance_s` presence does not match the provider; `auth=none` comes with neither `rl_*` nor `wh_*`;
`wh_*` comes together with `rl_*` or with `auth` ≠ `none` (the renderer never produces that: the two
filters' contexts are disjoint).
The policy service reads one more Check field, `attributes.request.http.raw_body` (bytes), only when
`wh_policy` is present, and never logs it.

### 16.4 Signature schemes (normative; all names lower-case as they arrive in the Check)
Common rules: a header value longer than 4096 bytes is malformed. `ts` is a decimal integer of 1–10
digits without sign or leading zero (Unix seconds). Hex is exactly 64 lower- or upper-case hex digits.
All MACs are HMAC-SHA256 over the bytes below, where `body` is `raw_body` exactly as received.

| Provider | Required headers | Candidate signatures | Signed bytes | HMAC key |
|---|---|---|---|---|
| `github` | `x-hub-signature-256` | the value must be `sha256=` + hex (one value; a comma-joined duplicate is malformed) | `body` | the secret string's bytes |
| `stripe` | `stripe-signature` | split on `,`; each element split at its first `=`; exactly one `t` (= `ts`); every `v1` must be hex; other keys (`v0`, `secret`, `destination`, `payload`, …) ignored; ≥ 1 `v1`, ≤ 8 | `ts` + `.` + `body` | the secret string's bytes (the whole `whsec_…`) |
| `slack` | `x-slack-request-timestamp` (= `ts`), `x-slack-signature` | the value must be `v0=` + hex | `v0:` + `ts` + `:` + `body` | the secret string's bytes |
| `standard_webhooks` | `webhook-id` (1–256 bytes, printable ASCII, no space, no `.`), `webhook-timestamp` (= `ts`), `webhook-signature` | split on single spaces; an empty element (double space, leading/trailing space) or an element without a comma is malformed; elements `v1,<base64>` (std alphabet, padded, decodes to 32 bytes) are candidates; other versions ignored; ≥ 1 `v1`, ≤ 8 | `id` + `.` + `ts` + `.` + `body` | base64-decode of the secret after `whsec_` (24..64 bytes) |

Missing required header or empty value → `wh_signature_missing`. Any other grammar failure →
`wh_signature_malformed`. Comparison: for every (usable secret, candidate) pair compute the MAC and
`hmac.Equal` it with the candidate; no early exit; allow iff any pair matched (WH-02). The matched MAC is
the replay identity.

### 16.5 Redis record (runtime state, never in snapshots)
- Key `whsec:{environment_id}:{policy_id}` (lower-case hyphenated UUIDs). Written through the `runtime`
  connection (prefix `''`, §13.5.3).
- Value, canonical JSON with exactly these members:
```json
{"env":"<uuid>","policy":"<uuid>","provider":"<provider>","secrets":[{"id":"<uuid>","key":"<base64>","not_after":<unix seconds>|null}],"v":1}
```
  `secrets` has 1 or 2 entries, sorted by `id`: every secret of the policy that is not revoked and whose
  `expires_at` is null or in the future. `not_after` = `expires_at` in Unix seconds (rounded down) or null.
- `key` = standard base64 (padded) of `nonce(12) ‖ ciphertext ‖ tag(16)`, AES-256-GCM with key
  `APISHIELD_WEBHOOK_SECRET_KEY` and AAD `apishield:whsec:v1:{env}:{policy}:{secret id}`; plaintext =
  the secret string's UTF-8 bytes. A fresh random nonce per write.
- Written with plain `SET` (no expiry); the policy service checks `not_after` itself, and the resync
  drops expired entries. When a policy has no usable secret, or is deleted, the record is deleted.
- The policy service accepts a record only with exactly these members and types, `v` = 1, `env` and
  `policy` equal to the context, `provider` equal to `wh_provider`, 1..2 secrets each with a UUID `id`,
  base64 `key` of 29..1024 decoded bytes and `not_after` null or integer. Anything else →
  `wh_record_invalid` (401).

Cross-language test vector (normative; the backend's PHP sealer test and the policy service's Go opener
test both assert it, with the nonce injected):

| Input | Value |
|---|---|
| `APISHIELD_WEBHOOK_SECRET_KEY` | `000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f` |
| env / policy / secret id | `0190a1b2-0000-7000-8000-000000000001` / `…0002` / `…0003` (same prefix) |
| nonce | `a0a1a2a3a4a5a6a7a8a9aaab` |
| plaintext (GitHub's documented example secret) | `It's a Secret to Everybody` |
| AAD | `apishield:whsec:v1:0190a1b2-0000-7000-8000-000000000001:0190a1b2-0000-7000-8000-000000000002:0190a1b2-0000-7000-8000-000000000003` |
| `key` | `oKGio6Slpqeoqaqrr2xbXmWqIuwHBvW2c1q0sVDpL3XgziAD+Hc4ZCAh+t3G8vXr6Yok56g9` |
| fingerprint (DOMAIN_MODEL §8.2) | `98f9487c` |
| GitHub signature of body `Hello, World!` with that secret (GitHub's published vector) | `sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17` |

Write paths (backend; same shape as §13.5.4): create, rotate, revoke, policy delete and environment
delete rebuild the record from the DB after commit (`SET` or `DEL`), synchronously with a 500 ms timeout,
falling back to `SyncWebhookSecretRecord` (`afterCommit`, tries 10, the §13.5.4 backoff) and
`meta.propagation = "pending"`. `webhook-secrets:resync` runs every minute (`withoutOverlapping`):
`SET` every desired record, then `SCAN 0 MATCH whsec:* COUNT 500` and `DEL` the rest.

### 16.6 Configuration and ACL (amends §13.6.1 and §13.6.3)
- New required variable for `policy`, `backend`, `horizon` and `scheduler`:
  `APISHIELD_WEBHOOK_SECRET_KEY`, exactly 64 lower-case hex characters (32 bytes). Generated by
  `scripts/setup-secrets.sh` only when absent from `.env` (never rotated by setup). Both Laravel and the
  policy service refuse to start without a valid value. Never in the DB, snapshots, logs, Redis or API.
- ACL line for `apishield_policy` becomes:
```
user apishield_policy on #<sha256> resetkeys %R~apikey:* %R~whsec:* ~rl:* resetchannels -@all +get +eval +evalsha +incr +pexpire +pttl +ping +hello +client|setinfo (~whreplay:* +set)
```
  The `(~whreplay:* +set)` selector (Redis ≥ 7) allows `SET` on replay keys only, so `SET rl:x` stays
  NOPERM as in Phase 3 (amendment from the gateway review, 2026-12-09).
  `setup-secrets.sh` rewrites this one line in an existing `.secrets/redis.acl` (it is derived from
  `REDIS_POLICY_PASSWORD`, so rewriting it changes no credential) and leaves every other line untouched.
  PS-08 adds: `SET whsec:x …`, `SET apikey:x …` and `SET rl:x …` as `apishield_policy` → NOPERM;
  `SET whreplay:x 1 NX PX 1000` → OK.

### 16.7 Decision table rows (amends §13.9)
Inserted after row 11 and before row 12, evaluated only when `wh_policy` is present (in practice only in
Checks from `apishield.webhook_authz`, whose context is `auth=none` with no `rl_*`, so a webhook Check
runs rows 1, W1–W11 and then row 12):

| # | Condition | Status | `reason` |
|---|---|---|---|
| W1 | a required header (§16.4) absent or empty | 401 | `wh_signature_missing` |
| W2 | header grammar fails (§16.4) | 401 | `wh_signature_malformed` |
| W3 | provider ≠ `github` and `|now − ts| > wh_tolerance_s` (seconds, policy-service clock) | 401 | `wh_timestamp_out_of_window` |
| W4 | Redis `GET whsec:{env}:{wh_policy}` errors or times out | 503 | `redis_unavailable` |
| W5 | record absent | 401 | `wh_secret_missing` |
| W6 | record fails §16.5 validation | 401 | `wh_record_invalid` |
| W7 | no secret with `not_after` null or `> now` | 401 | `wh_secret_missing` |
| W8 | AES-GCM open fails for a usable secret, or a `standard_webhooks` secret does not decode | 503 | `wh_secret_undecryptable` |
| W9 | no (secret, candidate) pair matches | 401 | `wh_signature_mismatch` |
| W10 | provider ≠ `github`: `SET whreplay:v1:{env}:{route}:{wh_policy}:{hex(sha256(matched MAC))} 1 NX PX {2 × wh_tolerance_s × 1000}` errors | 503 | `redis_unavailable` |
| W11 | that `SET` returned nil (key existed) | 401 | `wh_replayed` |

Then rows 12–16 as before, with row 12 reading "no `rl_*` keys → 200 allow `ok`". Rows W1–W3, W5–W7,
W9 and W11 return the §13.7.4 401 response. The allow response adds no header for webhook routes; the
signature headers are forwarded to the upstream unchanged (the upstream may verify again).
Logging (§13.6.4) adds the field `wh_provider` on webhook routes; header values, the body, secrets,
MACs and the replay key are never logged (PS-05 canary extended, WH-07).

### 16.8 Responses that do not come from the policy service
| Situation | Status | Producer |
|---|---|---|
| Body larger than `max_body_bytes` (declared or chunked) on a webhook route | 413 | Envoy ext_authz buffer limit **[V]**, before any Check; upstream untouched (WH-05) |
| Body larger than 10 MiB on any route | 413 | §15.1, unchanged |
