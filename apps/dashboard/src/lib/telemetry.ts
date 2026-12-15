import type { MetricGranularity, Percentile, StatusClass, TelemetryStatus } from "@/lib/api/types";
import type { StatusPresentation } from "@/lib/gateway-status";

/**
 * Formatting and window rules for request logs and metrics (docs/API.md §15, DESIGN_SYSTEM §3.4).
 * Every number shown comes from the API; these helpers only format it.
 */

// ---------------------------------------------------------------- units

const integer = new Intl.NumberFormat("en", { maximumFractionDigits: 0 });

export function formatCount(value: number | null | undefined): string {
  return value === null || value === undefined ? "—" : integer.format(value);
}

/** `ms` below 1 s (two decimals below 1 ms, one below 10 ms), `s` with one decimal above. */
export function formatDurationMs(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return "—";
  if (value >= 1000) return `${(value / 1000).toFixed(1)} s`;
  if (value < 1) return `${value.toFixed(2)} ms`;
  if (value < 10) return `${value.toFixed(1)} ms`;
  return `${Math.round(value)} ms`;
}

/** Binary units (`12.3 KiB`). */
export function formatBytes(value: number | null | undefined): string {
  if (value === null || value === undefined) return "—";
  if (value < 1024) return `${value} B`;
  const units = ["KiB", "MiB", "GiB"];
  let scaled = value / 1024;
  let unit = 0;
  while (scaled >= 1024 && unit < units.length - 1) {
    scaled /= 1024;
    unit += 1;
  }
  return `${scaled.toFixed(1)} ${units[unit]}`;
}

/** A 0–1 ratio as a percentage with one decimal; `null` (no requests) as an em dash. */
export function formatPercent(rate: number | null | undefined): string {
  if (rate === null || rate === undefined) return "—";
  return `${(rate * 100).toFixed(1)}%`;
}

// ---------------------------------------------------------------- status classes

export const STATUS_CLASSES: readonly StatusClass[] = ["1xx", "2xx", "3xx", "4xx", "5xx", "none"] as const;

export const STATUS_CLASS_LABELS: Record<StatusClass, string> = {
  "1xx": "1xx informational",
  "2xx": "2xx success",
  "3xx": "3xx redirect",
  "4xx": "4xx client error",
  "5xx": "5xx server error",
  none: "No response",
};

/** CSS colour per class for charts: status series use status tokens (DESIGN_SYSTEM §2.8). */
export const STATUS_CLASS_COLORS: Record<StatusClass, string> = {
  "1xx": "var(--chart-5)",
  "2xx": "var(--success)",
  "3xx": "var(--chart-2)",
  "4xx": "var(--warning)",
  "5xx": "var(--danger)",
  none: "var(--chart-4)",
};

export function statusClassOf(status: number): StatusClass {
  if (status === 0) return "none";
  if (status >= 100 && status < 600) return `${Math.floor(status / 100)}xx` as StatusClass;
  return "none";
}

/** HTTP status in logs (DESIGN_SYSTEM §7): 2xx success, 3xx neutral, 4xx warning, 5xx / none danger. */
export function httpStatusPresentation(status: number, statusClass: StatusClass = statusClassOf(status)): StatusPresentation {
  switch (statusClass) {
    case "2xx":
      return { label: String(status), tone: "success", icon: "check", description: STATUS_CLASS_LABELS["2xx"] };
    case "4xx":
      return { label: String(status), tone: "warning", icon: "alert", description: STATUS_CLASS_LABELS["4xx"] };
    case "5xx":
      return { label: String(status), tone: "danger", icon: "x", description: STATUS_CLASS_LABELS["5xx"] };
    case "none":
      return {
        label: "No response",
        tone: "danger",
        icon: "minus",
        description: "The gateway sent no response (status 0), for example because the client disconnected first.",
      };
    default:
      return { label: String(status), tone: "neutral", icon: "minus", description: STATUS_CLASS_LABELS[statusClass] };
  }
}

// ---------------------------------------------------------------- time windows

export type RangePreset = "15m" | "1h" | "6h" | "24h" | "7d" | "30d";

export const RANGE_PRESETS: readonly { id: RangePreset; label: string; short: string; ms: number }[] = [
  { id: "15m", label: "Last 15 minutes", short: "15 m", ms: 15 * 60_000 },
  { id: "1h", label: "Last hour", short: "1 h", ms: 60 * 60_000 },
  { id: "6h", label: "Last 6 hours", short: "6 h", ms: 6 * 60 * 60_000 },
  { id: "24h", label: "Last 24 hours", short: "24 h", ms: 24 * 60 * 60_000 },
  { id: "7d", label: "Last 7 days", short: "7 d", ms: 7 * 24 * 60 * 60_000 },
  { id: "30d", label: "Last 30 days", short: "30 d", ms: 30 * 24 * 60 * 60_000 },
];

export function isRangePreset(value: unknown): value is RangePreset {
  return typeof value === "string" && RANGE_PRESETS.some((preset) => preset.id === value);
}

export function rangeLabel(preset: RangePreset): string {
  return RANGE_PRESETS.find((p) => p.id === preset)?.label ?? preset;
}

/**
 * A concrete `[from, to)` window ending at `now` (whole seconds, UTC). Request-log cursors are bound
 * to the resolved window (docs/API.md §15.2), so the window is resolved once and kept while paging.
 */
export function resolveWindow(preset: RangePreset, now: number = Date.now()): { from: string; to: string } {
  const ms = RANGE_PRESETS.find((p) => p.id === preset)?.ms ?? RANGE_PRESETS[3].ms;
  const to = Math.floor(now / 1000) * 1000;
  return { from: new Date(to - ms).toISOString(), to: new Date(to).toISOString() };
}

const GRANULARITY_LABELS: Record<MetricGranularity, string> = {
  "1m": "1 min buckets",
  "5m": "5 min buckets",
  "1h": "1 h buckets",
  "1d": "1 day buckets",
};

export function granularityLabel(granularity: MetricGranularity): string {
  return GRANULARITY_LABELS[granularity];
}

/** Axis tick for a bucket start: time of day for windows up to a day, date otherwise (UTC). */
export function formatBucket(iso: string, granularitySeconds: number): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return iso;
  const s = date.toISOString();
  if (granularitySeconds >= 86_400) return s.slice(5, 10);
  if (granularitySeconds >= 3_600) return `${s.slice(5, 10)} ${s.slice(11, 16)}`;
  return s.slice(11, 16);
}

// ---------------------------------------------------------------- percentiles

/** True when the API withheld the estimate (fewer than `min_samples` observations). */
export function isInsufficient(p: Percentile): boolean {
  return p.value_ms === null;
}

/**
 * The bucket that holds the estimate, for "accuracy bounded by bucket width". The overflow bucket
 * has no upper bound (`upper_ms: null`).
 */
export function percentileBounds(p: Percentile): string | null {
  if (p.value_ms === null || p.lower_ms === null) return null;
  if (p.upper_ms === null) return `above ${formatDurationMs(p.lower_ms)} (overflow bucket)`;
  return `between ${formatDurationMs(p.lower_ms)} and ${formatDurationMs(p.upper_ms)}`;
}

export function notEnoughDataText(minSamples: number): string {
  return `Not enough data (n < ${minSamples})`;
}

// ---------------------------------------------------------------- ingestion status

/** Banner text for `meta.telemetry` (docs/API.md §15.4); null when ingestion is healthy. */
export function telemetryNotice(status: TelemetryStatus | undefined): { tone: "warning" | "danger"; title: string; body: string } | null {
  if (!status) return null;
  if (status.status === "unavailable") {
    return {
      tone: "danger",
      title: "Telemetry is not reporting",
      body:
        "The telemetry receiver has not written for more than 90 seconds. Recent requests may be missing until it recovers; traffic through the gateway is not affected.",
    };
  }
  if (status.status === "degraded" || status.loss_detected) {
    return {
      tone: "warning",
      title: "Logs and metrics for this window may be incomplete",
      body: "The telemetry receiver dropped some entries during this time range. Counts here are a lower bound.",
    };
  }
  return null;
}
