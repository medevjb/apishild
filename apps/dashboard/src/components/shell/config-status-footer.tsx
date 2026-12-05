"use client";

import Link from "next/link";

import { StatusBadge } from "@/components/gateway/status-badge";
import { useWorkspace } from "@/components/workspace-provider";
import { versionLabel } from "@/lib/format";
import { environmentConfigPresentation, environmentConfigStatus } from "@/lib/gateway-status";
import { useGatewayNodes, useLatestDeployment } from "@/lib/queries";

/** Sidebar footer: config status of the current environment (LAYOUT §1.1), linking to Configurations. */
export function ConfigStatusFooter() {
  const { environment } = useWorkspace();
  const nodes = useGatewayNodes(environment?.id ?? null, 30_000);
  const latest = useLatestDeployment(environment?.id ?? null, 30_000);

  if (!environment) {
    return <p className="px-2 text-xs text-text-muted group-data-[collapsible=icon]:hidden">No environment selected.</p>;
  }
  const status = nodes.data ? environmentConfigPresentation(environmentConfigStatus(nodes.data.data)) : null;
  return (
    <Link
      href="/configurations"
      className="flex flex-col gap-1 rounded-md px-2 py-1 text-xs hover:bg-sidebar-accent group-data-[collapsible=icon]:hidden"
      aria-label={`Configuration status for ${environment.name}: ${status?.label ?? (nodes.isError ? "unavailable" : "loading")}. Open configurations`}
    >
      <span className="text-text-muted">
        {environment.name} · Config {latest.data ? versionLabel(latest.data.configuration_version_number) : "—"}
      </span>
      {status ? (
        <StatusBadge status={status} />
      ) : (
        <span className="text-text-muted">{nodes.isError ? "Status unavailable" : "Loading status…"}</span>
      )}
    </Link>
  );
}
