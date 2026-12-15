# APIShield management API conventions

Status: Phase 4 contract. Exact Phase 1, 2, 3 and 4 operations are in [`openapi.yaml`](openapi.yaml) (0.4.0)
(OpenAPI 3.1), which wins over this document if they disagree. The backend↔Envoy contract is
[`GATEWAY_CONTRACT.md`](GATEWAY_CONTRACT.md). Endpoints for later phases are
listed here as **planned** only; their exact contract is defined at the start of their phase.

Related ADRs: [0005 IDs/time](adr/0005-identifiers-and-time.md),
[0006 auth](adr/0006-dashboard-auth-sanctum-spa.md), [0012 audit](adr/0012-audit-logging.md).

## 1. Base URL, versioning, format
- Browser base: `http://localhost:3000` (Next.js rewrites `/api/*` and `/sanctum/*` to Laravel).
  Tests/curl may use `http://127.0.0.1:8000` directly.
- All JSON endpoints live under `/api/v1`. A breaking change means `/api/v2`; additive changes
  (new optional fields, new endpoints, new enum values documented as extensible) stay in v1.
- Request and response bodies are `application/json; charset=utf-8`. Clients send
  `Accept: application/json`; the API returns JSON for every error, never an HTML page or a
  redirect.
- Single resources: `{"data": {...}}`. Collections: `{"data": [...], "meta": {...}}`.
- Field names are `snake_case`. IDs are UUIDv7 strings. Timestamps are RFC 3339 UTC with `Z`.
- Unknown request fields are ignored; read-only fields (`id`, `version`, timestamps,
  `organization_id`) are never taken from the body.

## 2. Authentication and CSRF
- Sanctum SPA session cookie. First call `GET /sanctum/csrf-cookie` (204, sets `XSRF-TOKEN`).
- Every `POST`/`PATCH`/`PUT`/`DELETE` must send `X-XSRF-TOKEN: <decoded XSRF-TOKEN cookie>`.
- No public signup. No bearer tokens for the dashboard.

## 3. Tenant scoping rule
- The tenant (organization) is **always derived from the authenticated user's membership** of
  the organization that owns the addressed resource. It is never read from a request body,
  query string or custom header.
- Nested routes (`/organizations/{organization}/projects`) resolve the organization from the
  path, then require a membership. Shallow routes (`/projects/{project}`) load the resource,
  then require a membership in its `organization_id`.
- All queries are scoped by organization in the repository/query layer, not only in policies.
- `organization_id` / `project_id` in a create body are ignored; the parent comes from the path.

## 4. Status codes

| Code | Use |
|---|---|
| 200 | Successful read or update with body |
| 201 | Created; `Location` header points to the new resource |
| 202 | Accepted for async processing (publish, rollback) — body is the operation resource |
| 204 | Success without body (logout, delete, csrf-cookie) |
| 400 | Malformed request the validator cannot interpret (invalid JSON, missing/invalid `Idempotency-Key` where required) |
| 401 | Not authenticated (no/expired session). Code `unauthenticated` |
| 403 | Authenticated **member** of the owning organization, but role does not permit the action. Code `forbidden` |
| 404 | Resource does not exist **or** belongs to an organization the user is not a member of. Code `not_found` |
| 409 | Request conflicts with current state: stale `version`, last-owner rule, non-empty parent, idempotency key in flight, duplicate slug under a race |
| 419 | CSRF token missing/mismatched (Laravel's status). Code `csrf_token_mismatch`. Client refetches `/sanctum/csrf-cookie` and retries once |
| 422 | Validation failed (field errors) or semantic rule failed on input. Includes `invalid_credentials` on login |
| 429 | Throttled. Always includes `Retry-After` (seconds) |

**Throttles (Phase 5).** All are per user unless stated; every 429 carries `Retry-After`.

| Budget | Limit | Applies to |
|---|---|---|
| `api` | 300 / min (`API_RATE_LIMIT_PER_MINUTE`); per client IP when not signed in | every `/api/v1` request |
| `configurations` | 30 / min | validate, publish, rollback; JWT issuer create, update and refresh (outbound JWKS fetch; the 429 comes before any DNS lookup) |
| `api-keys` | 60 / min | API key create and rotate |
| `openapi-imports` | 10 / min | OpenAPI import preview + apply |
| `login` | 30 / min per client IP | `POST /auth/login` |
| login failures | 5 / 60 s per (email, client IP) **and** 10 / 900 s per email | `POST /auth/login`. Every attempt counts before the password check; a successful login clears both counters. The per-email bucket ignores the client IP, so a forged `X-Forwarded-For` cannot reset it (AUTH-10). Only the dashboard container is a trusted proxy |
| 5xx | Server error; envelope with `code: "server_error"`, no internals |

**Cross-tenant rule (anti-enumeration):** if the user is not a member of the organization that
owns the resource, the API returns **404**, identical in body shape and timing class to a
non-existent ID. 403 is only returned when membership exists and the role is insufficient.

**Login failures** return 422 `invalid_credentials` (not 401) with one generic message for
unknown email and wrong password, so the dashboard's global 401 handler (redirect to login) is
not triggered by a failed attempt and accounts cannot be enumerated.

## 5. Error envelope
Every non-2xx response:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "The given data was invalid.",
    "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11",
    "fields": {
      "slug": ["The slug has already been taken."],
      "name": ["The name field is required."]
    },
    "details": {}
  }
}
```

- `code` (string, required): stable machine code, `snake_case`. Clients branch on `code`, not
  `message`. Initial codes: `unauthenticated`, `forbidden`, `not_found`, `csrf_token_mismatch`,
  `validation_failed`, `invalid_credentials`, `stale_version`, `last_owner`,
  `resource_not_empty`, `conflict`, `idempotency_key_required`, `idempotency_key_in_flight`,
  `idempotency_key_reused`, `rate_limited`, `server_error`. Added in Phase 1 implementation:
  `bad_request` (400, malformed JSON), `method_not_allowed` (405), `payload_too_large` (413),
  `unsupported_media_type` (415), `service_unavailable` (503). Added in Phase 2 (§13):
  `route_conflict`, `destination_not_allowed`, `no_changes`, `configuration_invalid`,
  `limit_exceeded`, `resource_in_use`, `environment_published`. Added in Phase 3 (§14):
  `key_not_active`, `key_already_rotated`, `retries_require_safe_methods`,
  `rate_limit_requires_auth`, `cors_requires_options`, `policy_type_conflict`,
  `cidr_not_canonical`, `cors_credentials_wildcard`, `jwks_fetch_failed`, `jwks_invalid`,
  `jwks_source_inline`. Added in Phase 4 (§15): `invalid_time_range`, `too_many_points`,
  `document_too_large`, `yaml_alias_not_allowed`, `yaml_tag_not_allowed`, `document_too_deep`,
  `too_many_operations`, `external_ref_not_allowed`, `invalid_openapi`, `document_digest_mismatch`.
- `message` (string, required): human-readable, safe to display, never contains secrets, SQL,
  stack traces or other tenants' data.
- `request_id` (string, required): same value as the `X-Request-Id` response header.
- `fields` (object, optional; present for 422 validation): field path (dot notation for nested,
  e.g. `targets.0.port`) → array of messages.
- `details` (object, optional): code-specific data, e.g. `{"current_version": 7}` for
  `stale_version`.

## 6. Request IDs
- The API accepts an inbound `X-Request-Id` only if it matches `^[A-Za-z0-9._-]{8,64}$`;
  otherwise (or if absent) it generates a UUIDv7.
- The value is returned as `X-Request-Id` on every response, put in `error.request_id`, written
  to application logs and to `audit_logs.request_id`.
- Gateway (data-plane) request IDs: Envoy generates `x-request-id` for every request and replaces any client value (`preserve_external_request_id: false`, GATEWAY_CONTRACT §3).

## 7. Pagination, sorting, filters
- **Cursor pagination** on every collection: `?limit=` (default 25, min 1, max 100; values
  outside the range → 422) and `?cursor=` (opaque string from a previous response).
- Response `meta`: `{"limit": 25, "next_cursor": "…" | null, "prev_cursor": "…" | null}`.
  No total counts (expensive on large tables such as request logs).
- `?sort=` takes one allow-listed field, `-` prefix for descending (e.g. `sort=-created_at`).
  Every sort has the resource `id` appended as a tie-breaker, so ordering is total and stable.
  Default sort per resource is documented in `openapi.yaml`.
- A cursor is bound to its sort and filters; changing them with an old cursor → 422.
- Filters are explicit, allow-listed query parameters (e.g. `q` for case-insensitive search on
  name/slug, max 100 chars; `role` for memberships). Unknown filter params → ignored.
  Later time-series/log endpoints add `from`/`to` (RFC 3339, bounded range).

Why cursors: stable under concurrent inserts, O(limit) on large append-heavy tables
(request_logs, audit_logs), supported natively by Laravel `cursorPaginate()`.

## 8. Optimistic concurrency
- Mutable resources carry an integer `version` (starts at 1, +1 on every successful update).
- `PATCH` bodies **must** include the `version` the client last read. If it differs from the
  stored value → 409 `stale_version` with `details.current_version`. Missing → 422.
- Implemented as `UPDATE … WHERE id = ? AND version = ?` and checking the affected row count.
- Why a body field, not `If-Match`/ETag: it is visible and typed in the OpenAPI schema (and in
  generated client types), works naturally with form state in TanStack Query, needs no header
  plumbing through the Next.js rewrite, and keeps the status-code set to the PRD's 409 rather
  than introducing 412/428.
- `DELETE` does not require a version in V1.

## 9. Idempotency (publish, rollback)
- `POST /environments/{id}/configurations/publish` and `POST /environments/{id}/configurations/rollback` require
  `Idempotency-Key` (1–128 chars, `^[A-Za-z0-9_-]+$`; clients use a UUID). Missing/invalid → 400
  `idempotency_key_required`.
- Scope: (user, environment, endpoint, key). Stored with a SHA-256 of the canonical request body
  (an absent body hashes as `{}`) and the resulting response, retained 24 hours
  (`idempotency_keys`, DOMAIN_MODEL §5.9). Responses with status < 500 are stored and replayed,
  including 409 `no_changes` and 422. A 5xx releases the key.
- Same key + same body → the original status and body are replayed (same operation id).
  Same key + different body → 422 `idempotency_key_reused`. Same key while the first request is
  still being processed → 409 `idempotency_key_in_flight`.
- Other create endpoints do not require it in V1.

## 10. Asynchronous operations
- Publish and rollback return **202** with `Location: /api/v1/deployments/{id}`,
  `Retry-After: 1`, and the deployment resource as body (schema `Deployment`): `state` ∈
  `queued | writing | observing | applied | failed | superseded`, `reason` (set iff
  `failed`) + safe `message`, `rejected_resource`, `composition_digest`, and timestamps
  `queued_at`, `writing_at`, `observing_at`, `finished_at`. (This replaces the Phase 0 draft
  `validating | publishing` states.)
- Clients poll `GET /api/v1/deployments/{id}` every 1 s (it sends `Retry-After: 1` while
  non-terminal) and stop at a terminal state. The server-side observe deadline is 15 s, so a
  deployment normally finishes in under 40 s, including lock wait for one other deployment.
- FR-10 lifecycle as shown in the UI: draft (unsaved-to-gateway edits; `validate` shows the
  diff) → validated (`valid: true`) → publishing (`queued`/`writing`/`observing`) →
  applied | failed. `superseded` means a newer publish of the same environment replaced this
  one before it started.

## 11. Roles (Phase 1)

| Action | owner | admin | editor | viewer |
|---|---|---|---|---|
| Read organization, members, projects, environments | yes | yes | yes | yes |
| Create/update/delete projects and environments | yes | yes | no | no |
| Change a member's role to/from `admin`/`editor`/`viewer` | yes | yes (non-owner targets only) | no | no |
| Grant or revoke `owner` | yes | no | no | no |
| Remove a member | yes | yes (non-owner targets only) | no | no |
| Leave (remove own membership) | yes* | yes | yes | yes |

\* The **last owner** of an organization can be neither demoted nor removed (409 `last_owner`).
The check runs under a row lock on the organization's owner memberships so two concurrent
demotions cannot both succeed.

Phase 2 (gateway resources):

| Action | owner | admin | editor | viewer |
|---|---|---|---|---|
| Read services, routes, configuration versions, diffs, deployments, gateway nodes | yes | yes | yes | yes |
| `POST …/configurations/validate` (no side effects) | yes | yes | yes | yes |
| Create/update/delete services and routes | yes | yes | yes | no |
| Publish, roll back | yes | yes | yes | no |
| Delete an environment (409 `environment_published` while published) | yes | yes | no | no |

Phase 3 (security and traffic):

| Action | owner | admin | editor | viewer |
|---|---|---|---|---|
| Read consumers, API key **metadata** (prefix, status, expiry), policies, JWT issuers (public JWKS) | yes | yes | yes | yes |
| Create/update/delete consumers | yes | yes | yes | no |
| Create, rotate, revoke API keys (the secret is returned only in those 201 responses) | yes | yes | yes | no |
| Create/update/delete policies and JWT issuers; `refresh-keys` | yes | yes | yes | no |
| Set route `auth`, `jwt_issuer_id`, `policy_ids`, `retries`; service `health_check` | yes | yes | yes | no |

Rationale: editors already change routes and publish, which decides who reaches an upstream;
issuing keys is the same level of trust. No role can read a key's secret or digest after creation.

## 12. Resource families and contract phase
Paths are relative to `/api/v1`. "Phase" is the phase in which the exact contract is added to
`openapi.yaml`.

| Family | Endpoints | Owner (impl) | Phase |
|---|---|---|---|
| CSRF | `GET /sanctum/csrf-cookie` (outside `/api/v1`) | Backend | 1 |
| Auth | `POST /auth/login`, `POST /auth/logout`, `GET /me` | Backend | 1 |
| Organizations | `GET /organizations`, `GET /organizations/{id}` | Backend | 1 |
| Memberships | `GET /organizations/{id}/memberships`, `PATCH`/`DELETE /memberships/{id}` | Backend | 1 |
| Projects | `GET`/`POST /organizations/{id}/projects`, `GET`/`PATCH`/`DELETE /projects/{id}` | Backend | 1 |
| Environments | `GET`/`POST /projects/{id}/environments`, `GET`/`PATCH`/`DELETE /environments/{id}` | Backend | 1 |
| Services | `GET`/`POST /environments/{id}/services`, `GET`/`PATCH`/`DELETE /services/{id}` (targets embedded, replace-the-array on PATCH) | Backend | 2 |
| Routes | `GET`/`POST /environments/{id}/routes`, `GET`/`PATCH`/`DELETE /routes/{id}` | Backend | 2 |
| Configurations | `GET /environments/{id}/configurations`, `POST /environments/{id}/configurations/validate`, `…/publish`, `…/rollback`, `GET /configurations/{id}`, `GET /configurations/{id}/diff?against=` | Backend (API, renderer); Gateway (bootstrap, CI tests) | 2 |
| Deployments | `GET /environments/{id}/deployments`, `GET /deployments/{id}` | Backend (reconciler job); Gateway (observation contract) | 2 |
| Gateway nodes | `GET /environments/{id}/gateway-nodes` | Backend (heartbeat job, API); Gateway (bootstrap node id, admin socket) | 2 |
| Hostnames (later) | `/environments/{id}/hostnames` (custom hosts; Phase 2 uses only the derived `gateway_hostname`) | Backend + Gateway | later |
| Consumers & keys | `GET`/`POST /environments/{id}/consumers`, `GET`/`PATCH`/`DELETE /consumers/{id}`, `GET`/`POST /consumers/{id}/keys`, `GET /keys/{id}`, `POST /keys/{id}/rotate`, `POST /keys/{id}/revoke` | Backend (API, Redis sync); Gateway (policy service) | 3 |
| Policies | `GET`/`POST /environments/{id}/policies`, `GET`/`PATCH`/`DELETE /policies/{id}`; attachment through route `policy_ids` (no separate attach endpoint) | Backend (API, renderer); Gateway (filters, policy service) | 3 |
| JWT issuers | `GET`/`POST /environments/{id}/jwt-issuers`, `GET`/`PATCH`/`DELETE /jwt-issuers/{id}`, `POST /jwt-issuers/{id}/refresh-keys` | Backend (API, SSRF-safe fetcher, renderer); Gateway (`jwt_authn` via ECDS) | 3 |
| Request logs | `GET /environments/{id}/request-logs`, `GET /request-logs/{id}` | Backend (API); Gateway (telemetry receiver writes the rows) | 4 |
| Metrics | `GET /environments/{id}/metrics` | Backend (API, percentiles); Gateway (receiver writes aggregates) | 4 |
| Audit logs (writes since Phase 1) | `GET /organizations/{id}/audit-logs`, `GET /audit-logs/{id}` (the planned `/environments/{id}/audit` is the `environment_id` filter) | Backend | 4 |
| OpenAPI import | `POST /environments/{id}/openapi-imports/preview`, `POST /environments/{id}/openapi-imports/apply` (stateless; no import resource) | Backend | 4 |
| Incidents, agent runs (later) | `/incidents`, `/agent-runs` | AI agent engineer | 6 |

Membership creation (invitations) is not in Phase 1: members come from seeders (no signup).

## 13. Phase 2 error codes

| Code | Status | When | `details` / `fields` |
|---|---|---|---|
| `route_conflict` | 409 | Route create/update collides: same environment, same `priority`, same `path_match`, byte-equal `path`, overlapping methods (`*` overlaps all) | `details.conflicts[] = {route_id, name, priority, path_match, path, overlapping_methods}` sorted by `route_id`; identical on repeat |
| `destination_not_allowed` | 422 | An upstream target fails the destination rules (GATEWAY_CONTRACT §9) at write, validate, publish or rollback time | `fields["targets.N.host"\|"targets.N.port"]`; `details.targets[] = {index, reason}`, reason ∈ `port_denied, internal_name, not_on_allowlist, ip_denied_range, resolves_to_denied_range, unresolvable`. Never contains resolved IPs |
| `no_changes` | 409 | Publish/rollback candidate digest equals the environment's effective version (in-flight deployment, else current applied) | `details.configuration_version_id` |
| `configuration_invalid` | 422 | Publish/rollback: the draft (or rolled-back spec) fails domain validation | `details.problems[]` (`ConfigurationProblem`, same items as validate) |
| `limit_exceeded` | 422 | More than 50 services, 16 targets per service, 200 routes, or 256 KiB fragment | `details.limit` (`services`, `targets`, `routes`, `fragment_bytes`), `details.max` |
| `resource_in_use` | 409 | Deleting a service still referenced by non-deleted routes | `details.route_ids[]` (sorted) |
| `environment_published` | 409 | Deleting an environment with a deployment in flight or a non-empty applied configuration | `details.configuration_version_id` (applied) |

Not errors: publishing while another deployment of the same environment is in flight (it
queues; older queued ones become `superseded`), and an invalid draft on `validate` (200,
`valid: false`). There is no `deployment_in_progress` code.

Cross-environment references (`service_id` of another environment, `configuration_version_id`
or `against` of another environment) are 422 `validation_failed` on that field, with one
identical message whether the ID is unknown, in another environment, or in another tenant
(T-API-02/T-API-06). Path-addressed resources of other tenants remain 404.

Deployment failure `reason` codes (schema `DeploymentReason`, not HTTP errors):
`envoy_rejected`, `observe_timeout`, `gateway_unreachable`, `destination_not_allowed`
(render-time re-resolution), `digest_mismatch`, `limit_exceeded`, `environment_deleted`,
`reconciler_interrupted`, `write_failed`.

## 14. Phase 3 error codes and conventions

| Code | Status | When | `details` / `fields` |
|---|---|---|---|
| `key_not_active` | 409 | Rotating a revoked or expired key | `details.status` |
| `key_already_rotated` | 409 | Rotating a key that was already rotated | `details.rotated_to_key_id` |
| `jwks_source_inline` | 409 | `refresh-keys` on an issuer with `jwks_source = inline` | none |
| `resource_in_use` | 409 | Deleting a policy or JWT issuer that a non-deleted route uses (extends Phase 2) | `details.route_ids[]` (sorted) |
| `retries_require_safe_methods` | 422 | Route `retries` non-null while methods are not a subset of GET, HEAD, OPTIONS (including `*`) | `fields.retries` |
| `rate_limit_requires_auth` | 422 | A `rate_limit` policy with `key_by: consumer` on a route with `auth = none` (route write or policy update) | `fields.policy_ids` or `fields["config.key_by"]`; `details.route_ids[]` |
| `cors_requires_options` | 422 | A `cors` policy on a route whose methods include neither `OPTIONS` nor `*` (route write or policy update) | `fields.policy_ids` or `fields.methods` on a route write; no field on a policy update; `details.route_ids[]` |
| `policy_type_conflict` | 422 | Two policies of the same type in one route's `policy_ids` | `fields.policy_ids`; `details.type` |
| `cidr_not_canonical` | 422 | An ip policy CIDR is not canonical (host bits, IPv4-mapped IPv6, non-RFC 5952 text, missing prefix length) | `fields["config.allow.N"]`/`["config.deny.N"]`; `details.entries[] = {field, value, canonical}` (`canonical` null if none exists) |
| `cors_credentials_wildcard` | 422 | Origin `*` together with `allow_credentials: true`, or `*` combined with other origins | `fields["config.allow_origins"]` |
| `jwks_fetch_failed` | 422 | Issuer create/update with `jwks_source = url`, or `refresh-keys`: the SSRF-safe fetch failed | `fields.jwks_url`; `details.reason` (`JwksFetchReason`). Never contains resolved IPs or response bodies |
| `jwks_invalid` | 422 | Inline or fetched JWKS has no usable key after normalisation, more than 20, or is not a JWKS | `fields.jwks`; `details.reason` ∈ `invalid_json`, `invalid_jwks`, `no_usable_keys`, `too_many_keys`; `details.dropped` (count) |
| `limit_exceeded` | 422 | Phase 3 limits (DOMAIN_MODEL §6.9) | `details.limit` ∈ `consumers`, `active_keys_per_consumer`, `jwt_issuers`, `policies`, `cidrs`, `cors_origins`, `jwks_keys`; `details.max` |

Cross-environment references (`jwt_issuer_id`, `policy_ids` naming an issuer or policy of another
environment or tenant) are 422 `validation_failed` on that field, with the same message as for
unknown IDs (T-API-02).

Conventions:
- **Secrets shown once.** `POST /consumers/{id}/keys` and `POST /keys/{id}/rotate` return the full
  key in `secret` (schema `ApiKeyWithSecret`) with `Cache-Control: no-store`. Every other response
  uses `ApiKey`, which has no secret and no digest. The secret never appears in logs, audit rows,
  error messages or later responses (KEY-02, KEY-03).
- **Runtime propagation.** Key create, rotate and revoke return `meta.propagation` (`synced` |
  `pending`). Consumers and keys never need a publish. Policies, issuers, route auth, retries and
  health checks are configuration: they reach the gateway on the next publish, and validate shows
  them in the diff (`jwt_issuers`, `policies` sections).
- **Revoke is idempotent** (200 with the unchanged key, no second audit row).
- **Gateway (data-plane) responses** are not management API errors. 401/403/429/503 from the
  gateway carry the gateway's generic body (GATEWAY_CONTRACT §3 `local_reply_config`, §13.7.4,
  §13.10). A 429 carries `Retry-After` in integer seconds.

## 15. Phase 4 error codes and conventions

Decisions: [ADR-0017](adr/0017-phase4-telemetry-audit-import.md). Exact operations: `openapi.yaml`
0.4.0 (tags Request logs, Metrics, Audit logs, OpenAPI import; `GatewayNodeStatus.access_log`).

### 15.1 Error codes

| Code | Status | When | `details` / `fields` |
|---|---|---|---|
| `invalid_time_range` | 422 | `from` ≥ `to`, only one of `from`/`to` on metrics, or the span exceeds the endpoint's maximum (request logs 31 days, metrics 30 days, audit logs 366 days) | `fields.from` or `fields.to`; `details.max_days` |
| `too_many_points` | 422 | Metrics window ÷ granularity > 1,440 | `fields.granularity`; `details.points`, `details.max` (1440) |
| `document_too_large` | 413 | OpenAPI `document` > 1,048,576 UTF-8 bytes (checked before parsing) | `details.max_bytes` |
| `payload_too_large` | 413 | Request body > 3 MiB (existing code; the JSON-escaped document can be larger than the raw text) | none |
| `yaml_alias_not_allowed` | 422 | The YAML uses an alias (`*name`); anchors without aliases are harmless and ignored | `fields.document`; `details.line` |
| `yaml_tag_not_allowed` | 422 | The YAML uses a custom tag (`!tag`) | `fields.document`; `details.line` |
| `document_too_deep` | 422 | Nesting depth > 64 | `fields.document`; `details.max_depth` |
| `too_many_operations` | 422 | > 500 paths, > 1,000 operations or > 100,000 nodes | `fields.document`; `details.limit` ∈ `paths`, `operations`, `nodes`; `details.max` |
| `external_ref_not_allowed` | 422 | Any `$ref` whose value does not start with `#/` (URLs, file paths, relative refs). Checked over the whole tree before any reference is resolved; nothing is fetched or opened | `fields.document`; `details.pointers[]` (JSON pointers of the offending `$ref` members, first 10) |
| `invalid_openapi` | 422 | Not parseable, not an object, not OpenAPI 3.0.x/3.1.x, no `paths` object, or invalid UTF-8 after parsing | `fields.document`; `details.reason` ∈ `parse_error`, `not_an_object`, `unsupported_version`, `missing_paths`, `invalid_utf8`; `details.line`/`details.column` when the parser gives them. The message is generic: no parser stack trace or internal path |
| `document_digest_mismatch` | 422 | Apply: `document_sha256` ≠ SHA-256 of the sent document bytes | `fields.document_sha256` |
| `route_conflict` | 409 | Apply: a selected proposal collides with a route created after the preview | as Phase 2; nothing is created |
| `limit_exceeded` | 422 | Apply would exceed 200 routes in the environment | `details.limit = routes`, `details.max` |
| `rate_limited` | 429 | More than 10 OpenAPI import requests (preview + apply) per minute per user | `Retry-After` |

Unknown filter IDs (`route_id`, `service_id`, `consumer_id`, `environment_id`, `actor_user_id`,
`resource_id`) are not errors: they match nothing, whether the ID does not exist or belongs to
another environment or tenant (no enumeration). A malformed ID is 422 `validation_failed`.

### 15.2 Time windows
- `from` is inclusive, `to` exclusive, both RFC 3339 (any offset accepted, responses in UTC).
- Request logs: default `to = now`, `from = to − 24 h`. Metrics: `range` preset (default `1h`)
  unless both `from` and `to` are given. Audit logs: no default window (newest first).
- The cursor is bound to the filters **including the resolved window**, so paging through
  request logs does not drift while new traffic arrives (a new first page shows newer rows).
- Data lag: a request appears in logs and metrics about 1–3 s after it completes (Envoy flush
  ≤ 1 s, receiver flush ≤ 1 s). Tests poll for up to 10 s; they never sleep a fixed time.
- Retention: request logs 7 days and metrics 30 days by default (DOMAIN_MODEL §7.6). Windows
  beyond retention are valid and return what remains (zeros).

### 15.3 Pagination and sort (Phase 4 collections)
Same cursor convention as §7. Request logs and audit logs sort by `occurred_at` (default
descending) with `id` as the tie-breaker. Request-log `id`s are UUIDv7 generated at insert time, so
`(occurred_at, id)` is a total order. The metrics endpoint is not paginated; its size is bounded by
the 1,440-point limit, at most 6 series, and at most one group per route.

### 15.4 Telemetry status (`meta.telemetry`, schema `TelemetryStatus`)
Derived from `telemetry_ingestion_stats` (gateway-wide): `unavailable` when the newest
`last_write_at` is older than 90 s (the receiver heartbeats every 30 s) or there is none;
otherwise `degraded` when any of `entries_dropped_queue_full`, `entries_dropped_db_error`,
`entries_commit_unknown` is non-zero in a stats minute overlapping the requested window
(`loss_detected: true`); otherwise `ok`. Counts are never returned to tenants (they reveal
gateway-wide volume). Envoy-side loss is shown separately as
`GatewayNodeStatus.access_log.last_loss_at`. When `loss_detected` is true the UI must say that
logs and metrics for the window may be incomplete.

### 15.5 Metrics semantics
- Source: `metric_aggregates` (minute buckets, DOMAIN_MODEL §7.2). Points are aligned to UTC
  multiples of the granularity; `from` is floored and `to` ceiled to the granularity. Every step
  has a point (zeros when empty), so charts share one time axis.
- `requests` counts every logged request, including gateway denials (401, 403, 429, 503).
  `errors` = 5xx + no response; `client_errors` = 4xx; `error_rate = errors / requests`,
  `client_error_rate = client_errors / requests`, both `null` when `requests` is 0. Exact counts per
  class are always returned in `totals.by_status_class`.
- `mean_ms` is exact (`duration_sum_us / request_count`). Percentiles are estimates from the
  bucket boundaries in `boundary_set`: summed bucket counts, rank `ceil(q × N)`, linear
  interpolation inside the bucket (DOMAIN_MODEL §7.3). Each percentile carries its bucket's
  `lower_ms`/`upper_ms`, so the UI can show the accuracy. With fewer than `min_samples` (100)
  observations in the series and window (or point), all three are `null` with
  `reason: "insufficient_samples"`, shown as "Not enough data", never as 0.
- Labels are IDs and status classes only. Paths never become series (TEL-08).
- Only real gateway traffic produces numbers. There is no seeded or synthetic data (FR-12, FR-20).

### 15.6 OpenAPI import
- Request body is JSON (`document` as a string; no multipart). The document must be OpenAPI
  3.0.x or 3.1.x, JSON or YAML; with `format: auto` a document whose first non-whitespace
  character is `{` is parsed as JSON (depth-limited `json_decode`), anything else as YAML
  (`symfony/yaml` with `PARSE_EXCEPTION_ON_ALIAS`, no custom tags, nesting limit 64).
- Check order (each is a hard stop with the code in §15.1): size → parse (alias, tag, syntax) →
  depth → node, path, operation counts → external `$ref` scan → OpenAPI structure. Only after all
  pass are path items resolved; a path item's local `$ref` is followed with a visited set (cycles
  stop; an unresolvable pointer marks that path `unresolvable_ref`). Schemas are never resolved,
  so cyclic schema references cost nothing.
- **Mapping** (ADR-0017 §36): each path item × method in {get, put, post, delete, options, head,
  patch} is an operation (`trace` → `method_not_supported`). Path without `{`: `exact` route on
  `path_prefix + path`. Path with templates: `prefix` route on `path_prefix +` the literal segments
  before the first segment containing `{` (`/v1/items/{id}/tags` → prefix `/v1/items`); a template
  in the first segment → `template_in_first_segment`. A trailing `/` is removed from prefix paths.
  The result must match `RoutePath` (otherwise `path_not_supported`, or `path_too_long` above 512).
  Operations with the same (`path_match`, `path`) merge into one proposal; methods are the sorted
  union.
- **Proposal fields.** `key` = `<path_match>:<path>`. `name` = the first operation's `operationId`,
  else `<METHODS> <path>`, truncated to 120 characters and made unique against existing routes and
  other proposals by appending ` 2`, ` 3`, …. The created route's `description` is the first
  operation's `summary` truncated to 1,000 characters (stored and shown as plain text).
- **Status.** `ready`, `conflict` (collision with an existing non-deleted route under the Phase 2
  rule; `conflicts` filled), `invalid` (route validation fails; `problems` with
  `validation_failed`), `unsupported` (`problems` with the mapping code).
- **Apply** re-parses with identical rules, so the same document gives the same keys. It is
  atomic: either every selected route is created or none is. Routes go to the **draft**; validate
  and publish are separate, existing steps (OAS-08).
- **Rendering (OAS-07).** Every string that came from the document (`title`, `api_version`,
  `operations[].path`, `operation_id`, `summary`, proposal `name`) is untrusted plain text. The
  API returns it verbatim (truncated); the dashboard renders it as text nodes only, never through
  `dangerouslySetInnerHTML`, a Markdown renderer or as a link.
- Nothing about the document is stored except, after apply, its SHA-256, title, OpenAPI version
  and the created route ids in the audit row.

### 15.7 Roles (Phase 4)

| Action | owner | admin | editor | viewer |
|---|---|---|---|---|
| Read request logs and metrics of an environment | yes | yes | yes | yes |
| Read the organization's audit log (`/organizations/{id}/audit-logs`, `/audit-logs/{id}`) | yes | yes | no (403) | no (403) |
| OpenAPI import preview and apply | yes | yes | yes | no (403) |

Rationale: logs and metrics describe the environment's own traffic, which every member may see
(PRD FR-02). The audit log contains other members' IP addresses and user agents and membership
changes, the same trust level as managing members (§11). Import creates routes, which editors
already may do (Phase 2).

### 15.8 Data-plane notes
- GraphQL and webhooks are plain HTTP routes in V1: "GraphQL passthrough" and "inbound webhook
  routing". Docs and UI never describe them as GraphQL security or webhook verification (DOC-01;
  V2 adds those).
- The gateway does not cap request bodies; the demo upstreams answer 413 above 1 MiB
  (GATEWAY_CONTRACT §14.12).
- Every gateway response carries `x-request-id`; the same value is in the request log and is sent
  to the upstream (GATEWAY_CONTRACT §14.7). The request inspector looks it up with
  `GET /environments/{id}/request-logs?request_id=…`.

## 16. Phase 6 module 1: webhook signatures (contract 0.5.0, ADR-0019)

### 16.1 Endpoints
| Family | Endpoints | Owner (impl) |
|---|---|---|
| Policies | `type: webhook_signature` on the existing policy endpoints; config `{provider, tolerance_seconds, max_body_bytes}`; `active_secret_count` on the resource | Backend (API, renderer); Gateway (policy service) |
| Webhook secrets | `GET`/`POST /policies/{id}/webhook-secrets`, `POST /webhook-secrets/{id}/revoke` | Backend (API, Redis sync); Gateway (policy service) |

A policy of another type on the secret endpoints → 404. Secrets never need a publish; policy config does.

### 16.2 Error codes
No new codes. `validation_failed` covers secret format, `generate` for `stripe`/`slack`, both or neither
of `secret`/`generate`, a changed `config.provider` and `previous_expires_at` out of range.
`limit_exceeded` gains `details.limit = webhook_secrets` (max 2). `policy_type_conflict` applies to two
`webhook_signature` policies on one route.

### 16.3 Roles
| Action | owner | admin | editor | viewer |
|---|---|---|---|---|
| Read webhook_signature policies and secret **metadata** (fingerprint, source, status, expiry) | yes | yes | yes | yes |
| Create, rotate, revoke signing secrets (a generated value is returned only in that 201) | yes | yes | yes | no |

Same trust level as issuing API keys (§11 Phase 3).

### 16.4 Throttles
Secret create and revoke share the `api-keys` budget (60 per minute per user) with API key create and
rotate.

### 16.5 Data-plane notes (amends §15.8)
- A route with a `webhook_signature` policy rejects every request without a valid signature with 401
  `{"error":{"code":"unauthorized"}}`; the upstream never sees it. The body is buffered up to
  `max_body_bytes` (larger → 413). Other routes still stream and are unchanged.
- `github` deliveries have no replay protection (GitHub signs no timestamp). The other providers reject
  timestamps outside `tolerance_seconds` and exact resends within twice that window.
- Inbound webhook routes **without** this policy are still plain routing, and the UI says so (DOC-01).
