# ADR-0016: Phase 3 enforcement mechanics

- Status: **Accepted** (lead, 2026-12-06). Settles the rate-limit part of
  [ADR-0007](0007-data-plane-enforcement-and-rate-limiting.md) (option b) and the open items of
  [ADR-0010](0010-runtime-credential-state.md). Resolves THREAT_MODEL §7.1 (option A), §7.2 and
  §7.3. The exact contract is [GATEWAY_CONTRACT.md](../GATEWAY_CONTRACT.md) §13,
  [DOMAIN_MODEL.md](../DOMAIN_MODEL.md) §6 and [openapi.yaml](../openapi.yaml) 0.3.0.
- Date: 2026-12-06

## Context
Phase 3 adds API keys, JWT, rate limits, IP and CORS policies, health checks and retries
(PRD FR-05 to FR-09). Three implementers work in parallel: the Go policy service and Envoy
engineer, the Laravel backend engineer and the Next.js dashboard engineer. They need one set of
mechanics, fixed before code. Several items were open after Phase 2: how the policy service is
authenticated (THREAT_MODEL §7.3), which rate limiter to use (ADR-0007), how JWKS reach Envoy
(THREAT_MODEL §7.1), and how per-environment JWT issuers fit into a listener whose filter
configuration is static.

## Decision

### Decided by the lead
1. **Policy service transport.** A Go gRPC `envoy.service.auth.v3.Authorization` server listens on
   the unix socket `/var/run/apishield-policy/policy.sock`. The socket lives in the named volume
   `policy-socket`, mounted only into `envoy` and `policy`. Envoy reaches it through the static
   cluster `apishield_policy` (pipe address, HTTP/2). There is no TCP listener, so no network peer
   can call it. This replaces mTLS or a shared secret (THREAT_MODEL §7.3, T-PS-03, PS-03).
2. **Policy service and Redis.** The policy service joins the internal `cache` network and uses a
   dedicated Redis ACL user `apishield_policy`, limited to `apikey:*` (read) and `rl:*`
   (read/write) and to the exact commands listed in GATEWAY_CONTRACT §13.6. Redis timeouts are
   100 ms. Envoy never joins `cache`.
3. **Fail closed.** ext_authz `failure_mode_allow: false`, gRPC timeout 250 ms,
   `status_on_error` 503. Every policy-service error path returns deny or unavailable, never allow.
4. **Per-route auth** is exactly one of `none | api_key | jwt`. The API key is read from
   `X-API-Key`. A JWT is read from `Authorization: Bearer` only, never from query parameters.
5. **ext_authz is per route.** It is disabled (`ExtAuthzPerRoute.disabled: true`) unless the route
   uses `api_key` auth or a rate limit. When enabled, the renderer sets fixed
   `context_extensions`. The policy service decides only from those, Redis and the verified JWT
   payload (dynamic metadata from `jwt_authn`). It never uses client headers for identity (except
   the API key itself) and never re-parses the path (T-GW-04).
6. **Rate limiting** is ADR-0007 option (b): fixed-window counters in Redis, maintained by one Lua
   script run by the policy service. Up to 2 × limit can pass across a window boundary. Over the
   limit → 429 with `Retry-After`.
7. **API keys** follow ADR-0010 with the format, Redis record and propagation rules fixed in
   GATEWAY_CONTRACT §13.5. There is no positive cache in the policy service. Target: a revoked key
   is rejected ≤ 5 s after the revoke API returns (measured by PERF-REV-01, then recorded).
8. **Upstream identity headers** have fixed names: `x-apishield-consumer-id` (api_key routes, set
   by the policy service) and `x-apishield-jwt-sub` (jwt routes, set by `jwt_authn`
   `claim_to_headers`). Client copies are removed by the Phase 2 early header mutation.
9. **JWT** uses Envoy `jwt_authn` with environment-scoped issuers. JWKS come from `inline` (pasted)
   or `url` sources. Laravel fetches `url` sources through an SSRF-safe client, strips everything
   but public signing keys, and stores the result. The renderer embeds the stored JWKS as
   `local_jwks`. Envoy never fetches JWKS. A JWKS change takes effect on the next publish.
10. **IP policy** uses the Envoy `rbac` filter per route. Deny wins. If the allow list is
    non-empty, only listed addresses pass. Evaluation uses `remote_ip` with
    `xff_num_trusted_hops: 0`.
11. **CORS** uses the Envoy `cors` filter with a per-route `CorsPolicy`. Origins are exact strings.
    `*` cannot be combined with credentials. CORS is never authentication.
12. **Filter order** after the early header mutation: `rbac` → `cors` → `jwt_authn` → `ext_authz`
    → `router`.
13. **Upstream reliability.** A service can have an optional active HTTP health check. A route
    can have optional retries, allowed only when its methods ⊆ {GET, HEAD, OPTIONS}. Retries
    are rendered with `retry_on: "5xx,reset,connect-failure"`. POST is never retried.
14. **Model.** Environment-scoped `policies` (types `rate_limit | ip | cors`) are attached through
    `route_policies`, at most one per type per route. Route auth is a route field. Policies,
    issuers, route auth, health checks and retries are part of the configuration snapshot.
    Consumers and API keys are runtime state and never appear in snapshots.
15. **Out of scope for Phase 3:** a brute-force limiter for failed authentication (GW-KEY-05),
    trusted-proxy N-hop XFF (second half of GW-IP-03), JWKS fetched by Envoy, and mTLS.

### Decided by the architect while writing the contract
16. **JWT providers come from ECDS backed by a third file.** `jwt_authn` providers live in the
    filter configuration, not in route configuration. `PerRouteConfig` only selects a requirement
    by name (`requirement_name`) or disables the filter. Providers for all environments must
    therefore sit in one filter config, composed like CDS. The listener's `jwt_authn` filter is
    declared with `config_discovery` (Extension Config Discovery, ECDS) whose `config_source` is
    a `path_config_source` on `/var/lib/apishield/envoy-config/jwt.json`. The reconciler writes
    that file with the same atomic-rename procedure as `cds.json`/`rds.json`, and with the same
    "add before RDS, remove after RDS" ordering. Filesystem ECDS is not shown explicitly in the
    v1.40.2 docs, so it is **[CI]** (GW-ECDS-01). Fallback, if it fails: move the listener to a
    filesystem LDS file (`lds.json`), rendered by the reconciler with the composed providers
    inline. That costs a listener drain on every JWT change.
17. **ext_authz is enabled by default at filter level.** Every route carries an explicit
    `ExtAuthzPerRoute`: either `disabled: true` or `check_settings`. A route the renderer forgot
    reaches the policy service without context and is denied (503). Failure is therefore closed,
    not open. Consequence: renderer version 1 fragments (Phase 2) would be denied once the Phase 3
    bootstrap is live, so a one-time renderer upgrade republishes every applied environment
    (GATEWAY_CONTRACT §13.12).
18. **Algorithm allowlist through key pinning.** `jwt_authn` has no algorithm-allowlist field.
    Laravel enforces `algorithms` when it normalizes the JWKS: every stored key carries an `alg`
    from the allowed set that is compatible with its `kty`/`crv`. A key without `alg` is written
    once per allowed compatible algorithm. `oct` keys and private members are dropped. That Envoy
    only accepts a token whose `alg` equals the selected key's `alg` is **[CI]** (GW-JWT-03,
    GW-JWT-14).
19. **API key format** is `ask_{env_tag}_{prefix}_{secret}`. `env_tag` is the last 8 hex
    characters of the environment UUID, which is random in UUIDv7. `prefix` is 8 base62 characters,
    `secret` is 43 base62 characters (≥ 256 bits). The policy service rejects a key whose
    `env_tag` does not match the route's environment before it touches Redis.
20. **Policy service health** comes from the standard `grpc.health.v1.Health` service on the same
    socket, plus a CLI mode `apishield-policy healthcheck` used by the Compose healthcheck. Health
    does not depend on Redis, so a Redis outage gives per-request 503s instead of restart loops.
21. **Key management RBAC.** Owner, admin and editor may create, rotate and revoke keys and manage
    consumers, issuers and policies. Viewers read metadata only. The secret appears only in the 201
    responses of create and rotate.
22. **IP CIDRs must be canonical.** Non-canonical input (host bits set, IPv4-mapped IPv6,
    non-RFC 5952 IPv6) is rejected with 422 `cidr_not_canonical`, and `details` give the canonical
    form. Input is not silently rewritten, the same rule as Phase 2 hostnames (SSRF-07).
23. **A CORS policy needs a route that matches OPTIONS.** Envoy matches routes before filters run,
    so a preflight to a GET-only route never reaches the cors filter. Attaching a CORS policy to a
    route whose methods include neither `OPTIONS` nor `*` is a 422 `cors_requires_options`.

## Consequences
- The policy service has no network surface. Its only callers are processes that can open the
  socket in the `policy-socket` volume, which only Envoy mounts.
- Redis is a security dependency for api_key and rate-limited routes. If it is down, those routes
  return 503 within about 250 ms. JWT-only, IP and CORS routes keep working (R-03).
- JWKS rotation at the issuer reaches the gateway only after a refresh (scheduled every 15 min, or
  manual) **and** a publish. A token signed with a new `kid` fails until then (R-13). Envoy needs
  no internet egress.
- The reconciler manages three files instead of two. The Phase 2 ordering table generalises to
  "CDS and JWT union, then RDS, then CDS and JWT final".
- Fixed windows can admit up to 2 × limit around a boundary. This is documented and tested (GW-RL-06).
- The renderer version goes from 1 to 2, and every applied environment gets one system-created
  configuration version during the upgrade.

## Alternatives considered
- `envoyproxy/ratelimit` (ADR-0007 option a): an extra container, a fail-open default, and identity
  descriptors that depend on ext_authz output ordering. Rejected.
- mTLS or a shared secret between Envoy and the policy service: a TCP listener plus certificate or
  secret handling, which a unix socket in a two-container volume makes unnecessary.
- Rendering the whole listener through LDS: works without ECDS, but every JWT change drains the
  listener. Kept as the fallback.
- One `jwt_authn` filter per environment: the filter chain is listener-wide, and per-route
  disabling would need one filter per issuer. Rejected.
- `remote_jwks` (Envoy fetches): DNS rebinding through Envoy clusters, keys cannot be filtered,
  and Envoy needs egress (THREAT_MODEL §7.1 option B). Rejected.

## References (Envoy v1.40.2 docs, fetched 2026-12-06)
- jwt_authn: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/jwt_authn/v3/config.proto
- ext_authz: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/ext_authz/v3/ext_authz.proto
- External auth service: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/service/auth/v3/external_auth.proto
- ECDS overview: https://www.envoyproxy.io/docs/envoy/v1.40.2/configuration/overview/extension
- `ExtensionConfigSource`, `PathConfigSource`: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/config/core/v3/config_source.proto
- RBAC filter: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/rbac/v3/rbac.proto
- CORS filter: https://www.envoyproxy.io/docs/envoy/v1.40.2/api-v3/extensions/filters/http/cors/v3/cors.proto
