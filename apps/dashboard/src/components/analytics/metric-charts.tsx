"use client";

import type { ReactNode } from "react";
import { Bar, BarChart, CartesianGrid, Legend, Line, LineChart, Tooltip, XAxis, YAxis } from "recharts";

import { formatUtc } from "@/lib/format";
import { bucketEnd, type LatencyRow, type TrafficRow } from "@/lib/metrics";
import { formatCount, formatDurationMs, notEnoughDataText } from "@/lib/telemetry";

import { DataGrid } from "./chart-panel";

/**
 * Recharts views of API metric points. Status series use status tokens (DESIGN_SYSTEM §2.8);
 * percentile lines use the categorical palette with dashes for p99. Counts start at 0.
 */

const AXIS = { fontSize: 12, fill: "var(--text-muted)" };
const CHART_STYLE = { width: "100%", height: 224 } as const;

/**
 * Recharts colours legend labels with the series colour, which is below 4.5:1 for some series in the
 * light theme. The swatch keeps the colour; the label uses the body text colour.
 */
const legendLabel = (value: ReactNode) => <span className="text-foreground">{value}</span>;

function bucketLabel(payload: ReadonlyArray<{ payload?: unknown }>, granularitySeconds: number): ReactNode {
  const row = payload[0]?.payload as { t?: string } | undefined;
  if (!row?.t) return null;
  return `${formatUtc(row.t)} to ${formatUtc(bucketEnd(row.t, granularitySeconds)).slice(11)}`;
}

const tooltipStyle = {
  contentStyle: {
    background: "var(--popover)",
    border: "1px solid var(--border)",
    borderRadius: 6,
    fontSize: 12,
    color: "var(--popover-foreground)",
  },
  labelStyle: { color: "var(--text-muted)", marginBottom: 4 },
};

export const TRAFFIC_SERIES = [
  { key: "ok", label: "1xx–3xx", color: "var(--success)" },
  { key: "clientErrors", label: "4xx", color: "var(--warning)" },
  { key: "errors", label: "5xx and no response", color: "var(--danger)" },
] as const;

export function TrafficChart({ rows, granularitySeconds }: { rows: TrafficRow[]; granularitySeconds: number }) {
  return (
    <BarChart responsive style={CHART_STYLE} data={rows} margin={{ top: 4, right: 8, bottom: 0, left: 0 }} barCategoryGap="15%">
      <CartesianGrid vertical={false} stroke="var(--border)" />
      <XAxis dataKey="label" tick={AXIS} tickLine={false} axisLine={{ stroke: "var(--border)" }} minTickGap={24} />
      <YAxis tick={AXIS} tickLine={false} axisLine={false} allowDecimals={false} width={44} domain={[0, "auto"]} />
      <Tooltip
        {...tooltipStyle}
        cursor={{ fill: "var(--surface-3)", opacity: 0.5 }}
        labelFormatter={(_label, payload) => bucketLabel(payload, granularitySeconds)}
        formatter={(value, name) => [`${formatCount(Number(value))} requests`, name]}
      />
      <Legend iconType="square" wrapperStyle={{ fontSize: 12 }} formatter={legendLabel} />
      {TRAFFIC_SERIES.map((s) => (
        <Bar key={s.key} dataKey={s.key} name={s.label} stackId="status" fill={s.color} isAnimationActive={false} />
      ))}
    </BarChart>
  );
}

export function TrafficTable({ rows, granularitySeconds }: { rows: TrafficRow[]; granularitySeconds: number }) {
  return (
    <DataGrid
      caption="Requests per bucket by status (counts)"
      headers={[
        { label: "Bucket start (UTC)" },
        { label: "Requests", numeric: true },
        { label: "1xx–3xx", numeric: true },
        { label: "4xx", numeric: true },
        { label: "5xx and no response", numeric: true },
      ]}
      rows={rows.map((r) => ({
        key: r.t,
        cells: [
          <time key="t" dateTime={r.t} title={`${granularitySeconds} s bucket`}>
            {formatUtc(r.t)}
          </time>,
          formatCount(r.requests),
          formatCount(r.ok),
          formatCount(r.clientErrors),
          formatCount(r.errors),
        ],
      }))}
    />
  );
}

export const LATENCY_SERIES = [
  { key: "p50", label: "p50", color: "var(--chart-1)", dash: undefined },
  { key: "p95", label: "p95", color: "var(--chart-2)", dash: undefined },
  { key: "p99", label: "p99", color: "var(--chart-3)", dash: "5 3" },
] as const;

export function LatencyChart({ rows, granularitySeconds }: { rows: LatencyRow[]; granularitySeconds: number }) {
  return (
    <LineChart responsive style={CHART_STYLE} data={rows} margin={{ top: 4, right: 8, bottom: 0, left: 0 }}>
      <CartesianGrid vertical={false} stroke="var(--border)" />
      <XAxis dataKey="label" tick={AXIS} tickLine={false} axisLine={{ stroke: "var(--border)" }} minTickGap={24} />
      <YAxis
        tick={AXIS}
        tickLine={false}
        axisLine={false}
        width={44}
        domain={[0, "auto"]}
        tickFormatter={(v: number) => String(Number(v.toFixed(2)))}
      />
      <Tooltip
        {...tooltipStyle}
        labelFormatter={(_label, payload) => bucketLabel(payload, granularitySeconds)}
        formatter={(value, name) => [value === null || value === undefined ? "Not enough data" : formatDurationMs(Number(value)), name]}
      />
      <Legend iconType="plainline" wrapperStyle={{ fontSize: 12 }} formatter={legendLabel} />
      {LATENCY_SERIES.map((s) => (
        <Line
          key={s.key}
          dataKey={s.key}
          name={s.label}
          stroke={s.color}
          strokeWidth={1.5}
          strokeDasharray={s.dash}
          dot={false}
          connectNulls={false}
          isAnimationActive={false}
        />
      ))}
    </LineChart>
  );
}

export function LatencyTable({ rows, minSamples }: { rows: LatencyRow[]; minSamples: number }) {
  const cell = (value: number | null) => (value === null ? <span className="text-text-muted">{notEnoughDataText(minSamples)}</span> : formatDurationMs(value));
  return (
    <DataGrid
      caption="Latency percentiles per bucket (milliseconds)"
      headers={[
        { label: "Bucket start (UTC)" },
        { label: "Requests", numeric: true },
        { label: "p50", numeric: true },
        { label: "p95", numeric: true },
        { label: "p99", numeric: true },
      ]}
      rows={rows.map((r) => ({
        key: r.t,
        cells: [<time key="t" dateTime={r.t}>{formatUtc(r.t)}</time>, formatCount(r.requests), cell(r.p50), cell(r.p95), cell(r.p99)],
      }))}
    />
  );
}
