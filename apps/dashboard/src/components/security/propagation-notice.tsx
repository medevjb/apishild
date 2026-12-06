import { CheckCircle2Icon, Clock3Icon } from "lucide-react";

import type { Propagation } from "@/lib/api/types";
import { propagationText } from "@/lib/security";
import { cn } from "@/lib/utils";

/** `meta.propagation` of a key mutation, stated honestly (docs/API.md §14). */
export function PropagationNotice({
  propagation,
  action,
  className,
}: {
  propagation: Propagation;
  action: "create" | "rotate" | "revoke";
  className?: string;
}) {
  const pending = propagation === "pending";
  const Icon = pending ? Clock3Icon : CheckCircle2Icon;
  return (
    <p
      data-testid="key-propagation"
      className={cn(
        "flex items-start gap-2 rounded-md border p-2 text-sm",
        pending ? "border-warning/50 bg-warning-subtle" : "border-success/30 bg-success-subtle",
        className,
      )}
    >
      <Icon className={cn("mt-0.5 size-4 shrink-0", pending ? "text-warning" : "text-success")} aria-hidden />
      <span>{propagationText(propagation, action)}</span>
    </p>
  );
}
