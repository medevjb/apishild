# APIShield Design System (Phase 0 draft)

Status: draft for owner review · Owner: frontend & design agent · Applies to `apps/dashboard` (Next.js 16.5, Tailwind CSS 4.3, shadcn/ui from Phase 1)

Related files:
- `docs/design/tokens.css`: paste-ready CSS variables plus the Tailwind v4 `@theme inline` mapping
- `docs/design/LAYOUT.md`: app shell, responsive rules, page templates, screen wireframes, component inventory
- `docs/design/preview.html`: self-contained static token preview (sample content only)
- `docs/design/contrast-check.mjs`: the token table and the script that computes every contrast and colour-vision number in this document

This is an original design system. No owner-supplied dashboard component URL was provided, and no proprietary product's interface was copied. Mobbin reference research was attempted and refused (see [References consulted](#references-consulted)).

---

## 1. Principles

1. **Operational truth first.** The UI is a window onto real gateway state. Never show a number, status or chart that the backend did not produce. Empty, stale and unknown are first-class states, distinct from healthy.
2. **Quiet by default, loud only when it matters.** The interface is neutral greys. The single teal accent marks interactive emphasis (primary action, focus, selection). Amber and red appear only when something needs attention, so they keep their meaning.
3. **Dense but legible.** Engineers scan tables of routes, keys and logs. Default to compact rows, tabular numerals and monospace identifiers, but keep 13 px as the smallest running text and 4.5:1 contrast everywhere.
4. **Status never relies on colour alone.** Every status is an icon plus a text label plus a colour. Method badges are always the literal method text.
5. **Reversible, confirmed, explained.** Destructive or production-affecting actions show what will change, need explicit confirmation, and report their outcome in a toast or inline. Configuration changes go through draft, validate, then publish.
6. **Precision over decoration.** 1 px borders, small radii, no gradients or glows, no oversized rounded cards, no illustrations in working screens. Elevation only for things that float (menus, drawers, dialogs).
7. **Inspect in place, configure on a page.** Drawers for reading details (a log entry, a key). Full pages for complex editing (route editor, policy editor, config diff).
8. **Accessible to WCAG 2.2 AA** as a baseline, not an afterthought: keyboard paths, visible focus, accessible names, reduced motion, 24 px minimum targets (2.5.8).

---

## 2. Colour

### 2.1 Model

- Tokens are **semantic** (what a colour means), never raw palette names in components. Components use `bg-surface-1`, `text-text-muted`, `border-border`, `text-danger`, not `bg-gray-50`.
- Design input is sRGB hex; `tokens.css` stores the converted `oklch()` value with the hex in a comment. Hex is authoritative for the contrast numbers below.
- Light theme on `:root`; dark theme on `html.dark`. Default follows `prefers-color-scheme` until the user picks one; persist the choice in a cookie (not localStorage) so the server can render the right class and avoid a flash.
- **shadcn naming note:** in shadcn/ui, `accent` means the neutral hover/selected surface, *not* the brand colour. The brand/operational accent is `primary`. We keep that convention so shadcn components work unchanged.

### 2.2 Surface ladder

| Token | Role |
|---|---|
| `background` | App canvas behind everything |
| `surface-1` | Primary content plane: tables, panels, cards, popovers, drawers (white in light) |
| `surface-2` | Recessed areas: sidebar (light), table header, code blocks, filter bar |
| `surface-3` | Hover/selected row, active nav item, pressed state |
| `border` | Default 1 px divider and container border (decorative, see 2.5) |
| `border-strong` | Emphasised dividers, dark-mode popover outline |
| `input` | Form control boundary; meets 3:1 against every surface (WCAG 1.4.11) |
| `ring` | Focus indicator; meets 3:1 against every surface |

In dark mode the ladder goes lighter as it rises (`#0B0D10` → `#111419` → `#171B21` → `#1F242B`), so depth reads without shadows.

### 2.3 Text

| Token | Use |
|---|---|
| `foreground` | Primary text, headings, table cell values |
| `text-muted` | Secondary text, labels, column headers, help text (≥ 5.5:1 everywhere) |
| `text-subtle` | Tertiary metadata such as timestamps and counts; still ≥ 4.5:1 on every surface, so it is **not** a "disabled grey" |
| `primary-text` | Links and teal text on neutral surfaces |

Disabled controls are exempt from contrast rules under WCAG 1.4.3, but we still keep their text at `text-subtle` and add `opacity`-free styling (muted background, `cursor: not-allowed`, `aria-disabled`), so disabled text stays readable.

### 2.4 Status colours

| Token | Meaning | Paired icon (Lucide) | Example labels |
|---|---|---|---|
| `success` | Healthy, applied, active, 2xx | `CircleCheck` | Healthy · Applied · Active |
| `warning` | Degraded, stale, expiring, pending action, 4xx client errors in aggregates | `TriangleAlert` | Degraded · Stale · Expires in 3 d |
| `danger` | Failed, down, revoked, 5xx, destructive | `CircleX` / `OctagonX` | Failed · Down · Revoked |
| `info` | In progress, neutral notice, publishing | `Info` / `LoaderCircle` | Publishing · Validating |
| neutral (`text-muted`) | Unknown, draft, disabled, no data | `CircleDashed` / `CircleMinus` | Unknown · Draft · No data |

Each status has `-subtle` (tinted background), the base (text/icon on neutral or subtle surfaces), and `-foreground` (text on a solid fill). Solid fills are reserved for toasts and the destructive button; badges use the subtle background.

### 2.5 Token values

#### Light theme tokens

| Token | Hex | OKLCH |
|---|---|---|
| `--background` | `#F8F9FA` | `oklch(98.2% 0.002 0)` |
| `--foreground` | `#0E1116` | `oklch(17.7% 0.011 260.6)` |
| `--surface-1` | `#FFFFFF` | `oklch(100.0% 0.000 0)` |
| `--surface-2` | `#F1F3F5` | `oklch(96.3% 0.003 247.9)` |
| `--surface-3` | `#E8EBEF` | `oklch(93.9% 0.006 255.5)` |
| `--text-muted` | `#545D69` | `oklch(47.5% 0.022 255.6)` |
| `--text-subtle` | `#5F6874` | `oklch(51.4% 0.022 255.6)` |
| `--border` | `#E1E4E8` | `oklch(91.8% 0.006 255.5)` |
| `--border-strong` | `#C6CBD2` | `oklch(84.0% 0.011 256.7)` |
| `--input` | `#737B86` | `oklch(58.0% 0.019 256.3)` |
| `--ring` | `#0E7369` | `oklch(50.1% 0.085 184.1)` |
| `--primary` | `#0E7369` | `oklch(50.1% 0.085 184.1)` |
| `--primary-foreground` | `#FFFFFF` | `oklch(100.0% 0.000 0)` |
| `--primary-hover` | `#0B5F57` | `oklch(43.8% 0.074 184.6)` |
| `--primary-subtle` | `#E6F4F2` | `oklch(95.6% 0.015 186.7)` |
| `--primary-text` | `#0B655D` | `oklch(45.7% 0.078 185.2)` |
| `--secondary` | `#EDEFF2` | `oklch(95.1% 0.005 258.3)` |
| `--secondary-foreground` | `#1A1F27` | `oklch(23.8% 0.017 259.8)` |
| `--accent` | `#ECEFF2` | `oklch(95.1% 0.005 247.9)` |
| `--accent-foreground` | `#0E1116` | `oklch(17.7% 0.011 260.6)` |
| `--muted` | `#F1F3F5` | `oklch(96.3% 0.003 247.9)` |
| `--muted-foreground` | `#545D69` | `oklch(47.5% 0.022 255.6)` |
| `--success` | `#157A3B` | `oklch(51.0% 0.131 150.3)` |
| `--success-foreground` | `#FFFFFF` | `oklch(100.0% 0.000 0)` |
| `--success-subtle` | `#E8F6EC` | `oklch(96.0% 0.020 154.9)` |
| `--warning` | `#A34E0A` | `oklch(52.2% 0.132 50.8)` |
| `--warning-foreground` | `#FFFFFF` | `oklch(100.0% 0.000 0)` |
| `--warning-subtle` | `#FDF3E2` | `oklch(96.7% 0.025 81.1)` |
| `--danger` | `#C0262D` | `oklch(52.7% 0.189 24.7)` |
| `--danger-foreground` | `#FFFFFF` | `oklch(100.0% 0.000 0)` |
| `--danger-subtle` | `#FCECEC` | `oklch(95.6% 0.017 17.5)` |
| `--info` | `#2457C5` | `oklch(49.1% 0.181 262.8)` |
| `--info-foreground` | `#FFFFFF` | `oklch(100.0% 0.000 0)` |
| `--info-subtle` | `#EAF0FC` | `oklch(95.4% 0.017 264.5)` |
| `--method-get` | `#2457C5` | `oklch(49.1% 0.181 262.8)` |
| `--method-post` | `#157A3B` | `oklch(51.0% 0.131 150.3)` |
| `--method-put` | `#A34E0A` | `oklch(52.2% 0.132 50.8)` |
| `--method-patch` | `#6E42C1` | `oklch(50.0% 0.188 294.5)` |
| `--method-patch-subtle` | `#F2EEFB` | `oklch(95.6% 0.018 300.1)` |
| `--method-delete` | `#C0262D` | `oklch(52.7% 0.189 24.7)` |
| `--method-other` | `#545D69` | `oklch(47.5% 0.022 255.6)` |
| `--chart-1` | `#0F8A7E` | `oklch(57.1% 0.098 184.0)` |
| `--chart-2` | `#3456C8` | `oklch(49.7% 0.182 266.9)` |
| `--chart-3` | `#C4740E` | `oklch(63.3% 0.140 63.3)` |
| `--chart-4` | `#A0449E` | `oklch(54.1% 0.165 328.4)` |
| `--chart-5` | `#374151` | `oklch(37.3% 0.031 259.7)` |
| `--seq-1` | `#D3EEEA` | `oklch(92.8% 0.029 185.9)` |
| `--seq-2` | `#93D3CA` | `oklch(82.1% 0.066 185.1)` |
| `--seq-3` | `#4FB0A4` | `oklch(69.6% 0.093 184.4)` |
| `--seq-4` | `#16857A` | `oklch(55.7% 0.094 184.4)` |
| `--seq-5` | `#0B524B` | `oklch(39.6% 0.066 184.6)` |

#### Dark theme tokens

| Token | Hex | OKLCH |
|---|---|---|
| `--background` | `#0B0D10` | `oklch(15.8% 0.007 258.4)` |
| `--foreground` | `#E7E9EC` | `oklch(93.3% 0.005 258.3)` |
| `--surface-1` | `#111419` | `oklch(19.0% 0.011 260.7)` |
| `--surface-2` | `#171B21` | `oklch(22.1% 0.013 258.4)` |
| `--surface-3` | `#1F242B` | `oklch(25.8% 0.015 256.8)` |
| `--text-muted` | `#9BA3AE` | `oklch(71.3% 0.018 256.3)` |
| `--text-subtle` | `#8A929D` | `oklch(65.7% 0.019 256.3)` |
| `--border` | `#262B33` | `oklch(28.8% 0.016 259.8)` |
| `--border-strong` | `#363D47` | `oklch(35.8% 0.020 257.3)` |
| `--input` | `#6B7480` | `oklch(55.6% 0.022 255.6)` |
| `--ring` | `#3CC9B6` | `oklch(75.7% 0.121 182.0)` |
| `--primary` | `#3CC9B6` | `oklch(75.7% 0.121 182.0)` |
| `--primary-foreground` | `#04211D` | `oklch(22.5% 0.036 182.4)` |
| `--primary-hover` | `#5DD6C5` | `oklch(80.3% 0.111 182.8)` |
| `--primary-subtle` | `#0F2A27` | `oklch(26.3% 0.033 185.8)` |
| `--primary-text` | `#5ED3C2` | `oklch(79.5% 0.109 182.5)` |
| `--secondary` | `#1F242B` | `oklch(25.8% 0.015 256.8)` |
| `--secondary-foreground` | `#E7E9EC` | `oklch(93.3% 0.005 258.3)` |
| `--accent` | `#1F242B` | `oklch(25.8% 0.015 256.8)` |
| `--accent-foreground` | `#E7E9EC` | `oklch(93.3% 0.005 258.3)` |
| `--muted` | `#171B21` | `oklch(22.1% 0.013 258.4)` |
| `--muted-foreground` | `#9BA3AE` | `oklch(71.3% 0.018 256.3)` |
| `--success` | `#4CC97A` | `oklch(74.7% 0.159 152.5)` |
| `--success-foreground` | `#04210F` | `oklch(22.0% 0.050 153.1)` |
| `--success-subtle` | `#10261A` | `oklch(24.6% 0.037 158.3)` |
| `--warning` | `#F0B23E` | `oklch(80.2% 0.145 79.1)` |
| `--warning-foreground` | `#2A1A02` | `oklch(23.3% 0.046 75.1)` |
| `--warning-subtle` | `#2B2010` | `oklch(25.2% 0.032 75.8)` |
| `--danger` | `#F2777A` | `oklch(71.3% 0.151 20.2)` |
| `--danger-foreground` | `#2A0608` | `oklch(19.3% 0.060 21.2)` |
| `--danger-subtle` | `#2E1517` | `oklch(23.3% 0.041 15.6)` |
| `--info` | `#6E9EF5` | `oklch(70.3% 0.138 261.6)` |
| `--info-foreground` | `#061433` | `oklch(20.1% 0.065 262.9)` |
| `--info-subtle` | `#121D33` | `oklch(23.3% 0.046 263.1)` |
| `--method-get` | `#6E9EF5` | `oklch(70.3% 0.138 261.6)` |
| `--method-post` | `#4CC97A` | `oklch(74.7% 0.159 152.5)` |
| `--method-put` | `#F0B23E` | `oklch(80.2% 0.145 79.1)` |
| `--method-patch` | `#B596F5` | `oklch(73.8% 0.137 298.0)` |
| `--method-patch-subtle` | `#1E1A2E` | `oklch(23.3% 0.038 292.3)` |
| `--method-delete` | `#F2777A` | `oklch(71.3% 0.151 20.2)` |
| `--method-other` | `#9BA3AE` | `oklch(71.3% 0.018 256.3)` |
| `--chart-1` | `#3CC9B6` | `oklch(75.7% 0.121 182.0)` |
| `--chart-2` | `#5C86F0` | `oklch(64.1% 0.165 265.7)` |
| `--chart-3` | `#E8A23A` | `oklch(76.3% 0.141 72.8)` |
| `--chart-4` | `#D9B8FA` | `oklch(83.3% 0.097 307.2)` |
| `--chart-5` | `#6B7480` | `oklch(55.6% 0.022 255.6)` |
| `--seq-1` | `#12332F` | `oklch(29.5% 0.039 184.7)` |
| `--seq-2` | `#13594F` | `oklch(42.0% 0.069 181.0)` |
| `--seq-3` | `#18867A` | `oklch(56.0% 0.094 183.5)` |
| `--seq-4` | `#3CC9B6` | `oklch(75.7% 0.121 182.0)` |
| `--seq-5` | `#A6EDE2` | `oklch(89.6% 0.072 184.0)` |

shadcn/ui aliases (both themes): `card` and `popover` → `surface-1`; `card-foreground` and `popover-foreground` → `foreground`; `destructive` → `danger`; `sidebar` → `surface-2` (light) / `surface-1` (dark); `sidebar-accent` → `surface-3`; `sidebar-primary` → `primary`; `sidebar-border` → `border`; `sidebar-ring` → `ring`.

### 2.6 Computed contrast ratios

Method: WCAG 2.x relative luminance and contrast ratio, computed from the hex values by `docs/design/contrast-check.mjs` (run `node docs/design/contrast-check.mjs`; it exits non-zero if any required pair fails). Not estimated.

Requirements applied:
- **text**: 4.5:1 (WCAG 1.4.3 AA, normal-size text). All text tokens are checked on all four surfaces, not just the canvas.
- **ui**: 3:1 (WCAG 1.4.11 non-text contrast) for control boundaries (`input`), the focus ring, and chart marks.
- **decorative**: `border`, `border-strong` and the sequential ramp are listed for information. Containers are identified by layout and headings, not by the border alone, so 1.4.11 does not apply to them.

**Result: 0 failing pairs in either theme.** Pairs that failed in the first draft and were fixed:

| Pair | First draft | Fix | Now |
|---|---|---|---|
| light `text-subtle` on `surface-3` | `#636C78` = 4.45:1 | darkened to `#5F6874` | 4.72:1 |
| light `input` on `surface-2` / `surface-3` | `#868E99` = 2.98 / 2.77:1 | darkened to `#737B86` | 3.85 / 3.58:1 |
| dark `input` on `surface-3` | `#5F6873` = 2.76:1 | lightened to `#6B7480` | 3.30:1 |
| light/dark categorical chart palette | teal and magenta merged under deuteranopia (ΔE 1.0 / 1.1) | palette re-selected by search (see 2.8) | ΔE ≥ 6.9 / 9.6 |

#### Light theme

| Foreground | Background | Kind | Ratio | Required | Result |
|---|---|---|---|---|---|
| `foreground` | `background` | text | 17.94:1 | 4.5:1 | AA (AAA) |
| `foreground` | `surface-1` | text | 18.91:1 | 4.5:1 | AA (AAA) |
| `foreground` | `surface-2` | text | 17.00:1 | 4.5:1 | AA (AAA) |
| `foreground` | `surface-3` | text | 15.81:1 | 4.5:1 | AA (AAA) |
| `text-muted` | `background` | text | 6.33:1 | 4.5:1 | AA |
| `text-muted` | `surface-1` | text | 6.67:1 | 4.5:1 | AA |
| `text-muted` | `surface-2` | text | 6.00:1 | 4.5:1 | AA |
| `text-muted` | `surface-3` | text | 5.58:1 | 4.5:1 | AA |
| `text-subtle` | `background` | text | 5.36:1 | 4.5:1 | AA |
| `text-subtle` | `surface-1` | text | 5.65:1 | 4.5:1 | AA |
| `text-subtle` | `surface-2` | text | 5.08:1 | 4.5:1 | AA |
| `text-subtle` | `surface-3` | text | 4.72:1 | 4.5:1 | AA |
| `primary-text` | `background` | text | 6.57:1 | 4.5:1 | AA |
| `primary-text` | `surface-1` | text | 6.92:1 | 4.5:1 | AA |
| `primary-text` | `surface-2` | text | 6.22:1 | 4.5:1 | AA |
| `primary-text` | `surface-3` | text | 5.79:1 | 4.5:1 | AA |
| `success` | `background` | text | 5.14:1 | 4.5:1 | AA |
| `success` | `surface-1` | text | 5.41:1 | 4.5:1 | AA |
| `success` | `surface-2` | text | 4.87:1 | 4.5:1 | AA |
| `success` | `surface-3` | text | 4.53:1 | 4.5:1 | AA |
| `warning` | `background` | text | 5.46:1 | 4.5:1 | AA |
| `warning` | `surface-1` | text | 5.75:1 | 4.5:1 | AA |
| `warning` | `surface-2` | text | 5.17:1 | 4.5:1 | AA |
| `warning` | `surface-3` | text | 4.81:1 | 4.5:1 | AA |
| `danger` | `background` | text | 5.60:1 | 4.5:1 | AA |
| `danger` | `surface-1` | text | 5.90:1 | 4.5:1 | AA |
| `danger` | `surface-2` | text | 5.31:1 | 4.5:1 | AA |
| `danger` | `surface-3` | text | 4.94:1 | 4.5:1 | AA |
| `info` | `background` | text | 6.14:1 | 4.5:1 | AA |
| `info` | `surface-1` | text | 6.47:1 | 4.5:1 | AA |
| `info` | `surface-2` | text | 5.82:1 | 4.5:1 | AA |
| `info` | `surface-3` | text | 5.41:1 | 4.5:1 | AA |
| `method-get` | `background` | text | 6.14:1 | 4.5:1 | AA |
| `method-get` | `surface-1` | text | 6.47:1 | 4.5:1 | AA |
| `method-get` | `surface-2` | text | 5.82:1 | 4.5:1 | AA |
| `method-get` | `surface-3` | text | 5.41:1 | 4.5:1 | AA |
| `method-post` | `background` | text | 5.14:1 | 4.5:1 | AA |
| `method-post` | `surface-1` | text | 5.41:1 | 4.5:1 | AA |
| `method-post` | `surface-2` | text | 4.87:1 | 4.5:1 | AA |
| `method-post` | `surface-3` | text | 4.53:1 | 4.5:1 | AA |
| `method-put` | `background` | text | 5.46:1 | 4.5:1 | AA |
| `method-put` | `surface-1` | text | 5.75:1 | 4.5:1 | AA |
| `method-put` | `surface-2` | text | 5.17:1 | 4.5:1 | AA |
| `method-put` | `surface-3` | text | 4.81:1 | 4.5:1 | AA |
| `method-patch` | `background` | text | 6.20:1 | 4.5:1 | AA |
| `method-patch` | `surface-1` | text | 6.54:1 | 4.5:1 | AA |
| `method-patch` | `surface-2` | text | 5.88:1 | 4.5:1 | AA |
| `method-patch` | `surface-3` | text | 5.47:1 | 4.5:1 | AA |
| `method-delete` | `background` | text | 5.60:1 | 4.5:1 | AA |
| `method-delete` | `surface-1` | text | 5.90:1 | 4.5:1 | AA |
| `method-delete` | `surface-2` | text | 5.31:1 | 4.5:1 | AA |
| `method-delete` | `surface-3` | text | 4.94:1 | 4.5:1 | AA |
| `method-other` | `background` | text | 6.33:1 | 4.5:1 | AA |
| `method-other` | `surface-1` | text | 6.67:1 | 4.5:1 | AA |
| `method-other` | `surface-2` | text | 6.00:1 | 4.5:1 | AA |
| `method-other` | `surface-3` | text | 5.58:1 | 4.5:1 | AA |
| `success` | `success-subtle` | text | 4.85:1 | 4.5:1 | AA |
| `success-foreground` | `success` | text | 5.41:1 | 4.5:1 | AA |
| `warning` | `warning-subtle` | text | 5.23:1 | 4.5:1 | AA |
| `warning-foreground` | `warning` | text | 5.75:1 | 4.5:1 | AA |
| `danger` | `danger-subtle` | text | 5.16:1 | 4.5:1 | AA |
| `danger-foreground` | `danger` | text | 5.90:1 | 4.5:1 | AA |
| `info` | `info-subtle` | text | 5.66:1 | 4.5:1 | AA |
| `info-foreground` | `info` | text | 6.47:1 | 4.5:1 | AA |
| `primary-text` | `primary-subtle` | text | 6.13:1 | 4.5:1 | AA |
| `primary-foreground` | `primary` | text | 5.71:1 | 4.5:1 | AA |
| `primary-foreground` | `primary-hover` | text | 7.53:1 | 4.5:1 | AA (AAA) |
| `secondary-foreground` | `secondary` | text | 14.36:1 | 4.5:1 | AA (AAA) |
| `accent-foreground` | `accent` | text | 16.39:1 | 4.5:1 | AA (AAA) |
| `muted-foreground` | `muted` | text | 6.00:1 | 4.5:1 | AA |
| `text-muted` | `accent` | text | 5.78:1 | 4.5:1 | AA |
| `method-get` | `info-subtle` | text | 5.66:1 | 4.5:1 | AA |
| `method-post` | `success-subtle` | text | 4.85:1 | 4.5:1 | AA |
| `method-put` | `warning-subtle` | text | 5.23:1 | 4.5:1 | AA |
| `method-patch` | `method-patch-subtle` | text | 5.73:1 | 4.5:1 | AA |
| `method-delete` | `danger-subtle` | text | 5.16:1 | 4.5:1 | AA |
| `input` | `background` | ui | 4.06:1 | 3:1 | AA |
| `ring` | `background` | ui | 5.42:1 | 3:1 | AA |
| `border-strong` | `background` | decor | 1.55:1 | n/a (decorative) | info only |
| `border` | `background` | decor | 1.21:1 | n/a (decorative) | info only |
| `input` | `surface-1` | ui | 4.28:1 | 3:1 | AA |
| `ring` | `surface-1` | ui | 5.71:1 | 3:1 | AA |
| `border-strong` | `surface-1` | decor | 1.63:1 | n/a (decorative) | info only |
| `border` | `surface-1` | decor | 1.28:1 | n/a (decorative) | info only |
| `input` | `surface-2` | ui | 3.85:1 | 3:1 | AA |
| `ring` | `surface-2` | ui | 5.14:1 | 3:1 | AA |
| `border-strong` | `surface-2` | decor | 1.47:1 | n/a (decorative) | info only |
| `border` | `surface-2` | decor | 1.15:1 | n/a (decorative) | info only |
| `input` | `surface-3` | ui | 3.58:1 | 3:1 | AA |
| `ring` | `surface-3` | ui | 4.78:1 | 3:1 | AA |
| `border-strong` | `surface-3` | decor | 1.36:1 | n/a (decorative) | info only |
| `border` | `surface-3` | decor | 1.07:1 | n/a (decorative) | info only |
| `chart-1` | `background` | ui | 4.02:1 | 3:1 | AA |
| `chart-1` | `surface-1` | ui | 4.24:1 | 3:1 | AA |
| `chart-2` | `background` | ui | 6.02:1 | 3:1 | AA |
| `chart-2` | `surface-1` | ui | 6.34:1 | 3:1 | AA |
| `chart-3` | `background` | ui | 3.40:1 | 3:1 | AA |
| `chart-3` | `surface-1` | ui | 3.59:1 | 3:1 | AA |
| `chart-4` | `background` | ui | 5.22:1 | 3:1 | AA |
| `chart-4` | `surface-1` | ui | 5.50:1 | 3:1 | AA |
| `chart-5` | `background` | ui | 9.78:1 | 3:1 | AA |
| `chart-5` | `surface-1` | ui | 10.31:1 | 3:1 | AA |
| `seq-1` | `surface-1` | decor | 1.22:1 | n/a (decorative) | info only |
| `seq-2` | `surface-1` | decor | 1.69:1 | n/a (decorative) | info only |
| `seq-3` | `surface-1` | decor | 2.60:1 | n/a (decorative) | info only |
| `seq-4` | `surface-1` | decor | 4.50:1 | n/a (decorative) | info only |
| `seq-5` | `surface-1` | decor | 9.04:1 | n/a (decorative) | info only |

#### Dark theme

| Foreground | Background | Kind | Ratio | Required | Result |
|---|---|---|---|---|---|
| `foreground` | `background` | text | 16.00:1 | 4.5:1 | AA (AAA) |
| `foreground` | `surface-1` | text | 15.17:1 | 4.5:1 | AA (AAA) |
| `foreground` | `surface-2` | text | 14.21:1 | 4.5:1 | AA (AAA) |
| `foreground` | `surface-3` | text | 12.83:1 | 4.5:1 | AA (AAA) |
| `text-muted` | `background` | text | 7.64:1 | 4.5:1 | AA (AAA) |
| `text-muted` | `surface-1` | text | 7.24:1 | 4.5:1 | AA (AAA) |
| `text-muted` | `surface-2` | text | 6.78:1 | 4.5:1 | AA |
| `text-muted` | `surface-3` | text | 6.13:1 | 4.5:1 | AA |
| `text-subtle` | `background` | text | 6.19:1 | 4.5:1 | AA |
| `text-subtle` | `surface-1` | text | 5.87:1 | 4.5:1 | AA |
| `text-subtle` | `surface-2` | text | 5.50:1 | 4.5:1 | AA |
| `text-subtle` | `surface-3` | text | 4.96:1 | 4.5:1 | AA |
| `primary-text` | `background` | text | 10.72:1 | 4.5:1 | AA (AAA) |
| `primary-text` | `surface-1` | text | 10.17:1 | 4.5:1 | AA (AAA) |
| `primary-text` | `surface-2` | text | 9.52:1 | 4.5:1 | AA (AAA) |
| `primary-text` | `surface-3` | text | 8.60:1 | 4.5:1 | AA (AAA) |
| `success` | `background` | text | 9.21:1 | 4.5:1 | AA (AAA) |
| `success` | `surface-1` | text | 8.74:1 | 4.5:1 | AA (AAA) |
| `success` | `surface-2` | text | 8.18:1 | 4.5:1 | AA (AAA) |
| `success` | `surface-3` | text | 7.39:1 | 4.5:1 | AA (AAA) |
| `warning` | `background` | text | 10.32:1 | 4.5:1 | AA (AAA) |
| `warning` | `surface-1` | text | 9.79:1 | 4.5:1 | AA (AAA) |
| `warning` | `surface-2` | text | 9.17:1 | 4.5:1 | AA (AAA) |
| `warning` | `surface-3` | text | 8.28:1 | 4.5:1 | AA (AAA) |
| `danger` | `background` | text | 7.13:1 | 4.5:1 | AA (AAA) |
| `danger` | `surface-1` | text | 6.76:1 | 4.5:1 | AA |
| `danger` | `surface-2` | text | 6.33:1 | 4.5:1 | AA |
| `danger` | `surface-3` | text | 5.72:1 | 4.5:1 | AA |
| `info` | `background` | text | 7.29:1 | 4.5:1 | AA (AAA) |
| `info` | `surface-1` | text | 6.92:1 | 4.5:1 | AA |
| `info` | `surface-2` | text | 6.48:1 | 4.5:1 | AA |
| `info` | `surface-3` | text | 5.85:1 | 4.5:1 | AA |
| `method-get` | `background` | text | 7.29:1 | 4.5:1 | AA (AAA) |
| `method-get` | `surface-1` | text | 6.92:1 | 4.5:1 | AA |
| `method-get` | `surface-2` | text | 6.48:1 | 4.5:1 | AA |
| `method-get` | `surface-3` | text | 5.85:1 | 4.5:1 | AA |
| `method-post` | `background` | text | 9.21:1 | 4.5:1 | AA (AAA) |
| `method-post` | `surface-1` | text | 8.74:1 | 4.5:1 | AA (AAA) |
| `method-post` | `surface-2` | text | 8.18:1 | 4.5:1 | AA (AAA) |
| `method-post` | `surface-3` | text | 7.39:1 | 4.5:1 | AA (AAA) |
| `method-put` | `background` | text | 10.32:1 | 4.5:1 | AA (AAA) |
| `method-put` | `surface-1` | text | 9.79:1 | 4.5:1 | AA (AAA) |
| `method-put` | `surface-2` | text | 9.17:1 | 4.5:1 | AA (AAA) |
| `method-put` | `surface-3` | text | 8.28:1 | 4.5:1 | AA (AAA) |
| `method-patch` | `background` | text | 8.01:1 | 4.5:1 | AA (AAA) |
| `method-patch` | `surface-1` | text | 7.60:1 | 4.5:1 | AA (AAA) |
| `method-patch` | `surface-2` | text | 7.11:1 | 4.5:1 | AA (AAA) |
| `method-patch` | `surface-3` | text | 6.43:1 | 4.5:1 | AA |
| `method-delete` | `background` | text | 7.13:1 | 4.5:1 | AA (AAA) |
| `method-delete` | `surface-1` | text | 6.76:1 | 4.5:1 | AA |
| `method-delete` | `surface-2` | text | 6.33:1 | 4.5:1 | AA |
| `method-delete` | `surface-3` | text | 5.72:1 | 4.5:1 | AA |
| `method-other` | `background` | text | 7.64:1 | 4.5:1 | AA (AAA) |
| `method-other` | `surface-1` | text | 7.24:1 | 4.5:1 | AA (AAA) |
| `method-other` | `surface-2` | text | 6.78:1 | 4.5:1 | AA |
| `method-other` | `surface-3` | text | 6.13:1 | 4.5:1 | AA |
| `success` | `success-subtle` | text | 7.57:1 | 4.5:1 | AA (AAA) |
| `success-foreground` | `success` | text | 8.09:1 | 4.5:1 | AA (AAA) |
| `warning` | `warning-subtle` | text | 8.46:1 | 4.5:1 | AA (AAA) |
| `warning-foreground` | `warning` | text | 8.94:1 | 4.5:1 | AA (AAA) |
| `danger` | `danger-subtle` | text | 6.23:1 | 4.5:1 | AA |
| `danger-foreground` | `danger` | text | 6.82:1 | 4.5:1 | AA |
| `info` | `info-subtle` | text | 6.30:1 | 4.5:1 | AA |
| `info-foreground` | `info` | text | 6.81:1 | 4.5:1 | AA |
| `primary-text` | `primary-subtle` | text | 8.38:1 | 4.5:1 | AA (AAA) |
| `primary-foreground` | `primary` | text | 8.24:1 | 4.5:1 | AA (AAA) |
| `primary-foreground` | `primary-hover` | text | 9.59:1 | 4.5:1 | AA (AAA) |
| `secondary-foreground` | `secondary` | text | 12.83:1 | 4.5:1 | AA (AAA) |
| `accent-foreground` | `accent` | text | 12.83:1 | 4.5:1 | AA (AAA) |
| `muted-foreground` | `muted` | text | 6.78:1 | 4.5:1 | AA |
| `text-muted` | `accent` | text | 6.13:1 | 4.5:1 | AA |
| `method-get` | `info-subtle` | text | 6.30:1 | 4.5:1 | AA |
| `method-post` | `success-subtle` | text | 7.57:1 | 4.5:1 | AA (AAA) |
| `method-put` | `warning-subtle` | text | 8.46:1 | 4.5:1 | AA (AAA) |
| `method-patch` | `method-patch-subtle` | text | 6.96:1 | 4.5:1 | AA |
| `method-delete` | `danger-subtle` | text | 6.23:1 | 4.5:1 | AA |
| `input` | `background` | ui | 4.11:1 | 3:1 | AA |
| `ring` | `background` | ui | 9.47:1 | 3:1 | AA |
| `border-strong` | `background` | decor | 1.77:1 | n/a (decorative) | info only |
| `border` | `background` | decor | 1.37:1 | n/a (decorative) | info only |
| `input` | `surface-1` | ui | 3.90:1 | 3:1 | AA |
| `ring` | `surface-1` | ui | 8.98:1 | 3:1 | AA |
| `border-strong` | `surface-1` | decor | 1.68:1 | n/a (decorative) | info only |
| `border` | `surface-1` | decor | 1.30:1 | n/a (decorative) | info only |
| `input` | `surface-2` | ui | 3.65:1 | 3:1 | AA |
| `ring` | `surface-2` | ui | 8.41:1 | 3:1 | AA |
| `border-strong` | `surface-2` | decor | 1.58:1 | n/a (decorative) | info only |
| `border` | `surface-2` | decor | 1.21:1 | n/a (decorative) | info only |
| `input` | `surface-3` | ui | 3.30:1 | 3:1 | AA |
| `ring` | `surface-3` | ui | 7.60:1 | 3:1 | AA |
| `border-strong` | `surface-3` | decor | 1.42:1 | n/a (decorative) | info only |
| `border` | `surface-3` | decor | 1.10:1 | n/a (decorative) | info only |
| `chart-1` | `background` | ui | 9.47:1 | 3:1 | AA |
| `chart-1` | `surface-1` | ui | 8.98:1 | 3:1 | AA |
| `chart-2` | `background` | ui | 5.67:1 | 3:1 | AA |
| `chart-2` | `surface-1` | ui | 5.38:1 | 3:1 | AA |
| `chart-3` | `background` | ui | 8.95:1 | 3:1 | AA |
| `chart-3` | `surface-1` | ui | 8.49:1 | 3:1 | AA |
| `chart-4` | `background` | ui | 11.29:1 | 3:1 | AA |
| `chart-4` | `surface-1` | ui | 10.71:1 | 3:1 | AA |
| `chart-5` | `background` | ui | 4.11:1 | 3:1 | AA |
| `chart-5` | `surface-1` | ui | 3.90:1 | 3:1 | AA |
| `seq-1` | `surface-1` | decor | 1.35:1 | n/a (decorative) | info only |
| `seq-2` | `surface-1` | decor | 2.26:1 | n/a (decorative) | info only |
| `seq-3` | `surface-1` | decor | 4.16:1 | n/a (decorative) | info only |
| `seq-4` | `surface-1` | decor | 8.98:1 | n/a (decorative) | info only |
| `seq-5` | `surface-1` | decor | 13.91:1 | n/a (decorative) | info only |

### 2.7 HTTP method badges

Methods are shown as uppercase monospace text in a small badge: `text-2xs` (11 px), weight 600, letter-spacing 0.02em, 1 px border in the method colour at 30% mix, background in the matching `-subtle` tint. The text itself is the information; colour only speeds up scanning.

| Method | Token | Tint background | Reasoning |
|---|---|---|---|
| GET | `method-get` (= info blue) | `info-subtle` | read-only, neutral |
| POST | `method-post` (= success green) | `success-subtle` | creates |
| PUT | `method-put` (= warning amber) | `warning-subtle` | replaces |
| PATCH | `method-patch` (violet) | `method-patch-subtle` | partial update, kept apart from PUT |
| DELETE | `method-delete` (= danger red) | `danger-subtle` | destructive |
| HEAD / OPTIONS / ANY | `method-other` (= text-muted) | `surface-2` | metadata |

All method text colours pass 4.5:1 on every surface and on their tint (see the tables above). Fixed badge width (`min-width: 3.25rem`, centred) so paths line up in tables.

### 2.8 Chart palette

Charts use their own tokens so that status colours keep their meaning: **never use red/green/amber for arbitrary series**. Red, amber and green appear in charts only when the series *is* a status (for example 5xx errors, 4xx, 2xx), and then they use `danger`/`warning`/`success`.

- **Categorical** `chart-1..5`: teal, blue, amber, violet (light) / lavender (dark), slate. Max 5 series per chart; group the rest as "Other" (`chart-5`).
- **Sequential** `seq-1..5`: single-hue teal ramp for heatmaps (for example latency buckets × time). Light runs light→dark; dark runs dark→light, so "more" is always "more contrast against the canvas".
- Every categorical colour has ≥ 3:1 against `background` and `surface-1` in its theme (WCAG 1.4.11).

Distinguishability (OKLab ΔE ×100 between the closest pair, after Machado 2009 full-severity simulation; ΔE ≈ 2 is a just-noticeable difference, and we require ≥ 6 for adjacent chart series):

**light** — categorical min pairwise ΔE (OKLab ×100):

| Vision | Min ΔE | Closest pair |
|---|---|---|
| normal | 18.3 | chart-2/chart-4 |
| protan | 7.1 | chart-2/chart-4 |
| deutan | 6.9 | chart-1/chart-4 |
| tritan | 8.5 | chart-1/chart-2 |

Sequential adjacent-step ΔE: seq-1/seq-2 = 11.4; seq-2/seq-3 = 12.8; seq-3/seq-4 = 13.9; seq-4/seq-5 = 16.3

**dark** — categorical min pairwise ΔE (OKLab ×100):

| Vision | Min ΔE | Closest pair |
|---|---|---|
| normal | 16.8 | chart-2/chart-5 |
| protan | 9.9 | chart-1/chart-4 |
| deutan | 9.6 | chart-1/chart-4 |
| tritan | 12.4 | chart-2/chart-5 |

Sequential adjacent-step ΔE: seq-1/seq-2 = 12.8; seq-2/seq-3 = 14.2; seq-3/seq-4 = 20.0; seq-4/seq-5 = 14.7

Because protan/deutan ΔE is moderate (about 7), charts must also: label lines directly at their end or in a legend that is always visible; use dash patterns for the 4th and 5th line series; and give every chart an accessible table alternative (see 9).

---

## 3. Typography

### 3.1 Typeface and licence

- **Geist** (sans) and **Geist Mono**, by Vercel. Licence: **SIL Open Font License 1.1**, verified 2026-12-05 at the official repository https://github.com/vercel/geist-font (the README says "This Font Software is licensed under the SIL Open Font License, Version 1.1"; files `LICENSE.txt` / `OFL.txt`). The npm package `geist` (v1.9.2, registry metadata `license: SIL OPEN FONT LICENSE`, repository `vercel/geist-font`) is the delivery mechanism.
- OFL-1.1 permits bundling and self-hosting in an Apache-2.0 application. Keep the licence text with the font files (the npm package includes it), and do not sell the fonts on their own or use the reserved font name for modified versions.
- **Loading:** the app imports `GeistSans` / `GeistMono` from `geist/font/sans` and `geist/font/mono` (built on `next/font/local`). Files are self-hosted with the app, with no Google Fonts or CDN request. These set `--font-geist-sans` / `--font-geist-mono`, which `tokens.css` maps to `--font-sans` / `--font-mono` with system fallbacks.
- `preview.html` uses the system fallback stack only (no external requests).

### 3.2 Scale

Base UI size is 14 px; dense tables use 13 px. The smallest running text is 13 px; 11–12 px is allowed only for badges, column headers and keyboard hints.

| Token / utility | Size / line height | Weight | Use |
|---|---|---|---|
| `text-2xs` | 11 / 16 | 500–600 | Badges, method labels, kbd hints, table column headers (uppercase off; sentence case) |
| `text-xs` | 12 / 16 | 400–500 | Captions, helper text under inputs, chart axis labels |
| `text-dense` | 13 / 20 | 400 | Table cells, log lines, sidebar items |
| `text-sm` | 14 / 20 | 400–500 | Default UI text, form inputs, buttons |
| `text-base` | 16 / 24 | 500 | Drawer titles, section headings |
| `text-lg` | 18 / 28 | 600 | Card / panel titles on overview |
| `text-xl` | 20 / 28 | 600 | Page title (one per page, `<h1>`) |
| `text-2xl` | 24 / 32 | 600, tabular | KPI values |

Letter-spacing: -0.01em on `text-xl` and up; default elsewhere. No all-caps headings.

### 3.3 Numerals and monospace

- `font-variant-numeric: tabular-nums` on tables, KPIs, timestamps, durations, byte counts and chart axes (`tokens.css` applies it to `table`, `time`, `.tabular`, `[data-numeric]`). Right-align numeric columns.
- **Monospace (`font-mono`)** for: paths and hosts (`/v1/orders/{id}`), request/correlation IDs, key prefixes (`ask_live_4f9a…`), config digests (truncated SHA-256 with copy), CIDRs, header names and values, JSON/YAML/diff views, HTTP methods. Not for prose or labels.
- Ligatures are off in monospace (`font-variant-ligatures: none`) so `!=` or `->` in paths display literally.
- Truncate long identifiers in the middle (`req_01HV…9QZ3`), show the full value in a tooltip, and always offer a copy button with an accessible name ("Copy request ID").

### 3.4 Units

Durations: `ms` below 1 s (`184 ms`), `s` with one decimal above (`1.4 s`). Sizes: binary units (`12.3 KiB`). Rates: `req/s` or `req/min`, never mixed in one view. Timestamps: relative in tables ("3 min ago") with absolute UTC in a `<time datetime>` tooltip; absolute ISO-like format (`2026-12-05 14:03:22 UTC`) in detail drawers. Percent: one decimal (`99.2%`).

---

## 4. Spacing, sizing, radius, borders, elevation

**Spacing:** 4 px base grid (Tailwind's default `--spacing: 0.25rem`). Use the steps 4, 8, 12, 16, 24, 32, 48. Common values:

| Context | Value |
|---|---|
| Inside badges | 2 px × 6 px |
| Inside buttons (default / small) | 0 × 12 px at 32 px height / 0 × 8 px at 28 px |
| Form field gap (label → input → help) | 6 px / 4 px |
| Between form fields | 16 px |
| Panel padding | 16 px (dense) / 20 px (overview cards) |
| Page gutter | 24 px desktop, 16 px tablet, 12 px mobile |
| Between page sections | 24 px |

**Control heights:** 28 (sm), 32 (default), 36 (lg). Icon buttons are square and at least 28 px, which meets the 24 × 24 px target-size minimum (WCAG 2.5.8). On touch widths (< 768 px), controls are 40 px.

**Radius (restrained):** `--radius` = 6 px. `rounded-sm` 2 px (badges, kbd), `rounded-md` 4 px (inputs, buttons, small chips), `rounded-lg` 6 px (panels, popovers, dialogs), `rounded-xl` 10 px (rare, for example the command palette). No pill-shaped buttons; status dots are the only fully round element.

**Borders:** 1 px `border` everywhere. `border-strong` for dividers that separate interactive regions (for example the topbar bottom in dark mode). No double borders: a panel inside a panel drops its border and uses a `surface-2` background instead.

**Elevation:** flat by default. Only floating layers get shadows: `shadow-xs` (sticky table header when scrolled), `shadow-popover` (menus, selects, tooltips, command palette), `shadow-overlay` (drawers, dialogs). In dark mode the popover/overlay shadows include a 1 px `border-strong` outline because shadows are nearly invisible on dark canvases. Modal scrim: `--overlay`.

---

## 5. Focus

- `:focus-visible { outline: 2px solid var(--ring); outline-offset: 2px; }` globally. Do not remove outlines; shadcn's `focus-visible:ring-*` utilities are fine as long as they produce at least a 2 px indicator in `ring`.
- `ring` (teal) is ≥ 3:1 against every surface in both themes (computed above). The 2 px offset puts a band of page background between the ring and a filled primary button, so focus is visible on teal buttons too.
- Inside tables, focus the row (`tabindex="0"` on a row only when the row opens a drawer) with an inset outline `outline-offset: -2px`, so it is not clipped.
- Focus is never obscured by the sticky topbar (WCAG 2.4.11): use `scroll-padding-top: calc(var(--topbar-height) + 8px)` on the scroll container.
- Drawers and dialogs trap focus, return it to the trigger on close, and close on `Esc` (Radix primitives via shadcn handle this).

---

## 6. Motion

| Token | Value | Use |
|---|---|---|
| `--duration-instant` | 80 ms | hover colour changes |
| `--duration-fast` | 120 ms | popovers, tooltips, toggles |
| `--duration-base` | 180 ms | drawers, dialogs, sidebar collapse |
| `--duration-slow` | 240 ms | toasts, skeleton shimmer cycle step |
| `ease-standard` | `cubic-bezier(0.2,0,0,1)` | enter |
| `ease-exit` | `cubic-bezier(0.4,0,1,1)` | exit |

Rules: animate opacity and transform only; no bouncing, no parallax, no animated gradients; spinners only for actions longer than 400 ms (use skeletons for page loads). Live data (log tail, metrics) updates in place with no animation, and auto-refresh can be paused (WCAG 2.2.2).

**`prefers-reduced-motion: reduce`:** all duration tokens become 0 ms and a global rule clamps animations/transitions to 0.01 ms. Skeletons stop shimmering and stay as static blocks. Drawers appear without sliding.

---

## 7. Status semantics

A status is always **icon + text + colour**, and the text alone is sufficient. Screen readers get the text; icons are `aria-hidden`.

| Domain | States (label → tone) |
|---|---|
| Configuration version (FR-10) | Draft → neutral · Validating → info (spinner) · Valid → success · Invalid → danger · Publishing → info (spinner) · Applied → success · Failed → danger · Superseded → neutral |
| Deployment desired vs applied (FR-17) | In sync → success · Pending apply → info · Drifted → warning · Apply failed → danger |
| Gateway node / upstream health | Healthy → success · Degraded → warning · Down → danger · Stale (no heartbeat within threshold) → warning, labelled "Stale, last seen 4 min ago" · Unknown → neutral. **Stale is never shown as Healthy.** |
| API key | Active → success · Expires soon (≤ 7 d) → warning · Expired → neutral · Revoked → danger |
| HTTP status in logs | 2xx → success text · 3xx → neutral · 4xx → warning · 5xx → danger · No response / timeout → danger, with "timeout" label |
| Policy attachment | Enforced → success · Not attached → neutral · Fail-closed active (dependency down) → danger |

Components: `StatusBadge` (subtle background, icon, label), `StatusDot` (8 px dot + label, for dense tables), `StatusBanner` (page-level, for example "Gateway applied version is 2 behind desired").

---

## 8. States catalogue

| State | Treatment |
|---|---|
| Hover | Row/surface → `surface-3` (`accent` in shadcn terms); buttons darken one step (`primary-hover`). Never the only way to reveal an action: row actions are also in a visible "⋯" menu. |
| Loading (first load) | Skeleton blocks matching final layout, static under reduced motion; `aria-busy="true"` on the region. |
| Refreshing | Keep stale data visible, show a small inline spinner and "Updating…" in the panel header. |
| Empty (no data yet) | One line of explanation + the primary next action ("No routes yet. Create a route to start forwarding traffic." [Create route]). No illustrations. |
| Empty (filtered) | "No requests match these filters." [Clear filters]. |
| No data (charts) | Draw axes with the selected range and a centred "No traffic in this time range"; never draw a zero line implying a measurement. |
| Error | Inline panel with `danger` icon, the API error `message`, the `request_id` (mono, copyable) and [Retry]. 401 → redirect to login; 403 → "You don't have permission (role: Viewer)". |
| Disabled | Muted surface, `text-subtle`, `aria-disabled`, and a tooltip saying why ("Only admins can rotate keys"). |
| Pending (mutation in flight) | Button shows spinner + verb ("Publishing…"), stays disabled, keeps width. Optimistic UI only for non-destructive toggles. |
| Validation | On blur and on submit; field border → `danger`, message below with icon, `aria-invalid` + `aria-describedby`; on submit, focus the first invalid field and show an error summary at the top for forms with more than 5 fields. Server 422 field errors map to the same slots. |
| Toasts | Bottom-right (bottom-centre on mobile), at most 3 stacked, `role="status"` (success/info) or `role="alert"` (errors). Errors persist until dismissed; success auto-dismisses after 5 s and pauses on hover/focus. Toast text includes the resource name. |
| Destructive confirm | Dialog naming the resource and consequence ("Revoke key `ask_live_4f9a…`? Requests using it will fail with 401 immediately."). Red confirm button labelled with the verb, not "OK". For high-impact actions (delete environment, rollback production), type the resource name to confirm. |

---

## 9. Charts

- Library: Recharts (per PRD). Wrap it in a `ChartPanel` component that owns the title, unit, time-range selector, legend, loading/empty/error states and the table toggle.
- **Consistent scales:** the same metric uses the same unit and axis everywhere (latency always ms, log scale never by default). Y axes start at 0 for counts and rates. Percentile charts (p50/p95/p99) share one axis; percentiles are shown only when the backend reports enough observations, otherwise "Not enough samples (n = 12)".
- **Time filter:** global range selector in the page header (15 m, 1 h, 6 h, 24 h, 7 d, custom) applies to every chart on the page; show the resolved absolute range and bucket size ("1 h · 1 min buckets · UTC").
- **Tooltips** list every series at the hovered bucket with value + unit, plus the bucket's start/end time. Keyboard: the chart is focusable and arrow keys move the crosshair.
- **Accessible alternative:** every chart has a "View as table" toggle rendering the same data in a real `<table>` with caption and units, and a one-sentence text summary computed from data (for example "Peak 412 req/min at 14:05 UTC").
- **No made-up numbers:** charts render only API data. Seeded demo data must be labelled in the UI ("Demo seed data") per the PRD.
- Gridlines: `border` colour, horizontal only. Axis text: `text-xs`, `text-muted`. Lines 1.5 px; areas at most 16% opacity; bars with 2 px gap and `rounded-sm` top corners only.

---

## 10. Density rules for tables

| Mode | Row height | Cell padding | Font | Default for |
|---|---|---|---|---|
| Compact | 32 px | 6 × 12 px | `text-dense` 13 px | Request inspector, audit log |
| Default | 40 px | 10 × 12 px | `text-dense` 13 px | Services, routes, consumers, keys, nodes |
| Comfortable | 48 px | 14 × 16 px | `text-sm` 14 px | Members, settings lists |

Users can switch Compact/Default per table (persisted per user). Rules:
- Header: `surface-2`, `text-2xs` medium weight, `text-muted`, sentence case, sticky with `shadow-xs` once scrolled. Sortable headers are buttons with `aria-sort`.
- Row dividers: 1 px `border`; no zebra striping (it fights hover/selection). Selected rows: `surface-3` plus a 2 px `primary` inset bar at the left edge, plus a checked checkbox, not colour alone.
- Numbers right-aligned, tabular; identifiers in mono, truncated in the middle with copy; text left-aligned; status column fixed width.
- First column holds the primary identifier and is the link to the detail; the last column holds a "⋯" row-actions menu (keyboard reachable). Avoid more than 8 visible columns; extra columns go behind a "Columns" menu.
- Pagination: cursor-based "Previous / Next" with page size (25/50/100, max set by API) and a total only if the API provides one. Infinite scroll only in the live log tail.
- Below 768 px, tables become stacked row cards (primary identifier, status, two key fields, chevron), never horizontally squeezed text; wide data tables (logs) may scroll horizontally with the first column pinned.

---

## 11. Component usage notes (shadcn/ui on Tailwind v4)

- Use shadcn/ui primitives (Radix-based) unmodified where possible, styled through tokens. Variants are defined with `cva`: Button `primary | secondary | outline | ghost | destructive | link`, sizes `sm | default | lg | icon`.
- Primary buttons: one per view region. The destructive variant is used only in confirmation dialogs and danger zones, never as a table's default action.
- Icons: Lucide at 16 px (14 px in dense tables), stroke 1.75, `currentColor`, `aria-hidden` when next to text; icon-only buttons require `aria-label` and a tooltip.

---

## References consulted

**Mobbin (attempted, unavailable).** Five focused `search_screens` queries (platform: web) were sent on 2026-12-05:
1. developer infrastructure console overview dashboard
2. API keys management page with create key dialog
3. request logs table with detail side drawer
4. deployment version history with diff view
5. team members settings with role selection

All five were refused by the Mobbin MCP with the reason "Mobbin MCP requires a paid plan" (pricing: https://mobbin.com/pricing). No screens were returned, so **no Mobbin references informed this draft**, and no product screens were viewed or copied. Figma was not used (no files created or edited, per instructions).

**Pattern sources actually used.** These are general, well-documented interaction conventions, not any specific product's layout:
- WCAG 2.2 success criteria 1.4.3, 1.4.11, 2.2.2, 2.4.7, 2.4.11, 2.5.8 (W3C).
- WAI-ARIA Authoring Practices patterns for dialog, menu, combobox, tabs and grid/table sorting (W3C).
- shadcn/ui token naming conventions (background, card, popover, primary, secondary, muted, accent, destructive, border, input, ring, chart-N, sidebar-*) so components drop in unchanged.
- Colour-vision deficiency simulation: Machado, Oliveira and Fernandes (2009) matrices; OKLab colour space (Ottosson, 2020).

Pattern lessons applied, from general practice: inspection in a side drawer that keeps the list's filters and scroll position; one-time secret reveal with explicit "I have copied this key" acknowledgement; version history as a list with a two-version structured diff; role changes inline in the members table with confirmation when lowering your own role; environment always visible in the chrome. Recommendation: if the owner enables Mobbin, rerun the five queries above and revise only where a pattern clearly improves usability.
