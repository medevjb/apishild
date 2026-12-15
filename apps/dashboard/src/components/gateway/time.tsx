"use client";

import { useEffect, useState } from "react";

import { formatRelative, formatUtc } from "@/lib/format";
import { cn } from "@/lib/utils";

/** Relative time plus the absolute UTC time (visible on wide layouts, always in the title). */
export function RelativeTime({
  iso,
  showAbsolute = false,
  absoluteClassName,
}: {
  iso: string | null | undefined;
  showAbsolute?: boolean;
  /** Extra classes for the absolute line, e.g. `max-2xl:sr-only` in tight tables. */
  absoluteClassName?: string;
}) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), 5_000);
    return () => window.clearInterval(id);
  }, []);
  if (!iso) return <span className="text-text-subtle">Never</span>;
  const absolute = formatUtc(iso);
  return (
    <span className="inline-flex flex-col">
      <time dateTime={iso} title={absolute}>
        {formatRelative(iso, now)}
      </time>
      {showAbsolute ? <span className={cn("font-mono text-xs text-text-muted", absoluteClassName)}>{absolute}</span> : null}
    </span>
  );
}
