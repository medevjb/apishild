"use client";

import { useQueryClient } from "@tanstack/react-query";
import { useCallback, useState } from "react";
import { toast } from "sonner";

import { api } from "@/lib/api/endpoints";
import { isApiError } from "@/lib/api/errors";

/** POST /auth/logout, then drop all client state with a full navigation to /login. */
export function useSignOut() {
  const queryClient = useQueryClient();
  const [pending, setPending] = useState(false);

  const signOut = useCallback(async () => {
    setPending(true);
    try {
      await api.logout();
    } catch (error) {
      // 401 means the session was already gone: the outcome the user wanted.
      if (!(isApiError(error) && error.status === 401)) {
        setPending(false);
        toast.error(isApiError(error) ? error.message : "Could not sign out. Try again.", {
          duration: Infinity,
        });
        return;
      }
    }
    queryClient.clear();
    // A full navigation (not router.push) guarantees no in-memory state survives sign-out.
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination
    window.location.assign("/login");
  }, [queryClient]);

  return { signOut, pending };
}
