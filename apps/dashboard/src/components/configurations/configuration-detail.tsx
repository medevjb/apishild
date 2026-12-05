"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { ArrowLeftIcon, RotateCcwIcon } from "lucide-react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { useRef, useState } from "react";
import { toast } from "sonner";

import { RequestId } from "@/components/feedback/copy-button";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { Digest } from "@/components/gateway/digest";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { MethodList } from "@/components/gateway/method-badge";
import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { api } from "@/lib/api/endpoints";
import { isApiError } from "@/lib/api/errors";
import type { ConfigurationVersionDetail, Environment } from "@/lib/api/types";
import { versionLabel } from "@/lib/format";
import { createIdempotencyKeys, runIdempotent, shouldReuseKey } from "@/lib/idempotency";
import { queryKeys } from "@/lib/queries";
import { canEditGateway, editGatewayHint } from "@/lib/rbac";

import { DeploymentProgress } from "./deployment-progress";
import { DiffView } from "./diff-view";
import { useDeploymentTracker } from "./use-deployment-tracker";

const DEFAULT_AGAINST = "__previous__";

export function ConfigurationDetail() {
  const params = useParams<{ configurationId: string }>();
  return (
    <div className="space-y-5">
      <EnvironmentGate>
        {(environment) => (
          <VersionLoader key={params.configurationId} environment={environment} id={params.configurationId ?? ""} />
        )}
      </EnvironmentGate>
    </div>
  );
}

function VersionLoader({ environment, id }: { environment: Environment; id: string }) {
  const { role } = useWorkspace();
  const version = useQuery({
    queryKey: queryKeys.configuration(id),
    queryFn: ({ signal }) => api.getConfiguration(id, signal).then((r) => r.data),
    enabled: Boolean(id),
    staleTime: Infinity, // versions are immutable, except is_applied (refetched on mount)
    refetchOnMount: "always",
  });
  if (version.isPending) {
    return (
      <div className="space-y-3" aria-busy="true">
        <span className="sr-only" role="status">
          Loading version…
        </span>
        <Skeleton className="h-8 w-48" />
        <Skeleton className="h-48 w-full" />
      </div>
    );
  }
  if (version.isError) {
    return <ErrorState error={version.error} onRetry={() => void version.refetch()} role={role} what="This version" />;
  }
  if (version.data.environment_id !== environment.id) {
    return (
      <EmptyState
        title="This version belongs to another environment."
        description="Switch to its environment in the top bar to view it."
        action={
          <Button asChild size="sm" variant="outline">
            <Link href="/configurations">Back to configurations</Link>
          </Button>
        }
      />
    );
  }
  return <VersionView environment={environment} version={version.data} />;
}

function VersionView({ environment, version }: { environment: Environment; version: ConfigurationVersionDetail }) {
  const { role } = useWorkspace();
  const canEdit = canEditGateway(role);
  const [against, setAgainst] = useState<string>(DEFAULT_AGAINST);
  const [rollbackOpen, setRollbackOpen] = useState(false);
  const [rollbackError, setRollbackError] = useState<{ error: unknown; retryable: boolean } | null>(null);
  const keys = useRef(createIdempotencyKeys());
  const { tracked, track } = useDeploymentTracker(environment.id, environment.name);

  const versions = useQuery({
    queryKey: queryKeys.configurationsAll(environment.id),
    queryFn: ({ signal }) => api.listConfigurations(environment.id, { limit: 100 }, signal),
  });
  const againstId = against === DEFAULT_AGAINST ? null : against;
  const diff = useQuery({
    queryKey: queryKeys.configurationDiff(version.id, againstId),
    queryFn: ({ signal }) => api.diffConfigurations(version.id, againstId, signal).then((r) => r.data),
    staleTime: Infinity,
  });

  const rollback = useMutation({
    mutationFn: () => {
      const body = { configuration_version_id: version.id, note: null };
      return runIdempotent(keys.current, `rollback:${environment.id}:${JSON.stringify(body)}`, (key) =>
        api.rollbackConfiguration(environment.id, body, key),
      );
    },
    onSuccess: (accepted) => {
      setRollbackOpen(false);
      setRollbackError(null);
      track(accepted);
    },
    onError: (error) => {
      if (isApiError(error) && error.code === "no_changes") {
        setRollbackOpen(false);
        toast.info(`Nothing to roll back: ${versionLabel(version.number)} matches what the gateway already has.`);
        return;
      }
      setRollbackError({ error, retryable: shouldReuseKey(error) });
    },
  });

  const others = (versions.data?.data ?? []).filter((v) => v.id !== version.id);
  const reasonId = "version-readonly-reason";

  return (
    <>
      <div>
        <Button asChild variant="ghost" size="sm" className="-ml-2">
          <Link href="/configurations">
            <ArrowLeftIcon aria-hidden /> Configurations
          </Link>
        </Button>
      </div>
      <PageHeader
        title={`Configuration ${versionLabel(version.number)}`}
        description={
          <>
            Immutable snapshot of <EnvironmentName environment={environment} />
            {version.note ? ` · ${version.note}` : ""}
          </>
        }
        actions={
          version.is_applied ? (
            <StatusBadge status={{ label: "Applied", tone: "success", icon: "check", description: "Current applied version." }} />
          ) : (
            <Button
              type="button"
              variant="outline"
              disabled={!canEdit}
              aria-describedby={!canEdit ? reasonId : undefined}
              onClick={() => {
                setRollbackError(null);
                setRollbackOpen(true);
              }}
            >
              <RotateCcwIcon aria-hidden /> Rollback
            </Button>
          )
        }
      />
      {!canEdit && !version.is_applied ? (
        <p id={reasonId} className="text-sm text-text-muted">
          {editGatewayHint(role)}
        </p>
      ) : null}

      <dl className="grid gap-3 rounded-lg border bg-surface-1 p-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
        <Meta label="Source">
          {version.source === "rollback" ? "Rollback" : "Publish"}
          {version.rolled_back_from_version_id ? (
            <Link href={`/configurations/${version.rolled_back_from_version_id}`} className="ml-1 underline underline-offset-4">
              (source version)
            </Link>
          ) : null}
        </Meta>
        <Meta label="Digest">
          <Digest value={version.digest} />
        </Meta>
        <Meta label="Created">
          <RelativeTime iso={version.created_at} showAbsolute />
          {version.created_by ? <span className="block text-xs text-text-muted">by {version.created_by.name}</span> : null}
        </Meta>
        <Meta label="Contents">
          {version.service_count} services · {version.route_count} routes
          <span className="block font-mono text-xs text-text-muted">{version.spec.environment.hostname}</span>
        </Meta>
      </dl>

      {tracked ? <DeploymentProgress deployment={tracked.deployment} timedOut={tracked.phase === "timeout"} pollError={tracked.pollError} /> : null}

      <section aria-labelledby="compare-heading" className="space-y-3 rounded-lg border p-4">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <h2 id="compare-heading" className="text-base font-medium">
            Compare
          </h2>
          <div className="w-full space-y-1.5 sm:w-64">
            <Label htmlFor="compare-against">Compare against</Label>
            <Select value={against} onValueChange={setAgainst}>
              <SelectTrigger id="compare-against" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={DEFAULT_AGAINST}>
                  {version.number > 1 ? `Previous version (${versionLabel(version.number - 1)})` : "Empty configuration"}
                </SelectItem>
                {others.map((v) => (
                  <SelectItem key={v.id} value={v.id}>
                    {versionLabel(v.number)}
                    {v.is_applied ? " (applied)" : ""}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </div>
        {diff.isPending ? (
          <Skeleton className="h-24 w-full" />
        ) : diff.isError ? (
          <ErrorState error={diff.error} onRetry={() => void diff.refetch()} title="Could not load the diff" />
        ) : (
          <DiffView diff={diff.data} />
        )}
      </section>

      <section aria-labelledby="snapshot-services" className="space-y-2">
        <h2 id="snapshot-services" className="text-base font-medium">
          Services in {versionLabel(version.number)}
        </h2>
        {version.spec.services.length === 0 ? (
          <p className="text-sm text-text-muted">No services.</p>
        ) : (
          <ul className="grid gap-2 md:grid-cols-2">
            {version.spec.services.map((s) => (
              <li key={s.id} className="rounded-md border bg-surface-1 p-3 text-sm">
                <p className="font-medium">{s.name}</p>
                <p className="font-mono text-xs text-text-muted">
                  {s.targets.map((t) => `${t.host}:${t.port} w${t.weight}`).join(", ")}
                </p>
                <p className="text-xs text-text-muted">
                  Timeouts {s.connect_timeout_ms} / {s.request_timeout_ms} ms
                </p>
              </li>
            ))}
          </ul>
        )}
      </section>
      <section aria-labelledby="snapshot-routes" className="space-y-2">
        <h2 id="snapshot-routes" className="text-base font-medium">
          Routes in {versionLabel(version.number)}
        </h2>
        {version.spec.routes.length === 0 ? (
          <p className="text-sm text-text-muted">No routes.</p>
        ) : (
          <ul className="space-y-1.5">
            {version.spec.routes.map((r) => (
              <li key={r.id} className="flex flex-wrap items-center gap-2 rounded-md border bg-surface-1 p-2 text-sm">
                <MethodList methods={r.methods} />
                <code className="font-mono text-xs break-all">{r.path}</code>
                <span className="text-xs text-text-muted">
                  {r.name} · {r.path_match} · priority {r.priority}
                  {r.prefix_rewrite ? ` · rewrite ${r.prefix_rewrite}` : ""} · →{" "}
                  {version.spec.services.find((s) => s.id === r.service_id)?.name ?? "unknown service"}
                </span>
              </li>
            ))}
          </ul>
        )}
      </section>

      <ConfirmDialog
        open={rollbackOpen}
        onOpenChange={(open) => {
          setRollbackOpen(open);
          if (!open) setRollbackError(null);
        }}
        title={`Roll back ${environment.name} to ${versionLabel(version.number)}?`}
        description={
          <p>
            The snapshot of {versionLabel(version.number)} is copied into a new version, re-validated and deployed to{" "}
            <EnvironmentName environment={environment} />. Your draft is not changed.
          </p>
        }
        typedConfirmation={versionLabel(version.number)}
        confirmLabel={rollbackError?.retryable ? "Retry rollback" : "Rollback"}
        pendingLabel="Rolling back…"
        pending={rollback.isPending}
        onConfirm={() => rollback.mutate()}
      >
        {rollbackError ? (
          <div role="alert" className="space-y-1 rounded-md border border-danger/40 bg-danger-subtle p-3 text-sm">
            <p className="font-medium">Could not roll back.</p>
            <p className="text-text-muted">
              {rollbackError.error instanceof Error ? rollbackError.error.message : "Something went wrong."}
            </p>
            {rollbackError.retryable ? (
              <p className="text-text-muted">Retrying reuses the same idempotency key, so it cannot run twice.</p>
            ) : null}
            {isApiError(rollbackError.error) && rollbackError.error.requestId ? (
              <RequestId id={rollbackError.error.requestId} />
            ) : null}
          </div>
        ) : null}
      </ConfirmDialog>
    </>
  );
}

function Meta({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="min-w-0 space-y-1">
      <dt className="text-xs text-text-muted">{label}</dt>
      <dd className="min-w-0">{children}</dd>
    </div>
  );
}
