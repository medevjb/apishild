# APIShield gateway contract (backend ↔ Envoy), Phases 2 and 3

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
          # --- access log: stdout JSON (Phase 4 replaces with the telemetry pipeline) ---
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
