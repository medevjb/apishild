# ADR-0015: Phase 2 gateway mechanics (global publish lock, admin over unix socket, validation)

- Status: Accepted (lead, 2026-12-05). Refines ADR-0008 and ADR-0009; resolves the Phase 2 review findings recorded in docs/PROGRESS.md.
- Date: 2026-12-05

## Context
ADR-0008 serialized publication **per environment**, but one shared Envoy (ADR-0009) reads a single CDS file and a single RDS file for all tenants. Two environments publishing at once would race on those files. The security review also noted that an "internal network" admin endpoint is reachable by anything else on that network, including a tenant-registered upstream if segmentation slips.

## Decision
1. **One global reconciler lock.** All writes to the gateway config files run under a single lock (`gateway:reconcile`, a Redis lock with TTL plus a unique queued job). The composition is always: the snapshot being published for one environment + the last **applied** snapshot of every other environment. If Envoy rejects the composite, only that deployment fails. Last-known-good (LKG) files are restored, and other environments keep serving their applied config.
2. **Envoy admin listens on a unix socket**, `/var/run/apishield/envoy-admin.sock`, inside a named volume `envoy-admin` that is mounted only into `envoy` and `horizon` (the reconciler). No TCP admin listener exists, so no network peer (upstreams included) can reach it. The reconciler uses curl's unix-socket support. The `gateway-admin` network from docs/LOCAL_STARTUP.md is dropped.
3. **Files and format.** JSON `DiscoveryResponse` documents: `cds.json` (clusters) and `rds.json` (one route configuration with one virtual host per environment). The listener is static in the bootstrap and uses RDS from the file. Writes go to a temp file in the same directory, then fsync, then `rename(2)`. CDS is written before RDS when adding, and RDS before CDS when removing.
4. **Validation before write** is domain-level in Laravel: schema, SSRF destination rules, route collisions, references, and a canonical serializer that cannot emit user text as structure. Envoy's own rejection (stats `update_rejected`, unchanged `version_info`) plus LKG restore is the backstop. A one-shot `envoy --mode validate` container is **not** used, because it would require Docker socket access, which the PRD forbids.
5. **Hostnames.** Each environment's gateway host is `{environment}.{project}.{organization}.localhost` (slugs, immutable). Phase 2 routes match only that host; custom hostnames are later. Route collisions are checked per environment, which is sufficient because hosts are globally unique by construction.
6. **Upstream destinations (SSRF).** Targets must be hostnames on the allowlist `APISHIELD_UPSTREAM_ALLOWED_HOSTS` (the isolated demo upstreams) or public addresses. Rejected: IP literals in loopback, link-local, private, CGNAT, multicast or metadata ranges; names that resolve to them; and internal service names (backend, postgres, redis, envoy, horizon, dashboard). Envoy sits only on the `edge` and `upstreams` networks, never on `db`, `cache` or `frontend`.
7. **Observation.** The reconciler polls `/config_dump?resource=...` and `/stats?filter=...` over the socket with a bounded deadline (starting value 15 s). A heartbeat job records the gateway node's applied composition digest and last-seen time every 15 s (FR-17).

## Consequences
- Publishing is serialized globally. That is acceptable at local scale, and the lock wait is visible in deployment status.
- The admin surface has no network exposure. Health probes need a client that speaks unix sockets (the Go `apishield-probe`).
- Invalid config can still be produced by a renderer bug. Envoy's rejection and the LKG restore keep the gateway serving the previous config, and Phase 2 tests prove it.

## Alternatives considered
- Per-environment lock with per-environment files via VHDS or SRDS: more moving parts, and not needed at this scale.
- TCP admin on a dedicated network: works, but it is a network surface; rejected per the security review.
