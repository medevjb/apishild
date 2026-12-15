import type { Metadata } from "next";
import { Suspense } from "react";

import { RequestInspectorView } from "@/components/requests/request-inspector-view";

export const metadata: Metadata = { title: "Request inspector" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function RequestsPage() {
  // Initial filters can come from the URL (?route_id=, ?request_id=), read with useSearchParams.
  return (
    <Suspense fallback={null}>
      <RequestInspectorView />
    </Suspense>
  );
}
