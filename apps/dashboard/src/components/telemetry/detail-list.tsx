import type { ReactNode } from "react";

import { cn } from "@/lib/utils";

/** Two-column term/description list for detail drawers (labels muted, values selectable). */
export function DetailList({ children, className }: { children: ReactNode; className?: string }) {
  return <dl className={cn("grid grid-cols-1 gap-x-4 gap-y-3 text-sm sm:grid-cols-[10rem_1fr]", className)}>{children}</dl>;
}

export function DetailRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <>
      <dt className="text-xs text-text-muted sm:pt-0.5">{label}</dt>
      <dd className="min-w-0 break-words">{children}</dd>
    </>
  );
}

/** Middle-truncated identifier (`0193a6b2…2d11`); the full value stays in the title and copy button. */
export function ShortId({ id, className }: { id: string; className?: string }) {
  const short = id.length > 16 ? `${id.slice(0, 8)}…${id.slice(-4)}` : id;
  return (
    <code className={cn("font-mono text-xs", className)} title={id}>
      {short}
    </code>
  );
}
