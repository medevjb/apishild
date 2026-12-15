import type { Metadata } from "next";

import { ConsumersView } from "@/components/consumers/consumers-view";

export const metadata: Metadata = { title: "Consumers" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function ConsumersPage() {
  return <ConsumersView />;
}
