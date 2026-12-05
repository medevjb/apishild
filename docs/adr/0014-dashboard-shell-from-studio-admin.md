# ADR-0014: Dashboard shell based on Studio Admin (MIT)

- Status: Accepted (owner supplied the reference on 2026-12-05; adoption happens in Phase 1)
- Date: 2026-12-05

## Context
The PRD asks the design agent to use an owner-supplied dashboard component reference as the preferred starting point, after checking its license and dependencies. The owner supplied https://studio-admin.arhamkhnz.com/dashboard/default.

Verified on 2026-12-05 (GitHub API and the live demo):
- Source: github.com/arhamkhnz/next-shadcn-admin-dashboard ("Studio Admin"). **License: MIT.** Active (last push 2026-12-04), not archived.
- Stack: Next.js 16.5.0, React 19.3, Tailwind CSS 4, shadcn/ui on Radix and Base UI, TanStack Table 9, Recharts 3, zod 4, react-hook-form, next-themes, cmdk, sonner, geist. This matches our pins (docs/VERSIONS.md).
- The demo pages are business/CRM/finance dashboards filled with sample numbers.

## Decision
- Use Studio Admin as the **structural starting point for the app shell**: collapsible sidebar, sticky topbar, command palette, theme switching, layout and the table/data-table patterns.
- Bring code in **selectively** during Phase 1, file by file, into `apps/dashboard`. Do not fork the whole template. Keep the MIT copyright notice in `apps/dashboard/THIRD_PARTY_NOTICES.md` and in a header comment on each adapted file.
- **Our design system wins.** Colors, type, density, radius and status semantics come from docs/design (restrained teal accent, compact tables, no glow/gradient KPI cards). Its theme presets are not adopted.
- **None of its demo content is kept.** No sample revenue/customer numbers, no demo pages (CRM, finance, calendar, kanban, mail). Every screen is wired to the real API, as the PRD requires.
- Dependencies are added only when an adapted component needs them. Not adopted: FullCalendar, dnd-kit, d3-geo/topojson, embla-carousel, shiki, simple-icons, zustand (until a real need appears), and Biome/husky (we keep ESLint, per the PRD toolchain).

## Consequences
- Phase 1 shell work starts from proven, accessible shadcn/ui patterns instead of from scratch.
- License compliance is a tracked task: THIRD_PARTY_NOTICES.md must exist before the first adapted file is committed.
- Upstream changes to the template are not pulled automatically; adapted code is ours to maintain.

## Alternatives considered
- Fork the whole template: fastest start, but it brings dozens of unused dependencies and fake-data pages the PRD forbids.
- Original shell from scratch: no license obligations, but slower, and it ignores the owner's stated preference.
