import { CircleAlertIcon } from "lucide-react";
import type { ReactNode } from "react";

import { Label } from "@/components/ui/label";

/** ids for wiring a control to its label, hint and error (aria-describedby / aria-invalid). */
export function fieldA11y(id: string, error?: string, hint?: string) {
  const describedBy = [hint ? `${id}-hint` : null, error ? `${id}-error` : null].filter(Boolean).join(" ");
  return {
    id,
    "aria-invalid": error ? (true as const) : undefined,
    "aria-describedby": describedBy || undefined,
  };
}

export function Field({
  id,
  label,
  hint,
  error,
  optional,
  children,
}: {
  id: string;
  label: string;
  hint?: ReactNode;
  error?: string;
  optional?: boolean;
  children: ReactNode;
}) {
  return (
    <div className="space-y-1.5">
      <Label htmlFor={id}>
        {label}
        {optional ? <span className="font-normal text-text-muted">(optional)</span> : null}
      </Label>
      {children}
      {hint ? (
        <p id={`${id}-hint`} className="text-xs text-text-muted">
          {hint}
        </p>
      ) : null}
      {error ? (
        <p id={`${id}-error`} className="flex items-start gap-1 text-xs text-danger">
          <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
          {error}
        </p>
      ) : null}
    </div>
  );
}

/** Top-of-form alert for errors that do not belong to one field (role="alert" announces it). */
export function FormAlert({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div role="alert" className="flex items-start gap-2 rounded-md border border-danger/40 bg-danger-subtle p-3">
      <CircleAlertIcon className="mt-0.5 size-4 shrink-0 text-danger" aria-hidden />
      <div className="space-y-0.5 text-sm">
        <p className="font-medium">{title}</p>
        {children ? <div className="text-text-muted">{children}</div> : null}
      </div>
    </div>
  );
}
