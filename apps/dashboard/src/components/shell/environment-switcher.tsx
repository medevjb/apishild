"use client";

import { CheckIcon, ChevronDownIcon } from "lucide-react";
import Link from "next/link";

import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";

/**
 * Current environment, always visible (LAYOUT.md §1.5). The contract has no environment type or
 * production-like flag yet, so the dot is neutral; the name text is the cue.
 */
export function EnvironmentSwitcher() {
  const { project, environment, environments, environmentsStatus, environmentsHasMore, setEnvironment } =
    useWorkspace();

  const label =
    environment?.name ??
    (environmentsStatus === "pending" ? "Loading…" : project ? "No environment" : "No project");

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button
          type="button"
          variant="outline"
          className="h-8 max-w-44 gap-2 px-2.5 max-md:h-10 max-md:max-w-32"
          aria-label={`Environment: ${label}. Change environment`}
          disabled={!project}
        >
          <span aria-hidden className="size-2 shrink-0 rounded-full bg-text-muted" />
          <span className="truncate text-dense">{label}</span>
          <ChevronDownIcon className="text-text-muted" aria-hidden />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-60">
        <DropdownMenuLabel className="text-2xs text-text-muted">
          Environments{project ? ` in ${project.name}` : ""}
        </DropdownMenuLabel>
        {environments.length === 0 ? (
          <DropdownMenuItem disabled>
            {environmentsStatus === "error" ? "Could not load environments" : "No environments yet"}
          </DropdownMenuItem>
        ) : (
          environments.map((env) => (
            <DropdownMenuItem key={env.id} onSelect={() => setEnvironment(env.id)}>
              <span className="flex-1 truncate">{env.name}</span>
              <code className="font-mono text-xs text-text-muted">{env.slug}</code>
              {env.id === environment?.id ? <CheckIcon aria-label="Selected" className="text-primary" /> : null}
            </DropdownMenuItem>
          ))
        )}
        {environmentsHasMore ? (
          <DropdownMenuItem disabled className="text-xs">
            Showing the first 100 environments
          </DropdownMenuItem>
        ) : null}
        <DropdownMenuSeparator />
        <DropdownMenuItem asChild>
          <Link href="/settings/environments">Manage environments</Link>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
