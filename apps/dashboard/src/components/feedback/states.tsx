"use client";

import { AlertTriangleIcon, LockIcon, RefreshCwIcon, SearchXIcon, WifiOffIcon } from "lucide-react";
import type { ReactNode } from "react";

import { RequestId } from "@/components/feedback/copy-button";
import { Button } from "@/components/ui/button";
import { isApiError } from "@/lib/api/errors";
import type { Role } from "@/lib/api/types";
import { ROLE_LABELS } from "@/lib/rbac";
import { cn } from "@/lib/utils";

/** One line of explanation plus the next action. No illustrations (DESIGN_SYSTEM §8). */
export function EmptyState({
  title,
  description,
  action,
  className,
}: {
  title: string;
  description?: ReactNode;
  action?: ReactNode;
  className?: string;
}) {
  return (
    <div className={cn("flex flex-col items-start gap-2 rounded-lg border border-dashed p-6", className)}>
      <p className="text-sm font-medium">{title}</p>
      {description ? <p className="text-sm text-text-muted">{description}</p> : null}
      {action ? <div className="pt-1">{action}</div> : null}
    </div>
  );
}

export function PermissionState({ role, message }: { role?: Role | null; message?: string }) {
  return (
    <div role="alert" className="flex items-start gap-3 rounded-lg border p-4">
      <LockIcon className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />
      <div className="space-y-1">
        <p className="text-sm font-medium">You don&apos;t have permission</p>
        <p className="text-sm text-text-muted">
          {message ?? "Your role does not allow this."}
          {role ? ` Your role: ${ROLE_LABELS[role]}.` : null}
        </p>
      </div>
    </div>
  );
}

export function NotFoundState({ what = "This resource" }: { what?: string }) {
  return (
    <div role="alert" className="flex items-start gap-3 rounded-lg border p-4">
      <SearchXIcon className="mt-0.5 size-4 shrink-0 text-text-muted" aria-hidden />
      <div className="space-y-1">
        <p className="text-sm font-medium">Not found</p>
        <p className="text-sm text-text-muted">
          {what} does not exist, or you are not a member of the organization that owns it.
        </p>
      </div>
    </div>
  );
}

/**
 * Inline error panel for failed reads: the API message, the request ID and Retry. 403 and 404
 * get their own explicit states; 401 never reaches here (the client redirects to /login).
 */
export function ErrorState({
  error,
  onRetry,
  title = "Could not load this data",
  role,
  what,
}: {
  error: unknown;
  onRetry?: () => void;
  title?: string;
  role?: Role | null;
  what?: string;
}) {
  if (isApiError(error) && error.status === 403) return <PermissionState role={role} message={error.message} />;
  if (isApiError(error) && error.status === 404) return <NotFoundState what={what} />;

  const network = isApiError(error) && error.status === 0;
  const Icon = network ? WifiOffIcon : AlertTriangleIcon;
  const message = error instanceof Error ? error.message : "Something went wrong.";
  return (
    <div role="alert" className="flex items-start gap-3 rounded-lg border border-danger/40 bg-danger-subtle p-4">
      <Icon className="mt-0.5 size-4 shrink-0 text-danger" aria-hidden />
      <div className="min-w-0 flex-1 space-y-1">
        <p className="text-sm font-medium">{title}</p>
        <p className="text-sm text-text-muted">{message}</p>
        {isApiError(error) && error.requestId ? <RequestId id={error.requestId} /> : null}
      </div>
      {onRetry ? (
        <Button type="button" variant="outline" size="sm" onClick={onRetry}>
          <RefreshCwIcon aria-hidden /> Retry
        </Button>
      ) : null}
    </div>
  );
}
