# Design System (Phase 03.1)

Status: **Implemented** in code (`resources/css/app.css`, `resources/js/components/*`, `resources/js/layouts/AppShell.tsx`). The palette below was set by the owner in the Phase 03.1 brief and replaces the earlier Phase 00 palette. All future phases must use these tokens and components, and must not hard-code colours.

## 1. Principles
Professional, calm, information-first enterprise UI. Borders over shadows, one primary colour, no decorative gradients, no animation beyond colour/width transitions (and none under `prefers-reduced-motion`). Status is never colour-only (icon + word). Unbuilt modules never show numbers.

## 2. Colour tokens
Defined once as CSS variables in `app.css`, exposed to Tailwind through `@theme inline`. Dark mode overrides them under `[data-theme='dark']`. Pages use the Tailwind names (`bg-surface`, `text-muted`, `border-border` ...), never hex values.

| Token | Light | Dark | Use |
|---|---|---|---|
| `primary` | #4F46E5 | #4F46E5 | Buttons, active accents |
| `primary-hover` | #4338CA | #6366F1 | Button hover |
| `sidebar` (`navy`) | #0F172A | #0B1120 | Sidebar |
| `bg` | #F8FAFC | #0B1120 | Page background |
| `surface` | #FFFFFF | #111827 | Cards, header, inputs |
| `surface-2` | #F1F5F9 | #1E293B | Table header, chips, fills |
| `hover` | #F8FAFC | #172033 | Row / item hover |
| `border` | #E2E8F0 | #243044 | Decorative dividers |
| `border-strong` | #7C8BA1 | #708199 | Input and secondary-button outlines (≥ 3:1) |
| `fg` | #0F172A | #E2E8F0 | Primary text |
| `muted` | #64748B | #94A3B8 | Secondary text (on `surface`/`bg` only) |
| `muted-2` | #475569 | #A8B5C9 | Text on `surface-2` (badges, table header) |
| `link` | #4338CA | #A5B4FC | Links and accent text |
| `success` / `warning` / `danger` / `info` | #059669 / #D97706 / #DC2626 / #0284C7 | #34D399 / #FBBF24 / #F87171 / #38BDF8 | Brand status colours (icons, solid fills) |
| `*-fg` | #047857 / #B45309 / #B91C1C / #0369A1 | same as brand | Status **text** (darker shade so it passes AA) |
| `*-soft` | #ECFDF5 / #FFFBEB / #FEF2F2 / #F0F9FF | dark tints | Status badge backgrounds |

### 2.1 Measured contrast (computed with the WCAG formula, not estimated)
| Pair | Ratio | |
|---|---:|---|
| Primary text `#0F172A` on `#F8FAFC` | 17.06 | AA |
| White on primary `#4F46E5` | 6.29 | AA |
| White on primary hover `#4338CA` | 7.90 | AA |
| Primary link `#4338CA` on white | 7.90 | AA |
| Secondary `#64748B` on white / on `#F8FAFC` | 4.76 / 4.55 | AA |
| Secondary `#64748B` on `#F1F5F9` | 4.34 | **fails** → never used there; `muted-2` `#475569` (6.92) is used |
| Success text `#047857` on `#ECFDF5` | 5.21 | AA |
| Warning text `#B45309` on `#FFFBEB` | 4.84 | AA |
| Danger text `#B91C1C` on `#FEF2F2` | 5.91 | AA |
| Info text `#0369A1` on `#F0F9FF` | 5.57 | AA |
| White on danger `#DC2626` | 4.83 | AA |
| Sidebar text `#CBD5E1` / muted `#94A3B8` on `#0F172A` | 12.02 / 6.96 | AA |
| Input outline `#7C8BA1` on white | 3.46 | ≥ 3:1 (UI boundary) |
| Dark: `#E2E8F0` on `#0B1120` | 15.27 | AA |
| Dark: muted `#94A3B8` on `#111827` | 6.92 | AA |
| Dark: link `#A5B4FC` on `#111827` | 8.90 | AA |
| Dark: success / warning / danger / info on `#111827` | 9.23 / 10.63 / 6.41 / 8.28 | AA |
| Dark: white on primary `#4F46E5` | 6.29 | AA |

The owner's raw success colour `#059669` is only 3.77:1 on white, so it is used for icons and fills; status **text** uses `success-fg` `#047857`. Contrast was computed by script; it has **not** been re-checked with a browser accessibility audit tool (see known issues).

## 3. Typography
- English: **Inter** (variable, self-hosted). Bengali: **Hind Siliguri** (self-hosted, Bengali subset, weights 400–700). Stack switches on `html:lang(bn)`; Bengali line-height 1.6.
- Body 14px (`font-size: .875rem` on `body`; root stays 16px so rem-based Tailwind sizes are standard).
- Classes: `.t-page` 26–28px (fluid), `.t-section` 18px, `.t-kpi` 28–32px (fluid, tabular figures), card titles 16px, table/helper text 12–14px.
- Use `tnum` for numbers in tables/KPIs.

## 4. Spacing, radius, elevation
4px grid (Tailwind spacing). Controls and buttons 8px (`rounded-lg`), cards and dialogs 12px (`rounded-xl`), pills full. Cards use a 1px border plus a 1px-blur shadow (`--shadow`, none in dark). Popovers/dialogs use `--shadow-pop`. Page content max width 1600px, padding 16/24/32px by breakpoint.

## 5. Icons
`components/Icons.tsx`: one inline-SVG component, 24px grid, 1.8 stroke, round caps — the same drawing style as Lucide, with Lucide-compatible names where they exist. The `lucide-react` package is **not** installed (the brief says to avoid unnecessary dependencies); adding icons means adding a path to this file. Decorative icons are `aria-hidden`; icon-only buttons carry `aria-label`.

## 6. Layout
- **Sidebar:** 248px expanded, 72px collapsed (large screens); off-canvas drawer with backdrop and close button below 1024px. Collapsible group sections (state remembered in `localStorage`), active item = tinted background + 3px left bar + bold + lighter icon, CSS tooltips (hover and keyboard focus) in collapsed mode, planned modules in one collapsed section. Menu visibility comes from the server's permission-filtered navigation — unchanged.
- **Sidebar colours (current):** Deep Navy + Royal Purple, defined in `.sb-glass` in `app.css` (bg #111827, group #1C2538, active #6945D8/white, text #F1F5F9, heading #A5B4D3, icon #C4B5FD, hover #293449, border #344158, planned #9CA9BE). Solid, no blur. Change colours only there.
- **Header (64px):** sidebar toggle, global search, company selector, branch selector, theme switch, language switch, profile menu. Below 1024px the search and selectors wrap onto a second row so nothing is hidden.
- **Content:** breadcrumb → page header (`PageHeader`: 26–28px title, description, actions) → content.

## 7. Component library (`components/`)
| Need | Component | Notes |
|---|---|---|
| Page header | `PageHeader`, `SectionHeading` (ui.tsx) | Actions slot wraps on small screens |
| KPI card | `KpiCard` | Real number only; optional link; never a trend |
| Card | `Card` (`flush` for tables/lists) | |
| Buttons | `Button` (primary/secondary/danger/ghost, `loading`), `LinkButton`, `IconButton` | 36px high; navigation uses `LinkButton` |
| Inputs | `Field`, `TextInput`, `SelectInput`, `TextArea`, `DateInput`, `SearchInput`, `FilterBar` | Shared `.ctl` look, 3:1 outline, one focus ring; inline validation with `role=alert` |
| Date picker | `DateInput` | Native `<input type=date>`: keyboard, screen-reader and mobile-picker friendly; no custom calendar |
| Status | `StatusBadge` (neutral/success/warning/danger/primary/info), `EntityStatusBadge` | Icon + word |
| Table | `DataTable` | Header row, hover, horizontal scroll region, `loading`, `empty`, client pagination |
| Pagination | `Pagination` (`Pager` for server-paged lists) | Icons collapse to icon-only on small screens |
| Tabs | `Tabs` (org.tsx) | `role=tablist`, roving tabindex, ←/→/Home/End |
| Modal | `FormDialog`, `ConfirmDialog` | Native `<dialog>`: focus trap, Esc, focus return; close button |
| Menu | `Menu`, `MenuItem`, `RowActions` | Esc / outside click close |
| States | `Skeleton`, `TableSkeleton`, `EmptyState`, `ErrorState`, `Notice` | Every list/page needs loading, empty and error |
| Toast | `Toasts` (`toast()` in AppContext) | `aria-live=polite` |
| Breadcrumb | `Breadcrumbs` (AppShell) | |

Rules for new screens: use these components; no raw `<button>`/`<input>` styling; no hex colours; every table uses `DataTable`; every list has loading/empty/error; destructive actions use `ConfirmDialog`; never add a control that does nothing.

## 8. Accessibility
Skip link, landmarks, visible 2px focus ring (`--focus`, light/dark-aware), keyboard-operable menus/tabs/dialogs, `aria-expanded` on collapsible groups, labelled icon buttons, `prefers-reduced-motion` respected, table captions and scroll regions are focusable. Touch targets are 36–40px (below the 44px target in the earlier doc; see known issues).

## 9. Light / dark / language
Theme and language are per-user preferences saved on the server and applied before first paint. Every component reads tokens only, so dark mode is automatic. All text uses translation keys in `i18n/en.ts` and `i18n/bn.ts`.

## 10. Dashboard rules
Only values from validated database queries. No revenue, profit, cash flow or growth figures until their modules exist; planned modules sit in one collapsed block. Quick actions are plain links, shown only if the user holds the permission for the destination page.
