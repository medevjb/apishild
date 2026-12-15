import type { Metadata } from "next";

import { AuditView } from "@/components/audit/audit-view";

export const metadata: Metadata = { title: "Audit" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function AuditPage() {
  return <AuditView />;
}
