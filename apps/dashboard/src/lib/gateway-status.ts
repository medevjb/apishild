import type { Deployment, DeploymentReason, DeploymentState, GatewayNodeStatus } from "@/lib/api/types";

/**
 * Presentation rules for gateway statuses (DESIGN_SYSTEM §7): every status is icon + text +
 * tone, and the text alone is sufficient. Stale is never shown as healthy.
 */

export type Tone = "success" | "warning" | "danger" | "info" | "neutral";
export type StatusIcon = "check" | "clock" | "alert" | "x" | "spinner" | "minus" | "wifi-off";

export interface StatusPresentation {
  label: string;
  tone: Tone;
  icon: StatusIcon;
  description: string;
}

const NODE_STATUS: Record<GatewayNodeStatus["status"], StatusPresentation> = {
  healthy: {
    label: "Healthy",
    tone: "success",
    icon: "check",
    description: "Fresh heartbeat and serving the desired configuration.",
  },
  stale: {
    label: "Stale",
    tone: "warning",
    icon: "clock",
    description: "No fresh heartbeat. The status of this node is unknown.",
  },
  unreachable: {
    label: "Unreachable",
    tone: "danger",
    icon: "wifi-off",
    description: "The heartbeat ran but the gateway did not answer.",
  },
  config_pending: {
    label: "Config pending",
    tone: "info",
    icon: "spinner",
    description: "A deployment is in progress; the node is not yet serving the desired configuration.",
  },
  config_rejected: {
    label: "Config rejected",
    tone: "danger",
    icon: "x",
    description: "The latest deployment failed; the node still serves the last known good configuration.",
  },
};

/**
 * Presentation for a node. Defensive: if the API ever reports `healthy` while `stale` is true,
 * the node is shown as Stale (HLTH-02).
 */
export function nodeStatusPresentation(node: Pick<GatewayNodeStatus, "status" | "stale">): StatusPresentation {
  if (node.stale && node.status === "healthy") return NODE_STATUS.stale;
  return NODE_STATUS[node.status] ?? { label: node.status, tone: "neutral", icon: "minus", description: "" };
}

const DEPLOYMENT_STATE: Record<DeploymentState, StatusPresentation> = {
  queued: { label: "Queued", tone: "info", icon: "clock", description: "Waiting for the gateway lock." },
  writing: { label: "Writing", tone: "info", icon: "spinner", description: "Composing and writing gateway files." },
  observing: {
    label: "Observing",
    tone: "info",
    icon: "spinner",
    description: "Waiting for Envoy to accept the new configuration.",
  },
  applied: { label: "Applied", tone: "success", icon: "check", description: "The gateway serves this version." },
  failed: {
    label: "Failed",
    tone: "danger",
    icon: "x",
    description: "The gateway kept serving the last known good configuration.",
  },
  superseded: {
    label: "Superseded",
    tone: "neutral",
    icon: "minus",
    description: "A newer publish replaced this deployment before it started.",
  },
};

export function deploymentStatePresentation(state: DeploymentState): StatusPresentation {
  return DEPLOYMENT_STATE[state] ?? { label: state, tone: "neutral", icon: "minus", description: "" };
}

export const DEPLOYMENT_REASON_TEXT: Record<DeploymentReason, string> = {
  envoy_rejected: "Envoy rejected the configuration.",
  observe_timeout: "Envoy did not confirm the new configuration in time.",
  gateway_unreachable: "The gateway could not be reached.",
  destination_not_allowed: "An upstream target is no longer an allowed destination.",
  digest_mismatch: "The gateway reported a different configuration than the one written.",
  limit_exceeded: "The configuration exceeds a size limit.",
  environment_deleted: "The environment was deleted.",
  reconciler_interrupted: "The deployment worker was interrupted.",
  write_failed: "The gateway configuration files could not be written.",
};

export function deploymentReasonText(reason: Deployment["reason"]): string | null {
  if (!reason) return null;
  return DEPLOYMENT_REASON_TEXT[reason] ?? reason;
}

/** Ordered steps for the publish progress stepper (LAYOUT Configurations). */
export const DEPLOYMENT_STEPS: readonly DeploymentState[] = ["queued", "writing", "observing", "applied"];

export type StepStatus = "done" | "current" | "upcoming" | "failed" | "skipped";

/** Status of each stepper step for a deployment. */
export function deploymentSteps(deployment: Pick<Deployment, "state" | "writing_at" | "observing_at">): {
  state: DeploymentState;
  status: StepStatus;
}[] {
  const { state } = deployment;
  const order = DEPLOYMENT_STEPS.indexOf(state);
  return DEPLOYMENT_STEPS.map((step, index) => {
    if (state === "applied") return { state: step, status: "done" };
    if (state === "superseded") return { state: step, status: index === 0 ? "done" : "skipped" };
    if (state === "failed") {
      // Last reached step failed; earlier ones are done.
      const reached = deployment.observing_at ? 2 : deployment.writing_at ? 1 : 0;
      if (index < reached) return { state: step, status: "done" };
      if (index === reached) return { state: step, status: "failed" };
      return { state: step, status: "skipped" };
    }
    if (index < order) return { state: step, status: "done" };
    if (index === order) return { state: step, status: "current" };
    return { state: step, status: "upcoming" };
  });
}

export type EnvironmentConfigStatus = "in_sync" | "pending" | "failed" | "drifted" | "stale" | "no_gateway";

const ENV_CONFIG_STATUS: Record<EnvironmentConfigStatus, StatusPresentation> = {
  in_sync: { label: "In sync", tone: "success", icon: "check", description: "The gateway serves the desired version." },
  pending: { label: "Pending apply", tone: "info", icon: "spinner", description: "A deployment is in progress." },
  failed: { label: "Apply failed", tone: "danger", icon: "x", description: "The latest deployment failed." },
  drifted: {
    label: "Drifted",
    tone: "warning",
    icon: "alert",
    description: "The gateway does not serve the desired version.",
  },
  stale: {
    label: "Gateway status unknown",
    tone: "warning",
    icon: "clock",
    description: "No fresh gateway heartbeat.",
  },
  no_gateway: { label: "No gateway node", tone: "neutral", icon: "minus", description: "No gateway node has reported." },
};

/** Environment-level config status from the node list (sidebar footer, Overview). */
export function environmentConfigStatus(nodes: readonly GatewayNodeStatus[]): EnvironmentConfigStatus {
  if (nodes.length === 0) return "no_gateway";
  if (nodes.some((n) => n.stale)) return "stale";
  if (nodes.some((n) => n.status === "config_rejected")) return "failed";
  if (nodes.some((n) => n.status === "config_pending")) return "pending";
  if (nodes.every((n) => n.environment.in_sync)) return "in_sync";
  return "drifted";
}

export function environmentConfigPresentation(status: EnvironmentConfigStatus): StatusPresentation {
  return ENV_CONFIG_STATUS[status];
}
