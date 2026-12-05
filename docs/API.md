# APIShield management API conventions

Status: Phase 0 contract. Exact Phase 1 operations are in [`openapi.yaml`](openapi.yaml)
(OpenAPI 3.1), which wins over this document if they disagree. Endpoints for later phases are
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
  `unsupported_media_type` (415), `service_unavailable` (503).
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
- Gateway (data-plane) request IDs are handled by Envoy and specified in Phase 2.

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
- `POST /environments/{id}/publish` and `POST /environments/{id}/rollback` (Phase 2) require
  `Idempotency-Key` (1–128 chars, `^[A-Za-z0-9_-]+$`; clients use a UUID). Missing/invalid → 400
  `idempotency_key_required`.
- Scope: (user, environment, endpoint, key). Stored with a SHA-256 of the canonical request body
  and the resulting response, retained 24 hours (proposed).
- Same key + same body → the original status and body are replayed (same operation id).
  Same key + different body → 422 `idempotency_key_reused`. Same key while the first request is
  still being processed → 409 `idempotency_key_in_flight`.
- Other create endpoints do not require it in V1.

## 10. Asynchronous operations
- Publish and rollback return **202** with `Location: /api/v1/deployments/{id}` and the
  deployment resource as body: `state` ∈ `queued | validating | publishing | applied | failed`,
  `desired_version_id`, `applied_version_id`, `error` (safe message), timestamps.
- Clients poll `GET /api/v1/deployments/{id}` (Phase 2). Polling interval guidance and
  `Retry-After` on 202 are set in Phase 2.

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
demotions cannot both succeed. Editor permissions on gateway resources are defined in Phase 2.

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
| Hostnames (planned) | `/environments/{id}/hostnames` | Backend + Gateway | 2 |
| Services/upstreams (planned) | `/environments/{id}/services`, `/services/{id}` (targets nested) | Backend | 2 |
| Routes (planned) | `/environments/{id}/routes`, `/routes/{id}` | Backend | 2 |
| Configurations (planned) | `/environments/{id}/configurations`, `/configurations/{id}`, `…/diff`, `/environments/{id}/validate`, `/publish`, `/rollback` | Backend + Gateway | 2 |
| Deployments (planned) | `GET /deployments/{id}`, `/environments/{id}/deployments` | Backend + Gateway | 2 |
| Gateway nodes (planned) | `/environments/{id}/gateway-nodes` | Gateway | 2 |
| Consumers & keys (planned) | `/environments/{id}/consumers`, `/consumers/{id}`, `/consumers/{id}/keys`, `/keys/{id}/rotate`, `/keys/{id}/revoke` | Backend | 3 |
| Policies (planned) | `/environments/{id}/policies`, `/policies/{id}`, route attach/detach, rate-limit/IP/CORS/JWT config, `/environments/{id}/jwt-issuers` | Backend + Gateway | 3 |
| Logs (planned) | `/environments/{id}/logs`, `/logs/{id}` | Backend | 4 |
| Metrics (planned) | `/environments/{id}/metrics` | Backend | 4 |
| Audit (planned read API; writes start in Phase 1) | `/organizations/{id}/audit-logs`, `/environments/{id}/audit` | Backend | 4 |
| OpenAPI import (planned) | `/environments/{id}/imports` | Backend | 4 |
| Incidents, agent runs (later) | `/incidents`, `/agent-runs` | AI agent engineer | 6 |

Membership creation (invitations) is not in Phase 1: members come from seeders (no signup).
