"use client";

import Link from "next/link";

import { EmptyState, ErrorState } from "@/components/feedback/states";
import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import { Skeleton } from "@/components/ui/skeleton";
import type { Environment } from "@/lib/api/types";
import { versionLabel } from "@/lib/format";
import {
  deploymentReasonText,
  deploymentStatePresentation,
  environmentConfigPresentation,
  environmentConfigStatus,
  nodeStatusPresentation,
} from "@/lib/gateway-status";
import { GATEWAY_NODES_REFRESH_MS, useGatewayNodes, useLatestDeployment } from "@/lib/queries";

/** Overview: real gateway status and latest deployment for the selected environment. */
export function GatewayPanels({ environment }: { environment: Environment }) {
  const nodes = useGatewayNodes(environment.id, GATEWAY_NODES_REFRESH_MS);
  const latest = useLatestDeployment(environment.id, GATEWAY_NODES_REFRESH_MS);

  return (
    <div className="grid gap-3 lg:grid-cols-2">
      <section aria-labelledby="gateway-heading" className="space-y-3 rounded-lg border bg-surface-1 p-4">
        <div className="flex items-center justify-between gap-2">
          <h2 id="gateway-heading" className="text-base font-medium">
            Gateway
          </h2>
          <Link href="/gateway-nodes" className="text-sm underline-offset-4 hover:underline">
            Gateway nodes
          </Link>
        </div>
        {nodes.isPending ? (
          <Skeleton className="h-12 w-full" />
        ) : nodes.isError ? (
          <ErrorState error={nodes.error} onRetry={() => void nodes.refetch()} title="Could not load gateway status" />
        ) : nodes.data.data.length === 0 ? (
          <EmptyState title="No gateway node has reported yet." description="Start the gateway; its heartbeat appears within 15 seconds." />
        ) : (
          <>
            <p className="flex flex-wrap items-center gap-2 text-sm">
              <StatusBadge status={environmentConfigPresentation(environmentConfigStatus(nodes.data.data))} />
              <span className="text-text-muted">
                {nodes.data.data.filter((n) => nodeStatusPresentation(n).label === "Healthy").length} of {nodes.data.data.length}{" "}
                node{nodes.data.data.length === 1 ? "" : "s"} healthy
              </span>
            </p>
            <ul className="space-y-1.5 text-sm">
              {nodes.data.data.map((node) => (
                <li key={node.node_id} className="flex flex-wrap items-center gap-2">
                  <code className="font-mono text-xs">{node.node_id}</code>
                  <StatusBadge status={nodeStatusPresentation(node)} />
                  <span className="text-xs text-text-muted">
                    last seen <RelativeTime iso={node.last_seen_at} />
                  </span>
                </li>
              ))}
            </ul>
            <p className="text-xs text-text-muted">
              Send requests to <code className="font-mono">http://{environment.gateway_hostname}:8080</code>
            </p>
          </>
        )}
      </section>

      <section aria-labelledby="latest-deployment-heading" className="space-y-3 rounded-lg border bg-surface-1 p-4">
        <div className="flex items-center justify-between gap-2">
          <h2 id="latest-deployment-heading" className="text-base font-medium">
            Latest deployment
          </h2>
          <Link href="/configurations" className="text-sm underline-offset-4 hover:underline">
            Configurations
          </Link>
        </div>
        {latest.isPending ? (
          <Skeleton className="h-12 w-full" />
        ) : latest.isError ? (
          <ErrorState error={latest.error} onRetry={() => void latest.refetch()} title="Could not load deployments" />
        ) : !latest.data ? (
          <EmptyState
            title="No deployments yet"
            description="Create services and routes, then validate and publish a configuration."
          />
        ) : (
          <div className="space-y-1 text-sm">
            <p className="flex flex-wrap items-center gap-2">
              <span className="font-semibold">{versionLabel(latest.data.configuration_version_number)}</span>
              <StatusBadge status={deploymentStatePresentation(latest.data.state)} />
              <span className="text-text-muted">{latest.data.kind === "rollback" ? "Rollback" : "Publish"}</span>
            </p>
            <p className="text-xs text-text-muted">
              {latest.data.requested_by ? `${latest.data.requested_by.name} · ` : ""}
              <RelativeTime iso={latest.data.queued_at} showAbsolute />
            </p>
            {latest.data.reason ? <p className="text-xs text-danger">{deploymentReasonText(latest.data.reason)}</p> : null}
          </div>
        )}
      </section>
    </div>
  );
}
