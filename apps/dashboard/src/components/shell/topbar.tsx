"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/app/(main)/dashboard/layout.tsx: sticky 48px header with sidebar trigger, search and
// account controls.)

import { MenuIcon } from "lucide-react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Fragment } from "react";

import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import {
  Breadcrumb,
  BreadcrumbItem,
  BreadcrumbLink,
  BreadcrumbList,
  BreadcrumbPage,
  BreadcrumbSeparator,
} from "@/components/ui/breadcrumb";
import { useSidebar } from "@/components/ui/sidebar";
import { cn } from "@/lib/utils";
import { buildBreadcrumbs } from "@/navigation/nav-items";

import { CommandPalette } from "./command-palette";
import { EnvironmentSwitcher } from "./environment-switcher";
import { ProfileMenu } from "./profile-menu";
import { ThemeToggle } from "./theme-toggle";

export function Topbar() {
  const { toggleSidebar, openMobile } = useSidebar();
  return (
    <header className="sticky top-0 z-30 flex h-12 shrink-0 items-center gap-2 border-b bg-background px-3 md:px-4 lg:px-6">
      <Button
        type="button"
        variant="ghost"
        size="icon"
        className="lg:hidden max-md:size-10"
        onClick={toggleSidebar}
        aria-label="Open navigation"
        aria-expanded={openMobile}
      >
        <MenuIcon aria-hidden />
      </Button>
      <Breadcrumbs />
      <div className="ml-auto flex shrink-0 items-center gap-1.5 md:gap-2">
        <CommandPalette />
        <EnvironmentSwitcher />
        <div className="max-md:hidden">
          <ThemeToggle />
        </div>
        <ProfileMenu />
      </div>
    </header>
  );
}

function Breadcrumbs() {
  const pathname = usePathname();
  const { organization, project } = useWorkspace();
  const crumbs = buildBreadcrumbs(pathname, { organization: organization?.name, project: project?.name });

  return (
    <Breadcrumb className="min-w-0 flex-1">
      <BreadcrumbList className="flex-nowrap text-dense">
        {crumbs.map((crumb, index) => {
          const last = index === crumbs.length - 1;
          // Organization and project crumbs (both link to "/") repeat the sidebar's workspace switcher,
          // so they give way first; ancestors shrink before the current page does.
          const hide = last ? "" : crumb.href === "/" ? "max-xl:hidden" : "max-md:hidden";
          return (
            <Fragment key={`${crumb.label}-${index}`}>
              <BreadcrumbItem className={cn("min-w-0", last ? "shrink" : "min-w-[4ch] shrink-[3]", hide)}>
                {last || !crumb.href ? (
                  <BreadcrumbPage className="block max-w-[32ch] truncate" title={crumb.label}>
                    {crumb.label}
                  </BreadcrumbPage>
                ) : (
                  <BreadcrumbLink asChild>
                    <Link href={crumb.href} className="block max-w-[24ch] truncate" title={crumb.label}>
                      {crumb.label}
                    </Link>
                  </BreadcrumbLink>
                )}
              </BreadcrumbItem>
              {!last ? <BreadcrumbSeparator className={hide} /> : null}
            </Fragment>
          );
        })}
      </BreadcrumbList>
    </Breadcrumb>
  );
}
