# MVP boundaries (V1) — proposed for owner approval

Status: **Proposed** at the Phase 0 gate (2026-12-05). Changes from the PRD are marked **Change**.

## In V1 (Phases 1–5)
| FR | Feature | Phase | Note |
|---|---|---|---|
| FR-01 | Users, organizations, memberships, RBAC (owner/admin/editor/viewer) | 1 | Seeded accounts; no public signup |
| FR-16 | Audit log | **1** | **Change:** moved from Phase 4 so every mutation is audited from the first one (ADR-0012) |
| FR-02 | Projects and environments | 1 | |
| FR-20 | Local demo seed (two tenants) | 1 → 4 | Grows each phase |
| FR-03 | Services / upstream targets | 2 | SSRF-safe destination validation |
| FR-04 | Routes, collision checks, proven forwarding | 2 | |
| FR-10 | Config lifecycle: validate, publish, history, diff, rollback | 2 | |
| FR-17 | Gateway health: desired vs applied version | 2 | |
| FR-05 | Consumers and API keys | 3 | Runtime state in Redis (ADR-0010) |
| FR-06 | JWT verification | 3 | |
| FR-07 | Rate limits | 3 | Mechanism chosen by Phase 3 spike (ADR-0007) |
| FR-08 | IP and CORS policies | 3 | |
| FR-09 | Weighted routing, health checks, safe retries | 3 | |
| FR-11 | Request logs with redaction | 4 | Pipeline: Envoy gRPC ALS → Go receiver → Postgres (ADR-0011, settled by ADR-0017) |
| FR-12 | Analytics from real traffic | 4 | Histogram-based percentiles |
| FR-13 | GraphQL HTTP passthrough | 4 | Passthrough only; not marketed as GraphQL security |
| FR-14 | Inbound webhook routing | 4 | No signature verification until V2 |
| FR-15 | OpenAPI import | 4 | **Change (owner decision 2026-12-06):** back in V1. Upload or paste only (no URL import), local `#/` refs only, creates draft routes; never publishes (ADR-0017, API.md §15.6) |

## Moved out of V1
None. FR-15 (OpenAPI import) was proposed for after V1 at the Phase 0 gate; the owner put it back into Phase 4 on 2026-12-06.

## Unchanged: later versions and out of scope
- V2: GraphQL depth/complexity limits, webhook HMAC verification, gRPC, WebSocket, SSE, distributed config / xDS (FR-18).
- V3: AI diagnostics (FR-19).
- Out of scope: billing, commercial cloud, Kubernetes, public signup, full WAF/DDoS, outbound webhook delivery, mobile app, custom proxy protocol.

## Owner decisions recorded 2026-12-05
OrbStack + Docker Compose runtime · original design system (no component URL supplied) · Go ext_authz policy service plus Envoy-native filters · FrankenPHP · UUIDv7 · keep the "APIShield" codename for now (final name before Phase 5) · git + GitHub remote with a push after each functional task.

## Owner decisions recorded 2026-12-06
FR-15 OpenAPI import is in Phase 4 · runtime stays Docker Compose, no cloud.
