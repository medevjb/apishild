"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PlusIcon, SearchIcon } from "lucide-react";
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
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { RelativeTime } from "@/components/gateway/time";
import { RouteIdList } from "@/components/policies/used-by-routes";
import { useDebounced } from "@/components/services/services-view";
import { EditDeleteActions } from "@/components/settings/row-actions";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ApiError, inUseRouteIds, isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { Environment, JwtIssuer } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity, manageSecurityHint } from "@/lib/rbac";

import { JwksSourceStatus } from "./jwks-status";

const PAGE_SIZE = 25;
const helper = resourceColumnHelper<JwtIssuer>();
const EMPTY: JwtIssuer[] = [];

export function JwtIssuersView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>{(environment) => <IssuersList key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

function IssuersList({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const canManage = canManageSecurity(role);
  const router = useRouter();
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const q = useDebounced(search.trim()).slice(0, 100);
  const [page, setPage] = useState<{ key: string; cursor: string | null }>({ key: q, cursor: null });
  const cursor = page.key === q ? page.cursor : null;
  const setCursor = (next: string | null) => setPage({ key: q, cursor: next });
  const [deleting, setDeleting] = useState<JwtIssuer | null>(null);
  const [deleteError, setDeleteError] = useState<ApiError | null>(null);

  const issuers = useQuery({
    queryKey: queryKeys.jwtIssuersPage(environment.id, q, cursor),
    queryFn: ({ signal }) =>
      api.listJwtIssuers(environment.id, { limit: PAGE_SIZE, cursor: cursor ?? undefined, q: q || undefined }, signal),
    placeholderData: keepPreviousData,
  });

  const invalidate = () => queryClient.invalidateQueries({ queryKey: queryKeys.jwtIssuers(environment.id) });

  const remove = useMutation({
    mutationFn: (issuer: JwtIssuer) => api.deleteJwtIssuer(issuer.id),
    onSuccess: (_data, issuer) => {
      setDeleting(null);
      toast.success(`Issuer ${issuer.name} was deleted.`);
      setCursor(null);
      void invalidate();
    },
    onError: (error, issuer) => {
      if (isApiError(error) && error.code === "resource_in_use") {
        setDeleteError(error);
        void invalidate();
        return;
      }
      setDeleting(null);
      toastMutationError(error, `delete ${issuer.name}`);
      void invalidate();
    },
  });

  const editHref = (issuer: JwtIssuer) => `/jwt-issuers/${encodeURIComponent(issuer.id)}`;
  const columns: ResourceColumn<JwtIssuer>[] = [
    helper.accessor("name", {
      header: "Name",
      cell: (info) => (
        <span className="flex min-w-0 flex-col">
          <Link href={editHref(info.row.original)} className="font-medium underline-offset-4 hover:underline">
            {info.getValue()}
          </Link>
          <code className="font-mono text-xs break-all text-text-muted">{info.row.original.issuer}</code>
        </span>
      ),
    }),
    helper.display({
      id: "audiences",
      header: "Audiences",
      cell: (info) => <span className="text-text-muted">{info.row.original.audiences.join(", ")}</span>,
    }),
    helper.display({
      id: "keys",
      header: "Signing keys",
      cell: (info) => <JwksSourceStatus issuer={info.row.original} compact />,
    }),
    helper.accessor("route_count", {
      header: "Routes",
      meta: { align: "right" },
      cell: (info) =>
        info.getValue() > 0 ? <span className="tabular-nums">{info.getValue()}</span> : <span className="text-text-muted">Not used</span>,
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

  const rows = issuers.data?.data ?? EMPTY;
  const newButton = (size?: "sm") => (
    // A button (not a link) so the action reads the same as "New consumer"; it opens the editor page.
    <Button type="button" size={size} onClick={() => router.push("/jwt-issuers/new")}>
      <PlusIcon aria-hidden /> New issuer
    </Button>
  );

  return (
    <>
      <PageHeader
        title="JWT issuers"
        description={
          <>
            Identity providers whose tokens routes with JWT authentication accept, in{" "}
            <EnvironmentName environment={environment} />. Key changes reach the gateway on the next publish.
          </>
        }
        actions={canManage ? newButton() : null}
      />
      {!canManage ? <p className="text-sm text-text-muted">{manageSecurityHint(role, "manage JWT issuers")}</p> : null}

      <div className="relative max-w-sm">
        <SearchIcon className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted" aria-hidden />
        <Input
          type="search"
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          placeholder="Search issuers by name…"
          aria-label="Search issuers"
          maxLength={100}
          className="pl-8"
        />
      </div>

      {issuers.isError ? (
        <ErrorState error={issuers.error} onRetry={() => void issuers.refetch()} role={role} what="This environment" />
      ) : issuers.data && rows.length === 0 && !cursor ? (
        q ? (
          <EmptyState
            title={`No issuers match “${q}”.`}
            action={
              <Button type="button" size="sm" variant="outline" onClick={() => setSearch("")}>
                Clear search
              </Button>
            }
          />
        ) : (
          <EmptyState
            title="No JWT issuers yet."
            description="Add your identity provider's issuer and public keys (JWKS) to protect routes with JWT authentication."
            action={canManage ? newButton("sm") : undefined}
          />
        )
      ) : (
        <ResourceTable
          caption={`JWT issuers in ${environment.name}`}
          columns={columns}
          rows={rows}
          rowKey={(i) => i.id}
          loading={issuers.isPending}
        />
      )}
      <CursorPager meta={issuers.data?.meta} onCursor={setCursor} label="JWT issuers" />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => {
          if (!open) {
            setDeleting(null);
            setDeleteError(null);
          }
        }}
        title={`Delete issuer ${deleting?.name ?? ""}?`}
        description={
          <>
            <p>The issuer and its stored keys are removed. An issuer used by routes cannot be deleted.</p>
            {deleteError ? (
              <div role="alert" className="space-y-1 rounded-md border border-danger/40 bg-danger-subtle p-3 text-foreground">
                <p className="font-medium">This issuer is still used by routes.</p>
                <p className="text-text-muted">Change their authentication first:</p>
                <RouteIdList environmentId={environment.id} routeIds={inUseRouteIds(deleteError)} />
                {deleteError.requestId ? <RequestId id={deleteError.requestId} /> : null}
              </div>
            ) : null}
          </>
        }
        confirmLabel="Delete issuer"
        pendingLabel="Deleting…"
        pending={remove.isPending}
        disabled={deleteError !== null}
        onConfirm={() => deleting && remove.mutate(deleting)}
      />
    </>
  );
}
