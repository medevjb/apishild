import type { Metadata } from "next";
import { Suspense } from "react";

import { PolicyEditor } from "@/components/policies/policy-editor";

export const metadata: Metadata = { title: "Edit policy" };

export const instant = false;

export default function EditPolicyPage() {
  // The policy id is read on the client with useParams (the console renders after GET /me).
  return (
    <Suspense fallback={null}>
      <PolicyEditor mode="edit" />
    </Suspense>
  );
}
