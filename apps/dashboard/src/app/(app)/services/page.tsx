import type { Metadata } from "next";

import { ServicesView } from "@/components/services/services-view";

export const metadata: Metadata = { title: "Services" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function ServicesPage() {
  return <ServicesView />;
}
