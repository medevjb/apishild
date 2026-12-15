"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";
import { ChevronDownIcon, RefreshCwIcon, SlidersHorizontalIcon } from "lucide-react";
import { useSearchParams } from "next/navigation";
import { useMemo, useState, type ReactNode } from "react";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { CopyButton } from "@/components/feedback/copy-button";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { CompactField } from "@/components/forms/compact-field";
import { fieldA11y } from "@/components/forms/field";
import { NativeSelect } from "@/components/forms/native-select";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { MethodBadge } from "@/components/gateway/method-badge";
import { RelativeTime } from "@/components/gateway/time";
import { useDebounced } from "@/components/services/services-view";
import { ShortId } from "@/components/telemetry/detail-list";
import { LiteralText } from "@/components/telemetry/literal-text";
import { HttpStatus, RangeSelect, TelemetryNotice, WindowLabel } from "@/components/telemetry/telemetry-parts";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { api } from "@/lib/api/endpoints";
import type { Environment, RequestLog } from "@/lib/api/types";
import { queryKeys, useAllConsumers, useAllRoutes } from "@/lib/queries";
import {
  DEFAULT_REQUEST_LOG_FILTERS,
  LOGGED_METHODS,
  REQUEST_LOG_RANGES,
  activeFilterCount,
  buildRequestLogQuery,
  filtersFromSearchParams,
  validateRequestLogFilters,
  type RequestLogFilters,
} from "@/lib/request-log-filters";
import { RANGE_PRESETS, STATUS_CLASSES, STATUS_CLASS_LABELS, formatDurationMs, resolveWindow } from "@/lib/telemetry";
import { cn } from "@/lib/utils";

import { RequestDetailSheet } from "./request-detail-sheet";

export const REQUEST_LOG_PAGE_SIZE = 50;

export function RequestInspectorView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>{(environment) => <RequestInspector key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

const helper = resourceColumnHelper<RequestLog>();
const EMPTY: RequestLog[] = [];
const FILTER_FIELDS_ID = "request-filter-fields";
const RANGE_OPTIONS = RANGE_PRESETS.filter((preset) => REQUEST_LOG_RANGES.includes(preset.id));

function RequestInspector({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const queryClient = useQueryClient();
  const searchParams = useSearchParams();
  const [filters, setFilters] = useState<RequestLogFilters>(() => filtersFromSearchParams(searchParams));
  const [filtersOpen, setFiltersOpen] = useState(false);
  // The window end is fixed at the last filter change or refresh: request-log cursors are bound to
  // the resolved window (docs/API.md §15.2), so paging never drifts while new traffic arrives.
  const [anchor, setAnchor] = useState(() => Date.now());
  const [selected, setSelected] = useState<RequestLog | null>(null);

  const debounced = useDebounced(filters);
  const errors = validateRequestLogFilters(filters);
  const timeWindow = resolveWindow(debounced.range, anchor);
  const baseQuery = buildRequestLogQuery(debounced, timeWindow, { limit: REQUEST_LOG_PAGE_SIZE });
  const filterKey = JSON.stringify(baseQuery);
  const [page, setPage] = useState<{ key: string; cursor: string | null }>({ key: filterKey, cursor: null });
  const cursor = page.key === filterKey ? page.cursor : null;
  const query = cursor ? { ...baseQuery, cursor } : baseQuery;

  const logs = useQuery({
    queryKey: queryKeys.requestLogsPage(environment.id, query),
    queryFn: ({ signal }) => api.listRequestLogs(environment.id, query, signal),
    placeholderData: keepPreviousData,
  });

  const routes = useAllRoutes(environment.id);
  const consumers = useAllConsumers(environment.id);
  const consumerNames = useMemo(() => new Map((consumers.data?.data ?? []).map((c) => [c.id, c.name])), [consumers.data]);

  const update = (patch: Partial<RequestLogFilters>) => {
    setFilters((current) => ({ ...current, ...patch }));
    setAnchor(Date.now());
  };
  const clearFilters = () => {
    setFilters((current) => ({ ...DEFAULT_REQUEST_LOG_FILTERS, range: current.range }));
    setAnchor(Date.now());
  };
  const refresh = () => {
    // A new window end gives a new first page; invalidating also covers a click within the same second.
    setAnchor(Date.now());
    void queryClient.invalidateQueries({ queryKey: queryKeys.requestLogs(environment.id) });
  };

  const columns = useMemo<ResourceColumn<RequestLog>[]>(
    () => [
      helper.accessor("occurred_at", {
        header: "Time",
        meta: { className: "w-32" },
        cell: (info) => (
          <button
            type="button"
            onClick={() => setSelected(info.row.original)}
            aria-label={`View request ${info.row.original.request_id}`}
            className="rounded-sm text-left underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
          >
            <RelativeTime iso={info.getValue()} />
          </button>
        ),
      }),
      helper.accessor("method", {
        header: "Method",
        meta: { className: "w-20" },
        cell: (info) => <MethodBadge method={info.getValue()} />,
      }),
      helper.accessor("path", {
        header: "Path",
        cell: (info) => (
          <span className="inline-flex max-w-[28rem] flex-wrap items-baseline gap-x-1">
            <LiteralText value={info.getValue()} className="text-dense" />
            {info.row.original.has_query ? (
              <span className="text-xs text-text-muted" title="The request had a query string (never stored)">
                ?…
              </span>
            ) : null}
            {info.row.original.path_truncated ? <span className="text-xs text-text-muted">(truncated)</span> : null}
          </span>
        ),
      }),
      helper.accessor("status", {
        header: "Status",
        meta: { className: "w-28" },
        cell: (info) => <HttpStatus status={info.getValue()} statusClass={info.row.original.status_class} />,
      }),
      helper.accessor("duration_ms", {
        header: "Duration",
        meta: { align: "right", className: "w-24" },
        cell: (info) => <span className="tabular-nums">{formatDurationMs(info.getValue())}</span>,
      }),
      helper.display({
        id: "route",
        header: "Route",
        cell: (info) => (
          <span>
            {info.row.original.route.name}
            {info.row.original.route.deleted ? <span className="text-xs text-text-muted"> (deleted)</span> : null}
          </span>
        ),
      }),
      helper.display({
        id: "identity",
        header: "Consumer",
        cell: (info) => {
          const log = info.row.original;
          if (log.consumer_id) return <span>{consumerNames.get(log.consumer_id) ?? "Unknown consumer"}</span>;
          if (log.jwt_sub) {
            return (
              <span className="text-xs">
                <span className="text-text-muted">sub </span>
                <LiteralText value={log.jwt_sub} />
              </span>
            );
          }
          return <span className="text-text-subtle">—</span>;
        },
      }),
      helper.accessor("request_id", {
        header: "Request ID",
        meta: { className: "w-40" },
        cell: (info) => (
          <span className="inline-flex items-center gap-0.5">
            <ShortId id={info.getValue()} />
            <CopyButton value={info.getValue()} label={`Copy request ID ${info.getValue()}`} />
          </span>
        ),
      }),
    ],
    [consumerNames],
  );

  const rows = logs.data?.data ?? EMPTY;
  const filtered = activeFilterCount(debounced) > 0;
  const activeCount = activeFilterCount(filters);
  const routeOptions = routes.data?.data ?? [];
  const consumerOptions = consumers.data?.data ?? [];

  return (
    <>
      <PageHeader
        title="Request inspector"
        description={
          <>
            Requests that reached the gateway for <EnvironmentName environment={environment} />. Logs arrive 1–3 s after a
            request completes and are kept for 7 days.
          </>
        }
        actions={
          <Button type="button" variant="outline" onClick={refresh} disabled={logs.isFetching}>
            <RefreshCwIcon className={logs.isFetching ? "animate-spin motion-reduce:animate-none" : undefined} aria-hidden />
            Refresh
          </Button>
        }
      />

      <form
        aria-label="Request filters"
        className="space-y-3 rounded-lg border bg-surface-1 p-3"
        onSubmit={(event) => event.preventDefault()}
      >
        {/* Below 640 px the fields collapse behind a disclosure so the results stay in view. */}
        <Button
          type="button"
          variant="outline"
          size="sm"
          className="w-full justify-between sm:hidden"
          aria-expanded={filtersOpen}
          aria-controls={FILTER_FIELDS_ID}
          onClick={() => setFiltersOpen((open) => !open)}
        >
          <span className="inline-flex items-center gap-2">
            <SlidersHorizontalIcon aria-hidden />
            Filters{activeCount > 0 ? ` (${activeCount} active)` : ""}
          </span>
          <ChevronDownIcon
            aria-hidden
            className={cn("transition-transform motion-reduce:transition-none", filtersOpen && "rotate-180")}
          />
        </Button>
        <div
          id={FILTER_FIELDS_ID}
          className={cn("gap-3 sm:grid sm:grid-cols-2 lg:grid-cols-4", filtersOpen ? "grid" : "hidden")}
        >
        <RangeSelect id="rl-range" value={filters.range} options={RANGE_OPTIONS} onChange={(range) => update({ range })} />
        <FilterSelect id="rl-route" label="Route" value={filters.routeId} onChange={(routeId) => update({ routeId })}>
          <option value="">All routes</option>
          {routeOptions.map((r) => (
            <option key={r.id} value={r.id}>
              {r.name} ({r.path})
            </option>
          ))}
        </FilterSelect>
        <FilterSelect id="rl-consumer" label="Consumer" value={filters.consumerId} onChange={(consumerId) => update({ consumerId })}>
          <option value="">All consumers</option>
          {consumerOptions.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </FilterSelect>
        <FilterSelect id="rl-method" label="Method" value={filters.method} onChange={(method) => update({ method })}>
          <option value="">All methods</option>
          {LOGGED_METHODS.map((m) => (
            <option key={m} value={m}>
              {m}
            </option>
          ))}
        </FilterSelect>
        <FilterSelect
          id="rl-status-class"
          label="Status class"
          value={filters.statusClass}
          onChange={(statusClass) => update({ statusClass })}
        >
          <option value="">All status classes</option>
          {STATUS_CLASSES.map((c) => (
            <option key={c} value={c}>
              {STATUS_CLASS_LABELS[c]}
            </option>
          ))}
        </FilterSelect>
        <CompactField id="rl-status" label="Exact status" error={errors.status}>
          <Input
            {...fieldA11y("rl-status", errors.status)}
            inputMode="numeric"
            placeholder="e.g. 429"
            value={filters.status}
            maxLength={3}
            onChange={(event) => update({ status: event.target.value })}
          />
        </CompactField>
        <CompactField id="rl-min-duration" label="Min duration (ms)" error={errors.minDurationMs}>
          <Input
            {...fieldA11y("rl-min-duration", errors.minDurationMs)}
            inputMode="numeric"
            placeholder="e.g. 250"
            value={filters.minDurationMs}
            maxLength={6}
            onChange={(event) => update({ minDurationMs: event.target.value })}
          />
        </CompactField>
        <CompactField id="rl-request-id" label="Request ID" error={errors.requestId}>
          <Input
            {...fieldA11y("rl-request-id", errors.requestId)}
            placeholder="x-request-id value"
            value={filters.requestId}
            maxLength={36}
            spellCheck={false}
            className="font-mono"
            onChange={(event) => update({ requestId: event.target.value })}
          />
        </CompactField>
        </div>
        <div className="flex flex-wrap items-center justify-between gap-2">
          <WindowLabel from={timeWindow.from} to={timeWindow.to} suffix="end fixed until you refresh or change a filter" />
          {filtered ? (
            <Button type="button" variant="ghost" size="sm" onClick={clearFilters}>
              Clear filters
            </Button>
          ) : null}
        </div>
      </form>

      <TelemetryNotice status={logs.data?.meta.telemetry} />

      {logs.isError ? (
        <ErrorState error={logs.error} onRetry={() => void logs.refetch()} role={role} title="Could not load request logs" />
      ) : logs.data && rows.length === 0 && !cursor ? (
        filtered ? (
          <EmptyState
            title="No requests match these filters."
            action={
              <Button type="button" size="sm" variant="outline" onClick={clearFilters}>
                Clear filters
              </Button>
            }
          />
        ) : (
          <EmptyState
            title="No requests in this time range."
            description={
              <>
                Only real gateway traffic appears here. Publish a configuration, then send requests to{" "}
                <code className="font-mono">http://{environment.gateway_hostname}:8080</code>.
              </>
            }
          />
        )
      ) : (
        <ResourceTable
          caption={`Request logs for ${environment.name}`}
          columns={columns}
          rows={rows}
          rowKey={(log) => log.id}
          loading={logs.isPending}
          skeletonRows={8}
        />
      )}
      <CursorPager meta={logs.data?.meta} onCursor={(next) => setPage({ key: filterKey, cursor: next })} label="Request logs" />

      <RequestDetailSheet
        log={selected}
        consumerName={(id) => consumerNames.get(id)}
        onOpenChange={(open) => !open && setSelected(null)}
      />
    </>
  );
}

function FilterSelect({
  id,
  label,
  value,
  onChange,
  children,
}: {
  id: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  children: ReactNode;
}) {
  return (
    <CompactField id={id} label={label}>
      <NativeSelect id={id} value={value} onChange={(event) => onChange(event.target.value)}>
        {children}
      </NativeSelect>
    </CompactField>
  );
}
