# ADR-0003: Local runtime — Docker Compose on OrbStack

- Status: Accepted (owner, 2026-12-05). Not yet executable: OrbStack/Docker is not installed.
- Date: 2026-12-05

## Context
The product must run end to end on a laptop with reproducible setup (PRD §1, §9). The host has
Laravel Herd, but the stack also needs Postgres, Redis, Envoy, a Go policy service, demo
upstreams and internal-only networks, which Herd does not provide.

## Decision
- Every service runs in Docker Compose (`compose.yaml` at the repo root) on OrbStack.
- Laravel Herd is **not** a runtime for this project (it may still be used as a host PHP for
  editor tooling, but nothing is documented or tested against it).
- Developer ports bind to loopback only:
  - dashboard `127.0.0.1:3000`
  - gateway (Envoy listener) `127.0.0.1:8080`
  - management API (Laravel) `127.0.0.1:8000`
- Postgres, Redis, Envoy admin, the policy service and the reconciler path are reachable only on
  internal Compose networks via Docker DNS; no host ports.
- Versions per `docs/VERSIONS.md`; heavy optional services behind Compose profiles.
- The browser only talks to `localhost:3000` (ADR-0006); port 8000 is exposed for curl/tests.

## Consequences
- Startup, health checks and networks are defined once and identical for all agents and CI.
- Nothing container-related can be verified until OrbStack is installed; Phase 0 gate items that
  depend on containers stay open and are reported as such.
- File-watch behaviour on shared named volumes (ADR-0008) is evaluated inside the OrbStack Linux
  VM, not on macOS host bind mounts.

## Alternatives considered
- Laravel Herd + Homebrew services: no internal networks, not reproducible, mixes host state.
- Docker Desktop: works with Compose too; owner chose OrbStack. Compose files must not depend on
  OrbStack-only features so either runtime can run them.
