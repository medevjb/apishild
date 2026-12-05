import type { Metadata } from "next";
import { Suspense } from "react";

import { ConfigurationDetail } from "@/components/configurations/configuration-detail";

export const metadata: Metadata = { title: "Configuration version" };

export const instant = false;

export default function ConfigurationVersionPage() {
  // The version id is read on the client with useParams (the console renders after GET /me).
  return (
    <Suspense fallback={null}>
      <ConfigurationDetail />
    </Suspense>
  );
}
