# Architecture Decision Records

Format and rules: [ADR-0001](0001-record-architecture-decisions.md). All dated 2026-12-05.

| ADR | Title | Status |
|---|---|---|
| [0001](0001-record-architecture-decisions.md) | Record architecture decisions | Accepted |
| [0002](0002-monorepo-layout-and-file-ownership.md) | Monorepo layout and file ownership | Accepted |
| [0003](0003-local-runtime-docker-compose-orbstack.md) | Local runtime: Docker Compose on OrbStack | Accepted (not yet executable: OrbStack not installed) |
| [0004](0004-php-runtime-frankenphp.md) | PHP runtime: FrankenPHP 1.14.1, classic mode | Accepted |
| [0005](0005-identifiers-and-time.md) | Identifiers (UUIDv7) and time (timestamptz, UTC) | Accepted |
| [0006](0006-dashboard-auth-sanctum-spa.md) | Dashboard auth: Sanctum SPA cookie sessions behind one origin | Accepted (proxy behaviour proven in Phase 1) |
| [0007](0007-data-plane-enforcement-and-rate-limiting.md) | Data-plane enforcement and rate limiting | Enforcement Accepted; rate limiting Proposed (Phase 3 spike) |
| [0008](0008-config-delivery-and-reconciliation.md) | Configuration delivery and reconciliation (filesystem xDS) | Accepted in principle; mechanics Proposed (Phase 2 spike) |
| [0009](0009-gateway-multi-tenancy.md) | Gateway multi-tenancy: one shared Envoy | Proposed |
| [0010](0010-runtime-credential-state.md) | Runtime credential state (API keys) | Proposed (Phase 3 test) |
| [0011](0011-telemetry-and-metrics.md) | Telemetry ingestion and latency metrics | Proposed (Phase 4) |
| [0012](0012-audit-logging.md) | Audit logging from Phase 1, append-only | Accepted |
| [0013](0013-license.md) | License: Apache-2.0 | Proposed (owner approval) |
| [0014](0014-dashboard-shell-from-studio-admin.md) | Dashboard shell based on Studio Admin (MIT) | Accepted (adopted in Phase 1) |
| [0015](0015-phase2-gateway-mechanics.md) | Phase 2 gateway mechanics: global publish lock, admin over unix socket, validation | Accepted |
