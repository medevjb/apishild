import { CheckCircle2Icon, Clock3Icon, Loader2Icon, MinusCircleIcon, TriangleAlertIcon, WifiOffIcon, XCircleIcon } from "lucide-react";

import type { StatusIcon, StatusPresentation, Tone } from "@/lib/gateway-status";
import { cn } from "@/lib/utils";

const TONE_CLASS: Record<Tone, string> = {
  success: "border-success/30 bg-success-subtle text-success",
  warning: "border-warning/30 bg-warning-subtle text-warning",
  danger: "border-danger/30 bg-danger-subtle text-danger",
  info: "border-info/30 bg-info-subtle text-info",
  neutral: "border-border bg-surface-2 text-text-muted",
};

const ICONS: Record<StatusIcon, typeof CheckCircle2Icon> = {
  check: CheckCircle2Icon,
  clock: Clock3Icon,
  alert: TriangleAlertIcon,
  x: XCircleIcon,
  spinner: Loader2Icon,
  minus: MinusCircleIcon,
  "wifi-off": WifiOffIcon,
};

/** Icon + text + tone (DESIGN_SYSTEM §7). The text alone carries the meaning. */
export function StatusBadge({
  status,
  className,
  title,
}: {
  status: StatusPresentation;
  className?: string;
  title?: string;
}) {
  const Icon = ICONS[status.icon];
  return (
    <span
      className={cn(
        "inline-flex h-5 shrink-0 items-center gap-1 rounded-sm border px-1.5 text-xs font-medium whitespace-nowrap",
        TONE_CLASS[status.tone],
        className,
      )}
      title={title ?? status.description}
    >
      <Icon className={cn("size-3.5", status.icon === "spinner" && "animate-spin motion-reduce:animate-none")} aria-hidden />
      {status.label}
    </span>
  );
}
