# ADR-0008: Configuration delivery and reconciliation (filesystem xDS)

- Status: Accepted in principle (owner, 2026-12-05). Mechanics marked "spike" are **Proposed**
  until the Phase 2 spike proves them on Envoy v1.40.2 inside OrbStack.
- Date: 2026-12-05

## Context
PRD §2/§3: deterministic config from validated domain objects, immutable snapshots with SHA-256
digest, publication serialized per environment, desired vs applied tracked separately, invalid
config never replaces last-known-good (LKG), rollback = new version from a prior snapshot.
A Go xDS server is optional/later.

## Decision
1. **Render.** Laravel renders Envoy resources (clusters, route config fragments) from
   validated domain objects with a canonical serializer (sorted keys, stable ordering, no
   timestamps). Secrets are references, never plaintext (PRD §3).
2. **Snapshot.** The rendered environment fragment is stored as an immutable
   `configuration_versions` row with `sha256` digest of the canonical bytes. Same input → same
   digest (unit-tested).
3. **Publish.** `POST .../publish` (Idempotency-Key, 202) creates a `configuration_deployments`
   row (desired) and enqueues a reconcile job. Jobs are serialized per environment (unique
   lock keyed by environment id).
4. **Compose.** The reconciler builds the full CDS and RDS documents from every environment's
   last *applied* snapshot plus the one being published (ADR-0009). File `version_info` =
   SHA-256 over the sorted list of (environment id, snapshot digest) — the composition digest.
5. **Write.** Write `cds.yaml`/`rds.yaml` (DiscoveryResponse format) to a temp file in the same
   directory of a named volume shared with Envoy (writer: queue worker, rw; Envoy: ro), `fsync`,
   then `rename(2)` over the target. Order: CDS first, observe, then RDS (so routes never point
   at missing clusters); for removals, RDS first then CDS.
6. **Observe.** Poll the Envoy admin API on an internal-only network (`/config_dump`, `/stats`)
   with a bounded deadline. Applied when the dynamic route config / CDS `version_info` equals
   the composition digest. Rejected when `update_rejected` increments or the deadline passes.
7. **On rejection/timeout:** mark the deployment `failed` with the reason, keep the previous
   applied version as current, and **rewrite the LKG files to disk** so that an Envoy restart
   does not load the rejected file.
8. **Rollback** creates a new configuration version copied from a prior snapshot and publishes
   it through the same path. History is never mutated.
9. Static bootstrap (listener on the gateway port, admin listener, `dynamic_resources` pointing
   at the files) lives in `gateway/envoy/`. LDS from file only if the spike needs it.

## Verified from Envoy docs (2026-12-05)
- File content is a `DiscoveryResponse` (YAML/JSON/proto text/binary). Change detection uses
  inotify (kqueue on macOS) watching the path for **move** events; edits in place are ignored.
  `poll_interval` exists for unreliable notifications. [xds_protocol, quick-start, config_source]
- `PathConfigSource` has `path`, `watched_directory` (watch a directory for moves, e.g. symlink
  swaps) and `poll_interval` (mutually exclusive with `watched_directory`). [config_source]
- Filesystem subscriptions have **no ACK/NACK**: only stats and logs. "The last valid
  configuration ... will continue to apply" on rejection. [xds_protocol]
- Subscription stats include `update_attempt`, `update_success`, `update_rejected`,
  `update_failure`, `version`, `version_text`. [mgmt_server]
- `/config_dump`: `ClustersConfigDump.version_info` = last processed CDS response;
  `DynamicRouteConfig.version_info` and `DynamicListenerState.version_info` per resource;
  listeners have `error_state` (UpdateFailureState) cleared on next success. Supports
  `resource`, `mask`, `name_regex`. Its proto is **not guaranteed stable**. [config_dump_shared, admin]
- Admin must only be reachable on a secure network. [admin]

## To prove in the Phase 2 spike
- inotify move events propagate across containers sharing a Docker named volume in OrbStack;
  else use `poll_interval`.
- Exact stat names/prefixes for file-based CDS/RDS subscriptions, and that `version_text`
  matches our `version_info`.
- Validation before write: whether to validate with a one-shot `envoy --mode validate` container
  or Go proto validation. Envoy's own LKG behaviour is the backstop, not the primary check.
- Whether admin `allow_paths` (or a second, restricted admin route) can limit the admin surface.

## Consequences
- No restart on config change, so no claim of zero downtime is made beyond what tests show.
- Reconciler must be crash-safe: on worker restart it recomputes the composition from DB state
  and re-observes; disk always holds either LKG or the deployment being observed.

## Alternatives considered
- Hot restart with full static config: simple, but disruptive and slow feedback.
- Go xDS (go-control-plane) server now: real ACK/NACK, but extra service; deferred (PRD §2).

## References
- https://www.envoyproxy.io/docs/envoy/latest/api-docs/xds_protocol (Filesystem subscriptions)
- https://www.envoyproxy.io/docs/envoy/latest/api-v3/config/core/v3/config_source.proto
- https://www.envoyproxy.io/docs/envoy/latest/start/quick-start/configuration-dynamic-filesystem
- https://www.envoyproxy.io/docs/envoy/latest/configuration/overview/mgmt_server
- https://www.envoyproxy.io/docs/envoy/latest/operations/admin
- https://www.envoyproxy.io/docs/envoy/latest/api-v3/admin/v3/config_dump_shared.proto
- https://www.envoyproxy.io/docs/envoy/latest/intro/arch_overview/operations/dynamic_configuration
  (overview only; does not describe the filesystem mechanics)
