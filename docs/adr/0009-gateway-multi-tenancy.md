# ADR-0009: Gateway multi-tenancy — one shared Envoy, hostname per environment

- Status: Proposed (owner approved the direction 2026-12-05; hostname convention pending)
- Date: 2026-12-05

## Context
FR-02 requires environments with isolated routes, credentials and analytics. Running one Envoy
per environment is too heavy for a laptop (PRD §9). Publishing one environment must not change
another's traffic.

## Decision
- One shared Envoy instance and listener (`127.0.0.1:8080` on the host).
- Each environment owns one or more hostnames (`environment_hostnames`, Phase 2). Hostnames are
  **globally unique across all tenants** (unique index on the lower-cased hostname), so
  host-based routing is unambiguous. Wildcard hostnames are not supported in V1.
- Each environment renders to one Envoy virtual host whose `domains` are exactly its hostnames
  (with and without `:8080`, to verify in spike). A request whose `Host` matches no environment
  gets a gateway-generated 404 from a catch-all virtual host — it never falls through to
  another tenant.
- Envoy resource names are prefixed with the environment UUID (e.g. `env-<uuid>/svc-<uuid>`) so
  names cannot collide across tenants and telemetry can be attributed.
- The reconciler composes the full RDS/CDS from each environment's **last applied** snapshot
  (ADR-0008). Publishing A only replaces A's fragment; B's fragment is byte-identical before and
  after (asserted in tests by comparing B's rendered fragment).
- Default local hostname convention (proposed):
  `{environment-slug}.{project-slug}.{organization-slug}.localhost`, e.g.
  `dev.payments.acme.localhost:8080`. Slugs are DNS labels (see `docs/DOMAIN_MODEL.md`). Users may
  add custom hostnames subject to global uniqueness and a reserved list (`localhost`, the
  dashboard/API hosts).
- `*.localhost` is reserved for loopback (RFC 6761). Whether curl and the target browsers
  resolve subdomains of `localhost` to 127.0.0.1 without `/etc/hosts` is **to verify**; the
  documented fallback is `curl -H 'Host: …' http://127.0.0.1:8080/` or `--resolve`.

## Consequences
- A single invalid composed document is rejected as a whole by Envoy (LKG kept for everyone),
  so pre-write validation matters; attribution of the failure to the publishing environment
  relies on B's fragment being unchanged.
- Global hostname uniqueness lets one tenant "squat" a hostname; acceptable locally, revisit
  with domain verification if ever multi-user hosted.
- Noisy-neighbour isolation (CPU, connections) is not provided by one Envoy; out of scope V1.

## Alternatives considered
- Envoy per environment: strong isolation, too heavy, more reconcilers.
- Path-prefix tenancy (`/acme/dev/...`): leaks tenancy into client URLs, conflicts with
  strip/rewrite rules.
- Scoped RDS / VHDS per environment: finer-grained updates; filesystem support unverified,
  revisit with a Go xDS server.
