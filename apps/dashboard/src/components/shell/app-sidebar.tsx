"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/app/(main)/dashboard/_components/sidebar/app-sidebar.tsx and nav-main.tsx: collapsible
// shadcn sidebar with grouped navigation, icon-rail tooltips and active-item detection.)

import { CheckIcon, ChevronsUpDownIcon, PanelLeftCloseIcon, PanelLeftOpenIcon, ShieldIcon } from "lucide-react";
import Link from "next/link";
import { usePathname } from "next/navigation";

import { useWorkspace } from "@/components/workspace-provider";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarGroup,
  SidebarGroupContent,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  useSidebar,
} from "@/components/ui/sidebar";
import { NAV_GROUPS, isNavItemActive, type NavItem } from "@/navigation/nav-items";
import { cn } from "@/lib/utils";

export function AppSidebar() {
  return (
    <Sidebar collapsible="icon">
      <SidebarHeader className="gap-2 border-b border-sidebar-border px-2 py-2">
        <Link
          href="/"
          className="flex h-8 items-center gap-2 rounded-md px-2 font-semibold group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0"
        >
          <ShieldIcon className="size-4 shrink-0 text-primary" aria-hidden strokeWidth={2} />
          <span className="truncate group-data-[collapsible=icon]:sr-only">APIShield</span>
        </Link>
        <WorkspaceSwitcher />
      </SidebarHeader>
      <SidebarContent>
        <nav aria-label="Primary">
          {NAV_GROUPS.map((group) => (
            <SidebarGroup key={group.id} className="py-1">
              <SidebarGroupLabel className="text-2xs text-text-muted">{group.label}</SidebarGroupLabel>
              <SidebarGroupContent>
                <SidebarMenu className="gap-0.5">
                  {group.items.map((item) => (
                    <NavEntry key={item.id} item={item} />
                  ))}
                </SidebarMenu>
              </SidebarGroupContent>
            </SidebarGroup>
          ))}
        </nav>
      </SidebarContent>
      <SidebarFooter className="border-t border-sidebar-border">
        <p className="px-2 text-xs text-text-muted group-data-[collapsible=icon]:hidden">
          Gateway config status arrives in Phase 2.
        </p>
        <CollapseToggle />
      </SidebarFooter>
    </Sidebar>
  );
}

function NavEntry({ item }: { item: NavItem }) {
  const pathname = usePathname();
  const { setOpenMobile, isMobile } = useSidebar();
  const Icon = item.icon;

  if (!item.url) {
    const hint = `Phase ${item.availableInPhase}`;
    return (
      <SidebarMenuItem>
        <SidebarMenuButton
          type="button"
          aria-disabled="true"
          tooltip={`${item.title} (available in ${hint})`}
          className="text-dense cursor-not-allowed text-text-subtle hover:bg-transparent hover:text-text-subtle aria-disabled:pointer-events-auto aria-disabled:opacity-100"
          onClick={(event) => event.preventDefault()}
        >
          <Icon aria-hidden />
          <span className="flex-1 truncate">{item.title}</span>
          <span className="rounded-sm border px-1 text-2xs text-text-muted group-data-[collapsible=icon]:hidden">
            <span className="sr-only">available in </span>
            {hint}
          </span>
        </SidebarMenuButton>
      </SidebarMenuItem>
    );
  }

  const active = isNavItemActive(item, pathname);
  return (
    <SidebarMenuItem>
      <SidebarMenuButton
        asChild
        isActive={active}
        tooltip={item.title}
        className={cn(
          "text-dense relative",
          active && "before:absolute before:inset-y-1 before:left-0 before:w-0.5 before:rounded-full before:bg-primary",
        )}
      >
        <Link
          href={item.url}
          aria-current={active ? "page" : undefined}
          onClick={() => {
            if (isMobile) setOpenMobile(false);
          }}
        >
          <Icon aria-hidden />
          <span>{item.title}</span>
        </Link>
      </SidebarMenuButton>
    </SidebarMenuItem>
  );
}

function CollapseToggle() {
  const { state, toggleSidebar, isMobile } = useSidebar();
  if (isMobile) return null;
  const collapsed = state === "collapsed";
  return (
    <SidebarMenu>
      <SidebarMenuItem>
        <SidebarMenuButton
          type="button"
          onClick={toggleSidebar}
          aria-expanded={!collapsed}
          aria-label={collapsed ? "Expand sidebar" : "Collapse sidebar"}
          tooltip={collapsed ? "Expand sidebar (Ctrl+B)" : undefined}
          className="text-dense text-text-muted"
        >
          {collapsed ? <PanelLeftOpenIcon aria-hidden /> : <PanelLeftCloseIcon aria-hidden />}
          <span>Collapse</span>
        </SidebarMenuButton>
      </SidebarMenuItem>
    </SidebarMenu>
  );
}

/** Organization → project switcher (LAYOUT.md §1.1), fed by /me and the projects endpoint. */
function WorkspaceSwitcher() {
  const { me, organization, project, projects, projectsStatus, projectsHasMore, setOrganization, setProject } =
    useWorkspace();

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <SidebarMenuButton
          size="lg"
          className="h-11 border border-sidebar-border bg-background data-[state=open]:bg-sidebar-accent group-data-[collapsible=icon]:border-0"
          aria-label={`Workspace: ${organization?.name ?? "no organization"}${project ? `, project ${project.name}` : ""}. Change organization or project`}
          tooltip={organization ? `${organization.name}${project ? ` / ${project.name}` : ""}` : undefined}
        >
          <span
            aria-hidden
            className="flex size-6 shrink-0 items-center justify-center rounded-sm bg-surface-3 text-2xs font-semibold uppercase"
          >
            {organization?.name.slice(0, 2) ?? "–"}
          </span>
          <span className="grid min-w-0 flex-1 text-left leading-tight">
            <span className="truncate text-dense font-medium">{organization?.name ?? "No organization"}</span>
            <span className="truncate text-xs text-text-muted">
              {project?.name ?? (projectsStatus === "pending" ? "Loading projects…" : "No project")}
            </span>
          </span>
          <ChevronsUpDownIcon className="ml-auto text-text-muted" aria-hidden />
        </SidebarMenuButton>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" side="bottom" className="w-64">
        <DropdownMenuLabel className="text-2xs text-text-muted">Organizations</DropdownMenuLabel>
        <DropdownMenuGroup>
          {me.memberships.map((m) => (
            <DropdownMenuItem key={m.organization.id} onSelect={() => setOrganization(m.organization.id)}>
              <span className="flex-1 truncate">{m.organization.name}</span>
              {m.organization.id === organization?.id ? (
                <CheckIcon aria-label="Selected" className="text-primary" />
              ) : null}
            </DropdownMenuItem>
          ))}
        </DropdownMenuGroup>
        <DropdownMenuSeparator />
        <DropdownMenuLabel className="text-2xs text-text-muted">Projects</DropdownMenuLabel>
        <DropdownMenuGroup>
          {projects.length === 0 ? (
            <DropdownMenuItem disabled>
              {projectsStatus === "pending" ? "Loading…" : projectsStatus === "error" ? "Could not load projects" : "No projects yet"}
            </DropdownMenuItem>
          ) : (
            projects.map((p) => (
              <DropdownMenuItem key={p.id} onSelect={() => setProject(p.id)}>
                <span className="flex-1 truncate">{p.name}</span>
                {p.id === project?.id ? <CheckIcon aria-label="Selected" className="text-primary" /> : null}
              </DropdownMenuItem>
            ))
          )}
          {projectsHasMore ? (
            <DropdownMenuItem disabled className="text-xs">
              Showing the first 100 projects
            </DropdownMenuItem>
          ) : null}
        </DropdownMenuGroup>
        <DropdownMenuSeparator />
        <DropdownMenuItem asChild>
          <Link href="/settings/projects">Manage projects</Link>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
