# ADR-0011: Telemetry ingestion and latency metrics

- Status: **Accepted**, settled by [ADR-0017](0017-phase4-telemetry-audit-import.md) (2026-12-06):
  option "Envoy gRPC Access Log Service → small Go receiver"; plain table, no partitioning;
  bucket boundary set 1 and a 100-observation percentile minimum.
- Date: 2026-12-05

## Context
FR-11/FR-12: per-request logs with correlation ID, route, status, timing, bytes; analytics with
real counts and p50/p95/p99. Ingestion and retention must be bounded; no bodies stored.

## Decision (proposed)
- Envoy emits structured JSON access logs with an allow-listed field set (no bodies, no
  `Authorization`/cookie/API-key values; headers redacted by default).
- Ingestion is **batched** into `request_logs` (bulk insert/COPY), never one insert per request
  on the request path. The mechanism is chosen in Phase 4 from:

| Option | Pros | Cons |
|---|---|---|
| Vector tailing an Envoy JSON log file on a shared volume | No custom shipping code; file is a durable buffer; rotation handled by Vector | Extra container; file rotation/permissions; Postgres sink support to verify |
| Envoy gRPC Access Log Service → small Go receiver | No files; structured protobuf; reuse Go toolchain | Custom service; drop/buffer behaviour when receiver is down to verify |
| OpenTelemetry access logger → OTel Collector | Standard; fits optional OTel profile | Heaviest; still needs a path into Postgres |

- Latency aggregation: `metric_aggregates` stores **fixed histogram bucket counts** per
  (environment, route, time bucket, status class), with one shared, versioned bucket-boundary
  set. Percentiles over any range are computed by summing bucket counts across rows and
  interpolating within the bucket containing the rank. Per-bucket percentiles are never stored
  or averaged (percentiles are not additive).
- Accuracy is bounded by bucket width; the UI states the boundaries. Percentiles are shown only
  when the observation count meets a documented minimum, else "not enough data".
- Retention is bounded (configurable days for `request_logs`, longer for aggregates), enforced
  by a scheduled job; partitioning by time to be evaluated in Phase 4.

## Consequences
- Analytics are derived from real gateway traffic only.
- Bucket boundaries changing require a new boundary-set version; old rows keep their version.

## Alternatives considered
- Storing raw durations and computing percentiles on the fly: correct but scans grow unbounded.
- Prometheus/Grafana as the primary store: optional profile only (PRD §2).
- t-digest/HDR sketches in Postgres: more accurate, but needs extensions or custom merge code.
