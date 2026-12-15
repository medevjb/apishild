import type { Metadata } from "next";

import { AnalyticsView } from "@/components/analytics/analytics-view";

export const metadata: Metadata = { title: "Analytics" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function AnalyticsPage() {
  return <AnalyticsView />;
}
