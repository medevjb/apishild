"use client";

import { CheckIcon, CircleIcon, Loader2Icon, MinusIcon, XIcon } from "lucide-react";

import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import type { Deployment } from "@/lib/api/types";
import { versionLabel } from "@/lib/format";
import {
  deploymentReasonText,
  deploymentStatePresentation,
  deploymentSteps,
  type StepStatus,
} from "@/lib/gateway-status";
import { cn } from "@/lib/utils";

const STEP_ICON: Record<StepStatus, typeof CheckIcon> = {
  done: CheckIcon,
  current: Loader2Icon,
  upcoming: CircleIcon,
  failed: XIcon,
  skipped: MinusIcon,
};

const STEP_CLASS: Record<StepStatus, string> = {
  done: "border-success bg-success-subtle text-success",
  current: "border-info bg-info-subtle text-info",
  upcoming: "border-border text-text-subtle",
  failed: "border-danger bg-danger-subtle text-danger",
  skipped: "border-border text-text-subtle",
};

const STEP_TEXT: Record<StepStatus, string> = {
  done: "done",
  current: "in progress",
  upcoming: "not started",
  failed: "failed",
  skipped: "skipped",
};

/** Publish/rollback progress (LAYOUT Configurations: Queued → … → Applied/Failed). */
export function DeploymentProgress({
  deployment,
  timedOut,
  pollError,
}: {
  deployment: Deployment;
  timedOut?: boolean;
  pollError?: string | null;
}) {
  const state = deploymentStatePresentation(deployment.state);
  const steps = deploymentSteps(deployment);
  const reason = deploymentReasonText(deployment.reason);
  const kind = deployment.kind === "rollback" ? "Rollback" : "Publish";

  return (
    <section aria-labelledby="deployment-progress-heading" className="space-y-3 rounded-lg border bg-surface-1 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="deployment-progress-heading" className="text-base font-medium">
          {kind} of {versionLabel(deployment.configuration_version_number)}
        </h2>
        <StatusBadge status={state} />
      </div>
      <p className="text-sm" role="status" aria-live="polite" data-testid="deployment-status">
        Deployment {state.label.toLowerCase()}
        {deployment.state === "failed" && reason ? `: ${reason}` : "."}
        {timedOut ? " Still in progress after 2 minutes; refresh later to see the outcome." : null}
      </p>
      <ol className="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-0">
        {steps.map((step, index) => {
          const Icon = STEP_ICON[step.status];
          const label = deploymentStatePresentation(step.state).label;
          return (
            <li key={step.state} className="flex items-center gap-2 sm:flex-1">
              <span
                className={cn("flex size-6 shrink-0 items-center justify-center rounded-full border", STEP_CLASS[step.status])}
                aria-hidden
              >
                <Icon className={cn("size-3.5", step.status === "current" && "animate-spin motion-reduce:animate-none")} />
              </span>
              <span className="text-sm">
                {label}
                <span className="sr-only">: {STEP_TEXT[step.status]}</span>
              </span>
              {index < steps.length - 1 ? <span className="hidden h-px flex-1 bg-border sm:mx-2 sm:block" aria-hidden /> : null}
            </li>
          );
        })}
      </ol>
      {deployment.state === "failed" ? (
        <div className="space-y-1 rounded-md border border-danger/40 bg-danger-subtle p-3 text-sm">
          <p className="font-medium">
            Reason: <code className="font-mono text-xs">{deployment.reason ?? "unknown"}</code>
            {deployment.rejected_resource ? (
              <span className="text-text-muted"> (rejected {deployment.rejected_resource.toUpperCase()})</span>
            ) : null}
          </p>
          {deployment.message ? <p className="text-text-muted">{deployment.message}</p> : null}
          <p className="text-text-muted">The gateway keeps serving the last known good configuration.</p>
        </div>
      ) : null}
      {deployment.state === "superseded" ? (
        <p className="text-sm text-text-muted">A newer publish of this environment replaced this deployment before it started.</p>
      ) : null}
      {pollError ? <p className="text-sm text-warning">{pollError}</p> : null}
      <p className="text-xs text-text-muted">
        Queued <RelativeTime iso={deployment.queued_at} />
        {deployment.requested_by ? ` by ${deployment.requested_by.name}` : ""}
        {deployment.finished_at ? (
          <>
            {" · finished "}
            <RelativeTime iso={deployment.finished_at} />
          </>
        ) : null}
      </p>
    </section>
  );
}
