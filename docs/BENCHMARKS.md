# Benchmarks

Every number on this page comes from the CI job `stack / k6 benchmark` (`scripts/benchmark.sh`, method in
[tests/performance/README.md](../tests/performance/README.md)). Nothing is estimated or extrapolated.

**Read these as a relative baseline, not a capacity figure.** The whole stack (Envoy, the policy service,
Redis, Postgres, Laravel, the telemetry receiver, the dashboard) and the k6 client share one 4-CPU GitHub
runner, and runner hardware varies between runs (see "Run-to-run variation").

## Reference run

CI run [48122041621](https://github.com/medevjb/apishild/actions/runs/48122041621), commit `bad6fd0`,
2026-12-08 17:47 UTC. Result file: [tests/performance/results/2026-12-08T1747Z-bad6fd07ec7c.json](../tests/performance/results/2026-12-08T1747Z-bad6fd07ec7c.json).

- Machine: 4 CPUs (Intel Xeon 6975P-C), 15,701 MiB RAM, Linux 7.0.0-1018-aws; Docker 28.0.4, Compose 2.38.2.
- Client: k6 `grafana/k6:2.4.0` in a container on the compose `edge` network, calling `envoy:8080` directly
  (no Docker port-forwarding hop). The `upstream_direct` baseline runs k6 on the `upstreams` network instead.
- Load: constant arrival rate; a 15 s warm-up at half rate is excluded; then 60 s measured. Percentiles are
  nearest-rank over every measured request.
- Payload: `GET /v1/items` (no request body). Bytes sent per request (headers): 86 direct, 106 open, 185–187
  with an API key, 726 with a JWT; about 345–416 bytes received. Concurrency: k6 virtual users are
  pre-allocated at max(20, rate / 10) and capped at max(200, rate); `Dropped` was 0, so the arrival rate held.
- Thresholds fail the job only on correctness (unexpected status, failed request, wrong rate-limit count),
  never on latency.

| Scenario | What it exercises | Rate | Requests | Errors | p50 ms | p95 ms | p99 ms | Max ms |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| `upstream_direct` | k6 → upstream, no gateway (baseline) | 200/s | 12,001 | 0 % | 0.175 | 0.242 | 0.391 | 2.141 |
| `open` | Envoy route, no auth policy | 200/s | 12,001 | 0 % | 0.435 | 0.619 | 0.785 | 3.224 |
| `api_key` | ext_authz over a unix socket + Redis key lookup | 200/s | 12,001 | 0 % | 0.824 | 1.072 | 1.340 | 7.278 |
| `jwt` | RS256 verification in Envoy's `jwt_authn` | 200/s | 12,001 | 0 % | 0.492 | 0.681 | 0.873 | 3.181 |
| `rate_limit` | api_key + Redis fixed-window counter, limit 300 / 60 s | 50/s | 1,001 | 0 % | 1.061 | 1.469 | 1.875 | 3.097 |
| `open_experiment` | `open` at 5× the rate | 1000/s | 30,001 | 0 % | 0.356 | 0.518 | 1.020 | 6.037 |
| `open_telemetry_stopped` | `open` with the telemetry receiver stopped | 200/s | 12,001 | 0 % | 0.434 | 0.714 | 0.922 | 3.851 |

"Errors" is the share of requests with an unexpected status or a transport error; no scenario dropped an
iteration.

**Rate-limit correctness.** In one fixed 60 s window: exactly 300 × 200 and 701 × 429, no other status, and
every `Retry-After` between 1 and 60 s. The same exact count held in all three runs below.

**Gateway overhead (reference run, p50).** Compared with `upstream_direct`: an open route adds 0.26 ms, a
JWT route 0.32 ms, an API-key route 0.65 ms (the extra hop to the policy service and Redis).

**Telemetry.** With the access-log receiver stopped, `open` latency is not consistently lower: p50 0.434 vs
0.435 ms here, 0.415 vs 0.415 ms and 0.631 vs 0.572 ms in the other two runs. Within the noise of these runs,
access logging adds no measurable latency.

## Resource use

Peak `docker stats` snapshots (every ~5 s) during each scenario of the reference run, top entries:

| Scenario | Envoy | Policy service | Other notable |
|---|---|---|---|
| `open` 200/s | 6.3 % CPU, 20.8 MiB | — | horizon 13.7 % / 178 MiB, dashboard 11.0 % / 49 MiB |
| `api_key` 200/s | 10.1 % CPU, 21.5 MiB | 9.4 % CPU, 9.2 MiB | horizon 13.7 % / 182 MiB |
| `jwt` 200/s | 7.6 % CPU, 21.5 MiB | 2.3 % CPU, 8.5 MiB | postgres 7.8 % / 73 MiB |
| `open_experiment` 1000/s | 24.4 % CPU, 23.6 MiB | — | k6 34.8 %, scheduler 29.4 % / 70 MiB, telemetry 5.2 % / 19 MiB |

CPU percentages are of one core. The snapshots are coarse (5 s) peaks, not averages. Observation for
follow-up: the `scheduler` container (Laravel `schedule:work`) shows 26–31 % CPU in several snapshots in every
run, independent of gateway load.

## Run-to-run variation

The same benchmark ran three times on 2026-12-08 on different runner hardware (p50 / p95 in ms):

| Scenario | Run 48112444649 (`4663c14`, Intel Xeon 6975P-C) | Run 48119309124 (`3c95c3a`, AMD EPYC 9V74) | Run 48122041621 (`bad6fd0`, Intel Xeon 6975P-C) |
|---|---|---|---|
| `upstream_direct` | 0.171 / 0.237 | 0.183 / 0.251 | 0.175 / 0.242 |
| `open` | 0.415 / 0.610 | 0.572 / 0.798 | 0.435 / 0.619 |
| `api_key` | 0.815 / 1.057 | 1.294 / 1.697 | 0.824 / 1.072 |
| `jwt` | 0.477 / 0.665 | 0.805 / 1.065 | 0.492 / 0.681 |
| `open_experiment` (1000/s) | 0.334 / 0.475 | 0.396 / 0.582 | 0.356 / 0.518 |

Run 48112444649 predates the Phase 5 gateway hardening (body cap, timeouts, header stripping); the later two
include it. Differences between the two Intel runs are within a few hundredths of a millisecond; the AMD runner
was slower across the board.

## Reproduce

Against a running, seeded stack (`make up`, `make seed`):

```bash
make bench
```

It builds its own environment through the API (never through the database), runs every scenario, writes
`tests/performance/results/<date>-<sha>.json` and prints the summary above. Results on a laptop will differ
from CI; compare runs on the same machine only.
