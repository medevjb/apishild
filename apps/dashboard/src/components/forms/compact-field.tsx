import type { ReactNode } from "react";

import { Field } from "@/components/forms/field";

/** `Field` with a small muted label, for filter bars above dense tables. */
export function CompactField({ id, label, error, children }: { id: string; label: string; error?: string; children: ReactNode }) {
  return (
    <div className="[&_label]:text-xs [&_label]:font-normal [&_label]:text-text-muted">
      <Field id={id} label={label} error={error}>
        {children}
      </Field>
    </div>
  );
}
