# Design System

Status: colours, fonts and UI requirements are **Approved** (owner). Component choices and token structure are **Proposed**. No UI is implemented.

## 1. Principles
Professional enterprise dashboard, desktop-first, mobile-responsive. Calm, dense-but-readable, consistent. Avoid: heavy gradients, oversized headings, decorative elements, excessive cards, needless animation. Information first: tables, filters, status, trends.

## 2. Colour tokens (Approved palette)

| Token | Value | Use |
|-------|-------|-----|
| `--navy` | #111C30 | Sidebar, top bar, strong headings |
| `--primary` | #365CCE | Primary actions, links, focus accents |
| `--bg-light` | #F4F6FA | Light page background |
| `--bg-dark` | #101827 | Dark page background |
| `--success` | #168B62 | Positive status |
| `--warning` | #D97706 | Caution status |
| `--danger` | #DC5260 | Errors, destructive actions |

### 2.1 Measured contrast (WCAG ratios, computed in Phase 00)
Normal text needs ≥ 4.5:1 (AA); large text and UI boundaries ≥ 3:1.

| Pair | Ratio | Result |
|------|------:|--------|
| White on navy #111C30 | 17.04 | Pass |
| Navy on light bg | 15.75 | Pass |
| White on primary #365CCE | 5.87 | Pass |
| Primary on light bg | 5.42 | Pass |
| Primary on dark bg | 3.03 | **Fails for text** on dark — use a lighter primary tint for text/links in dark mode |
| White on success #168B62 | 4.28 | Slightly under AA for small text — use darker success for filled badges with white text |
| Success text on light bg | 3.96 | **Fails** for small text — use darker shade for text |
| White on warning #D97706 | 3.19 | **Fails** — use dark text on warning fills |
| Warning text on light bg | 2.94 | **Fails** — use a darker amber for text |
| White on danger #DC5260 | 3.88 | **Fails** for small text — use darker danger for filled buttons/text |
| Danger text on light bg | 3.58 | **Fails** for small text |
| Success / warning / danger on dark bg | 4.15 / 5.58 / 4.58 | Warning and danger pass; success marginal |

Rule (Proposed): the owner's seven colours are the *brand/base* values. Define additional accessible text and surface shades (`success-fg`, `warning-fg`, `danger-fg`, `*-subtle` backgrounds) in the token file so every shipped text/background pair meets AA. Status is never conveyed by colour alone — always pair with an icon and a text label. Final shades to be approved with the first component review.

## 3. Typography
- English: Inter. Bangla: Hind Siliguri or Noto Sans Bengali (choose one in Phase 01 by readability test on real Bangla text; **Unresolved** U-09).
- Font stack switches by locale (`:lang(bn)`); self-host fonts (no third-party font CDN) for privacy and speed.
- Scale (rem): 12 / 14 (base for tables) / 16 / 18 / 20 / 24 / 30. Max page title 24–30. Line height 1.5 for Bangla (taller glyphs) and 1.4 for English.
- Tabular numerals (`font-variant-numeric: tabular-nums`) for all money and counts, right-aligned.

## 4. Spacing, radius, elevation
4 px base grid (4, 8, 12, 16, 24, 32). Radius 6 px controls, 8 px panels. Shadows minimal; use borders. Density modes: comfortable/compact table rows.

## 5. Layout
- **App shell:** collapsible sidebar (navy), top bar (company/branch switcher, global search, notification center, language toggle, theme toggle, user menu), breadcrumb row, content area with max width on forms and full width on tables.
- Sidebar collapses to icons; on mobile it becomes a drawer.
- The company/branch switcher shows only authorized scopes; "All companies (group)" appears only with group permission.

## 6. Components (shadcn/ui on Radix, owned in repo)
Button, Input, Select, Combobox, DatePicker (Asia/Dhaka), Checkbox, Radio, Switch, Tabs, Dialog, ConfirmDialog (named action + target, destructive style), Toast, Tooltip, Dropdown, Command palette (global search), Badge/StatusBadge, Card (sparingly), Skeleton, EmptyState, ErrorState, DataTable (sort, filter, column visibility, pagination, row selection, keyboard navigation, accessible headers/captions), FilterBar (date presets: Today, Yesterday, Week, Month, Year, Custom; company, branch, manager, category), Breadcrumb, Pagination, FileUpload, MoneyInput/MoneyText, KpiTile, Chart wrappers (Recharts).

## 7. States (mandatory on every screen)
Loading (skeleton, not spinner-only), Empty (explain + next action), Error (what failed + retry + reference ID), Validation (inline + summary, translated messages from server), Success (toast), Permission-denied (403 page, no data leaked), Offline/slow notice. Destructive and financial actions need a confirmation dialog stating exactly what will happen.

## 8. Status vocabulary
One shared StatusBadge with fixed meanings: draft (neutral), pending (warning), approved (success), rejected (danger), posted (primary), reversed (neutral strikethrough), overdue (danger), closed/locked (neutral with lock icon). Same words/colours across all modules.

## 9. Charts
Recharts, restrained: line (trend), bar (comparison), stacked bar, donut only for ≤ 5 parts. Colour-blind safe series palette derived from the tokens; always labelled axes, tooltips, table alternative for accessibility, currency formatted via the shared formatter. Charts never show data that was not queried.

## 10. Accessibility
Keyboard operable everywhere (visible focus ring ≥ 3:1), logical tab order, ARIA labels for icon buttons, accessible dialogs (focus trap/return), live regions for toasts, table semantics, `prefers-reduced-motion` respected, minimum 44 px touch targets on mobile, zoom to 200% without loss.

## 11. Light and dark mode
Token-driven CSS variables; user choice (light/dark/system) saved per user; no flash of wrong theme on load. Dark mode is designed, not inverted (surfaces from #101827 upward, borders over shadows).

## 12. Localization in UI
All text via translation keys (`en`, `bn`); language switch in top bar and user profile; Bangla digits optional setting for display; dates shown `DD MMM YYYY` in Asia/Dhaka; currency `৳ 12,345.67` for BDT with Bangladesh grouping option (lakh/crore) as a setting; text expansion tolerated in layouts (Bangla labels can be longer).
