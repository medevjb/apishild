import type { Metadata } from "next";

import { EnvironmentsSettings } from "@/components/settings/environments-settings";

export const metadata: Metadata = { title: "Environments" };

// Rendered only after the client-side session check in AppShell (see settings/layout.tsx).
export const instant = false;

export default function EnvironmentsSettingsPage() {
  return <EnvironmentsSettings />;
}
