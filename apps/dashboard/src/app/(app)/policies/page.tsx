import type { Metadata } from "next";

import { PoliciesView } from "@/components/policies/policies-view";

export const metadata: Metadata = { title: "Policies" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function PoliciesPage() {
  return <PoliciesView />;
}
