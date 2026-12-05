import { toast } from "sonner";

import { isApiError } from "@/lib/api/errors";

/** Human message for a failed mutation, by status/code (docs/API.md §4-5). */
export function describeMutationError(error: unknown, action: string): string {
  if (!isApiError(error)) return `Could not ${action}.`;
  switch (error.code) {
    case "forbidden":
      return `You don't have permission to ${action}.`;
    case "not_found":
      return `Could not ${action}: it no longer exists or you lost access.`;
    case "stale_version":
      return `Could not ${action}: someone else changed it. Reload and try again.`;
    case "network_error":
      return error.message;
    case "rate_limited":
      return error.retryAfter
        ? `Too many requests. Try again in ${error.retryAfter} s.`
        : "Too many requests. Wait a moment and try again.";
    default:
      return error.message || `Could not ${action}.`;
  }
}

/** Error toasts persist until dismissed (DESIGN_SYSTEM §8) and carry the request ID. */
export function toastMutationError(error: unknown, action: string): void {
  const requestId = isApiError(error) ? error.requestId : null;
  toast.error(describeMutationError(error, action), {
    description: requestId ? `Request ID ${requestId}` : undefined,
    duration: Infinity,
  });
}
