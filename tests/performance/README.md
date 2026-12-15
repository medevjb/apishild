# Gateway benchmarks (k6)

PRD §12 asks for a k6 baseline that records the machine, versions, payload size, concurrency,
a gateway and a direct-upstream baseline, throughput, error rate and p50/p95/p99, with
1,000 RPS treated as an experiment, not a promise. This directory holds that benchmark.
**No result in this file:** every number is produced by `scripts/benchmark.sh` and must be
quoted from its output (CI log or `results/<run>.json`), never typed in.

## What runs

| Scenario | Request | What it measures | Correctness thresholds (fail the run) |
|---|---|---|---|
| `upstream_direct` | `GET upstream-rest-a:8080/v1/items`, Envoy bypassed | baseline for the sample upstream | every measured request 200, no failed requests |
| `open` | `GET /open/items` through Envoy, no auth | gateway overhead (routing, header sanitising, access log) | same |
| `api_key` | `GET /keyed/items` + `X-API-Key` | ext_authz → policy service (unix socket) → Redis lookup | same |
| `jwt` | `GET /jwt/items` + RS256 bearer | Envoy `jwt_authn`, inline JWKS | same |
| `rate_limit` | `GET /limited/items`, one consumer | fixed-window limit L per W s (default 300/60 s) at 50 req/s for 20 s, all inside one epoch-aligned window | exactly L × 200, ≥ 1 × 429, 0 other statuses, every `Retry-After` in 1..W |
| `open_experiment` | as `open`, at 1,000 req/s for 30 s | experiment only (PRD §12) | none: error rate is reported, never enforced |
| `open_telemetry_stopped` | as `open`, telemetry receiver stopped | "telemetry never blocks traffic" under load (ADR-0017) | every measured request 200 |

All scenarios use k6's `constant-arrival-rate` executor (an open model: arrivals do not slow
down when latency rises), a warm-up scenario at half the rate (15 s) and a measured scenario
(default 200 req/s for 60 s). Only the measured scenario counts. Latency is reported, never
asserted: the latency thresholds in `k6/gateway.js` are always true and exist only so that
k6's end-of-test summary shows the measured-phase submetrics.

Numbers come from k6's per-request data points (`--out json`, gzipped), not from k6's
summary: `summarize.mjs` computes nearest-rank p50/p95/p99 over every measured request,
throughput (measured requests / configured duration), error rate (`http_req_failed`), status
counts, dropped iterations and bytes per request. `docker stats` is sampled every ~5 s during
each scenario; the report keeps mean/max CPU % and max memory per container.

### Where k6 runs: the compose `edge` network (default)

k6 runs from the pinned image `grafana/k6:2.4.0` as a throwaway container on the compose
`edge` network and calls `envoy:8080` directly. The alternative, `--network host` against the
published `127.0.0.1:8080`, routes every request through Docker's loopback port forwarding
(`docker-proxy` with the default userland proxy) and so adds a hop that is part of Docker, not
of APIShield. On the edge network the direct-upstream baseline is symmetric: the same image,
container-to-container over a bridge (the upstream run joins the internal `upstreams` network
instead, because upstreams publish nothing). `BENCH_NETWORK=host` is kept for a "what a local
client sees" comparison.

Everything shares one machine (k6, Envoy, the policy service, Redis, Postgres, the telemetry
receiver, Laravel). Treat the results as a relative baseline for this machine and these
versions, not as a capacity claim.

## Fixture

`setup.mjs` builds a dedicated environment through the real API the same way the Phase 3/4
Playwright specs do: it signs in as `owner@acme.test` through the dashboard's same-origin
proxy (`/sanctum/csrf-cookie`, `POST /api/v1/auth/login`), creates environment `bench-<hex>`,
a one-target REST service (`upstream-rest-a`), two consumers with one key each, a rate-limit
policy, an inline-JWKS issuer (RSA key pair generated per run), four routes, publishes and
checks each route once through Envoy. No database writes.

The secrets (two API keys, one signed JWT valid for 2 h) go to `.state/bench.json` (mode
0600, ignored by `tests/performance/.gitignore`). `scripts/benchmark.sh` revokes both keys and
deletes the file on exit (`setup.mjs --teardown`).

## Running

```sh
make up && make seed        # the stack, seeded
scripts/benchmark.sh        # ≈ 9 min; Docker, Node ≥ 20, jq, curl
```

Knobs: `BENCH_RATE` (200), `BENCH_WARMUP` (15s), `BENCH_DURATION` (60s),
`BENCH_EXPERIMENT_RATE` (1000; 0 skips), `BENCH_TELEMETRY_STOP` (1; 0 skips),
`BENCH_RL_LIMIT` (300), `BENCH_RL_WINDOW` (60), `BENCH_RL_RATE` (50), `BENCH_RL_DURATION_S` (20),
`BENCH_NETWORK` (edge | host).

Output:
- markdown summary on stdout (also suitable for `$GITHUB_STEP_SUMMARY`);
- `results/<UTC date>T<HHMM>Z-<sha>.json`: machine (CPUs, CPU model, memory, OS, Docker and
  Compose versions), k6 image and version, load settings, per-scenario results and docker stats;
- `results/raw/<run>/` (ignored): k6 points, k6 text output, exit codes, docker stats,
  `docker compose images`.

Exit code: 0 when every gating threshold passed; 1 when one failed (k6 exits 99) or a step
broke. The experiment never fails the run.

## Integration for the lead

These files are outside this agent's ownership; apply them as-is.

### 1. `.gitignore` (root)

```gitignore
# Portfolio screenshots and the demo video (CI artifact, not committed)
tests/e2e/screenshots/
```

(`tests/performance/.gitignore` already ignores `.state/` and `results/raw/`. If you prefer it
at the root, add `tests/performance/.state/` and `tests/performance/results/raw/`.)

### 2. `Makefile`

Add `bench` to `.PHONY` and:

```make
bench: ## k6 gateway benchmark against the running, seeded stack (≈ 9 min)
	./scripts/benchmark.sh
```

### 3. CI: upload the screenshots from the existing `stack` job

`tests/e2e/specs/zz-screenshots.spec.ts` runs inside the existing "Playwright (real stack)"
step (it sorts after the phase specs). Add right after that step (before the canary step):

```yaml
      - uses: actions/upload-artifact@cf430e030ddbb5b0abf93d22962f4752f3646cd9 # v7.0.2
        if: always()
        with:
          name: screenshots
          path: tests/e2e/screenshots
          if-no-files-found: error
          retention-days: 14
```

Optional demo video: add `E2E_VIDEO: "1"` to that step's `env:` (next to `E2E_BASE_URL`). It
records `tests/e2e/screenshots/video/create-route-publish-inspect.webm` in its own
environment; the artifact above picks it up. GIF, locally from the downloaded artifact:

```sh
ffmpeg -i create-route-publish-inspect.webm \
  -vf "fps=10,scale=960:-1:flags=lanczos,split[a][b];[a]palettegen=stats_mode=diff[p];[b][p]paletteuse=dither=bayer:bayer_scale=5" \
  -loop 0 apishield-demo.gif
```

The stack job's `timeout-minutes: 30` should get headroom: the screenshot spec adds 60
full-page captures (estimate 3–5 min, to be confirmed from the first CI run). Suggest 40.

### 4. CI: new `benchmark` job

A separate job so benchmark load never shares a runner with the gate specs. Paste under
`jobs:` (after `stack`). It fails only on correctness thresholds.

```yaml
  # ------------------------------------------------------------- benchmark
  benchmark:
    name: stack / k6 benchmark
    runs-on: ubuntu-24.04
    timeout-minutes: 40
    steps:
      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1

      - uses: actions/setup-node@8fccf151e3ba8038c300f83b40c8fd1e94f9c5ce # v7.2.0
        with:
          node-version: ${{ env.NODE_VERSION }}

      - name: Generate local secrets (.env, Redis ACL)
        run: ./scripts/setup-secrets.sh

      - name: Build and start the stack
        run: docker compose up -d --build

      - name: Wait for healthy services
        run: ./scripts/wait-healthy.sh 300

      - name: Seed demo tenants
        run: docker compose exec -T backend php artisan db:seed --force

      - name: k6 benchmark (setup → k6 → results)
        run: ./scripts/benchmark.sh | tee -a "$GITHUB_STEP_SUMMARY"

      - uses: actions/upload-artifact@cf430e030ddbb5b0abf93d22962f4752f3646cd9 # v7.0.2
        if: always()
        with:
          name: benchmark-results
          path: |
            tests/performance/results/*.json
            tests/performance/results/raw/**/*.txt
            tests/performance/results/raw/**/*.exit
            tests/performance/results/raw/**/*.jsonl
            tests/performance/results/raw/**/meta.json
          if-no-files-found: error
          retention-days: 30

      - name: Service logs on failure
        if: failure()
        run: docker compose logs --no-color --tail=300

      - name: Tear down (CI runner only)
        if: always()
        run: docker compose down -v --remove-orphans
```

`./scripts/benchmark.sh | tee` relies on the default `bash -e -o pipefail` shell of GitHub
steps, so a correctness failure still fails the step. The raw k6 `*.json.gz` points are left
out of the artifact (size); the `.txt` files hold k6's own end-of-test summary for
cross-checking.

Then add `benchmark` to `ci-success.needs` once the first run is green (it is correctness-only,
so it is safe to gate on; until then leave it out so a first-run harness bug does not block
unrelated merges).

### 5. Docs

Quote numbers only from a CI run's step summary or `benchmark-results` artifact, with the
run id and commit (PRD §12, §13). Optional: copy the run's `results/<run>.json` into the
repository as evidence.

## What is proven locally vs. only in CI

Docker is not installed on the development Mac, so locally only static checks ran:
`node --check` on the three ES modules (k6 script, setup, summarizer), a summarizer run on
synthetic input to exercise its code paths (output discarded), `bash -n scripts/benchmark.sh`
and `npx tsc --noEmit -p tests/e2e`. Everything that needs the stack (the fixture, k6 itself,
the thresholds, the docker stats sampling, the screenshots) is proven only by CI.
