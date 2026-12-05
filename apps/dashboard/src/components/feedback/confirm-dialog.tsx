"use client";

import { Loader2Icon } from "lucide-react";
import { useId, useState, type ReactNode } from "react";

import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";

/**
 * Destructive confirmation: names the resource and consequence, red verb button, optional typed
 * confirmation for high-impact actions (DESIGN_SYSTEM §8).
 */
export function ConfirmDialog({
  open,
  onOpenChange,
  title,
  description,
  confirmLabel,
  pendingLabel,
  typedConfirmation,
  pending,
  disabled,
  tone = "danger",
  children,
  onConfirm,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  description: ReactNode;
  confirmLabel: string;
  pendingLabel?: string;
  typedConfirmation?: string;
  pending?: boolean;
  /** Blocks the confirm button (e.g. after a conflict that must be resolved first). */
  disabled?: boolean;
  /** `primary` for non-destructive but gateway-changing actions such as publish. */
  tone?: "danger" | "primary";
  /** Extra controls rendered above the typed confirmation (e.g. a note field). */
  children?: ReactNode;
  onConfirm: () => void;
}) {
  const [typed, setTyped] = useState("");
  const inputId = useId();
  const blocked = typedConfirmation !== undefined && typed !== typedConfirmation;

  return (
    <AlertDialog
      open={open}
      onOpenChange={(next) => {
        if (pending) return;
        if (!next) setTyped("");
        onOpenChange(next);
      }}
    >
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{title}</AlertDialogTitle>
          <AlertDialogDescription asChild>
            <div className="space-y-2 text-sm text-text-muted">{description}</div>
          </AlertDialogDescription>
        </AlertDialogHeader>
        {children}
        {typedConfirmation !== undefined ? (
          <div className="space-y-1.5">
            <Label htmlFor={inputId}>
              Type <code className="font-mono">{typedConfirmation}</code> to confirm
            </Label>
            <Input
              id={inputId}
              value={typed}
              onChange={(event) => setTyped(event.target.value)}
              autoComplete="off"
              spellCheck={false}
              className="font-mono"
            />
          </div>
        ) : null}
        <AlertDialogFooter>
          <AlertDialogCancel disabled={pending}>Cancel</AlertDialogCancel>
          <Button
            type="button"
            className={tone === "danger" ? "bg-danger text-danger-foreground hover:bg-danger/90" : undefined}
            disabled={blocked || pending || disabled}
            onClick={onConfirm}
          >
            {pending ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
            {pending ? (pendingLabel ?? confirmLabel) : confirmLabel}
          </Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}
