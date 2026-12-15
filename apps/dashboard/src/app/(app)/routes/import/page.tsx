import type { Metadata } from "next";

import { OpenApiImportView } from "@/components/routes/openapi-import-view";

export const metadata: Metadata = { title: "Import OpenAPI" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function ImportOpenApiPage() {
  return <OpenApiImportView />;
}
