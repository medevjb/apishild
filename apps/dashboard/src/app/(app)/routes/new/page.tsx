import type { Metadata } from "next";

import { RouteEditor } from "@/components/routes/route-editor";

export const metadata: Metadata = { title: "New route" };

export const instant = false;

export default function NewRoutePage() {
  return <RouteEditor mode="create" />;
}
