# APIShield Phase 5 security review

Reviewer: security agent. Code review only: no code, config or tests were changed, and no servers were run.
Scope: apps/backend, gateway/policy, gateway/telemetry, gateway/envoy/bootstrap.json and the renderer, apps/dashboard, compose.yaml, Dockerfiles, scripts/, .github/workflows/ci.yml.
Baseline: PROGRESS.md "Known limitations after Phase 4" and the carried-over items are not reported again. The missing gateway body cap is one of them.

Tooling run (read-only): `composer audit --locked` found no advisories. `npm audit --audit-level=low` (apps/dashboard) found 0 vulnerabilities. Go and Docker are not installed, so no Go or container checks were run.

## Summary

| ID | Severity | Component | Title | Status |
|---|---|---|---|---|
| P5-01 | High | dashboard proxy + backend auth | A client-supplied `X-Forwarded-For` reaches Laravel through the Next.js rewrite and is trusted. This bypasses the login brute-force limits and lets a client forge audit IPs | open |
| P5-02 | Medium | backend (Horizon) | The Horizon dashboard is open to the owner of **any** organization. It shows platform-wide, cross-tenant queue data and its actions | open |
| P5-03 | Medium | backend (JWT issuers) | Creating or updating an issuer fetches its JWKS URL synchronously, and these calls are not covered by the `configurations` throttle. This allows worker exhaustion and outbound fetches at 300/min | open (runtime impact unconfirmed) |
| P5-04 | Low | compose / scheduler | The scheduled `jwt-issuers:refresh` runs in a container with no egress, so automatic JWKS refresh always fails | open (likely; confirm at runtime) |
| P5-05 | Low | backend auth | The login limiter checks and then acts, so concurrent guesses go past the 5-attempt limit | open |
| P5-06 | Low | dashboard | No security response headers (CSP, frame-ancestors / X-Frame-Options, nosniff, Referrer-Policy) | open |
| P5-07 | Low | Envoy bootstrap | No stream or request duration cap: slow requests can hold streams open indefinitely | open |
| P5-08 | Info | backend validation | The CORS origin and header-name regexes lack the `D` modifier, so a trailing `\n` passes. Today the global TrimStrings middleware neutralises this | open |
| P5-09 | Info | compose / Dockerfiles | Base images are pinned by tag, not digest. Compose defaults to `APP_DEBUG=true` and `LOG_LEVEL=debug` | open |

## Fix before release
1. **P5-01**: make the login throttle independent of the client IP, and stop forwarding the client's `X-Forwarded-For`.
2. **P5-02**: restrict Horizon to a platform operator, or turn its UI off.
3. **P5-03**: put issuer create/update behind the `configurations` (outbound fetch) limiter.

---

## P5-01 (High): spoofable client IP through the Next.js rewrite proxy

**Location**
- `compose.yaml:74`: `TRUSTED_PROXIES: 172.30.1.0/24`. This is the whole `frontend` network, which contains the dashboard container.
- `apps/dashboard/next.config.ts`: the `/api/:path*` and `/sanctum/:path*` rewrites go to the backend.
- `apps/dashboard/node_modules/next/dist/server/base-server.js:620` (Next 16.5.0): `req.headers['x-forwarded-for'] ??= …socket.remoteAddress`. The socket address is added **only if the header is absent**.
- `next/dist/compiled/httpxy` (`setupOutgoing`): copies every inbound header (`e.headers={...r.headers}`). `xfwd` is not enabled, so nothing appends the real peer address.
- `apps/backend/app/Domain/Auth/LoginUser.php:34,40,50`: the throttle key is `login:sha256(email|ip)`.
- `apps/backend/app/Providers/AppServiceProvider.php` (`RateLimiter::for('login')`): limited per `$request->ip()`.
- Laravel `TrustProxies` (vendor `Http/Middleware/TrustProxies.php:69`) reads `config('trustedproxy.proxies')`.

**Description.** Next.js passes a browser-sent `X-Forwarded-For` to Laravel unchanged. The request arrives from the dashboard container, which is inside the trusted CIDR. Laravel then takes the rightmost untrusted XFF entry, and that entry is the value the attacker chose. `$request->ip()` is therefore fully attacker-controlled for every request through the dashboard origin.

**Exploit scenario.** An attacker who can reach the dashboard port does the following:
1. `GET /sanctum/csrf-cookie`.
2. Loops `POST /api/v1/auth/login` with `Origin: http://localhost:3000`, the XSRF header and `X-Forwarded-For: 10.<random>`.

Every attempt lands in a fresh per-(email, IP) bucket (5/min) and a fresh per-IP bucket (30/min). Password guessing against any known email is limited only by bcrypt latency.

Side effects:
- `auth.login_failed` / `auth.login_succeeded` logs and audit rows record the forged IP. The audit log exposes IPs to owners and admins as evidence.
- In the opposite case, clients that send no XFF all share the dashboard container's IP. One attacker can then use up the 30/min per-IP login budget and lock out every user (login DoS).
- THREAT_MODEL T-WEB-08 required this to be confirmed by test (TEST_MATRIX AUTH-10). No AUTH-10 test exists in `apps/backend/tests`, `tests/` or the e2e specs.

**Evidence**
```
req.headers['x-forwarded-for'] ??= originalRequest?.socket?.remoteAddress   // base-server.js:620
TRUSTED_PROXIES: 172.30.1.0/24                                              // compose.yaml:74
return 'login:'.hash('sha256', $normalisedEmail.'|'.$ip);                   // LoginUser.php
```

**Recommended fix**
1. Add a per-normalised-email failure limiter that does not depend on the IP, for example 10 failures per 15 min with exponential backoff. This is the fallback that R-06 already documents.
2. Make the proxy overwrite forwarding headers. One way: extend the `src/proxy.ts` matcher to `/api/:path*` and `/sanctum/:path*` and set `x-forwarded-for` to the socket peer via `NextResponse.next({ request: { headers } })`. Another way: a small custom server that deletes inbound `x-forwarded-*` before the rewrite.
3. If neither is possible, set `TRUSTED_PROXIES` to empty, accept the shared IP, and rely on (1).

**Suggested test (AUTH-10)**
- Stack/e2e: through `http://localhost:3000`, send 6 failed logins for one email, each with a different `X-Forwarded-For`. Expect a 429 on the 6th.
- Read the newest `audit_logs.ip_address` after a login that carried a spoofed XFF, and assert that it is not the spoofed value.
- Pest: an email-only limiter test that rotates `REMOTE_ADDR`.

## P5-02 (Medium): Horizon is visible to every organization owner

**Location:** `apps/backend/app/Providers/HorizonServiceProvider.php` (`gate()`), `config/horizon.php:86` (`'middleware' => ['web']`).

**Description.** The gate allows any user who owns at least one organization: `$user->memberships()->where('role', Role::Owner->value)->exists()`. Horizon is a platform-wide tool. It shows the jobs, queue metrics and failed-job exceptions of every tenant, and it lets the viewer retry or forget failed jobs. Tenant owners are untrusted administrators in the threat model (PRD §10).

The session cookie is host-only for `localhost`, and browsers ignore ports for cookies. A dashboard session therefore also authenticates at `http://localhost:8000/horizon`.

**Exploit scenario.** The Globex owner signs in to the dashboard, then opens `http://localhost:8000/horizon/failed`. They can read the exceptions of Acme's failed `ReconcileGateway` or `SyncApiKeyRecord` jobs, which may contain Envoy rejection text, environment, route or API-key ids, and hostnames. They can also retry or forget Acme's failed jobs.

**Evidence:** `Gate::define('viewHorizon', fn (?User $user) => $user !== null && $user->memberships()->where('role', Role::Owner->value)->exists());`

**Confirm (runtime):** sign in as `globex` owner and request `GET /horizon/api/jobs/failed` on port 8000 with the session cookie. Expect 200 today.

**Recommended fix.** Gate Horizon on a platform-operator attribute that is not a tenant role, for example an `is_platform_admin` column or an env allowlist of user ids. Alternatively, do not register the Horizon UI routes outside `local`.

**Suggested test:** Pest. An owner of a single organization gets 403 on `/horizon/api/stats`, and a platform admin gets 200.

## P5-03 (Medium): JWKS fetch on issuer create/update is not throttled like refresh-keys

**Location**
- `apps/backend/routes/api.php:116,118`: `store` and `update` are outside `throttle:configurations`. Only `refresh-keys` (line 121) has it, and its comment explains why: "Outbound fetch: shares the per-user budget …".
- `app/Domain/JwtIssuers/JwtIssuerWriter.php:47,140`: synchronous `fetch()`.
- `SystemJwksHostResolver`: "PHP cannot bound the lookup itself".
- `CurlJwksTransport`: 2 s connect, 5 s total.

**Description.** An editor can `POST /environments/{id}/jwt-issuers` (or `PATCH` with a new `jwks_url`) at the general API rate of 300/min. Each call does a DNS lookup that PHP cannot bound, then an HTTPS fetch of up to 5 s, inside a request worker. A failed fetch saves nothing, so the call can be repeated with no limit and no trace.

**Exploit / failure scenario.** An editor points `jwks_url` at a slow host (a tarpit on 443, or a name with a slow authoritative DNS server) and runs about 40 parallel requests. The FrankenPHP workers stay busy for 5–7 s each, and the management API stalls for every tenant. The same pattern also turns the backend into a generator of outbound HTTPS requests to arbitrary public hosts. The SSRF controls still hold: public addresses only, port 443, no redirects.

**Confirm:** count the FrankenPHP workers in the image, then load-test with a slow-responding host. Not run here.

**Recommended fix.** Apply `throttle:configurations` (or a dedicated `jwks-fetch` limiter) to `jwt-issuers.store` and `jwt-issuers.update`. Optionally cap concurrent outbound fetches per user with a cache lock.

**Suggested test:** Pest. The 31st issuer create with `jwks_source=url` within a minute returns 429 (fake transport).

## P5-04 (Low): the scheduled JWKS refresh has no network egress

**Location:**
- `compose.yaml:95`: `x-backend-service` sets `networks: [db, cache]`.
- `compose.yaml:184`: `scheduler` inherits these networks.
- `compose.yaml:422-425`: both networks are `internal: true`.
- `routes/console.php`: `jwt-issuers:refresh` runs every 15 minutes in the scheduler.

**Description.** DOMAIN_MODEL §6.3 and ADR-0016 rely on a refresh every 15 minutes. The scheduler cannot resolve or reach external hosts, so every scheduled refresh fails as `unresolvable` or `connect_failed`. A manual `refresh-keys` runs in `backend`, which is on `frontend` and has egress, so it works. The UI therefore shows stale `jwks_last_error` values. Keys the IdP has rotated out (including compromised keys it removed) stay in the stored JWKS until someone refreshes manually and publishes. A publish is needed anyway (R-13).

**Confirm:** `docker compose exec scheduler php artisan jwt-issuers:refresh` against a URL issuer. Expect every refresh to fail.

**Fix:** run the refresh as a queued job on a worker that has egress, or give the scheduler an egress-only network. Alternatively, document that the scheduled refresh is not active locally.

**Test:** a stack CI step that runs the command against a local HTTPS JWKS fixture and asserts `jwks_last_error` is null.

## P5-05 (Low): login limiter race (check-then-act)

**Location:** `app/Domain/Auth/LoginUser.php:40` checks `tooManyAttempts()`; the `hit()` comes only after a failed `attempt()` (line 50).

**Scenario.** N concurrent requests for the same email/IP all pass the check before any of them records a hit. bcrypt makes each attempt slow, which widens the window. In one window an attacker gets roughly the per-IP limit (30) instead of 5 per email, and P5-01 multiplies this further.

**Fix:** call `hit()` before `attempt()` (or use `RateLimiter::attempt` atomically) and `clear()` on success.

**Test:** fire 20 parallel wrong-password logins for one email and IP, and assert that at most 5 return 401 and the rest return 429.

## P5-06 (Low): dashboard has no security headers

**Location:** `apps/dashboard/next.config.ts` has no `headers()`, and `src/proxy.ts` sets none. A grep for CSP or frame headers in `apps/dashboard/src` and `infrastructure/` finds nothing.

**Description.** There is no `Content-Security-Policy`, no `frame-ancestors` / `X-Frame-Options`, no `X-Content-Type-Options` and no `Referrer-Policy`. No XSS sink was found: the only `dangerouslySetInnerHTML` is the constant theme boot script. Without a CSP, though, any future injection runs with full access to the API through same-origin `fetch` and the XSRF cookie. Clickjacking is limited because the session cookie is SameSite=Lax, but any other origin on `localhost:*` counts as same-site and can frame the console.

**Fix:** add `headers()` with `frame-ancestors 'none'` (or `X-Frame-Options: DENY`), `nosniff`, `Referrer-Policy: same-origin`, and a CSP with a nonce or hash for the boot script.

**Test:** Vitest or Playwright asserting the headers on `/` and `/login`.

## P5-07 (Low): no Envoy stream or request duration cap

**Location:** `gateway/envoy/bootstrap.json`, HCM `apishield_http`. It sets `request_headers_timeout: 10s` and `stream_idle_timeout: 60s`, but there is no `request_timeout`, no `max_stream_duration` and no `common_http_protocol_options.max_connection_duration`.

**Scenario.** A client sends the headers, then 1 byte of body every 59 s. The stream never goes idle and never ends. Up to the 10,000-connection overload cap, these streams pin upstream connections and buffers. This is separate from the known missing body-size cap.

**Fix:** set `request_timeout` (for example 60 s) and `max_stream_duration`, and cap `max_connection_duration`.

**Test:** add a gateway smoke check where a drip-fed body is cut off at the configured timeout (408 or reset).

## P5-08 (Info): regex anchors without `D` in policy validation

**Location:** `app/Domain/Policies/PolicyConfig.php`, constants `ORIGIN` and `HEADER`. Both end in `$/` without `D`, so `"https://a.com\n"` and `"X-A\n"` match. Other patterns in the codebase (`UpstreamHost::PATTERN`, `Idempotency::KEY_PATTERN`) use `D`.

**Current impact:** none. `bootstrap/app.php` keeps the global `trimStrings` (except `document`), which strips the newline before validation. If that middleware is ever removed or the field is exempted, a newline would reach the CORS `allow_headers` / origin values in the rendered Envoy config.

**Fix:** add `D` to both patterns.

**Test:** unit-test `PolicyConfig::canonical('cors', …)` with a trailing `\n`. Expect 422.

## P5-09 (Info): supply-chain and default-config hygiene
- The Dockerfiles and compose pin images by tag only: `postgres:18.7-trixie`, `redis:8.12.1-alpine`, `envoyproxy/envoy:distroless-v1.40.2`, `dunglas/frankenphp:1.14.1-php8.4-trixie`, `golang:1.27.4-trixie`, `node:26.14.0-trixie-slim`, grafana and prometheus. A moved tag changes the build silently. Recommend `@sha256:` digests recorded in VERSIONS.md. GitHub Actions are already SHA-pinned and `permissions: contents: read` is set.
- `compose.yaml:47,51` and `.env.example` default to `APP_DEBUG=true` and `LOG_LEVEL=debug`. `ApiErrorRenderer` keeps client errors generic, so nothing leaks to clients today. For the portfolio release, default to `false` / `info`.

---

## Reviewed and sound
- Route-model binding: every route parameter resolves through `visibleTo($user)` (`AppServiceProvider`), so other tenants' ids return 404. Every controller action has `Gate::authorize` or a FormRequest `authorize()`.
- Role matrix: the policies match API.md §11, §14 and §15.7. Membership role changes and removals re-check the actor's role under the owner row lock. Admins cannot grant, revoke or remove owners, and the last owner is protected.
- Mass assignment: no `$request->all()` or `validated()` is passed straight into `create`/`fill`. Parent ids come from the path.
- Cross-environment references: `service_id`, `jwt_issuer_id` and `policy_ids` are checked against the route's environment (`RouteRules`).
- CSRF / session: `VerifyCsrfToken` is enforced even in tests. Login requires a stateful origin, and the session and token are regenerated. Logout invalidates the session. Cookies are HttpOnly and SameSite=Lax. Backend CORS has no paths.
- Host checks: `TrustHostsStrictly` applies in every environment (blocks DNS rebinding to 8000, and through `x-forwarded-host` from the proxy).
- Upstream SSRF (`DestinationValidator`, `IpRanges`, `UpstreamHost`): strict lower-case grammar with canonical dotted-quad only. Octal, hex and decimal forms are rejected. IPv4-mapped, compatible, NAT64 and 6to4 addresses are covered. Reserved names and denied ports are refused, and the exact-host allowlist applies in local mode.
- JWKS fetcher: https on 443 only, userinfo and fragments rejected, all A and AAAA records must be public, the address is pinned with `CURLOPT_RESOLVE`, no redirects, no proxy, TLS verified, 64 KiB streaming cap, JSON depth 32. Only RSA and EC keys are accepted and pinned to the allowed algorithms (no HS/none confusion).
- Renderer: built as arrays and encoded with `CanonicalJson`. Every user value reaching Envoy has a strict grammar (paths, rewrites, CIDRs, origins, methods). The structural invariant check covers the ext_authz env/route context, the jwt⇔provider match and forbidden keys. `path_separated_prefix` is used. Wildcard CORS with credentials is rejected.
- Reconciler file writes: fixed names, tag regex, `O_EXCL` temp file at 0644, fsync, atomic rename.
- API keys: CSPRNG base62 with rejection sampling, HMAC-SHA256 with a 32-byte pepper, `#[SensitiveParameter]`, digest hidden from serialization and audit, secret only in `no-store` 201 responses. Revoke and rotate run under locks.
- Audit: allow-list redaction per resource type, Eloquent update/delete blocked, DB-level append-only (Phase 1 evidence). Reads are scoped to the organization and limited to owner/admin.
- Request-log, metrics and audit reads: sort fields are allow-listed. All filters are bound parameters, and `ilike` patterns are escaped. Cursors are re-validated: the window carried in a cursor goes back through `TimeWindow::checked` (31-day cap). Forging a cursor only moves the position inside the caller's own scoped query.
- Idempotency: unique claim row, request hash compared with `hash_equals`, authorization runs before replay.
- Policy service (Go): no fail-open branch, panics recovered to 503, strict context-extension grammar, key format regex before the HMAC, constant-time digest compare (with a dummy compare on misses), record allowlist parser, collision-proof rate-limit keys (hashed identity), atomic Lua INCR/PEXPIRE, no retries, bounded Redis timeouts. Only the API key header is removed, and the consumer header is set from validated data only. Logs never contain the key.
- Telemetry receiver (Go): parameterised pgx statements and COPY, recv-size and stream limits, consumer id only from ext_authz metadata matching the UUID grammar, paths cleaned and truncated.
- Envoy bootstrap: client `x-apishield-*` and `x-envoy-*` headers stripped by early header mutation, XFF untrusted (0 hops), request id regenerated, path normalisation and merge-slashes, escaped slashes and underscore headers rejected, 32 KiB headers / 100 headers, ext_authz `failure_mode_allow: false` with a 250 ms timeout, generic local replies. The admin API is a unix socket, and the observability listener allows two GET paths only.
- Dashboard: the rewrite target is fixed and validated at startup (no open proxy). `safeNextPath` blocks open redirects. Nothing is kept in localStorage. Role gating in the UI is cosmetic; the backend enforces roles.
- Compose and CI: loopback-only published ports, internal networks for db/cache/upstreams, `cap_drop: ALL` and `no-new-privileges` on gateway services, read-only filesystems, unix-socket volumes mounted only where needed. `.env` is created 0600, and the Redis ACL stores SHA-256 hashes with the default user off. Actions are SHA-pinned and CI has read-only permissions.
- Dependencies: `composer audit --locked` clean, `npm audit` 0 vulnerabilities (run 2026-12-08).
