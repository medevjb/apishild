# ADR-0007: Data-plane enforcement and rate limiting

- Status: Enforcement design **Accepted** (owner, 2026-12-05). Rate-limit implementation
  **Accepted: option (b)**, Redis fixed-window counters in the Go policy service, decided by the
  lead on 2026-12-06 and recorded in [ADR-0016](0016-phase3-enforcement-mechanics.md). ADR-0016
  also fixes the filter order (`rbac` → `cors` → `jwt_authn` → `ext_authz` → `router`, with no
  separate rate-limit filter) and `status_on_error: 503`. The spike exit criteria below are now
  the Phase 3 gate tests (GW-RL-01 … GW-RL-08), not a precondition.
- Date: 2026-12-05

## Context
Envoy is the traffic processor (PRD §1). The data plane must not query Postgres per request,
must not trust client identity headers, and must fail closed with bounded timeouts for
security-required policies (PRD §3, §10).

## Decision (accepted)
- Envoy `envoyproxy/envoy:v1.40.2`. Prefer Envoy-native HTTP filters:
  - JWT: `jwt_authn` (issuer, audience, expiry, allowed algorithms, JWKS with controlled URL).
  - CORS: `cors` filter. CORS is never treated as authentication.
  - IP allow/deny by CIDR: `rbac` filter, with the client address derived from a configured
    trusted-proxy depth (`xff_num_trusted_hops`), default 0 locally.
- API-key checks use `ext_authz` (gRPC) against a small Go policy service (`gateway/policy/`)
  that reads runtime credential state from Redis (ADR-0010), never Postgres.
- Fail closed: `ext_authz` `failure_mode_allow: false` (the documented default) with an explicit
  bounded timeout; on policy-service error the request is rejected. Proposed status on error:
  503 for "could not decide" vs 401/403 for "decided no" (documented default is 403; to confirm
  in Phase 3).
- Identity headers: the gateway removes client-supplied `x-apishield-*` headers (and any header
  the gateway later sets for upstreams, e.g. consumer id) before any filter runs, and only the
  gateway sets them after verification. `x-request-id` handling follows Envoy edge settings
  (fixed in Phase 2).
- Filter order (proposed): header sanitation → rbac (IP) → cors → jwt_authn / ext_authz →
  rate limit → router. Exact order validated by Phase 3 bypass tests.

## Rate limiting (options as evaluated; outcome: option b, see ADR-0016)
Requirements (FR-07): atomic under concurrency; documented burst semantics; 429 + `Retry-After`;
keys scoped by environment, route, policy and **verified** consumer identity (or trusted client
IP); bounded timeout and fail-closed option; low operational cost.

| Criterion | (a) `envoyproxy/ratelimit` + Redis | (b) Redis counters in Go policy service |
|---|---|---|
| Atomicity | Service-side Redis ops; exact algorithm per its README (to verify) | We write a Lua script / `INCR`+`PEXPIRE` atomically; we own the proof |
| Burst semantics | Fixed per-unit windows (second/minute/hour/day) per its docs (to verify) | Our choice (fixed window, sliding window or token bucket) |
| 429 + Retry-After | HTTP `ratelimit` filter: status defaults to 429; optional `Retry-After` and `X-RateLimit-*` (draft 03) headers, both off by default (Envoy docs) | ext_authz denied response can set status 429 and arbitrary headers |
| Keying by verified identity | Descriptors from headers/metadata; consumer id must come from ext_authz output (dynamic metadata or a gateway-set header) — ordering to verify | Native: the service already knows the verified consumer |
| Failure mode | Filter `failure_mode_deny` is **false by default** — must be set; default timeout 20 ms (Envoy docs) | Same bounded ext_authz timeout as key checks |
| Ops cost | Extra container + its own YAML config to render/reload | No extra container; more owned code and tests |

Spike exit criteria: concurrent k6/Go test proves no over-admission beyond the documented burst;
429 includes `Retry-After`; keys isolate environments/consumers; Redis outage → fail closed
within the configured timeout. Results recorded here and the status changed.

## Consequences
- JWT and IP checks cost no extra network hop; API-key checks cost one internal gRPC call.
- Fail-closed means Redis/policy outages make protected routes unavailable (documented
  availability trade-off, PRD §10).

## Alternatives considered
- Lua/Wasm filters in Envoy for key checks: harder to test, secrets logic inside the proxy.
- Laravel as the authz service: per-request PHP bootstrap in the hot path.

## References (Envoy docs, checked 2026-12-05)
- ext_authz: https://www.envoyproxy.io/docs/envoy/latest/api-v3/extensions/filters/http/ext_authz/v3/ext_authz.proto
- HTTP rate limit filter: https://www.envoyproxy.io/docs/envoy/latest/api-v3/extensions/filters/http/ratelimit/v3/rate_limit.proto
