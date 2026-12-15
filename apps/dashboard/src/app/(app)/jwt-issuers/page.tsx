import type { Metadata } from "next";

import { JwtIssuersView } from "@/components/jwt-issuers/jwt-issuers-view";

export const metadata: Metadata = { title: "JWT issuers" };

// Rendered only after the client-side session check in AppShell.
export const instant = false;

export default function JwtIssuersPage() {
  return <JwtIssuersView />;
}
