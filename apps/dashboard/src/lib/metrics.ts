import type { EnvironmentMetrics, MetricPoint, QueryOf } from "@/lib/api/types";
import { formatBucket, formatCount, formatDurationMs, resolveWindow, type RangePreset } from "@/lib/telemetry";

/** Chart rows derived from `EnvironmentMetrics` points (docs/API.md §15.5). No values are invented. */

export type MetricsQuery = QueryOf<"getEnvironmentMetrics">;

/** One shared window for every metrics request on a page, so all charts cover the same buckets. */
export function metricsQuery(
  preset: RangePreset,
  anchor: number,
  extra: Partial<MetricsQuery> = {},
): MetricsQuery {
  const { from, to } = resolveWindow(preset, anchor);
  return { from, to, ...extra };
}

export interface TrafficRow {
  t: string;
  label: string;
  /** Requests that were neither 4xx nor errors (1xx, 2xx, 3xx). */
  ok: number;
  clientErrors: number;
  errors: number;
  requests: number;
}

export function trafficRows(points: MetricPoint[], granularitySeconds: number): TrafficRow[] {
  return points.map((point) => ({
    t: point.t,
    label: formatBucket(point.t, granularitySeconds),
    ok: Math.max(0, point.requests - point.errors - point.client_errors),
    clientErrors: point.client_errors,
    errors: point.errors,
    requests: point.requests,
  }));
}

export interface LatencyRow {
  t: string;
  label: string;
  requests: number;
  p50: number | null;
  p95: number | null;
  p99: number | null;
}

export function latencyRows(points: MetricPoint[], granularitySeconds: number): LatencyRow[] {
  return points.map((point) => ({
    t: point.t,
    label: formatBucket(point.t, granularitySeconds),
    requests: point.requests,
    p50: point.latency.p50.value_ms,
    p95: point.latency.p95.value_ms,
    p99: point.latency.p99.value_ms,
  }));
}

/** End of a bucket that starts at `t`. */
export function bucketEnd(t: string, granularitySeconds: number): string {
  return new Date(new Date(t).getTime() + granularitySeconds * 1000).toISOString();
}

/** The single ungrouped series (`group_by=none`); empty when the response has none. */
export function mainSeries(metrics: EnvironmentMetrics): MetricPoint[] {
  return metrics.series.find((s) => s.status_class === null)?.points ?? metrics.series[0]?.points ?? [];
}

/** One-sentence text summary of the traffic chart (DESIGN_SYSTEM §9). */
export function trafficSummary(rows: TrafficRow[]): string {
  const total = rows.reduce((n, r) => n + r.requests, 0);
  if (total === 0) return "No traffic in this time range.";
  const peak = rows.reduce((best, r) => (r.requests > best.requests ? r : best), rows[0]);
  return `${formatCount(total)} requests in total; peak ${formatCount(peak.requests)} in the bucket starting ${peak.label} UTC.`;
}

export function latencySummary(rows: LatencyRow[], minSamples: number): string {
  const withP95 = rows.filter((r) => r.p95 !== null);
  if (withP95.length === 0) return `No bucket has at least ${minSamples} requests, so no percentile is shown.`;
  const worst = withP95.reduce((best, r) => ((r.p95 ?? 0) > (best.p95 ?? 0) ? r : best), withP95[0]);
  return `Highest p95 ${formatDurationMs(worst.p95)} in the bucket starting ${worst.label} UTC; ${withP95.length} of ${rows.length} buckets had enough samples.`;
}
