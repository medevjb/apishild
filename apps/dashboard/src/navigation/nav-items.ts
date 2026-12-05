// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/navigation/sidebar/sidebar-items.ts: typed navigation groups shared by the sidebar,
// command palette and breadcrumbs.)

import {
  ActivityIcon,
  BarChart3Icon,
  BoxesIcon,
  GitBranchIcon,
  KeyRoundIcon,
  LayoutDashboardIcon,
  type LucideIcon,
  ScrollTextIcon,
  ServerIcon,
  SettingsIcon,
  ShieldCheckIcon,
  WaypointsIcon,
} from "lucide-react";

export interface NavItem {
  id: string;
  title: string;
  icon: LucideIcon;
  /** Present only for pages that exist. */
  url?: string;
  /** Phase in which the backend for this page ships; the item is disabled until then. */
  availableInPhase?: number;
}

export interface NavGroup {
  id: string;
  label: string;
  items: NavItem[];
}

/** PRD §8 / LAYOUT.md §1.1. Items without a backend yet are disabled, never routed to fake pages. */
export const NAV_GROUPS: NavGroup[] = [
  {
    id: "build",
    label: "Build",
    items: [
      { id: "overview", title: "Overview", icon: LayoutDashboardIcon, url: "/" },
      { id: "services", title: "Services", icon: BoxesIcon, availableInPhase: 2 },
      { id: "routes", title: "Routes", icon: WaypointsIcon, availableInPhase: 2 },
      { id: "consumers", title: "Consumers", icon: KeyRoundIcon, availableInPhase: 3 },
      { id: "policies", title: "Policies", icon: ShieldCheckIcon, availableInPhase: 3 },
    ],
  },
  {
    id: "observe",
    label: "Observe",
    items: [
      { id: "requests", title: "Request inspector", icon: ActivityIcon, availableInPhase: 4 },
      { id: "analytics", title: "Analytics", icon: BarChart3Icon, availableInPhase: 4 },
      { id: "gateway-nodes", title: "Gateway nodes", icon: ServerIcon, availableInPhase: 2 },
    ],
  },
  {
    id: "manage",
    label: "Manage",
    items: [
      { id: "configurations", title: "Configurations", icon: GitBranchIcon, availableInPhase: 2 },
      { id: "audit", title: "Audit", icon: ScrollTextIcon, availableInPhase: 4 },
      { id: "settings", title: "Settings", icon: SettingsIcon, url: "/settings" },
    ],
  },
];

export const SETTINGS_SECTIONS = [
  { id: "general", title: "General", url: "/settings" },
  { id: "members", title: "Members", url: "/settings/members" },
  { id: "projects", title: "Projects", url: "/settings/projects" },
  { id: "environments", title: "Environments", url: "/settings/environments" },
] as const;


export function isNavItemActive(item: NavItem, pathname: string): boolean {
  if (!item.url) return false;
  if (item.url === "/") return pathname === "/";
  return pathname === item.url || pathname.startsWith(`${item.url}/`);
}

export interface Crumb {
  label: string;
  href?: string;
}

/**
 * Breadcrumbs per LAYOUT.md §1.3: Organisation / Project / Section [/ Sub-view]. Settings is
 * organization-scoped, so the project crumb is omitted there.
 */
export function buildBreadcrumbs(
  pathname: string,
  context: { organization?: string | null; project?: string | null },
): Crumb[] {
  const crumbs: Crumb[] = [];
  if (context.organization) crumbs.push({ label: context.organization, href: "/" });
  if (pathname.startsWith("/settings")) {
    const section = SETTINGS_SECTIONS.find((s) => s.url !== "/settings" && pathname.startsWith(s.url));
    crumbs.push({ label: "Settings", href: section ? "/settings" : undefined });
    if (section) crumbs.push({ label: section.title });
    return crumbs;
  }
  if (context.project) crumbs.push({ label: context.project, href: "/" });
  const item = NAV_GROUPS.flatMap((g) => g.items).find((i) => isNavItemActive(i, pathname));
  crumbs.push({ label: item?.title ?? "Not found" });
  // The last crumb is the current page.
  crumbs[crumbs.length - 1] = { label: crumbs[crumbs.length - 1].label };
  return crumbs;
}
