# Security policy

APIShield (working codename) is a local-first portfolio project: a Laravel control plane that manages an Envoy gateway. It is not a released product and is not intended for production use.

## Supported versions

There are no releases. No version receives security fixes or support. The `main` branch is the only line of development, and fixes, when made, land there.

| Version | Supported |
|---|---|
| Any | No (no release has been published) |

## Reporting a vulnerability

- **After the repository is published on GitHub:** report through GitHub private vulnerability reporting on the repository's **Security** tab ("Report a vulnerability"). Please do not open a public issue for a security problem.
- **Until then:** the repository is not public. Contact the owner directly through whatever channel you already use with them.

There is no dedicated security email address, bug bounty, or response-time commitment. This is a personal project maintained on a best-effort basis.

Please include:

- the component (dashboard, Laravel API, reconciler, Envoy configuration, policy service, telemetry) and the commit hash;
- steps to reproduce against the local stack, including the request or configuration involved;
- what you expected and what happened;
- any threat ID from `docs/THREAT_MODEL.md` that it relates to, if you know it.

Do not include real credentials or captured third-party traffic in a report. Test only against your own local copy of the stack.

Confirmed issues are handled by adding a regression test (usually in `tests/security/`), fixing the cause, and recording the issue and its status in the threat model's residual-risk register until the fix is verified.

## Security design summary

The full threat model, including trust boundaries, STRIDE analysis per component, out-of-scope items, and the residual-risk register, is in [`docs/THREAT_MODEL.md`](docs/THREAT_MODEL.md). The tests that will verify each control are listed in [`docs/TEST_MATRIX.md`](docs/TEST_MATRIX.md).

**Status: as of Phase 0 these controls are designed but not yet implemented or tested.** Each phase report states which controls have passing tests. A control without a cited, passing test is not a security claim.

Main design points:

- **Tenant isolation.** Tenant identity comes only from authenticated membership. Requests for another tenant's resources return 404. Roles are owner, admin, editor and viewer, enforced server-side, and the last owner cannot be removed.
- **Dashboard sessions.** Laravel Sanctum cookie sessions behind a single browser origin (`localhost:3000`), with CSRF protection through `XSRF-TOKEN`. No tokens are kept in browser storage. There is no public signup.
- **Gateway enforcement.** Envoy verifies JWTs, CORS and IP rules natively. A Go external-authorization service checks API keys. Security-required checks fail closed with bounded timeouts. Client-supplied identity and forwarding headers are removed or replaced before any policy runs.
- **API keys.** Generated with a cryptographically secure random source, shown once, and stored as an HMAC-SHA256 digest with a server-side pepper plus a non-secret prefix. Revocations propagate to the gateway through Redis after the database commit, with a measured propagation target.
- **Configuration.** Envoy config is rendered deterministically from validated data (never from string templates), validated by Envoy before it is written, stored as immutable snapshots with SHA-256 digests, and written atomically. The last known good configuration is kept. Applied state is only shown when Envoy reports it. Secrets are stored as references, never as plaintext in snapshots, logs or the UI.
- **SSRF.** Upstream and JWKS destinations pass one policy that rejects loopback, link-local, private, cloud-metadata and internal service addresses. In local mode only allowlisted demo destinations are accepted. Docker network segmentation adds a second layer.
- **Telemetry.** Access logs exclude request headers and bodies by default. Query strings are redacted. Bodies are never stored.
- **Audit.** Audit records are written from Phase 1 and are append-only for the application, enforced in code and by a PostgreSQL trigger.

## Known limitations

These are deliberate scope limits, not oversights. Do not deploy APIShield to a network you do not control.

- **Not production-hardened.** No security audit or penetration test has been performed. Controls are verified only by the project's own tests, as recorded in the phase reports.
- **Local HTTP only.** All traffic is plain HTTP. Published ports (dashboard 3000, gateway 8080, API 8000) are bound to `127.0.0.1`. Envoy admin, PostgreSQL and Redis are never published to the host. There is no TLS, HSTS, or certificate management. Exposing these ports beyond loopback is unsupported and unsafe.
- **No WAF and no DDoS protection.** APIShield does not inspect payloads for attacks and does not absorb volumetric attacks. Rate limiting is a per-route policy feature, not a DDoS defence.
- **Fail-closed availability tradeoff.** If the policy service or Redis is down, routes that require API keys or security rate limits return errors instead of allowing traffic.
- **Local network realism.** On macOS, Docker's port forwarding means the gateway sees a NAT address instead of the real client address, so IP-based policies behave differently locally than they would behind a real network edge.
- **GraphQL passthrough is not GraphQL security.** V1 forwards GraphQL requests without depth or complexity limits.
- **Single host, single gateway.** No high availability. Gateway restarts interrupt traffic; zero-downtime updates are not claimed.
- **Secrets at rest** are protected with keys stored on the same machine.
- **Third-party components** (Envoy, Laravel, Next.js, Go modules, container images) are pinned and audited, but their vulnerabilities affect APIShield until upgraded. See `docs/VERSIONS.md`.

The complete out-of-scope list and the residual-risk register are in `docs/THREAT_MODEL.md` §8 and §9.
