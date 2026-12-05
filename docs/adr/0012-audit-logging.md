# ADR-0012: Audit logging from Phase 1, append-only

- Status: Accepted (owner, 2026-12-05)
- Date: 2026-12-05

## Context
FR-16 requires actor, tenant, action, resource, timestamp, correlation ID and redacted
before/after, append-only. The PRD phase plan lists audit under Phase 4; the owner moved it to
Phase 1 so that every mutation is audited from the first endpoint.

## Decision
- Every mutating management-API operation (including membership role changes, removals, login
  and logout) writes an `audit_logs` row **in the same DB transaction** as the change.
- Columns and indexes: see `docs/DOMAIN_MODEL.md` (`audit_logs`).
- `before`/`after` are JSONB snapshots of the resource's API representation passed through a
  redactor with an allow-list per resource type; secrets, digests, passwords, tokens and key
  material are never stored. Unknown fields are dropped, not copied.
- Action names: `<resource>.<verb>` in snake_case, e.g. `project.created`,
  `membership.role_changed`, `auth.login_succeeded`.
- Append-only is enforced twice:
  1. Application: the model has no update/delete paths (guarded, tested).
  2. Postgres: `BEFORE UPDATE OR DELETE` row trigger and `BEFORE TRUNCATE` statement trigger on
     `audit_logs` that `RAISE EXCEPTION`. Tested by attempting UPDATE/DELETE in a Pest test
     against real Postgres.
- `request_id` stores the API request's `X-Request-Id` for correlation.
- Read API for audit logs is specified in Phase 4 (API.md); Phase 1 only writes.
- Retention: no deletion in V1. Any future purge requires a separate privileged role and its own ADR.

## Consequences
- FKs referencing users/organizations from `audit_logs` use `ON DELETE RESTRICT` (a
  `SET NULL` cascade would be an UPDATE and be rejected by the trigger). Hard deletion of users
  or organizations is therefore blocked while audit rows exist; V1 does not hard-delete them.
- The application DB role owns the table in Phase 1, so it could drop the trigger. Separating a
  migration role from the runtime role is a hardening item (Phase 5, proposed).
- Login failures are rate-limited and logged to the application log, not audited per attempt
  (no tenant context, avoids unbounded growth from brute force).

## Alternatives considered
- Audit via model observers after commit: can miss rows on crash; not transactional.
- Separate append-only store (e.g. log file): weaker querying and tenant filtering.
