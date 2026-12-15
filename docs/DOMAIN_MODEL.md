# APIShield domain model

Status: Phase 1, 2, 3 and 4 tables are specified exactly (§3, §5, §6, §7). Later tables are
entity-level and get exact columns at the start of the phase that introduces them. Phase 2
mechanics (rendering, composition, observation) are in [GATEWAY_CONTRACT.md](GATEWAY_CONTRACT.md). Source: PRD §6 and
ADRs [0005](adr/0005-identifiers-and-time.md), [0008](adr/0008-config-delivery-and-reconciliation.md),
[0009](adr/0009-gateway-multi-tenancy.md), [0010](adr/0010-runtime-credential-state.md),
[0011](adr/0011-telemetry-and-metrics.md), [0012](adr/0012-audit-logging.md).

## 1. Entity overview

```mermaid
erDiagram
  users ||--o{ memberships : has
  organizations ||--o{ memberships : has
  organizations ||--o{ projects : owns
  projects ||--o{ environments : has
  organizations ||--o{ audit_logs : "scopes"
  users ||--o{ audit_logs : "acts in"

  environments ||--o{ services : "P2"
  services ||--o{ upstream_targets : "P2"
  environments ||--o{ routes : "P2"
  services ||--o{ routes : "targets"
  environments ||--o{ configuration_versions : "P2"
  configuration_versions ||--o{ configuration_versions : "rolled back from"
  environments ||--o{ configuration_deployments : "P2"
  configuration_versions ||--o{ configuration_deployments : "deployed by"
  users ||--o{ idempotency_keys : "P2"
  environments ||--o{ environment_hostnames : "custom hosts (later)"

  environments ||--o{ consumers : "P3"
  consumers ||--o{ api_keys : "P3"
  environments ||--o{ jwt_issuers : "P3"
  environments ||--o{ policies : "P3"
  policies ||--o{ route_policies : "P3"
  routes ||--o{ route_policies : "P3"
  jwt_issuers ||--o{ routes : "P3 auth=jwt"

  environments ||--o{ request_logs : "P4"
  environments ||--o{ metric_aggregates : "P4"

  organizations ||--o{ incidents : "P6"
  incidents ||--o{ agent_runs : "P6"
  agent_runs ||--o{ agent_proposals : "P6"
```

## 2. Global invariants
- **IDs:** every primary key is a UUIDv7 `uuid`; every FK is `uuid` (ADR-0005).
- **Time:** every timestamp is `timestamptz`, stored and returned in UTC.
- **Tenancy:** every tenant-owned row carries `organization_id` (denormalised below the
  project level too), so every query can be scoped with one predicate and indexes lead with it.
  Child rows reference their parent through a **composite FK** `(parent_id, organization_id)`
  → `parent(id, organization_id)`, so a row can never point at a parent in another tenant.
  Environment-owned rows (Phase 2+) also carry `environment_id` with a composite FK
  `(environment_id, organization_id)` → `environments(id, organization_id)`.
- **Uniqueness** is always tenant-scoped (e.g. `(organization_id, slug)`), except where a global
  namespace is required: `users.email`, `organizations.slug`, `environment_hostnames.hostname`
  (ADR-0009).
- **Slugs** are DNS labels: `^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$` (1-40 chars), enforced by a
  CHECK constraint and validation, and immutable after creation (they seed default hostnames).
- **Optimistic concurrency:** mutable tenant resources have `version integer NOT NULL DEFAULT 1
  CHECK (version >= 1)`; updates use `WHERE id = ? AND version = ?` (API.md §8).
- **FK delete rules:** `ON DELETE RESTRICT` by default. `CASCADE` only for pure join/child rows
  that have no meaning alone (memberships on user deletion, upstream_targets on hard delete of
  a service, which never happens in V1 because services are soft-deleted). Never `SET NULL`
  on tables with append-only triggers.
- **Deletes:**
  - Soft delete (`deleted_at timestamptz NULL`): projects, environments, and later services,
    routes, consumers, jwt_issuers, policies — they are referenced by history (audit, logs, config versions).
    Unique indexes on soft-deletable tables are partial: `WHERE deleted_at IS NULL`.
  - Hard delete: memberships (the removal is recorded in `audit_logs`), upstream_targets
    (replaced as a set on service update), expired idempotency_keys, route_policies.
  - Never deleted in V1: users, organizations, audit_logs, configuration_versions, api_keys (revoked, never removed).
  - Retention delete only: request_logs, metric_aggregates (scheduled job, bounded retention).
- **Append-only / immutable:**
  - `audit_logs`: no UPDATE/DELETE/TRUNCATE — app guard + Postgres trigger (Phase 1).
  - `configuration_versions`: fully append-only (no UPDATE/DELETE/TRUNCATE) — trigger (Phase 2, §5.4).
  - `configuration_deployments`: state transitions and identity columns guarded by trigger (§5.6).
  - `request_logs`: insert-only from ingestion; deleted only by retention (§7).
- **No secrets in rows that leave the DB:** API keys only as HMAC digest + prefix; JWKS/URLs as
  config; secret values as references (PRD §3). JSONB only for flexible config, with a
  `jsonb_typeof(...) = 'object'` CHECK plus application schema validation.
- **Transactions:** a mutation and its `audit_logs` row commit in the same transaction.

## 3. Phase 1 tables (exact)

### users
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| email | varchar(254) | NOT NULL |
| email_verified_at | timestamptz | NULL |
| password | varchar(255) | NOT NULL (Laravel bcrypt/argon2 hash; never serialised) |
| remember_token | varchar(100) | NULL |
| created_at / updated_at | timestamptz | NOT NULL |

Indexes: `users_email_lower_unique` UNIQUE on `lower(email)`. Users are global (not tenant
rows); visibility to other users is only through shared memberships.

### organizations
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| slug | varchar(40) | NOT NULL, CHECK slug regex |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |

Indexes: `organizations_slug_unique` UNIQUE (slug) — global because it is the last label of
default gateway hostnames. No create/delete API in Phase 1 (seeded).

### memberships
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| user_id | uuid | NOT NULL, FK users(id) ON DELETE CASCADE |
| role | varchar(16) | NOT NULL, CHECK (role IN ('owner','admin','editor','viewer')) |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |

Indexes: UNIQUE `(organization_id, user_id)`; `(user_id)` for `/me`;
partial `(organization_id) WHERE role = 'owner'` for the last-owner check.
Invariant: each organization has ≥ 1 owner — enforced in the domain service under
`SELECT … FOR UPDATE` of the organization's owner rows (not a DB constraint; tested with
concurrent demotions).

### projects
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| slug | varchar(40) | NOT NULL, CHECK slug regex |
| description | text | NULL, CHECK (char_length(description) <= 1000) |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |
| deleted_at | timestamptz | NULL |

Indexes: UNIQUE `(id, organization_id)` (composite FK target); partial UNIQUE
`(organization_id, slug) WHERE deleted_at IS NULL`; `(organization_id, name, id) WHERE
deleted_at IS NULL` for the default list sort.
Delete rule: soft delete only when no non-deleted environments exist (else 409).

### environments
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| project_id | uuid | NOT NULL |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| slug | varchar(40) | NOT NULL, CHECK slug regex |
| description | text | NULL, CHECK (char_length(description) <= 1000) |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |
| deleted_at | timestamptz | NULL |

Constraints: FK `(project_id, organization_id)` → `projects(id, organization_id)` ON DELETE
RESTRICT. Indexes: UNIQUE `(id, organization_id)`; partial UNIQUE `(project_id, slug) WHERE
deleted_at IS NULL`; `(project_id, name, id) WHERE deleted_at IS NULL`; `(organization_id)`.
Environment isolation (FR-02): every Phase 2+ environment-owned table references
`(environment_id, organization_id)`.

### audit_logs
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NULL (NULL only for user-level events, e.g. `auth.*`), FK organizations(id) ON DELETE RESTRICT |
| environment_id | uuid | NULL, FK environments(id) ON DELETE RESTRICT |
| actor_type | varchar(16) | NOT NULL, CHECK (actor_type IN ('user','system')) |
| actor_user_id | uuid | NULL, FK users(id) ON DELETE RESTRICT |
| action | varchar(100) | NOT NULL, CHECK (action ~ '^[a-z_]+\.[a-z_]+$') |
| resource_type | varchar(60) | NOT NULL |
| resource_id | uuid | NULL (no FK: polymorphic; resources are soft-deleted, never hard-deleted while referenced) |
| request_id | varchar(64) | NULL |
| ip_address | inet | NULL |
| user_agent | varchar(512) | NULL (truncated) |
| before | jsonb | NULL, CHECK (before IS NULL OR jsonb_typeof(before) = 'object') — redacted |
| after | jsonb | NULL, CHECK (after IS NULL OR jsonb_typeof(after) = 'object') — redacted |
| occurred_at | timestamptz | NOT NULL DEFAULT now() |

Checks: `(actor_type = 'user') = (actor_user_id IS NOT NULL)`. No `updated_at`.
Indexes: `(organization_id, occurred_at DESC, id DESC)`;
`(organization_id, resource_type, resource_id, occurred_at DESC)`;
`(organization_id, actor_user_id, occurred_at DESC)`; `(environment_id, occurred_at DESC)`
WHERE environment_id IS NOT NULL.

Append-only trigger (Phase 1 migration, raw SQL):

```sql
CREATE FUNCTION audit_logs_reject_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  RAISE EXCEPTION 'audit_logs is append-only (% rejected)', TG_OP
    USING ERRCODE = 'insufficient_privilege';
END $$;
CREATE TRIGGER audit_logs_no_update_delete BEFORE UPDATE OR DELETE ON audit_logs
  FOR EACH ROW EXECUTE FUNCTION audit_logs_reject_mutation();
CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs
  FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_reject_mutation();
```

### Framework tables (not domain)
Laravel's own tables (`failed_jobs`, `job_batches`, `cache`, `password_reset_tokens`) follow
framework defaults, adjusted so any user reference is `uuid`. Sessions use the Redis driver
(proposed, ADR-0006); if the database driver is chosen, `sessions.user_id` must be `uuid`.
`personal_access_tokens` is not used (no bearer tokens for the dashboard).

## 4. Later-phase entities (entity level)

| Entity | Phase | Purpose / key invariants |
|---|---|---|
| environment_hostnames | later | Custom hostnames. Phase 2 uses only the derived host `{env}.{project}.{org}.localhost` (ADR-0015 §5), so the table is not created in Phase 2 |
| services, upstream_targets, routes, configuration_versions, configuration_deployments, gateway_nodes, idempotency_keys | 2 | Exact in §5 |
| consumers, api_keys, jwt_issuers, policies, route_policies | 3 | Exact in §6. `rate_limit_rules` and `ip_rules` are **not created**: typed `policies.config` replaces them; route auth is a route column, so there are no `jwt`/`api_key` policy types (§6 decisions) |
| request_logs | 4 | Exact in §7.1 |
| metric_aggregates, telemetry_ingestion_stats | 4 | Exact in §7.2–§7.4 |
| openapi_imports | — | **Not created**: import is stateless with a digest (ADR-0017 §33) |
| incidents, agent_runs, agent_proposals | 6 | AI diagnostics (later, optional); proposals require explicit approval |

## 5. Phase 2 tables (exact)

Conventions are the same as §3: raw-SQL migrations, named CHECK constraints
(`<table>_<rule>`), `timestamptz(6)`, UUIDv7 primary keys, and composite tenant FKs. The
backend migration owner creates them in one migration
`2026_12_xx_000300_create_gateway_tables.php` and a second one for the triggers.

Decision: **methods are a `text[]` column on `routes`, not a `route_methods` join table.** The
set is small and closed, it is always replaced whole, a CHECK can constrain it, and the
collision check runs under an advisory lock anyway (§5.3). Postgres cannot express "overlapping
method sets" as an exclusion constraint on `text[]` without extensions, so a join table would
add rows and joins without adding integrity.

### 5.1 services
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| environment_id | uuid | NOT NULL |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| description | text | NULL, CHECK (char_length(description) <= 1000) |
| protocol | varchar(16) | NOT NULL DEFAULT 'http1', CHECK (protocol IN ('http1')). Extensible later: `http2`, `grpc` |
| connect_timeout_ms | integer | NOT NULL DEFAULT 2000, CHECK (connect_timeout_ms BETWEEN 100 AND 10000) |
| request_timeout_ms | integer | NOT NULL DEFAULT 15000, CHECK (request_timeout_ms BETWEEN 100 AND 300000) |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |
| deleted_at | timestamptz | NULL |

Constraints: FK `(environment_id, organization_id)` → `environments(id, organization_id)` ON
DELETE RESTRICT; UNIQUE `(id, organization_id)`; UNIQUE `(id, environment_id, organization_id)`
(target of the routes FK, which pins a route's service to the same environment).
Indexes: partial UNIQUE `(environment_id, lower(name)) WHERE deleted_at IS NULL`;
`(environment_id, name, id) WHERE deleted_at IS NULL` (default list sort);
`(organization_id)`.
Delete: soft. Rejected with 409 `resource_in_use` while non-deleted routes reference the service
(checked under the environment advisory lock, §5.3). Phase 3 columns (health check, retries,
TLS) are added as nullable columns or a typed JSONB `options` column, not as new tables.

### 5.2 upstream_targets
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL |
| service_id | uuid | NOT NULL |
| host | varchar(253) | NOT NULL, CHECK (host ~ '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$') |
| port | integer | NOT NULL, CHECK (port BETWEEN 1 AND 65535) |
| weight | smallint | NOT NULL DEFAULT 100, CHECK (weight BETWEEN 1 AND 100) |
| created_at | timestamptz | NOT NULL |

Constraints: FK `(service_id, organization_id)` → `services(id, organization_id)` ON DELETE
CASCADE; UNIQUE `(service_id, host, port)`. Index: `(organization_id)`.
The rows are never updated. `PATCH /services/{id}` with `targets` deletes and re-inserts the
whole set in the service's transaction. A service has 1–16 targets, enforced in the domain
service because a CHECK cannot count rows. Syntax beyond the CHECK (canonical IPv4 when the last
label is numeric, denied ports, SSRF rules) is in the application validator
([GATEWAY_CONTRACT.md](GATEWAY_CONTRACT.md) §9). The DB CHECK is a backstop against
structurally hostile values (CFG-01).

### 5.3 routes
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| environment_id | uuid | NOT NULL |
| service_id | uuid | NOT NULL |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| description | text | NULL, CHECK (char_length(description) <= 1000) |
| methods | text[] | NOT NULL, CHECK `routes_methods_valid` (below) |
| path_match | varchar(8) | NOT NULL, CHECK (path_match IN ('prefix','exact')) |
| path | varchar(512) | NOT NULL, CHECK `routes_path_format` (below) |
| priority | integer | NOT NULL DEFAULT 0, CHECK (priority BETWEEN 0 AND 1000) |
| prefix_rewrite | varchar(512) | NULL, CHECK `routes_prefix_rewrite_valid` (below) |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |
| deleted_at | timestamptz | NULL |

```sql
CONSTRAINT routes_methods_valid CHECK (
  cardinality(methods) >= 1 AND (
    methods = ARRAY['*']::text[]
    OR (methods <@ ARRAY['DELETE','GET','HEAD','OPTIONS','PATCH','POST','PUT']::text[])
  )),
CONSTRAINT routes_path_format CHECK (
  (path = '/' OR path ~ '^(/[A-Za-z0-9._~-]+)+/?$')
  AND path !~ '(^|/)\.\.?(/|$)'
  AND (path_match = 'exact' OR path = '/' OR right(path, 1) <> '/')),
CONSTRAINT routes_prefix_rewrite_valid CHECK (
  prefix_rewrite IS NULL OR (
    path_match = 'prefix'
    AND (prefix_rewrite = '/' OR prefix_rewrite ~ '^(/[A-Za-z0-9._~-]+)+$')
    AND prefix_rewrite !~ '(^|/)\.\.?(/|$)'
    AND prefix_rewrite <> path))
```
The application stores `methods` de-duplicated and sorted alphabetically. Duplicates in input
are a 422, so storage is canonical. `['*']` means any method and cannot be combined with others.
The path character set deliberately excludes `%`, which rules out every `%2e`/`%2f`/`%5c` form,
as well as `?`, `#`, `;`, `\`, whitespace and `//`.

Constraints: FK `(environment_id, organization_id)` → `environments(id, organization_id)` ON
DELETE RESTRICT; FK `(service_id, environment_id, organization_id)` →
`services(id, environment_id, organization_id)` ON DELETE RESTRICT; UNIQUE `(id, organization_id)`.
Indexes: partial UNIQUE `(environment_id, lower(name)) WHERE deleted_at IS NULL`;
`(environment_id, priority DESC, id) WHERE deleted_at IS NULL`; `(environment_id, name, id)
WHERE deleted_at IS NULL`; `(service_id) WHERE deleted_at IS NULL`; `(organization_id)`.

**Collision rule (409 `route_conflict`).** Two non-deleted routes in one environment collide
when they have the same `priority`, the same `path_match` and the same `path` (byte-equal), and
overlapping methods (non-empty intersection, where `*` overlaps everything). Every route
create/update, and every service delete, runs inside
`pg_advisory_xact_lock(hashtextextended('env-routes:' || environment_id::text, 0))`, so two
concurrent writers cannot both pass the check. `details.conflicts` lists the colliding routes
sorted by id, so a repeated request gets an identical error (GW-FWD-03).

### 5.4 configuration_versions (append-only)
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| environment_id | uuid | NOT NULL |
| number | integer | NOT NULL, CHECK (number >= 1). Per environment 1, 2, 3, … |
| source | varchar(16) | NOT NULL, CHECK (source IN ('publish','rollback')) |
| rolled_back_from_version_id | uuid | NULL |
| spec | jsonb | NOT NULL, CHECK (jsonb_typeof(spec) = 'object') — domain-level snapshot (§5.5) |
| fragment | text | NOT NULL, CHECK (jsonb_typeof(fragment::jsonb) = 'object'), CHECK (octet_length(fragment) <= 262144) — **canonical bytes**, see note |
| digest | char(64) | NOT NULL, CHECK (digest ~ '^[0-9a-f]{64}$') — sha256(fragment) |
| renderer_version | smallint | NOT NULL, CHECK (renderer_version >= 1). Phase 2 = 1 |
| note | varchar(500) | NULL |
| created_by_user_id | uuid | NULL, FK users(id) ON DELETE RESTRICT (NULL only for system-created versions; none in Phase 2) |
| created_at | timestamptz | NOT NULL |

Note: `fragment` is `text`, not `jsonb`, because jsonb re-orders keys and drops formatting, and
the digest is defined over exact canonical bytes (GATEWAY_CONTRACT §5).

Constraints: FK `(environment_id, organization_id)` → `environments(id, organization_id)`;
UNIQUE `(id, environment_id, organization_id)`; UNIQUE `(environment_id, number)`;
FK `(rolled_back_from_version_id, environment_id, organization_id)` →
`configuration_versions(id, environment_id, organization_id)` ON DELETE RESTRICT, so a rollback
source is always in the same environment and tenant (CFG-13); CHECK `((source = 'rollback') =
(rolled_back_from_version_id IS NOT NULL))`.
Indexes: `(environment_id, number DESC)` (from the unique index); `(environment_id, digest)`.
`number` is assigned as `max(number) + 1` under the per-environment publish advisory lock
`pg_advisory_xact_lock(hashtextextended('env-publish:' || environment_id::text, 0))`.

Append-only trigger (same pattern and privilege handling as `audit_logs`, §3):
```sql
CREATE FUNCTION configuration_versions_reject_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  RAISE EXCEPTION 'configuration_versions is append-only (% rejected)', TG_OP
    USING ERRCODE = 'insufficient_privilege';
END $$;
CREATE TRIGGER configuration_versions_no_update_delete BEFORE UPDATE OR DELETE ON configuration_versions
  FOR EACH ROW EXECUTE FUNCTION configuration_versions_reject_mutation();
CREATE TRIGGER configuration_versions_no_truncate BEFORE TRUNCATE ON configuration_versions
  FOR EACH STATEMENT EXECUTE FUNCTION configuration_versions_reject_mutation();
```

### 5.5 `spec` JSON (schema_version 1)
Canonical, with secret references only (none exist in Phase 2). It contains no Envoy
structure. Rollback re-validates it and re-renders it.
```json
{
  "schema_version": 1,
  "environment": {"id": "<uuid>", "hostname": "dev.payments.acme.localhost"},
  "services": [
    {"id": "<uuid>", "name": "Users API", "protocol": "http1",
     "connect_timeout_ms": 2000, "request_timeout_ms": 15000,
     "targets": [{"host": "upstream-rest", "port": 8080, "weight": 100}]}
  ],
  "routes": [
    {"id": "<uuid>", "name": "users", "service_id": "<uuid>", "methods": ["GET", "POST"],
     "path_match": "prefix", "path": "/api/users", "priority": 10, "prefix_rewrite": "/users"}
  ]
}
```
`services` and `routes` are sorted by `id`, and `targets` by `(host, port)`. Descriptions are
not included. The application validates `spec` against a JSON Schema before insert. Names are
in `spec` for history and diffs only. They never reach `fragment`, so a rename alone changes no
digest, and publishing only a rename returns 409 `no_changes`.

### 5.6 configuration_deployments
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| environment_id | uuid | NOT NULL |
| configuration_version_id | uuid | NOT NULL |
| kind | varchar(16) | NOT NULL, CHECK (kind IN ('publish','rollback')) |
| state | varchar(16) | NOT NULL DEFAULT 'queued', CHECK (state IN ('queued','writing','observing','applied','failed','superseded')) |
| reason | varchar(40) | NULL, CHECK (reason IN ('envoy_rejected','observe_timeout','gateway_unreachable','destination_not_allowed','digest_mismatch','limit_exceeded','environment_deleted','reconciler_interrupted','write_failed')) |
| message | varchar(500) | NULL — safe text: no paths outside the config dir, no IPs, no other tenants' IDs |
| rejected_resource | varchar(8) | NULL, CHECK (rejected_resource IN ('cds','rds')) |
| composition_digest | char(64) | NULL, CHECK (composition_digest ~ '^[0-9a-f]{64}$') |
| composition | jsonb | NULL, CHECK (composition IS NULL OR jsonb_typeof(composition) = 'array') — `[{"environment_id","digest"}]`, **internal, never serialized** (contains other tenants' IDs) |
| previous_applied_version_id | uuid | NULL — the environment's applied version when this deployment was queued |
| superseded_by_deployment_id | uuid | NULL |
| requested_by_user_id | uuid | NULL, FK users(id) ON DELETE RESTRICT |
| queued_at | timestamptz | NOT NULL |
| writing_at | timestamptz | NULL |
| observing_at | timestamptz | NULL |
| finished_at | timestamptz | NULL |
| updated_at | timestamptz | NOT NULL |

Constraints:
- FK `(environment_id, organization_id)` → `environments(id, organization_id)`;
- FK `(configuration_version_id, environment_id, organization_id)` → `configuration_versions(id, environment_id, organization_id)`;
- FK `(previous_applied_version_id, environment_id, organization_id)` → same target;
- UNIQUE `(id, environment_id, organization_id)`; FK `(superseded_by_deployment_id, environment_id, organization_id)` → `configuration_deployments(id, environment_id, organization_id)`;
- CHECK `((state IN ('applied','failed','superseded')) = (finished_at IS NOT NULL))`;
- CHECK `((state = 'failed') = (reason IS NOT NULL))`;
- CHECK `((state = 'superseded') = (superseded_by_deployment_id IS NOT NULL))`;
- CHECK `(state <> 'applied' OR (composition_digest IS NOT NULL AND writing_at IS NOT NULL))`;
- CHECK `(rejected_resource IS NULL OR reason = 'envoy_rejected')`.

Indexes:
- `(environment_id, queued_at DESC, id DESC)` (history list);
- partial `(queued_at, id) WHERE state = 'queued'` (queue pick);
- partial `(environment_id) WHERE state IN ('queued','writing','observing')`;
- partial `(environment_id, finished_at DESC, id DESC) WHERE state = 'applied'` (current applied);
- partial `(composition_digest) WHERE composition_digest IS NOT NULL` (node lookup);
- **partial UNIQUE `((true)) WHERE state IN ('writing','observing')`**, the DB backstop that at most one deployment is in flight system-wide (global lock, ADR-0015 §1).

Transition trigger (CFG-18). Rejects any other transition, and any change to `id`,
`organization_id`, `environment_id`, `configuration_version_id`, `kind`, `queued_at`,
`requested_by_user_id`, `previous_applied_version_id`. Rejects DELETE and TRUNCATE.
```sql
CREATE FUNCTION configuration_deployments_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP <> 'UPDATE' THEN
    RAISE EXCEPTION 'configuration_deployments rows cannot be deleted' USING ERRCODE = 'insufficient_privilege';
  END IF;
  IF (NEW.id, NEW.organization_id, NEW.environment_id, NEW.configuration_version_id, NEW.kind,
      NEW.queued_at, NEW.requested_by_user_id, NEW.previous_applied_version_id)
     IS DISTINCT FROM
     (OLD.id, OLD.organization_id, OLD.environment_id, OLD.configuration_version_id, OLD.kind,
      OLD.queued_at, OLD.requested_by_user_id, OLD.previous_applied_version_id) THEN
    RAISE EXCEPTION 'configuration_deployments identity columns are immutable' USING ERRCODE = 'insufficient_privilege';
  END IF;
  IF NEW.state IS DISTINCT FROM OLD.state AND NOT (
       (OLD.state = 'queued'    AND NEW.state IN ('writing','failed','superseded')) OR
       (OLD.state = 'writing'   AND NEW.state IN ('observing','applied','failed'))   OR
       (OLD.state = 'observing' AND NEW.state IN ('applied','failed'))) THEN
    RAISE EXCEPTION 'illegal deployment transition % -> %', OLD.state, NEW.state USING ERRCODE = 'check_violation';
  END IF;
  IF OLD.state IN ('applied','failed','superseded') THEN
    RAISE EXCEPTION 'terminal deployment is immutable' USING ERRCODE = 'insufficient_privilege';
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER configuration_deployments_guard_update BEFORE UPDATE OR DELETE ON configuration_deployments
  FOR EACH ROW EXECUTE FUNCTION configuration_deployments_guard();
CREATE TRIGGER configuration_deployments_no_truncate BEFORE TRUNCATE ON configuration_deployments
  FOR EACH STATEMENT EXECUTE FUNCTION configuration_deployments_guard();
```
`writing → applied` is allowed for the "Envoy already serves this composition" shortcut
(GATEWAY_CONTRACT §8.2 step 5). Tests that reset the DB use the same privileged-truncate
helper as `audit_logs` (`AuditLogPrivileges`).

**Current applied version of an environment** = the `configuration_version_id` of its
deployment with `state = 'applied'` and the greatest `(finished_at, id)`. If none exists, the
environment is unpublished. The **desired version** = the version of its latest deployment by
`(queued_at, id)` with `state <> 'superseded'`.

**Effective version for `no_changes`** = the version of the latest deployment in `queued`,
`writing` or `observing`, if any, else the current applied version. Publish/rollback returns 409
`no_changes` when the candidate digest equals the effective version's digest (or when the
candidate is the empty fragment and there is no effective version).

### 5.7 gateway_nodes (global, not tenant-owned)
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| node_id | varchar(128) | NOT NULL, UNIQUE, CHECK (node_id ~ '^[A-Za-z0-9._-]{1,128}$') |
| cluster | varchar(128) | NOT NULL |
| envoy_version | varchar(128) | NULL |
| server_state | varchar(32) | NULL (`LIVE`, `DRAINING`, `PRE_INITIALIZING`, `INITIALIZING`) |
| cds_version | varchar(80) | NULL — last `cluster_manager.cds.version_text` (may carry the `t:` transition prefix) |
| rds_version | varchar(80) | NULL — last `http.apishield_http.rds.apishield_routes.version_text` |
| last_seen_at | timestamptz | NULL — last successful observation |
| last_attempt_at | timestamptz | NULL — last heartbeat attempt |
| last_error | varchar(32) | NULL, CHECK (last_error IN ('socket_unreachable','timeout','bad_response')) |
| created_at / updated_at | timestamptz | NOT NULL |

This table is global because one Envoy serves every tenant. It is exposed only through
`GET /environments/{id}/gateway-nodes`, which projects each node through the caller's
environment (GATEWAY_CONTRACT §11). It is never listed globally. Rows are upserted by the
heartbeat job and never deleted in Phase 2. It is not audited (high-frequency system telemetry).

### 5.8 environments (Phase 2 additions, no new column)
- `gateway_hostname` is a **derived, read-only API field**
  (`{environment.slug}.{project.slug}.{organization.slug}.localhost`). It is not stored. All
  three slugs are immutable.
- Delete rule (replaces the Phase 1 note): `DELETE /environments/{id}` returns 409
  `environment_published` while the environment has a deployment in
  `queued`/`writing`/`observing`, or its current applied version has a non-empty fragment. To
  unpublish: delete its routes and services, publish (empty fragment), wait for `applied`,
  then delete. The check runs under the environment publish advisory lock.

### 5.9 idempotency_keys
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) ON DELETE RESTRICT |
| environment_id | uuid | NOT NULL, composite FK `(environment_id, organization_id)` → environments |
| user_id | uuid | NOT NULL, FK users(id) ON DELETE CASCADE |
| endpoint | varchar(64) | NOT NULL, CHECK (endpoint IN ('configurations.publish','configurations.rollback')) |
| key | varchar(128) | NOT NULL, CHECK (key ~ '^[A-Za-z0-9_-]{1,128}$') |
| request_hash | char(64) | NOT NULL — sha256 of the canonical JSON request body |
| status | varchar(16) | NOT NULL, CHECK (status IN ('processing','completed')) |
| response_status | smallint | NULL |
| response_body | jsonb | NULL |
| created_at | timestamptz | NOT NULL |
| expires_at | timestamptz | NOT NULL (created_at + 24 h) |

UNIQUE `(user_id, environment_id, endpoint, key)`; index `(expires_at)`. The row is inserted
with `processing` in its own transaction before work starts (a unique violation while
`processing` → 409 `idempotency_key_in_flight`). It is completed with the response in the
publish transaction. On a 5xx the row is deleted, so the key can be retried. An hourly job
deletes rows where `expires_at < now()`.

### 5.10 Per-environment limits (CFG-09)
Enforced in domain services; 422 `limit_exceeded` with `details.limit` and `details.max`.

| Limit | Max |
|---|---|
| non-deleted services per environment | 50 |
| targets per service | 16 |
| non-deleted routes per environment | 200 |
| canonical fragment size | 262,144 bytes (also a DB CHECK) |

### 5.11 Audit actions (Phase 2)
All are written in the same transaction as the change. `resource_type` is in parentheses.
- user actor: `service.created|updated|deleted` (service), `route.created|updated|deleted`
  (route), `configuration.published` (configuration_version; `after` holds number, digest and
  deployment id), `configuration.rolled_back` (configuration_version; `after` holds
  `rolled_back_from_version_id`).
- system actor: `deployment.applied`, `deployment.failed` (`after` holds reason and
  rejected_resource), `deployment.superseded` (configuration_deployment).
- Not audited: validate (no side effects), reads, gateway heartbeats.

## 6. Phase 3 tables (exact)

Conventions are those of §3 and §5: raw-SQL migrations, named CHECK constraints
(`<table>_<rule>`), `timestamptz(6)`, UUIDv7 primary keys, composite tenant FKs, and
`ON DELETE RESTRICT` unless stated. The backend migration owner creates them in
`2026_12_xx_000400_create_policy_tables.php` (tables and column additions) and
`2026_12_xx_000410_create_policy_triggers.php`. Mechanics: [GATEWAY_CONTRACT.md](GATEWAY_CONTRACT.md)
§13 and [ADR-0016](adr/0016-phase3-enforcement-mechanics.md).

Decisions:
- **Policies are one table with typed JSONB `config`**, not `rate_limit_rules`/`ip_rules` tables.
  §1 and §4 list those two tables, but they are not created. Each policy config is small, always
  replaced whole, validated by a per-type JSON schema (§6.4), and rendered as a unit. Child tables
  would add joins without adding integrity that matters.
- **Route auth is a route column** (`auth`, `jwt_issuer_id`), not a policy type. A route has
  exactly one auth mode, and that is easier to enforce as a column than as "at most one auth
  policy". The `jwt` and `api_key` policy types listed in §4 are therefore not used.
- **Consumers and API keys are runtime state.** They never enter `spec` or `fragment`.
  Revocation never needs a publish (ADR-0010).

Shared rule: every create, update and delete of consumers, keys, issuers, policies, route policy
sets, route auth fields and service health checks runs inside the existing per-environment
advisory lock `pg_advisory_xact_lock(hashtextextended('env-routes:' || environment_id::text, 0))`
(§5.3), so reference checks ("in use") and attachment checks cannot race.

### 6.1 consumers
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) |
| environment_id | uuid | NOT NULL |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| description | text | NULL, CHECK (char_length(description) <= 1000) |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |
| deleted_at | timestamptz | NULL |

Constraints: FK `(environment_id, organization_id)` → `environments(id, organization_id)`;
UNIQUE `(id, organization_id)`; UNIQUE `(id, environment_id, organization_id)` (target of the
api_keys FK). Indexes: partial UNIQUE `(environment_id, lower(name)) WHERE deleted_at IS NULL`;
`(environment_id, name, id) WHERE deleted_at IS NULL` (default list sort); `(organization_id)`.
Delete: soft. In the same transaction, every active key of the consumer is revoked
(`revoked_reason = 'consumer_deleted'`, one `api_key.revoked` audit row each), and the Redis records
are deleted after commit (GATEWAY_CONTRACT §13.5.4). A deleted consumer's keys are never reactivated.

### 6.2 api_keys
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) |
| environment_id | uuid | NOT NULL |
| consumer_id | uuid | NOT NULL |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| env_tag | char(8) | NOT NULL, CHECK (env_tag ~ '^[0-9a-f]{8}$') (= last 8 hex of environment_id; checked by the app) |
| prefix | char(8) | NOT NULL, CHECK (prefix ~ '^[0-9A-Za-z]{8}$') |
| digest | char(64) | NOT NULL, CHECK (digest ~ '^[0-9a-f]{64}$') — HMAC-SHA256(pepper, raw key); **never serialized** |
| pepper_version | smallint | NOT NULL DEFAULT 1, CHECK (pepper_version >= 1) |
| expires_at | timestamptz | NULL |
| revoked_at | timestamptz | NULL |
| revoked_reason | varchar(16) | NULL, CHECK (revoked_reason IN ('user','rotated','consumer_deleted')) |
| rotated_from_key_id | uuid | NULL |
| created_by_user_id | uuid | NOT NULL, FK users(id) |
| revoked_by_user_id | uuid | NULL, FK users(id) |
| created_at / updated_at | timestamptz | NOT NULL |

Constraints: FK `(consumer_id, environment_id, organization_id)` →
`consumers(id, environment_id, organization_id)`; FK `(environment_id, organization_id)` →
environments; UNIQUE `(id, environment_id, organization_id)`; FK
`(rotated_from_key_id, environment_id, organization_id)` → `api_keys(id, environment_id,
organization_id)`; CHECK `api_keys_revocation_pair` `((revoked_at IS NULL) = (revoked_reason IS
NULL))`; CHECK `(revoked_by_user_id IS NULL OR revoked_at IS NOT NULL)`.
Indexes: **UNIQUE `(environment_id, prefix)`** (not partial: prefixes are never reused);
UNIQUE `(digest)`; partial UNIQUE `(rotated_from_key_id) WHERE rotated_from_key_id IS NOT NULL`
(a key is rotated at most once); `(consumer_id, created_at DESC, id DESC)` (list);
partial `(environment_id) WHERE revoked_at IS NULL` (resync); `(organization_id)`.
No `version` column: keys are not edited, they are created, rotated and revoked through actions.
No `deleted_at`: keys are never deleted (history and audit).
Status is derived, never stored: `revoked` if `revoked_at IS NOT NULL`, else `expired` if
`expires_at <= now()`, else `active`.

Guard trigger (KEY-02, immutability of the credential columns):
```sql
CREATE FUNCTION api_keys_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP <> 'UPDATE' THEN
    RAISE EXCEPTION 'api_keys rows cannot be deleted' USING ERRCODE = 'insufficient_privilege';
  END IF;
  IF (NEW.id, NEW.organization_id, NEW.environment_id, NEW.consumer_id, NEW.env_tag, NEW.prefix,
      NEW.digest, NEW.pepper_version, NEW.rotated_from_key_id, NEW.created_by_user_id, NEW.created_at)
     IS DISTINCT FROM
     (OLD.id, OLD.organization_id, OLD.environment_id, OLD.consumer_id, OLD.env_tag, OLD.prefix,
      OLD.digest, OLD.pepper_version, OLD.rotated_from_key_id, OLD.created_by_user_id, OLD.created_at) THEN
    RAISE EXCEPTION 'api_keys credential columns are immutable' USING ERRCODE = 'insufficient_privilege';
  END IF;
  IF OLD.revoked_at IS NOT NULL AND (NEW.revoked_at IS DISTINCT FROM OLD.revoked_at
      OR NEW.expires_at IS DISTINCT FROM OLD.expires_at) THEN
    RAISE EXCEPTION 'revoked api key is immutable' USING ERRCODE = 'insufficient_privilege';
  END IF;
  IF NEW.expires_at IS DISTINCT FROM OLD.expires_at AND NOT (
       NEW.expires_at IS NOT NULL AND (OLD.expires_at IS NULL OR NEW.expires_at <= OLD.expires_at)) THEN
    RAISE EXCEPTION 'api key expiry can only be shortened' USING ERRCODE = 'check_violation';
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER api_keys_guard_update BEFORE UPDATE OR DELETE ON api_keys
  FOR EACH ROW EXECUTE FUNCTION api_keys_guard();
CREATE TRIGGER api_keys_no_truncate BEFORE TRUNCATE ON api_keys
  FOR EACH STATEMENT EXECUTE FUNCTION api_keys_guard();
```
`name` and `updated_at` remain mutable (rename is not exposed in Phase 3, but nothing forbids it).
Test resets use the privileged-truncate helper, as for `audit_logs`.

### 6.3 jwt_issuers
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) |
| environment_id | uuid | NOT NULL |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| description | text | NULL, CHECK (char_length(description) <= 1000) |
| issuer | varchar(512) | NOT NULL, CHECK (issuer ~ '^[\x21-\x7E]{1,512}$') — exact `iss` value |
| audiences | text[] | NOT NULL, CHECK `jwt_issuers_audiences_valid` (1–5 items, each `^[\x21-\x7E]{1,256}$`, unique, stored sorted) |
| algorithms | text[] | NOT NULL, CHECK (cardinality(algorithms) >= 1 AND algorithms <@ ARRAY['RS256','RS384','RS512','ES256','ES384','PS256']::text[]) — stored unique and sorted |
| clock_skew_seconds | smallint | NOT NULL DEFAULT 60, CHECK (clock_skew_seconds BETWEEN 0 AND 300) |
| jwks_source | varchar(8) | NOT NULL, CHECK (jwks_source IN ('inline','url')) |
| jwks_url | varchar(2048) | NULL, CHECK (jwks_url IS NULL OR jwks_url ~ '^https://') |
| jwks | jsonb | NOT NULL, CHECK (jsonb_typeof(jwks) = 'object') — normalised public keys only (GATEWAY_CONTRACT §13.4.6.1) |
| jwks_digest | char(64) | NOT NULL, CHECK (jwks_digest ~ '^[0-9a-f]{64}$') — sha256 of the canonical bytes of `jwks` |
| jwks_key_count | smallint | NOT NULL, CHECK (jwks_key_count BETWEEN 1 AND 20) |
| jwks_fetched_at | timestamptz | NULL — last successful fetch (url only) |
| jwks_last_attempt_at | timestamptz | NULL — last fetch attempt (url only) |
| jwks_last_error | varchar(32) | NULL, CHECK (jwks_last_error IN ('not_https','port_not_allowed','internal_name','ip_denied_range','resolves_to_denied_range','unresolvable','connect_failed','tls_failed','timeout','redirect_not_allowed','http_status','too_large','invalid_json','invalid_jwks','no_usable_keys','too_many_keys')) (openapi `JwksFetchReason`) — cleared on success |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |
| deleted_at | timestamptz | NULL |

```sql
CONSTRAINT jwt_issuers_audiences_valid CHECK (
  cardinality(audiences) BETWEEN 1 AND 5
  AND array_to_string(audiences, E'\n') ~ '^[\x21-\x7E]{1,256}(\n[\x21-\x7E]{1,256})*$'),
CONSTRAINT jwt_issuers_source_url CHECK ((jwks_source = 'url') = (jwks_url IS NOT NULL)),
CONSTRAINT jwt_issuers_fetch_fields CHECK (jwks_source = 'url' OR (jwks_fetched_at IS NULL AND jwks_last_attempt_at IS NULL AND jwks_last_error IS NULL))
```
> **Amendment (backend, 2026-12-06)** — PostgreSQL regular expressions reject repetition counts
> above 255 (`RE_DUP_MAX`; the insert fails with SQLSTATE 2201B "invalid repetition count(s)"), so
> the `issuer` and `jwt_issuers_audiences_valid` CHECKs above cannot be created as written. The
> migration uses equivalent forms: `issuer ~ '^[\x21-\x7E]+$'` (the 512 limit is `varchar(512)`),
> and each audience as `[\x21-\x7E]{1,255}[\x21-\x7E]?` (1–256 characters). Request validation is
> unchanged (`^[\x21-\x7E]{1,512}$` / `{1,256}` in PHP, where the limit does not apply).
Constraints: FK `(environment_id, organization_id)` → environments; UNIQUE `(id, organization_id)`;
UNIQUE `(id, environment_id, organization_id)` (target of the routes FK).
Indexes: partial UNIQUE `(environment_id, lower(name)) WHERE deleted_at IS NULL`; partial UNIQUE
`(environment_id, issuer) WHERE deleted_at IS NULL` (byte-exact `iss`); `(environment_id, name, id)
WHERE deleted_at IS NULL`; partial `(jwks_last_attempt_at) WHERE jwks_source = 'url' AND
deleted_at IS NULL` (refresh scheduler); `(organization_id)`.
Delete: soft. 409 `resource_in_use` while non-deleted routes reference it (`details.route_ids`).
Changing `jwks_source` from `url` to `inline` requires `jwks` in the same request. From `inline` to
`url` requires `jwks_url`, and the update fetches synchronously (failure → 422 `jwks_fetch_failed`,
nothing saved).
The `url` fetcher (SSRF-08 … SSRF-11): `https` only, port 443 only, hostname must pass checks 1, 3,
6 and 7 of GATEWAY_CONTRACT §9 **without** the upstream allowlist (public unicast addresses only,
A **and** AAAA records, every address must be public), resolve once and connect to the pinned
address (`CURLOPT_RESOLVE`) with SNI/Host set to the name, certificate verification on, no
redirects (a 3xx is `redirect_not_allowed`), proxy env vars ignored (`CURLOPT_PROXY=''`), no
cookies or credentials, connect timeout 2 s, total timeout 5 s, body cap 65,536 bytes (abort when
exceeded), and the response must parse as a JSON object. The scheduler (`jwt-issuers:refresh`,
every 15 min, `withoutOverlapping`) refreshes each `url` issuer. On success with a changed digest it
updates `jwks*`, bumps `version`, and writes audit `jwt_issuer.keys_refreshed` (system actor). On an
unchanged digest it updates only `jwks_fetched_at`/`jwks_last_attempt_at` (not audited). On failure
it sets `jwks_last_attempt_at` and `jwks_last_error` and keeps the stored keys, with no audit. A
changed JWKS reaches the gateway only through the next publish (GW-JWT-10).

### 6.4 policies
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK |
| organization_id | uuid | NOT NULL, FK organizations(id) |
| environment_id | uuid | NOT NULL |
| type | varchar(16) | NOT NULL, CHECK (type IN ('rate_limit','ip','cors')) — immutable after create |
| name | varchar(120) | NOT NULL, CHECK (length(trim(name)) > 0) |
| description | text | NULL, CHECK (char_length(description) <= 1000) |
| config | jsonb | NOT NULL, CHECK (jsonb_typeof(config) = 'object') — per-type schema below, stored canonical |
| version | integer | NOT NULL DEFAULT 1, CHECK (version >= 1) |
| created_at / updated_at | timestamptz | NOT NULL |
| deleted_at | timestamptz | NULL |

Constraints: FK `(environment_id, organization_id)` → environments; UNIQUE `(id, organization_id)`;
UNIQUE `(id, environment_id, organization_id)`; UNIQUE `(id, type)` (target that pins
`route_policies.policy_type`). Indexes: partial UNIQUE `(environment_id, lower(name)) WHERE
deleted_at IS NULL`; `(environment_id, type, name, id) WHERE deleted_at IS NULL`; `(organization_id)`.
Delete: soft. 409 `resource_in_use` while attached to a non-deleted route (`details.route_ids`).
`type` cannot change (send a new policy). A trigger is not needed because the update path never
writes `type`, and `UNIQUE (id, type)` with the route_policies FK would reject a change while
attached.

Config schemas (application JSON Schema; unknown members → 422; stored with sorted keys and sorted
arrays):

| type | config | Rules |
|---|---|---|
| `rate_limit` | `{"requests": int, "window_seconds": int, "key_by": "consumer" \| "ip"}` | requests 1–100000; window_seconds 1–86400; attaching a `key_by: consumer` policy to a route with `auth = none` → 422 `rate_limit_requires_auth` |
| `ip` | `{"allow": [cidr], "deny": [cidr]}` | 0–50 each, at least one entry in total; canonical CIDRs only (422 `cidr_not_canonical`, GATEWAY_CONTRACT §13.4.9); no duplicates within a list; the same CIDR in both lists is allowed (deny wins) |
| `cors` | `{"allow_origins": [origin], "allow_methods": [method], "allow_headers": [name], "expose_headers": [name], "max_age_seconds": int \| null, "allow_credentials": bool}` | origins 1–20, each `*` or `^https?://<lower-case RFC 1123 host or canonical IPv4>(:<port 1-65535, no leading zero, not the scheme default>)?$`; `*` must be the only origin and requires `allow_credentials: false` (else 422 `cors_credentials_wildcard`); methods 1–7 from `GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS`; header names 0–20 each `^[A-Za-z0-9-]{1,64}$`, stored lower-case; max_age_seconds null or 0–86400; attaching to a route whose methods include neither `OPTIONS` nor `*` → 422 `cors_requires_options` |

### 6.5 route_policies
| Column | Type | Constraints |
|---|---|---|
| route_id | uuid | NOT NULL |
| policy_id | uuid | NOT NULL |
| policy_type | varchar(16) | NOT NULL, CHECK (policy_type IN ('rate_limit','ip','cors')) |
| organization_id | uuid | NOT NULL |
| environment_id | uuid | NOT NULL |
| created_at | timestamptz | NOT NULL |

Constraints: PK `(route_id, policy_id)`; **UNIQUE `(route_id, policy_type)`** (at most one policy of
each type per route); FK `(route_id, environment_id, organization_id)` →
`routes(id, environment_id, organization_id)` (new UNIQUE on routes, §6.7); FK
`(policy_id, environment_id, organization_id)` → `policies(id, environment_id, organization_id)`;
FK `(policy_id, policy_type)` → `policies(id, type)`. Index: `(policy_id)` (in-use check).
Rows are hard-deleted: the set is replaced whole by `PATCH /routes/{id}` with `policy_ids`, and
deleted when the route is soft-deleted (same transaction). Not audited separately: the route's
audit row has `policy_ids` in `before`/`after`.

### 6.6 services (Phase 3 addition)
| Column | Type | Constraints |
|---|---|---|
| health_check | jsonb | NULL, CHECK (health_check IS NULL OR jsonb_typeof(health_check) = 'object') |

Schema: `{"path": RoutePath (exact grammar, may end in "/"), "interval_seconds": 5–300, "timeout_ms": 100–10000, "healthy_threshold": 1–10, "unhealthy_threshold": 1–10}`,
with `timeout_ms < interval_seconds × 1000` (422 `validation_failed` on `health_check.timeout_ms`).
`null` = no active health check. Rendered as GATEWAY_CONTRACT §13.4.2.

### 6.7 routes (Phase 3 additions)
| Column | Type | Constraints |
|---|---|---|
| auth | varchar(8) | NOT NULL DEFAULT 'none', CHECK (auth IN ('none','api_key','jwt')) |
| jwt_issuer_id | uuid | NULL |
| retries | jsonb | NULL, CHECK (retries IS NULL OR jsonb_typeof(retries) = 'object') |

```sql
CONSTRAINT routes_jwt_issuer_pair CHECK ((auth = 'jwt') = (jwt_issuer_id IS NOT NULL)),
CONSTRAINT routes_retries_safe_methods CHECK (
  retries IS NULL OR methods <@ ARRAY['GET','HEAD','OPTIONS']::text[])
```
(`['*']` is not contained in that array, so `*` routes cannot have retries.)
Constraints: FK `(jwt_issuer_id, environment_id, organization_id)` →
`jwt_issuers(id, environment_id, organization_id)`; new UNIQUE `(id, environment_id,
organization_id)` (target of route_policies). Index: `(jwt_issuer_id) WHERE jwt_issuer_id IS NOT
NULL AND deleted_at IS NULL`.
Retries schema: `{"num_retries": 1–3, "per_try_timeout_ms": 100–60000}`, with `per_try_timeout_ms ≤`
the service's `request_timeout_ms`. That is checked on route write, on service update (422 on
`request_timeout_ms`, listing affected routes in `details.route_ids`), and at validate/publish.
Methods outside {GET, HEAD, OPTIONS} with retries → 422 `retries_require_safe_methods` (the CHECK is
the backstop). Existing rows get `auth = 'none'`, `jwt_issuer_id = NULL`, `retries = NULL`.

### 6.8 configuration_deployments (Phase 3 change)
`rejected_resource` CHECK becomes `rejected_resource IN ('cds','rds','jwt')` (GATEWAY_CONTRACT
§13.3). No other change.

### 6.9 Per-environment limits (Phase 3 additions to §5.10)
422 `limit_exceeded` with `details.limit` and `details.max`.

| Limit (`details.limit`) | Max |
|---|---|
| non-deleted consumers per environment (`consumers`) | 1000 |
| active (not revoked, not expired) keys per consumer (`active_keys_per_consumer`) | 10 |
| non-deleted JWT issuers per environment (`jwt_issuers`) | 20 |
| keys in a stored JWKS (`jwks_keys`) | 20 (also a CHECK) |
| non-deleted policies per environment (`policies`) | 100 |
| policies per route | 4 since Phase 6 (3 before; one per type, enforced by UNIQUE; a second of one type → 422 `policy_type_conflict`) |
| CIDRs per ip policy list (`cidrs`) | 50 allow + 50 deny |
| CORS origins per policy (`cors_origins`) | 20 |
| canonical fragment size (`fragment_bytes`) | 262,144 bytes (unchanged; JWKS count toward it) |

### 6.10 `spec` JSON (schema_version 2)
schema_version 2 is schema_version 1 plus these members (canonical; the application validates
against a JSON Schema before insert). Consumers, keys, digests and the pepper are never included.
```json
{
  "schema_version": 2,
  "environment": {"id": "<uuid>", "hostname": "dev.storefront.acme.localhost"},
  "services": [
    {"id": "<uuid>", "name": "Store API", "protocol": "http1",
     "connect_timeout_ms": 2000, "request_timeout_ms": 15000,
     "health_check": {"path": "/healthz", "interval_seconds": 10, "timeout_ms": 1000,
                      "healthy_threshold": 2, "unhealthy_threshold": 3},
     "targets": [{"host": "upstream-rest-a", "port": 8080, "weight": 50}]}
  ],
  "routes": [
    {"id": "<uuid>", "name": "items", "service_id": "<uuid>", "methods": ["GET", "POST"],
     "path_match": "prefix", "path": "/v1/items", "priority": 0, "prefix_rewrite": null,
     "auth": "api_key", "jwt_issuer_id": null, "policy_ids": ["<uuid>"], "retries": null}
  ],
  "jwt_issuers": [
    {"id": "<uuid>", "name": "Store IdP", "issuer": "https://idp.example.com/",
     "audiences": ["storefront-api"], "algorithms": ["RS256"], "clock_skew_seconds": 60,
     "jwks": {"keys": [{"alg": "RS256", "e": "AQAB", "kid": "k1", "kty": "RSA", "n": "…", "use": "sig"}]},
     "jwks_digest": "<64 hex>"}
  ],
  "policies": [
    {"id": "<uuid>", "name": "100 per minute", "type": "rate_limit",
     "config": {"key_by": "consumer", "requests": 100, "window_seconds": 60}}
  ]
}
```
- `services[].health_check` and `routes[].retries` are objects or `null`. `routes[].policy_ids` is
  sorted. `jwt_issuers` and `policies` contain only the items **referenced** by a route in the spec,
  sorted by `id`. They are always present (possibly empty).
- `jwks_source`/`jwks_url`/fetch metadata are not in the spec: only the keys in force matter for
  rendering. An issuer's JWKS change, or a policy config change, makes the draft spec differ and
  shows up in validate's diff (`jwt_issuers.changed`, `policies.changed`).
- **Upgrade from schema_version 1** (rollback of an old version, renderer upgrade): add
  `health_check: null` to services; `auth: "none"`, `jwt_issuer_id: null`, `policy_ids: []`,
  `retries: null` to routes; `jwt_issuers: []`, `policies: []`. Then validate and render with the
  current renderer (GATEWAY_CONTRACT §13.12).
- Names are in the spec for history and diffs only. They never reach `fragment`, so a rename-only
  publish is still 409 `no_changes`.
- Validation at validate/publish/rollback (problems in `ConfigurationProblem`): references
  (`jwt_issuer_id`, `policy_ids` exist in the spec and in the same environment), the
  `rate_limit_requires_auth`, `cors_requires_options` and `retries_require_safe_methods` rules,
  `per_try_timeout_ms ≤ request_timeout_ms`, `jwks_no_usable_keys` after algorithm filtering
  (GATEWAY_CONTRACT §13.4.6), plus every Phase 2 rule.

### 6.11 Audit actions (Phase 3)
Written in the same transaction as the change; `resource_type` in parentheses. `before`/`after`
never contain the raw key, the digest, the pepper or private JWK members. Issuer audit rows hold
`jwks_digest` and `jwks_key_count`, not the keys.
- user actor: `consumer.created|updated|deleted` (consumer); `api_key.created` (api_key; `after` =
  `{consumer_id, prefix, name, expires_at}`), `api_key.rotated` (api_key = the **new** key; `after`
  adds `rotated_from_key_id` and `old_key_expires_at`, or `old_key_revoked: true`),
  `api_key.revoked` (api_key; `after` = `{prefix, revoked_reason}`; also written per key on consumer
  delete with reason `consumer_deleted`; not written again for an already-revoked key);
  `jwt_issuer.created|updated|deleted` (jwt_issuer); `jwt_issuer.keys_refreshed` (manual
  refresh-keys that changed the digest); `policy.created|updated|deleted` (policy). Route and service
  audit rows (Phase 2 actions) now include the new fields (`auth`, `jwt_issuer_id`, `policy_ids`,
  `retries`, `health_check`).
- system actor: `jwt_issuer.keys_refreshed` (scheduled refresh that changed the digest);
  `configuration.published` for the renderer upgrade (GATEWAY_CONTRACT §13.12).
- Not audited: Redis sync and resync, failed or unchanged JWKS refreshes, policy-service decisions.

## 7. Phase 4 tables (exact)

Conventions are those of §3, §5 and §6 (raw-SQL migrations, named CHECK constraints, `timestamptz(6)`),
with the exceptions stated per table. The backend migration owner creates everything in
`2026_12_xx_000500_create_telemetry_tables.php` (tables, indexes, the `gateway_nodes` columns and the
audit index). Mechanics: [GATEWAY_CONTRACT.md](GATEWAY_CONTRACT.md) §14 and
[ADR-0017](adr/0017-phase4-telemetry-audit-import.md).

Decisions:
- **Writers.** `request_logs`, `metric_aggregates` and `telemetry_ingestion_stats` are written only
  by the telemetry receiver (Postgres role `apishield_telemetry`, GATEWAY_CONTRACT §14.9), in one
  transaction per batch. Laravel (`apishield_app`) only reads them and deletes them by retention
  (§7.6). Laravel never inserts into them, and no seeder or fixture outside tests does either
  (FR-20, DEMO-03).
- **No foreign keys** on `request_logs` and `metric_aggregates` (ADR-0017 §24): high-volume,
  insert-only, retention-deleted; the ids come from the receiver's lookup on `routes`, whose rows
  are never hard-deleted. This is a documented exception to the §2 composite-FK rule. Tenant
  scoping still leads every index with `environment_id` and every API query filters on it.
- **Unmatched traffic is not stored** (ADR-0017 §16). `environment_id`, `organization_id` and
  `route_id` are `NOT NULL`.
- **No partitioning** (ADR-0017 §23).
- **`openapi_imports` is not created.** Import is stateless with a digest (ADR-0017 §33); §4's
  planned entity is withdrawn.
- **IDs.** `request_logs.id` defaults to Postgres 18's built-in `uuidv7()`, so `COPY` omits the
  column. That is the only table whose id is generated by the database.

### 7.1 request_logs
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK, DEFAULT `uuidv7()` |
| organization_id | uuid | NOT NULL (from `routes.organization_id`) |
| environment_id | uuid | NOT NULL (from `routes.environment_id`) |
| route_id | uuid | NOT NULL (from Envoy `route_name` `rt_<hex>`) |
| service_id | uuid | NULL (from Envoy `upstream_cluster` `svc_<hex>`; NULL when no cluster was selected, e.g. a denial before the router) |
| consumer_id | uuid | NULL (ext_authz dynamic metadata `consumer_id`; api_key routes after a successful check) |
| jwt_sub | varchar(256) | NULL (jwt_authn verified payload `sub`, truncated to 256 characters) |
| occurred_at | timestamptz(6) | NOT NULL (Envoy `start_time`) |
| ingested_at | timestamptz(6) | NOT NULL DEFAULT `now()` |
| request_id | uuid | NOT NULL (gateway `x-request-id`) |
| method | varchar(8) | NOT NULL, CHECK `request_logs_method_valid`: `method IN ('GET','HEAD','POST','PUT','DELETE','CONNECT','OPTIONS','TRACE','PATCH','OTHER')` |
| path | text | NOT NULL, CHECK `request_logs_path_length`: `char_length(path) BETWEEN 1 AND 1024`. Query string removed. Stored verbatim otherwise (it is data; the UI renders it as text) |
| path_truncated | boolean | NOT NULL DEFAULT false |
| has_query | boolean | NOT NULL |
| status | smallint | NOT NULL, CHECK `request_logs_status_range`: `status = 0 OR status BETWEEN 100 AND 599` (0 = no response sent) |
| status_class | smallint | NOT NULL, CHECK `request_logs_status_class`: `status_class = CASE WHEN status = 0 THEN 0 ELSE status / 100 END` |
| duration_us | integer | NOT NULL, CHECK (duration_us >= 0) (Envoy `duration`, saturated at 2,147,483,647) |
| request_bytes | bigint | NOT NULL, CHECK (request_bytes >= 0) (`request_body_bytes`) |
| response_bytes | bigint | NOT NULL, CHECK (response_bytes >= 0) (`response_body_bytes`) |
| upstream_attempts | smallint | NULL, CHECK (upstream_attempts BETWEEN 0 AND 100) (`upstream_request_attempt_count`; NULL if never attempted) |
| response_flags | varchar(128) | NOT NULL DEFAULT '', CHECK `request_logs_flags_format`: `response_flags ~ '^([A-Z]{2,5}(,[A-Z]{2,5})*)?$'` (Envoy short codes, sorted, comma-joined; GATEWAY_CONTRACT §14.6) |
| response_code_details | varchar(128) | NULL, CHECK `request_logs_details_format`: `response_code_details ~ '^[A-Za-z0-9_.{}\[\]:,-]{1,128}$'` |
| user_agent | varchar(256) | NULL (truncated) |
| request_content_type | varchar(128) | NULL (truncated) |
| response_content_type | varchar(128) | NULL (truncated) |

Indexes:
- `request_logs_env_time_idx` `(environment_id, occurred_at DESC, id DESC)` (default list and cursor);
- `request_logs_env_route_time_idx` `(environment_id, route_id, occurred_at DESC, id DESC)`;
- `request_logs_env_request_id_idx` `(environment_id, request_id)`;
- `request_logs_env_consumer_time_idx` `(environment_id, consumer_id, occurred_at DESC) WHERE consumer_id IS NOT NULL`;
- `request_logs_time_idx` `(occurred_at)` (retention).

Never stored, by construction: request or response bodies, any header value other than the three
listed columns, query strings or parameter names, client IP addresses, `referer`,
`x-forwarded-for`, `authority`, JWT claims other than `sub`, API keys or key prefixes.

### 7.2 metric_aggregates
| Column | Type | Constraints |
|---|---|---|
| organization_id | uuid | NOT NULL |
| environment_id | uuid | NOT NULL |
| route_id | uuid | NOT NULL |
| bucket_start | timestamptz(0) | NOT NULL (UTC minute: `occurred_at` truncated to the minute by the receiver) |
| status_class | smallint | NOT NULL, CHECK (status_class BETWEEN 0 AND 5) |
| boundary_set | smallint | NOT NULL DEFAULT 1, CHECK `metric_aggregates_boundary_set`: `boundary_set = 1` (a new set is a new CHECK value and a new ADR) |
| request_count | bigint | NOT NULL, CHECK (request_count > 0) |
| duration_sum_us | bigint | NOT NULL, CHECK (duration_sum_us >= 0) |
| bucket_counts | bigint[] | NOT NULL, CHECK `metric_aggregates_buckets_shape`: `array_ndims(bucket_counts) = 1 AND cardinality(bucket_counts) = 25 AND array_position(bucket_counts, NULL) IS NULL AND 0 <= ALL(bucket_counts)` |
| updated_at | timestamptz(6) | NOT NULL DEFAULT now() |

Primary key: `(environment_id, route_id, bucket_start, status_class, boundary_set)` (also the
`ON CONFLICT` target). Indexes: `metric_aggregates_env_time_idx` `(environment_id, bucket_start)`;
`metric_aggregates_time_idx` `(bucket_start)` (retention).
Invariant (enforced by the receiver, asserted by TEL-19, not expressible as a CHECK): the sum of
`bucket_counts` equals `request_count`, and for every (environment, route, minute, class) the
`request_count` equals the number of `request_logs` rows with the same key and `bucket_start =
date_bin('1 minute', occurred_at, TIMESTAMPTZ '2000-01-01 00:00:00+00')`, until retention removes logs.

Upsert (one statement per batch, keys unique within the statement; the receiver pre-aggregates):
```sql
INSERT INTO metric_aggregates AS m (organization_id, environment_id, route_id, bucket_start,
  status_class, boundary_set, request_count, duration_sum_us, bucket_counts)
VALUES (...), (...)
ON CONFLICT (environment_id, route_id, bucket_start, status_class, boundary_set) DO UPDATE SET
  request_count   = m.request_count + EXCLUDED.request_count,
  duration_sum_us = m.duration_sum_us + EXCLUDED.duration_sum_us,
  bucket_counts   = ARRAY(SELECT a.c + b.c
                          FROM unnest(m.bucket_counts) WITH ORDINALITY AS a(c, i)
                          JOIN unnest(EXCLUDED.bucket_counts) WITH ORDINALITY AS b(c, i) USING (i)
                          ORDER BY i),
  updated_at      = now();
```

### 7.3 Bucket boundary set 1 (shared constant; Go and PHP)
Upper bounds in microseconds (inclusive), 24 values; bucket 24 is the overflow bucket:

| Index | 0 | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 | 11 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Upper (µs) | 250 | 500 | 1,000 | 2,000 | 3,000 | 5,000 | 7,500 | 10,000 | 15,000 | 20,000 | 30,000 | 50,000 |

| Index | 12 | 13 | 14 | 15 | 16 | 17 | 18 | 19 | 20 | 21 | 22 | 23 | 24 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Upper (µs) | 75,000 | 100,000 | 150,000 | 200,000 | 300,000 | 500,000 | 750,000 | 1,000,000 | 2,000,000 | 5,000,000 | 10,000,000 | 30,000,000 | +∞ |

- Bucket index of a duration `d` (µs, ≥ 0): the smallest `i` with `d ≤ upper[i]`, else 24. Bucket 0
  covers `[0, 250]`, bucket `i > 0` covers `(upper[i-1], upper[i]]`.
- Shared test vector (TEL-17, TEL-18; identical results in Go and PHP):
  `0→0, 250→0, 251→1, 999→2, 1000→2, 1001→3, 7500→6, 30000000→23, 30000001→24, 2147483647→24`.
- **Percentiles** (computed by Laravel at query time over the summed `bucket_counts` of the rows in
  the series and time range): `N = Σ counts`. If `N < 100` the value is `null` with reason
  `insufficient_samples` (ADR-0017 §26). Otherwise for `q ∈ {0.50, 0.95, 0.99}`:
  `r = ceil(q × N)`; `k` = the first bucket whose cumulative count `C_k ≥ r`;
  `lower = (k = 0 ? 0 : upper[k-1])`; if `k = 24` the value is `lower` and `upper_ms` is `null`;
  else `value = lower + (upper[k] − lower) × (r − C_{k−1}) / count_k` (with `C_{−1} = 0`).
  `value_ms = round(value) / 1000` (µs rounded half-up, so three decimals in ms).
  Vector: 100 observations, all in bucket 2 → p50 `0.750`, p95 `0.975`, p99 `0.995`, each with
  `lower_ms 0.5`, `upper_ms 1`. 99 observations → all three `null`, `insufficient_samples`.

### 7.4 telemetry_ingestion_stats (global, not tenant-owned)
| Column | Type | Constraints |
|---|---|---|
| bucket_start | timestamptz(0) | PK (UTC minute of the receiver's write, not of the entries) |
| entries_received | bigint | NOT NULL DEFAULT 0 |
| entries_written | bigint | NOT NULL DEFAULT 0 |
| entries_unattributed | bigint | NOT NULL DEFAULT 0 (no route, malformed route name, unknown route id) |
| entries_invalid | bigint | NOT NULL DEFAULT 0 (entry fails §14.6 validation: no `start_time`, bad `request_id`, …) |
| entries_dropped_queue_full | bigint | NOT NULL DEFAULT 0 |
| entries_dropped_db_error | bigint | NOT NULL DEFAULT 0 (batch failed before COMMIT after all retries) |
| entries_commit_unknown | bigint | NOT NULL DEFAULT 0 (COMMIT failed; may or may not be stored; never retried) |
| messages_rejected | bigint | NOT NULL DEFAULT 0 (unparseable stream message, missing or wrong identifier) |
| batches_written | bigint | NOT NULL DEFAULT 0 |
| batches_failed | bigint | NOT NULL DEFAULT 0 |
| last_write_at | timestamptz(6) | NOT NULL |

CHECK `telemetry_ingestion_stats_non_negative`: every counter `>= 0`. Index:
`telemetry_ingestion_stats_last_write_idx` `(last_write_at DESC)`.
Upsert-add on `bucket_start` (same pattern as §7.2), `last_write_at = GREATEST(old, new)`. Counters
that accrue while the database is unreachable are kept in memory and added in the next successful
transaction. The receiver writes a row at least every 30 s even with no traffic (heartbeat), so
`max(last_write_at)` is its liveness signal. Exposed to tenants only as the derived
`TelemetryStatus` (API.md §15.4), never as counts.

### 7.5 Additions to existing tables
- **gateway_nodes** (§5.7), written by the heartbeat job (GATEWAY_CONTRACT §14.8):

  | Column | Type | Constraints |
  |---|---|---|
  | als_logs_dropped | bigint | NULL (last `access_logs.grpc_access_log.logs_dropped`, cumulative since Envoy start) |
  | als_flush_failed | bigint | NULL (last `access_logs.grpc_access_log.grpc_entries_flush_failed`) |
  | als_last_loss_at | timestamptz | NULL (set to the observation time when either counter is higher than the previous observation; a lower value means Envoy restarted and only resets the baseline) |

  Only `als_last_loss_at` is exposed (`GatewayNodeStatus.access_log.last_loss_at`).
- **audit_logs** (§3): new index `audit_logs_org_action_time_idx` `(organization_id, action,
  occurred_at DESC, id DESC)` for the action filter. No column change; the table stays append-only.
- **routes** (§5.3, §6.7): no column change. Routes created by an OpenAPI import are ordinary
  routes (`auth = 'none'`, `priority = 0`, no policies, no retries).
- **services**: no change. `protocol` stays `'http1'`; GraphQL and webhook upstreams are HTTP
  services (ADR-0017 §31).

### 7.6 Retention (Laravel command `telemetry:prune`, scheduled hourly at minute 17, `withoutOverlapping`)
| Table | Setting (env, range) | Default | Predicate |
|---|---|---|---|
| request_logs | `APISHIELD_REQUEST_LOG_RETENTION_DAYS` (1–90) | 7 | `occurred_at < now() - N days` |
| metric_aggregates | `APISHIELD_METRIC_RETENTION_DAYS` (1–400, must be ≥ the log setting; otherwise the app refuses to boot) | 30 | `bucket_start < now() - M days` |
| telemetry_ingestion_stats | same as metric_aggregates | 30 | `bucket_start < now() - M days` |

Each table is pruned in batches of 5,000 rows:
`DELETE FROM request_logs WHERE id IN (SELECT id FROM request_logs WHERE occurred_at < $1 ORDER BY occurred_at LIMIT 5000)`
(for the two keyless-id tables, `ctid IN (SELECT ctid … LIMIT 5000)`), at most 200 batches per table
per run, each batch its own transaction. The command logs the rows deleted per table and is not
audited (system maintenance, like heartbeats). It runs as `apishield_app`, which has `DELETE` on
these tables through the Phase 1 default privileges.

### 7.7 Audit actions (Phase 4)
Written in the same transaction as the change; `resource_type` in parentheses.
- user actor: `openapi_import.applied` (environment; `after` = `{document_sha256, openapi_version,
  title (≤ 200 chars), path_prefix, service_id, route_ids (sorted)}`), plus one `route.created`
  (route) per created route whose `after` adds `source: "openapi_import"` and `document_sha256`.
  An apply that creates N routes writes N + 1 rows (AUD-01 counts them so).
- Not audited: request-log, metric and audit reads, import previews (no side effects), retention
  deletes, telemetry ingestion, heartbeats.

## 8. Phase 6 module 1 tables (exact; webhook signatures, ADR-0019)

### 8.1 Changes to policies and route_policies
- `policies.type` and `route_policies.policy_type` widen from `varchar(16)` to `varchar(32)`
  (`webhook_signature` is 17 characters). Both CHECK constraints become
  `IN ('rate_limit','ip','cors','webhook_signature')`. One migration, reversible only while no
  `webhook_signature` row exists (the down migration refuses otherwise).
- New config schema (§6.4 table, same storage rules):

| type | config | Rules |
|---|---|---|
| `webhook_signature` | `{"provider": "github" \| "stripe" \| "slack" \| "standard_webhooks", "tolerance_seconds": int \| null, "max_body_bytes": int}` | `tolerance_seconds` null for `github`, 30–3600 otherwise; `max_body_bytes` 1024–4194304; `provider` cannot change on update (422 `validation_failed` on `config.provider`); attachable to any route (any `auth`, any methods); at most one per route (`policy_type_conflict`) |

- Deleting a `webhook_signature` policy (only possible when detached) revokes its active secrets in the
  same transaction (`revoked_reason = 'policy_deleted'`, one `webhook_secret.revoked` audit row each)
  and deletes the Redis record after commit.
- API resource: `active_secret_count` (0–2) is added to `webhook_signature` policies only.

### 8.2 webhook_secrets
| Column | Type | Constraints |
|---|---|---|
| id | uuid | PK (UUIDv7) |
| organization_id | uuid | NOT NULL, FK organizations(id) |
| environment_id | uuid | NOT NULL |
| policy_id | uuid | NOT NULL |
| ciphertext | text | NOT NULL — Laravel `encrypted` cast (APP_KEY); never selected into API resources, audit rows or logs |
| fingerprint | char(8) | NOT NULL, CHECK (fingerprint ~ '^[0-9a-f]{8}$') — first 8 hex of HMAC-SHA256(key = APISHIELD_WEBHOOK_SECRET_KEY bytes, message = `fingerprint:` ‖ secret) |
| source | varchar(16) | NOT NULL, CHECK (source IN ('generated','provided')) |
| expires_at | timestamptz | NULL |
| revoked_at | timestamptz | NULL |
| revoked_reason | varchar(16) | NULL, CHECK (revoked_reason IN ('user','rotated','policy_deleted')), CHECK ((revoked_at IS NULL) = (revoked_reason IS NULL)) |
| created_by | uuid | NULL, FK users(id) ON DELETE SET NULL |
| created_at / updated_at | timestamptz | NOT NULL |

Constraints: FK `(policy_id, environment_id, organization_id)` → `policies(id, environment_id,
organization_id)`; FK `(environment_id, organization_id)` → environments. Indexes:
`(policy_id, created_at DESC, id DESC)` (list sort); `(environment_id)` (resync);
`(organization_id)`. Rows are never deleted (history); revocation is final. A `BEFORE DELETE` trigger
raises, as on `api_keys`.

Derived status: `revoked` if `revoked_at` is set, else `expired` if `expires_at ≤ now()`, else `active`.
Active means usable at the gateway. Invariants (application, under the §6 per-environment advisory lock
plus `SELECT … FOR UPDATE` of the policy row): at most **one** active secret with `expires_at IS NULL`
(the current one) and at most **two** active secrets per policy.

Rotation (`POST /policies/{id}/webhook-secrets`): insert the new secret (current); the previous current
secret gets `expires_at = previous_expires_at` or is revoked with `revoked_reason = 'rotated'`; if that
would leave 3 active secrets → 422 `limit_exceeded` (`details.limit = webhook_secrets`, `max = 2`), and
nothing is written.

### 8.3 Audit actions (Phase 6 module 1)
| Action | Resource | `after` (redacted) |
|---|---|---|
| `webhook_secret.created` | webhook_secret | `{id, policy_id, fingerprint, source, expires_at, previous_secret_id, previous_expires_at}` — the last two name the previous current secret when this rotation kept it valid for a grace period, else null |
| `webhook_secret.revoked` | webhook_secret | `{id, policy_id, fingerprint, revoked_reason}` |

`policy.created/updated/deleted` cover the policy itself as before. Never in any audit row: the secret,
its ciphertext, the generated value, the Redis record.

### 8.4 Limits
`webhook_secrets`: 2 active per policy. Policies keep the existing limit of 100 per environment (all
types together).
