"use client";

import Link from "next/link";
import type { ReactNode } from "react";

import { EmptyState, ErrorState } from "@/components/feedback/states";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import type { Environment } from "@/lib/api/types";
import { canManageWorkspace } from "@/lib/rbac";

/**
 * Gateway pages are scoped to the selected environment. Renders `children(environment)` once one
 * is selected, otherwise loading, error or first-run states.
 */
export function EnvironmentGate({ children }: { children: (environment: Environment) => ReactNode }) {
  const { role, project, projectsStatus, projectsError, environment, environmentsStatus, environmentsError } =
    useWorkspace();

  if (projectsStatus === "error") return <ErrorState error={projectsError} title="Could not load projects" role={role} />;
  if (environmentsStatus === "error") {
    return <ErrorState error={environmentsError} title="Could not load environments" role={role} />;
  }
  if (environment) return <>{children(environment)}</>;
  if (projectsStatus === "pending" || environmentsStatus === "pending") {
    return (
      <div className="space-y-2" aria-busy="true">
        <span className="sr-only" role="status">
          Loading environment…
        </span>
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }
  const manage = canManageWorkspace(role);
  if (!project) {
    return (
      <EmptyState
        title="No projects yet"
        description="Gateway configuration belongs to an environment of a project. Create a project first."
        action={
          manage ? (
            <Button asChild size="sm">
              <Link href="/settings/projects">Create a project</Link>
            </Button>
          ) : (
            <span className="text-sm text-text-muted">Ask an owner or admin to create one.</span>
          )
        }
      />
    );
  }
  return (
    <EmptyState
      title={`No environments in ${project.name}`}
      description="Create an environment (for example dev or staging) to configure services and routes."
      action={
        manage ? (
          <Button asChild size="sm">
            <Link href="/settings/environments">Create an environment</Link>
          </Button>
        ) : undefined
      }
    />
  );
}

/** "in **staging**" marker used in sheet headers and confirmations (LAYOUT §1.5). */
export function EnvironmentName({ environment }: { environment: Pick<Environment, "name" | "slug"> }) {
  return (
    <strong className="font-semibold text-foreground">
      {environment.name}
      <span className="sr-only"> environment</span>
    </strong>
  );
}
