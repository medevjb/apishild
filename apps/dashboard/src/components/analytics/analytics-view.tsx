"use client";

import {
  keepPreviousData,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";
import {
  ActivityIcon,
  GaugeIcon,
  RefreshCwIcon,
  TimerIcon,
  TriangleAlertIcon,
  UserXIcon,
} from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import {
  Bar,
  BarChart,
  CartesianGrid,
  Cell,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts";

import {
  ResourceTable,
  resourceColumnHelper,
  type ResourceColumn,
} from "@/components/data-table/resource-table";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import {
  EnvironmentGate,
  EnvironmentName,
} from "@/components/gateway/environment-gate";
import { LiteralText } from "@/components/telemetry/literal-text";
import {
  RangeSelect,
  TelemetryNotice,
  WindowLabel,
} from "@/components/telemetry/telemetry-parts";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api/endpoints";
import type {
  Environment,
  EnvironmentMetrics,
  MetricGroup,
  StatusClass,
} from "@/lib/api/types";
import {
  latencyRows,
  latencySummary,
  mainSeries,
  metricsQuery,
  trafficRows,
  trafficSummary,
} from "@/lib/metrics";
import { queryKeys } from "@/lib/queries";
import {
  STATUS_CLASSES,
  STATUS_CLASS_COLORS,
  STATUS_CLASS_LABELS,
  formatCount,
  formatDurationMs,
  formatPercent,
  granularityLabel,
  notEnoughDataText,
  type RangePreset,
} from "@/lib/telemetry";

import { ChartPanel, DataGrid } from "./chart-panel";
import { KpiTile, PercentileTile } from "./kpi";
import {
  LatencyChart,
  LatencyTable,
  TrafficChart,
  TrafficTable,
} from "./metric-charts";

export function AnalyticsView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>
        {(environment) => (
          <Analytics key={environment.id} environment={environment} />
        )}
      </EnvironmentGate>
    </div>
  );
}

function Analytics({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const queryClient = useQueryClient();
  const [range, setRange] = useState<RangePreset>("1h");
  // One window for every request on the page, re-resolved on range change or refresh.
  const [anchor, setAnchor] = useState(() => Date.now());

  const overallQuery = metricsQuery(range, anchor);
  const routesQuery = metricsQuery(range, anchor, { group_by: "route" });

  const overall = useQuery({
    queryKey: queryKeys.metrics(environment.id, overallQuery),
    queryFn: ({ signal }) =>
      api.getEnvironmentMetrics(environment.id, overallQuery, signal),
    placeholderData: keepPreviousData,
  });
  const byRoute = useQuery({
    queryKey: queryKeys.metrics(environment.id, routesQuery),
    queryFn: ({ signal }) =>
      api.getEnvironmentMetrics(environment.id, routesQuery, signal),
    placeholderData: keepPreviousData,
  });

  const refresh = () => {
    setAnchor(Date.now());
    void queryClient.invalidateQueries({
      queryKey: ["environments", environment.id, "metrics"],
    });
  };

  const metrics = overall.data?.data;
  const fetching = overall.isFetching || byRoute.isFetching;

  return (
    <>
      <PageHeader
        title="Analytics"
        description={
          <>
            Counts, error rates and latency from real gateway traffic in{" "}
            <EnvironmentName environment={environment} />.
          </>
        }
        actions={
          <div className="flex items-end gap-2">
            <RangeSelect
              id="analytics-range"
              value={range}
              onChange={(next) => {
                setRange(next);
                setAnchor(Date.now());
              }}
              className="w-44"
            />
            <Button
              type="button"
              variant="outline"
              onClick={refresh}
              disabled={fetching}
              aria-label="Refresh analytics"
            >
              <RefreshCwIcon
                className={
                  fetching
                    ? "animate-spin motion-reduce:animate-none"
                    : undefined
                }
                aria-hidden
              />
              <span className="hidden sm:inline">Refresh</span>
            </Button>
          </div>
        }
      />

      {metrics ? (
        <WindowLabel
          from={metrics.from}
          to={metrics.to}
          suffix={granularityLabel(metrics.granularity)}
        />
      ) : null}
      <TelemetryNotice status={overall.data?.meta.telemetry} />

      {overall.isError ? (
        <ErrorState
          error={overall.error}
          onRetry={() => void overall.refetch()}
          role={role}
          title="Could not load metrics"
        />
      ) : (
        <AnalyticsBody
          environment={environment}
          metrics={metrics}
          loading={overall.isPending}
        />
      )}

      {overall.isError ? null : (
        <RouteBreakdown
          groups={byRoute.data?.data.groups}
          minSamples={byRoute.data?.data.min_samples ?? 100}
          loading={byRoute.isPending}
          error={byRoute.isError ? byRoute.error : null}
          onRetry={() => void byRoute.refetch()}
          environment={environment}
        />
      )}

      {metrics ? <BucketNote metrics={metrics} /> : null}
    </>
  );
}

function AnalyticsBody({
  environment,
  metrics,
  loading,
}: {
  environment: Environment;
  metrics: EnvironmentMetrics | undefined;
  loading: boolean;
}) {
  const totals = metrics?.totals;
  const minSamples = metrics?.min_samples ?? 100;
  const noTraffic = totals?.requests === 0;
  const granularitySeconds = metrics?.granularity_seconds ?? 60;
  const points = metrics ? mainSeries(metrics) : [];
  const traffic = trafficRows(points, granularitySeconds);
  const latency = latencyRows(points, granularitySeconds);

  return (
    <>
      {noTraffic ? (
        <EmptyState
          title="No traffic in this time range."
          description={
            <>
              Analytics count only real requests through the gateway; nothing is
              seeded. Publish a configuration and send requests to{" "}
              <code className="font-mono">
                http://{environment.gateway_hostname}:8080
              </code>
              , then refresh.
            </>
          }
        />
      ) : null}

      <ul
        aria-label="Totals for the time range"
        className="grid grid-cols-2 gap-3 xl:grid-cols-4"
      >
        <KpiTile
          label="Requests"
          icon={ActivityIcon}
          loading={loading}
          value={formatCount(totals?.requests)}
          sub="Including gateway denials (401, 403, 429)"
        />
        <KpiTile
          label="Error rate"
          icon={TriangleAlertIcon}
          loading={loading}
          value={formatPercent(totals?.error_rate)}
          sub={
            totals
              ? `${formatCount(totals.errors)} with 5xx or no response`
              : undefined
          }
        />
        <KpiTile
          label="4xx rate"
          icon={UserXIcon}
          loading={loading}
          value={formatPercent(totals?.client_error_rate)}
          sub={
            totals
              ? `${formatCount(totals.client_errors)} client errors, not counted as errors`
              : undefined
          }
        />
        <KpiTile
          label="Mean latency"
          icon={TimerIcon}
          loading={loading}
          value={formatDurationMs(totals?.mean_ms)}
          sub="Exact mean of logged durations"
        />
        <PercentileTile
          label="p50 latency"
          icon={GaugeIcon}
          loading={loading}
          percentile={totals?.latency.p50}
          minSamples={minSamples}
        />
        <PercentileTile
          label="p95 latency"
          icon={GaugeIcon}
          loading={loading}
          percentile={totals?.latency.p95}
          minSamples={minSamples}
        />
        <PercentileTile
          label="p99 latency"
          icon={GaugeIcon}
          loading={loading}
          percentile={totals?.latency.p99}
          minSamples={minSamples}
        />
      </ul>

      <div className="grid gap-3 xl:grid-cols-2">
        <ChartPanel
          title="Requests over time"
          unit={`Requests per ${granularityLabel(metrics?.granularity ?? "1m").replace(" buckets", "")} bucket, stacked by status`}
          summary={trafficSummary(traffic)}
          loading={loading}
          empty={noTraffic}
          chart={
            <TrafficChart
              rows={traffic}
              granularitySeconds={granularitySeconds}
            />
          }
          table={
            <TrafficTable
              rows={traffic}
              granularitySeconds={granularitySeconds}
            />
          }
        />
        <ChartPanel
          title="Latency percentiles"
          unit={`Milliseconds; a bucket shows p50/p95/p99 only with at least ${minSamples} requests`}
          summary={latencySummary(latency, minSamples)}
          loading={loading}
          empty={noTraffic}
          chart={
            <LatencyChart
              rows={latency}
              granularitySeconds={granularitySeconds}
            />
          }
          table={<LatencyTable rows={latency} minSamples={minSamples} />}
        />
      </div>

      <StatusClassPanel metrics={metrics} loading={loading} />
    </>
  );
}

function StatusClassPanel({
  metrics,
  loading,
}: {
  metrics: EnvironmentMetrics | undefined;
  loading: boolean;
}) {
  const totals = metrics?.totals;
  const rows = STATUS_CLASSES.map((statusClass) => ({
    statusClass,
    label: STATUS_CLASS_LABELS[statusClass],
    count: totals?.by_status_class[statusClass] ?? 0,
    share:
      totals && totals.requests > 0
        ? (totals.by_status_class[statusClass] ?? 0) / totals.requests
        : null,
  }));
  const top = rows.reduce(
    (best, r) => (r.count > best.count ? r : best),
    rows[0],
  );
  return (
    <ChartPanel
      title="Status classes"
      unit="Exact request counts per status class"
      summary={
        totals && totals.requests > 0
          ? `Most requests were ${top.label} (${formatPercent(top.share)}).`
          : undefined
      }
      loading={loading}
      empty={totals?.requests === 0}
      chart={
        <BarChart
          responsive
          layout="vertical"
          style={{ width: "100%", height: Math.max(200, rows.length * 36) }}
          data={rows}
          margin={{ top: 0, right: 16, bottom: 0, left: 0 }}
        >
          <CartesianGrid horizontal={false} stroke="var(--border)" />
          <XAxis
            type="number"
            allowDecimals={false}
            tick={{ fontSize: 12, fill: "var(--text-muted)" }}
            domain={[0, "auto"]}
          />
          <YAxis
            type="category"
            dataKey="label"
            width={128}
            interval={0} // every status class keeps its label; Recharts would otherwise skip some
            tick={{ fontSize: 12, fill: "var(--text-muted)" }}
            tickLine={false}
          />
          <Tooltip
            cursor={{ fill: "var(--surface-3)", opacity: 0.5 }}
            contentStyle={{
              background: "var(--popover)",
              border: "1px solid var(--border)",
              borderRadius: 6,
              fontSize: 12,
            }}
            formatter={(value) => [
              `${formatCount(Number(value))} requests`,
              "Count",
            ]}
          />
          <Bar
            dataKey="count"
            name="Requests"
            isAnimationActive={false}
            radius={[0, 2, 2, 0]}
          >
            {rows.map((r) => (
              <Cell
                key={r.statusClass}
                fill={STATUS_CLASS_COLORS[r.statusClass as StatusClass]}
              />
            ))}
          </Bar>
        </BarChart>
      }
      table={
        <DataGrid
          caption="Requests by status class"
          headers={[
            { label: "Status class" },
            { label: "Requests", numeric: true },
            { label: "Share", numeric: true },
          ]}
          rows={rows.map((r) => ({
            key: r.statusClass,
            cells: [r.label, formatCount(r.count), formatPercent(r.share)],
          }))}
        />
      }
    />
  );
}

const routeHelper = resourceColumnHelper<MetricGroup>();
const NO_GROUPS: MetricGroup[] = [];

function RouteBreakdown({
  groups,
  minSamples,
  loading,
  error,
  onRetry,
  environment,
}: {
  groups: MetricGroup[] | undefined;
  minSamples: number;
  loading: boolean;
  error: unknown;
  onRetry: () => void;
  environment: Environment;
}) {
  const columns = useMemo<ResourceColumn<MetricGroup>[]>(
    () => [
      routeHelper.display({
        id: "route",
        header: "Route",
        cell: (info) => {
          const route = info.row.original.route;
          return (
            <span className="flex min-w-0 flex-col items-end md:items-start">
              {route.deleted ? (
                <span>
                  {route.name}{" "}
                  <span className="text-xs text-text-muted">(deleted)</span>
                </span>
              ) : (
                <Link
                  href={`/requests?route_id=${encodeURIComponent(route.id)}`}
                  className="underline-offset-4 hover:underline"
                >
                  {route.name}
                </Link>
              )}
              <LiteralText
                value={route.path}
                className="text-xs text-text-muted"
              />
            </span>
          );
        },
      }),
      routeHelper.display({
        id: "requests",
        header: "Requests",
        meta: { align: "right" },
        cell: (info) => (
          <span className="tabular-nums">
            {formatCount(info.row.original.totals.requests)}
          </span>
        ),
      }),
      routeHelper.display({
        id: "error_rate",
        header: "Error rate",
        meta: { align: "right" },
        cell: (info) => (
          <span className="tabular-nums">
            {formatPercent(info.row.original.totals.error_rate)}
          </span>
        ),
      }),
      routeHelper.display({
        id: "client_error_rate",
        header: "4xx rate",
        meta: { align: "right" },
        cell: (info) => (
          <span className="tabular-nums">
            {formatPercent(info.row.original.totals.client_error_rate)}
          </span>
        ),
      }),
      routeHelper.display({
        id: "p95",
        header: "p95",
        meta: { align: "right" },
        cell: (info) => {
          const p95 = info.row.original.totals.latency.p95;
          return p95.value_ms === null ? (
            <span className="text-xs text-text-muted">
              {notEnoughDataText(minSamples)}
            </span>
          ) : (
            <span className="tabular-nums">
              {formatDurationMs(p95.value_ms)}
            </span>
          );
        },
      }),
    ],
    [minSamples],
  );

  return (
    <section aria-labelledby="route-breakdown-heading" className="space-y-3">
      <div className="space-y-0.5">
        <h2 id="route-breakdown-heading" className="text-base font-medium">
          Routes
        </h2>
        <p className="text-xs text-text-muted">
          Routes with traffic in this window, most requests first. Select a
          route to inspect its requests.
        </p>
      </div>
      {error ? (
        <ErrorState
          error={error}
          onRetry={onRetry}
          title="Could not load the route breakdown"
        />
      ) : groups && groups.length === 0 ? (
        <EmptyState title="No route had traffic in this time range." />
      ) : (
        <ResourceTable
          caption={`Traffic by route in ${environment.name}`}
          columns={columns}
          rows={groups ?? NO_GROUPS}
          rowKey={(g) => g.route.id}
          loading={loading}
          skeletonRows={3}
        />
      )}
    </section>
  );
}

function BucketNote({ metrics }: { metrics: EnvironmentMetrics }) {
  const bounds = metrics.boundary_set.upper_bounds_ms;
  return (
    <details className="rounded-lg border bg-surface-1 p-3 text-sm">
      <summary className="cursor-pointer font-medium">
        How percentiles are estimated
      </summary>
      <div className="mt-2 space-y-2 text-text-muted">
        <p>
          Latency is counted in fixed histogram buckets (boundary set v
          {metrics.boundary_set.version}). Percentiles are interpolated inside
          the bucket that holds the rank, so an estimate is only as precise as
          that bucket&apos;s width; the tiles above show the bucket each
          estimate came from. Below {metrics.min_samples} requests no percentile
          is shown. Durations above{" "}
          {formatDurationMs(bounds[bounds.length - 1])} fall in an overflow
          bucket with no upper bound.
        </p>
        <p className="font-mono text-xs break-words">
          Bucket upper bounds:{" "}
          {bounds.map((b) => formatDurationMs(b)).join(", ")}
        </p>
        <p>
          The mean is exact. Error rate counts 5xx responses and requests
          without a response; 4xx is reported separately.
        </p>
      </div>
    </details>
  );
}
