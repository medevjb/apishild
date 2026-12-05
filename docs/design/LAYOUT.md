# APIShield Layout and Screen Spec (Phase 0 draft)

Companion to `docs/design/DESIGN_SYSTEM.md` (tokens, states, accessibility rules) and `docs/design/tokens.css`. Wireframe notes describe structure and behaviour only. Every number, name and status shown in the real app comes from the API (PRD §5, §8). Placeholders below such as `orders-api` are illustrative labels, not product data.

---

## 1. App shell

```
┌────────────┬──────────────────────────────────────────────────────────────┐
│ ◆ APIShield│ ☰  Acme / Payments / Routes        [⌘K Search…]  [● staging ▾] (JB)│ ← topbar 48px, sticky
│ [Org ▾]    ├──────────────────────────────────────────────────────────────┤
│            │ Routes                                    [Validate] [+ Route] │ ← page header
│ Overview   │ ┌ filters ───────────────────────────────────────────────┐   │
│ Services   │ │ Search…  Method ▾  Service ▾  Policy ▾      Clear       │   │
│ Routes   ◀ │ └────────────────────────────────────────────────────────┘   │
│ Consumers  │ ┌ table ─────────────────────────────────────────────────┐   │
│ Policies   │ │ ...                                                    │   │
│ ─ Observe  │ └────────────────────────────────────────────────────────┘   │
│ Requests   │                                                              │
│ Analytics  │                                                              │
│ Gateway    │                                                              │
│ ─ Manage   │                                                              │
│ Configs    │                                                              │
│ Audit      │                                                              │
│ Settings   │                                                              │
│ ────────── │                                                              │
│ Config: v42│                                                              │
│ ● In sync  │                                                              │
│ [«]        │                                                              │
└────────────┴──────────────────────────────────────────────────────────────┘
   232px
```

### 1.1 Sidebar

| Property | Spec |
|---|---|
| Width | 232 px expanded (`--sidebar-width`), 56 px collapsed icon rail (`--sidebar-width-collapsed`) |
| Surface | `sidebar` token (`surface-2` light / `surface-1` dark), right border `sidebar-border` |
| Header | Product mark + wordmark (original, text-based in Phase 1), then organisation/project switcher (combobox listing orgs → projects the user belongs to) |
| Groups | **Build:** Overview, Services, Routes, Consumers, Policies · **Observe:** Requests, Analytics, Gateway nodes · **Manage:** Configurations, Audit, Settings. Group labels `text-2xs text-muted`. AI Diagnostics is added under Observe only when that module ships (V3). |
| Item | 32 px tall, 16 px Lucide icon + label `text-dense`, `rounded-md` (4 px), hover `sidebar-accent`. Active: `sidebar-accent` bg, `foreground` text, 2 px `primary` inset bar on the left, `aria-current="page"`. |
| Footer | Environment config status for the current environment: "Config v42 · In sync" (or "Pending apply", "Drifted", "Apply failed") as a `StatusDot` linking to Configurations. Collapse toggle button `aria-label="Collapse sidebar"`, `aria-expanded`. |
| Collapse | Toggle button or `⌘B` / `Ctrl+B`. Collapsed rail shows icons with tooltips (label on hover and focus) and keeps `aria-label`s. State persisted per user in a cookie so SSR renders the right width. Width transition `--duration-base`; instant under reduced motion. |
| Landmarks | `<nav aria-label="Primary">`; skip link "Skip to main content" is the first focusable element of the page. |

### 1.2 Topbar (sticky, 48 px)

Left to right:
1. **Mobile/tablet menu button** (`☰`, visible < 1024 px), opens the nav as a left sheet.
2. **Breadcrumbs** (see 1.3).
3. Flexible space.
4. **Command search trigger:** a 240 px input-styled button "Search or jump to…" with a `⌘K` hint (`Ctrl K` on non-Mac). It collapses to an icon button below 1024 px.
5. **Environment switcher** (see 1.5).
6. **Help menu** (docs, keyboard shortcuts `?`).
7. **Profile menu:** avatar initials + name in the menu; contents: signed in as, role in current org, theme (System / Light / Dark), Sign out.

Surface `background` with a bottom `border`; gains `shadow-xs` once content scrolls under it. `<header role="banner">`.

### 1.3 Breadcrumb rules

- Pattern: `Organisation / Project / Section [/ Resource [/ Sub-view]]`, for example `Acme / Payments / Routes / GET /v1/orders`. The environment is **not** a crumb; it lives in the switcher (it is a mode, not a place).
- Every crumb except the last is a link; the last is `aria-current="page"` text.
- Resource crumbs use the resource's human name; when the name is an identifier (route path, key prefix) render it in `font-mono`.
- Truncation: on < 1280 px collapse middle crumbs into a `…` menu button; keep the first and last two. Max 32 characters per crumb with middle-ellipsis and full text in a tooltip.
- `<nav aria-label="Breadcrumb"><ol>…</ol></nav>`.

### 1.4 Command palette (`⌘K` / `Ctrl+K`, also `/` when focus is not in a field)

- shadcn `Command` (cmdk) in a dialog, 640 px wide, `rounded-xl`, `shadow-overlay`, top-aligned at 15 vh.
- Sections: **Navigate** (all pages), **Resources** (services, routes, consumers by name, scoped to current environment and searched via API with debounce 200 ms), **Actions** (Create route, Create service, Create consumer, Validate config, Switch environment, Toggle theme), **Recent**.
- Actions respect RBAC: actions the user's role can't perform are hidden (server enforces regardless).
- Keyboard: arrows to move, Enter to run, Esc to close; results announce count via `aria-live="polite"`. Destructive actions are never runnable straight from the palette; they open the normal confirmation flow.

### 1.5 Environment switcher (current environment is always visible)

- Shape: a select button in the topbar showing a **coloured dot + environment name + type label**, for example `● staging`. Dots: `info` blue for dev, `warning` amber for staging, and `danger` red for any environment flagged "production-like" by the owner. The name text is always present, so the dot is never the only cue.
- Menu: environments of the current project, each with name, type, and its config status (`Applied v42`, `Pending`, `Failed`). Footer link "Manage environments" → Settings.
- Switching is a navigation: the URL contains the environment ID (`/p/{project}/e/{env}/routes`), so links are shareable and the back button works. Unsaved form changes trigger a "Discard changes?" confirmation before switching.
- Always visible:
  - in the topbar at every width (on 390 px it shrinks to dot + short name, at least 40 px tall);
  - in the sidebar footer config status line;
  - in every create/edit sheet header ("Create route in **staging**");
  - in every confirmation dialog that changes gateway state ("Publish v43 to **staging**?").
- Production-like environments additionally show a thin 2 px `danger` top border on the topbar and require typed confirmation for publish/rollback.

### 1.6 Content area

- Max content width: none for tables (fluid), 960 px for forms and settings, 1200 px for the Overview grid at ≥ 1440 px (centred).
- Page header: `<h1>` title `text-xl`, optional one-line description `text-muted`, primary action right-aligned (max one primary, others secondary/ghost or in a "⋯" menu).
- Page gutters: 24 px (≥ 1024), 16 px (768–1023), 12 px (< 768).
- Toast region: bottom-right, `aria-live` handled by the toast component (Sonner via shadcn).

---

## 2. Responsive behaviour

| Width | Nav | Topbar | Content |
|---|---|---|---|
| **1440** | Sidebar expanded 232 px | Full: breadcrumbs, 240 px search, env switcher with type label, profile | Tables show all default columns; drawers 560 px overlay on the right without hiding filters; Overview 4-column KPI row, 2-column panels |
| **1280** | Sidebar expanded (user may collapse) | Full; breadcrumbs may collapse middle crumbs | Same as 1440; drawers 520 px; lower-priority table columns move behind "Columns" menu |
| **768** (tablet) | Sidebar hidden; `☰` opens a left sheet (280 px) with the same nav, focus-trapped. Optionally the 56 px rail in landscape ≥ 1024 | Search becomes an icon; breadcrumbs show only the current section and resource; env switcher shows dot + name | Gutters 16 px; KPI row 2×2; tables keep 4–5 key columns, others in row detail; drawers become full-height sheets at 100% width minus 48 px |
| **390** (mobile) | `☰` sheet, full width | `☰`, page title (instead of breadcrumbs), env switcher (dot + short name), profile. Search via icon | Gutters 12 px; tables become stacked row cards; drawers become full-screen sheets with a "Back" button; forms single column; touch targets 40 px; sticky bottom action bar for primary form actions |

Breakpoints (Tailwind defaults): `md` 768, `lg` 1024, `xl` 1280, `2xl` 1536. "Desktop-first" means design at 1440/1280 first, then verify 768 and 390 for every screen with Playwright screenshots (PRD §8).

---

## 3. Page templates

### T1. Resource list (list + filters + table + create sheet)

```
H1 Services                                      [+ Create service]
[Search by name or host…] [Protocol ▾] [Health ▾] [Clear]   ⟳ Updated 10s ago
┌──────────────────────────────────────────────────────────────────────┐
│ Name ▲        Protocol  Targets   Health        Routes  Updated   ⋯  │
│ orders-api    HTTP/1.1  3 (w 60/30/10) ● Healthy  4      3 min ago ⋯ │
└──────────────────────────────────────────────────────────────────────┘
‹ Prev  Next ›   Rows: 50 ▾
```
- Filters live in the URL query string (shareable, back-button safe), debounced 250 ms for text.
- Create/edit uses a right **sheet** (560 px) for simple resources (≤ ~8 fields). The sheet header names the environment. Footer: [Cancel] [Create]. Server 422 errors map to fields.
- Row click opens the detail page (or a drawer for read-mostly resources such as log entries).
- States: skeleton rows (8), empty (first-run CTA), filtered-empty, error panel with request ID, permission-limited (read-only Viewer sees no create button and a hint).

### T2. Resource detail with drawers

```
Services / orders-api                                  [Edit] [⋯]
● Healthy · HTTP/1.1 · Created 2026-…  (header summary row)
[Overview] [Targets] [Routes] [Activity]      ← tabs (URL-synced)
┌ Targets ─────────────────────────────┐ ┌ Linked routes ──────────┐
│ host:port   weight  health  last chk │ │ GET /v1/orders  P100    │
└──────────────────────────────────────┘ └─────────────────────────┘
```
- Tabs are links (`?tab=targets`) and keyboard-accessible (Radix Tabs).
- Clicking a nested item (a target, a linked route, a log entry) opens an **inspection drawer** from the right, keeping the page and its scroll position; the drawer URL is deep-linkable (`?inspect=…`).
- Danger zone at the bottom of Settings tab: delete with typed confirmation.

### T3. Full-page editor (complex configuration)

```
Routes / New route                         staging ● Draft (unsaved)
┌ form (max 720px) ───────────────────┐ ┌ preview (sticky) ─────────────┐
│ Match: Host, Path (mono), Methods   │ │ Effective match summary        │
│ Priority, Strip/rewrite prefix      │ │ Collision check: ✓ No conflicts │
│ Upstream service + weights          │ │ Generated config (read-only,   │
│ Policies (ordered, precedence)      │ │ mono, collapsed)               │
└─────────────────────────────────────┘ └───────────────────────────────┘
[Cancel]                          [Save draft] [Validate] [Save & validate]   ← sticky footer
```
- Used for: route editor, policy editors (rate limit, JWT, IP, CORS), OpenAPI import preview, config diff/publish.
- Two columns at ≥ 1280 (form + live preview/validation panel), single column with preview below at < 1280.
- Server-side validation runs on demand ("Validate") and before save; results listed in the preview panel with links that focus the offending field.
- Leaving with unsaved changes → confirmation. Optimistic concurrency: if the server returns 409, show "This route was changed by someone else" with [Review changes]; there is no blind overwrite.

---

## 4. Screen wireframe notes (PRD §8 inventory)

**Login.** Centred 400 px panel on `background`: product wordmark, `<h1>Sign in</h1>`, email + password fields with labels, visible inline errors and an error summary for failed auth (generic "Email or password is incorrect"), "Sign in" primary full width, pending state. Demo instructions in a separate, clearly labelled panel below ("Local demo accounts are listed in README → Demo"), never pre-filled. Theme follows system. No marketing content.

**Overview.** Health header strip: environment name + gateway status ("2 of 2 nodes healthy · Config v42 applied 12 min ago" or a `StatusBanner` when drifted/failed). KPI row (4): Requests, Error rate, p95 latency, Active services, each with value, unit, comparison to previous period only if data exists, and "No traffic" empty state. Below: requests/errors time series (stacked 2xx/4xx/5xx using status tokens) with the page time filter; right column: open incidents list and recent deployments (version, actor, status, time). Every panel links to its detailed page.

**Services.** T1 list: name, protocol, targets count with weights, aggregated health, linked routes count, updated. Create/edit sheet: name, protocol, timeouts, targets repeater (host, port, weight) with destination-allowlist validation errors shown inline (SSRF rules from PRD §10). Detail (T2): targets table with per-target health and last check, linked routes, activity.

**Routes.** T1 list with fixed-width method badges, host + path (mono), service, priority (tabular), policy status (icons + count, "No policies" neutral). Filters: method, service, policy, host. Editor (T3) with match preview, deterministic collision check results, policy order, and validation.

**Consumers / API keys.** Consumers list (name, key count, auth type, last used). Consumer detail: keys table (prefix in mono, created, expires, last used, status). **Create key:** sheet with name + expiry, then a one-time reveal dialog: full key in mono with Copy button, warning text "This is the only time the key is shown", checkbox "I have stored this key" required before Close; the dialog cannot be dismissed by clicking outside. Rotate and revoke open confirmation dialogs naming the key prefix and consequence; rotate optionally sets an overlap window.

**Policies.** List grouped by type (Rate limit, JWT, IP, CORS) with attached-route counts. Each type has a full-page editor (T3): rate-limit form (requests per window, key scope: consumer / trusted client IP, burst semantics explained inline, 429 + Retry-After preview); JWT (issuer, audiences, algorithms allowlist, JWKS URL with allowlist validation, clock skew); IP (ordered CIDR allow/deny list with precedence explanation); CORS (origins, methods, headers, credentials, with "CORS is not authentication" note). Attach/detach from a route opens a picker; a precedence panel shows the effective evaluation order.

**Request inspector.** Compact table: time, method, host+path (mono), status (coloured text + code), duration (ms, right-aligned), bytes, route, consumer, request ID (mono, truncated). Filter bar: time range, status class, method, route, consumer, free-text path, request ID. Live tail toggle (pausable, off by default, auto-pauses when scrolled). Row → **detail drawer**: summary (status, duration, timestamps), correlation ID with Copy, route and upstream target, safe request/response headers (redacted values shown as `[redacted]` with an explanation tooltip), policy decisions, error class. No bodies by default (PRD FR-11).

**Analytics.** Page time filter; KPI strip; charts: requests by status class, latency percentiles p50/p95/p99 (only when sample count is sufficient), top routes table (requests, error rate, p95), error classes breakdown. Every chart: "View as table" toggle, units, no-data state.

**Gateway nodes.** Table: node name, status (Healthy/Degraded/Down/Stale/Unknown), Envoy version, desired vs applied config version (mismatch highlighted as "Drifted" with warning icon), last heartbeat (relative + absolute). Drawer: apply history, last error message, heartbeat timeline.

**Configurations.** Version history list: version, state (Draft/Validating/Valid/Invalid/Publishing/Applied/Failed/Superseded), digest (mono, truncated, copy), author, created, applied at. Actions per state: Validate, Publish, Roll back to this version (creates a new version derived from the snapshot, per PRD §3). Compare page (T3): pick two versions → structured diff grouped by resource (routes/services/policies added/changed/removed, with field-level changes), plus a raw diff tab. Publish/rollback shows a stepper progress (Queued → Publishing → Applied/Failed), returning to the 202 job resource; failure shows reason and "Last known good: v41 still serving".

**Audit.** Compact table: time, actor, action, resource (type + name/ID), environment, correlation ID. Filters: actor, action, resource type, time range. Row drawer: redacted before/after JSON in a side-by-side diff (mono), request ID, IP if recorded.

**Workspace settings.** Sub-navigation (left list at ≥ 1024 px, tabs below): General, Members, Projects, Environments, Preferences. Members table with inline role select (Owner/Admin/Editor/Viewer; disabled for self-demotion of the last owner, with reason), invite sheet, remove with confirmation. Environments: list with type and production-like flag, create sheet. Preferences: theme, table density, timezone display (UTC default).

**AI Diagnostics (later, V3).** Placeholder in the plan only, not in nav until built. Layout: incident evidence panel (metrics/log references), run trace (tool calls list, read-only), recommendation with evidence links, and a proposed-change diff requiring explicit human approval and revalidation.

---

## 5. Component inventory (Phase 1+, on shadcn/ui)

Built from shadcn/ui primitives (Radix) with APIShield tokens. "New" means a composed APIShield component.

| Area | Components |
|---|---|
| Shell | `AppShell`, `AppSidebar` (shadcn Sidebar), `Topbar`, `Breadcrumbs`, `EnvironmentSwitcher` (new), `OrgProjectSwitcher` (new), `CommandPalette` (Command + Dialog), `ProfileMenu`, `ThemeToggle`, `SkipLink` |
| Actions | `Button` (variants per DESIGN_SYSTEM §11), `IconButton`, `CopyButton` (new, with "Copied" live announcement), `DropdownMenu`, `ConfirmDialog` (new, incl. typed confirmation), `Tooltip` |
| Forms | `Form` (react-hook-form + Zod), `Input`, `Textarea`, `Select`, `Combobox`, `Checkbox`, `Switch`, `RadioGroup`, `FieldError`, `ErrorSummary` (new), `CidrListInput` (new), `KeyValueEditor` (new, headers), `TargetsRepeater` (new) |
| Data display | `DataTable` (TanStack Table: sorting, column visibility, density, cursor pagination, row selection, mobile card mode), `FilterBar` (new, URL-synced), `StatusBadge`, `StatusDot`, `StatusBanner` (new), `MethodBadge` (new), `MonoId` (new, middle truncation + copy), `RelativeTime` (new, `<time>` + tooltip), `KeyValueList`, `Tabs`, `Badge` |
| Overlays | `Sheet` (create/edit), `Drawer`/inspection `Sheet` (deep-linkable), `Dialog`, `OneTimeSecretDialog` (new), `Popover` |
| Feedback | `Toaster` (Sonner), `Skeleton`, `EmptyState` (new), `ErrorState` (new, shows request ID), `InlineAlert`, `ProgressStepper` (new, publish job) |
| Charts | `ChartPanel` (new: title, unit, range, legend, states, table toggle), `TimeSeriesChart`, `BarBreakdown`, `PercentileChart`, `ChartTable` (accessible alternative), `TimeRangePicker` |
| Config | `DiffView` (new, structured + raw), `CodeBlock` (read-only, mono, copy), `VersionStateBadge` (new), `PolicyPrecedenceList` (new) |

Every component ships with: keyboard behaviour, accessible name rules, loading/disabled/error variants, light/dark verification, and a Vitest/Playwright check where it carries logic.
