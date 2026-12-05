# ADR-0002: Monorepo layout and file ownership

- Status: Accepted
- Date: 2026-12-05

## Context
PRD §4 prescribes one monorepo; PRD §0 requires exclusive file ownership for parallel agents
and reserves shared contracts, schema, lockfiles, root Compose and integration config for the
lead/integration agent.

## Decision
Layout (from PRD §4, plus `docs/design/`):

| Path | Owner (agent) | Notes |
|---|---|---|
| `apps/backend/` | Backend architect | Laravel modular monolith. Migrations owned by one backend integration agent. |
| `apps/backend/**/Gateway/` (renderer, reconciler jobs) | Gateway engineer, by delegation | PHP code that renders Envoy config and runs the reconciler (ADR-0008). Exact module path fixed in Phase 2. |
| `apps/dashboard/` | Frontend & design agent | Next.js App Router. |
| `gateway/envoy/` | Gateway engineer | Static bootstrap, Envoy image config. |
| `gateway/policy/` | Gateway engineer | Go ext_authz policy service (ADR-0007). |
| `infrastructure/docker/` | Platform / DX agent | Dockerfiles, health-check scripts. |
| `compose.yaml`, `.env.example` | Lead (Platform when delegated) | Root integration config. |
| `examples/upstream/` | Platform / DX agent | Demo REST/GraphQL/webhook upstreams. |
| `tests/integration/`, `tests/performance/` | QA / performance agent | |
| `tests/security/` | Security reviewer | Review-only elsewhere. |
| `docs/adr/`, `docs/API.md`, `docs/openapi.yaml`, `docs/DOMAIN_MODEL.md` | Architect | Shared contracts. |
| `docs/design/` | Frontend & design agent | |
| `docs/THREAT_MODEL.md`, `docs/TEST_MATRIX.md`, `SECURITY.md` | Security reviewer / QA | |
| `docs/LOCAL_STARTUP.md` | Platform / DX agent | |
| `README.md`, `CLAUDE.md`, `docs/PROGRESS.md`, `docs/VERSIONS.md`, `docs/MVP_SCOPE.md`, `docs/BENCHMARKS.md` | Lead | |
| `.github/workflows/ci.yml` | Lead | |

Rules:
- `docs/openapi.yaml` is the single source of truth for the management API. The dashboard
  generates or verifies its types from it; the backend verifies responses against it in tests.
- Contract changes go through the architect; implementation agents do not edit contracts.
- Lockfiles (`composer.lock`, `package-lock.json`, `go.sum`) are edited only by the owning app's
  agent and merged by the lead.
- Agents run no state-changing git commands; the lead reviews diffs and commits.

## Consequences
- Parallel work is possible once contracts are locked at the start of each phase.
- The reconciler lives in the backend (it is a queued Laravel job) but is owned by the gateway
  engineer; this cross-boundary ownership must be restated in the Phase 2 plan.

## Alternatives considered
- Separate repositories per component: contradicts PRD §4 and complicates integration tests.
- Git worktrees per agent: allowed by PRD §0, but disjoint paths are sufficient for Phase 0/1.
