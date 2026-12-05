"use client";

import { QueryClientProvider } from "@tanstack/react-query";
import { useEffect, useState, type ReactNode } from "react";

import { SystemThemeListener } from "@/components/theme-provider";
import { Toaster } from "@/components/ui/sonner";
import { TooltipProvider } from "@/components/ui/tooltip";
import { setUnauthorizedHandler } from "@/lib/api/client";
import { createQueryClient } from "@/lib/query-client";
import { loginUrl } from "@/lib/safe-next";

/**
 * App-wide client providers. Registers the global 401 reaction: drop all cached API data and go
 * to /login?next=<current page>. A full navigation (not a router push) guarantees no stale
 * in-memory state survives.
 */
export function Providers({ children }: { children: ReactNode }) {
  const [queryClient] = useState(createQueryClient);

  useEffect(() => {
    let redirecting = false;
    return setUnauthorizedHandler(() => {
      if (redirecting) return;
      queryClient.cancelQueries();
      queryClient.clear();
      const { pathname, search } = window.location;
      if (pathname === "/login") return;
      redirecting = true;
      window.location.assign(loginUrl(`${pathname}${search}`));
    });
  }, [queryClient]);

  return (
    <QueryClientProvider client={queryClient}>
      <TooltipProvider delayDuration={300}>
        {children}
        <Toaster position="bottom-right" visibleToasts={3} closeButton />
      </TooltipProvider>
      <SystemThemeListener />
    </QueryClientProvider>
  );
}
