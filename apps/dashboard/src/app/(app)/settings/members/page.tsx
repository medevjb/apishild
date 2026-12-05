import type { Metadata } from "next";

import { MembersSettings } from "@/components/settings/members-settings";

export const metadata: Metadata = { title: "Members" };

// Rendered only after the client-side session check in AppShell (see settings/layout.tsx).
export const instant = false;

export default function MembersSettingsPage() {
  return <MembersSettings />;
}
