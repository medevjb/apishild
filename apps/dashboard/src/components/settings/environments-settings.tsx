"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PlusIcon } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";

import { CursorPager, DataTable, useCursor, type Column } from "@/components/data-table/data-table";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { api } from "@/lib/api/endpoints";
import type { Environment } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canManageWorkspace, manageWorkspaceHint } from "@/lib/rbac";
import { toNullableDescription } from "@/lib/validation";

import { ResourceSheet } from "./resource-sheet";
import { EditDeleteActions } from "./row-actions";

const PAGE_SIZE = 25;

export function EnvironmentsSettings() {
  const { organization, role, project, projects, projectsStatus, projectsError, setProject } = useWorkspace();
  const projectId = project?.id ?? null;
  const canManage = canManageWorkspace(role);
  const queryClient = useQueryClient();
  const { cursor, setCursor } = useCursor();
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Environment | null>(null);
  const [deleting, setDeleting] = useState<Environment | null>(null);

  const environments = useQuery({
    queryKey: queryKeys.environmentsPage(projectId ?? "", cursor),
    queryFn: ({ signal }) =>
      api.listEnvironments(projectId!, { limit: PAGE_SIZE, cursor: cursor ?? undefined }, signal),
    enabled: Boolean(projectId),
    placeholderData: keepPreviousData,
  });

  const invalidate = () => queryClient.invalidateQueries({ queryKey: queryKeys.environments(projectId ?? "") });

  const remove = useMutation({
    mutationFn: (env: Environment) => api.deleteEnvironment(env.id),
    onSuccess: (_data, env) => {
      setDeleting(null);
      toast.success(`Environment ${env.name} was deleted.`);
      setCursor(null);
      void invalidate();
    },
    onError: (error, env) => {
      setDeleting(null);
      toastMutationError(error, `delete ${env.name}`);
      void invalidate();
    },
  });

  const columns: Column<Environment>[] = [
    { id: "name", header: "Name", cell: (p) => <span className="font-medium">{p.name}</span> },
    { id: "slug", header: "Slug", cell: (p) => <code className="font-mono text-xs">{p.slug}</code> },
    {
      id: "description",
      header: "Description",
      className: "max-w-80",
      cell: (p) =>
        p.description ? (
          <span className="line-clamp-2 text-text-muted">{p.description}</span>
        ) : (
          <span className="text-text-subtle">No description</span>
        ),
    },
    {
      id: "updated",
      header: "Updated",
      cell: (p) => (
        <time dateTime={p.updated_at} className="text-text-muted">
          {new Date(p.updated_at).toLocaleDateString(undefined, { dateStyle: "medium", timeZone: "UTC" })}
        </time>
      ),
    },
  ];
  if (canManage) {
    columns.push({
      id: "actions",
      header: "Actions",
      align: "right",
      className: "w-20",
      cell: (p) => <EditDeleteActions name={p.name} onEdit={() => setEditing(p)} onDelete={() => setDeleting(p)} />,
    });
  }

  const context = `In project ${project?.name ?? ""} (${organization?.name ?? ""})`;

  return (
    <>
      <PageHeader
        title="Environments"
        description="Environments (for example dev and staging) hold isolated routes, credentials and analytics."
        actions={
          canManage && project ? (
            <Button type="button" onClick={() => setCreating(true)}>
              <PlusIcon aria-hidden /> Create environment
            </Button>
          ) : null
        }
      />
      <div className="max-w-xs space-y-1.5">
        <Label htmlFor="env-project">Project</Label>
        <Select
          value={project?.id ?? ""}
          onValueChange={(value) => {
            setCursor(null);
            setProject(value);
          }}
          disabled={projects.length === 0}
        >
          <SelectTrigger id="env-project" className="w-full">
            <SelectValue placeholder={projectsStatus === "pending" ? "Loading projects…" : "No projects"} />
          </SelectTrigger>
          <SelectContent>
            {projects.map((p) => (
              <SelectItem key={p.id} value={p.id}>
                {p.name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>
      {!canManage ? <p className="text-sm text-text-muted">{manageWorkspaceHint(role)}</p> : null}

      {projectsStatus === "error" ? (
        <ErrorState error={projectsError} title="Could not load projects" role={role} />
      ) : projectsStatus === "success" && !project ? (
        <EmptyState
          title="No projects yet."
          description="Environments belong to a project. Create a project first."
          action={
            canManage ? (
              <Button asChild size="sm">
                <Link href="/settings/projects">Go to projects</Link>
              </Button>
            ) : undefined
          }
        />
      ) : environments.isError ? (
        <ErrorState
          error={environments.error}
          onRetry={() => void environments.refetch()}
          role={role}
          what="This project"
        />
      ) : environments.data && environments.data.data.length === 0 && !cursor ? (
        <EmptyState
          title={`No environments in ${project?.name ?? "this project"} yet.`}
          description="Create one, for example dev or staging."
          action={
            canManage ? (
              <Button type="button" size="sm" onClick={() => setCreating(true)}>
                <PlusIcon aria-hidden /> Create environment
              </Button>
            ) : undefined
          }
        />
      ) : (
        <DataTable
          caption={`Environments in ${project?.name ?? "project"}`}
          columns={columns}
          rows={environments.data?.data ?? []}
          rowKey={(e) => e.id}
          loading={environments.isPending || projectsStatus === "pending"}
        />
      )}
      <CursorPager meta={environments.data?.meta} onCursor={setCursor} label="Environments" />

      <ResourceSheet
        open={creating}
        onOpenChange={setCreating}
        mode="create"
        noun="environment"
        context={context}
        onSubmit={async (values) => {
          const response = await api.createEnvironment(projectId!, {
            name: values.name,
            slug: values.slug,
            description: toNullableDescription(values.description),
          });
          toast.success(`Environment ${response.data.name} was created in ${project?.name}.`);
          setCreating(false);
          await invalidate();
        }}
      />
      <ResourceSheet
        open={editing !== null}
        onOpenChange={(open) => !open && setEditing(null)}
        mode="edit"
        noun="environment"
        context={context}
        initial={editing ?? undefined}
        onSubmit={async (values, version) => {
          const response = await api.updateEnvironment(editing!.id, {
            name: values.name,
            description: toNullableDescription(values.description),
            version: version!,
          });
          toast.success(`Environment ${response.data.name} was saved.`);
          setEditing(null);
          await invalidate();
        }}
        onReload={async () => {
          const response = await api.getEnvironment(editing!.id);
          void invalidate();
          return response.data;
        }}
      />
      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={`Delete environment ${deleting?.name ?? ""}?`}
        description={
          <p>
            The environment is removed from {project?.name} for everyone in {organization?.name}. Its settings
            cannot be restored from the dashboard.
          </p>
        }
        typedConfirmation={deleting?.slug}
        confirmLabel="Delete environment"
        pendingLabel="Deleting…"
        pending={remove.isPending}
        onConfirm={() => deleting && remove.mutate(deleting)}
      />
    </>
  );
}
