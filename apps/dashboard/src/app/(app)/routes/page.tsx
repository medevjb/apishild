import type { Metadata } from "next";
import { Suspense } from "react";

import { RoutesView } from "@/components/routes/routes-view";

export const metadata: Metadata = { title: "Routes" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function RoutesPage() {
  // The service filter lives in the URL (?service=), read with useSearchParams.
  return (
    <Suspense fallback={null}>
      <RoutesView />
    </Suspense>
  );
}
