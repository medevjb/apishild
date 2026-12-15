"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PlusIcon, SearchIcon } from "lucide-react";
import Link from "next/link";
import { useEffect, useState } from "react";
import { toast } from "sonner";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { RequestId } from "@/components/feedback/copy-button";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { RelativeTime } from "@/components/gateway/time";
import { EditDeleteActions } from "@/components/settings/row-actions";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ApiError, inUseRouteIds, isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { Environment, Service } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canEditGateway, editGatewayHint } from "@/lib/rbac";

import { ServiceSheet } from "./service-sheet";

const PAGE_SIZE = 25;

export function ServicesView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>{(environment) => <ServicesList key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

/** Debounced value (250 ms for text filters, LAYOUT T1). */
export function useDebounced<T>(value: T, delay = 250): T {
  const [debounced, setDebounced] = useState(value);
  useEffect(() => {
    const id = window.setTimeout(() => setDebounced(value), delay);
    return () => window.clearTimeout(id);
  }, [value, delay]);
  return debounced;
}

const helper = resourceColumnHelper<Service>();

function ServicesList({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const canEdit = canEditGateway(role);
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const q = useDebounced(search.trim()).slice(0, 100);
  // The cursor is bound to its filters (docs/API.md §7): a filter change starts at page one.
  const filterKey = q;
  const [page, setPage] = useState<{ key: string; cursor: string | null }>({ key: filterKey, cursor: null });
  const cursor = page.key === filterKey ? page.cursor : null;
  const setCursor = (next: string | null) => setPage({ key: filterKey, cursor: next });
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Service | null>(null);
  const [deleting, setDeleting] = useState<Service | null>(null);
  const [deleteError, setDeleteError] = useState<ApiError | null>(null);


  const services = useQuery({
    queryKey: queryKeys.servicesPage(environment.id, q, cursor),
    queryFn: ({ signal }) =>
      api.listServices(environment.id, { limit: PAGE_SIZE, cursor: cursor ?? undefined, q: q || undefined }, signal),
    placeholderData: keepPreviousData,
  });

  const invalidate = () => queryClient.invalidateQueries({ queryKey: queryKeys.services(environment.id) });

  const remove = useMutation({
    mutationFn: (service: Service) => api.deleteService(service.id),
    onSuccess: (_data, service) => {
      setDeleting(null);
      toast.success(`Service ${service.name} was deleted. Publish to remove it from the gateway.`);
      setCursor(null);
      void invalidate();
    },
    onError: (error, service) => {
      if (isApiError(error) && error.code === "resource_in_use") {
        setDeleteError(error);
        return;
      }
      setDeleting(null);
      toastMutationError(error, `delete ${service.name}`);
      void invalidate();
    },
  });

  const columns = (() => {
    const list: ResourceColumn<Service>[] = [
      helper.accessor("name", {
        header: "Name",
        cell: (info) => (
          <span className="flex flex-col">
            <span className="font-medium">{info.getValue()}</span>
            {info.row.original.description ? (
              <span className="line-clamp-1 text-xs text-text-muted">{info.row.original.description}</span>
            ) : null}
          </span>
        ),
      }),
      helper.display({
        id: "protocol",
        header: "Protocol",
        cell: (info) => <span className="text-text-muted">{info.row.original.protocol === "http1" ? "HTTP/1.1" : info.row.original.protocol}</span>,
      }),
      helper.display({
        id: "targets",
        header: "Targets",
        cell: (info) => <TargetSummary targets={info.row.original.targets} />,
      }),
      helper.accessor("health_check", {
        header: "Health check",
        cell: (info) => {
          const hc = info.getValue();
          return hc ? (
            <span className="flex flex-col">
              <code className="font-mono text-xs">{hc.path}</code>
              <span className="text-xs text-text-muted">
                every {hc.interval_seconds} s, timeout {hc.timeout_ms} ms
              </span>
            </span>
          ) : (
            <span className="text-text-muted">None</span>
          );
        },
      }),
      helper.display({
        id: "timeouts",
        header: "Timeouts",
        meta: { align: "right" },
        cell: (info) => (
          <span className="font-mono text-xs tabular-nums text-text-muted">
            {info.row.original.connect_timeout_ms} / {info.row.original.request_timeout_ms} ms
          </span>
        ),
      }),
      helper.accessor("route_count", {
        header: "Routes",
        meta: { align: "right" },
        cell: (info) =>
          info.getValue() > 0 ? (
            <Link
              href={`/routes?service=${encodeURIComponent(info.row.original.id)}`}
              className="tabular-nums underline-offset-4 hover:underline"
              aria-label={`${info.getValue()} routes use ${info.row.original.name}`}
            >
              {info.getValue()}
            </Link>
          ) : (
            <span className="tabular-nums text-text-muted">0</span>
          ),
      }),
      helper.accessor("updated_at", {
        header: "Updated",
        cell: (info) => <RelativeTime iso={info.getValue()} />,
      }),
    ];
    if (canEdit) {
      list.push(
        helper.display({
          id: "actions",
          header: "Actions",
          meta: { align: "right", className: "w-20" },
          cell: (info) => (
            <EditDeleteActions
              name={info.row.original.name}
              onEdit={() => setEditing(info.row.original)}
              onDelete={() => {
                setDeleteError(null);
                setDeleting(info.row.original);
              }}
            />
          ),
        }),
      );
    }
    return list;
  })();

  const rows = services.data?.data ?? EMPTY;

  return (
    <>
      <PageHeader
        title="Services"
        description={
          <>
            Upstream services and their targets in <EnvironmentName environment={environment} />. Changes reach the gateway
            when you publish a configuration.
          </>
        }
        actions={
          canEdit ? (
            <Button type="button" onClick={() => setCreating(true)}>
              <PlusIcon aria-hidden /> New service
            </Button>
          ) : null
        }
      />
      {!canEdit ? <p className="text-sm text-text-muted">{editGatewayHint(role)}</p> : null}

      <div className="relative max-w-sm">
        <SearchIcon className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted" aria-hidden />
        <Input
          type="search"
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          placeholder="Search services by name…"
          aria-label="Search services"
          maxLength={100}
          className="pl-8"
        />
      </div>

      {services.isError ? (
        <ErrorState error={services.error} onRetry={() => void services.refetch()} role={role} what="This environment" />
      ) : services.data && rows.length === 0 && !cursor ? (
        q ? (
          <EmptyState
            title={`No services match “${q}”.`}
            action={
              <Button type="button" size="sm" variant="outline" onClick={() => setSearch("")}>
                Clear search
              </Button>
            }
          />
        ) : (
          <EmptyState
            title="No services yet."
            description="A service is an upstream (host, port and weight per target) that routes forward traffic to."
            action={
              canEdit ? (
                <Button type="button" size="sm" onClick={() => setCreating(true)}>
                  <PlusIcon aria-hidden /> New service
                </Button>
              ) : undefined
            }
          />
        )
      ) : (
        <ResourceTable
          caption={`Services in ${environment.name}`}
          columns={columns}
          rows={rows}
          rowKey={(s) => s.id}
          loading={services.isPending}
        />
      )}
      <CursorPager meta={services.data?.meta} onCursor={setCursor} label="Services" />

      <ServiceSheet
        open={creating}
        onOpenChange={setCreating}
        environment={environment}
        onSaved={(service) => {
          toast.success(`Service ${service.name} was created in ${environment.name}.`);
          setCreating(false);
          void invalidate();
        }}
      />
      <ServiceSheet
        open={editing !== null}
        onOpenChange={(open) => !open && setEditing(null)}
        environment={environment}
        service={editing ?? undefined}
        onSaved={(service) => {
          toast.success(`Service ${service.name} was saved.`);
          setEditing(null);
          void invalidate();
        }}
      />
      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => {
          if (!open) {
            setDeleting(null);
            setDeleteError(null);
          }
        }}
        title={`Delete service ${deleting?.name ?? ""}?`}
        description={
          <>
            <p>
              The service is removed from the draft of <EnvironmentName environment={environment} />. The gateway keeps
              serving it until the next publish.
            </p>
            {deleteError ? (
              <div role="alert" className="space-y-1 rounded-md border border-danger/40 bg-danger-subtle p-3 text-foreground">
                <p className="font-medium">This service is still used by routes.</p>
                <p className="text-text-muted">
                  {inUseRouteIds(deleteError).length} route{inUseRouteIds(deleteError).length === 1 ? "" : "s"} target it.
                  Delete or reassign them first.{" "}
                  {deleting ? (
                    <Link className="underline underline-offset-4" href={`/routes?service=${encodeURIComponent(deleting.id)}`}>
                      View routes
                    </Link>
                  ) : null}
                </p>
                {deleteError.requestId ? <RequestId id={deleteError.requestId} /> : null}
              </div>
            ) : null}
          </>
        }
        confirmLabel="Delete service"
        pendingLabel="Deleting…"
        pending={remove.isPending}
        disabled={deleteError !== null}
        onConfirm={() => deleting && remove.mutate(deleting)}
      />
    </>
  );
}

const EMPTY: Service[] = [];

function TargetSummary({ targets }: { targets: Service["targets"] }) {
  const first = targets[0];
  return (
    <span className="flex flex-col">
      <span>
        {targets.length} target{targets.length === 1 ? "" : "s"}{" "}
        <span className="text-text-muted">(w {targets.map((t) => t.weight).join("/")})</span>
      </span>
      {first ? (
        <code className="font-mono text-xs text-text-muted">
          {first.host}:{first.port}
          {targets.length > 1 ? ` +${targets.length - 1}` : ""}
        </code>
      ) : null}
    </span>
  );
}
