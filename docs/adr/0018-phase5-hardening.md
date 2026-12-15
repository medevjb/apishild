# ADR-0018: Phase 5 hardening decisions

- Status: **Accepted** (lead, 2026-12-08). Records the design choices behind the Phase 5 fixes for the
  security review in [tests/security/REVIEW-phase5.md](../../tests/security/REVIEW-phase5.md) and the open
  gateway items of [THREAT_MODEL.md](../THREAT_MODEL.md). Exact gateway contract:
  [GATEWAY_CONTRACT.md](../GATEWAY_CONTRACT.md) §15. API throttles: [API.md](../API.md) (status codes,
  "Throttles (Phase 5)").
- Date: 2026-12-08

## Context
Phase 5 is hardening and portfolio release. The review found 9 issues (1 High, 2 Medium, 4 Low, 2 Info).
The gateway had no request-body cap and no request timeout, and passed `x-envoy-external-address` upstream.

## Decisions
1. **Client IP comes only from the dashboard proxy** (P5-01). The dashboard replaces every client-sent
   forwarding header (`Forwarded`, `X-Forwarded-*`, `X-Real-IP`) with the TCP peer, using Node's
   `http.server.request.start` diagnostics channel (`apps/dashboard/src/instrumentation.ts`). `proxy.ts`
   forwards only headers carrying a per-process marker and drops them otherwise (fail closed). Laravel
   trusts forwarding headers from the dashboard's fixed address `172.30.1.250` only, outside the
   `frontend` network's dynamic `ip_range`; requests to the published `:8000` are not trusted.
2. **Login limits do not depend on the client IP alone** (P5-01, P5-05). A per-email bucket
   (10 / 900 s) is added to the per-(email, IP) bucket (5 / 60 s) and the per-IP cap (30 / min). Every
   attempt is counted before the password check; success clears both counters. Accepted cost: ten wrong
   guesses lock a known account for up to 15 minutes.
3. **Horizon is operator-only** (P5-02): user ids in `APISHIELD_HORIZON_OPERATOR_USER_IDS`, empty by
   default. Tenant roles, owners included, never see cross-tenant jobs.
4. **Outbound-fetch endpoints share the configurations budget** (P5-03), and API key issue has its own
   (60 / min per user).
5. **The scheduler has its own egress network** (P5-04), not `frontend`, so the 15-minute JWKS refresh
   can reach the internet without joining the trusted-proxy network.
6. **Nonce-based CSP; every dashboard page renders per request** (P5-06). `script-src 'self' 'nonce-…'
   'strict-dynamic'` without `unsafe-inline`. Next.js prerendered/PPR shells carry no nonce, so the root
   layout opts out of static rendering. All data was already fetched client-side; the cost is server
   render CPU. Rejected alternative: static rendering with `script-src 'unsafe-inline'` (much weaker).
   `style-src` keeps `'unsafe-inline'` because React, Radix and Recharts write `style` attributes.
7. **Request bodies are capped at 10 MiB at the gateway.** Declared sizes are rejected at the headers (an
   RBAC filter on `content-length`, mapped to 413); only bodies without Content-Length are buffered and
   capped (buffer filter behind a matcher), so normal uploads keep streaming. Rejected: buffering every
   body (memory, no streaming). Per-route limits are a renderer follow-up.
8. **Timeouts:** `request_timeout` 120 s, `max_stream_duration` 600 s, `max_connection_duration` 3600 s
   (HTTP/1-safe) (P5-07). `x-envoy-*` request headers are stripped before the router.
9. **Safe defaults:** `APP_DEBUG=false`, `LOG_LEVEL=info` (P5-09). Image digest pinning (also P5-09) is
   deferred: tags are pinned, digests are not.

## Consequences
- AUTH-10 is proven in CI through both entry points (`:3000` and `:8000`).
- Behind compose's userland port proxy, all browsers share one client IP (the bridge gateway). It cannot
  be forged, but per-IP limits are shared by every local user. Acceptable for a local-first tool.
- The forwarded-header guard would also strip headers from a TLS terminator in front of the dashboard; one
  must be accounted for if ever added.
- Concurrent chunked uploads can each hold up to 10 MiB in Envoy (no overload-manager heap action yet).
- An oversized browser request gets a 413 without CORS headers.
