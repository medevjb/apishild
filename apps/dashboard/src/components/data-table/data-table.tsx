"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (the data-table pattern: column definitions rendered into a shadcn Table with loading, empty and
// pagination states. Cursor pagination per docs/API.md §7; stacked cards below 768px.)

import { ChevronLeftIcon, ChevronRightIcon } from "lucide-react";
import { useState, type ReactNode } from "react";

import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import type { CursorMeta } from "@/lib/api/types";
import { cn } from "@/lib/utils";

export interface Column<T> {
  id: string;
  header: string;
  cell: (row: T) => ReactNode;
  className?: string;
  /** Right-align (numbers) or shrink (actions). */
  align?: "left" | "right";
}

export function DataTable<T>({
  caption,
  columns,
  rows,
  rowKey,
  loading,
  skeletonRows = 5,
}: {
  caption: string;
  columns: Column<T>[];
  rows: T[];
  rowKey: (row: T) => string;
  loading?: boolean;
  skeletonRows?: number;
}) {
  if (loading) {
    return (
      <div className="space-y-2 rounded-lg border p-3" aria-busy="true">
        <span className="sr-only" role="status">
          Loading {caption.toLowerCase()}…
        </span>
        {Array.from({ length: skeletonRows }, (_, i) => (
          <Skeleton key={i} className="h-8 w-full" />
        ))}
      </div>
    );
  }

  return (
    <>
      <div className="hidden rounded-lg border bg-surface-1 md:block">
        <Table className="text-dense">
          <TableCaption className="sr-only">{caption}</TableCaption>
          <TableHeader className="bg-surface-2">
            <TableRow className="hover:bg-transparent">
              {columns.map((column) => (
                <TableHead
                  key={column.id}
                  scope="col"
                  className={cn(
                    "h-9 px-3 text-2xs font-medium text-text-muted",
                    column.align === "right" && "text-right",
                    column.className,
                  )}
                >
                  {column.header}
                </TableHead>
              ))}
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((row) => (
              <TableRow key={rowKey(row)} className="h-12 hover:bg-surface-3/50">
                {columns.map((column) => (
                  <TableCell
                    key={column.id}
                    className={cn("px-3 py-2", column.align === "right" && "text-right", column.className)}
                  >
                    {column.cell(row)}
                  </TableCell>
                ))}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      <ul className="space-y-2 md:hidden" aria-label={caption}>
        {rows.map((row) => (
          <li key={rowKey(row)} className="rounded-lg border bg-surface-1 p-3">
            <dl className="space-y-2 text-sm">
              {columns.map((column) => (
                <div key={column.id} className="flex items-start justify-between gap-3">
                  <dt className="shrink-0 text-xs text-text-muted">{column.header}</dt>
                  <dd className="min-w-0 text-right">{column.cell(row)}</dd>
                </div>
              ))}
            </dl>
          </li>
        ))}
      </ul>
    </>
  );
}

/** Previous/next over opaque cursors. No totals: the API does not provide them. */
export function useCursor() {
  const [cursor, setCursor] = useState<string | null>(null);
  return { cursor, setCursor, reset: () => setCursor(null) };
}

export function CursorPager({
  meta,
  onCursor,
  label,
}: {
  meta: CursorMeta | undefined;
  onCursor: (cursor: string | null) => void;
  label: string;
}) {
  if (!meta || (!meta.prev_cursor && !meta.next_cursor)) return null;
  return (
    <nav aria-label={`${label} pages`} className="flex items-center justify-end gap-2">
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={!meta.prev_cursor}
        onClick={() => onCursor(meta.prev_cursor)}
      >
        <ChevronLeftIcon aria-hidden /> Previous
      </Button>
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={!meta.next_cursor}
        onClick={() => onCursor(meta.next_cursor)}
      >
        Next <ChevronRightIcon aria-hidden />
      </Button>
    </nav>
  );
}
