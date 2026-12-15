# Architecture Decision Records

Format and rules: [ADR-0001](0001-record-architecture-decisions.md). All dated 2026-12-05 unless the table says otherwise.

| ADR | Title | Status |
|---|---|---|
| [0001](0001-record-architecture-decisions.md) | Record architecture decisions | Accepted |
| [0002](0002-monorepo-layout-and-file-ownership.md) | Monorepo layout and file ownership | Accepted |
| [0003](0003-local-runtime-docker-compose-orbstack.md) | Local runtime: Docker Compose on OrbStack | Accepted (stack runs in CI on Docker Compose; OrbStack not yet installed on the development Mac) |
| [0004](0004-php-runtime-frankenphp.md) | PHP runtime: FrankenPHP 1.14.1, classic mode | Accepted |
| [0005](0005-identifiers-and-time.md) | Identifiers (UUIDv7) and time (timestamptz, UTC) | Accepted |
| [0006](0006-dashboard-auth-sanctum-spa.md) | Dashboard auth: Sanctum SPA cookie sessions behind one origin | Accepted (proxy behaviour proven in Phase 1) |
| [0007](0007-data-plane-enforcement-and-rate-limiting.md) | Data-plane enforcement and rate limiting | Accepted (rate limiting settled by ADR-0016: option b) |
| [0008](0008-config-delivery-and-reconciliation.md) | Configuration delivery and reconciliation (filesystem xDS) | Accepted in principle; mechanics Proposed (Phase 2 spike) |
| [0009](0009-gateway-multi-tenancy.md) | Gateway multi-tenancy: one shared Envoy | Proposed |
| [0010](0010-runtime-credential-state.md) | Runtime credential state (API keys) | Accepted, refined by ADR-0016 (5 s revocation target measured in Phase 3) |
| [0011](0011-telemetry-and-metrics.md) | Telemetry ingestion and latency metrics | Accepted (settled by ADR-0017: gRPC ALS → Go receiver) |
| [0012](0012-audit-logging.md) | Audit logging from Phase 1, append-only | Accepted |
| [0013](0013-license.md) | License: Apache-2.0 | Accepted (owner, 2026-12-06) |
| [0014](0014-dashboard-shell-from-studio-admin.md) | Dashboard shell based on Studio Admin (MIT) | Accepted (adopted in Phase 1) |
| [0015](0015-phase2-gateway-mechanics.md) | Phase 2 gateway mechanics: global publish lock, admin over unix socket, validation | Accepted |
| [0016](0016-phase3-enforcement-mechanics.md) | Phase 3 enforcement mechanics: policy service over a unix socket, Redis fixed windows, API key format, JWT via ECDS, filter order | Accepted (2026-12-06) |
| [0017](0017-phase4-telemetry-audit-import.md) | Phase 4 mechanics: gRPC access logs to a Go receiver on a unix socket, least-privilege telemetry role, histogram metrics, audit read API, stateless OpenAPI import, observability profile | Accepted (2026-12-06) |
| [0018](0018-phase5-hardening.md) | Phase 5 hardening: trusted proxy and forwarded headers, login limits, operator-only Horizon, scheduler egress, nonce CSP, gateway body cap and timeouts | Accepted (2026-12-08) |
| [0019](0019-webhook-signature-verification.md) | Phase 6 module 1: webhook signature verification in the policy service, per-route body buffering, four fixed providers, encrypted runtime secrets, MAC-keyed replay protection | Accepted (2026-12-09) |
