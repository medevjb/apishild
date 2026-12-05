import type { Metadata } from "next";

import { OverviewView } from "@/components/overview/overview-view";

export const metadata: Metadata = { title: "Overview" };

// The console is gated on the client by GET /me (AppShell renders children only once the
// session is known), so this segment is intentionally not rendered during prerendering.
export const instant = false;

export default function OverviewPage() {
  return <OverviewView />;
}
