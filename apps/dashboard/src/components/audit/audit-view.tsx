"use client";

import { keepPreviousData, useQuery } from "@tanstack/react-query";
import { useMemo, useState } from "react";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState, PermissionState } from "@/components/feedback/states";
import { CompactField } from "@/components/forms/compact-field";
import { fieldA11y } from "@/components/forms/field";
import { NativeSelect } from "@/components/forms/native-select";
import { RelativeTime } from "@/components/gateway/time";
import { useDebounced } from "@/components/services/services-view";
import { ShortId } from "@/components/telemetry/detail-list";
import { RangeSelect } from "@/components/telemetry/telemetry-parts";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { api } from "@/lib/api/endpoints";
import type { AuditLogSummary } from "@/lib/api/types";
import {
  AUDIT_RANGES,
  DEFAULT_AUDIT_FILTERS,
  KNOWN_ACTIONS,
  KNOWN_RESOURCE_TYPES,
  actorLabel,
  buildAuditQuery,
  validateAuditFilters,
  type AuditFilters,
  type AuditRange,
} from "@/lib/audit";
import { queryKeys } from "@/lib/queries";
import { canReadAudit } from "@/lib/rbac";

import { AuditDetailSheet } from "./audit-detail-sheet";

export const AUDIT_PAGE_SIZE = 50;
const helper = resourceColumnHelper<AuditLogSummary>();
const EMPTY: AuditLogSummary[] = [];

/**
 * Organization audit log (FR-16). Owners and admins only (docs/API.md §15.7); editors and viewers
 * see a no-permission state and the page makes no request. The server enforces the same rule.
 */
export function AuditView() {
  const { organization, role } = useWorkspace();
  if (!organization) {
    return <EmptyState title="No organization selected." />;
  }
  if (!canReadAudit(role)) {
    return (
      <div className="space-y-4">
        <PageHeader title="Audit" description={`Who changed what in ${organization.name}.`} />
        <PermissionState
          role={role}
          message="Only owners and admins can read the audit log, because it includes members' IP addresses and user agents."
        />
      </div>
    );
  }
  return <AuditLogList key={organization.id} organizationId={organization.id} organizationName={organization.name} />;
}

function AuditLogList({ organizationId, organizationName }: { organizationId: string; organizationName: string }) {
  const { role, environments } = useWorkspace();
  const [filters, setFilters] = useState<AuditFilters>(DEFAULT_AUDIT_FILTERS);
  const [anchor, setAnchor] = useState(() => Date.now());
  const [selected, setSelected] = useState<AuditLogSummary | null>(null);
  const debounced = useDebounced(filters);
  const errors = validateAuditFilters(filters);
  const baseQuery = buildAuditQuery(debounced, { limit: AUDIT_PAGE_SIZE, now: anchor });
  const filterKey = JSON.stringify(baseQuery);
  const [page, setPage] = useState<{ key: string; cursor: string | null }>({ key: filterKey, cursor: null });
  const cursor = page.key === filterKey ? page.cursor : null;
  const query = cursor ? { ...baseQuery, cursor } : baseQuery;

  const logs = useQuery({
    queryKey: queryKeys.auditLogsPage(organizationId, query),
    queryFn: ({ signal }) => api.listAuditLogs(organizationId, query, signal),
    placeholderData: keepPreviousData,
  });
  const members = useQuery({
    queryKey: queryKeys.membershipsPage(organizationId, null),
    queryFn: ({ signal }) => api.listMemberships(organizationId, { limit: 100 }, signal),
  });

  const environmentNames = useMemo(() => new Map(environments.map((e) => [e.id, e.name])), [environments]);
  const update = (patch: Partial<AuditFilters>) => {
    setFilters((current) => ({ ...current, ...patch }));
    setAnchor(Date.now());
  };
  const clear = () => {
    setFilters(DEFAULT_AUDIT_FILTERS);
    setAnchor(Date.now());
  };
  const filtered = JSON.stringify(debounced) !== JSON.stringify(DEFAULT_AUDIT_FILTERS);

  const columns = useMemo<ResourceColumn<AuditLogSummary>[]>(
    () => [
      helper.accessor("occurred_at", {
        header: "Time",
        meta: { className: "w-32" },
        cell: (info) => (
          <button
            type="button"
            onClick={() => setSelected(info.row.original)}
            aria-label={`View audit entry ${info.row.original.action} ${info.row.original.id}`}
            className="rounded-sm text-left underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
          >
            <RelativeTime iso={info.getValue()} />
          </button>
        ),
      }),
      helper.display({
        id: "actor",
        header: "Actor",
        cell: (info) => {
          const actor = info.row.original.actor;
          return (
            <span className="flex flex-col items-end md:items-start">
              <span>{actorLabel(actor)}</span>
              {actor.user ? <span className="text-xs text-text-muted">{actor.user.email}</span> : null}
            </span>
          );
        },
      }),
      helper.accessor("action", {
        header: "Action",
        cell: (info) => <code className="font-mono text-dense">{info.getValue()}</code>,
      }),
      helper.display({
        id: "resource",
        header: "Resource",
        cell: (info) => (
          <span className="flex flex-col items-end md:items-start">
            <code className="font-mono text-xs">{info.row.original.resource_type}</code>
            {info.row.original.resource_id ? <ShortId id={info.row.original.resource_id} className="text-text-muted" /> : null}
          </span>
        ),
      }),
      helper.display({
        id: "environment",
        header: "Environment",
        cell: (info) => {
          const id = info.row.original.environment_id;
          if (!id) return <span className="text-text-subtle">—</span>;
          return environmentNames.get(id) ?? <ShortId id={id} className="text-text-muted" />;
        },
      }),
      helper.accessor("request_id", {
        header: "Request ID",
        cell: (info) => (info.getValue() ? <ShortId id={info.getValue()!} /> : <span className="text-text-subtle">—</span>),
      }),
    ],
    [environmentNames],
  );

  const rows = logs.data?.data ?? EMPTY;

  return (
    <div className="space-y-4">
      <PageHeader
        title="Audit"
        description={`Append-only record of changes in ${organizationName}: who did what, when, and from where. Newest first.`}
      />
      <form
        aria-label="Audit filters"
        className="grid gap-3 rounded-lg border bg-surface-1 p-3 sm:grid-cols-2 lg:grid-cols-3"
        onSubmit={(event) => event.preventDefault()}
      >
        <RangeSelect<AuditRange> id="audit-range" value={filters.range} options={AUDIT_RANGES} onChange={(range) => update({ range })} />
        <CompactField id="audit-actor" label="Actor">
          <NativeSelect id="audit-actor" value={filters.actor} onChange={(event) => update({ actor: event.target.value })}>
            <option value="">Anyone</option>
            <option value="system">System</option>
            {(members.data?.data ?? []).map((m) => (
              <option key={m.user.id} value={m.user.id}>
                {m.user.name} ({m.user.email})
              </option>
            ))}
          </NativeSelect>
        </CompactField>
        <CompactField id="audit-environment" label="Environment">
          <NativeSelect
            id="audit-environment"
            value={filters.environmentId}
            onChange={(event) => update({ environmentId: event.target.value })}
          >
            <option value="">All environments</option>
            {environments.map((e) => (
              <option key={e.id} value={e.id}>
                {e.name}
              </option>
            ))}
          </NativeSelect>
        </CompactField>
        <CompactField id="audit-action" label="Action" error={errors.action}>
          <Input
            {...fieldA11y("audit-action", errors.action)}
            list="audit-action-options"
            placeholder="e.g. route.created,route.deleted"
            value={filters.action}
            maxLength={1010}
            spellCheck={false}
            className="font-mono"
            onChange={(event) => update({ action: event.target.value })}
          />
          <datalist id="audit-action-options">
            {KNOWN_ACTIONS.map((a) => (
              <option key={a} value={a} />
            ))}
          </datalist>
        </CompactField>
        <CompactField id="audit-resource-type" label="Resource type" error={errors.resourceType}>
          <Input
            {...fieldA11y("audit-resource-type", errors.resourceType)}
            list="audit-resource-type-options"
            placeholder="e.g. route"
            value={filters.resourceType}
            maxLength={60}
            spellCheck={false}
            className="font-mono"
            onChange={(event) => update({ resourceType: event.target.value })}
          />
          <datalist id="audit-resource-type-options">
            {KNOWN_RESOURCE_TYPES.map((t) => (
              <option key={t} value={t} />
            ))}
          </datalist>
        </CompactField>
        <CompactField id="audit-resource-id" label="Resource ID" error={errors.resourceId}>
          <Input
            {...fieldA11y("audit-resource-id", errors.resourceId)}
            placeholder="UUID"
            value={filters.resourceId}
            maxLength={36}
            spellCheck={false}
            className="font-mono"
            onChange={(event) => update({ resourceId: event.target.value })}
          />
        </CompactField>
        {filtered ? (
          <div className="flex justify-end sm:col-span-2 lg:col-span-3">
            <Button type="button" variant="ghost" size="sm" onClick={clear}>
              Clear filters
            </Button>
          </div>
        ) : null}
      </form>

      {logs.isError ? (
        <ErrorState error={logs.error} onRetry={() => void logs.refetch()} role={role} title="Could not load the audit log" />
      ) : logs.data && rows.length === 0 && !cursor ? (
        filtered ? (
          <EmptyState
            title="No audit entries match these filters."
            action={
              <Button type="button" size="sm" variant="outline" onClick={clear}>
                Clear filters
              </Button>
            }
          />
        ) : (
          <EmptyState title="No audit entries yet." description="Changes to projects, environments, routes and other resources appear here." />
        )
      ) : (
        <ResourceTable
          caption={`Audit log for ${organizationName}`}
          columns={columns}
          rows={rows}
          rowKey={(row) => row.id}
          loading={logs.isPending}
          skeletonRows={8}
        />
      )}
      <CursorPager meta={logs.data?.meta} onCursor={(next) => setPage({ key: filterKey, cursor: next })} label="Audit log" />

      <AuditDetailSheet row={selected} environmentName={(id) => environmentNames.get(id)} onOpenChange={(open) => !open && setSelected(null)} />
    </div>
  );
}
