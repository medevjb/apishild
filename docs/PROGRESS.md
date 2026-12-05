# Progress

## Current phase: 1 — foundation

**Gate verdict: PASS in CI; local check pending.** Every Phase 1 gate item is proven by commands that ran (evidence below). The stack has booted healthy only on GitHub's Ubuntu runners, because OrbStack is still not installed here. `make up` on the owner's Mac is the one remaining check.

Last updated: 2026-12-05.

### Phase 1 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| Local Compose healthy | CI job `stack / compose health + e2e` (run 47515917782): 7 services built from source; postgres, redis, backend, horizon and dashboard healthy; migrate exited 0 | Pass on CI runner; not yet run on the owner's Mac |
| Real login/logout | Playwright: owner signs in, sees the overview, signs out; `/api/v1/me` returns 200 before and 401 after (first-party headers) | Pass |
| Two tenants isolated | Playwright: Acme owner gets 404 on Globex's organization, and Globex is absent from Acme's list. Pest: cross-tenant 404 for every resource type | Pass |
| Frontend handles 401/403 | Vitest (91 tests) covers 401 redirect, 403 state, 419 retry; Playwright: viewer project creation → 403 | Pass |
| Migration and seed reproducible | Fresh volumes in CI: forward-only migrate as `apishield_migrator`, then `db:seed`; Pest runs `migrate:fresh --seed` on Postgres | Pass |
| Tests pass | 12/12 CI jobs green: Pint, Larastan L8, composer audit, Pest 165 tests on Postgres 18.7, ESLint, tsc, Vitest, build, API-contract check, npm audit, stack + Playwright (9 passed, 1 skipped by design) | Pass |

### Security checks proven in CI
- Only loopback host bindings; Postgres and Redis are not published.
- The runtime role `apishield_app` cannot `DELETE FROM audit_logs` (permission denied), cannot drop the append-only trigger (must be owner), and cannot create tables (no CREATE on schema).
- Redis: ACL users with SHA-256-hashed passwords, default user disabled, `noeviction`.

### Problems found and fixed during Phase 1 (from CI evidence)
1. Compose pulled `apishield/backend` instead of building it: build moved into the shared service definition.
2. Dashboard image required a `public/` dir that git doesn't track: created at build time.
3. Backend image: the non-root user couldn't write `/app`: ownership fixed.
4. E2E calls without Origin/Referer were (correctly) treated as non-first-party by Sanctum: tests now send browser-equivalent headers, plus a signed-in control so the post-logout 401 is meaningful.
5. An E2E check used a wrong trigger name with `IF EXISTS`, which would have passed vacuously: it now drops the real trigger and expects failure.

### Known limitations after Phase 1
- No local `make up` evidence until OrbStack is installed; ports 3000/8000 are taken locally (set `DASHBOARD_PORT` / `MANAGEMENT_API_PORT` in `.env`, and `SANCTUM_STATEFUL_DOMAINS` to match).
- Contract gaps raised by the frontend: no production-like flag on environments, no organization rename endpoint, no current role on `/me` (the client derives it).
- Not built: invitations (no API yet), scheduler readiness probe (`apishield:health scheduler`), per-user table density. Seeded rows are not audited.
- The backend skeleton's `CLAUDE.md`/`AGENTS.md` (Laravel Boost bootstrap) remain untracked pending an owner decision.

### Next: Phase 2 — real gateway (starts only on owner instruction)
Services, upstream targets, routes, config versions, Envoy renderer and reconciler, and frontend CRUD. Gate: register an upstream, create a route, validate/publish and curl the real gateway; route collisions rejected; invalid config preserves the previous route; rollback tested. Resolve first: the global reconciler lock across environments, and the Envoy admin access mode (unix socket vs network).

---

# Phase 0 record

## Phase 0 — architecture / design / bootstrap

**Gate verdict: PARTIAL.** The documentation, contracts, version pins and app skeletons are done and verified. The gate item "verify dependencies can run locally" **fails**, because Docker/OrbStack is not installed, so no container (Postgres, Redis, Envoy, policy service) has run on this machine. MVP boundaries are awaiting owner approval.

Last updated: 2026-12-05.

## Phase 0 tasks

| ID | Task | Owner (agent) | Files | Status |
|---|---|---|---|---|
| P0-01 | Inspect repo, toolchain, MCP tools | Lead | — | Done |
| P0-02 | Version pins verified against registries | Lead | docs/VERSIONS.md | Done |
| P0-03 | Git repo + GitHub remote, Conventional Commits | Lead | .gitignore | Done (github.com/medevjb/apishild) |
| P0-04 | Laravel 13 API skeleton + Pest/Larastan/Pint | Lead | apps/backend | Done |
| P0-05 | Next.js 16.5 skeleton + strict TS/ESLint/Vitest, same-origin proxy | Lead | apps/dashboard | Done |
| P0-06 | Parallel CI with `ci-success` gate; reusable SSH deploy (not wired) | Lead | .github/workflows | Done, green on GitHub |
| P0-07 | ADRs 0001–0013, API conventions, Phase 1 OpenAPI, domain model | Architect | docs/adr, docs/API.md, docs/openapi.yaml, docs/DOMAIN_MODEL.md | Done |
| P0-08 | Original design system, tokens, layout, preview | Design | docs/design | Done; tokens wired into dashboard |
| P0-09 | Owner's dashboard reference: license + dependency review | Lead | docs/adr/0014 | Done (MIT, compatible) |
| P0-10 | Local startup plan (Compose topology, networks, healthchecks) | Platform | docs/LOCAL_STARTUP.md | Done (plan only) |
| P0-11 | Threat model (108 threats), test matrix (282 cases), SECURITY.md | Security/QA | docs/THREAT_MODEL.md, docs/TEST_MATRIX.md, SECURITY.md | Done; every threat-model test ID exists in the matrix; all FR-01–FR-20 covered |
| P0-12 | MVP boundaries | Lead | docs/MVP_SCOPE.md | Proposed, awaiting owner |
| P0-13 | Containers run locally | Platform | — | **Blocked: OrbStack not installed** |

## Evidence (commands actually run, 2026-12-05)

| Check | Command | Result |
|---|---|---|
| Backend style | `cd apps/backend && composer lint` | pass |
| Backend static analysis | `composer analyse` (Larastan level 8) | pass, 0 errors |
| Backend tests | `vendor/bin/pest` | 4 passed |
| Dashboard lint | `npm run lint` | exit 0 |
| Dashboard types | `npm run typecheck` (clean `.next`) | exit 0 |
| Dashboard tests | `npm test` | 7 passed |
| Dashboard build | `npm run build` | success |
| All local checks | `make check` | exit 0 |
| Dependency audit | `composer audit --locked`; `npm audit --audit-level=high` | 0 advisories / 0 vulnerabilities |
| OpenAPI | `npx @redocly/cli lint docs/openapi.yaml` | valid, 1 intentional warning (localhost server URL) |
| Contrast and colour-blind checks | `node docs/design/contrast-check.mjs` | exit 0, no failing pairs |
| `*.localhost` resolution | `curl -v http://staging.shop.acme.localhost:9/` | resolves to `::1` without /etc/hosts |
| GitHub CI | run 47511423438 on `583913a` | all 10 jobs success, including migrations + Pest against Postgres 18.7 / Redis 8.12 |

The first CI run failed on `dashboard / typecheck`: Next.js route types weren't generated on a clean checkout. It was fixed in `583913a` and the fix was verified.

## Known limitations
- **No container runtime.** compose.yaml, Dockerfiles and the root `.env.example` are deliberately deferred to Phase 1 so they can be run, not just written.
- **Ports 3000 and 8000** are currently held by another local project's dev servers. Phase 1 must free them or remap them via `DASHBOARD_PORT` / `MANAGEMENT_API_PORT`.
- Backend tests run on SQLite locally until Postgres runs in Compose; CI already runs them on Postgres.
- Mobbin reference research was refused (paid plan required), so the design rests on the PRD brief. The owner-supplied Studio Admin template (ADR-0014) is now the shell reference.
- The skeleton's `apps/backend/CLAUDE.md` and `AGENTS.md` (Laravel Boost bootstrap instructions) are untracked, pending an owner decision.
- `*.localhost` resolves to IPv6 `::1` first; the Phase 1 port bindings must cover `::1` or rely on curl falling back to 127.0.0.1. To verify in Phase 1.

## Open owner decisions (consolidated from the agents)
1. Approve MVP scope (docs/MVP_SCOPE.md), including FR-15 OpenAPI import moved after V1 and audit logging moved to Phase 1.
2. Apache-2.0 license (ADR-0013).
3. Hostname convention `{env}.{project}.{org}.localhost:8080` (ADR-0009); revoked keys rejected within 5 s target (ADR-0010).
4. Migrations run automatically on `make up`, or manually only.
5. Playwright on the host (needs a Chromium download) or in a container.
6. Theme and table density preferences stored in cookies (not localStorage).
7. Install Laravel Boost in apps/backend, or delete its bootstrap CLAUDE.md/AGENTS.md.
8. Separate Postgres roles for migrations vs runtime, so the app user cannot drop the audit append-only trigger.
9. Envoy admin access: unix socket on a shared volume (preferred by the security review) or the dedicated internal network.
10. Policy-service authentication: mTLS or a shared secret (Phase 3).
11. JWKS handling: Laravel fetches through an SSRF-safe client and embeds the keys (security review recommends this) or Envoy fetches from egress-restricted clusters.

## Design issues found in review (to resolve before the phase noted)
- **Phase 2:** per-environment publishing still writes the shared Envoy cluster and listener files, so writes need a global reconciler lock. One tenant's rejected config must not block others; the ADR-0008/0009 mechanics must cover this.
- **Phase 2:** an upstream target could point at Envoy's own admin or internal services. The destination allowlist plus network segmentation must reject it (THREAT_MODEL boundary 7).
- **Phase 3:** Envoy's rate-limit filter fails open by default (`failure_mode_deny: false`). The fail-closed setting must be explicit and tested.
- **Phase 1:** Horizon's dashboard must be gated even in local mode (DNS-rebinding exposure); local tests switch to Postgres once Compose runs.

## Next: Phase 1 — foundation (starts only on owner instruction)
Prerequisite: the owner installs OrbStack (docs/LOCAL_STARTUP.md §1). Then compose.yaml + Dockerfiles verified healthy, Sanctum login/logout, organizations/memberships/projects/environments per docs/openapi.yaml, audit log, two seeded tenants with isolation tests, and the Studio Admin-based shell with real 401/403 handling.
