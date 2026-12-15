import type { Metadata } from "next";
import { Suspense } from "react";

import { ConsumerDetail } from "@/components/consumers/consumer-detail";

export const metadata: Metadata = { title: "Consumer" };

export const instant = false;

export default function ConsumerPage() {
  // The consumer id is read on the client with useParams (the console renders after GET /me).
  return (
    <Suspense fallback={null}>
      <ConsumerDetail />
    </Suspense>
  );
}
