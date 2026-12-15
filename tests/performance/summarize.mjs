#!/usr/bin/env node
// Turns the raw output of one benchmark run into tests/performance/results/<run>.json and a
// markdown summary on stdout. Every number comes from k6's per-request data points
// (--out json) and from `docker stats` snapshots; nothing is estimated or typed in.
//
//   node tests/performance/summarize.mjs <raw-dir> <result-json>
//
// <raw-dir> holds: meta.json (written by scripts/benchmark.sh), <scenario>.json.gz (k6 points),
// <scenario>.exit (k6 exit code), <scenario>-stats.jsonl (docker stats snapshots).
//
// Percentiles use the nearest-rank method over every measured request (no histogram buckets).

import { createReadStream, existsSync, readFileSync, writeFileSync } from "node:fs";
import { createInterface } from "node:readline";
import { createGunzip } from "node:zlib";
import { join } from "node:path";

const [rawDir, resultFile] = process.argv.slice(2);
if (!rawDir || !resultFile) {
  console.error("usage: summarize.mjs <raw-dir> <result-json>");
  process.exit(2);
}

const meta = JSON.parse(readFileSync(join(rawDir, "meta.json"), "utf8"));

function percentile(sorted, p) {
  if (sorted.length === 0) return null;
  const rank = Math.max(1, Math.ceil((p / 100) * sorted.length));
  return sorted[rank - 1];
}

const round = (v, digits = 3) => (v === null || v === undefined || Number.isNaN(v) ? null : Number(v.toFixed(digits)));

async function readPoints(file) {
  const durations = [];
  const statuses = {};
  let failed = 0;
  let failedSamples = 0;
  let dropped = 0;
  let received = 0;
  let sent = 0;
  let first = Infinity;
  let last = -Infinity;
  const counters = file.endsWith("rate_limit.json.gz") ? { rl_ok: 0, rl_429: 0, rl_other: 0, rl_bad_retry_after: 0 } : {};
  const lines = createInterface({ input: createReadStream(file).pipe(createGunzip()), crlfDelay: Infinity });
  for await (const line of lines) {
    if (!line.includes('"Point"')) continue;
    const point = JSON.parse(line);
    if (point.type !== "Point") continue;
    const { metric, data } = point;
    const tags = data.tags ?? {};
    if (metric === "dropped_iterations") {
      if (tags.scenario === "measure") dropped += data.value;
      continue;
    }
    if (tags.scenario !== "measure") continue;
    switch (metric) {
      case "http_req_duration": {
        durations.push(data.value);
        const status = tags.status ?? "0";
        statuses[status] = (statuses[status] ?? 0) + 1;
        const t = Date.parse(data.time);
        if (t < first) first = t;
        if (t > last) last = t;
        break;
      }
      case "http_req_failed":
        failed += data.value;
        failedSamples += 1;
        break;
      case "data_received":
        received += data.value;
        break;
      case "data_sent":
        sent += data.value;
        break;
      case "rl_ok":
      case "rl_429":
      case "rl_other":
      case "rl_bad_retry_after":
        counters[metric] = (counters[metric] ?? 0) + data.value;
        break;
      default:
        break;
    }
  }
  durations.sort((a, b) => a - b);
  return { durations, statuses, failed, failedSamples, dropped, received, sent, first, last, counters };
}

function parseSize(text) {
  const m = /^([\d.]+)\s*([KMGT]?i?B)$/i.exec(text.trim());
  if (!m) return null;
  const units = { B: 1, KB: 1e3, MB: 1e6, GB: 1e9, TB: 1e12, KIB: 1024, MIB: 1024 ** 2, GIB: 1024 ** 3, TIB: 1024 ** 4 };
  return Number(m[1]) * (units[m[2].toUpperCase()] ?? NaN);
}

function readStats(file) {
  if (!existsSync(file)) return { samples: 0, containers: {} };
  const per = {};
  let samples = 0;
  for (const line of readFileSync(file, "utf8").split("\n")) {
    if (!line.trim()) continue;
    const s = JSON.parse(line);
    samples += 1;
    const name = s.Name;
    const cpu = Number(String(s.CPUPerc).replace("%", ""));
    const mem = parseSize(String(s.MemUsage).split("/")[0]);
    const c = (per[name] ??= { cpu: [], mem: [] });
    if (!Number.isNaN(cpu)) c.cpu.push(cpu);
    if (mem !== null && !Number.isNaN(mem)) c.mem.push(mem);
  }
  const containers = {};
  for (const [name, { cpu, mem }] of Object.entries(per)) {
    containers[name] = {
      snapshots: cpu.length,
      cpu_percent_mean: round(cpu.reduce((a, b) => a + b, 0) / (cpu.length || 1), 1),
      cpu_percent_max: round(Math.max(...cpu), 1),
      mem_mib_max: round(Math.max(...mem) / 1024 ** 2, 1),
    };
  }
  return { samples, containers };
}

const scenarios = {};
let correctnessFailed = false;
for (const run of meta.runs) {
  const file = join(rawDir, `${run.scenario}.json.gz`);
  const exitCode = Number(readFileSync(join(rawDir, `${run.scenario}.exit`), "utf8").trim());
  if (!existsSync(file)) {
    scenarios[run.scenario] = { ...run, k6_exit_code: exitCode, error: "no k6 output" };
    correctnessFailed = true;
    continue;
  }
  const p = await readPoints(file);
  const n = p.durations.length;
  const spanS = n > 1 ? (p.last - p.first) / 1000 : null;
  const statsFile = join(rawDir, `${run.scenario}-stats.jsonl`);
  const passed = exitCode === 0;
  if (!passed && run.gating) correctnessFailed = true;
  scenarios[run.scenario] = {
    ...run,
    k6_exit_code: exitCode,
    thresholds_passed: passed,
    requests: n,
    statuses: p.statuses,
    dropped_iterations: p.dropped,
    // Requests completed per second of the measured window (configured duration).
    throughput_rps: round(n / run.measure_seconds, 1),
    observed_span_seconds: round(spanS, 1),
    error_rate: p.failedSamples ? round(p.failed / p.failedSamples, 6) : null,
    latency_ms: {
      p50: round(percentile(p.durations, 50)),
      p95: round(percentile(p.durations, 95)),
      p99: round(percentile(p.durations, 99)),
      mean: n ? round(p.durations.reduce((a, b) => a + b, 0) / n) : null,
      max: n ? round(p.durations[n - 1]) : null,
    },
    bytes_received_per_request: n ? round(p.received / n, 1) : null,
    bytes_sent_per_request: n ? round(p.sent / n, 1) : null,
    ...(Object.keys(p.counters).length ? { rate_limit: { ...p.counters, limit: run.rl_limit, window_seconds: run.rl_window_seconds } } : {}),
    docker_stats: readStats(statsFile),
  };
}

const result = { ...meta, runs: undefined, scenarios, correctness_passed: !correctnessFailed };
writeFileSync(resultFile, `${JSON.stringify(result, null, 2)}\n`);

// ---- markdown on stdout ----
const out = [];
const m = meta.machine;
out.push(`## APIShield gateway benchmark — ${meta.run_id}`);
out.push("");
out.push(`Commit \`${meta.commit}\`, ${meta.started_at}. k6 \`${meta.k6_image}\` on the \`${meta.network}\` network (${meta.network_note}).`);
out.push(`Machine: ${m.cpus} CPUs (${m.cpu_model}), ${m.mem_total_mib} MiB RAM, ${m.os}; Docker ${m.docker_version}, Compose ${m.compose_version}.`);
out.push("Load: constant arrival rate, warm-up excluded; percentiles are nearest-rank over every measured request.");
out.push("");
out.push("| Scenario | Target rate | Requests | Throughput (req/s) | Error rate | p50 ms | p95 ms | p99 ms | Max ms | Dropped | Thresholds |");
out.push("|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|");
for (const [name, s] of Object.entries(scenarios)) {
  if (s.error) {
    out.push(`| ${name} | ${s.rate} | — | — | — | — | — | — | — | — | ${s.error} |`);
    continue;
  }
  const verdict = s.thresholds_passed ? "pass" : s.gating ? "**FAIL**" : `exit ${s.k6_exit_code} (not gating)`;
  const er = s.error_rate === null ? "—" : `${(s.error_rate * 100).toFixed(3)}%`;
  out.push(`| ${name} | ${s.rate}/s | ${s.requests} | ${s.throughput_rps} | ${er} | ${s.latency_ms.p50} | ${s.latency_ms.p95} | ${s.latency_ms.p99} | ${s.latency_ms.max} | ${s.dropped_iterations} | ${verdict} |`);
}
const rl = scenarios.rate_limit?.rate_limit;
if (rl) {
  out.push("");
  out.push(`Rate limit: limit ${rl.limit} per ${rl.window_seconds} s; observed ${rl.rl_ok} × 200, ${rl.rl_429} × 429, ${rl.rl_other} other, ${rl.rl_bad_retry_after} invalid Retry-After.`);
}
out.push("");
out.push("Peak container CPU % / memory MiB per scenario (docker stats, one snapshot every ~5 s):");
out.push("");
for (const [name, s] of Object.entries(scenarios)) {
  const c = s.docker_stats?.containers ?? {};
  const top = Object.entries(c)
    .sort((a, b) => (b[1].cpu_percent_max ?? 0) - (a[1].cpu_percent_max ?? 0))
    .slice(0, 6)
    .map(([k, v]) => `${k.replace(/^apishield[-_]/, "")} ${v.cpu_percent_max}% / ${v.mem_mib_max} MiB`)
    .join(", ");
  out.push(`- ${name}: ${top || "no snapshots"}`);
}
out.push("");
out.push(`Correctness: ${correctnessFailed ? "**FAILED**" : "all gating thresholds passed"}. Raw data: \`${meta.raw_dir}\`.`);
console.log(out.join("\n"));
process.exit(correctnessFailed ? 1 : 0);
