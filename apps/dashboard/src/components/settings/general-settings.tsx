"use client";

import { ErrorState } from "@/components/feedback/states";
import { PageHeader } from "@/components/feedback/page-header";
import { useTheme } from "@/components/theme-provider";
import { useWorkspace } from "@/components/workspace-provider";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { useOrganization } from "@/lib/queries";
import { ROLE_LABELS } from "@/lib/rbac";
import { parseThemeMode } from "@/lib/theme";

function formatDate(iso: string) {
  return new Date(iso).toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short", timeZone: "UTC" }) + " UTC";
}

export function GeneralSettings() {
  const { organization, me } = useWorkspace();
  const org = useOrganization(organization?.id ?? null);
  const { mode, setMode } = useTheme();

  return (
    <>
      <PageHeader title="General" description="Organization details and your preferences." />
      <section aria-labelledby="org-heading" className="space-y-3 rounded-lg border bg-surface-1 p-4">
        <h2 id="org-heading" className="text-base font-medium">
          Organization
        </h2>
        {org.isPending ? (
          <div className="space-y-2" aria-busy="true">
            <Skeleton className="h-5 w-48" />
            <Skeleton className="h-5 w-64" />
          </div>
        ) : org.isError ? (
          <ErrorState error={org.error} onRetry={() => void org.refetch()} what="This organization" />
        ) : (
          <dl className="grid gap-3 text-sm sm:grid-cols-2">
            <div>
              <dt className="text-xs text-text-muted">Name</dt>
              <dd className="font-medium">{org.data.name}</dd>
            </div>
            <div>
              <dt className="text-xs text-text-muted">Slug</dt>
              <dd>
                <code className="font-mono">{org.data.slug}</code>
              </dd>
            </div>
            <div>
              <dt className="text-xs text-text-muted">Your role</dt>
              <dd>{ROLE_LABELS[org.data.current_user_role]}</dd>
            </div>
            <div>
              <dt className="text-xs text-text-muted">Created</dt>
              <dd>
                <time dateTime={org.data.created_at}>{formatDate(org.data.created_at)}</time>
              </dd>
            </div>
          </dl>
        )}
        <p className="text-xs text-text-muted">
          Renaming an organization is not part of the Phase 1 API.
        </p>
      </section>

      <section aria-labelledby="prefs-heading" className="space-y-3 rounded-lg border bg-surface-1 p-4">
        <h2 id="prefs-heading" className="text-base font-medium">
          Preferences
        </h2>
        <p className="text-sm text-text-muted">
          Signed in as {me.user.name} ({me.user.email}). Preferences are stored in a cookie in this browser.
        </p>
        <div className="max-w-xs space-y-1.5">
          <Label htmlFor="theme-select">Theme</Label>
          <Select value={mode} onValueChange={(value) => setMode(parseThemeMode(value))}>
            <SelectTrigger id="theme-select" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="system">System</SelectItem>
              <SelectItem value="light">Light</SelectItem>
              <SelectItem value="dark">Dark</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </section>
    </>
  );
}
