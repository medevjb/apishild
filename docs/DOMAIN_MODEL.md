# APIShield domain model

Status: Phase 0 contract. Phase 1 tables are specified exactly; later tables are entity-level
and get exact columns at the start of the phase that introduces them. Source: PRD §6 and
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

  environments ||--o{ environment_hostnames : "owns (P2)"
  environments ||--o{ services : "P2"
  services ||--o{ upstream_targets : "P2"
  environments ||--o{ routes : "P2"
  services ||--o{ routes : "targets"
  routes ||--o{ route_methods : "P2"
  environments ||--o{ configuration_versions : "P2"
  environments ||--o{ configuration_deployments : "P2"
  configuration_versions ||--o{ configuration_deployments : "desired/applied"
  gateway_nodes ||--o{ configuration_deployments : "observed by (P2)"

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
  that have no meaning alone (memberships on user deletion, route_methods). Never `SET NULL`
  on tables with append-only triggers.
- **Deletes:**
  - Soft delete (`deleted_at timestamptz NULL`): projects, environments, and later services,
    routes, consumers, policies — they are referenced by history (audit, logs, config versions).
    Unique indexes on soft-deletable tables are partial: `WHERE deleted_at IS NULL`.
  - Hard delete: memberships (the removal is recorded in `audit_logs`), route_methods,
    route_policies, ip_rules.
  - Never deleted in V1: users, organizations, audit_logs, configuration_versions.
  - Retention delete only: request_logs, metric_aggregates (scheduled job, bounded retention).
- **Append-only / immutable:**
  - `audit_logs`: no UPDATE/DELETE/TRUNCATE — app guard + Postgres trigger (Phase 1).
  - `configuration_versions`: snapshot, digest and parent fields immutable — trigger (Phase 2).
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
| environment_hostnames | 2 | Hostnames owned by an environment; UNIQUE `lower(hostname)` globally (ADR-0009) |
| services | 2 | Upstream service: protocol, timeouts; unique name per environment; soft delete |
| upstream_targets | 2 | Host/port/weight per service; destination validated against SSRF allowlist (PRD §10) |
| routes | 2 | Host/path match, priority, strip/rewrite prefix, target service; deterministic collision check per environment |
| route_methods | 2 | HTTP methods per route (join rows, CASCADE) |
| configuration_versions | 2 | Immutable snapshot (JSONB canonical render), `sha256` digest, `parent_version_id` for rollback lineage; immutability trigger |
| configuration_deployments | 2 | Desired vs applied state machine `queued → validating → publishing → applied | failed`, error, composition digest, timestamps |
| gateway_nodes | 2 | Envoy node identity, last heartbeat, observed applied version; stale vs healthy distinguished (FR-17) |
| idempotency_keys | 2 | (user, environment, endpoint, key) UNIQUE, request hash, stored response, expires_at |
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
