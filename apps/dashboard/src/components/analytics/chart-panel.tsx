"use client";

import { BarChart3Icon, TableIcon } from "lucide-react";
import { useId, useState, type ReactNode } from "react";

import { ErrorState } from "@/components/feedback/states";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { cn } from "@/lib/utils";

/**
 * Chart frame (DESIGN_SYSTEM §9): title, unit line, a one-sentence summary computed from the data,
 * a "View as table" toggle with the same data in a real table, and loading, empty and error states.
 */
export function ChartPanel({
  title,
  unit,
  summary,
  chart,
  table,
  loading,
  error,
  onRetry,
  empty,
  emptyText = "No traffic in this time range",
  footer,
  className,
}: {
  title: string;
  unit?: ReactNode;
  summary?: string;
  chart: ReactNode;
  table: ReactNode;
  loading?: boolean;
  error?: unknown;
  onRetry?: () => void;
  empty?: boolean;
  emptyText?: string;
  footer?: ReactNode;
  className?: string;
}) {
  const [asTable, setAsTable] = useState(false);
  const headingId = useId();
  const showToggle = !loading && !error && !empty;

  return (
    <section aria-labelledby={headingId} className={cn("min-w-0 space-y-3 rounded-lg border bg-surface-1 p-4", className)}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0 space-y-0.5">
          <h2 id={headingId} className="text-base font-medium">
            {title}
          </h2>
          {unit ? <p className="text-xs text-text-muted">{unit}</p> : null}
        </div>
        {showToggle ? (
          <Button type="button" variant="outline" size="sm" aria-pressed={asTable} onClick={() => setAsTable((v) => !v)}>
            {asTable ? <BarChart3Icon aria-hidden /> : <TableIcon aria-hidden />}
            {asTable ? "View as chart" : "View as table"}
          </Button>
        ) : null}
      </div>
      {loading ? (
        <div aria-busy="true">
          <span className="sr-only" role="status">
            Loading {title.toLowerCase()}…
          </span>
          <Skeleton className="h-48 w-full" />
        </div>
      ) : error ? (
        <ErrorState error={error} onRetry={onRetry} title={`Could not load ${title.toLowerCase()}`} />
      ) : empty ? (
        <div className="flex h-48 items-center justify-center rounded-md border border-dashed text-sm text-text-muted">
          {emptyText}
        </div>
      ) : (
        <>
          {summary ? <p className="text-sm text-text-muted">{summary}</p> : null}
          {asTable ? <div className="max-h-80 overflow-auto rounded-md border">{table}</div> : chart}
        </>
      )}
      {footer}
    </section>
  );
}

/** Small accessible data table used inside chart panels. */
export function DataGrid({
  caption,
  headers,
  rows,
}: {
  caption: string;
  headers: { label: string; numeric?: boolean }[];
  rows: { key: string; cells: ReactNode[] }[];
}) {
  return (
    <table className="w-full text-dense tabular-nums">
      <caption className="sr-only">{caption}</caption>
      <thead className="sticky top-0 bg-surface-2">
        <tr>
          {headers.map((h) => (
            <th key={h.label} scope="col" className={cn("h-8 px-3 text-left text-2xs font-medium text-text-muted", h.numeric && "text-right")}>
              {h.label}
            </th>
          ))}
        </tr>
      </thead>
      <tbody>
        {rows.map((row) => (
          <tr key={row.key} className="border-t">
            {row.cells.map((cell, i) => (
              <td key={i} className={cn("px-3 py-1.5", headers[i]?.numeric && "text-right")}>
                {cell}
              </td>
            ))}
          </tr>
        ))}
      </tbody>
    </table>
  );
}
