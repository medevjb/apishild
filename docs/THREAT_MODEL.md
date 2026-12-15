# APIShield threat model

| | |
|---|---|
| Status | **Phase 0 design draft.** Nothing described here is implemented or tested yet. Phase 4 update (2026-12-06): §1.1, the diagram, TB-9, §6.9 T-FETCH-03/04, §6.10 (T-TEL-01..13), new §6.10a (T-AUD-01..03) and R-15, R-19..R-22 now follow ADR-0017; Phase 4 rows are designed, not yet implemented. |
| Date | 2026-12-05 |
| Owner | Security reviewer (this file), reviewed by the lead at each phase gate |
| Inputs | `docs/APIShield-CLAUDE-PRD.md` (§3, §5, §6, §10, §11, §12), `docs/VERSIONS.md`, owner-approved architecture decisions of 2026-12-05 |
| Companion | `docs/TEST_MATRIX.md` (every "Verified by" ID below is defined there), `SECURITY.md` |

## How to read this document

- Each threat has an ID (`T-<area>-NN`), a mitigation, the FR and phase that owns it, the test that will verify it, and the residual risk that remains after the mitigation.
- **Every mitigation is currently "Planned".** A mitigation may be described as "verified" only after its listed test exists, runs against the real component (real Postgres, Redis, Envoy), and passes; the phase report must cite the command and result. This document does not claim any control works.
- Envoy settings named here are requirements for the gateway engineer, written against Envoy v1.40.2. Where Envoy behaviour is stated (defaults, parser behaviour), it is a claim to be confirmed by the listed gateway integration test, not a guarantee. If a test contradicts this document, the test wins and this document is corrected.
- When a mitigation changes, update the threat row, the test matrix row, and the residual-risk register together.

---

## 1. Scope and assumptions

### 1.1 In scope

The V1 system described in PRD §1–§10 as constrained by the 2026-12-05 decisions:

- Next.js 16 dashboard served at `localhost:3000`, which rewrites `/api/*` and `/sanctum/*` to Laravel (single browser origin).
- Laravel 13 control plane (FrankenPHP, PHP 8.4) at `localhost:8000`, Horizon workers, scheduler, the configuration reconciler.
- PostgreSQL 18 and Redis 8 (internal only).
- One shared Envoy v1.40.2 gateway at `localhost:8080` serving all tenants, configured from filesystem dynamic config in a shared named volume; Envoy admin on an internal-only channel.
- Go ext_authz (gRPC) policy service for API keys and policy decisions; Envoy-native `jwt_authn`, `cors`, `rbac`.
- Rate limiting backed by Redis (mechanism chosen in the Phase 3 spike, see §7.2).
- Telemetry (Phase 4, ADR-0017): Envoy's gRPC Access Log Service streams entries over a unix socket to a Go receiver, which writes redacted, batched rows into Postgres as a least-privilege role. Optional Prometheus/Grafana profile.
- OpenAPI import (Phase 4): document text pasted or uploaded in the dashboard, parsed in the Laravel request with hard limits; never fetched.
- Outbound fetches: JWKS (Phase 3), and later nothing else in V1 (OpenAPI import is local file upload only).
- Future AI diagnostics module (V3), modelled now so V1 data handling does not block it.
- The local developer workflow and supply chain (Composer, npm, Go modules, container images).

### 1.2 Assumptions

| ID | Assumption | If it is false |
|---|---|---|
| AS-01 | The host machine and the owner's OS account are trusted. Anyone with a shell as the owner can read volumes, `.env`, and Docker state. | Out of scope; nothing here defends against a compromised host. |
| AS-02 | Docker networks behave as documented: a container is reachable only from networks it is attached to, and `internal: true` networks have no external egress. | Network segmentation controls (T-UP-01, T-CFG-08, T-DATA-03) lose their defence-in-depth layer; application validation remains. |
| AS-03 | Published ports are bound to `127.0.0.1` only. Other machines on the LAN cannot reach any service. | Every "local only" limitation becomes an exposure; see SECURITY.md limitations. |
| AS-04 | Traffic is plain HTTP on loopback and on internal Docker networks. TLS is not configured in V1. | Not applicable; production TLS is out of scope (§8). |
| AS-05 | Browsers used with the dashboard are current and enforce SameSite, CSP and host-only cookie rules. | CSRF and XSS defences weaken; Laravel CSRF tokens remain the primary CSRF control. |
| AS-06 | Users of the dashboard are created by the owner (seed or artisan command or owner invite). There is no public signup. | Account-creation abuse becomes in scope. |
| AS-07 | Tenant administrators are untrusted relative to other tenants and to the platform (PRD §10). They can enter arbitrary strings in every field they can edit. | n/a, this is the design basis. |
| AS-08 | Upstream services registered by tenants are untrusted (PRD §10): they can return arbitrary headers and bodies, be slow, or try to reach internal services. | n/a, this is the design basis. |
| AS-09 | On macOS, Docker (OrbStack) port publishing goes through NAT, so the peer address Envoy sees for host traffic is a VM or bridge gateway address, not `127.0.0.1`. | IP policy tests need adjusting; see T-GW-02. |
| AS-10 | Only one reconciler instance writes the Envoy config volume at a time (enforced by a lease, T-CFG-09). | Concurrent writes could interleave. |

---

## 2. Assets

| ID | Asset | Why it matters | Where it lives |
|---|---|---|---|
| A-01 | Dashboard user credentials and sessions | Full control of a tenant's gateway config | Postgres (password hashes, sessions if DB driver), browser cookies |
| A-02 | Tenant configuration (services, routes, policies) and its integrity | Misrouting or policy removal exposes tenants' upstreams | Postgres; immutable snapshots; rendered Envoy config |
| A-03 | API key secrets and their digests; HMAC pepper | Key compromise lets anyone call protected upstreams | Raw key: shown once, never stored. Digest: Postgres + Redis runtime state. Pepper: server-side secret (Laravel + policy service) |
| A-04 | JWT issuer configuration and JWKS | Wrong keys accept forged tokens | Postgres; snapshot (if `local_jwks`) or Envoy cache (if `remote_jwks`) |
| A-05 | Secret material referenced by config (upstream credentials, HMAC webhook secrets in V2) | Credential theft | Secret store behind a reference (backing store undecided, see §7.4); never in snapshots, logs or UI |
| A-06 | Envoy admin interface | Unauthenticated: can dump all tenants' config, shut Envoy down, change runtime and health state | Envoy container, internal channel only |
| A-07 | Gateway availability and correct enforcement | The product's core promise | Envoy, policy service, Redis |
| A-08 | Request logs and metrics | Contain tenant traffic metadata; must be redacted and tenant-scoped | Envoy log output, ingestion pipeline, Postgres |
| A-09 | Audit log integrity | Accountability; append-only promise | Postgres `audit_logs` |
| A-10 | Tenant isolation boundary | One tenant must never read or change another's data or traffic | Everywhere |
| A-11 | Internal services (Postgres, Redis, Laravel internals, policy service, Envoy admin) | SSRF targets | Internal Docker networks |
| A-12 | Build and dependency integrity | A compromised package runs with full app privileges | Lockfiles, images, CI |
| A-13 | Portfolio artefacts (screenshots, GIFs, benchmark claims) | Can leak keys; can overclaim | `docs/`, README |

---

## 3. Actors

| ID | Actor | Capabilities | Goals |
|---|---|---|---|
| ACT-01 | Malicious API client (PRD §10) | Sends arbitrary bytes to `localhost:8080`; controls every request header, path, method, body and framing | Bypass auth, policies and rate limits; smuggle requests; forge identity; reach internal services; exhaust resources |
| ACT-02 | Untrusted administrator within one tenant (PRD §10) | Authenticated dashboard user with owner/admin/editor role in tenant A; controls every config field the role allows | Read or change tenant B; escalate inside tenant A; SSRF to internal services through upstreams or JWKS URLs; inject config into the shared Envoy; exfiltrate secrets |
| ACT-03 | Cross-tenant user | Authenticated user of tenant B (any role) | Enumerate or access tenant A resources by ID, filter, nested URL, or shared global names (hostnames) |
| ACT-04 | Lower-privileged member | Viewer or editor in a tenant | Gain admin/owner rights; remove the last owner; act beyond role |
| ACT-05 | Untrusted upstream (PRD §10) | Controls responses to proxied requests; may control DNS for its own hostname | Set cookies on `localhost`; trigger retries or health side effects; DNS-rebind to internal addresses; inject content into logs and the AI module |
| ACT-06 | Compromised logs and documents (PRD §10) | Content that APIShield parses or displays: access-log fields, OpenAPI documents, JWKS responses, upstream names | XSS in the dashboard; log forgery; parser DoS (YAML bombs); prompt injection into the AI module |
| ACT-07 | Dependency compromise (PRD §10) | Malicious code in a Composer, npm or Go package or container image | Code execution inside a service; secret theft |
| ACT-08 | Malicious website visited by the owner | JavaScript in the owner's browser; can use DNS rebinding to target `127.0.0.1` ports | Reach unauthenticated local endpoints (Horizon, health, debug pages); CSRF |
| ACT-09 | Unauthenticated network caller on internal networks | A compromised container (for example an upstream) | Call the policy service directly, read Redis, reach Envoy admin |

Outside the model: an attacker with host OS access (AS-01), physical access, or the owner acting maliciously.

---

## 4. Trust boundaries

### 4.1 Diagram

Planned Docker network layout. Compose is owned by the lead/platform agent; these are security requirements for it, verified by OPS-01 and OPS-02.

```mermaid
flowchart LR
  subgraph HOST["Host loopback 127.0.0.1 (TB-0)"]
    BR["Owner's browser"]
    CLI["API client / curl / k6<br/>(untrusted)"]
    WEB["Malicious website JS<br/>(DNS rebinding)"]
  end

  subgraph FE["net: frontend (internal)"]
    DASH["Next.js dashboard :3000<br/>rewrites /api, /sanctum"]
  end

  subgraph CP["net: backend (internal)"]
    API["Laravel API :8000<br/>FrankenPHP"]
    WRK["Horizon workers<br/>scheduler"]
    REC["Config reconciler"]
    PG[("PostgreSQL 18")]
    RD[("Redis 8")]
  end

  subgraph ADM["admin channel (unix socket or internal net)"]
    EADM["Envoy admin<br/>(no auth)"]
  end

  subgraph DP["net: edge + upstreams + authz"]
    ENV["Envoy v1.40.2 :8080<br/>jwt_authn, cors, rbac,<br/>ext_authz, ratelimit"]
    PS["Go policy service<br/>(ext_authz gRPC)"]
    UP["Sample upstreams<br/>(untrusted)"]
  end

  subgraph EXT["External egress (restricted)"]
    JWKS["Remote JWKS hosts"]
  end

  VOL[["Named volume:<br/>Envoy dynamic config"]]
  TELR["Telemetry receiver (Go)<br/>unix socket only, net: db"]
  AI["AI module (V3)<br/>read-only tools"]

  BR -- "TB-1 cookies, CSRF" --> DASH
  WEB -. "TB-1 rebinding" .-> DASH
  DASH -- "TB-2 proxied API calls" --> API
  API -- "TB-3" --> PG
  API -- "TB-3" --> RD
  WRK -- "TB-3" --> PG
  WRK -- "TB-3 runtime state sync" --> RD
  REC -- "TB-4 atomic rename (only writer)" --> VOL
  VOL -- "read-only mount" --> ENV
  REC -- "TB-4 observe applied version" --> EADM
  EADM --- ENV
  CLI -- "TB-5 untrusted requests" --> ENV
  ENV -- "TB-6 gRPC Check, bounded timeout" --> PS
  PS -- "TB-6 key digests, counters" --> RD
  ENV -- "TB-7 proxied traffic" --> UP
  WRK -- "TB-8 SSRF-safe fetch" --> JWKS
  ENV -- "TB-9 gRPC access logs (unix socket)" --> TELR
  TELR -- "TB-9 batched COPY, role apishield_telemetry" --> PG
  AI -. "TB-10 redacted read-only (V3)" .-> PG
```

The policy service needs Redis, and Laravel needs Redis. Envoy and the upstreams must **not** be attached to any network that reaches Redis, Postgres, Laravel or Envoy admin. If one Redis instance serves both Laravel and the policy service, the policy service joins a dedicated network with Redis that neither Envoy nor upstreams join, and uses a Redis ACL user limited to its key patterns (T-DATA-03).

### 4.2 Boundary list

| ID | Boundary | Crossing data | Trust change |
|---|---|---|---|
| TB-0 | Host ↔ published ports | Everything from the owner's machine | Any local process or website (via rebinding) can connect |
| TB-1 | Browser ↔ dashboard | Session cookie, XSRF-TOKEN, HTML/JS | Untrusted browser input |
| TB-2 | Dashboard ↔ Laravel API | Proxied API requests with cookies | Authenticated but untrusted tenant users |
| TB-3 | Laravel ↔ Postgres/Redis | Queries, runtime state | Trusted services; app role must still be least-privileged |
| TB-4 | Reconciler ↔ Envoy config volume and admin | Rendered config, applied-version observations | Control plane drives data plane; admin is unauthenticated |
| TB-5 | Client ↔ Envoy | Arbitrary HTTP | Fully untrusted |
| TB-6 | Envoy ↔ policy service (and policy service ↔ Redis) | Check requests with selected headers; allow/deny decisions | Internal, must be authenticated (PRD §3) |
| TB-7 | Envoy ↔ upstreams | Proxied requests and responses | Upstreams untrusted |
| TB-8 | Laravel ↔ external JWKS (and any future outbound fetch) | URLs from tenant admins; responses from the internet | SSRF and untrusted content |
| TB-9 | Envoy → telemetry receiver (unix socket) → Postgres → API/UI | Attacker-influenced log fields (path, user agent, JWT `sub`) | Log content untrusted; the receiver is the redaction boundary |
| TB-10 | Data → AI module (V3) | Redacted logs, metrics, config | Untrusted content entering an LLM prompt |
| TB-11 | Supply chain → build | Packages and images | Third-party code |

---

## 5. Security invariants

These are the rules the mitigations below implement. A phase cannot pass its gate if a test for one of these fails.

1. **Tenant identity comes from authenticated membership**, never from a request body, header, hostname string, or log field.
2. **Cross-tenant resource access returns 404**, indistinguishable from a missing resource.
3. **The gateway trusts no client-supplied identity header.** Reserved headers are removed before any HTTP filter runs; only gateway components set them.
4. **Policy follows the route, not a second path parser.** Policies are attached to rendered routes (per-route filter config, route metadata), so routing and enforcement always agree on which route matched.
5. **Security-required checks fail closed** with bounded timeouts: ext_authz `failure_mode_allow: false`, rate-limit `failure_mode_deny: true` on security-required routes, every policy-service error path returns deny or unavailable.
6. **Rendered config is built as data and serialized**, never assembled from string templates, and is validated by Envoy before it is written.
7. **Applied state is observed, never inferred.** The UI shows "applied" only for a version Envoy reports, with a timestamp; otherwise pending, failed, or stale.
8. **No secret plaintext** in snapshots, logs, errors, metrics, audit records, screenshots, or AI prompts. Raw API keys exist only in the creation response.
9. **Outbound connections to tenant-supplied destinations pass one SSRF policy** (deny loopback, link-local, private, metadata, and internal service names unless explicitly allowlisted for the local demo) and are additionally constrained by network segmentation.
10. **Runtime credential state is an allowlist.** A missing or evicted Redis record means "deny", never "allow".

---

## 6. STRIDE analysis by boundary

Columns: **ID**, **STRIDE** (S spoofing, T tampering, R repudiation, I information disclosure, D denial of service, E elevation of privilege), **Threat**, **Mitigation (planned)**, **Owner FR / phase**, **Verified by** (test IDs in `docs/TEST_MATRIX.md`), **Residual risk**.

### 6.1 Browser ↔ dashboard (TB-0, TB-1)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-WEB-01 | S | Login brute force and credential stuffing. | Laravel rate limiter keyed by normalized email + client IP (proposal: 5 failures/min, then 429 with Retry-After); bcrypt/argon2id hashing; generic failure message. | FR-01 / P1 | AUTH-03, AUTH-14 | No MFA in V1. Per-IP keying depends on correct proxy trust (T-WEB-08). |
| T-WEB-02 | I | User enumeration through different login responses or timing. | Identical status and body for unknown user and wrong password; hash a dummy password for unknown users. | FR-01 / P1 | AUTH-04 | Small timing differences may remain; measured, not gated. |
| T-WEB-03 | S | Session fixation. | `session()->regenerate()` on login; `invalidate()` and `regenerateToken()` on logout. | FR-01 / P1 | AUTH-05, AUTH-06, AUTH-02 | Low. |
| T-WEB-04 | T/E | CSRF on state-changing API calls. | Sanctum SPA stateful auth with CSRF via `XSRF-TOKEN` cookie → `X-XSRF-TOKEN` header; SameSite=Lax session cookie; no state change on GET; stateful domains limited to `localhost:3000`. | FR-01 / P1 | AUTH-07, AUTH-08, AUTH-15 | Low while all mutations are non-GET (enforced by AUTH-08). |
| T-WEB-05 | I/E | XSS through untrusted data rendered in the dashboard (resource names, log paths, user agents, OpenAPI descriptions, upstream names, audit diffs). | React escaping only; ESLint `react/no-danger` blocks `dangerouslySetInnerHTML`; CSP with `script-src 'self'` plus nonces; no Markdown/HTML rendering of untrusted text in V1. | FR-11, FR-15 / P1–P4 | FE-03, FE-04, FE-05, OAS-07, TEL-04 | Third-party component bugs; CSP reduces impact. |
| T-WEB-06 | I | Session tokens readable by script or stored in localStorage. | HttpOnly session cookie; no tokens in localStorage, sessionStorage or IndexedDB (owner decision). | FR-01 / P1 | FE-02, AUTH-09 | XSS can still act as the user while the page is open. |
| T-WEB-07 | T | Clickjacking of destructive actions. | `frame-ancestors 'none'` and `X-Frame-Options: DENY`. | P1 | FE-04 | Low. |
| T-WEB-08 | S | Client IP lost or spoofable behind the Next.js rewrite proxy: Laravel sees the Next.js container as the client, so per-IP throttling and audit IPs collapse to one address; trusting all proxies would let a browser forge `X-Forwarded-For`. | Laravel `TrustProxies` trusts only the dashboard container's network; Next.js must overwrite (not append) client-supplied forwarding headers, or Laravel must take the right-most untrusted entry. Behaviour of the Next.js 16 rewrite proxy must be confirmed by test. | FR-01 / P1 | AUTH-10 | If Next.js cannot be configured to overwrite, the login limiter falls back to email-only keying (documented). |
| T-WEB-09 | I/S | **Cookies are not port-isolated.** A host-only cookie for `localhost` is sent to `localhost:8080` too. If a gateway route were reachable with `Host: localhost`, an untrusted upstream would receive the dashboard session cookie, and an upstream `Set-Cookie` for `localhost` could overwrite `XSRF-TOKEN` or the session (cookie tossing). | Gateway hostnames must not be `localhost`, an IP literal, or a name the dashboard uses; tenant hostnames are `{environment}.{project}.{organization}.localhost` (ADR-0015 §5), so the dashboard's host-only `localhost` cookies are never sent to them; Envoy has no catch-all virtual host, so `Host: localhost` on :8080 gets a local 404 and never reaches an upstream; session cookie set without a `Domain` attribute. | FR-04, FR-08 / P1–P2 | AUTH-11, GW-HDR-05, GW-HDR-06, TEN-09, GW-UP-04 | A user who sets a browser to visit an upstream directly on another localhost port is outside the gateway's control. |
| T-WEB-10 | E/I | DNS rebinding from a malicious website to `127.0.0.1:3000/8000/8080` reaching unauthenticated endpoints (Horizon is open in `APP_ENV=local` by default; health, debug pages). Cookies are not sent to the attacker's hostname, so this mainly hits endpoints that need no session. | Host-header allowlist in Laravel (`TrustHosts`/host validation) and in the dashboard; Horizon gate requires an authenticated owner in every environment; no Telescope in the default stack; Envoy rejects unknown Host values. | P1–P2 | AUTH-12, OPS-03, GW-HDR-05 | Browsers' Private Network Access protections vary; not relied upon. |
| T-WEB-11 | E | Framework-level authorization bypass in the dashboard (for example the 2025 Next.js middleware bypass class, CVE-2025-29927). | Next.js middleware is never an authorization control. Laravel authorizes every request; UI hiding is cosmetic. Next.js pinned and audited. | FR-01 / P1, P5 | FE-07, RBAC-01, SUP-02 | New framework vulnerabilities; mitigated by server-side authorization. |
| T-WEB-12 | S | Open redirect after login (`?next=//evil.example`) used for phishing. | Accept only relative, same-origin paths beginning with a single `/`. | P1 | FE-06 | Low. |

### 6.2 Dashboard ↔ Laravel API: authorization, tenancy, RBAC (TB-2)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-API-01 | I/E | Tenant IDOR: tenant B user requests tenant A's organization, project, environment, service, route, consumer, key, policy, configuration, log or audit ID. | Resolve every resource through the authenticated user's memberships (organization → project → environment → resource); Laravel policies on every action; 404 for anything outside the user's tenants. UUIDs are not treated as secrets. | FR-01, FR-02 / P1 onward (each phase extends to new resource types) | TEN-01, TEN-02, TEN-04, TEN-07 | Regressions when new endpoints are added; RBAC-01 fails on any route without an authorization entry. |
| T-API-02 | E | Nested-resource mismatch: `/environments/{envA}/routes/{routeOfEnvB}` or a key ID under the wrong consumer. | Scoped route-model binding (`scopeBindings()`) and parent-constrained queries. | FR-02, FR-04 / P2 | TEN-03 | Low once the route-inventory test covers every nested route. |
| T-API-03 | E | Tenant or role taken from the request body or mass assignment (`organization_id`, `environment_id`, `role`). | Form Requests whitelist fields; tenant keys never fillable; tenant from route parameter + membership only. | FR-01 / P1 | TEN-05, TEN-06, RBAC-07 | Low. |
| T-API-04 | E | Role escalation: viewer mutates; editor manages members or policies beyond its role; admin grants owner or changes an owner. | Single permission matrix (role × action) in code and in a data-driven test generated from the route list; admin cannot grant, modify or remove owners. | FR-01 / P1 | RBAC-01, RBAC-02, RBAC-03, RBAC-06, FE-07 | Matrix itself may be wrong; reviewed by the lead and security at P1 gate. |
| T-API-05 | D/E | Last-owner demotion, removal or self-leave; two owners demoting each other concurrently leaving zero owners. | In one transaction: lock the organization's owner memberships (`SELECT ... FOR UPDATE`), count, reject if the change would leave zero owners (409). Optional DB trigger as backstop. | FR-01 / P1 | RBAC-04, RBAC-05 | Low with row locking; RBAC-05 runs real concurrent Postgres transactions. |
| T-API-06 | I | Enumeration through 403 vs 404, error detail, or uniqueness errors. | Uniform 404; uniqueness errors for tenant-scoped names only within the tenant. Global hostname uniqueness necessarily reveals that a hostname is taken; message says "unavailable" without naming the owner. | FR-01, FR-04 / P1–P2 | TEN-07, TEN-09 | Hostname existence is observable (accepted, R-09). |
| T-API-07 | T | Lost updates from concurrent edits. | Optimistic concurrency (version / `If-Match`) → 409. | §6 / P2 | CFG-08 | Low. |
| T-API-08 | T/D | Double publish from retries or double clicks. | Idempotency key on publish, scoped to user + environment. | FR-10 / P2 | CFG-07 | Low. |
| T-API-09 | I | Error responses leak stack traces, SQL, internal hostnames, or secrets (scaffold `.env.example` has `APP_DEBUG=true`). | API exception handler always returns the error envelope; demo and test profiles run with `APP_DEBUG=false`; exceptions logged server-side with redaction. | §7 / P1 | API-01, API-03, LEAK-03 | A developer running with debug on sees details locally (acceptable; never in demo). |
| T-API-10 | D | Unbounded queries and page sizes. | Max page size; bounded filters; authenticated API rate limit. | §7 / P1 | API-04 | Low. |
| T-API-11 | I/E | Tenant context leaking between requests in long-lived processes (FrankenPHP worker mode, Horizon workers) through static state or singletons; queued jobs acting on a resource whose tenant changed. | No request-scoped tenant state in singletons; if FrankenPHP worker mode is enabled, scoped container bindings reset per request; jobs carry explicit IDs and re-check ownership before acting. | FR-01 / P1–P2 | TEN-08, TEN-11 | Depends on discipline across modules; TEN-08 is the regression net. |
| T-API-12 | R | Administrator denies making a change. | Audit log from Phase 1: actor, tenant, action, resource, timestamp, correlation ID, redacted before/after; written in the same transaction as the change. | FR-16 / P1 | AUD-01, AUD-02, AUD-03 | See T-DATA-02 for tampering. |
| T-API-13 | S/E | User or membership creation abused (no public signup, but an invite flow could be abused). | Users created by seed, artisan command, or owner/admin invite only; invite tokens random, single-use, expiring, stored hashed; no registration routes. | FR-01 / P1 | AUTH-13, RBAC-08 | Invite flow not yet specified (open question). |

### 6.3 Laravel ↔ Postgres and Redis (TB-3)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-DATA-01 | T/I | SQL injection through filters and sort parameters. | Eloquent/query-builder bindings only; sort and filter columns allowlisted. | §7 / P1 | API-05 | Low. |
| T-DATA-02 | T/R | Audit log tampering. A Postgres trigger can be dropped by the table owner; Laravel normally connects as the owner. | Trigger rejects UPDATE, DELETE and TRUNCATE on `audit_logs`; the runtime DB role is **not** the table owner (separate migration role), so it cannot drop the trigger. | FR-16 / P1 | AUD-04, AUD-05 | A DB superuser can still alter history; append-only is against the application, not against the DB admin (R-07). |
| T-DATA-03 | I/T/E | Redis reachable by Envoy, upstreams, or any container; Redis without authentication. | Redis only on internal networks that Envoy and upstreams do not join; `requirepass`/ACL users per service (Laravel; policy service limited to its key patterns); no host port. | §9 / P1, P3 | OPS-01, OPS-02 | A compromised Laravel container has full Redis access. |
| T-DATA-04 | I | Postgres reachable from host or data-plane containers. | No host port; backend network only. | §9 / P1 | OPS-01, OPS-02 | Low. |
| T-DATA-05 | I | Database or Redis dump reveals API keys. | Only HMAC-SHA256(pepper, key) digests and prefixes stored; pepper not in DB; keys carry ≥256 bits of entropy, so digests are not brute-forceable even if the pepper leaks. | FR-05 / P3 | KEY-01, KEY-02 | Pepper rotation requires a digest version field (open question). |
| T-DATA-06 | T | Revocation lost between DB and Redis (job lost, Redis write failed), leaving a revoked key valid at the gateway. | After DB commit: synchronous best-effort Redis removal plus a queued sync job; periodic full reconciliation of Redis against DB; the revoke API reports "propagation pending" when the Redis write failed; policy service also checks `expires_at`. | FR-05 / P3 | KEY-05, KEY-07, OUT-WORKER-02, PERF-REV-01 | Window between commit and Redis update; bounded by the measured propagation target (R-04). |
| T-DATA-07 | I | Secrets referenced by config stored in plaintext, or `APP_KEY`/pepper committed. | Secret references only in domain objects and snapshots; backing store encrypted (decision pending, §7.4); `.env` gitignored, `.env.example` holds placeholders only. | §3, §10 / P2–P3 | CFG-14, LEAK-01, LEAK-05 | Encryption at rest uses keys on the same host (R-08). |
| T-DATA-08 | D | Unbounded growth of `request_logs` and metrics. | Retention job; bounded ingestion batches; indexes on tenant/time. | FR-11 / P4 | TEL-06 | Disk exhaustion under sustained floods (local only). |

### 6.4 Reconciler ↔ Envoy config volume and admin (TB-4)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-CFG-01 | T/E | **Config injection**: a tenant field (hostname, path, header name, regex, cluster name) containing newlines, quotes, YAML tags or JSON fragments alters the structure of the rendered Envoy config, for example adding a route to another tenant's host or disabling a filter. | Strict validation of every field before render (RFC 1123 hostnames, path character set, RFC 9110 header tokens, RE2 regex with program-size limit, numeric bounds); render a typed data structure and serialize with a JSON encoder (JSON is valid YAML); never use string templates; run `envoy --mode validate` on the candidate before writing. | FR-04, FR-10 / P2 | CFG-01, CFG-02, CFG-03 | Validator gaps for new field types; CFG-01 property test must be extended with each new field. |
| T-CFG-02 | T | Non-deterministic rendering (map order, timestamps, float formatting) yields spurious diffs and digest mismatches, hiding real changes. | Canonical JSON (sorted keys, no timestamps in snapshots); golden-file tests. | FR-10 / P2 | CFG-04 | Low. |
| T-CFG-03 | T/E | Cross-tenant collision in the shared Envoy: duplicate hostnames, a wildcard host (`*` or `*.localhost`) capturing other tenants' unmatched traffic, or colliding route/cluster names. | Globally unique hostnames (Postgres unique index on normalized lower-case host); wildcard hosts disallowed in V1; reserved names (`localhost`, IP literals, dashboard/API hostnames) rejected; Envoy resource names derived from immutable UUIDs, never from user-chosen names. | FR-04 / P2 | TEN-09, CFG-05, GW-HDR-06 | Hostname squatting between tenants (R-09). |
| T-CFG-04 | D | **Noisy neighbour**: Envoy filesystem config uses one CDS file and one LDS file for all tenants, so one tenant's invalid or oversized config would block every other tenant's publication. | Validate each environment's desired config independently; compose the global config from each environment's latest valid snapshot; an environment whose candidate fails keeps its last-known-good contribution; per-environment limits on routes, clusters and size. | FR-10 / P2 | CFG-06, CFG-09 | Global Envoy rejection for a reason not caught per environment still blocks everyone until fixed (R-05). |
| T-CFG-05 | T | Torn or partial config file read by Envoy. | Reconciler writes to a temp file in the same volume, fsyncs, then renames atomically (Envoy `path_config_source` with `watched_directory`); Envoy mounts the volume read-only; only the reconciler writes. | FR-10 / P2 | CFG-10, OPS-04 | Low. |
| T-CFG-06 | D | **Last-known-good lost on restart**: Envoy keeps a rejected update's predecessor in memory, but if the rejected file remains on disk, an Envoy restart loads it and starts with missing resources. | Validate before writing; on observed rejection, the reconciler restores the last-known-good files; the volume always holds the LKG set or the accepted candidate. | FR-10 / P2 | OUT-ENVOY-01, OUT-ENVOY-02, CFG-17 | A config that passes `--mode validate` but fails at runtime is still possible; restore path covers it. |
| T-CFG-07 | I/T | **Stale applied config shown as healthy**: UI infers "applied" from desired state, or shows an old observation after Envoy or the reconciler died. | "Applied" only when Envoy admin reports the matching `version_info` for every resource type; each observation timestamped; states applied, pending, failed, partial, stale/unknown; stale threshold (proposal 30 s) without a fresh observation. | FR-17 / P2 | HLTH-01, HLTH-02, HLTH-03, HLTH-04, OUT-RECON-01 | Observation proves Envoy accepted config, not that every upstream is reachable (FR-17 upstream health covers that). |
| T-CFG-08 | E/D/I | **Envoy admin abuse.** Admin has no authentication; `/config_dump` shows all tenants' config, `/quitquitquit`, `/healthcheck/fail`, `/runtime_modify`, `/logging` change behaviour. Reachable via (a) a published port, (b) **self-SSRF**: a tenant registers an upstream pointing at Envoy's own admin address (`127.0.0.1:9901`, the Envoy container name), so the gateway proxies to its own admin, (c) the Laravel SSRF client or any container on the admin network. | Admin never published; preferred: admin bound to a unix domain socket (`pipe`) on a volume shared only with the reconciler; otherwise a dedicated internal network joined only by Envoy and the reconciler. Upstream validation rejects loopback, Envoy's names and addresses, and the admin port. The reconciler only uses read endpoints. | FR-17, FR-03 / P2 | GW-ADM-01, GW-ADM-02, GW-ADM-03, SSRF-04, SSRF-06 | Any process with access to the socket or network has full admin control (accepted for reconciler only). |
| T-CFG-09 | T | Concurrent publishes or a reconciler crash mid-publish produce interleaved writes, duplicate applies, or versions stuck in "publishing". | Per-environment Postgres advisory lock for state transitions; a single global reconciler lease (Postgres advisory lock or Redis lock with a fencing token) because the Envoy files are global; reconcile loop is idempotent (desired vs applied); publishing times out to failed. | FR-10 / P2 | CFG-11, OUT-WORKER-01 | Low once lease and timeout are tested. |
| T-CFG-10 | T/E | **Rollback revives now-invalid state**: a prior snapshot references a hostname now owned by another tenant, an upstream destination no longer allowed, a deleted consumer, or belongs to another environment. | Rollback creates a new version from a prior snapshot of the **same** environment and runs the full current validation (hostname ownership, SSRF policy, references) before publishing. | FR-10 / P2 | CFG-12, CFG-13 | Low. |
| T-CFG-11 | I | Secrets in snapshots, diffs or the rendered config. | Snapshots contain secret references only; API key digests and revocations are runtime state, never in snapshots; canary-secret sweep over snapshots and rendered files. | §3 / P2–P3 | CFG-14, LEAK-01 | `local_jwks` embeds public keys only (not secret). |
| T-CFG-12 | T | Snapshot row tampered in the DB between validation and apply. | Reconciler recomputes the SHA-256 digest before apply and refuses on mismatch. | FR-10 / P2 | CFG-15 | Detects accidental corruption; an attacker with DB write access can recompute the digest (R-07). |
| T-CFG-13 | E | A renderer bug omits a route's security config or emits permissive options (`allow_missing_or_failed`, `failure_mode_allow: true`, per-route ext_authz `disabled`). | Security filters enabled at listener level; route-level disable rendered only when the route is explicitly public; render-time invariant checks fail the render on any permissive option. | FR-05–FR-08 / P2–P3 | CFG-16, GW-JWT-01, GW-KEY-02 | Low once CFG-16 runs on every render. |

### 6.5 Client ↔ Envoy (TB-5)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-GW-01 | S/E | **Forged identity headers**: client sends `x-apishield-consumer-id`, `x-apishield-tenant`, JWT payload headers, or `x-envoy-*` control headers. Route-level `request_headers_to_remove` runs in the router, after ext_authz and rate limiting, so it would both miss earlier filters and delete headers the gateway set. | Remove the reserved prefix (`x-apishield-*`, JWT forwarding headers) **before any filter** using HCM `early_header_mutation_extensions` (or a `header_mutation` filter first in the chain); ext_authz and `jwt_authn` then set authoritative values; router `suppress_envoy_headers`; Envoy's handling of external `x-envoy-*` request headers confirmed by test. | FR-05, FR-06 / P2–P3 | GW-HDR-01, GW-HDR-02, GW-HDR-03 | Upstreams that trust other headers we do not know about (document the reserved set). |
| T-GW-02 | S | **Forwarding header spoofing** (`X-Forwarded-For`, `Forwarded`, `X-Real-IP`) to bypass IP policies or change rate-limit buckets. | `use_remote_address: true`, `xff_num_trusted_hops: 0` (no trusted proxy in front of the local gateway); RBAC uses `remote_ip`, which equals the peer when no hops are trusted; configurable trusted-proxy CIDRs per gateway (FR-08) render the matching original-IP detection; logs record both peer and derived client IP. | FR-07, FR-08 / P3 | GW-HDR-04, GW-IP-03, GW-RL-04 | On macOS the peer is the Docker NAT address (AS-09), so local IP-policy demos operate on that address (R-10). |
| T-GW-03 | E | **Path normalization bypass**: `/admin/../public`, `%2e%2e/`, `%2F`, `%5C`, `//admin`, `/ADMIN`, `/admin/`, `/admin;x`, `%00`, absolute-form targets, used to reach a protected route through a less-protected one, or to make the upstream see a different path than the policy evaluated. | HCM `normalize_path: true`, `merge_slashes: true`, `path_with_escaped_slashes_action: REJECT_REQUEST`; prefix routes use `path_separated_prefix` so `/api` never matches `/apiv2`; policy attached to routes (invariant 4); collision checker compares case-folded paths and the renderer sets `case_sensitive: false` on routes with policies (decision for the gateway ADR); prefix rewrite cannot produce dot segments. | FR-04 / P2 | GW-PATH-01 … GW-PATH-11 | Upstreams with their own normalization quirks (for example `;` handling in Java servers) can still differ (R-11). |
| T-GW-04 | E | **Policy/route mismatch**: an `rbac` path matcher or the policy service re-parses the path and decides on a different route than the router matched. | No path matchers inside policy filters; ext_authz receives the matched route's ID through per-route `context_extensions` set by the renderer; the policy service decides by route ID. | FR-05, FR-08 / P3 | GW-PATH-11, GW-KEY-07 | Low. |
| T-GW-05 | T/E | **Request smuggling / ambiguous framing** (CL+TE, duplicate or invalid Content-Length, obfuscated Transfer-Encoding, bare LF, obs-fold, h2 → h1 downgrade mismatches). | Rely on Envoy's HTTP codecs and keep strict defaults: `allow_chunked_length: false` (reject CL+TE), `headers_with_underscores_action: REJECT_REQUEST`, `max_request_headers_kb` and `max_headers_count` set explicitly, `stream_error_on_invalid_http_message: false` at the edge (close the connection), Envoy re-encodes requests upstream. No custom parsing anywhere in the request path. | §10 / P2 | GW-SMUG-01 … GW-SMUG-06, GW-HDR-09 | Correctness depends on Envoy; track Envoy security advisories and upgrade (R-12). |
| T-GW-06 | D | Oversized headers or bodies, slowloris, idle connections. | `max_request_headers_kb`, `per_connection_buffer_limit_bytes`, `request_headers_timeout`, `request_timeout`, `stream_idle_timeout`, body limits on buffering filters. | §10 / P2–P3 | GW-DOS-01, GW-DOS-02, GW-DOS-03 | No DDoS protection (out of scope). |
| T-GW-07 | S/T | Host header confusion: unknown host routed to a default tenant; host with port or different case mismatched. | No catch-all virtual host; unknown Host → generic 404 local reply; ports stripped consistently (`strip_matching_host_port`); domains matched case-insensitively. | FR-04 / P2 | GW-HDR-05, GW-HDR-06 | Low. |
| T-GW-08 | T/R | Client-supplied `x-request-id` poisons correlation across logs and audit. | `preserve_external_request_id: false` so Envoy generates the ID for external requests. | FR-11 / P2 | GW-HDR-07, TEL-11 | Low. |
| T-GW-09 | I | Gateway responses leak internals (cluster names in "no healthy upstream", Envoy server header, filter error details). | `local_reply_config` maps local replies to a generic JSON envelope with request ID; server header overwritten; no internal names in bodies. | FR-11 / P2 | GW-LEAK-01 | Low. |

### 6.6 Gateway policy filters: JWT, CORS, IP (Envoy-native, TB-5)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-JWT-01 | S | `alg: none` tokens accepted. | Envoy `jwt_authn` is expected not to accept unsigned tokens; confirmed by test, never assumed. | FR-06 / P3 | GW-JWT-02 | Low if test passes. |
| T-JWT-02 | S | **Algorithm confusion**: HS256 token signed with the issuer's RSA public key as HMAC secret. | Issuer config lists allowed algorithms; with `local_jwks` (§7.1 option A) Laravel drops keys whose `kty`/`alg` are not allowed (no `oct` keys for asymmetric issuers) before embedding; HS issuers only with a secret reference. | FR-06 / P3 | GW-JWT-03, GW-JWT-07 | With `remote_jwks` the JWKS cannot be filtered (one reason to prefer option A). |
| T-JWT-03 | S | **kid injection** (path traversal or SQL in `kid`) and attacker-supplied keys via `jwk`, `jku`, `x5u` headers. | Envoy selects keys only from the configured JWKS by `kid`; no component uses `kid` for file or DB lookups; embedded-key headers ignored (confirmed by test). | FR-06 / P3 | GW-JWT-04 | If Laravel ever validates JWTs itself, this threat reopens there. |
| T-JWT-04 | S/E | **JWKS URL abuse**: tenant sets a JWKS URL pointing at internal services (SSRF) or at attacker keys for another tenant's issuer. | JWKS URL must be `https` (except an explicitly allowlisted local demo IdP) and passes the SSRF policy (§6.9); issuer configs are tenant-scoped and attached per route, so one tenant's issuer cannot authenticate another tenant's routes. | FR-06 / P3 | GW-JWT-07, SSRF-08 … SSRF-11 | See DNS rebinding analysis (§7.1). |
| T-JWT-05 | S | Missing claim validation (issuer, audience, exp, nbf) or unbounded clock skew. | Provider sets `issuer` and non-empty `audiences` (Laravel validation requires both); exp/nbf enforced; `clock_skew_seconds` explicit, validated to 0–300 (Envoy default 60). | FR-06 / P3 | GW-JWT-05, GW-JWT-06, GW-JWT-08 | Short-lived replay within token lifetime (T-JWT-09). |
| T-JWT-06 | E | Requirement misconfiguration (`allow_missing_or_failed`, `allow_missing`) makes JWT optional. | Renderer never emits `allow_missing_or_failed`; `allow_missing` not used in V1; CFG-16 invariant check. | FR-06 / P3 | CFG-16, GW-JWT-01 | Low. |
| T-JWT-07 | I | JWT forwarded to untrusted upstream, or logged. | `forward: false`; tokens accepted from the `Authorization` header only (no `from_params` in V1, since query strings reach logs); access log never includes `Authorization`. | FR-06, FR-11 / P3 | GW-JWT-09, GW-HDR-08, TEL-02 | Upstreams needing the raw token must opt in explicitly (V2). |
| T-JWT-08 | D/S | JWKS fetch failure or stale keys after issuer rotation; or never-expiring cached keys after compromise. | Option A: scheduled refresh, keeps previous keys up to a maximum staleness, then fails closed for that issuer; option B: `cache_duration` and async fetch. Behaviour documented and tested. | FR-06 / P3 | GW-JWT-10, OUT-JWKS-01 | Rotation latency equals refresh interval (R-13). |
| T-JWT-09 | S | Replay of a stolen valid JWT. | Out of scope beyond exp/nbf (bearer token semantics); recommend short-lived tokens in docs. | FR-06 | n/a | Accepted (R-14). |
| T-CORS-01 | E | CORS mistaken for authentication; permissive origin reflection with credentials. | Laravel validation rejects `*` with credentials and unanchored regexes; exact-match origins; CORS never replaces an auth policy (PRD FR-08). | FR-08 / P3 | GW-CORS-01, GW-CORS-02, GW-CORS-03 | Low. |
| T-CORS-02 | E | Preflight handling lets `OPTIONS` requests reach upstreams without authentication (filter order or `bypass_cors_preflight`). | Filter order: early header mutation → cors → jwt_authn → ext_authz → ratelimit → router; only valid preflights are answered by the cors filter; any other `OPTIONS` passes through authentication. | FR-08 / P3 | GW-CORS-04 | Exact Envoy behaviour for invalid preflights must be confirmed by GW-CORS-04. |
| T-IP-01 | E | IP policy bypass via precedence errors, IPv4-mapped IPv6 (`::ffff:10.0.0.1`), or non-canonical CIDRs. | Documented precedence (deny wins, then allow list, then default); rendered as a DENY `rbac` filter followed by an ALLOW `rbac` filter, or an equivalent single policy; Laravel canonicalizes CIDRs and rejects host bits set; tests include IPv6 and mapped forms. | FR-08 / P3 | GW-IP-01, GW-IP-02, GW-IP-04 | Local NAT limits realism (R-10). |

### 6.7 Envoy ↔ policy service, and rate limiting (TB-6)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-PS-01 | E/D | **Fail-open on policy service outage or slowness.** | `failure_mode_allow: false`; explicit gRPC timeout (proposal 250 ms); `status_on_error: 503` to separate outages from auth failures; policy service uses its own short Redis timeouts (proposal 100 ms). | FR-05 / P3 | OUT-PS-01, OUT-PS-02, OUT-PS-03 | Protected routes are unavailable during an outage (documented availability tradeoff, R-03). |
| T-PS-02 | E | **Fail-open inside the policy service**: a Redis error or malformed record treated as "not revoked" or "no limit". | Every error path returns deny/unavailable; decision table unit tests with a fault-injecting Redis client; key records are an allowlist (invariant 10). | FR-05, FR-07 / P3 | PS-01, OUT-REDIS-01, KEY-08 | Low. |
| T-PS-03 | S | Unauthenticated callers (any container) use the policy service as a key-testing oracle or spoof it. | Policy service on a network joined only by Envoy (and Redis access on its own network); authentication between Envoy and policy service (mTLS with a locally generated dev CA, never committed, or a static metadata secret, decided §7.3: gRPC on a unix socket in a volume mounted only into `envoy` and `policy`, no TCP listener). | §3 / P3 | PS-03, OPS-02 | A container that mounts the volume could call it; only `envoy` and `policy` do, asserted in CI. |
| T-PS-04 | S | **API key brute force or enumeration.** | ≥256-bit CSPRNG keys with a non-secret prefix; lookup by HMAC digest so attacker input is never compared byte-wise against a stored secret; uniform 401 for unknown, revoked and expired keys; failed-authentication limit per client IP at the gateway. | FR-05 / P3 | KEY-01, GW-KEY-02, GW-KEY-05 | Online guessing is infeasible at 256 bits; limiter mostly reduces noise. |
| T-PS-05 | I | Timing side channels in key verification. | Digest lookup (no secret-dependent comparison against attacker input); where a comparison happens, `crypto/subtle.ConstantTimeCompare` / `hash_equals`. | FR-05 / P3 | PS-02, GW-KEY-06 | Statistical timing test is informational, not a gate. |
| T-PS-06 | E | **Key-scoping bypass**: environment A's key accepted on environment B or another tenant's route. | Redis record holds environment ID and consumer ID; policy service compares with the route's environment from renderer-set `context_extensions`, never from request headers. | FR-05 / P3 | GW-KEY-07 | Low. |
| T-PS-07 | E | **Revocation and expiry lag.** | After-commit sync and reconciliation (T-DATA-06); no positive cache in the policy service (or ≤1 s TTL); `expires_at` enforced at request time; measurable propagation target (proposal: p95 ≤ 2 s, max ≤ 5 s on the local stack, owner to confirm). | FR-05 / P3 | GW-KEY-03, GW-KEY-04, KEY-06, PERF-REV-01 | Bounded window (R-04). |
| T-PS-08 | I | API keys logged by the policy service or included in Check requests unnecessarily (cookies, Authorization). | ext_authz `allowed_headers` restricted to the key header and required metadata; `with_request_body` disabled; policy service logs key prefix only. | FR-05 / P3 | GW-KEY-09, PS-05, LEAK-02 | Low. |
| T-PS-09 | T | Policy service sets response headers whose names or values come from tenant data (header injection). | Fixed header names; values are validated UUIDs. | FR-05 / P3 | PS-04 | Low. |
| T-RL-01 | E | **Rate-limit race**: non-atomic read-increment lets concurrent requests exceed the limit. | Atomic increment with expiry (Lua or `INCR` + `EXPIRE NX` in one script/transaction, or envoyproxy/ratelimit's Redis backend); exact-count concurrency test. | FR-07 / P3 | GW-RL-02 | Tolerance is 0 for a single Redis; any tolerance needs an ADR. |
| T-RL-02 | E | **Key-scoping bypass**: bucket derived from a spoofable header, the raw path (variants get fresh buckets), or Host case; delimiter injection in identity values. | Descriptor = environment ID + route ID + policy ID + verified identity (ext_authz-set header after early strip, or trusted client IP); length-prefixed or hashed key components. | FR-07 / P3 | GW-RL-03, GW-RL-04, GW-RL-05, GW-RL-07, RL-U-01 | Low. |
| T-RL-03 | E/D | **Fail-open when Redis or the rate-limit service is down.** Envoy's `ratelimit` filter defaults to `failure_mode_deny: false` (allow on error). | `failure_mode_deny: true` on security-required routes; explicit filter timeout; availability tradeoff documented per route class. | FR-07 / P3 | OUT-REDIS-02, CFG-16 | Rate-limited routes unavailable during Redis outage (R-03). |
| T-RL-04 | D | Fixed-window boundary allows up to 2N requests across a window edge. | Burst semantics documented (PRD FR-07); test asserts the documented behaviour. | FR-07 / P3 | GW-RL-06 | Accepted by design if fixed window is chosen. |
| T-RL-05 | D | Missing or wrong `Retry-After`. | Spike criterion: the chosen mechanism must emit `Retry-After` (for envoyproxy/ratelimit, via response headers in the rate-limit response). | FR-07 / P3 | GW-RL-01 | Low. |
| T-RL-06 | D/E | Redis memory exhaustion from high-cardinality buckets (rotating IPv6 sources) evicting API key records. | TTL on every counter; key records on a separate logical database or instance with `noeviction`; eviction of a key record denies (invariant 10). | FR-07 / P3 | KEY-08 | Floods can still fill counter memory (local only). |

### 6.8 Envoy ↔ upstreams (TB-7)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-UP-01 | I/E | **SSRF via upstream registration** to loopback, link-local and cloud metadata (`169.254.169.254`, `fd00:ec2::254`), RFC 1918, CGNAT, unique-local IPv6, multicast, IPv4-mapped IPv6, alternative IP encodings (`2130706433`, `0x7f.1`, `0177.0.0.1`, `127.1`), internal Docker names (`postgres`, `redis`, `backend`, `envoy`, `policy`, `dashboard`), or Envoy's own admin port. | One SSRF policy library used by FR-03 validation, rollback revalidation and the renderer: strict parsing, denied ranges for IP literals and for every resolved A/AAAA record, internal-name and port denylists, **and in local mode a destination allowlist** (only demo upstream hosts listed in platform config, not tenant-editable). Network segmentation: Envoy's upstream network contains only upstreams. | FR-03 / P2 | SSRF-01 … SSRF-07, SSRF-12, OPS-02 | The allowlist is what makes local mode safe; allowing arbitrary hostnames reopens T-UP-02. |
| T-UP-02 | E | **DNS rebinding through Envoy clusters**: validation resolves a hostname to a public IP, then Envoy (STRICT_DNS/LOGICAL_DNS cluster) re-resolves it later to an internal address. Envoy has no built-in "deny private destinations" for clusters, so validation-time checks do not bind Envoy. Applies to every upstream hostname, independent of the JWKS decision. | Local mode: destination allowlist + network segmentation (Envoy cannot reach internal services even if DNS points there). Future options: STATIC clusters pinned to IPs validated at publish (with SNI for TLS), or an egress proxy enforcing IP policy at connect time. | FR-03 / P2 | SSRF-13 | If arbitrary hostnames are ever allowed without an egress control, blind SSRF via rebinding is possible (R-01). |
| T-UP-03 | T/I | Malicious upstream responses: `Set-Cookie` for `localhost`, huge headers or bodies, slow responses, hop-by-hop headers, `x-envoy-*` response headers that influence retries or health checks. | Gateway hostnames never `localhost` (T-WEB-09); upstream timeouts; response header size limits; retry policies do not use upstream-controlled conditions such as `envoy-ratelimited`; health-check side effects documented. | FR-09 / P3 | GW-UP-01, GW-UP-04, GW-UP-05, AUTH-11 | Content passed to clients is the upstream's responsibility. |
| T-UP-04 | T | **Duplicate mutation via retries** (POST retried after upstream reset). | Retries rendered only for GET, HEAD, OPTIONS (or routes with an explicit idempotency contract); test counts upstream invocations. | FR-09 / P3 | GW-UP-06 | Low. |
| T-UP-05 | I | Upstream receives credentials it should not (API key header, JWT, dashboard cookies). | API key header removed at the router after ext_authz (route-level removal is correct here because it runs after authentication); JWT `forward: false`; dashboard cookies never sent to gateway hosts (T-WEB-09). | FR-05, FR-06 / P3 | GW-HDR-08, AUTH-11 | Low. |
| T-UP-06 | D | Invalid or unreachable upstream at publish affects other routes. | Validation checks syntax and policy; an unreachable upstream yields 503 on its own route only. | FR-03, FR-09 / P2–P3 | GW-UP-07, OUT-NET-01 | Low. |

### 6.9 Outbound fetches: JWKS and OpenAPI (TB-8)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-FETCH-01 | I/E | **SSRF through the Laravel fetcher**: Laravel sits on the backend network next to Postgres, Redis, and possibly the admin channel, so an SSRF bug there reaches more than Envoy could. | SSRF-safe client: `https` only (except allowlisted demo IdP); port allowlist; resolve once, validate every address against the SSRF policy, then connect to the pinned address (e.g. cURL `CURLOPT_RESOLVE`) with Host/SNI set to the hostname; no redirects (or each hop revalidated, max 3); size cap (proposal 64 KiB for JWKS); connect 2 s / total 5 s timeouts; JSON content check; ignores `HTTP_PROXY` environment variables; sends no cookies or credentials. Preferably run fetches in a dedicated container on an egress-only network without access to internal services. | FR-06 / P3 | SSRF-08, SSRF-09, SSRF-10, SSRF-11, SSRF-14 | Fetcher bugs; container isolation limits impact if adopted. |
| T-FETCH-02 | E | DNS rebinding for JWKS fetches. | See §7.1. | FR-06 / P3 | SSRF-09, SSRF-13 | Depends on option chosen. |
| T-FETCH-03 | I/E | OpenAPI import triggers network fetches (remote `$ref`, URL import). | V1 imports document text only (no URL import); every `$ref` not starting with `#/` is rejected by a whole-tree scan before any resolution; no HTTP client or filesystem call exists in the import path. | FR-15 / P4 | OAS-03 | Low. |
| T-FETCH-04 | D/T | **Malicious OpenAPI documents**: oversized files, YAML alias bombs ("billion laughs"), custom tags, deep nesting, cyclic references, huge numbers of paths, script/HTML in descriptions. | 1 MiB cap checked before parsing; `symfony/yaml` with `PARSE_EXCEPTION_ON_ALIAS` (aliases rejected outright) and no custom tags; depth 64, 100,000 nodes, 500 paths, 1,000 operations; schemas never resolved, path-item refs resolved with a visited set; parsing in the request (bounded by those limits, OAS-02 < 2 s) and throttled to 10/min per user; nothing stored (stateless with a digest); preview text rendered as text only; apply creates draft routes through normal validation and collision checks, never publishes. | FR-15 / P4 | OAS-01 … OAS-13 | Parser vulnerabilities (dependency risk, `symfony/yaml`). |

### 6.10 Telemetry pipeline (TB-9)

Phase 4 mechanics: ADR-0017, GATEWAY_CONTRACT §14, DOMAIN_MODEL §7.

| ID | STRIDE | Threat | Mitigation | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-TEL-01 | I | Secrets in logs: `Authorization`, API key header, cookies, keys or tokens in query strings, bodies. | Envoy is asked for no header values except `content-type` (and the built-in user agent); bodies never leave Envoy; the receiver cuts the query at the first `?` before any other processing and stores only `has_query`; the row is an allow-listed column set (DOMAIN_MODEL §7.1); canary sweep over tables, logs and both metrics endpoints. | FR-11 / P4 | TEL-01, TEL-02, TEL-03, TEL-18, LEAK-01 | Secrets embedded by clients in URL **paths** cannot be recognised generically (R-15). |
| T-TEL-02 | T | Log injection: CRLF, ANSI escapes, JSON fragments in paths or user agents creating fake entries or breaking parsers or the UI. | Entries travel as protobuf, not text lines, so no field can start a new entry; values are stored as data in typed columns (NUL replaced); the UI renders text only; any CSV export neutralises leading `=`, `+`, `-`, `@`. | FR-11 / P4 | TEL-04, TEL-05, FE-03 | Low. |
| T-TEL-03 | I | Tenant misattribution or cross-tenant log visibility. | Environment and organization come from the route id in Envoy's `route_name`, resolved against `routes` (an immutable mapping), never from Host, path or headers; unmatched requests are not stored; every API query filters by environment. | FR-11, FR-12 / P4 | TEN-10, TEL-07, TEL-10, TEL-22 | Low. |
| T-TEL-04 | D | Ingestion or storage exhaustion from request floods (DoS via log volume). | Envoy buffers asynchronously and drops with counters instead of blocking traffic; the receiver uses a bounded queue (10,000), bounded batches (1,000 / 1 s), a 256 MiB container limit and a non-blocking enqueue; drops counted and surfaced (`loss_detected`, `access_log.last_loss_at`); 7-day log retention in bounded deletes. | FR-11 / P4 | TEL-06, TEL-12, TEL-13, TEL-15, PERF-TEL-01 | Dropped telemetry under extreme load (R-19, reported, not hidden). |
| T-TEL-05 | S/T | Forged log entries written by another process. | The receiver has no TCP listener; its socket lives in `telemetry-socket`, mounted rw only by `telemetry` and ro only by `envoy`; streams must carry the expected `log_name`. | FR-11 / P4 | TEL-20, OPS-04 | A host-level attacker can forge entries (AS-01). |
| T-TEL-06 | I/D | Metrics labels containing raw paths (secrets, unbounded cardinality). | Aggregates keyed by route id, minute and status class; the receiver's Prometheus output has no tenant, route or path labels. | FR-12 / P4 | TEL-08 | Low. |
| T-TEL-07 | R | Fabricated or hardcoded analytics. | Rows written only by the receiver from Envoy entries; no seeder writes telemetry tables; demo traffic goes through the gateway; counts checked against requests sent. | FR-12 / P4 | TEL-09, TEL-19, DEMO-03 | Low. |
| T-TEL-08 | E | **Receiver as a pivot**: a bug in the receiver (it parses attacker-influenced fields) gives code execution next to Postgres. | Go, no cgo, scratch image, uid 65532, read-only rootfs, no capabilities, `db` network only, no TCP listener, Postgres role limited to three insert/upsert tables plus three id columns of `routes`, connection limit 8. | FR-11 / P4 | TEL-14, TEL-20, SUP-03 (govulncheck for `gateway/telemetry`) | A compromised receiver can insert fake logs for any tenant and read route→environment ids (R-21). |
| T-TEL-09 | I/E | **Telemetry DB role scope too wide** (reads tenant data, deletes logs, alters schema). | Role created and granted by an idempotent superuser one-shot with an explicit `REVOKE ALL` then exact `GRANT`s; no `DELETE`, no sequences, no DDL; password generated per install and passed via `\getenv`, not argv. | FR-11 / P4 | TEL-14 | Low. |
| T-TEL-10 | I | **Personal data in logs**: JWT `sub` (often an email), user agents, client IPs; the full JWT payload and client address transit the receiver. | Only `sub` (≤ 256 chars) and the user agent (≤ 256) are stored; client IP, `referer`, `x-forwarded-for` and other claims are discarded in the mapping function and never logged; 7-day retention. | FR-11 / P4 | TEL-18, TEL-02 | Stored `sub` and user agent are personal data for 7 days (R-20). |
| T-TEL-11 | I | Ingestion counts reveal other tenants' traffic volume. | Tenants see only a derived status (`ok`/`degraded`/`unavailable`, `loss_detected`) and the gateway node's `last_loss_at`; counts stay in the DB and on the operator-only Prometheus endpoints. | FR-11 / P4 | TEL-22, TEL-16 | Low (timing of loss is gateway-wide). |
| T-TEL-12 | I/T | **Observability listener** exposes Envoy admin (config dump with all tenants' routes, `/quitquitquit`) or is reachable from upstreams. | Listener bound to Envoy's address on the internal `observability` network only; routes only `GET /stats/prometheus` and `GET /telemetry/metrics`, everything else 404; Prometheus not published; Grafana on loopback with a generated admin password; profile off by default. | FR-12 / P4 | TEL-21 | Anyone with Grafana admin sees gateway-wide stats with cluster ids (R-22). |
| T-TEL-13 | D | A malformed or hostile ALS message stalls ingestion. | Decode errors end only that stream (Envoy reopens); per-entry validation; bounded message size (4 MiB) and stream count (64). | FR-11 / P4 | TEL-05 | Low. |

### 6.10a Audit read API (TB-2)

| ID | STRIDE | Threat | Mitigation | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-AUD-01 | I | Lower-privileged members read other members' IP addresses, user agents and membership changes from the audit log. | Read access only for owner and admin (API.md §15.7); editors and viewers get 403. | FR-16 / P4 | AUD-07 | Low. |
| T-AUD-02 | I | Cross-tenant or user-level rows through `GET /audit-logs/{id}` or filters. | Membership of the row's organization required (404 otherwise); rows with `organization_id IS NULL` never returned; filter IDs from other tenants match nothing. | FR-16 / P4 | AUD-07, AUD-08 | Low. |
| T-AUD-03 | T | Stored `before`/`after` values (tenant-entered strings) rendered as HTML in the audit UI. | Rendered as data (JSON tree or text), never as HTML. | FR-16 / P4 | FE-03, AUD-06 | Low. |

### 6.11 AI module, V3 (TB-10)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-AI-01 | T/E | **Prompt injection** through log fields, user agents, OpenAPI descriptions, upstream names, or error bodies. | Logs passed as quoted data with provenance; tools read-only and tenant-scoped; no tool can publish or modify config; any proposal needs explicit human approval and full revalidation; injection corpus in the evaluation suite. | FR-19 / P6 | AI-01, AI-02, AI-04 | Model behaviour is probabilistic; the control is the read-only tool boundary, not the model. |
| T-AI-02 | I | Secrets sent to an LLM provider. | Redaction before prompt assembly (same canary sweep); fake provider in tests; no provider configured by default. | FR-19 / P6 | AI-05 | Redaction misses novel secret formats. |
| T-AI-03 | I | Cross-tenant data via tool calls. | Tools authorize as the invoking user with the same policies as the API. | FR-19 / P6 | AI-03 | Low. |
| T-AI-04 | D | Cost or loop abuse. | Step, token and run limits; tool calls recorded in `agent_runs`. | FR-19 / P6 | AI-06 | Low. |

### 6.12 Supply chain and build (TB-11)

| ID | STRIDE | Threat | Mitigation (planned) | FR / phase | Verified by | Residual risk |
|---|---|---|---|---|---|---|
| T-SUP-01 | E | Compromised Composer, npm or Go dependency, or container image. | Lockfiles committed; `composer audit`, `npm audit`, `govulncheck`; image tags pinned (digest pinning proposed); stdlib crypto for HMAC and comparisons; no third-party JWT library in the request path (Envoy-native). | §2, §12 / P1, P5 | SUP-01 … SUP-05 | Zero-day compromises before advisories exist (R-12). |
| T-SUP-02 | E | Unvetted packages added during parallel agent work (typosquats, unnecessary deps). | Lead reviews dependency diffs; each new runtime dependency justified in the phase report or an ADR. | §0 / all | SUP-06 | Process control, not technical. |
| T-SUP-03 | I | Secrets committed (`.env`, dev CA keys, real tokens, HAR captures). | `.gitignore` already covers `.env*`, `*.pem`, `*.key`, `*.har`; secret scan before each phase report. | §4 / P1 | LEAK-05 | Scanner coverage. |
| T-SUP-04 | E | Container breakout amplifiers: root users, Docker socket mounts. | Non-root where practical (exceptions listed); no `docker.sock` mounts (PRD §9); read-only root filesystems where practical. | §9 / P1, P5 | OPS-04, OPS-05 | Local container isolation only. |
| T-SUP-05 | T | External reference content (design URLs, docs) treated as instructions by agents. | PRD §0: external content is data. | §0 / all | process | Process control. |

---

## 7. Pending decisions with security consequences

> **Status 2026-12-06:** §7.1, §7.2, §7.3 and §7.5 are decided (ADR-0015, ADR-0016). Their text below is kept as the analysis behind the decisions. §7.4 stays open: Phase 3 introduces no upstream credentials or HS256 issuer secrets, so it moves to the phase that first needs a stored secret.

### 7.1 JWKS retrieval and DNS rebinding

**Decided (ADR-0016): Option A.** Laravel fetches JWKS through the SSRF-safe client (https, public addresses only, no redirects, 64 KiB, 5 s) or accepts a pasted JWKS; the renderer embeds the filtered keys. Key changes take effect on the next publish.

**Option A: Laravel fetches through the SSRF-safe client and embeds keys as `local_jwks`.**

- DNS rebinding is mitigated only if the client resolves once, validates **all** returned addresses, and connects to the pinned address. The classic failure is validate-by-resolving, then letting the HTTP client resolve again; SSRF-09 tests exactly this with a resolver that answers a public address first and `127.0.0.1` second.
- Strengths: one SSRF enforcement point in code we test; keys can be filtered (algorithm allowlist, drop `oct` keys, T-JWT-02); Envoy needs no internet egress, so data-plane networks can all be `internal: true`.
- Costs: issuer key rotation requires a refresh and a new config version (snapshot churn, publish pipeline in the loop); rotation latency equals the refresh interval; a failed refresh leaves stale keys (tokens with a new `kid` fail until refresh succeeds). Public keys in snapshots are not secret.
- Residual: the Laravel process doing the fetch needs egress and sits near internal services; a fetcher bug could reach them unless the fetch runs in an isolated container (SSRF-14).

**Option B: Envoy fetches with `remote_jwks` through dedicated, egress-restricted clusters.**

- Envoy resolves the JWKS host itself and re-resolves on its DNS refresh schedule. Laravel's validation-time IP checks do not bind what Envoy connects to later, so an attacker-controlled issuer domain can rebind to `169.254.169.254`, Docker-internal addresses, or Envoy admin. The response is unlikely to parse as a JWKS, but the request itself is a blind SSRF.
- Envoy has no built-in private-destination deny for clusters. Mitigation needs network egress control: Envoy on networks that cannot reach internal services (it must still reach upstreams and the policy service), an egress proxy that enforces the IP policy at connect time (an added component), or STATIC clusters pinned to IPs validated at publish (loses DNS changes; TLS verification via SNI and SAN matching still works).
- Strengths: native caching and refresh; rotation does not require a publish.
- Costs: JWKS cannot be filtered before use; Envoy needs internet egress.

**Recommendation:** Option A for V1, with the fetcher isolated if practical. The same rebinding analysis applies to upstream clusters (T-UP-02) whatever is decided here; the local-mode destination allowlist is what keeps that safe.

### 7.2 Rate-limiting mechanism (Phase 3 spike)

**Decided (ADR-0016): counters in the policy service** (fixed window, one Lua script, keys from verified identity + route/env/policy UUIDs). The criteria below are the acceptance tests.

Security acceptance criteria for either envoyproxy/ratelimit or counters in the policy service:

1. Atomic increment with expiry; GW-RL-02 exact counts with tolerance 0.
2. Fails closed on security-required routes (`failure_mode_deny: true` or equivalent); bounded timeout.
3. Descriptors built only from verified identity, route ID, environment ID, policy ID (T-RL-02).
4. Emits `Retry-After` (FR-07).
5. Counters namespaced per environment; key records not evictable by counter growth (T-RL-06).
6. Envoy filter order keeps rate limiting after authentication, so the consumer identity is verified.

### 7.3 Policy service authentication

**Decided (ADR-0016): no network listener at all.** The policy service serves gRPC only on a unix socket in the `policy-socket` volume, mounted only into `envoy` and `policy`. No other container can open it, so neither mTLS nor a shared secret is needed. Original options, kept for the record: mTLS between Envoy and the policy service (dev CA generated by `make setup`, never committed), or a static secret in gRPC initial metadata plus network isolation.

### 7.4 Secret-reference backing store

The decisions store secrets "as references", but the PRD also asks to "encrypt sensitive config". What a reference resolves to locally is undecided (Laravel encrypted column keyed by `APP_KEY`, a file-based secret directory, or similar), and so is which process resolves it at render time without writing plaintext into snapshots. Needed before Phase 3 (upstream credentials, HS256 issuer secrets) and V2 (webhook HMAC secrets).

### 7.5 Envoy admin channel

**Decided (ADR-0015): unix socket** in the `envoy-admin` volume, mounted only into `envoy` and `horizon`.

Unix domain socket shared only with the reconciler (preferred, removes network reachability entirely) versus a dedicated internal network. Either way, upstream validation must reject Envoy's own addresses and admin port (T-CFG-08).

---

## 8. Out of scope

These are not defended against in V1. SECURITY.md repeats them.

- WAF functionality (payload inspection, OWASP CRS, bot detection) and DDoS mitigation (PRD §1).
- Production TLS, certificate management, HSTS, and mTLS to upstreams (PRD §10: "Enforce TLS in future production"). V1 is HTTP on loopback and internal Docker networks.
- Production deployment, multi-host or Kubernetes topologies, high availability of Envoy, Redis or Postgres.
- Attackers with host OS, Docker daemon, or physical access (AS-01).
- Protocol-aware GraphQL protections (depth, complexity); V1 is passthrough only and must not be marketed as GraphQL security (FR-13).
- Webhook signature verification and replay protection (V2, FR-14).
- gRPC, WebSocket, SSE specific threats (V2, FR-18), beyond confirming V1 does not accidentally enable them.
- Upstream application vulnerabilities; APIShield forwards traffic, it does not fix upstream bugs.
- MFA, SSO, password reset by email, and public signup.
- Compliance regimes (SOC 2, GDPR processes); privacy is limited to not storing bodies and redacting headers.
- Side channels below the application level (CPU, cache timing) and Docker/VM isolation flaws.
- Abuse of the owner's own machine by the owner.

---

## 9. Residual-risk register

Likelihood and impact are for the local portfolio deployment (H/M/L). "Review" is the phase gate at which the entry is reassessed with test evidence.

| ID | Risk | Related threats | Likelihood | Impact | Treatment | Owner | Review |
|---|---|---|---|---|---|---|---|
| R-01 | DNS rebinding through Envoy upstream or JWKS clusters if arbitrary hostnames are ever allowed without connect-time egress control. | T-UP-02, T-FETCH-02 | L (allowlist in local mode) | H | Keep the local destination allowlist; ADR required before relaxing it. | Gateway | P2, P3 |
| R-02 | A path or header variant not covered by the test corpus bypasses route-bound policy. | T-GW-01, T-GW-03 | M | H | Grow `tests/security` corpus; add every found bypass as a regression test. | Security | P2, P3, P5 |
| R-03 | Fail-closed behaviour makes protected routes unavailable during policy service or Redis outages. | T-PS-01, T-RL-03 | M | M | Accepted availability tradeoff (PRD §10); documented per route class. | Gateway | P3 |
| R-04 | Revoked API keys stay valid for the propagation window, longer if Redis or workers are down. | T-DATA-06, T-PS-07 | M | M | Measured target (PERF-REV-01); "propagation pending" surfaced to the user. | Backend | P3 |
| R-05 | A global Envoy rejection not caught by per-environment validation blocks all tenants' publications. | T-CFG-04 | L | M | LKG kept; failure visible; fix-forward. | Gateway | P2 |
| R-06 | Login throttling per IP is weak if the Next.js proxy cannot overwrite forwarding headers. | T-WEB-08 | M | L | Fall back to email-keyed limiting; document. | Backend | P1 |
| R-07 | DB administrator (or an attacker with DB owner rights) can alter audit history and recompute snapshot digests. | T-DATA-02, T-CFG-12 | L | M | Separate roles; append-only claim limited to the application role. | Backend | P1 |
| R-08 | Encryption at rest uses keys stored on the same host. | T-DATA-07 | L | M | Accepted for local; noted for production. | Backend | P3 |
| R-09 | Globally unique hostnames reveal that a hostname is in use and allow squatting. | T-API-06, T-CFG-03 | M | L | Accepted; local demo only. | Backend | P2 |
| R-10 | On macOS, Envoy sees the Docker NAT address as the client, so IP policies and per-IP limits act on that address locally. | T-GW-02, T-IP-01 | H | L | Documented; tests use a client container on a known network for real addresses. | Gateway | P3 |
| R-11 | Upstreams normalize paths differently from Envoy. | T-GW-03 | M | M | Documented; sample upstreams tested; out of APIShield's control. | Gateway | P2 |
| R-12 | Envoy, Laravel, Next.js or Go vulnerabilities before patches exist. | T-GW-05, T-SUP-01 | M | H | Pinned versions, audits, upgrade cadence noted in VERSIONS.md. | Lead | P5 |
| R-13 | JWKS rotation latency and stale keys. | T-JWT-08 | M | L | Documented refresh interval and max staleness. | Gateway | P3 |
| R-14 | Stolen JWTs can be replayed until expiry. | T-JWT-09 | M | M | Out of scope; recommend short lifetimes. | n/a | n/a |
| R-15 | Secrets embedded by clients in URL paths are logged. | T-TEL-01 | L | M | Documented; query strings are never stored (`has_query` only). | Gateway | P4 |
| R-19 | Telemetry drops entries under overload or while Postgres or the receiver is down, so analytics are a lower bound. | T-TEL-04 | M | L | Accepted; traffic is never blocked; loss is counted and shown (`loss_detected`, `access_log.last_loss_at`). | Gateway | P4 |
| R-20 | JWT `sub` and user agents are personal data kept for the log retention period (default 7 days). | T-TEL-10 | M | L | Documented; retention configurable down to 1 day; no IPs stored. | Backend | P4 |
| R-21 | A compromised telemetry receiver can insert fabricated log rows for any tenant and read route→environment ids. | T-TEL-08 | L | M | Accepted for local; minimal role, no network surface. | Gateway | P4 |
| R-22 | The observability profile shows gateway-wide Envoy stats (cluster and route ids of all tenants) to whoever holds the Grafana admin password. | T-TEL-12 | L | L | Operator tool, off by default, loopback only. | Gateway | P4 |
| R-16 | ~~Policy service reachable by any container on its network.~~ Resolved by ADR-0016: unix socket only, volume mounted into `envoy` and `policy` only. | T-PS-03 | L | L | CI asserts the mounts. | Gateway | P3 |
| R-17 | Prompt injection influences AI recommendations. | T-AI-01 | M | L (read-only) | Human approval and revalidation required. | AI engineer | P6 |
| R-18 | Screenshots or GIFs capture a one-time API key. | T-CFG-11, A-13 | M | L | Demo-labelled keys, revoked before capture is published (LEAK-04). | QA | P5 |

---

## 10. Maintenance

- Each phase report includes a "Security review" section that lists the threats this phase was meant to address, the test IDs that passed (command and exit code), threats still open, and any new threats found.
- A new endpoint, field, Envoy filter, or outbound connection requires a threat-model check: which threat rows cover it, and which tests were extended.
- A found vulnerability becomes: a threat row (if new), a regression test in `tests/security/`, and an entry in the residual-risk register until fixed and verified.
