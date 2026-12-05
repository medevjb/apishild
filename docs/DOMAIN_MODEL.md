# APIShield domain model

Status: Phase 1 and Phase 2 tables are specified exactly (§3, §5). Later tables are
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
  policies ||--o| rate_limit_rules : "P3"
  policies ||--o{ ip_rules : "P3"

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
    routes, consumers, policies — they are referenced by history (audit, logs, config versions).
    Unique indexes on soft-deletable tables are partial: `WHERE deleted_at IS NULL`.
  - Hard delete: memberships (the removal is recorded in `audit_logs`), upstream_targets
    (replaced as a set on service update), expired idempotency_keys, route_policies, ip_rules.
  - Never deleted in V1: users, organizations, audit_logs, configuration_versions.
  - Retention delete only: request_logs, metric_aggregates (scheduled job, bounded retention).
- **Append-only / immutable:**
  - `audit_logs`: no UPDATE/DELETE/TRUNCATE — app guard + Postgres trigger (Phase 1).
  - `configuration_versions`: fully append-only (no UPDATE/DELETE/TRUNCATE) — trigger (Phase 2, §5.4).
  - `configuration_deployments`: state transitions and identity columns guarded by trigger (§5.6).
  - `request_logs`: insert-only from ingestion; deleted only by retention.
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
| consumers | 3 | API consumer per environment; soft delete |
| api_keys | 3 | prefix (UNIQUE per environment), HMAC digest, pepper_version, expires_at, revoked_at; never raw key (ADR-0010) |
| jwt_issuers | 3 | issuer, audiences, allowed algorithms, JWKS URL (SSRF-validated) |
| policies | 3 | Typed policy (rate_limit, ip, cors, jwt, api_key) with JSONB config + schema check |
| route_policies | 3 | Attachment of policy to route with explicit precedence |
| rate_limit_rules | 3 | requests/window, key scope (consumer / trusted client IP) — exact shape after ADR-0007 spike |
| ip_rules | 3 | CIDR allow/deny entries, precedence |
| request_logs | 4 | Time, request_id, org/environment/route, status, duration, bytes, safe error metadata; no bodies; indexed `(environment_id, occurred_at DESC)`; bounded retention, partitioning evaluated |
| metric_aggregates | 4 | Fixed histogram bucket counts per (environment, route, time bucket, status class) + boundary-set version (ADR-0011) |
| openapi_imports | 4 | Uploaded document metadata, size-limited, preview result |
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
