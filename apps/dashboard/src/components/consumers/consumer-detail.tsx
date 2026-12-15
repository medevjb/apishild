"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { ArrowLeftIcon, PencilIcon, PlusIcon } from "lucide-react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { useId, useState } from "react";
import { toast } from "sonner";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import { PropagationNotice } from "@/components/security/propagation-notice";
import { SecretRevealDialog, type RevealedKey } from "@/components/security/secret-reveal-dialog";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { api } from "@/lib/api/endpoints";
import type { ApiKey, Consumer, Environment, Propagation } from "@/lib/api/types";
import { formatUtc } from "@/lib/format";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity, manageSecurityHint } from "@/lib/rbac";
import { keyStatusPresentation } from "@/lib/security";

import { ConsumerSheet } from "./consumer-sheet";
import { CreateKeyDialog, RotateKeyDialog } from "./key-dialogs";

const PAGE_SIZE = 25;
const helper = resourceColumnHelper<ApiKey>();
const EMPTY: ApiKey[] = [];

/** `/consumers/{id}`: consumer details and its API keys (create, rotate, revoke). */
export function ConsumerDetail() {
  const params = useParams<{ consumerId?: string }>();
  return (
    <div className="space-y-4">
      <EnvironmentGate>
        {(environment) => <ExistingConsumer key={params.consumerId} environment={environment} consumerId={params.consumerId ?? ""} />}
      </EnvironmentGate>
    </div>
  );
}

function BackLink() {
  return (
    <div>
      <Button asChild variant="ghost" size="sm" className="-ml-2">
        <Link href="/consumers">
          <ArrowLeftIcon aria-hidden /> Consumers
        </Link>
      </Button>
    </div>
  );
}

function ExistingConsumer({ environment, consumerId }: { environment: Environment; consumerId: string }) {
  const { role } = useWorkspace();
  const consumer = useQuery({
    queryKey: queryKeys.consumer(consumerId),
    queryFn: ({ signal }) => api.getConsumer(consumerId, signal).then((r) => r.data),
    enabled: Boolean(consumerId),
  });
  if (consumer.isPending) {
    return (
      <div className="space-y-3" aria-busy="true">
        <span className="sr-only" role="status">
          Loading consumer…
        </span>
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-48 w-full" />
      </div>
    );
  }
  if (consumer.isError) {
    return (
      <>
        <BackLink />
        <ErrorState error={consumer.error} onRetry={() => void consumer.refetch()} role={role} what="This consumer" />
      </>
    );
  }
  if (consumer.data.environment_id !== environment.id) {
    return (
      <EmptyState
        title="This consumer belongs to another environment."
        description="Switch to its environment in the top bar to view it, or go back to the consumers of this environment."
        action={
          <Button asChild size="sm" variant="outline">
            <Link href="/consumers">Back to consumers</Link>
          </Button>
        }
      />
    );
  }
  return <ConsumerPage environment={environment} consumer={consumer.data} />;
}

function ConsumerPage({ environment, consumer }: { environment: Environment; consumer: Consumer }) {
  const { role } = useWorkspace();
  const canManage = canManageSecurity(role);
  const queryClient = useQueryClient();
  const [cursor, setCursor] = useState<string | null>(null);
  const [editing, setEditing] = useState(false);
  const [creating, setCreating] = useState(false);
  const [rotating, setRotating] = useState<ApiKey | null>(null);
  const [revoking, setRevoking] = useState<ApiKey | null>(null);
  // The one-time secret lives only here, and is dropped when the reveal dialog closes.
  const [revealed, setRevealed] = useState<RevealedKey | null>(null);
  const [lastRevoke, setLastRevoke] = useState<{ name: string; propagation: Propagation } | null>(null);

  const keys = useQuery({
    queryKey: queryKeys.apiKeysPage(consumer.id, cursor),
    queryFn: ({ signal }) => api.listApiKeys(consumer.id, { limit: PAGE_SIZE, cursor: cursor ?? undefined }, signal),
    placeholderData: keepPreviousData,
  });

  const refresh = () =>
    Promise.all([
      queryClient.invalidateQueries({ queryKey: queryKeys.apiKeys(consumer.id) }),
      queryClient.invalidateQueries({ queryKey: queryKeys.consumer(consumer.id) }),
      queryClient.invalidateQueries({ queryKey: queryKeys.consumers(environment.id) }),
    ]);

  const reveal = (next: RevealedKey) => {
    setCreating(false);
    setRotating(null);
    setRevealed(next);
    setCursor(null);
    void refresh();
  };

  const revoke = useMutation({
    mutationFn: (key: ApiKey) => api.revokeApiKey(key.id),
    onSuccess: (response, key) => {
      setRevoking(null);
      setLastRevoke({ name: key.name, propagation: response.meta.propagation });
      toast.success(
        response.meta.propagation === "synced"
          ? `Key ${key.name} was revoked.`
          : `Key ${key.name} was revoked. Propagation to the gateway is pending.`,
      );
      void refresh();
    },
    onError: (error, key) => {
      setRevoking(null);
      toastMutationError(error, `revoke ${key.name}`);
      void refresh();
    },
  });

  const columns: ResourceColumn<ApiKey>[] = [
    helper.accessor("name", {
      header: "Name",
      cell: (info) => <span className="font-medium">{info.getValue()}</span>,
    }),
    helper.accessor("masked_key", {
      header: "Key",
      cell: (info) => (
        <span className="flex flex-col">
          <code className="font-mono text-xs break-all">{info.getValue()}</code>
          <span className="text-xs text-text-muted">
            prefix <code className="font-mono">{info.row.original.prefix}</code>
          </span>
        </span>
      ),
    }),
    helper.accessor("status", {
      header: "Status",
      cell: (info) => {
        const presentation = keyStatusPresentation(info.row.original);
        return (
          <span className="flex flex-col items-start gap-0.5">
            <StatusBadge status={presentation} />
            <span className="text-xs text-text-muted">{presentation.description}</span>
          </span>
        );
      },
    }),
    helper.accessor("expires_at", {
      header: "Expires",
      cell: (info) => {
        const key = info.row.original;
        if (key.status === "revoked" && key.revoked_at) {
          return (
            <span className="text-text-muted">
              Revoked <RelativeTime iso={key.revoked_at} />
            </span>
          );
        }
        return info.getValue() ? <RelativeTime iso={info.getValue()} showAbsolute /> : <span className="text-text-muted">Never</span>;
      },
    }),
    helper.accessor("created_at", {
      header: "Created",
      cell: (info) => (
        <span className="flex flex-col">
          <RelativeTime iso={info.getValue()} />
          <span className="text-xs text-text-muted">{info.row.original.created_by ? `by ${info.row.original.created_by.name}` : null}</span>
        </span>
      ),
    }),
  ];
  if (canManage) {
    columns.push(
      helper.display({
        id: "actions",
        header: "Actions",
        meta: { align: "right" },
        cell: (info) => (
          <KeyActions apiKey={info.row.original} onRotate={setRotating} onRevoke={setRevoking} />
        ),
      }),
    );
  }

  const rows = keys.data?.data ?? EMPTY;

  return (
    <>
      <BackLink />
      <PageHeader
        title={consumer.name}
        description={
          <>
            {consumer.description ? <span className="block">{consumer.description}</span> : null}
            Consumer in <EnvironmentName environment={environment} /> · {consumer.active_key_count} active key
            {consumer.active_key_count === 1 ? "" : "s"} · created {formatUtc(consumer.created_at)}
          </>
        }
        actions={
          canManage ? (
            <>
              <Button type="button" variant="outline" onClick={() => setEditing(true)}>
                <PencilIcon aria-hidden /> Edit consumer
              </Button>
              <Button type="button" onClick={() => setCreating(true)}>
                <PlusIcon aria-hidden /> Create key
              </Button>
            </>
          ) : null
        }
      />
      {!canManage ? <p className="text-sm text-text-muted">{manageSecurityHint(role, "create, rotate or revoke keys")}</p> : null}

      <section aria-labelledby="keys-heading" className="space-y-3">
        <div className="space-y-1">
          <h2 id="keys-heading" className="text-base font-medium">
            API keys
          </h2>
          <p className="text-sm text-text-muted">
            Clients send a key in the <code className="font-mono text-xs">X-API-Key</code> header to routes that use API key
            authentication. Only the prefix is stored in readable form; a key cannot be shown again after it is created.
          </p>
        </div>
        {lastRevoke ? (
          <div className="space-y-1" aria-live="polite">
            <p className="text-sm">
              Key <strong>{lastRevoke.name}</strong> was revoked.
            </p>
            <PropagationNotice propagation={lastRevoke.propagation} action="revoke" />
          </div>
        ) : null}

        {keys.isError ? (
          <ErrorState error={keys.error} onRetry={() => void keys.refetch()} role={role} what="This consumer" />
        ) : keys.data && rows.length === 0 && !cursor ? (
          <EmptyState
            title="No keys yet."
            description="Create a key and give it to this client. It is shown once."
            action={
              canManage ? (
                <Button type="button" size="sm" onClick={() => setCreating(true)}>
                  <PlusIcon aria-hidden /> Create key
                </Button>
              ) : undefined
            }
          />
        ) : (
          <ResourceTable
            caption={`API keys of ${consumer.name}`}
            columns={columns}
            rows={rows}
            rowKey={(k) => k.id}
            loading={keys.isPending}
          />
        )}
        <CursorPager meta={keys.data?.meta} onCursor={setCursor} label="API keys" />
      </section>

      {canManage ? (
        <>
          <CreateKeyDialog consumer={consumer} open={creating} onOpenChange={setCreating} onRevealed={reveal} />
          <RotateKeyDialog
            apiKey={rotating}
            onOpenChange={(open) => !open && setRotating(null)}
            onRevealed={reveal}
            onStateChanged={() => void refresh()}
          />
          <ConfirmDialog
            open={revoking !== null}
            onOpenChange={(open) => !open && setRevoking(null)}
            title={`Revoke key ${revoking?.name ?? ""}?`}
            description={
              <>
                <p>
                  <code className="font-mono text-foreground">{revoking?.masked_key}</code> stops working: requests that use it
                  are rejected with 401 at the gateway within about 5 seconds, without a publish.
                </p>
                <p>This cannot be undone. Create or rotate a key to give the client a new one.</p>
              </>
            }
            confirmLabel="Revoke key"
            pendingLabel="Revoking…"
            pending={revoke.isPending}
            onConfirm={() => revoking && revoke.mutate(revoking)}
          />
          <ConsumerSheet
            open={editing}
            onOpenChange={setEditing}
            environment={environment}
            consumer={consumer}
            onSaved={(saved) => {
              toast.success(`Consumer ${saved.name} was saved.`);
              setEditing(false);
              queryClient.setQueryData(queryKeys.consumer(saved.id), saved);
              void queryClient.invalidateQueries({ queryKey: queryKeys.consumers(environment.id) });
            }}
          />
        </>
      ) : null}
      <SecretRevealDialog revealed={revealed} onClose={() => setRevealed(null)} />
    </>
  );
}

/** Rotate/revoke buttons for an active key; the key name is the buttons' accessible description. */
function KeyActions({
  apiKey,
  onRotate,
  onRevoke,
}: {
  apiKey: ApiKey;
  onRotate: (key: ApiKey) => void;
  onRevoke: (key: ApiKey) => void;
}) {
  const descriptionId = useId();
  if (apiKey.status !== "active") return <span className="text-xs text-text-muted">No actions</span>;
  return (
    <span className="inline-flex flex-wrap justify-end gap-1">
      <span id={descriptionId} className="sr-only">
        Key {apiKey.name}
      </span>
      <Button
        type="button"
        variant="outline"
        size="sm"
        aria-describedby={descriptionId}
        disabled={Boolean(apiKey.rotated_to_key_id)}
        title={apiKey.rotated_to_key_id ? "Already rotated" : undefined}
        onClick={() => onRotate(apiKey)}
      >
        Rotate key
      </Button>
      <Button type="button" variant="outline" size="sm" aria-describedby={descriptionId} onClick={() => onRevoke(apiKey)}>
        Revoke key
      </Button>
    </span>
  );
}
