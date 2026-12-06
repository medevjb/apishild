"use client";

import { useEffect, useState } from "react";

import { formatRelative, formatUtc } from "@/lib/format";

/** Relative time plus the absolute UTC time (visible on wide layouts, always in the title). */
export function RelativeTime({ iso, showAbsolute = false }: { iso: string | null | undefined; showAbsolute?: boolean }) {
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
      {showAbsolute ? <span className="font-mono text-xs text-text-muted">{absolute}</span> : null}
    </span>
  );
}
