# Security policy

APIShield is a local-first portfolio project: a Laravel control plane that manages a real Envoy gateway, run with Docker Compose on a single machine. It is not a released product, has no hosted version, and is not intended for production use. It is not affiliated with Cloudflare or its "API Shield" product.

## Supported versions

There are no releases. The `main` branch is the only line of development; fixes, when made, land there.

| Version | Supported |
|---|---|
| `main` | Best effort |
| Anything else | No |

## Reporting a vulnerability

- Use GitHub private vulnerability reporting on the repository's **Security** tab ("Report a vulnerability") if it is enabled. If it is not available, contact the repository owner privately through their GitHub profile.
- Please do not open a public issue for a security problem.

There is no dedicated security email address, bug bounty, or response-time commitment. This is a personal project maintained on a best-effort basis.

Please include:
- the component (dashboard, Laravel API, reconciler, Envoy configuration, policy service, telemetry receiver, Compose setup) and the commit hash;
- steps to reproduce against the local stack, including the request or configuration involved;
- what you expected and what happened;
- the related threat ID from [`docs/THREAT_MODEL.md`](docs/THREAT_MODEL.md), if you know it.

Do not include real credentials or captured third-party traffic. Test only against your own local copy of the stack.

A confirmed issue is handled by adding a regression test that reproduces it (Pest, Go, gateway smoke or Playwright, whichever layer owns the control), fixing the cause, and recording it in the threat model's residual-risk register until the fix is verified in CI.

## Security design summary

Full threat model (trust boundaries, STRIDE per component, out-of-scope items, residual risks): [`docs/THREAT_MODEL.md`](docs/THREAT_MODEL.md). Test cases per control: [`docs/TEST_MATRIX.md`](docs/TEST_MATRIX.md). Evidence per phase: [`docs/PROGRESS.md`](docs/PROGRESS.md). Architecture: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md).

The controls below have passing tests recorded in PROGRESS.md (Phase 1–4 gates, CI runs 47515917782, 47531283633, 47619658285, 47638625840).

- **Tenant isolation and RBAC.** Tenant identity comes only from authenticated membership. Another tenant's resources return 404. Roles (owner, admin, editor, viewer) are enforced server-side; the last owner cannot be removed.
- **Dashboard sessions.** Laravel Sanctum cookie sessions behind one browser origin (`localhost:3000`), CSRF protection through `XSRF-TOKEN`, no tokens in browser storage, no public signup.
- **Network exposure.** Only the dashboard (3000), management API (8000), gateway (8080) and, with the optional profile, Grafana (3001) are published, all on `127.0.0.1`. PostgreSQL, Redis, Prometheus, the Envoy admin API, the policy service and the telemetry receiver are not published. Envoy admin, ext_authz and access logs use unix sockets in volumes mounted only by the containers that need them. No container mounts the Docker socket.
- **Least privilege.** Separate Postgres roles: `apishield_migrator` (DDL), `apishield_app` (cannot delete audit rows, drop the audit trigger or create tables), `apishield_telemetry` (insert logs, upsert aggregates, read three route columns). Redis ACL users with hashed passwords and the default user disabled; the policy service can only read `apikey:*` and read/write `rl:*`. Containers drop all capabilities and set `no-new-privileges`.
- **Gateway enforcement.** Envoy strips client `x-apishield-*` and `x-envoy-*` headers before any filter, rejects underscore headers and ambiguous encoded paths, and runs `rbac` → `cors` → `jwt_authn` → `ext_authz`. `X-Forwarded-For` is not trusted. Every gateway error body is a generic JSON envelope.
- **Fail closed.** If the policy service or Redis is down or slow, protected routes answer 503 within a bounded time while public routes keep working (`failure_mode_allow: false`, proven by the CI outage step).
- **API keys.** Random, shown once, stored as an HMAC-SHA256 digest with a 64-hex pepper plus a non-secret prefix. Revocation reaches the gateway through Redis without a publish (observed in 2 ms in the Phase 3 gate; target 5 s).
- **JWT.** Verified by Envoy's `jwt_authn` with JWKS fetched by Laravel through an SSRF-safe client and embedded in config; `alg: none`, expired, wrong issuer/audience and tampered tokens are rejected.
- **Configuration integrity.** Envoy config is rendered from validated data with a canonical serializer (no string templates), stored as immutable versions with SHA-256 digests, written atomically, and applied only after Envoy reports it. Rejection restores last-known-good files.
- **SSRF.** Upstream targets must be on an exact-hostname allowlist or public addresses; loopback, link-local, private, metadata and internal service names are rejected, and Docker networks isolate upstreams.
- **Telemetry redaction.** Request headers, bodies, query strings and client IPs are not stored. A canary secret sent in headers, query, cookies, JWT and body was absent from the API, a full database dump and every container's logs (Phase 4 gate).
- **Audit.** Every mutation is audited from Phase 1; append-only for the application in code and by a PostgreSQL trigger.
- **Supply chain.** Lockfiles for Composer, npm and Go; pinned image tags; GitHub Actions pinned to commit SHAs; `composer audit`, `npm audit --audit-level=high` and `govulncheck` (policy, telemetry) in CI.

## Known limitations

These are scope limits. Do not deploy APIShield to a network you do not control.

- **Not production-hardened.** No external security audit or penetration test. Controls are verified only by the project's own tests.
- **Plain HTTP on loopback.** No TLS, HSTS or certificate management. Exposing the ports beyond `127.0.0.1` is unsupported.
- **No WAF and no DDoS protection.** Rate limiting is a per-route policy feature, not a DDoS defence. It uses fixed windows, so up to twice the limit can pass across a window boundary.
- **No gateway request-body size limit yet.** Bodies are streamed; only upstream limits apply.
- **Webhook signatures are not verified** (V2). GraphQL is passthrough only, with no depth or complexity limits (V2).
- **Telemetry loss.** Entries produced while the receiver or Postgres is unavailable can be lost; loss is counted and shown, not hidden.
- **Personal data in logs.** JWT `sub` and user agents are kept for the log retention period (default 7 days).
- **Client IPs on macOS.** Docker port forwarding means Envoy sees a NAT address for host traffic, so IP policies and per-IP limits act on that address locally.
- **Deferred items** (THREAT_MODEL §7, PROGRESS): failed-auth limiter on the gateway (GW-KEY-05), trusting N proxy hops, secret references; Envoy's own `x-envoy-external-address` header reaching upstreams is not yet analysed.
- **Secrets on disk.** `.env` and `.secrets/redis.acl` hold generated local secrets (mode 600 / hashed passwords); keys live on the same host as the data.
- Residual risks with likelihood and treatment: THREAT_MODEL §9.

## Running the security tests

Details for every layer: [`docs/TESTING.md`](docs/TESTING.md).

```bash
# Backend: tenancy, RBAC, API keys, JWT issuers, policies, OpenAPI import hardening, telemetry role
cd apps/backend
vendor/bin/pest tests/Feature/Tenancy tests/Feature/Security tests/Feature/Telemetry
vendor/bin/pest --filter=OpenApi
composer audit --locked

# Dashboard: 401/403/419 handling, hostile text rendered as text
cd apps/dashboard && npm test && npm audit --audit-level=high

# Go policy service and telemetry receiver (needs Go 1.27, or run in golang:1.27.4-trixie)
cd gateway/policy && go test -race ./... && go run golang.org/x/vuln/cmd/govulncheck@v1.10.0 ./...
cd gateway/telemetry && go test -race ./...

# Real Envoy: header stripping, path normalization, fail-closed, ext_authz, JWT, redaction (needs Docker)
gateway/envoy/ci/smoke.sh

# Full stack: isolation, role separation, outages and canary checks run in CI (.github/workflows/ci.yml, job "stack")
make up && make seed && make e2e
```

The `stack` job steps (network and volume isolation, database role separation, canary secret search, policy/Redis outage) are shell blocks in `.github/workflows/ci.yml` and can be run by hand against a local stack; the outage step stops and pauses containers, so run it only on a disposable stack.
