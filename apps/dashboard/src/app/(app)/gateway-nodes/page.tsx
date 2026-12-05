import type { Metadata } from "next";

import { GatewayNodesView } from "@/components/gateway-nodes/gateway-nodes-view";

export const metadata: Metadata = { title: "Gateway nodes" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function GatewayNodesPage() {
  return <GatewayNodesView />;
}
