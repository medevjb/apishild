"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { FileUpIcon, MoreHorizontalIcon, PencilIcon, PlusIcon, SearchIcon, Trash2Icon } from "lucide-react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useMemo, useState } from "react";
import { toast } from "sonner";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { MethodList } from "@/components/gateway/method-badge";
import { RouteSecurityBadges } from "@/components/gateway/security-badges";
import { RelativeTime } from "@/components/gateway/time";
import { useDebounced } from "@/components/services/services-view";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { api } from "@/lib/api/endpoints";
import type { Environment, Policy, Route } from "@/lib/api/types";
import { queryKeys, useAllJwtIssuers, useAllPolicies, useAllServices } from "@/lib/queries";
import { canEditGateway, editGatewayHint } from "@/lib/rbac";

const PAGE_SIZE = 25;
const ALL_SERVICES = "__all__";

export function RoutesView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>{(environment) => <RoutesList key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

const helper = resourceColumnHelper<Route>();
const EMPTY: Route[] = [];

function RoutesList({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const canEdit = canEditGateway(role);
  const router = useRouter();
  const searchParams = useSearchParams();
  const queryClient = useQueryClient();
  const serviceFilter = searchParams.get("service") ?? "";
  const [search, setSearch] = useState("");
  const q = useDebounced(search.trim()).slice(0, 100);
  // The cursor is bound to its filters (docs/API.md §7): a filter change starts at page one.
  const filterKey = `${q}|${serviceFilter}`;
  const [page, setPage] = useState<{ key: string; cursor: string | null }>({ key: filterKey, cursor: null });
  const cursor = page.key === filterKey ? page.cursor : null;
  const setCursor = (next: string | null) => setPage({ key: filterKey, cursor: next });
  const [deleting, setDeleting] = useState<Route | null>(null);


  const services = useAllServices(environment.id);
  const serviceNames = useMemo(
    () => new Map((services.data?.data ?? []).map((s) => [s.id, s.name])),
    [services.data],
  );

  const policies = useAllPolicies(environment.id);
  const policyById = useMemo(() => new Map((policies.data?.data ?? []).map((p) => [p.id, p])), [policies.data]);
  const issuers = useAllJwtIssuers(environment.id);
  const issuerNames = useMemo(() => new Map((issuers.data?.data ?? []).map((i) => [i.id, i.name])), [issuers.data]);

  const routes = useQuery({
    queryKey: queryKeys.routesPage(environment.id, q, serviceFilter, cursor),
    queryFn: ({ signal }) =>
      api.listRoutes(
        environment.id,
        { limit: PAGE_SIZE, cursor: cursor ?? undefined, q: q || undefined, service_id: serviceFilter || undefined },
        signal,
      ),
    placeholderData: keepPreviousData,
  });

  const invalidate = () =>
    Promise.all([
      queryClient.invalidateQueries({ queryKey: queryKeys.routes(environment.id) }),
      queryClient.invalidateQueries({ queryKey: queryKeys.services(environment.id) }),
    ]);

  const remove = useMutation({
    mutationFn: (route: Route) => api.deleteRoute(route.id),
    onSuccess: (_data, route) => {
      setDeleting(null);
      toast.success(`Route ${route.name} was deleted. Publish to remove it from the gateway.`);
      setCursor(null);
      void invalidate();
    },
    onError: (error, route) => {
      setDeleting(null);
      toastMutationError(error, `delete ${route.name}`);
      void invalidate();
    },
  });

  const columns = (() => {
    const list: ResourceColumn<Route>[] = [
      helper.accessor("methods", {
        header: "Methods",
        meta: { className: "w-40" },
        cell: (info) => <MethodList methods={info.getValue()} />,
      }),
      helper.accessor("path", {
        header: "Path",
        cell: (info) => (
          <span className="flex min-w-0 flex-col">
            <Link
              href={`/routes/${encodeURIComponent(info.row.original.id)}`}
              className="font-mono text-dense break-all underline-offset-4 hover:underline"
            >
              {info.getValue()}
            </Link>
            <span className="text-xs text-text-muted">{info.row.original.name}</span>
          </span>
        ),
      }),
      helper.accessor("path_match", {
        header: "Match",
        cell: (info) => (
          <span className="flex flex-col">
            <span>{info.getValue() === "prefix" ? "Prefix" : "Exact"}</span>
            {info.row.original.prefix_rewrite ? (
              <span className="text-xs text-text-muted">
                rewrite <code className="font-mono">{info.row.original.prefix_rewrite}</code>
              </span>
            ) : null}
          </span>
        ),
      }),
      helper.accessor("priority", {
        header: "Priority",
        meta: { align: "right" },
        cell: (info) => <span className="tabular-nums">{info.getValue()}</span>,
      }),
      helper.accessor("service_id", {
        header: "Service",
        cell: (info) => serviceNames.get(info.getValue()) ?? <span className="text-text-subtle">Unknown service</span>,
      }),
      helper.display({
        id: "security",
        header: "Security",
        cell: (info) => {
          const route = info.row.original;
          const attached = route.policy_ids.map((id) => policyById.get(id)).filter((p): p is Policy => Boolean(p));
          return (
            <RouteSecurityBadges
              auth={route.auth}
              issuerName={route.jwt_issuer_id ? issuerNames.get(route.jwt_issuer_id) : null}
              policies={attached}
              unknownPolicies={policies.data ? route.policy_ids.length - attached.length : 0}
              retries={route.retries?.num_retries ?? null}
            />
          );
        },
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
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button type="button" variant="ghost" size="icon-sm" aria-label={`Actions for ${info.row.original.name}`}>
                  <MoreHorizontalIcon aria-hidden />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={() => router.push(`/routes/${encodeURIComponent(info.row.original.id)}`)}>
                  <PencilIcon aria-hidden /> Edit
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem variant="destructive" onSelect={() => setDeleting(info.row.original)}>
                  <Trash2Icon aria-hidden /> Delete
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          ),
        }),
      );
    }
    return list;
  })();

  const rows = routes.data?.data ?? EMPTY;
  const filtered = Boolean(q || serviceFilter);

  const setServiceFilter = (value: string) => {
    const params = new URLSearchParams(searchParams.toString());
    if (value && value !== ALL_SERVICES) params.set("service", value);
    else params.delete("service");
    const qs = params.toString();
    router.replace(qs ? `/routes?${qs}` : "/routes");
  };

  return (
    <>
      <PageHeader
        title="Routes"
        description={
          <>
            Path and method rules that forward requests to services in <EnvironmentName environment={environment} />. Send
            requests to <code className="font-mono text-xs">http://{environment.gateway_hostname}:8080</code>.
          </>
        }
        actions={
          canEdit ? (
            <>
              <Button asChild variant="outline">
                <Link href="/routes/import">
                  <FileUpIcon aria-hidden /> Import OpenAPI
                </Link>
              </Button>
              <Button asChild>
                <Link href="/routes/new">
                  <PlusIcon aria-hidden /> New route
                </Link>
              </Button>
            </>
          ) : null
        }
      />
      {!canEdit ? <p className="text-sm text-text-muted">{editGatewayHint(role)}</p> : null}

      <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
        <div className="relative w-full max-w-sm">
          <SearchIcon className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted" aria-hidden />
          <Input
            type="search"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder="Search routes by name…"
            aria-label="Search routes"
            maxLength={100}
            className="pl-8"
          />
        </div>
        <div className="w-full space-y-1.5 sm:w-56">
          <Label htmlFor="routes-service-filter">Service</Label>
          <Select value={serviceFilter || ALL_SERVICES} onValueChange={setServiceFilter}>
            <SelectTrigger id="routes-service-filter" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={ALL_SERVICES}>All services</SelectItem>
              {(services.data?.data ?? []).map((s) => (
                <SelectItem key={s.id} value={s.id}>
                  {s.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        {filtered ? (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => {
              setSearch("");
              setServiceFilter("");
            }}
          >
            Clear filters
          </Button>
        ) : null}
      </div>

      {routes.isError ? (
        <ErrorState error={routes.error} onRetry={() => void routes.refetch()} role={role} what="This environment" />
      ) : routes.data && rows.length === 0 && !cursor ? (
        filtered ? (
          <EmptyState title="No routes match these filters." />
        ) : (
          <EmptyState
            title="No routes yet."
            description="Create a route to start forwarding traffic to a service."
            action={
              canEdit ? (
                <Button asChild size="sm">
                  <Link href="/routes/new">
                    <PlusIcon aria-hidden /> New route
                  </Link>
                </Button>
              ) : undefined
            }
          />
        )
      ) : (
        <ResourceTable
          caption={`Routes in ${environment.name}`}
          columns={columns}
          rows={rows}
          rowKey={(r) => r.id}
          loading={routes.isPending}
        />
      )}
      <CursorPager meta={routes.data?.meta} onCursor={setCursor} label="Routes" />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={`Delete route ${deleting?.name ?? ""}?`}
        description={
          <p>
            <code className="font-mono">{deleting?.path}</code> is removed from the draft of{" "}
            <EnvironmentName environment={environment} />. The gateway keeps serving it until the next publish.
          </p>
        }
        confirmLabel="Delete route"
        pendingLabel="Deleting…"
        pending={remove.isPending}
        onConfirm={() => deleting && remove.mutate(deleting)}
      />
    </>
  );
}
