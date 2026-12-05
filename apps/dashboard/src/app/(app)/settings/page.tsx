import type { Metadata } from "next";

import { GeneralSettings } from "@/components/settings/general-settings";

export const metadata: Metadata = { title: "Settings" };

// Rendered only after the client-side session check in AppShell (see settings/layout.tsx).
export const instant = false;

export default function SettingsPage() {
  return <GeneralSettings />;
}
