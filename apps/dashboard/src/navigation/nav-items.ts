// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/navigation/sidebar/sidebar-items.ts: typed navigation groups shared by the sidebar,
// command palette and breadcrumbs.)

import {
  ActivityIcon,
  BarChart3Icon,
  BoxesIcon,
  FingerprintIcon,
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
      { id: "services", title: "Services", icon: BoxesIcon, url: "/services" },
      { id: "routes", title: "Routes", icon: WaypointsIcon, url: "/routes" },
      { id: "consumers", title: "Consumers", icon: KeyRoundIcon, url: "/consumers" },
      { id: "policies", title: "Policies", icon: ShieldCheckIcon, url: "/policies" },
      { id: "jwt-issuers", title: "JWT issuers", icon: FingerprintIcon, url: "/jwt-issuers" },
    ],
  },
  {
    id: "observe",
    label: "Observe",
    items: [
      { id: "requests", title: "Request inspector", icon: ActivityIcon, url: "/requests" },
      { id: "analytics", title: "Analytics", icon: BarChart3Icon, url: "/analytics" },
      { id: "gateway-nodes", title: "Gateway nodes", icon: ServerIcon, url: "/gateway-nodes" },
    ],
  },
  {
    id: "manage",
    label: "Manage",
    items: [
      { id: "configurations", title: "Configurations", icon: GitBranchIcon, url: "/configurations" },
      { id: "audit", title: "Audit", icon: ScrollTextIcon, url: "/audit" },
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


/** Labels for detail sub-views (the resource name is shown in the page heading). */
const SUB_VIEW_LABELS: Record<string, (rest: string) => string> = {
  routes: (rest) => (rest === "new" ? "New route" : rest === "import" ? "Import OpenAPI" : "Edit route"),
  configurations: () => "Version",
  consumers: () => "Consumer",
  policies: (rest) => (rest === "new" ? "New policy" : "Edit policy"),
  "jwt-issuers": (rest) => (rest === "new" ? "New issuer" : "Edit issuer"),
};

/** Pages scoped to the organization rather than the selected project (no project crumb). */
const ORGANIZATION_SCOPED = ["/audit"];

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
  // The audit log is organization-scoped like settings, so it has no project crumb either.
  if (context.project && !ORGANIZATION_SCOPED.some((url) => pathname.startsWith(url))) crumbs.push({ label: context.project, href: "/" });
  const item = NAV_GROUPS.flatMap((g) => g.items).find((i) => isNavItemActive(i, pathname));
  crumbs.push({ label: item?.title ?? "Not found", href: item?.url });
  const sub = item?.url ? pathname.slice(item.url.length) : "";
  if (item?.url && item.url !== "/" && sub.length > 1) {
    crumbs.push({ label: SUB_VIEW_LABELS[item.id]?.(sub.slice(1)) ?? "Details" });
  }
  // The last crumb is the current page.
  crumbs[crumbs.length - 1] = { label: crumbs[crumbs.length - 1].label };
  return crumbs;
}
