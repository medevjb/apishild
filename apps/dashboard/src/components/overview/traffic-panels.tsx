"use client";

import { useQuery } from "@tanstack/react-query";
import { ActivityIcon, GaugeIcon, ServerIcon, TriangleAlertIcon } from "lucide-react";
import Link from "next/link";

import { ChartPanel } from "@/components/analytics/chart-panel";
import { KpiTile, PercentileTile } from "@/components/analytics/kpi";
import { TrafficChart, TrafficTable } from "@/components/analytics/metric-charts";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { MethodBadge } from "@/components/gateway/method-badge";
import { RelativeTime } from "@/components/gateway/time";
import { LiteralText } from "@/components/telemetry/literal-text";
import { HttpStatus, TelemetryNotice } from "@/components/telemetry/telemetry-parts";
import { Skeleton } from "@/components/ui/skeleton";
import { api } from "@/lib/api/endpoints";
import type { Environment } from "@/lib/api/types";
import { mainSeries, trafficRows, trafficSummary } from "@/lib/metrics";
import { queryKeys, useAllServices } from "@/lib/queries";
import { formatCount, formatDurationMs, formatPercent, granularityLabel } from "@/lib/telemetry";

/** Overview uses the last 24 hours of metrics (ADR-0017 item 30) and the newest request logs. */
const OVERVIEW_METRICS = { range: "24h" } as const;
const RECENT_LIMIT = 5;
export const OVERVIEW_REFRESH_MS = 30_000;

export function TrafficPanels({ environment }: { environment: Environment }) {
  const metrics = useQuery({
    queryKey: queryKeys.metrics(environment.id, OVERVIEW_METRICS),
    queryFn: ({ signal }) => api.getEnvironmentMetrics(environment.id, OVERVIEW_METRICS, signal),
    refetchInterval: OVERVIEW_REFRESH_MS,
  });
  const recent = useQuery({
    queryKey: queryKeys.requestLogsPage(environment.id, { limit: RECENT_LIMIT, overview: true }),
    queryFn: ({ signal }) => api.listRequestLogs(environment.id, { limit: RECENT_LIMIT }, signal),
    refetchInterval: OVERVIEW_REFRESH_MS,
  });
  const services = useAllServices(environment.id);

  const data = metrics.data?.data;
  const totals = data?.totals;
  const granularitySeconds = data?.granularity_seconds ?? 300;
  const rows = data ? trafficRows(mainSeries(data), granularitySeconds) : [];
  const noTraffic = totals?.requests === 0;

  return (
    <section aria-labelledby="traffic-heading" className="space-y-3">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="traffic-heading" className="text-base font-medium">
          Traffic, last 24 hours
        </h2>
        <Link href="/analytics" className="text-sm underline-offset-4 hover:underline">
          Analytics
        </Link>
      </div>
      <TelemetryNotice status={metrics.data?.meta.telemetry} />
      {metrics.isError ? (
        <ErrorState error={metrics.error} onRetry={() => void metrics.refetch()} title="Could not load traffic metrics" />
      ) : (
        <ul aria-label="Traffic totals, last 24 hours" className="grid grid-cols-2 gap-3 xl:grid-cols-4">
          <KpiTile
            label="Requests"
            icon={ActivityIcon}
            loading={metrics.isPending}
            value={formatCount(totals?.requests)}
            sub={noTraffic ? "No traffic yet" : "Through the gateway"}
          />
          <KpiTile
            label="Error rate"
            icon={TriangleAlertIcon}
            loading={metrics.isPending}
            value={formatPercent(totals?.error_rate)}
            sub={
              totals
                ? `${formatCount(totals.errors)} errors (5xx or no response) · 4xx ${formatPercent(totals.client_error_rate)}`
                : undefined
            }
          />
          <PercentileTile
            label="p95 latency"
            icon={GaugeIcon}
            loading={metrics.isPending}
            percentile={totals?.latency.p95}
            minSamples={data?.min_samples ?? 100}
          />
          <KpiTile
            label="Services"
            icon={ServerIcon}
            loading={services.isPending}
            value={services.isError ? "—" : formatCount(services.data?.data.length)}
            sub="Configured in this environment"
          />
        </ul>
      )}

      <div className="grid gap-3 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        {metrics.isError ? null : (
          <ChartPanel
            title="Requests over time"
            unit={data ? `Requests per ${granularityLabel(data.granularity).replace(" buckets", "")} bucket, stacked by status · UTC` : undefined}
            summary={trafficSummary(rows)}
            loading={metrics.isPending}
            empty={noTraffic}
            emptyText="No traffic in the last 24 hours"
            chart={<TrafficChart rows={rows} granularitySeconds={granularitySeconds} />}
            table={<TrafficTable rows={rows} granularitySeconds={granularitySeconds} />}
          />
        )}

        <section aria-labelledby="recent-requests-heading" className="min-w-0 space-y-3 rounded-lg border bg-surface-1 p-4">
          <div className="flex items-center justify-between gap-2">
            <h2 id="recent-requests-heading" className="text-base font-medium">
              Recent requests
            </h2>
            <Link href="/requests" className="text-sm underline-offset-4 hover:underline">
              Request inspector
            </Link>
          </div>
          {recent.isPending ? (
            <Skeleton className="h-32 w-full" />
          ) : recent.isError ? (
            <ErrorState error={recent.error} onRetry={() => void recent.refetch()} title="Could not load recent requests" />
          ) : recent.data.data.length === 0 ? (
            <EmptyState
              title="No requests in the last 24 hours."
              description={
                <>
                  Send requests to <code className="font-mono">http://{environment.gateway_hostname}:8080</code>.
                </>
              }
            />
          ) : (
            // In a narrow card the path gets its own full-width line instead of a sliver between the
            // badges (container query: the card is narrow on phones and in the desktop grid alike).
            <ul className="@container divide-y text-dense">
              {recent.data.data.map((log) => (
                <li key={log.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 py-2">
                  <MethodBadge method={log.method} />
                  <LiteralText value={log.path} className="order-1 min-w-0 basis-full @md:order-none @md:basis-0 @md:flex-1" />
                  <HttpStatus status={log.status} statusClass={log.status_class} />
                  <span className="ml-auto w-16 text-right text-xs text-text-muted tabular-nums @md:ml-0">
                    {formatDurationMs(log.duration_ms)}
                  </span>
                  <span className="order-2 w-full text-xs text-text-muted @md:order-none">
                    <RelativeTime iso={log.occurred_at} /> ·{" "}
                    <Link
                      href={`/requests?request_id=${encodeURIComponent(log.request_id)}`}
                      aria-label={`Inspect request ${log.request_id}`}
                      className="underline-offset-4 hover:underline"
                    >
                      Inspect
                    </Link>
                  </span>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </section>
  );
}
