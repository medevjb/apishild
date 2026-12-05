"use client";

// TanStack Table v9 (core row model only): columns are defined with `createColumnHelper`;
// filtering, sorting and pagination are server-side (docs/API.md §7), so the table only renders.
// Stacked cards below 768 px (DESIGN_SYSTEM §9).

import { createColumnHelper, tableFeatures, useTable, type ColumnDef, type RowData } from "@tanstack/react-table";

import { Skeleton } from "@/components/ui/skeleton";
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { cn } from "@/lib/utils";

export interface ResourceColumnMeta {
  className?: string;
  align?: "left" | "right";
  /** Hide the column in the mobile card (e.g. a second copy of the primary identifier). */
  hideOnMobile?: boolean;
}

export const resourceTableFeatures = tableFeatures({ columnMeta: {} as ResourceColumnMeta });
type Features = typeof resourceTableFeatures;

// eslint-disable-next-line @typescript-eslint/no-explicit-any -- column value types vary per column
export type ResourceColumn<T extends RowData> = ColumnDef<Features, T, any>;

export function resourceColumnHelper<T extends RowData>() {
  return createColumnHelper<Features, T>();
}

export function ResourceTable<T extends RowData>({
  caption,
  columns,
  rows,
  rowKey,
  loading,
  skeletonRows = 6,
}: {
  caption: string;
  columns: ResourceColumn<T>[];
  rows: T[];
  rowKey: (row: T) => string;
  loading?: boolean;
  skeletonRows?: number;
}) {
  const table = useTable(
    {
      features: resourceTableFeatures,
      columns,
      data: rows,
      getRowId: (row) => rowKey(row),
    },
    () => null,
  );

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

  const rowModel = table.getRowModel().rows;

  return (
    <>
      <div className="hidden overflow-x-auto rounded-lg border bg-surface-1 md:block">
        <Table className="text-dense">
          <TableCaption className="sr-only">{caption}</TableCaption>
          <TableHeader className="bg-surface-2">
            {table.getHeaderGroups().map((group) => (
              <TableRow key={group.id} className="hover:bg-transparent">
                {group.headers.map((header) => {
                  const meta = header.column.columnDef.meta;
                  return (
                    <TableHead
                      key={header.id}
                      scope="col"
                      className={cn(
                        "h-9 px-3 text-2xs font-medium text-text-muted",
                        meta?.align === "right" && "text-right",
                        meta?.className,
                      )}
                    >
                      {header.isPlaceholder ? null : <table.FlexRender header={header} />}
                    </TableHead>
                  );
                })}
              </TableRow>
            ))}
          </TableHeader>
          <TableBody>
            {rowModel.map((row) => (
              <TableRow key={row.id} className="h-12 hover:bg-surface-3/50">
                {row.getAllCells().map((cell) => {
                  const meta = cell.column.columnDef.meta;
                  return (
                    <TableCell
                      key={cell.id}
                      className={cn("px-3 py-2", meta?.align === "right" && "text-right", meta?.className)}
                    >
                      <table.FlexRender cell={cell} />
                    </TableCell>
                  );
                })}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      <ul className="space-y-2 md:hidden" aria-label={caption}>
        {rowModel.map((row) => (
          <li key={row.id} className="rounded-lg border bg-surface-1 p-3">
            <dl className="space-y-2 text-sm">
              {row
                .getAllCells()
                .filter((cell) => !cell.column.columnDef.meta?.hideOnMobile)
                .map((cell) => {
                  const header = cell.column.columnDef.header;
                  return (
                    <div key={cell.id} className="flex items-start justify-between gap-3">
                      <dt className="shrink-0 text-xs text-text-muted">{typeof header === "string" ? header : cell.column.id}</dt>
                      <dd className="min-w-0 text-right break-words">
                        <table.FlexRender cell={cell} />
                      </dd>
                    </div>
                  );
                })}
            </dl>
          </li>
        ))}
      </ul>
    </>
  );
}
