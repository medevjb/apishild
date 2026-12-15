"use client";

import { useQuery } from "@tanstack/react-query";
import { MinusIcon, PencilIcon, PlusIcon } from "lucide-react";
import { useState } from "react";

import { CopyButton } from "@/components/feedback/copy-button";
import { ErrorState } from "@/components/feedback/states";
import { DetailList, DetailRow } from "@/components/telemetry/detail-list";
import { LiteralText } from "@/components/telemetry/literal-text";
import { Checkbox } from "@/components/ui/checkbox";
import { Label } from "@/components/ui/label";
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Skeleton } from "@/components/ui/skeleton";
import { api } from "@/lib/api/endpoints";
import type { AuditLog, AuditLogSummary } from "@/lib/api/types";
import { actorLabel, diffSnapshots, snapshotText, type DiffEntry, type DiffKind } from "@/lib/audit";
import { formatUtc } from "@/lib/format";
import { toVisibleText } from "@/lib/literal-text";
import { queryKeys } from "@/lib/queries";
import { cn } from "@/lib/utils";

/** Audit row drawer: metadata plus the redacted before/after as a field-level diff (FR-16). */
export function AuditDetailSheet({
  row,
  environmentName,
  onOpenChange,
}: {
  row: AuditLogSummary | null;
  environmentName: (id: string) => string | undefined;
  onOpenChange: (open: boolean) => void;
}) {
  return (
    <Sheet open={row !== null} onOpenChange={onOpenChange}>
      <SheetContent className="w-full gap-0 overflow-y-auto data-[side=right]:sm:max-w-[680px]">
        {row ? <AuditDetail key={row.id} row={row} environmentName={environmentName} /> : null}
      </SheetContent>
    </Sheet>
  );
}

function AuditDetail({ row, environmentName }: { row: AuditLogSummary; environmentName: (id: string) => string | undefined }) {
  const detail = useQuery({
    queryKey: queryKeys.auditLog(row.id),
    queryFn: ({ signal }) => api.getAuditLog(row.id, signal).then((response) => response.data),
  });

  return (
    <>
      <SheetHeader className="border-b pr-12">
        <SheetTitle className="font-mono text-base">{row.action}</SheetTitle>
        <SheetDescription>
          <time dateTime={row.occurred_at}>{formatUtc(row.occurred_at)}</time> · {actorLabel(row.actor)}
        </SheetDescription>
      </SheetHeader>
      <div className="space-y-6 p-4">
        <DetailList>
          <DetailRow label="Actor">
            {row.actor.type === "system" ? (
              "System"
            ) : row.actor.user ? (
              <span className="flex flex-col">
                <span>{row.actor.user.name}</span>
                <span className="text-xs text-text-muted">{row.actor.user.email}</span>
              </span>
            ) : (
              "Unknown user"
            )}
          </DetailRow>
          <DetailRow label="Resource">
            <span className="flex flex-col">
              <code className="font-mono text-dense">{row.resource_type}</code>
              {row.resource_id ? <code className="font-mono text-xs text-text-muted">{row.resource_id}</code> : null}
            </span>
          </DetailRow>
          <DetailRow label="Environment">
            {row.environment_id ? (
              <span className="flex flex-col">
                <span>{environmentName(row.environment_id) ?? "Another project's environment"}</span>
                <code className="font-mono text-xs text-text-muted">{row.environment_id}</code>
              </span>
            ) : (
              <span className="text-text-muted">Organization level</span>
            )}
          </DetailRow>
          <DetailRow label="Request ID">
            {row.request_id ? (
              <span className="inline-flex items-center gap-1">
                <code className="font-mono text-dense break-all">{row.request_id}</code>
                <CopyButton value={row.request_id} label="Copy request ID" />
              </span>
            ) : (
              <span className="text-text-muted">None (system action)</span>
            )}
          </DetailRow>
          <DetailRow label="IP address">
            <LiteralText value={row.ip_address} empty="Not recorded" />
          </DetailRow>
          <DetailRow label="User agent">
            <LiteralText value={row.user_agent} empty="Not recorded" />
          </DetailRow>
        </DetailList>

        <section aria-labelledby="audit-changes" className="space-y-3">
          <h3 id="audit-changes" className="text-sm font-medium">
            Changes
          </h3>
          {detail.isPending ? (
            <Skeleton className="h-32 w-full" />
          ) : detail.isError ? (
            <ErrorState error={detail.error} onRetry={() => void detail.refetch()} what="This audit entry" />
          ) : (
            <SnapshotDiff log={detail.data} />
          )}
          <p className="text-xs text-text-muted">
            Snapshots are redacted by the server: only allow-listed fields are recorded and secrets never are.
          </p>
        </section>
      </div>
    </>
  );
}

const KIND_META: Record<DiffKind, { label: string; icon: typeof PlusIcon | null; className: string }> = {
  added: { label: "Added", icon: PlusIcon, className: "text-success" },
  removed: { label: "Removed", icon: MinusIcon, className: "text-danger" },
  changed: { label: "Changed", icon: PencilIcon, className: "text-warning" },
  unchanged: { label: "Unchanged", icon: null, className: "text-text-muted" },
};

function SnapshotDiff({ log }: { log: AuditLog }) {
  const [showUnchanged, setShowUnchanged] = useState(false);
  const entries = diffSnapshots(log.before, log.after);
  if (entries.length === 0) return <p className="text-sm text-text-muted">No snapshot was recorded for this action.</p>;
  const changed = entries.filter((e) => e.kind !== "unchanged");
  const visible = showUnchanged ? entries : changed;
  const unchangedCount = entries.length - changed.length;

  return (
    <div className="space-y-2">
      <p className="text-sm text-text-muted">
        {log.before === null ? "Created: no previous state." : log.after === null ? "Removed: no state afterwards." : null}{" "}
        {changed.length} field{changed.length === 1 ? "" : "s"} changed
        {unchangedCount ? `, ${unchangedCount} unchanged` : ""}.
      </p>
      {unchangedCount ? (
        <div className="flex items-center gap-2">
          <Checkbox id="audit-show-unchanged" checked={showUnchanged} onCheckedChange={(v) => setShowUnchanged(v === true)} />
          <Label htmlFor="audit-show-unchanged" className="text-sm font-normal">
            Show unchanged fields
          </Label>
        </div>
      ) : null}
      <div className="overflow-x-auto rounded-md border">
        <table className="w-full text-dense">
          <caption className="sr-only">Field changes between the before and after snapshots</caption>
          <thead className="bg-surface-2">
            <tr>
              <th scope="col" className="h-8 px-3 text-left text-2xs font-medium text-text-muted">
                Field
              </th>
              <th scope="col" className="h-8 px-3 text-left text-2xs font-medium text-text-muted">
                Before
              </th>
              <th scope="col" className="h-8 px-3 text-left text-2xs font-medium text-text-muted">
                After
              </th>
            </tr>
          </thead>
          <tbody>
            {visible.map((entry) => (
              <DiffRow key={entry.path} entry={entry} />
            ))}
          </tbody>
        </table>
      </div>
      <details className="text-xs">
        <summary className="cursor-pointer text-text-muted">Raw snapshots (JSON)</summary>
        <div className="mt-2 grid gap-2 md:grid-cols-2">
          <RawJson label="Before" value={log.before} />
          <RawJson label="After" value={log.after} />
        </div>
      </details>
    </div>
  );
}

function DiffRow({ entry }: { entry: DiffEntry }) {
  const meta = KIND_META[entry.kind];
  const Icon = meta.icon;
  return (
    <tr className="border-t align-top">
      <th scope="row" className="px-3 py-1.5 text-left font-normal">
        <span className="inline-flex items-start gap-1.5">
          <span className={cn("mt-0.5 inline-flex shrink-0 items-center", meta.className)}>
            {Icon ? <Icon className="size-3.5" aria-hidden /> : <span className="size-3.5" />}
            <span className="sr-only">{meta.label}: </span>
          </span>
          <code className="font-mono break-all">{toVisibleText(entry.path)}</code>
        </span>
      </th>
      <td className={cn("px-3 py-1.5", entry.kind === "removed" || entry.kind === "changed" ? "bg-danger-subtle/50" : "")}>
        {entry.kind === "added" ? <span className="text-text-subtle">—</span> : <LiteralText value={snapshotText(entry.before)} empty="(empty)" />}
      </td>
      <td className={cn("px-3 py-1.5", entry.kind === "added" || entry.kind === "changed" ? "bg-success-subtle/50" : "")}>
        {entry.kind === "removed" ? <span className="text-text-subtle">—</span> : <LiteralText value={snapshotText(entry.after)} empty="(empty)" />}
      </td>
    </tr>
  );
}

function RawJson({ label, value }: { label: string; value: unknown }) {
  return (
    <div className="min-w-0 space-y-1">
      <p className="font-medium text-text-muted">{label}</p>
      <pre className="max-h-64 overflow-auto rounded-md border bg-surface-2 p-2 font-mono text-xs whitespace-pre-wrap break-all">
        {value === null ? "null" : toVisibleText(JSON.stringify(value, null, 2))}
      </pre>
    </div>
  );
}
