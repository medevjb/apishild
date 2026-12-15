import type { LucideIcon } from "lucide-react";
import type { ReactNode } from "react";

import { Skeleton } from "@/components/ui/skeleton";
import type { Percentile } from "@/lib/api/types";
import { formatDurationMs, notEnoughDataText, percentileBounds } from "@/lib/telemetry";

/** KPI value with unit and an explanatory line (DESIGN_SYSTEM §3.2 `text-2xl`, tabular). */
export function KpiTile({
  label,
  icon: Icon,
  value,
  sub,
  loading,
}: {
  label: string;
  icon?: LucideIcon;
  value: ReactNode;
  sub?: ReactNode;
  loading?: boolean;
}) {
  return (
    <li className="min-w-0 rounded-lg border bg-surface-1 p-4">
      <p className="flex items-center gap-2 text-dense text-text-muted">
        {Icon ? <Icon className="size-4" aria-hidden /> : null}
        {label}
      </p>
      {loading ? (
        <Skeleton className="mt-2 h-8 w-24" aria-label={`Loading ${label.toLowerCase()}`} />
      ) : (
        <>
          <p className="mt-2 text-2xl font-semibold tabular-nums">{value}</p>
          {sub ? <p className="mt-0.5 text-xs text-text-muted">{sub}</p> : null}
        </>
      )}
    </li>
  );
}

/** A percentile estimate, or "Not enough data (n < min)" when the API withheld it (never 0). */
export function PercentileTile({
  label,
  percentile,
  minSamples,
  icon,
  loading,
}: {
  label: string;
  percentile: Percentile | undefined;
  minSamples: number;
  icon?: LucideIcon;
  loading?: boolean;
}) {
  if (!percentile || percentile.value_ms === null) {
    return (
      <KpiTile
        label={label}
        icon={icon}
        loading={loading}
        value={<span className="text-base font-medium text-text-muted">{notEnoughDataText(minSamples)}</span>}
        sub={`Shown once the window has at least ${minSamples} requests.`}
      />
    );
  }
  const bounds = percentileBounds(percentile);
  return (
    <KpiTile
      label={label}
      icon={icon}
      loading={loading}
      value={formatDurationMs(percentile.value_ms)}
      sub={bounds ? `Estimate; true value ${bounds}` : undefined}
    />
  );
}
