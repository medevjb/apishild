"use client";

import { CircleCheckIcon, CircleAlertIcon, RefreshCwIcon } from "lucide-react";
import { useMemo } from "react";

import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { CopyButton } from "@/components/feedback/copy-button";
import { PageHeader } from "@/components/feedback/page-header";
import { TruncatedText } from "@/components/feedback/truncated-text";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { Digest } from "@/components/gateway/digest";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import type { Environment, GatewayNodeStatus } from "@/lib/api/types";
import { deploymentStatePresentation, nodeStatusPresentation } from "@/lib/gateway-status";
import { GATEWAY_NODES_REFRESH_MS, useGatewayNodes } from "@/lib/queries";

export function GatewayNodesView() {
  return (
    <div className="space-y-4">
      <EnvironmentGate>{(environment) => <Nodes key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

const helper = resourceColumnHelper<GatewayNodeStatus>();
// Absolute UTC times are kept for screen readers and shown from 2xl; the relative time carries the
// full value in its title.
const TIGHT_ABSOLUTE = "md:max-2xl:sr-only";
const EMPTY: GatewayNodeStatus[] = [];

function Nodes({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const nodes = useGatewayNodes(environment.id, GATEWAY_NODES_REFRESH_MS);

  // Fits 1280–1440 px beside the sidebar: the node column takes the remaining width and truncates
  // (full value on hover/focus), sync state and digests share one column, and status descriptions
  // show under the badge only where there is room (2xl); the legend below explains them everywhere.
  const columns = useMemo<ResourceColumn<GatewayNodeStatus>[]>(
    () => [
      helper.accessor("node_id", {
        header: "Node",
        meta: { className: "w-full max-w-0 min-w-48" },
        cell: (info) => {
          const node = info.row.original;
          const version = node.envoy_version ? `Envoy ${node.envoy_version}` : "Envoy version unknown";
          return (
            <span className="flex min-w-0 flex-col">
              <span className="flex min-w-0 items-center gap-0.5">
                <TruncatedText value={node.node_id} mono className="text-dense" />
                <CopyButton value={node.node_id} label="Copy node ID" />
              </span>
              <TruncatedText
                value={node.server_state ? `${version} · ${node.server_state}` : version}
                className="text-xs text-text-muted"
              />
            </span>
          );
        },
      }),
      helper.accessor("status", {
        header: "Status",
        cell: (info) => {
          const presentation = nodeStatusPresentation(info.row.original);
          return (
            <span className="flex flex-col items-end gap-0.5 md:items-start">
              <StatusBadge status={presentation} />
              <span className="max-w-48 text-xs whitespace-normal text-text-muted md:sr-only 2xl:not-sr-only">
                {presentation.description}
              </span>
            </span>
          );
        },
      }),
      helper.accessor("last_seen_at", {
        header: "Last seen",
        cell: (info) => (
          <span className="flex flex-col items-end md:items-start">
            <RelativeTime iso={info.getValue()} showAbsolute absoluteClassName={TIGHT_ABSOLUTE} />
            {info.row.original.stale ? (
              <span className="text-xs text-warning">No heartbeat within {info.row.original.stale_after_seconds} s</span>
            ) : null}
          </span>
        ),
      }),
      helper.display({
        id: "configuration",
        header: "Configuration",
        cell: (info) => {
          const node = info.row.original;
          const env = node.environment;
          return (
            <span className="flex flex-col items-end gap-1 md:items-start">
              <SyncState node={node} />
              <dl className="grid grid-cols-[auto_auto] gap-x-2 text-xs">
                <dt className="text-text-muted">Desired</dt>
                <dd>
                  <Digest value={env.desired_digest} label="desired digest" />
                </dd>
                <dt className="text-text-muted">Serving</dt>
                <dd>
                  <Digest value={env.serving_digest} label="serving digest" />
                </dd>
                <dt className="text-text-muted">Applied</dt>
                <dd>
                  <Digest value={node.applied_composition_digest} label="applied composition digest" />
                </dd>
              </dl>
            </span>
          );
        },
      }),
      helper.display({
        id: "access_log",
        header: "Access log",
        cell: (info) => <AccessLogStatus lastLossAt={info.row.original.access_log.last_loss_at} />,
      }),
      helper.display({
        id: "deployment",
        header: "Deployment",
        cell: (info) => {
          const state = info.row.original.environment.latest_deployment_state;
          return state ? <StatusBadge status={deploymentStatePresentation(state)} /> : <span className="text-text-muted">None</span>;
        },
      }),
    ],
    [],
  );

  const rows = nodes.data?.data ?? EMPTY;

  return (
    <>
      <PageHeader
        title="Gateway nodes"
        description={
          <>
            Envoy nodes as seen by <EnvironmentName environment={environment} />: heartbeat, and whether each node serves the
            desired configuration. Refreshes every 15 s.
          </>
        }
        actions={
          <Button type="button" variant="outline" onClick={() => void nodes.refetch()} disabled={nodes.isFetching}>
            <RefreshCwIcon className={nodes.isFetching ? "animate-spin motion-reduce:animate-none" : undefined} aria-hidden />
            Refresh
          </Button>
        }
      />
      <p className="text-xs text-text-muted" aria-live="polite">
        {nodes.dataUpdatedAt ? (
          <>
            Updated <RelativeTime iso={new Date(nodes.dataUpdatedAt).toISOString()} />
          </>
        ) : null}
      </p>
      {nodes.isError ? (
        <ErrorState error={nodes.error} onRetry={() => void nodes.refetch()} role={role} title="Could not load gateway nodes" />
      ) : nodes.data && rows.length === 0 ? (
        <EmptyState
          title="No gateway node has reported yet."
          description="Start the gateway (see docs/LOCAL_STARTUP.md). Its heartbeat appears here within 15 seconds."
        />
      ) : (
        <ResourceTable
          caption={`Gateway nodes for ${environment.name}`}
          columns={columns}
          rows={rows}
          rowKey={(n) => n.node_id}
          loading={nodes.isPending}
          skeletonRows={2}
        />
      )}
      <p className="text-xs text-text-muted">
        Statuses: Healthy (fresh heartbeat, serving the desired version) · Config pending · Config rejected · Stale (no fresh
        heartbeat; never shown as healthy) · Unreachable.
      </p>
      <p className="text-xs text-text-muted">
        Access log: whether Envoy dropped or failed to flush request-log entries to the telemetry receiver. When it did,
        request logs and analytics around that time are a lower bound. Traffic itself is never blocked by telemetry.
      </p>
    </>
  );
}

/** Whether the node serves the desired configuration. Stale nodes are never shown as in sync. */
function SyncState({ node }: { node: GatewayNodeStatus }) {
  if (node.stale) return <span className="text-text-muted">Unknown (stale)</span>;
  return node.environment.in_sync ? (
    <span className="inline-flex items-center gap-1 text-success">
      <CircleCheckIcon className="size-4" aria-hidden /> In sync
    </span>
  ) : (
    <span className="inline-flex items-center gap-1 text-warning">
      <CircleAlertIcon className="size-4" aria-hidden /> Not in sync
    </span>
  );
}

/**
 * Envoy-side access-log loss (ADR-0017 item 28): when Envoy last dropped or failed to flush access-log
 * entries. Counts are gateway-wide and never shown to tenants.
 */
export function AccessLogStatus({ lastLossAt }: { lastLossAt: string | null }) {
  if (!lastLossAt) {
    return (
      <span className="inline-flex items-center gap-1 text-success">
        <CircleCheckIcon className="size-4" aria-hidden /> No loss recorded
      </span>
    );
  }
  return (
    <span className="flex flex-col items-end gap-0.5 md:items-start">
      <span className="inline-flex items-center gap-1 text-warning">
        <CircleAlertIcon className="size-4" aria-hidden /> Entries dropped
      </span>
      <span className="flex flex-col items-end text-xs text-text-muted md:items-start">
        <span>Last loss</span>
        <RelativeTime iso={lastLossAt} showAbsolute absoluteClassName={TIGHT_ABSOLUTE} />
      </span>
    </span>
  );
}
