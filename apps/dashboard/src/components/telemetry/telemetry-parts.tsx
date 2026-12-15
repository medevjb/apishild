"use client";

import { CircleAlertIcon, TriangleAlertIcon } from "lucide-react";

import { NativeSelect } from "@/components/forms/native-select";
import { StatusBadge } from "@/components/gateway/status-badge";
import { Label } from "@/components/ui/label";
import type { StatusClass, TelemetryStatus } from "@/lib/api/types";
import { formatUtc } from "@/lib/format";
import { RANGE_PRESETS, httpStatusPresentation, telemetryNotice, type RangePreset } from "@/lib/telemetry";
import { cn } from "@/lib/utils";

/** HTTP status of a logged request: icon + code + tone; status 0 reads "No response". */
export function HttpStatus({ status, statusClass }: { status: number; statusClass?: StatusClass }) {
  return <StatusBadge status={httpStatusPresentation(status, statusClass)} />;
}

/** Ingestion health for the window (docs/API.md §15.4). Renders nothing when status is `ok`. */
export function TelemetryNotice({ status }: { status: TelemetryStatus | undefined }) {
  const notice = telemetryNotice(status);
  if (!notice) return null;
  const Icon = notice.tone === "danger" ? CircleAlertIcon : TriangleAlertIcon;
  return (
    <div
      role="status"
      className={cn(
        "flex items-start gap-3 rounded-lg border p-3",
        notice.tone === "danger" ? "border-danger/40 bg-danger-subtle" : "border-warning/40 bg-warning-subtle",
      )}
    >
      <Icon className={cn("mt-0.5 size-4 shrink-0", notice.tone === "danger" ? "text-danger" : "text-warning")} aria-hidden />
      <div className="space-y-0.5 text-sm">
        <p className="font-medium">{notice.title}</p>
        <p className="text-text-muted">
          {notice.body}
          {status?.last_write_at ? ` Last write ${formatUtc(status.last_write_at)}.` : null}
        </p>
      </div>
    </div>
  );
}

/** Labelled time-range picker shared by the request inspector, analytics and audit pages. */
export function RangeSelect<T extends string = RangePreset>({
  id,
  value,
  onChange,
  options,
  label = "Time range",
  className,
}: {
  id: string;
  value: T;
  onChange: (value: T) => void;
  options?: readonly { id: T; label: string }[];
  label?: string;
  className?: string;
}) {
  const list = options ?? (RANGE_PRESETS as unknown as readonly { id: T; label: string }[]);
  return (
    <div className={cn("space-y-1", className)}>
      <Label htmlFor={id} className="text-xs text-text-muted">
        {label}
      </Label>
      <NativeSelect id={id} value={value} onChange={(event) => onChange(event.target.value as T)}>
        {list.map((option) => (
          <option key={option.id} value={option.id}>
            {option.label}
          </option>
        ))}
      </NativeSelect>
    </div>
  );
}

/** "2026-12-06 09:00:00 UTC → 2026-12-06 10:00:00 UTC", the resolved absolute window. */
export function WindowLabel({ from, to, suffix }: { from: string; to: string; suffix?: string }) {
  return (
    <p className="text-xs text-text-muted tabular-nums">
      <time dateTime={from}>{formatUtc(from)}</time> to <time dateTime={to}>{formatUtc(to)}</time>
      {suffix ? ` · ${suffix}` : null}
    </p>
  );
}
