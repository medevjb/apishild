import type { Metadata } from "next";
import { Suspense } from "react";

import { IssuerEditor } from "@/components/jwt-issuers/issuer-editor";

export const metadata: Metadata = { title: "New issuer" };

export const instant = false;

export default function NewIssuerPage() {
  return (
    <Suspense fallback={null}>
      <IssuerEditor mode="create" />
    </Suspense>
  );
}
