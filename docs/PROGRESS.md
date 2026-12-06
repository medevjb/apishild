# Progress

## Current phase: 3 — security and traffic

**Gate verdict: PASS in CI; local check pending.** Every Phase 3 gate item is proven against the full Compose stack (real Envoy v1.40.2, the Go policy service, Redis, Laravel) on GitHub's Ubuntu runner: run 47619658285, 17/17 jobs green including `ci-success`. OrbStack is still not installed here, so `make up` on the owner's Mac remains the one unrun check.

Last updated: 2026-12-06.

### Phase 3 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| Valid credential succeeds | Playwright `phase3-security.spec.ts` builds its own environment through the real API (REST service, consumers A/B/C, keys, policies, inline-JWKS issuer from a key pair generated at runtime) and publishes it: a valid API key → 200 on `/keyed`; a valid RS256 JWT with the right issuer/audience → 200 on `/jwt` | Pass |
| Invalid and revoked credentials rejected | Missing, unknown and malformed keys → 401 with one shared error code (no oracle), and a client-sent `X-Apishield-Consumer-Id` is not trusted (401); JWT: missing, expired, wrong audience, wrong issuer, `alg: none`, tampered and query-string tokens are all denied (401/403); revoking a key → 401 observed 2 ms after the revoke call (budget 5 s) | Pass |
| Concurrent rate-limit test returns the expected 429s | 150 concurrent requests against a 100/60 s per-consumer limit → exactly 100×200 and 50×429, each 429 with a valid `Retry-After` (1–60); another consumer keeps its own bucket, and a spoofed `X-Forwarded-For` does not reset it | Pass |
| Upstream outages handled | In CI: Envoy smoke GW-UP-08 accepts a health-checked cluster within the 15 s deadline; Pest covers the rendered health checks and retries only on GET/HEAD/OPTIONS routes; the Phase 3 spec splits traffic across rest-a/rest-b. Traffic moving off an unhealthy target (and an 80.0% measured split for 80/20) was observed by the gateway smoke in the gateway worktree, not yet in a CI job | Pass (runtime failover evidence is local, see limitations) |
| Fail closed on our own outages | CI step "Fail closed on policy-service and Redis outages": baseline 401 (0.0016 s); policy stopped → protected route 503 (0.0012 s), open route 200; policy back → 401; Redis paused → protected route 503 (0.1026 s), open route 200; Redis back → 401 | Pass |
| No secret exposure | Key secret shown once (`api-key-secret` reveal) and stored only as an HMAC-SHA256 digest with a 64-hex pepper; every gateway denial body is rewritten to the generic `gateway_error` JSON; `.state/phase3.json` holds no secrets; policy service reads `apikey:*` read-only through its own Redis ACL user | Pass |
| No policy bypass | IP deny of `0.0.0.0/0` + `::/0` → 403 even with a spoofed `X-Forwarded-For` (XFF untrusted, 0 trusted hops); non-canonical CIDR → 422 `cidr_not_canonical`; ext_authz is disabled per route, so a route the renderer forgot gets 503, not open access; `failure_mode_allow: false` | Pass |
| Tests pass | 17/17 CI jobs: Pint, Larastan L8, composer audit, Pest 427 passed + 3 skipped (the live group, which runs in the stack job), ESLint, tsc, Vitest 259, build, API-contract, npm audit, Go ×4 incl. `gateway/policy` (gofmt, vet, race tests, build), Envoy smoke (Phase 2 + Phase 3 checks passed), stack + live gateway Pest (3 passed, 25 assertions) + Playwright 19 passed (mobile skips by design) | Pass |

### Security and isolation checks proven in CI
- The policy service publishes no ports, joins only the `cache` network, and talks to Envoy over a unix socket in the `policy-socket` volume (mounted only by `policy` and, read-only, by `envoy`). It runs read-only with all capabilities dropped.
- Redis ACL user `apishield_policy`: read-only on `apikey:*`, read/write on `rl:*`, a short command allowlist.
- An env tag mismatch in a key is rejected before any Redis lookup.

### Problems found and fixed during Phase 3 (from CI evidence)
1. The first full-stack run stalled a publish for 30 s: Envoy's ECDS ignores a `jwt.json` whose resources hash is unchanged (no `config_reload`, confirmed in Envoy v1.40.2 source), so the reconciler waited for a reload that never came. `FileTransition` now writes such a file without observing it; the fake Envoy mirrors the behaviour and a regression test covers it (`cd6b678`).
2. The CI outage step exited silently: curl's `-w` output had no trailing newline, so `read` failed under `bash -e` (`5f2ce07`).
3. The outage probe first used a made-up env tag, which the policy service rejects before touching Redis, so it would not have exercised the Redis path; it now uses the real env tag from the spec's state file.

### Known limitations after Phase 3
- No local `make up` evidence until OrbStack is installed.
- Rate limiting is a fixed window aligned to the epoch: up to 2× the limit can pass across a window boundary (ADR-0016).
- Health-check failover (traffic leaving an unhealthy target) has local evidence only; no CI job stops an upstream yet.
- GW-UP-06 proves the rendering rule (no `retry_policy` on POST routes), not that Envoy declines to retry at runtime.
- Deferred: GW-KEY-05 (failed-auth limiter), trusting N proxy hops in `X-Forwarded-For`, THREAT_MODEL §7.4 secret references.
- Backend gaps: no seeded JWT issuer; keys kept active during a rotation grace period count toward the 10-active-key limit; updating a CORS policy does not re-check the routes it is attached to; no real-TLS tests for the SSRF-safe JWKS client; README not yet updated for the policy service.
- Dashboard contract gaps: policies and issuers return only `route_count`, not route ids; a stored inline JWKS cannot be read back; the default name for a rotated key is chosen in the browser; some error `details` shapes are assumed.
- Carried from Phase 2: Envoy adds `x-envoy-external-address` upstream (not yet analysed); GATEWAY_CONTRACT amendments (bootstrap `.json`, uid 65532) await approval; the backend's untracked Boost `CLAUDE.md`/`AGENTS.md` await an owner decision.

### Next: Phase 4 (starts only on owner instruction)
See PRD §11 for the Phase 4 scope and gate.

---

# Phase 2 record

## Phase 2 — real gateway

**Gate verdict: PASS in CI** (run 47531283633, 16/16 jobs green).

### Phase 2 gate (PRD §11)
| Gate item | Evidence | Result |
|---|---|---|
| Register upstream, create route | Seeded REST service (rest-a 75 / rest-b 25) and `/v1` route; Playwright creates a `/v2` route with `prefix_rewrite` through the dashboard's same-origin proxy (201) | Pass |
| Validate/publish and curl the actual gateway | Playwright `phase2-gateway.spec.ts`: validate → `valid: true`; publish (202, `Idempotency-Key`) → deployment `applied`; 40 requests to `127.0.0.1:8080` with `Host: dev.storefront.acme.localhost` all 200, both `rest-a` and `rest-b` answered; before publishing the same request was 404 | Pass |
| Route collision rejected | Playwright: duplicate of `/v1` (same methods, match, path, priority) → 409 `route_conflict` | Pass |
| Invalid config preserves previous route | Live Pest group `gateway` in the stack (`compose.ci.yaml` `gateway-tests`, fail-on-warning/risky/skipped): CFG-17 for an invalid RDS regex and an invalid CDS cluster → deployment `failed` / `envoy_rejected` with the right `rejected_resource`, files restored to LKG byte-for-byte, Envoy `version_text` unchanged, route still 200; OUT-ENVOY-02 → files on disk are LKG; CI then restarts Envoy and `/v1/items` serves 200 from disk | Pass (3 passed, 25 assertions) |
| Rollback tested | Playwright: publish v2 → `/v2/items` 200; rollback to v1 (202) → `applied`; `/v2/items` 404, `/v1/items` 200; applied version is new with `rolled_back_from_version_id` = v1 (append-only history) | Pass |
| Gateway node health honest | Playwright: node `healthy`, `stale: false`, `environment.in_sync: true` after the heartbeat | Pass |
| Tests pass | 16/16 CI jobs: Pint, Larastan L8, composer audit, Pest 371 passed + 3 skipped (the live group, which runs in the stack job), ESLint, tsc, Vitest 198, build, API-contract, npm audit, Go ×3 (gofmt, vet, race tests, build), Envoy smoke (no backend), stack + Playwright 13 passed / 5 skipped (mobile skips by design) | Pass |

### Security and isolation checks proven in CI
- Envoy joins only the `edge` and `upstreams` networks (never `db`, `cache`, `frontend`). Upstreams sit on an internal network and publish no ports.
- Only `horizon`, `gateway-init` and `envoy` mount the gateway volumes. Envoy mounts the config read-only, and its admin API is a unix socket (no admin port on any network). `horizon` (uid 1000) reaches it.
- An unknown `Host` gets a generic JSON 404 and never reaches an upstream. Envoy smoke: encoded slashes/backslashes → 400, path normalization, client `x-apishield-*`/`x-envoy-*` stripped, 431 on oversized/too many headers, underscore headers → 400.
- Upstream destinations are restricted to an exact-hostname allowlist (`APISHIELD_UPSTREAM_ALLOWED_HOSTS`); internal service names and reserved suffixes are always refused.
- Single writer: one global reconcile lock across environments, with LKG restore on rejection; the live tests stop horizon and scheduler while they own the files.

### Problems found and fixed during Phase 2 (from CI evidence)
1. Phase 1 backend tests broke on the Phase 2 schema until the backend landed (`cdf5a5e`); fixed in the same phase, CI green since.
2. Go builds in the CI container failed on VCS stamping: `-buildvcs=false`.
3. The live gateway tests first showed 3 PHPUnit **warnings** (missing `/app/.env` in the CI image), and `php artisan test` did not honour `--fail-on-warning`. The CI image now has an empty `.env` and runs `vendor/bin/pest` with fail-on-warning/risky/skipped, so only a clean pass counts.

### Known limitations after Phase 2
- No local `make up` evidence until OrbStack is installed; port 8080 must also be free (or set `GATEWAY_PORT`).
- The Playwright gate drives the gateway flow through the signed-in browser session and the real API. The dashboard pages (services, routes, configurations, gateway nodes) are covered by Vitest (198 tests), not by UI-click E2E; no screenshots were captured yet (PRD §12 asks for them by Phase 5).
- Envoy smoke `RESULT` lines to record in GATEWAY_CONTRACT §12: Envoy itself adds `x-envoy-external-address` upstream despite `suppress_envoy_headers` (observed, not yet analysed; client-sent `x-envoy-*` headers are stripped); with early header removal disabled, a client `x-apishield-tenant` would reach the upstream, so that bootstrap setting is load-bearing; Envoy exits on missing files, so the launcher wait + `gateway-init` are required.
- Contract gaps raised by the frontend: no draft-status endpoint (the configurations page POSTs `validate` to show the pending diff), no environment production flag, no organization rename, no role on `/me`, no filters on `listRoutes`, and the `q` parameter's "slug" wording.
- GATEWAY_CONTRACT amendments still to approve: bootstrap file is `.json`, Envoy runs as uid 65532.
- The backend skeleton's `CLAUDE.md`/`AGENTS.md` (Laravel Boost bootstrap) remain untracked pending an owner decision.

---

# Phase 1 record

## Phase 1 — foundation

**Gate verdict: PASS in CI; local check pending.**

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
