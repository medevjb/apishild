# apishild

> Working codename. Not affiliated with Cloudflare API Shield.

APIShield is a self-hostable, local-first API management control plane: a Laravel control plane that manages a real Envoy Proxy data plane (routing, API keys/JWT, rate limits, IP/CORS policies, versioned config with rollback, request logs and analytics).

**Status: Phase 0 (architecture and bootstrap).** Nothing runs end to end yet. See [docs/PROGRESS.md](docs/PROGRESS.md) for exactly what works and what does not.

## Repository
| Path | What |
|---|---|
| `apps/backend` | Laravel 13 control plane (JSON API) |
| `apps/dashboard` | Next.js 16 console |
| `docs/` | [PRD](docs/APIShield-CLAUDE-PRD.md), [ADRs](docs/adr/README.md), [API conventions](docs/API.md), [OpenAPI](docs/openapi.yaml), [domain model](docs/DOMAIN_MODEL.md), [design system](docs/design/DESIGN_SYSTEM.md), [local startup plan](docs/LOCAL_STARTUP.md), [threat model](docs/THREAT_MODEL.md), [version pins](docs/VERSIONS.md) |

## Local checks (today)
Requires PHP 8.4, Composer 2 and Node 24+.

```bash
make setup
make check
```

The full stack (Postgres, Redis, Envoy, policy service) runs in Docker Compose from Phase 1; see [docs/LOCAL_STARTUP.md](docs/LOCAL_STARTUP.md).
