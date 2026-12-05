import type { Metadata } from "next";
import { Suspense } from "react";

import { RouteEditor } from "@/components/routes/route-editor";

export const metadata: Metadata = { title: "Edit route" };

export const instant = false;

export default function EditRoutePage() {
  // The route id is read on the client with useParams (the console renders after GET /me).
  return (
    <Suspense fallback={null}>
      <RouteEditor mode="edit" />
    </Suspense>
  );
}
