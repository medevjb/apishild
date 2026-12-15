"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PlusIcon, SearchIcon, TriangleAlertIcon } from "lucide-react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { RequestId } from "@/components/feedback/copy-button";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { NativeSelect } from "@/components/forms/native-select";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { PolicyTypeBadge } from "@/components/gateway/security-badges";
import { RelativeTime } from "@/components/gateway/time";
import { useDebounced } from "@/components/services/services-view";
import { EditDeleteActions } from "@/components/settings/row-actions";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ApiError, inUseRouteIds, isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { Environment, Policy, PolicyType } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity, manageSecurityHint } from "@/lib/rbac";
import { isPolicyType, POLICY_TYPE_LABELS, POLICY_TYPES, policySummary } from "@/lib/security";

import { RouteIdList } from "./used-by-routes";

const PAGE_SIZE = 25;
const helper = resourceColumnHelper<Policy>();
const EMPTY: Policy[] = [];

export function PoliciesView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>{(environment) => <PoliciesList key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

function PoliciesList({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const canManage = canManageSecurity(role);
  const router = useRouter();
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const [type, setType] = useState<PolicyType | "">("");
  const q = useDebounced(search.trim()).slice(0, 100);
  const filterKey = `${q}|${type}`;
  const [page, setPage] = useState<{ key: string; cursor: string | null }>({ key: filterKey, cursor: null });
  const cursor = page.key === filterKey ? page.cursor : null;
  const setCursor = (next: string | null) => setPage({ key: filterKey, cursor: next });
  const [deleting, setDeleting] = useState<Policy | null>(null);
  const [deleteError, setDeleteError] = useState<ApiError | null>(null);

  const policies = useQuery({
    queryKey: queryKeys.policiesPage(environment.id, q, type, cursor),
    queryFn: ({ signal }) =>
      api.listPolicies(
        environment.id,
        { limit: PAGE_SIZE, cursor: cursor ?? undefined, q: q || undefined, type: type || undefined },
        signal,
      ),
    placeholderData: keepPreviousData,
  });

  const invalidate = () => queryClient.invalidateQueries({ queryKey: queryKeys.policies(environment.id) });

  const remove = useMutation({
    mutationFn: (policy: Policy) => api.deletePolicy(policy.id),
    onSuccess: (_data, policy) => {
      setDeleting(null);
      toast.success(`Policy ${policy.name} was deleted.`);
      setCursor(null);
      void invalidate();
    },
    onError: (error, policy) => {
      if (isApiError(error) && error.code === "resource_in_use") {
        setDeleteError(error);
        void invalidate();
        return;
      }
      setDeleting(null);
      toastMutationError(error, `delete ${policy.name}`);
      void invalidate();
    },
  });

  const editHref = (policy: Policy) => `/policies/${encodeURIComponent(policy.id)}`;
  const columns: ResourceColumn<Policy>[] = [
    helper.accessor("name", {
      header: "Name",
      cell: (info) => (
        <span className="flex flex-col">
          <Link href={editHref(info.row.original)} className="font-medium underline-offset-4 hover:underline">
            {info.getValue()}
          </Link>
          {info.row.original.description ? (
            <span className="line-clamp-1 text-xs text-text-muted">{info.row.original.description}</span>
          ) : null}
        </span>
      ),
    }),
    helper.accessor("type", {
      header: "Type",
      cell: (info) => <PolicyTypeBadge type={info.getValue()} />,
    }),
    helper.display({
      id: "summary",
      header: "Settings",
      cell: (info) => {
        const policy = info.row.original;
        return (
          <span className="flex flex-col gap-0.5">
            <span className="text-text-muted">{policySummary(policy)}</span>
            {policy.type === "webhook_signature" ? <ActiveSecrets count={policy.active_secret_count} /> : null}
          </span>
        );
      },
    }),
    helper.accessor("route_count", {
      header: "Routes",
      meta: { align: "right" },
      cell: (info) =>
        info.getValue() > 0 ? (
          <span className="tabular-nums">{info.getValue()}</span>
        ) : (
          <span className="text-text-muted">Not attached</span>
        ),
    }),
    helper.accessor("updated_at", {
      header: "Updated",
      cell: (info) => <RelativeTime iso={info.getValue()} />,
    }),
  ];
  if (canManage) {
    columns.push(
      helper.display({
        id: "actions",
        header: "Actions",
        meta: { align: "right", className: "w-20" },
        cell: (info) => (
          <EditDeleteActions
            name={info.row.original.name}
            onEdit={() => router.push(editHref(info.row.original))}
            onDelete={() => {
              setDeleteError(null);
              setDeleting(info.row.original);
            }}
          />
        ),
      }),
    );
  }

  const rows = policies.data?.data ?? EMPTY;
  const filtered = Boolean(q || type);
  const newButton = (size?: "sm") => (
    // A button (not a link) so the action reads the same as "New consumer"; it opens the editor page.
    <Button type="button" size={size} onClick={() => router.push("/policies/new")}>
      <PlusIcon aria-hidden /> New policy
    </Button>
  );

  return (
    <>
      <PageHeader
        title="Policies"
        description={
          <>
            Rate limits, IP allow/deny lists, CORS rules and signed-webhook checks in <EnvironmentName environment={environment} />.
            Attach them to routes in the route editor; they apply when you publish.
          </>
        }
        actions={canManage ? newButton() : null}
      />
      {!canManage ? <p className="text-sm text-text-muted">{manageSecurityHint(role, "manage policies")}</p> : null}

      <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
        <div className="relative w-full max-w-sm">
          <SearchIcon className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted" aria-hidden />
          <Input
            type="search"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder="Search policies by name…"
            aria-label="Search policies"
            maxLength={100}
            className="pl-8"
          />
        </div>
        <div className="w-full space-y-1.5 sm:w-48">
          <Label htmlFor="policies-type-filter">Type</Label>
          <NativeSelect
            id="policies-type-filter"
            value={type}
            onChange={(event) => setType(isPolicyType(event.target.value) ? event.target.value : "")}
          >
            <option value="">All types</option>
            {POLICY_TYPES.map((t) => (
              <option key={t} value={t}>
                {POLICY_TYPE_LABELS[t]}
              </option>
            ))}
          </NativeSelect>
        </div>
        {filtered ? (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => {
              setSearch("");
              setType("");
            }}
          >
            Clear filters
          </Button>
        ) : null}
      </div>

      {policies.isError ? (
        <ErrorState error={policies.error} onRetry={() => void policies.refetch()} role={role} what="This environment" />
      ) : policies.data && rows.length === 0 && !cursor ? (
        filtered ? (
          <EmptyState title="No policies match these filters." />
        ) : (
          <EmptyState
            title="No policies yet."
            description="Create a rate limit, IP allow/deny list, CORS or signed-webhook policy, then attach it to routes."
            action={canManage ? newButton("sm") : undefined}
          />
        )
      ) : (
        <ResourceTable
          caption={`Policies in ${environment.name}`}
          columns={columns}
          rows={rows}
          rowKey={(p) => p.id}
          loading={policies.isPending}
        />
      )}
      <CursorPager meta={policies.data?.meta} onCursor={setCursor} label="Policies" />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => {
          if (!open) {
            setDeleting(null);
            setDeleteError(null);
          }
        }}
        title={`Delete policy ${deleting?.name ?? ""}?`}
        description={
          <>
            <p>The policy is removed from this environment. A policy that is attached to routes cannot be deleted.</p>
            {deleteError ? (
              <div role="alert" className="space-y-1 rounded-md border border-danger/40 bg-danger-subtle p-3 text-foreground">
                <p className="font-medium">This policy is still attached to routes.</p>
                <p className="text-text-muted">Detach it in these routes first:</p>
                <RouteIdList environmentId={environment.id} routeIds={inUseRouteIds(deleteError)} />
                {deleteError.requestId ? <RequestId id={deleteError.requestId} /> : null}
              </div>
            ) : null}
          </>
        }
        confirmLabel="Delete policy"
        pendingLabel="Deleting…"
        pending={remove.isPending}
        disabled={deleteError !== null}
        onConfirm={() => deleting && remove.mutate(deleting)}
      />
    </>
  );
}

/** `active_secret_count` of a signed-webhook policy; 0 is a warning, because every delivery is then rejected. */
function ActiveSecrets({ count }: { count: number }) {
  if (count === 0) {
    return (
      <span className="flex items-start gap-1 text-xs text-warning" data-testid="policy-no-secret-warning">
        <TriangleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
        <span>No active signing secret: every delivery to attached routes is rejected.</span>
      </span>
    );
  }
  return (
    <span className="text-xs text-text-muted">
      {count} active signing secret{count === 1 ? "" : "s"}
    </span>
  );
}
