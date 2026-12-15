import { CheckCircle2Icon, Clock3Icon } from "lucide-react";

import type { Propagation } from "@/lib/api/types";
import { propagationText, webhookPropagationText } from "@/lib/security";
import { cn } from "@/lib/utils";

/** `meta.propagation` of a key or signing secret mutation, stated honestly (docs/API.md §14, §16). */
export function PropagationNotice({
  propagation,
  action,
  subject = "key",
  className,
}: {
  propagation: Propagation;
  action: "create" | "rotate" | "revoke";
  /** `secret`: a webhook signing secret (Phase 6), worded for signatures instead of keys. */
  subject?: "key" | "secret";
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
      <span>
        {subject === "secret"
          ? webhookPropagationText(propagation, action === "revoke" ? "revoke" : "create")
          : propagationText(propagation, action)}
      </span>
    </p>
  );
}
