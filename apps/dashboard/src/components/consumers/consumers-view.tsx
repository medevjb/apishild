"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PlusIcon, SearchIcon } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { RelativeTime } from "@/components/gateway/time";
import { useDebounced } from "@/components/services/services-view";
import { EditDeleteActions } from "@/components/settings/row-actions";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { api } from "@/lib/api/endpoints";
import type { Consumer, Environment } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity, manageSecurityHint } from "@/lib/rbac";

import { ConsumerSheet } from "./consumer-sheet";

const PAGE_SIZE = 25;
const helper = resourceColumnHelper<Consumer>();
const EMPTY: Consumer[] = [];

export function ConsumersView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>{(environment) => <ConsumersList key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

function ConsumersList({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const canManage = canManageSecurity(role);
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const q = useDebounced(search.trim()).slice(0, 100);
  const [page, setPage] = useState<{ key: string; cursor: string | null }>({ key: q, cursor: null });
  const cursor = page.key === q ? page.cursor : null;
  const setCursor = (next: string | null) => setPage({ key: q, cursor: next });
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Consumer | null>(null);
  const [deleting, setDeleting] = useState<Consumer | null>(null);

  const consumers = useQuery({
    queryKey: queryKeys.consumersPage(environment.id, q, cursor),
    queryFn: ({ signal }) =>
      api.listConsumers(environment.id, { limit: PAGE_SIZE, cursor: cursor ?? undefined, q: q || undefined }, signal),
    placeholderData: keepPreviousData,
  });

  const invalidate = () => queryClient.invalidateQueries({ queryKey: queryKeys.consumers(environment.id) });

  const remove = useMutation({
    mutationFn: (consumer: Consumer) => api.deleteConsumer(consumer.id),
    onSuccess: (_data, consumer) => {
      setDeleting(null);
      toast.success(`Consumer ${consumer.name} was deleted and its keys were revoked.`);
      setCursor(null);
      void invalidate();
    },
    onError: (error, consumer) => {
      setDeleting(null);
      toastMutationError(error, `delete ${consumer.name}`);
      void invalidate();
    },
  });

  const columns: ResourceColumn<Consumer>[] = [
    helper.accessor("name", {
      header: "Name",
      cell: (info) => (
        <span className="flex flex-col">
          <Link
            href={`/consumers/${encodeURIComponent(info.row.original.id)}`}
            className="font-medium underline-offset-4 hover:underline"
          >
            {info.getValue()}
          </Link>
          {info.row.original.description ? (
            <span className="line-clamp-1 text-xs text-text-muted">{info.row.original.description}</span>
          ) : null}
        </span>
      ),
    }),
    helper.accessor("active_key_count", {
      header: "Active keys",
      meta: { align: "right" },
      cell: (info) => <span className="tabular-nums">{info.getValue()}</span>,
    }),
    helper.accessor("created_at", {
      header: "Created",
      cell: (info) => <RelativeTime iso={info.getValue()} />,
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
            onEdit={() => setEditing(info.row.original)}
            onDelete={() => setDeleting(info.row.original)}
          />
        ),
      }),
    );
  }

  const rows = consumers.data?.data ?? EMPTY;
  const newButton = (size?: "sm") => (
    <Button type="button" size={size} onClick={() => setCreating(true)}>
      <PlusIcon aria-hidden /> New consumer
    </Button>
  );

  return (
    <>
      <PageHeader
        title="Consumers"
        description={
          <>
            API clients of <EnvironmentName environment={environment} /> and their keys. Consumers and keys take effect at
            the gateway without a publish.
          </>
        }
        actions={canManage ? newButton() : null}
      />
      {!canManage ? <p className="text-sm text-text-muted">{manageSecurityHint(role, "manage consumers and keys")}</p> : null}

      <div className="relative max-w-sm">
        <SearchIcon className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted" aria-hidden />
        <Input
          type="search"
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          placeholder="Search consumers by name…"
          aria-label="Search consumers"
          maxLength={100}
          className="pl-8"
        />
      </div>

      {consumers.isError ? (
        <ErrorState error={consumers.error} onRetry={() => void consumers.refetch()} role={role} what="This environment" />
      ) : consumers.data && rows.length === 0 && !cursor ? (
        q ? (
          <EmptyState
            title={`No consumers match “${q}”.`}
            action={
              <Button type="button" size="sm" variant="outline" onClick={() => setSearch("")}>
                Clear search
              </Button>
            }
          />
        ) : (
          <EmptyState
            title="No consumers yet."
            description="Create a consumer for each API client, then issue it keys for routes that use API key authentication."
            action={canManage ? newButton("sm") : undefined}
          />
        )
      ) : (
        <ResourceTable
          caption={`Consumers in ${environment.name}`}
          columns={columns}
          rows={rows}
          rowKey={(c) => c.id}
          loading={consumers.isPending}
        />
      )}
      <CursorPager meta={consumers.data?.meta} onCursor={setCursor} label="Consumers" />

      <ConsumerSheet
        open={creating}
        onOpenChange={setCreating}
        environment={environment}
        onSaved={(consumer) => {
          toast.success(`Consumer ${consumer.name} was created. Create a key for it next.`);
          setCreating(false);
          void invalidate();
        }}
      />
      <ConsumerSheet
        open={editing !== null}
        onOpenChange={(open) => !open && setEditing(null)}
        environment={environment}
        consumer={editing ?? undefined}
        onSaved={(consumer) => {
          toast.success(`Consumer ${consumer.name} was saved.`);
          setEditing(null);
          queryClient.setQueryData(queryKeys.consumer(consumer.id), consumer);
          void invalidate();
        }}
      />
      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={`Delete consumer ${deleting?.name ?? ""}?`}
        description={
          <p>
            Its {deleting?.active_key_count ?? 0} active key{deleting?.active_key_count === 1 ? "" : "s"} are revoked at
            once. Requests that use them are rejected with 401 at the gateway, without a publish.
          </p>
        }
        confirmLabel="Delete consumer"
        pendingLabel="Deleting…"
        pending={remove.isPending}
        onConfirm={() => deleting && remove.mutate(deleting)}
      />
    </>
  );
}
