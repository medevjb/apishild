"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PlusIcon, RefreshCwIcon, TriangleAlertIcon } from "lucide-react";
import { useId, useState } from "react";
import { toast } from "sonner";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { NativeSelect } from "@/components/forms/native-select";
import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import { PropagationNotice } from "@/components/security/propagation-notice";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { api } from "@/lib/api/endpoints";
import type { Propagation, WebhookSecret, WebhookSecretStatus, WebhookSignaturePolicy } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity, manageSecurityHint } from "@/lib/rbac";
import { WEBHOOK_PROVIDER_LABELS, webhookSecretStatusPresentation } from "@/lib/security";

import { AddWebhookSecretDialog, WebhookSecretRevealDialog, type RevealedWebhookSecret } from "./webhook-secret-dialogs";

const PAGE_SIZE = 25;
const helper = resourceColumnHelper<WebhookSecret>();
const EMPTY: WebhookSecret[] = [];
const STATUSES: { value: WebhookSecretStatus; label: string }[] = [
  { value: "active", label: "Active" },
  { value: "expired", label: "Expired" },
  { value: "revoked", label: "Revoked" },
];

const REVOKED_REASON_TEXT: Record<string, string> = {
  user: "by a member",
  rotated: "by rotation",
  policy_deleted: "with its policy",
};

/** Warning shown wherever a signed-webhook policy has no usable secret (docs/openapi.yaml `active_secret_count`). */
export function NoActiveSecretWarning({ className }: { className?: string }) {
  return (
    <div
      role="note"
      data-testid="webhook-no-secret-warning"
      className={`flex items-start gap-2 rounded-md border border-warning/50 bg-warning-subtle p-3 text-sm ${className ?? ""}`}
    >
      <TriangleAlertIcon className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />
      <p>
        <strong>No active signing secret.</strong> Every delivery to attached routes is rejected with 401 until a secret is
        added.
      </p>
    </div>
  );
}

/**
 * Signing secrets of a signed-webhook policy (docs/API.md §16): metadata list with cursor
 * pagination, add/rotate with a one-time reveal of generated values, revoke with confirmation.
 * Secret values exist only in this component's state (generated) or the dialog's (pasted).
 */
export function WebhookSecretsPanel({ policy }: { policy: WebhookSignaturePolicy }) {
  const { role } = useWorkspace();
  const canManage = canManageSecurity(role);
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<WebhookSecretStatus | "">("");
  const [page, setPage] = useState<{ status: string; cursor: string | null }>({ status: "", cursor: null });
  const cursor = page.status === status ? page.cursor : null;
  const setCursor = (next: string | null) => setPage({ status, cursor: next });
  const [adding, setAdding] = useState(false);
  const [revoking, setRevoking] = useState<WebhookSecret | null>(null);
  // A generated value lives only here and is dropped when the reveal dialog closes.
  const [revealed, setRevealed] = useState<RevealedWebhookSecret | null>(null);
  const [lastChange, setLastChange] = useState<{ text: string; propagation: Propagation; action: "create" | "revoke" } | null>(
    null,
  );
  const provider = policy.config.provider;
  const activeCount = policy.active_secret_count;

  const secrets = useQuery({
    queryKey: queryKeys.webhookSecretsPage(policy.id, status, cursor),
    queryFn: ({ signal }) =>
      api.listWebhookSecrets(policy.id, { limit: PAGE_SIZE, cursor: cursor ?? undefined, status: status || undefined }, signal),
    placeholderData: keepPreviousData,
  });

  const refresh = () =>
    Promise.all([
      queryClient.invalidateQueries({ queryKey: queryKeys.webhookSecrets(policy.id) }),
      queryClient.invalidateQueries({ queryKey: queryKeys.policy(policy.id) }),
      queryClient.invalidateQueries({ queryKey: queryKeys.policies(policy.environment_id) }),
    ]);

  const onAdded = (result: { secret: WebhookSecret; value: string | null; propagation: Propagation }) => {
    setAdding(false);
    setCursor(null);
    setLastChange({
      text: `Secret ${result.secret.fingerprint} was added.`,
      propagation: result.propagation,
      action: "create",
    });
    if (result.value !== null) {
      setRevealed({ value: result.value, fingerprint: result.secret.fingerprint, provider, propagation: result.propagation });
    } else {
      toast.success(`Secret ${result.secret.fingerprint} was added.`);
    }
    void refresh();
  };

  const revoke = useMutation({
    mutationFn: (secret: WebhookSecret) => api.revokeWebhookSecret(secret.id),
    onSuccess: (response, secret) => {
      setRevoking(null);
      setLastChange({ text: `Secret ${secret.fingerprint} was revoked.`, propagation: response.meta.propagation, action: "revoke" });
      toast.success(
        response.meta.propagation === "synced"
          ? `Secret ${secret.fingerprint} was revoked.`
          : `Secret ${secret.fingerprint} was revoked. Propagation to the gateway is pending.`,
      );
      void refresh();
    },
    onError: (error, secret) => {
      setRevoking(null);
      toastMutationError(error, `revoke secret ${secret.fingerprint}`);
      void refresh();
    },
  });

  const columns: ResourceColumn<WebhookSecret>[] = [
    helper.accessor("fingerprint", {
      header: "Fingerprint",
      cell: (info) => <code className="font-mono text-xs">{info.getValue()}</code>,
    }),
    helper.accessor("source", {
      header: "Source",
      cell: (info) => (info.getValue() === "generated" ? "Generated" : "Pasted"),
    }),
    helper.accessor("status", {
      header: "Status",
      cell: (info) => {
        const presentation = webhookSecretStatusPresentation(info.row.original);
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
        const secret = info.row.original;
        if (secret.revoked_at) {
          return (
            <span className="text-text-muted">
              Revoked <RelativeTime iso={secret.revoked_at} />
              {secret.revoked_reason && REVOKED_REASON_TEXT[secret.revoked_reason] ? ` ${REVOKED_REASON_TEXT[secret.revoked_reason]}` : ""}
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
        cell: (info) => <SecretActions secret={info.row.original} onRevoke={setRevoking} />,
      }),
    );
  }

  const rows = secrets.data?.data ?? EMPTY;
  const addLabel = activeCount > 0 ? "Rotate secret" : "Add secret";
  const AddIcon = activeCount > 0 ? RefreshCwIcon : PlusIcon;
  const addButton = (size?: "sm") => (
    <Button type="button" size={size} onClick={() => setAdding(true)}>
      <AddIcon aria-hidden /> {addLabel}
    </Button>
  );
  const lastActive = revoking?.status === "active" && activeCount <= 1;

  return (
    <section aria-labelledby="webhook-secrets-heading" className="max-w-5xl space-y-3 border-t pt-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="space-y-1">
          <h2 id="webhook-secrets-heading" className="text-base font-medium">
            Signing secrets
          </h2>
          <p className="text-sm text-text-muted">
            {activeCount} of 2 active. The gateway accepts a {WEBHOOK_PROVIDER_LABELS[provider]} delivery when its signature
            matches any active secret. Secret values are stored encrypted and are never shown again after they are added;
            the fingerprint tells secrets apart. Changes take effect without a publish.
          </p>
        </div>
        {canManage ? addButton() : null}
      </div>
      {!canManage ? <p className="text-sm text-text-muted">{manageSecurityHint(role, "add, rotate or revoke signing secrets")}</p> : null}
      {activeCount === 0 ? <NoActiveSecretWarning /> : null}
      {lastChange ? (
        <div className="space-y-1" aria-live="polite">
          <p className="text-sm">{lastChange.text}</p>
          <PropagationNotice propagation={lastChange.propagation} action={lastChange.action} subject="secret" />
        </div>
      ) : null}

      <div className="w-full space-y-1.5 sm:w-48">
        <Label htmlFor="webhook-secrets-status">Status</Label>
        <NativeSelect
          id="webhook-secrets-status"
          value={status}
          onChange={(event) => setStatus(STATUSES.find((s) => s.value === event.target.value)?.value ?? "")}
        >
          <option value="">All statuses</option>
          {STATUSES.map((s) => (
            <option key={s.value} value={s.value}>
              {s.label}
            </option>
          ))}
        </NativeSelect>
      </div>

      {secrets.isError ? (
        <ErrorState error={secrets.error} onRetry={() => void secrets.refetch()} role={role} what="This policy" />
      ) : secrets.data && rows.length === 0 && !cursor ? (
        status ? (
          <EmptyState title="No secrets with this status." />
        ) : (
          <EmptyState
            title="No signing secrets yet."
            description={`Add the secret ${WEBHOOK_PROVIDER_LABELS[provider]} signs deliveries with. Until then every delivery is rejected.`}
            action={canManage ? addButton("sm") : undefined}
          />
        )
      ) : (
        <ResourceTable
          caption={`Signing secrets of ${policy.name}`}
          columns={columns}
          rows={rows}
          rowKey={(s) => s.id}
          loading={secrets.isPending}
        />
      )}
      <CursorPager meta={secrets.data?.meta} onCursor={setCursor} label="Signing secrets" />

      {canManage ? (
        <>
          <AddWebhookSecretDialog
            policy={policy}
            open={adding}
            onOpenChange={setAdding}
            onAdded={onAdded}
            onLimitReached={() => void refresh()}
          />
          <ConfirmDialog
            open={revoking !== null}
            onOpenChange={(open) => !open && setRevoking(null)}
            title={`Revoke secret ${revoking?.fingerprint ?? ""}?`}
            description={
              <>
                <p>
                  Deliveries signed with this secret are rejected with 401 at the gateway within about 5 seconds, without a
                  publish. This cannot be undone.
                </p>
                {lastActive ? (
                  <p role="alert" data-testid="webhook-last-secret-warning" className="font-medium text-foreground">
                    This is the last active secret. After revoking it, every delivery to the attached routes is rejected
                    until you add a new secret.
                  </p>
                ) : null}
              </>
            }
            confirmLabel="Revoke secret"
            pendingLabel="Revoking…"
            pending={revoke.isPending}
            onConfirm={() => revoking && revoke.mutate(revoking)}
          />
        </>
      ) : null}
      <WebhookSecretRevealDialog revealed={revealed} onClose={() => setRevealed(null)} />
    </section>
  );
}

function SecretActions({ secret, onRevoke }: { secret: WebhookSecret; onRevoke: (secret: WebhookSecret) => void }) {
  const descriptionId = useId();
  if (secret.status !== "active") return <span className="text-xs text-text-muted">No actions</span>;
  return (
    <>
      <span id={descriptionId} className="sr-only">
        Secret {secret.fingerprint}
      </span>
      <Button type="button" variant="outline" size="sm" aria-describedby={descriptionId} onClick={() => onRevoke(secret)}>
        Revoke secret
      </Button>
    </>
  );
}
