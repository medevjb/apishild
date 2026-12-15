import type { Metadata } from "next";
import { Suspense } from "react";

import { IssuerEditor } from "@/components/jwt-issuers/issuer-editor";

export const metadata: Metadata = { title: "Edit issuer" };

export const instant = false;

export default function EditIssuerPage() {
  // The issuer id is read on the client with useParams (the console renders after GET /me).
  return (
    <Suspense fallback={null}>
      <IssuerEditor mode="edit" />
    </Suspense>
  );
}
