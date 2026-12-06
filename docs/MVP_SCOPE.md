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
| FR-11 | Request logs with redaction | 4 | Pipeline chosen in Phase 4 (ADR-0011) |
| FR-12 | Analytics from real traffic | 4 | Histogram-based percentiles |
| FR-13 | GraphQL HTTP passthrough | 4 | Passthrough only; not marketed as GraphQL security |
| FR-14 | Inbound webhook routing | 4 | No signature verification until V2 |

## Moved out of V1
| FR | Feature | **Change** |
|---|---|---|
| FR-15 | OpenAPI import | **Proposed: move to after V1.** It needs its own safe parser, size limits and remote-`$ref` blocking, and it doesn't contribute to the core "Laravel manages real Envoy" demo |

## Unchanged: later versions and out of scope
- V2: GraphQL depth/complexity limits, webhook HMAC verification, gRPC, WebSocket, SSE, distributed config / xDS (FR-18).
- V3: AI diagnostics (FR-19).
- Out of scope: billing, commercial cloud, Kubernetes, public signup, full WAF/DDoS, outbound webhook delivery, mobile app, custom proxy protocol.

## Owner decisions recorded 2026-12-05
OrbStack + Docker Compose runtime · original design system (no component URL supplied) · Go ext_authz policy service plus Envoy-native filters · FrankenPHP · UUIDv7 · keep the "APIShield" codename for now (final name before Phase 5) · git + GitHub remote with a push after each functional task.
