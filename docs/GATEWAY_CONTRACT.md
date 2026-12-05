# APIShield gateway contract (backend ↔ Envoy), Phase 2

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
