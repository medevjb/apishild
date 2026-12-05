# ADR-0010: Runtime credential state (API keys) outside config snapshots

- Status: Proposed (storage model approved 2026-12-05; propagation target pending Phase 3 test)
- Date: 2026-12-05

## Context
FR-05: random keys shown once, keyed digest + prefix stored, revoke/rotate, no raw key in logs.
Revocation must be fast and must not require a configuration publish. The data plane must not
query Postgres per request.

## Decision
- Key format: `ask_<env-tag>_<prefix>_<secret>` where `prefix` is 8 random base62 chars (lookup
  handle, safe to display) and `secret` is ≥ 32 bytes from a CSPRNG, base62-encoded. Exact
  format fixed in Phase 3; the raw key is returned once in the create/rotate response and never
  stored or logged.
- Stored: `prefix` (unique per environment), `digest = HMAC-SHA256(pepper, raw_key)`,
  `pepper_version`, `expires_at`, `revoked_at`, metadata. The pepper is a server-side secret from
  the environment (`.env`, never in DB, snapshots, logs or Redis); supports rotation via
  `pepper_version`.
- Runtime state, **not** part of configuration snapshots: after the DB transaction commits,
  Laravel writes `apikey:{environment_id}:{prefix}` → `{digest, consumer_id, pepper_version,
  expires_at, revoked}` to Redis (`afterCommit`). Revocation sets `revoked` / deletes the entry.
  A retrying queued job plus a periodic full resync repairs missed writes.
- The Go policy service looks up by prefix, recomputes the HMAC (pepper provided to it as a
  secret), compares in constant time, checks expiry/revocation, and caches positive and negative
  results in memory for a short TTL.
- Rotation creates a new key; the old key gets an optional grace `expires_at` chosen by the user.

## Proposed measurable target
- **Revoked key rejected by the gateway within 5 seconds** of the revoke API returning 2xx
  (cache TTL ≤ 2 s + sync). This is a target, not a measurement. Phase 3 test: revoke, then send
  requests at a fixed interval and assert the first 401 occurs within the target; record actual
  observed latency.
- If Redis is unavailable, key-protected routes fail closed (ADR-0007).

## Consequences
- Revoke/rotate are instant control-plane actions, independent of publish.
- The pepper must be available to both Laravel and the policy service; compromise of DB alone
  does not allow offline key verification.
- Redis is a security dependency; its loss rejects traffic rather than allowing it.

## Alternatives considered
- Keys inside config snapshots: revocation would need a publish; snapshots would hold digests.
- bcrypt/argon2 per request: too slow for the hot path; keys are high-entropy, so a keyed fast
  MAC is appropriate.
- Policy service querying Postgres: violates PRD §3.
