"use client";

import { keepPreviousData, useMutation, useQuery } from "@tanstack/react-query";
import { CircleAlertIcon, CircleCheckIcon, Loader2Icon, RotateCcwIcon, ShieldCheckIcon, UploadIcon, XIcon } from "lucide-react";
import Link from "next/link";
import { useEffect, useMemo, useRef, useState } from "react";
import { toast } from "sonner";

import { CursorPager } from "@/components/data-table/data-table";
import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { RequestId } from "@/components/feedback/copy-button";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { Digest } from "@/components/gateway/digest";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { api, type AcceptedDeployment } from "@/lib/api/endpoints";
import { isApiError } from "@/lib/api/errors";
import type {
  ConfigurationProblem,
  ConfigurationVersion,
  Deployment,
  Environment,
} from "@/lib/api/types";
import { isTerminal } from "@/lib/deployment-poller";
import { versionLabel } from "@/lib/format";
import { deploymentReasonText, deploymentStatePresentation } from "@/lib/gateway-status";
import { createIdempotencyKeys, runIdempotent, shouldReuseKey } from "@/lib/idempotency";
import { queryKeys } from "@/lib/queries";
import { canEditGateway, editGatewayHint } from "@/lib/rbac";

import { DeploymentProgress } from "./deployment-progress";
import { DiffView, diffSummary } from "./diff-view";
import { useDeploymentTracker } from "./use-deployment-tracker";

const HISTORY_PAGE_SIZE = 20;
const NOTE_MAX = 500;

export function ConfigurationsView() {
  return (
    <div className="space-y-5">
      <EnvironmentGate>
        {(environment) => <Configurations key={environment.id} environment={environment} />}
      </EnvironmentGate>
    </div>
  );
}

type ActionError = { error: unknown; retryable: boolean };

function Configurations({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const canEdit = canEditGateway(role);
  const readOnlyReasonId = `config-readonly-reason-${environment.id}`;
  const { tracked, track, dismiss } = useDeploymentTracker(environment.id, environment.name);
  const publishKeys = useRef(createIdempotencyKeys());
  const rollbackKeys = useRef(createIdempotencyKeys());
  const [cursor, setCursor] = useState<string | null>(null);
  const [publishOpen, setPublishOpen] = useState(false);
  const [publishNote, setPublishNote] = useState("");
  const [publishError, setPublishError] = useState<ActionError | null>(null);
  const [rollbackTarget, setRollbackTarget] = useState<ConfigurationVersion | null>(null);
  const [rollbackNote, setRollbackNote] = useState("");
  const [rollbackError, setRollbackError] = useState<ActionError | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const validation = useQuery({
    queryKey: queryKeys.validation(environment.id),
    queryFn: ({ signal }) => api.validateConfiguration(environment.id, signal).then((r) => r.data),
    staleTime: 0,
    refetchOnWindowFocus: false,
    retry: false,
  });

  const history = useQuery({
    queryKey: queryKeys.configurationsPage(environment.id, cursor),
    queryFn: ({ signal }) =>
      api.listConfigurations(environment.id, { limit: HISTORY_PAGE_SIZE, cursor: cursor ?? undefined }, signal),
    placeholderData: keepPreviousData,
  });

  const deployments = useQuery({
    queryKey: queryKeys.deployments(environment.id),
    queryFn: ({ signal }) => api.listDeployments(environment.id, { limit: 10 }, signal),
  });

  // Applied version: from the history page if visible there, else ask for the first page.
  const applied = useMemo(() => history.data?.data.find((v) => v.is_applied) ?? null, [history.data]);
  const latestDeployment = deployments.data?.data[0] ?? null;

  // Resume following an in-flight deployment found on load.
  const resumed = useRef(false);
  useEffect(() => {
    if (resumed.current || tracked || !latestDeployment) return;
    resumed.current = true;
    if (!isTerminal(latestDeployment.state)) {
      track({ deployment: latestDeployment, location: null, retryAfterSeconds: 1 }, { announce: true });
    }
  }, [latestDeployment, tracked, track]);

  const onAccepted = (accepted: AcceptedDeployment) => {
    setNotice(null);
    track(accepted);
  };

  const handleNoChanges = (action: "publish" | "rollback") => {
    setNotice(
      action === "publish"
        ? "Nothing to publish: the draft is identical to the configuration the gateway already has (or is applying)."
        : "Nothing to roll back: that version is identical to the configuration the gateway already has (or is applying).",
    );
    toast.info(action === "publish" ? "No changes to publish." : "No changes to roll back.");
  };

  const publish = useMutation({
    mutationFn: async () => {
      const body = { note: publishNote.trim() ? publishNote.trim() : null };
      return runIdempotent(publishKeys.current, `publish:${environment.id}:${JSON.stringify(body)}`, (key) =>
        api.publishConfiguration(environment.id, body, key),
      );
    },
    onSuccess: (accepted) => {
      setPublishOpen(false);
      setPublishNote("");
      setPublishError(null);
      onAccepted(accepted);
    },
    onError: (error) => {
      if (isApiError(error) && error.code === "no_changes") {
        setPublishOpen(false);
        setPublishError(null);
        handleNoChanges("publish");
        return;
      }
      setPublishError({ error, retryable: shouldReuseKey(error) });
    },
  });

  const rollback = useMutation({
    mutationFn: async (target: ConfigurationVersion) => {
      const body = { configuration_version_id: target.id, note: rollbackNote.trim() ? rollbackNote.trim() : null };
      return runIdempotent(rollbackKeys.current, `rollback:${environment.id}:${JSON.stringify(body)}`, (key) =>
        api.rollbackConfiguration(environment.id, body, key),
      );
    },
    onSuccess: (accepted) => {
      setRollbackTarget(null);
      setRollbackNote("");
      setRollbackError(null);
      onAccepted(accepted);
    },
    onError: (error) => {
      if (isApiError(error) && error.code === "no_changes") {
        setRollbackTarget(null);
        setRollbackError(null);
        handleNoChanges("rollback");
        return;
      }
      setRollbackError({ error, retryable: shouldReuseKey(error) });
    },
  });

  const deploying = tracked?.phase === "polling";
  const v = validation.data;

  return (
    <>
      <PageHeader
        title="Configurations"
        description={
          <>
            Validate the draft (your saved services and routes), publish it to the gateway for{" "}
            <EnvironmentName environment={environment} />, or roll back to an earlier version.
          </>
        }
        actions={
          <>
            <Button type="button" variant="outline" onClick={() => void validation.refetch()} disabled={validation.isFetching}>
              {validation.isFetching ? <Loader2Icon className="animate-spin" aria-hidden /> : <ShieldCheckIcon aria-hidden />}
              Validate
            </Button>
            <Button
              type="button"
              onClick={() => {
                setPublishError(null);
                setPublishOpen(true);
              }}
              disabled={!canEdit}
              aria-describedby={!canEdit ? readOnlyReasonId : undefined}
            >
              <UploadIcon aria-hidden /> Publish
            </Button>
          </>
        }
      />
      {!canEdit ? (
        <p id={readOnlyReasonId} className="text-sm text-text-muted">
          {editGatewayHint(role)} You can still validate and compare versions.
        </p>
      ) : null}

      {notice ? (
        <div role="status" className="flex items-start gap-2 rounded-md border border-info/40 bg-info-subtle p-3 text-sm">
          <CircleCheckIcon className="mt-0.5 size-4 shrink-0 text-info" aria-hidden />
          <p className="flex-1">{notice}</p>
          <Button type="button" variant="ghost" size="icon-xs" aria-label="Dismiss" onClick={() => setNotice(null)}>
            <XIcon aria-hidden />
          </Button>
        </div>
      ) : null}

      <section aria-label="Configuration status" className="grid gap-3 md:grid-cols-3">
        <StatusCard title="Applied">
          {history.isPending ? (
            <Skeleton className="h-10 w-32" />
          ) : applied ? (
            <>
              <p className="text-lg font-semibold">
                <Link href={`/configurations/${applied.id}`} className="underline-offset-4 hover:underline">
                  {versionLabel(applied.number)}
                </Link>
              </p>
              <p className="text-xs text-text-muted">
                {applied.service_count} services · {applied.route_count} routes · <Digest value={applied.digest} />
              </p>
            </>
          ) : history.data && history.data.data.length === 0 ? (
            <p className="text-sm text-text-muted">Nothing published yet.</p>
          ) : (
            <p className="text-sm text-text-muted">No applied version on this page of history.</p>
          )}
        </StatusCard>
        <StatusCard title="Draft">
          {validation.isPending ? (
            <Skeleton className="h-10 w-40" />
          ) : validation.isError ? (
            <p className="text-sm text-text-muted">Not validated. {validation.error.message}</p>
          ) : v ? (
            <>
              <StatusBadge
                status={
                  v.valid
                    ? { label: "Valid", tone: "success", icon: "check", description: "The draft passes validation." }
                    : { label: "Invalid", tone: "danger", icon: "x", description: "The draft has problems." }
                }
              />
              <p className="mt-1 text-xs text-text-muted">
                {v.diff.has_changes
                  ? `${diffSummary(v.diff)} vs ${v.against.number ? versionLabel(v.against.number) : "the empty configuration"}`
                  : `Matches ${v.against.number ? versionLabel(v.against.number) : "the empty configuration"}`}
              </p>
            </>
          ) : null}
        </StatusCard>
        <StatusCard title="Latest deployment">
          {deployments.isPending ? (
            <Skeleton className="h-10 w-40" />
          ) : latestDeployment ? (
            <LatestDeploymentSummary deployment={tracked?.deployment.id === latestDeployment.id ? tracked.deployment : latestDeployment} />
          ) : (
            <p className="text-sm text-text-muted">No deployments yet.</p>
          )}
        </StatusCard>
      </section>

      {tracked ? (
        <div className="space-y-2">
          <DeploymentProgress
            deployment={tracked.deployment}
            timedOut={tracked.phase === "timeout"}
            pollError={tracked.pollError}
          />
          {!deploying ? (
            <Button type="button" variant="ghost" size="sm" onClick={dismiss}>
              Dismiss
            </Button>
          ) : null}
        </div>
      ) : null}

      <section aria-labelledby="validation-heading" className="space-y-3 rounded-lg border p-4">
        <h2 id="validation-heading" className="text-base font-medium">
          Validation
        </h2>
        {validation.isPending ? (
          <div className="space-y-2" aria-busy="true">
            <span className="sr-only" role="status">
              Validating the draft…
            </span>
            <Skeleton className="h-5 w-64" />
            <Skeleton className="h-20 w-full" />
          </div>
        ) : validation.isError ? (
          <ErrorState error={validation.error} onRetry={() => void validation.refetch()} title="Could not validate the draft" />
        ) : v ? (
          <div className="space-y-4" aria-live="polite">
            <p className="flex items-center gap-2 text-sm" data-testid="validation-result">
              {v.valid ? (
                <CircleCheckIcon className="size-4 text-success" aria-hidden />
              ) : (
                <CircleAlertIcon className="size-4 text-danger" aria-hidden />
              )}
              {v.valid
                ? `The draft is valid${v.fragment_size_bytes !== null ? ` (${v.fragment_size_bytes.toLocaleString()} bytes)` : ""}.`
                : `The draft has ${v.problems.length} problem${v.problems.length === 1 ? "" : "s"}. Fix them before publishing.`}
              <span className="text-text-muted">
                Gateway host <code className="font-mono text-xs">{v.gateway_hostname}</code>
              </span>
            </p>
            {v.problems.length > 0 ? <ProblemList problems={v.problems} /> : null}
            <DiffView diff={v.diff} />
          </div>
        ) : null}
      </section>

      <section aria-labelledby="history-heading" className="space-y-3">
        <h2 id="history-heading" className="text-base font-medium">
          Version history
        </h2>
        {history.isError ? (
          <ErrorState error={history.error} onRetry={() => void history.refetch()} role={role} />
        ) : history.data && history.data.data.length === 0 && !cursor ? (
          <EmptyState title="No versions yet." description="Publishing the draft creates version 1." />
        ) : (
          <HistoryTable
            environment={environment}
            rows={history.data?.data ?? []}
            loading={history.isPending}
            canEdit={canEdit}
            readOnlyReasonId={readOnlyReasonId}
            onRollback={(version) => {
              setRollbackError(null);
              setRollbackNote("");
              setRollbackTarget(version);
            }}
          />
        )}
        <CursorPager meta={history.data?.meta} onCursor={setCursor} label="Versions" />
      </section>

      <section aria-labelledby="deployments-heading" className="space-y-3">
        <h2 id="deployments-heading" className="text-base font-medium">
          Recent deployments
        </h2>
        {deployments.isError ? (
          <ErrorState error={deployments.error} onRetry={() => void deployments.refetch()} role={role} />
        ) : deployments.data && deployments.data.data.length === 0 ? (
          <EmptyState title="No deployments yet." />
        ) : (
          <DeploymentsTable rows={deployments.data?.data ?? []} loading={deployments.isPending} />
        )}
      </section>

      <ConfirmDialog
        open={publishOpen}
        onOpenChange={(open) => {
          setPublishOpen(open);
          if (!open) setPublishError(null);
        }}
        tone="primary"
        title={`Publish the draft to ${environment.name}?`}
        description={
          <>
            <p>
              This creates a new configuration version and applies it to the gateway for{" "}
              <EnvironmentName environment={environment} />. The gateway keeps serving the current version until the new one is
              accepted.
            </p>
            {v ? (
              <p>
                {v.valid ? "Validation passed. " : "The last validation found problems; publishing will be rejected. "}
                Changes: {diffSummary(v.diff)}.
              </p>
            ) : null}
          </>
        }
        confirmLabel={publishError?.retryable ? "Retry publish" : "Publish"}
        pendingLabel="Publishing…"
        pending={publish.isPending}
        onConfirm={() => publish.mutate()}
      >
        <div className="space-y-1.5">
          <Label htmlFor="publish-note">
            Note <span className="font-normal text-text-muted">(optional)</span>
          </Label>
          <Textarea
            id="publish-note"
            rows={2}
            maxLength={NOTE_MAX}
            value={publishNote}
            onChange={(event) => setPublishNote(event.target.value)}
            disabled={publish.isPending}
          />
        </div>
        {publishError ? <ActionErrorPanel action="publish" failure={publishError} /> : null}
      </ConfirmDialog>

      <ConfirmDialog
        open={rollbackTarget !== null}
        onOpenChange={(open) => {
          if (!open) {
            setRollbackTarget(null);
            setRollbackError(null);
          }
        }}
        title={`Roll back ${environment.name} to ${versionLabel(rollbackTarget?.number)}?`}
        description={
          <p>
            The snapshot of {versionLabel(rollbackTarget?.number)} is copied into a new version, re-validated and deployed to{" "}
            <EnvironmentName environment={environment} />. History is not changed, and your draft (services and routes) stays as
            it is.
          </p>
        }
        typedConfirmation={rollbackTarget ? versionLabel(rollbackTarget.number) : undefined}
        confirmLabel={rollbackError?.retryable ? "Retry rollback" : "Rollback"}
        pendingLabel="Rolling back…"
        pending={rollback.isPending}
        onConfirm={() => rollbackTarget && rollback.mutate(rollbackTarget)}
      >
        <div className="space-y-1.5">
          <Label htmlFor="rollback-note">
            Note <span className="font-normal text-text-muted">(optional)</span>
          </Label>
          <Textarea
            id="rollback-note"
            rows={2}
            maxLength={NOTE_MAX}
            value={rollbackNote}
            onChange={(event) => setRollbackNote(event.target.value)}
            disabled={rollback.isPending}
          />
        </div>
        {rollbackError ? <ActionErrorPanel action="rollback" failure={rollbackError} /> : null}
      </ConfirmDialog>
    </>
  );
}

function StatusCard({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div className="min-w-0 space-y-1 rounded-lg border bg-surface-1 p-4">
      <h3 className="text-xs text-text-muted">{title}</h3>
      {children}
    </div>
  );
}

function LatestDeploymentSummary({ deployment }: { deployment: Deployment }) {
  const reason = deploymentReasonText(deployment.reason);
  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-semibold">{versionLabel(deployment.configuration_version_number)}</span>
        <StatusBadge status={deploymentStatePresentation(deployment.state)} />
      </div>
      <p className="text-xs text-text-muted">
        {deployment.kind === "rollback" ? "Rollback" : "Publish"}
        {deployment.requested_by ? ` by ${deployment.requested_by.name}` : ""} · <RelativeTime iso={deployment.queued_at} />
      </p>
      {reason ? <p className="text-xs text-danger">{reason}</p> : null}
    </>
  );
}

function ProblemList({ problems }: { problems: ConfigurationProblem[] }) {
  return (
    <ul className="space-y-1.5 text-sm" aria-label="Validation problems">
      {problems.map((p, index) => (
        <li key={`${p.resource_id}-${p.field}-${p.code}-${index}`} className="flex items-start gap-2 rounded-md border border-danger/30 bg-danger-subtle/50 p-2">
          <CircleAlertIcon className="mt-0.5 size-4 shrink-0 text-danger" aria-hidden />
          <span className="min-w-0 space-y-0.5">
            <span className="block">{p.message}</span>
            <span className="block text-xs text-text-muted">
              {p.resource_type === "route" ? (
                <Link href={`/routes/${encodeURIComponent(p.resource_id)}`} className="underline underline-offset-4">
                  Open route
                </Link>
              ) : p.resource_type === "service" ? (
                <Link href="/services" className="underline underline-offset-4">
                  Open services
                </Link>
              ) : (
                "Environment"
              )}
              {p.field ? (
                <>
                  {" · "}
                  <code className="font-mono">{p.field}</code>
                </>
              ) : null}
              {" · "}
              <code className="font-mono">{p.reason ?? p.code}</code>
            </span>
          </span>
        </li>
      ))}
    </ul>
  );
}

function ActionErrorPanel({ action, failure }: { action: "publish" | "rollback"; failure: ActionError }) {
  const { error, retryable } = failure;
  const problems =
    isApiError(error) && error.code === "configuration_invalid" && Array.isArray(error.details.problems)
      ? (error.details.problems as ConfigurationProblem[])
      : [];
  return (
    <div role="alert" className="space-y-2 rounded-md border border-danger/40 bg-danger-subtle p-3 text-sm">
      <p className="font-medium">
        {isApiError(error) && error.code === "configuration_invalid"
          ? `The ${action === "publish" ? "draft" : "version"} is not valid and was not deployed.`
          : `Could not ${action}.`}
      </p>
      <p className="text-text-muted">{error instanceof Error ? error.message : "Something went wrong."}</p>
      {problems.length > 0 ? <ProblemList problems={problems} /> : null}
      {retryable ? (
        <p className="text-text-muted">
          The outcome is unknown. Retrying sends the same idempotency key, so the {action} cannot happen twice.
        </p>
      ) : null}
      {isApiError(error) && error.requestId ? <RequestId id={error.requestId} /> : null}
    </div>
  );
}

const historyHelper = resourceColumnHelper<ConfigurationVersion>();

function HistoryTable({
  environment,
  rows,
  loading,
  canEdit,
  readOnlyReasonId,
  onRollback,
}: {
  environment: Environment;
  rows: ConfigurationVersion[];
  loading: boolean;
  canEdit: boolean;
  readOnlyReasonId: string;
  onRollback: (version: ConfigurationVersion) => void;
}) {
  const columns = useMemo<ResourceColumn<ConfigurationVersion>[]>(
    () => [
      historyHelper.accessor("number", {
        header: "Version",
        cell: (info) => (
          <span className="flex items-center gap-2">
            <Link href={`/configurations/${info.row.original.id}`} className="font-medium underline-offset-4 hover:underline">
              {versionLabel(info.getValue())}
            </Link>
            {info.row.original.is_applied ? (
              <StatusBadge status={{ label: "Applied", tone: "success", icon: "check", description: "Current applied version." }} />
            ) : null}
          </span>
        ),
      }),
      historyHelper.accessor("source", {
        header: "Source",
        cell: (info) =>
          info.getValue() === "rollback" ? (
            <span>
              Rollback
              {info.row.original.rolled_back_from_version_id ? (
                <Link
                  href={`/configurations/${info.row.original.rolled_back_from_version_id}`}
                  className="ml-1 text-xs text-text-muted underline underline-offset-4"
                >
                  from version
                </Link>
              ) : null}
            </span>
          ) : (
            "Publish"
          ),
      }),
      historyHelper.accessor("digest", {
        header: "Digest",
        cell: (info) => <Digest value={info.getValue()} label={`digest of ${versionLabel(info.row.original.number)}`} />,
      }),
      historyHelper.display({
        id: "contents",
        header: "Contents",
        cell: (info) => (
          <span className="text-text-muted">
            {info.row.original.service_count} services · {info.row.original.route_count} routes
          </span>
        ),
      }),
      historyHelper.display({
        id: "author",
        header: "Author",
        cell: (info) => (
          <span className="flex flex-col">
            <span>{info.row.original.created_by?.name ?? "System"}</span>
            {info.row.original.note ? <span className="line-clamp-1 text-xs text-text-muted">{info.row.original.note}</span> : null}
          </span>
        ),
      }),
      historyHelper.accessor("created_at", {
        header: "Created",
        cell: (info) => <RelativeTime iso={info.getValue()} showAbsolute />,
      }),
      historyHelper.display({
        id: "actions",
        header: "Actions",
        meta: { align: "right" },
        cell: (info) =>
          info.row.original.is_applied ? (
            <span className="text-xs text-text-muted">Current</span>
          ) : (
            <Button
              type="button"
              variant="outline"
              size="sm"
              disabled={!canEdit}
              aria-describedby={!canEdit ? readOnlyReasonId : undefined}
              aria-label={`Rollback to ${versionLabel(info.row.original.number)}`}
              onClick={() => onRollback(info.row.original)}
            >
              <RotateCcwIcon aria-hidden /> Rollback
            </Button>
          ),
      }),
    ],
    [canEdit, readOnlyReasonId, onRollback],
  );
  return (
    <ResourceTable
      caption={`Configuration versions of ${environment.name}`}
      columns={columns}
      rows={rows}
      rowKey={(r) => r.id}
      loading={loading}
    />
  );
}

const deploymentHelper = resourceColumnHelper<Deployment>();
const deploymentColumns: ResourceColumn<Deployment>[] = [
  deploymentHelper.accessor("configuration_version_number", {
    header: "Version",
    cell: (info) => (
      <Link href={`/configurations/${info.row.original.configuration_version_id}`} className="underline-offset-4 hover:underline">
        {versionLabel(info.getValue())}
      </Link>
    ),
  }),
  deploymentHelper.accessor("kind", {
    header: "Kind",
    cell: (info) => (info.getValue() === "rollback" ? "Rollback" : "Publish"),
  }),
  deploymentHelper.accessor("state", {
    header: "State",
    cell: (info) => (
      <span className="flex flex-col items-start gap-0.5 md:items-start">
        <StatusBadge status={deploymentStatePresentation(info.getValue())} />
        {info.row.original.reason ? (
          <span className="text-xs text-danger">{deploymentReasonText(info.row.original.reason)}</span>
        ) : null}
      </span>
    ),
  }),
  deploymentHelper.display({
    id: "requested_by",
    header: "Requested by",
    cell: (info) => info.row.original.requested_by?.name ?? "System",
  }),
  deploymentHelper.accessor("queued_at", {
    header: "Queued",
    cell: (info) => <RelativeTime iso={info.getValue()} showAbsolute />,
  }),
  deploymentHelper.accessor("finished_at", {
    header: "Finished",
    cell: (info) => (info.getValue() ? <RelativeTime iso={info.getValue()} /> : <span className="text-text-muted">Not yet</span>),
  }),
];

function DeploymentsTable({ rows, loading }: { rows: Deployment[]; loading: boolean }) {
  return <ResourceTable caption="Recent deployments" columns={deploymentColumns} rows={rows} rowKey={(d) => d.id} loading={loading} />;
}
