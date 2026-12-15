# ADR-0019: Webhook signature verification at the gateway (Phase 6, module 1)

- Status: **Accepted** (lead, 2026-12-09). The owner chose this module as the first Phase 6 increment on
  2026-12-09 (PRD §11 Phase 6: "Approve each optional module before implementation").
- Date: 2026-12-09
- Requirement: PRD FR-14 (V2): "HMAC verification over raw body, constant-time comparison,
  timestamp/replay protection if provider supports it; no outbound delivery queue". Tests WH-01..14
  ([TEST_MATRIX.md](../TEST_MATRIX.md) §4.17). Exact contract: [GATEWAY_CONTRACT.md](../GATEWAY_CONTRACT.md) §16,
  [openapi.yaml](../openapi.yaml) 0.5.0, [API.md](../API.md) §16, [DOMAIN_MODEL.md](../DOMAIN_MODEL.md) §8.

## Context
V1 routes inbound webhooks like any other route: anyone who knows the URL can post to the upstream.
Providers sign each delivery with a shared secret, and the receiver must check the HMAC over the exact
bytes it received. The gateway already has an authorization point that sees every checked request: the
Go policy service behind `ext_authz` (ADR-0016). It does not see bodies today (`with_request_body`
unset), and secrets reach it only as Redis runtime records (API key digests).

Verified sources (2026-12-09): Envoy v1.40.2 `ext_authz.proto` (per-route
`CheckSettings.with_request_body`; `BufferSettings.max_request_bytes`, `allow_partial_message`,
`pack_as_bytes`; "Envoy will return HTTP 413 and will not initiate the authorization process" when the
body exceeds the limit); GitHub "Validating webhook deliveries"; Slack "Verifying requests from Slack";
Standard Webhooks spec (`spec/standard-webhooks.md`); Stripe's own Go SDK (`webhooks.go`:
`ComputeSignature`, `parseSignatureHeader`, `WebhookDefaultTolerance = 300 s`).

## Decisions
1. **A new policy type `webhook_signature`**, attached through route `policy_ids` like `ip`, `cors` and
   `rate_limit` (at most one per route, existing `policy_type_conflict`). Config:
   `provider` (immutable after create), `tolerance_seconds`, `max_body_bytes`. Config changes need a
   publish; secrets do not (they are runtime state, like API keys, ADR-0010).
2. **Verification happens in the policy service**, not in Lua/Wasm or in Laravel. It is already in the
   request path, fails closed (503 on error), has Redis, and is tested by a decision table. No new
   dependency: Go `crypto/hmac`, `crypto/sha256`, `crypto/aes`, `crypto/cipher`, `crypto/subtle`.
3. **Only webhook routes buffer their body, through a dedicated filter.** A second ext_authz filter,
   `apishield.webhook_authz`, sits just before the main one, is `disabled` by default and has filter-level
   `with_request_body {max_request_bytes: 4 MiB, pack_as_bytes: true}`. Only routes with a
   `webhook_signature` policy enable it (per-route `ExtAuthzPerRoute` with the route's size limit). Every
   other route keeps streaming and its rendered config is unchanged. *Amended 2026-12-09 (CI run
   48232355390):* the first design used per-route `pack_as_bytes` on the main filter, which Envoy v1.40.2
   ignores (it reads `pack_as_bytes` from filter-level config only), so the body never arrived as bytes.
   A body over `max_body_bytes` gets Envoy's 413 before any check and never reaches the upstream.
   `max_body_bytes` is 1 KiB..4 MiB (default 1 MiB); the policy service's gRPC receive limit is raised to
   4 MiB + 64 KiB. `pack_as_bytes` sends the exact bytes (`raw_body`), so binary and non-UTF-8 bodies
   verify correctly.
4. **Four fixed providers, no free-form scheme.** `github` (`X-Hub-Signature-256: sha256=<hex>` over the
   body), `stripe` (`Stripe-Signature: t=…,v1=<hex>`, signed `t.body`, key = the whole `whsec_…` string),
   `slack` (`X-Slack-Signature: v0=<hex>` over `v0:ts:body`, `X-Slack-Request-Timestamp`) and
   `standard_webhooks` (`webhook-id`/`webhook-timestamp`/`webhook-signature: v1,<base64>` over
   `id.ts.body`, key = base64 after `whsec_`). Header names must be listed in the static
   `ext_authz.allowed_headers`, so a configurable header name would need a bootstrap change per
   customer; a fixed set is honest and testable. Rejected: a "generic HMAC" preset with a custom header.
5. **Constant time.** Every candidate signature is compared with every usable secret using
   `hmac.Equal`, with no early exit; the result is the OR over all pairs. A unit test parses the Go
   source and fails if a MAC is compared any other way (WH-02).
6. **Timestamp window and replay** for the three providers that sign a timestamp: reject
   `|now − ts| > tolerance_seconds` (30..3600, default 300, the value Stripe and Slack document), then
   `SET whreplay:… NX PX (2 × tolerance)` keyed on the **verified MAC**, not on a delivery id.
   Standard Webhooks retries reuse `webhook-id` with a new timestamp (spec), and Stripe/Slack re-sign
   retries, so a MAC key rejects an exact resend but never a genuine retry. GitHub signs no timestamp:
   its policies have `tolerance_seconds = null` and get no replay protection. This is documented, not
   hidden (FR-14 "if provider supports it").
7. **Secrets: write-only, encrypted twice, never in snapshots.**
   - Postgres `webhook_secrets` stores the value with Laravel's `encrypted` cast (APP_KEY), plus an
     8-hex fingerprint = HMAC-SHA256(webhook key, `fingerprint:` + secret). A plain hash prefix would let
     anyone with read access brute-force a weak user-chosen secret.
   - Redis record `whsec:{env}:{policy}` holds each usable secret as AES-256-GCM ciphertext under a new
     32-byte key `APISHIELD_WEBHOOK_SECRET_KEY` (backend, horizon, scheduler and policy only), with AAD
     binding it to environment, policy and secret id. A Redis dump or `MONITOR` shows no secret.
   - Sync mirrors API keys: after-commit write, retrying job, per-minute full resync.
   - The value is returned once only when the server generated it (`github`, `standard_webhooks`).
     Stripe and Slack issue the secret themselves, so it is pasted in and never echoed.
8. **Rotation like Stripe's "roll secret"**: adding a secret either revokes the current one or keeps it
   valid until `previous_expires_at` (≤ 7 days). At most 2 usable secrets per policy. Revocation reaches
   the gateway without a publish (target ≤ 5 s, as for keys).
9. **Order in the decision table**: context → API key → JWT identity → webhook signature → rate limit.
   Signature headers are parsed before any Redis call, so unsigned junk costs no round trip. A failed
   signature does not consume a rate-limit bucket (same rule as failed authentication).
10. **Every failure is the same 401 body** (`{"error":{"code":"unauthorized"}}`); the reason
    (`wh_signature_missing`, `wh_signature_malformed`, `wh_timestamp_out_of_window`,
    `wh_secret_missing`, `wh_record_invalid`, `wh_signature_mismatch`, `wh_replayed`) is only in the
    policy-service log. Redis errors and an undecryptable record are 503 (operator problem, fail closed).

## Consequences
- Webhook routes lose streaming and hold up to `max_body_bytes` per in-flight request in Envoy and in
  the policy service. Bounded by the per-route cap; no overload-manager action yet (as ADR-0018).
- The signature headers are sent to the policy service for every checked route (static
  `allowed_headers`); it reads them only when the context names a webhook policy and never logs values.
- A GitHub policy has no replay protection; the UI and docs say so.
- Rotating `APISHIELD_WEBHOOK_SECRET_KEY` needs a resync (the next per-minute run rewrites every
  record); during the gap, records written under the old key are 503. Rotating APP_KEY needs Laravel's
  usual re-encryption. Both are documented operator steps, not automated.
- Redis ACL for `apishield_policy` gains `%R~whsec:*`, `~whreplay:*` and `+set`; `apikey:*` and
  `whsec:*` stay read-only (key permissions), checked like PS-08.
- No outbound delivery, no payload transformation, no provider IP allowlists (an `ip` policy can be
  combined on the same route).
