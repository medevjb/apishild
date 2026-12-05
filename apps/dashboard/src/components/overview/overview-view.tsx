"use client";

import { ActivityIcon, GaugeIcon, ServerIcon, TriangleAlertIcon } from "lucide-react";
import Link from "next/link";

import { EmptyState, ErrorState } from "@/components/feedback/states";
import { PageHeader } from "@/components/feedback/page-header";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { ROLE_LABELS, canManageWorkspace } from "@/lib/rbac";

/** Metrics the PRD lists for Overview. No values are shown until real traffic exists. */
const METRICS = [
  { id: "requests", label: "Requests", icon: ActivityIcon },
  { id: "errors", label: "Error rate", icon: TriangleAlertIcon },
  { id: "latency", label: "p95 latency", icon: GaugeIcon },
  { id: "services", label: "Active services", icon: ServerIcon },
] as const;

export function OverviewView() {
  const {
    organization,
    role,
    project,
    projectsStatus,
    projectsError,
    environment,
    environmentsStatus,
    environmentsError,
  } = useWorkspace();

  return (
    <div className="mx-auto w-full max-w-[1200px] space-y-6">
      <PageHeader title="Overview" description="Health and traffic for the selected environment." />

      <section aria-labelledby="context-heading" className="rounded-lg border bg-surface-1 p-4">
        <h2 id="context-heading" className="sr-only">
          Current workspace
        </h2>
        <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
          <ContextItem label="Organization" value={organization?.name} />
          <ContextItem label="Your role" value={role ? ROLE_LABELS[role] : undefined} />
          <ContextItem
            label="Project"
            value={project?.name}
            pending={projectsStatus === "pending"}
            empty="No project"
          />
          <ContextItem
            label="Environment"
            value={environment?.name}
            mono={environment?.slug}
            pending={projectsStatus === "pending" || environmentsStatus === "pending"}
            empty="No environment"
          />
        </dl>
      </section>

      {projectsStatus === "error" ? <ErrorState error={projectsError} title="Could not load projects" /> : null}
      {environmentsStatus === "error" ? (
        <ErrorState error={environmentsError} title="Could not load environments" />
      ) : null}

      {projectsStatus === "success" && !project ? (
        <EmptyState
          title="No projects yet"
          description="Create a project and an environment to start configuring a gateway."
          action={
            canManageWorkspace(role) ? (
              <Button asChild size="sm">
                <Link href="/settings/projects">Create a project</Link>
              </Button>
            ) : (
              <span className="text-sm text-text-muted">Ask an owner or admin to create one.</span>
            )
          }
        />
      ) : null}
      {project && environmentsStatus === "success" && !environment ? (
        <EmptyState
          title={`No environments in ${project.name}`}
          description="Environments (for example dev and staging) hold isolated routes, credentials and analytics."
          action={
            canManageWorkspace(role) ? (
              <Button asChild size="sm">
                <Link href="/settings/environments">Create an environment</Link>
              </Button>
            ) : undefined
          }
        />
      ) : null}

      <section aria-labelledby="traffic-heading" className="space-y-3">
        <h2 id="traffic-heading" className="text-base font-medium">
          Traffic
        </h2>
        <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          {METRICS.map(({ id, label, icon: Icon }) => (
            <li key={id} className="rounded-lg border bg-surface-1 p-4">
              <div className="flex items-center gap-2 text-dense text-text-muted">
                <Icon className="size-4" aria-hidden />
                {label}
              </div>
              <p className="mt-2 text-sm font-medium">No traffic data yet</p>
              <p className="text-xs text-text-muted">The gateway arrives in Phase 2.</p>
            </li>
          ))}
        </ul>
      </section>

      <div className="grid gap-3 lg:grid-cols-2">
        <EmptyState
          title="No deployments yet"
          description="Configuration versions, validation and publishing arrive in Phase 2."
        />
        <EmptyState
          title="No gateway nodes"
          description="Gateway node health (desired vs applied config, last heartbeat) arrives in Phase 2."
        />
      </div>
    </div>
  );
}

function ContextItem({
  label,
  value,
  mono,
  pending,
  empty = "—",
}: {
  label: string;
  value?: string | null;
  mono?: string;
  pending?: boolean;
  empty?: string;
}) {
  return (
    <div className="min-w-0 space-y-1">
      <dt className="text-xs text-text-muted">{label}</dt>
      <dd className="truncate font-medium">
        {pending && !value ? (
          <Skeleton className="h-5 w-28" aria-label={`Loading ${label.toLowerCase()}`} />
        ) : value ? (
          <>
            {value}
            {mono ? <code className="ml-2 font-mono text-xs font-normal text-text-muted">{mono}</code> : null}
          </>
        ) : (
          <span className="font-normal text-text-muted">{empty}</span>
        )}
      </dd>
    </div>
  );
}
