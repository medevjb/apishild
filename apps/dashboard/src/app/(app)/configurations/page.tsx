import type { Metadata } from "next";

import { ConfigurationsView } from "@/components/configurations/configurations-view";

export const metadata: Metadata = { title: "Configurations" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function ConfigurationsPage() {
  return <ConfigurationsView />;
}
