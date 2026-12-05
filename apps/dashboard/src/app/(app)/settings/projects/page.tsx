import type { Metadata } from "next";

import { ProjectsSettings } from "@/components/settings/projects-settings";

export const metadata: Metadata = { title: "Projects" };

// Rendered only after the client-side session check in AppShell (see settings/layout.tsx).
export const instant = false;

export default function ProjectsSettingsPage() {
  return <ProjectsSettings />;
}
