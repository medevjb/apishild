"use client";

import { Loader2Icon, RefreshCwIcon } from "lucide-react";

import { Button } from "@/components/ui/button";
import type { ApiError } from "@/lib/api/errors";

/** 409 `stale_version` panel with "Reload latest" (docs/API.md §8). */
export function StaleAlert({
  what,
  error,
  version,
  reloading,
  onReload,
}: {
  what: string;
  error: ApiError;
  version?: number;
  reloading: boolean;
  onReload: () => void;
}) {
  return (
    <div role="alert" className="space-y-2 rounded-md border border-warning/50 bg-warning-subtle p-3 text-sm">
      <p className="font-medium">This {what} was changed by someone else.</p>
      <p className="text-text-muted">
        {error.currentVersion ? `It is now at version ${error.currentVersion}; you edited version ${version}. ` : null}
        Reload to get the latest values, then reapply your changes. Your unsaved edits will be replaced.
      </p>
      <Button type="button" variant="outline" size="sm" onClick={onReload} disabled={reloading}>
        {reloading ? <Loader2Icon className="animate-spin" aria-hidden /> : <RefreshCwIcon aria-hidden />}
        Reload latest
      </Button>
    </div>
  );
}
