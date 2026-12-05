"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/app/(main)/dashboard/layout.tsx: SidebarProvider + inset content layout, sidebar state
// restored from the `sidebar_state` cookie.)

import type { ReactNode } from "react";

import { ErrorState } from "@/components/feedback/states";
import { WorkspaceProvider } from "@/components/workspace-provider";
import { SidebarInset, SidebarProvider } from "@/components/ui/sidebar";
import { Skeleton } from "@/components/ui/skeleton";
import { readCookie } from "@/lib/cookies";
import { useMe } from "@/lib/queries";

import { AppSidebar } from "./app-sidebar";
import { Topbar } from "./topbar";

/**
 * Authenticated console frame. Everything inside depends on GET /me; a 401 there triggers the
 * global handler (redirect to /login?next=…), so this component only renders loading and
 * non-auth error states itself.
 */
export function AppShell({ children }: { children: ReactNode }) {
  const me = useMe();

  if (me.isPending) return <ShellSkeleton />;

  if (me.isError) {
    return (
      <div className="mx-auto mt-24 w-full max-w-lg px-4">
        <ErrorState error={me.error} title="Could not load your account" onRetry={() => void me.refetch()} />
      </div>
    );
  }

  // Only rendered on the client (after /me resolved), so reading the cookie here is safe.
  const defaultOpen = readCookie("sidebar_state") !== "false";

  return (
    <WorkspaceProvider me={me.data}>
      <SidebarProvider defaultOpen={defaultOpen}>
        <a
          href="#main-content"
          className="sr-only z-50 rounded-md bg-primary px-3 py-2 text-primary-foreground focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
        >
          Skip to main content
        </a>
        <AppSidebar />
        <SidebarInset className="min-w-0">
          <Topbar />
          <main id="main-content" tabIndex={-1} className="min-w-0 flex-1 p-3 outline-none md:p-4 lg:p-6">
            {me.data.memberships.length === 0 ? <NoMembership /> : children}
          </main>
        </SidebarInset>
      </SidebarProvider>
    </WorkspaceProvider>
  );
}

function NoMembership() {
  return (
    <div className="max-w-xl space-y-2">
      <h1 className="text-xl font-semibold">No organization yet</h1>
      <p className="text-sm text-text-muted">
        Your account is not a member of any organization. Ask an organization owner or admin to add you.
        Invitations arrive in a later phase; in local development, members come from the database seeders.
      </p>
    </div>
  );
}

function ShellSkeleton() {
  return (
    <div className="flex min-h-svh" aria-busy="true" aria-label="Loading APIShield">
      <div className="hidden w-[232px] shrink-0 flex-col gap-2 border-r bg-sidebar p-3 lg:flex">
        <Skeleton className="h-8 w-32" />
        <Skeleton className="h-11 w-full" />
        {Array.from({ length: 9 }, (_, i) => (
          <Skeleton key={i} className="h-7 w-full" />
        ))}
      </div>
      <div className="flex flex-1 flex-col">
        <div className="flex h-12 items-center gap-3 border-b px-6">
          <Skeleton className="h-4 w-48" />
          <Skeleton className="ml-auto h-8 w-60" />
          <Skeleton className="h-8 w-28" />
        </div>
        <div className="space-y-4 p-6">
          <Skeleton className="h-7 w-56" />
          <Skeleton className="h-24 w-full" />
        </div>
      </div>
      <span className="sr-only" role="status">
        Loading…
      </span>
    </div>
  );
}
