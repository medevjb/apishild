# ADR-0006: Dashboard authentication — Sanctum SPA cookie sessions behind one origin

- Status: Accepted (owner, 2026-12-05). Proxy/cookie behaviour to be proven in Phase 1.
- Date: 2026-12-05

## Context
PRD §2 requires Sanctum cookie/session auth for the first-party dashboard, CSRF protection,
secure session configuration and no session tokens in `localStorage`.

## Decision
- Laravel Sanctum in SPA (stateful) mode. No personal access tokens for the dashboard.
- Next.js (`apps/dashboard`) rewrites `/api/:path*` and `/sanctum/:path*` to the Laravel
  service over the internal Compose network. The browser only ever talks to
  `http://localhost:3000`; cookies are host-only for `localhost`. No CORS is needed for the
  dashboard because there is no cross-origin request.
- Flow: `GET /sanctum/csrf-cookie` sets `XSRF-TOKEN` (readable by JS) and the session cookie
  (`HttpOnly`, `SameSite=Lax`; `Secure` once TLS exists). The client sends the token back as the
  `X-XSRF-TOKEN` header on every state-changing request. `POST /api/v1/auth/login` regenerates
  the session ID; `POST /api/v1/auth/logout` invalidates the session and rotates the CSRF token.
- Sanctum stateful domain: `localhost:3000` (`SANCTUM_STATEFUL_DOMAINS`). Laravel must
  recognise the request as first-party from the browser's `Origin`/`Referer`, which the rewrite
  forwards unchanged.
- Session store: Redis (proposed; lead confirms in Phase 1). Session lifetime and idle timeout
  are config values set in Phase 1.
- Login is throttled per (normalised email, client IP) and returns 429 + `Retry-After`.
- Unauthenticated API requests get 401 JSON, never a redirect (API.md). CSRF mismatch returns
  Laravel's 419 with the standard error envelope.
- Authorization is enforced server-side only (Laravel policies). The dashboard hides controls
  for UX but is never the control.
- No public signup (PRD out of scope). Users and memberships come from seeders in Phase 1.

## To prove in Phase 1 (not yet verified)
- Next.js rewrite forwards `Cookie`, `Set-Cookie`, `X-XSRF-TOKEN`, `Origin` and `Referer`
  intact, and Laravel sees the client IP via a trusted-proxy setting limited to the dashboard
  container's network.
- Sanctum treats the proxied request as stateful when `Host` seen by Laravel is the internal
  service name.
- Laravel's `TrustProxies` is configured so `X-Forwarded-For` from the browser is not trusted.

## Consequences
- No tokens reachable from JS other than the CSRF token, which is designed to be readable.
- One origin simplifies cookies and removes CORS from the management API.
- Next.js becomes a proxy hop for API calls; its timeouts and body limits must be configured.
- Direct calls to `127.0.0.1:8000` (curl, tests) must also obtain the CSRF cookie first.

## Alternatives considered
- Bearer tokens in `localStorage`: forbidden by PRD §2 (XSS-exfiltratable).
- Separate origins (3000 → 8000) with CORS + credentials: more cookie/CORS configuration and
  more ways to misconfigure; no benefit locally.
- BFF that holds tokens server-side in Next.js: duplicates session handling Laravel already does.
