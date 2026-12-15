import type { Metadata } from "next";
import { Suspense } from "react";

import { PolicyEditor } from "@/components/policies/policy-editor";

export const metadata: Metadata = { title: "New policy" };

export const instant = false;

export default function NewPolicyPage() {
  // The preselected type (?type=) is read with useSearchParams.
  return (
    <Suspense fallback={null}>
      <PolicyEditor mode="create" />
    </Suspense>
  );
}
