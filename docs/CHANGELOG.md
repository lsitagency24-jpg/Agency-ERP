# Changelog

Format: newest first. Each entry lists what changed, why, and which docs were updated.
Versioning begins when the first application release exists (semantic versioning proposed).

## LSIT-010I-5 Late arrival, monthly tracking report and pie charts (sandbox, NOT deployed)
- Arriving after the office start time (`config('lsit.education_office.start')`, 10:30 Asia/Dhaka) is recorded as **late** for staff and managers (10:30 itself is on time). The "My attendance" page tells people the start time.
- `/education/tracking` has a Day / Month switch. Month view per branch: pie (donut) charts of manager and staff attendance (on time / late / absent / leave / no record, with numbers and percentages), staff reports received, days the cash was closed, work given and done, complaints solved, and a list of who came late and when. Working days exclude Fridays (`weekly_off`); days before a person joined are not counted. Read-only.
- No migration. Tests: late rule at 10:30/10:31 and the month figures in `OfficeDeskTest`.

## LSIT-010I-4 Manager tracking (sandbox, NOT deployed)
- New CEO / company-manager page `/education/tracking` ("Manager tracking"): per branch and day it shows whether the branch manager came (check-in/out), sent their own daily report, how many staff came, how many staff reports were received, whether the daily cash was closed (with difference), student attendance sheets submitted, open and late assignments, unsolved complaints, and a 7-day strip. Read-only; every figure comes from records the branch already keeps. Permission `education.tracking.view` (CEO, Super Admin, Company Manager; not Branch Manager).
- A branch manager can now press "I have arrived / I am leaving" and write a daily report like staff. This uses a hidden staff row (`edu_staff.is_manager`, new additive migration `2026_12_31_000001_phase10i4_manager_tracking`) created on first use; it never appears in My staff, the salary sheet or staff attendance, and a manager cannot edit or reset it. Tests added to `OfficeDeskTest`.

## LSIT-010I-3 Staff sign-in name and password reset (sandbox, NOT deployed)
- A manager can choose the staff sign-in name when hiring (3-30 small letters/numbers/dot/dash/underscore); a used or invalid name is refused with a message instead of being renamed silently. Phone or email is no longer required: leaving the name empty makes one from the person's name. The name can be changed later from "My staff" (Edit).
- New "Reset password" on "My staff": makes a new one-time password (shown once), ends the old sessions and forces a new password at the next sign-in. Audited, never logs the password; other branches answer 404, staff cannot do it. Test added to `StaffCashTest`.

## LSIT-010I-2 Office desk and sidebar sections (sandbox, NOT deployed)
- Education sidebar now has two clear sections: **Management** (assignments, management attendance, complaints, assets, my staff, staff attendance, salary, monthly budget, monthly report) and **Staff section** (attendance, my attendance, daily cash, daily report, staff daily reports). Class routine and IT plans stay "Planned".
- New working pages: `/education/assignments` (give work to a staff member, status open/done/cancelled; staff mark their own work done on `/education/my-work`), `/education/complaints` (received / being looked at / solved, a solution note is required), `/education/assets` (name, quantity, place, status), `/education/budget` (monthly PLAN lines with a total; posts nothing), `/education/my-work` (staff: own work + one daily report per day), `/education/daily-reports` (manager: reports of a day and who did not send).
- New migration `2026_12_30_000001_phase10i2_office_records` (additive, one table `edu_office_records`), permissions `education.office.manage` and `education.office.self`, `OfficeService`, `OfficeController`. Tests: `OfficeDeskTest` (6).
- Fix: a branch manager can open the Education dashboard of the branch they manage (it answered "not allowed for this company" before); a company-wide view still needs the company-level permission.

## LSIT-010I Centre staff, staff attendance, salary and daily cash (sandbox, NOT deployed)
- New: a manager hires staff from `/education/staff` (account + employee record + fixed role `education_staff`); staff take student attendance on the batches they teach and give their own attendance (`/education/my-attendance`, "I have arrived / I am leaving"). Staff see no money, no other staff.
- Manager pages: staff attendance (day list, correction with a note, month grid), salary sheet (pay once per staff per month; the payment is ONE ordinary expense created through `FinanceService::record`, so the manager's expense limit and approval apply), daily cash (expected cash from the accounts, counted cash, difference with a reason, one closing per day) and a follow-up list of cash given to people (a memo, not an accounting entry).
- New migration `2026_12_29_000001_phase10i_staff_attendance_salary_cash` (additive): `edu_staff`, `edu_staff_attendance`, `edu_salary_payments`, `edu_cash_closings`, `edu_cash_handouts`. New permissions `education.staff.manage`, `education.salary.manage`, `education.staff_attendance.manage|self`, `education.cash.manage`; new role `education_staff`. CEO, Super Admin, Company Manager and Branch Manager hold the new permissions (anti-escalation needs the granter to hold them).
- Tests: `StaffCashTest` (8). Phase03 role count 13 -> 14.

## LSIT-010H-01 Monthly management report, CEO submission and locking (sandbox, NOT deployed)
- New: database-driven, versioned report template (the 9 sections of the owner's paper report), manager page `/education/reports/monthly`, CEO inbox `/ceo/monthly-reports`, CEO template builder `/ceo/report-templates`.
- Figures are collected from the system (admissions, visits, leads, invoices, payments, cash, expenses) with a source label per cell; unavailable values stay empty (never zero); equipment, attendance, skills and departed customers are manual.
- Submit to CEO is transactional and idempotent, makes an immutable snapshot (SHA-256), locks the report for managers and staff on the server, and notifies the CEO. Managers must tick a declaration checklist (banking, bKash, damaged equipment, no personal cash, accuracy, plus balance check, all-sections review and lock acknowledgement) before submitting; the ticks are stored and printed on the last PDF page.
- Only the CEO can correct a submitted report: numbered revisions with a reason, original preserved, ledger/students/invoices untouched. Approve, comment, archive, history.
- A4 PDF (mPDF, Hind Siliguri, Bangla shaping verified) with Draft watermark, original/current/approved versions, and a print view.
- New migration `2026_12_28_000001_phase10h_monthly_reports` (additive), permissions `education.monthly_report.*` and `ceo.monthly_report.*`, report notifications (`mr_*`, kept out of the CRM bell). Docs: `PHASE_10H_01_MONTHLY_MANAGEMENT_REPORT_COMPLETION.md`.

## Certificates: Bangla names no longer block generation
- Students whose name or parents' names are in Bangla are now eligible. The Generate step asks for the English spelling (stored only in the certificate, the student profile is unchanged). Eligibility returns `needs_english`; draft accepts `english.{name,father,mother}`. Test added in `CertificateTest`.

## [Unreleased]

### Education — admission and student profile (sandbox, NOT deployed)
- New admission form (student ID auto serial e.g. LSITMS-0001, photo by file or device camera, personal details, course, fee, advance, next payment date, lead source) and Students list / CV-style profile with payment history and "Collect payment".
- Money: the course fee becomes ONE issued invoice (customer = the student), the advance and later payments are normal receipts allocated to it. Nothing is stored twice.
- Lead source: the lead is marked Enrolled (existing lead chosen, or same phone, or a new lead created from the chosen source), so the CRM source cards and overview count it automatically.
- CEO/Education dashboards now show real student and admission counts. Modules `students` and `admissions` are implemented.
- Security header changed from `camera=()` to `camera=(self)` so the photo camera can open (only on the button press; no microphone/geolocation).
- New table `edu_students`; permissions `education.student.view|manage`; Admission Officer role also gets `simple.entry.view|record` and the three finance income permissions (Proposed, see DECISION_LOG A-P10A-1).

### Education — courses: auto code, category inside Courses (sandbox, NOT deployed)
- Course code is created automatically (0001, 0002, ...) when empty; the Course form no longer asks for it on create.
- Categories are added from inside the Course form ("+ New category"); the separate "Course categories" sidebar item is removed (the API and permissions stay).

### Phase 10B — Marketing dashboard (sandbox, NOT deployed)
- Marketing page now opens with today / this-month / total cards (ad cost, SMS sent, cost per message, leads, cost per lead, visitors) and two 12-month charts.
- New table `crm_campaign_messages` (count-only SMS records: add/remove, audited). Endpoints `GET /campaigns/marketing`, `GET|POST /campaigns/messages`, `DELETE /campaigns/messages/{id}`.
- Docs updated: DATABASE_DESIGN, API_DOCUMENTATION, DECISION_LOG (A-P10B-11), IMPLEMENTATION_STATUS.

### Phase 10B step 4b — notifications, reports, review (sandbox, NOT deployed)
- Additive migration `2026_12_21_000001`: `crm_notifications`, `crm_reviews`. `CrmNotificationService`, `CrmReviewService`, `CrmReportService` (11 reports, CSV with formula-injection protection, audited), `CrmInsightsController`.
- Screens: Reports tab, notifications bell, manager review panel on the lead profile. Tests `CrmInsightsTest` (5); browser check `tests/e2e/crm-insights-check.cjs`. Completion report `docs/PHASE_10B_CRM_MARKETING_COMPLETION_REPORT.md`.

### Phase 10B step 4a — dashboards and CEO integration (sandbox, branch `phase-10b-step3`, NOT deployed)
- `CrmOverviewProvider` (mandatory CEO integration): CEO lead cards, lead sources (+ marketing cost, cost per lead only with real data), company panels, branch rows and an overdue follow-up alert now read `CrmQuery` automatically; companies without the CRM still say "not implemented". Cache fingerprint includes leads, follow-ups and campaign expenses.
- Education dashboard: real lead cards, today's work, pipeline and quick actions (New lead, Add visitor, Schedule follow-up, New campaign) for people who may use them; still "Planned" when the CRM is off or not permitted.
- Tests: `CrmOverviewIntegrationTest` (5), updated CEO and education tests; browser check `tests/e2e/crm-dashboards-check.cjs`.
- Still to do in step 4: in-app notifications, CRM reports and CSV, manager review workflow, completion report.

### Phase 10B step 3 — marketing campaigns (sandbox, branch `phase-10b-step3`, NOT deployed)
- Additive migration `2026_12_20_000001`: `crm_campaigns`, `crm_campaign_expenses` (one expense can link to one campaign only); foreign key on `crm_leads.campaign_id` on MariaDB.
- `CampaignService` + `/api/v1/crm/campaigns` (list, analytics, options, create, edit, status, add/link/unlink expense). Spend is a normal Phase 05 expense (`FinanceService::record`, idempotency key, manager limit applies); only recorded expenses count as spent, waiting ones show as pending. Cost per lead appears only when recorded spend and at least one lead exist.
- Leads can carry a campaign; lead form, edit and lead profile show it. Screens `/education/marketing` and `/education/marketing/:id`; sidebar "Marketing" is now live. Tests `CrmMarketingTest` (6), browser check `tests/e2e/marketing-check.cjs`.

### Phase 10B step 2 — CRM screens (sandbox, branch `phase-10b-crm`, NOT deployed)
- New page `/education/crm` (tabs: overview, leads, visitors, follow-ups, sources, pipeline) and lead profile `/education/crm/leads/:id` (overview, course interest, follow-ups, communication timeline, assignment history, admission status, status history).
- Workspace sidebar item "Visitors and leads" now links to the CRM; "Marketing" stays Planned. English and Bangla texts in `i18n/crm.ts`. Browser check `tests/e2e/crm-check.cjs`.

### Phase 10B step 1 — CRM engine backend (sandbox, branch `phase-10b-crm`, NOT deployed, no screens yet)
- Additive migration `2026_12_19_000001`: `crm_sources`, `crm_leads`, `crm_lead_courses`, `crm_visits`, `crm_followups`, `crm_activities`, `crm_assignments`, `crm_status_history`.
- New company module `education_crm` (implemented); switched on once by `lsit:setup` only for `config('lsit.crm_authorised_companies')` = Life Support IT. Not in any template, so other companies are untouched.
- API `/api/v1/crm` (options, overview, leads, visitors, sources, follow-ups). 14 `crm.*` permissions; roles Receptionist, Admission Officer, Customer Support Officer, Marketing Officer, Follow-up Officer added; managers get CRM rights.
- Rules: phone normalised (8801XXXXXXXXX), duplicate warning with hidden-record count only, returning visitor linked to the existing lead (source kept), priority separate from status, Enrolled impossible without admission, follow-ups keep history on reschedule, overdue derived, Dhaka dates stored as UTC, one metric definition in `CrmQuery::metrics`.
- Tests: `CrmTest` (14). Three old tests updated for the new module and roles.
- Not built yet: screens, marketing, notifications, dashboards and CEO provider, reports, review workflow, duplicate merge.

### Mobile Point education workspace authorised and seeded (NOT deployed)
- Owner authorised Mobile Point as the second education company (same engine as Life Support IT). Four editable starter categories are seeded for it (Mobile Servicing, Practical Training, Software and Flashing, Other Courses) by the idempotent `lsit:setup`.
- No new tables, no code-path change. Dashboard, courses, batches and CEO overview already work per company. Admission, students, attendance, exams and certificates stay planned for both companies.
- Test: `EducationTest` category test now covers Mobile Point and checks other companies get none.

### Sidebar: Deep Navy + Royal Purple, readability upgrade (CSS only, NOT deployed)
- Only `resources/css/app.css` changed (`.sb-glass`). No backend, API, route, permission, menu or script change.
- Solid navy (#111827 with a subtle gradient), no blur or transparency; group panels #1C2538; active item #6945D8 with white text; text #F1F5F9; headings #A5B4D3; icons #C4B5FD; hover #293449; borders #344158; planned items #9CA9BE with a Planned badge.
- Menu text 14.5px / weight 500 (active 600); long labels wrap instead of being cut; clearer hover, focus ring and expanded states; slim purple scrollbar. Applies to the main and the company workspace sidebars.
- Checked: PHPUnit 216 pass, vitest 15 pass, typecheck, build, education browser check (incl. no overflow at 390/768 px, Bangla), screenshots of main, Bangla, workspace and mobile drawer.

### Phase 10A — Education workspace foundation for Life Support IT Institute (v0.10.0-step1, live)
- Additive migration `2026_12_18_000001`: `course_categories`, `courses`, `course_branches`, `class_batches`. Money is integer minor units (`fee_minor`).
- API under `/api/v1/education` (options, dashboard, categories, courses, batches); permissions `education.dashboard.view`, `education.category.view|manage`, `education.course.view|manage`, `education.batch.view|manage`. Company module `education` must be switched on; batches are branch-isolated.
- Registry: modules `education`, `courses`, `batches` are now implemented. Students, admissions, attendance, exams, certificates stay planned.
- Sidebar: the global menu gains one entry (Education workspace). Inside `/education` the sidebar shows the company workspace menu (screenshot structure; planned items disabled). Same design and behaviour.
- Dashboard: real figures only; unbuilt modules show "Planned". CEO overview company panels get real course and batch counts through `EducationOverviewProvider`.
- Four editable starter categories are seeded only for Life Support IT Institute (Mobile Point is NOT activated).
- No legacy data was imported and the old website was not touched.
- Tests: `EducationTest` (8). Browser check: `tests/e2e/education-check.cjs`.

### Sidebar order: Organization (Companies, Branches, Business Types) now sits right under Dashboard. Only the menu order changed; items, links and permissions are the same.

### Sidebar colour retune: violet glass matching the dashboard, grouped sections, smoother motion (NOT deployed)
- CSS only (`.sb-glass` in `app.css`): light = soft lavender glass, dark = deep indigo glass, violet accent; each open group sits in a soft panel; smooth hover, active and collapse transitions (off for reduced-motion).

### Sidebar glass look + automatic page refresh after a deploy (live)
- Sidebar restyled only visually (floating rounded glass panel, warm orange accent, light and dark, collapsed rail). Same menu items, links and behaviour. CSS block `.sb-glass` in `app.css`.
- Stale-file fix: the page shell is sent with `Cache-Control: no-cache`, hashed build files are cached for a year (`public/.htaccess`), `theme-init.js` carries a build id, and the page checks `/api/v1/build` when the tab is focused (and every 5 minutes) and reloads itself after a new deploy (waits while a dialog is open). Test: `BuildSyncTest`.

### Phase 06 step 1 — Customers, invoices, customer payments, receivables (v0.6.0-step1, sandbox, NOT deployed)
- Owner decisions: built on Simple Accounts (A-P6-1), delivered in three steps. This is step 1 only. Supplier bills, credit notes, refunds, fund transfers, treasury and owner investment/withdrawal are NOT built yet.
- Additive migration `2026_12_16_000001`: `financial_parties`, `invoices`, `invoice_items`, `receipts`, `receipt_allocations`.
- An issued invoice creates one earned income entry in `simple_entries` (through `FinanceService::record`); customer payments are normal `simple_payments`. No second ledger, no journals.
- Money is integer minor units; quantity is stored in hundredths; line totals round half-up; tax is 0 because no tax rules exist.
- Payments can be shared across several invoices; any unshared part is a customer advance only when the user confirms it (`keep_advance`). Advances are not income until applied to an invoice.
- API: `/api/v1/finance/{billing/options,parties,invoices,payments,receivables}`; pages `/finance/parties|invoices|payments|receivables`, printable invoice and money receipt; CEO overview shows receivables and customer advances.
- New permissions: `finance.party.manage`, `finance.invoice.manage`, `finance.payment.record`.
- Tests: `tests/Feature/BillingTest.php` (14 tests), `tests/e2e/billing-check.cjs`.

### CEO dashboard layout from the new reference (UI only, NOT deployed)
- `/ceo` now reads: greeting, filters, financial KPI row, Financial Performance chart (income vs expenses per company, real figures) beside a Lead Conversion gauge, lead-source tiles, lead cards, company cards. Order is done in CSS only, so the saved section order and the Customize feature keep working.
- Honest placeholders: the lead module does not exist, so the conversion gauge and lead-source tiles show "Not implemented" and a dash, never invented numbers. No monthly series exists in the API, so the chart is per company, not per month.
- Changed: `OverviewSection.tsx`, `DashboardPage.tsx` (greeting), `i18n/overview.ts`, scoped CSS. Sidebar, routes, API, database untouched.

### CEO dashboard glass look (LSIT-UI-001, visual only, NOT deployed)
- Only `/ceo` changed: the page is wrapped in `.ceo-glass` (DashboardPage, CEO variant only) and styled by scoped CSS in `app.css` (pastel light background, frosted cards, soft shadows; dark glass variant). Sidebar, top bar, other pages, routes, API, database and logic untouched. Screenshots: `docs/screenshots/ceo-glass/`.

### Phase 05 — Smart Income, Expense & Transaction Management (v0.5.0, sandbox build, NOT deployed)
- Built on the live Simple Accounts tables (owner decision A-P5-1). Additive migration `2026_12_15_000001`: `simple_categories`, `simple_accounts`, `simple_attachments`, `simple_recurring`, `simple_sequences`, `simple_status_history`; new columns on `simple_entries` and `simple_payments`.
- Dynamic income/expense categories with one level of subcategories, English + Bangla names, archive instead of delete. Per-company editable starter categories and a "Cash in Hand" account are seeded by `lsit:setup`.
- Payment accounts (cash, office cash, petty cash, bank, bKash, Nagad, Rocket, other) with balances.
- Pages: `/finance/income`, `/finance/expenses`, `/finance/transactions` (server-side filters, search, sort, pagination, detail with history), categories, accounts, recurring templates, reports, printable receipt/voucher.
- Expense approval gate (limit from settings, default BDT 3,000): over-limit goes to pending approval; split-expense detection; approve/reject needs the new permission `simple.entry.approve` (CEO, super admin).
- Idempotency key per company; per-company numbering `INC-yy-000001` / `EXP-...`; private attachments; corrections and reversals with reasons; draft entries; held funds (government fees, deposits) kept out of earned income.
- Recurring expense templates generate draft expenses only.
- Reports by category, branch, manager, account, company; manager finance panel; CEO overview shows pending requests and held funds.
- New permissions: `simple.category.manage`, `simple.account.manage`, `simple.entry.approve`, `simple.recurring.manage`. Finance module marked implemented.
- Tests: `tests/Feature/FinanceTest.php` (24 tests) and browser check `tests/e2e/finance-check.cjs`. The old `simple-accounts-check.cjs` was retired because its free-text entry form was replaced.

### Simple Accounts (v0.4.2, sandbox build, NOT deployed)
- New simple income/expense system for each company: `simple_entries` and `simple_payments` (additive migration `2026_12_14_000001`). Per-sector results by clicking a sector chip: collected income, expenses, profit, dues, "all work combined" card and a by-work-type table.
- API `/api/v1/simple-accounts/*` (summary, options, entries, create, pay, void). New permissions `simple.entry.view|record|void`. Entries are cancelled with a reason, never deleted; future dates are refused.
- The CEO overview financial section now reads these simple figures. The Phase 04 double-entry ledger is kept (backend, routes, tests) but hidden from the sidebar.
- Tests: 9 new PHPUnit tests, browser check `tests/e2e/simple-accounts-check.cjs` (26 checks); `phase04a-check.cjs` hide-section step now waits for the save.

### Sidebar order
- Sidebar sections reordered: Dashboard, Accounting, Management Tracking, Company Assets, Total Customer, Complaints, User and Roles, then Organization, Operations, HR, Reporting, System. Company Assets, Total Customer and Complaints are planned (no module yet) and show only under "Planned modules".

### Phase 04A — CEO business intelligence and full company overview (v0.4.1, sandbox build, NOT deployed)
- New read-only aggregation layer for `/ceo` (and Super Admin): `GET /api/v1/ceo/overview`, `/ceo/overview/filters`, `/ceo/overview/preferences` (GET/PUT/DELETE). No new business tables; one additive migration `2026_12_13_000001` adds nullable `user_preferences.dashboard_layout`.
- Financials come only from the Phase 04 ledger (revenue != collection, owner investment and internal transfers are not revenue, unconfirmed books -> not_configured / partially_available, no invented consolidated profit).
- Leads, lead sources, categories, daily closing, attendance and most alert types show "not implemented" (never zero). Sector provider contracts (education, agency, driving, land) declare metrics in `config/overview.php`.
- Global filters (7 presets + custom, company, branch, business type, manager), Asia/Dhaka dates, 60 s auto refresh (focus, pause when hidden, no overlapping requests), per-user layout preferences with reset, company panels with accent colors, branch and manager tables, alerts with drill-downs. English + Bangla (`i18n/overview.ts`).
- Tests: 18 new PHPUnit tests (159 total), browser check `tests/e2e/phase04a-check.cjs` (19 checks), screenshots in `docs/screenshots/phase04a/`.

### Phase 04 — Central accounting and double-entry financial engine (v0.4.0, sandbox build, NOT deployed)
- Added migration `2026_12_12_000001_phase04_accounting` (additive only): `accounting_books`, `chart_of_accounts`, `fiscal_years`, `financial_periods`, `journal_sequences`, `journal_entries`, `journal_lines`, `financial_accounts`, `opening_balance_batches`, `opening_balance_items`. Marks the `accounting` module as implemented.
- One book per company plus one group treasury book; branch is a dimension. Chart-of-accounts templates (common, education, agency, driving, land). Cash/bank/MFS financial accounts with balances derived from the ledger (no stored balance).
- Journal engine: draft -> posted -> reversed / cancelled; balanced, idempotent, concurrency-safe, gapless numbers, immutable once posted, corrected only by reversal. Opening-balance workflow, fiscal years and monthly periods (close / lock / reopen with reason).
- Reports: general ledger with running balance, trial balance, profit and loss (accrual), balance sheet, account balances, cash and bank. Consolidation is deliberately unavailable (no inter-company elimination yet).
- 18 new `accounting.*` permissions; `lsit:accounting-verify` integrity command; `AccountingPoster` integration contract for later modules.
- Frontend: 12 pages and a FINANCE sidebar group, English + Bangla (`resources/js/pages/accounting/`, `i18n/accounting.ts`), exact BigInt money helpers (`lib/money.ts`).
- Changed: three older assertions that expected accounting to be "planned" now expect "implemented".
- Not done by design: manager income/expense UI, expense approval, invoices, fund-transfer workflow, daily closing, payroll, imports, CEO financial dashboard, Phase 05.

### Phase 03.2 — Safe delete (owner-approved)
- `DELETE` for business types, companies, branches, users, departments, designations. A record is removed only if nothing references it (checked from the database's own foreign keys, so future tables block automatically); otherwise 409 `in_use` with the blocking record types and counts, and the UI says "Archive instead".
- Companies/branches really are removed (`forceDelete`; the models soft-delete by default). A company's module switches and settings go with it; a user's own role grants, assignments, preferences and sessions go with the user, but only if the account never signed in or acted (no login events, no audit entries), nobody else points at it, and its employee profile has no pay configuration.
- Five new CEO-only permissions: `organization.business_type.delete`, `organization.company.delete`, `organization.branch.delete`, `identity.user.delete`, `workforce.lookup.delete`. No self-delete, last-CEO guard, protected roles CEO-only. Every delete is audited (names/codes only).
- UI: "Delete" row action (permission-gated) with a confirm dialog and an "in use" explanation dialog, English + Bangla.
- Three Phase 02 tests that asserted "DELETE returns 405" were updated to the new rule.

### Phase 03.1 — Enterprise UI/UX & global design system (frontend only)
- New design tokens (owner palette), light and dark; Inter + Hind Siliguri type scale; 8/12px radii.
- Redesigned app shell: 248/72px sidebar with collapsible groups, active indicator and collapsed tooltips; header with search, company/branch selectors, language, theme, profile; responsive second row below 1024px.
- Redesigned CEO Command Center on real data: KPI cards, permission-based quick actions, company directory, compact manager list, activity, setup status, planned modules collapsed.
- Component library: `KpiCard`, `LinkButton`, `SearchInput`, `FilterBar`, `DateInput`, `Pagination`, `SectionHeading`, tabs with arrow-key navigation, dialog close buttons; unified `DataTable` (loading/empty/hover/scroll region).
- No backend, API, database or permission changes. New: `docs/DESIGN_SYSTEM.md`, `docs/PHASE_03_1_COMPLETION_REPORT.md`, `tests/e2e/phase03-1-ui-check.cjs`.

### 2026-12-08 — v0.2.1 Git auto-deploy support (sandbox build; NOT yet used on production)
Added: external `lsit-data` folder support in `bootstrap/app.php`; `lsit:post-deploy` command (backup → additive migrate → setup → verify → state/log); `DatabaseBackup` service (ERP tables only, mode 0600); root `deploy/root.htaccess`; `scripts/build-deploy-branch.sh` (builds the `deploy` branch, safety checks, push only with `--push`); 6 tests. Fixed: release zip no longer nests `release/`. A harmless `deploy-probe` branch exists on GitHub to test Hostinger's deploy behaviour. Docs: DEPLOYMENT_GUIDE, DECISION_LOG F-01..F-05, KNOWN_ISSUES K-27..K-29, TESTING_REPORT.

### 2026-12-08 — Phase 02: Company, Branch & Dynamic Business Management (v0.2.0, sandbox build, NOT deployed)
Added: company lifecycle (create/edit/activate/deactivate/archive/restore, logo upload, activity history), company profile with tabs, branch/operating-unit management (types, primary unit), dynamic business types with module templates, module registry (≈50 modules in 5 families; implemented vs planned vs enabled), expense-threshold inheritance (Global→Company→Branch, integer minor units), 13 new permissions, ~43 REST endpoints, additive migration `2026_12_10_000001`, switcher rules, EN/BN UI (~207 keys), 44 new tests (71 PHPUnit total) plus Vitest and Playwright checks, release tooling (`scripts/build-release.sh`, `deploy/phase02-updater.php`).
Changed: `/me` and `/dashboard` exclude archived records; OrganizationController replaced by Company/Branch controllers.
Fixed during testing: guest 401 vs 404, cross-DB sort order, module counter, release packaging and rollback gaps.
Docs updated: API_DOCUMENTATION, DATABASE_DESIGN, ROLE_PERMISSION_MATRIX, DECISION_LOG (E-01..E-08), TESTING_REPORT, KNOWN_ISSUES (K-18..K-26), DEPLOYMENT_GUIDE, IMPLEMENTATION_STATUS, CLAUDE.md, `PHASE_02_COMPLETION_REPORT.md`.
Not done: deployment (no channel, no verified backup), live verification, Phase 03.

### 2026-12-08 — Phase 01 deployed live (owner-instructed)
App unpacked to `/home/u849379485/lsit-business-os` (outside the web root); `.env` created on the server with a new APP_KEY; public files placed in `public_html`; first CEO created through a one-time self-deleting installer; old WordPress files moved to `/home/u849379485/wp-old-plush-20261208`. Repo: `robots.txt` now disallows all. See `KNOWN_ISSUES.md` K-13..K-17.

### 2026-12-08 — Phase 01: Core Foundation (sandbox build, not deployed)
Added: standalone Laravel 13 + React 19/TypeScript/Tailwind app; REST `/api/v1` (15 endpoints, see `API_DOCUMENTATION.md`); migrations for organization, users, scoped access, platform tables; scoped RBAC and company/branch isolation; hash-chained audit log; `lsit:setup`, `lsit:create-admin`, `lsit:audit-verify`; app shell, four dashboards, companies/branches/settings/audit/account pages; EN/BN, light/dark; tests (PHPUnit, Vitest, Playwright script); `API_DOCUMENTATION.md`, `TESTING_REPORT.md`, `KNOWN_ISSUES.md`.
Fixed during testing: unknown-username login returned HTTP 500 (security); mobile overflow; hamburger/collapse visibility.
Changed: architecture decision P-02 (Inertia) replaced by React SPA + REST (see `DECISION_LOG.md` A-15). `CLAUDE.md`, `IMPLEMENTATION_STATUS.md`, `DECISION_LOG.md`, `DEPLOYMENT_GUIDE.md` updated.
Not done: deployment, domain cut-over, 2FA, backups, mail, real-mail reset test (see `KNOWN_ISSUES.md`).

### 2026-12-08 — Phase 00: Project initialization and architecture audit
Added (documentation only; no application code):
- `CLAUDE.md` — standing instructions for all Claude sessions.
- `docs/PROJECT_OVERVIEW.md`, `MASTER_REQUIREMENTS.md`, `SYSTEM_ARCHITECTURE.md`, `DATABASE_DESIGN.md`, `ROLE_PERMISSION_MATRIX.md`, `ACCOUNTING_RULES.md`, `DESIGN_SYSTEM.md`, `SECURITY_POLICY.md`, `DEVELOPMENT_ROADMAP.md`, `IMPLEMENTATION_STATUS.md`, `CHANGELOG.md`, `DECISION_LOG.md`, `TESTING_STRATEGY.md`, `DEPLOYMENT_GUIDE.md`, `DATA_MIGRATION_PLAN.md`.
- New local Git repository initialised (branch `main`) in the Phase 00 sandbox.

Changed: nothing (no pre-existing files).
Removed: nothing.
Not done by design: no scaffold, no migrations, no installs, no production access.

### 2026-12-08 — Phase 03: Users, Managers, Employees & Permissions (v0.3.0, sandbox build, NOT deployed)
Added: migration `2026_12_11_000001_phase03_users_workforce` (additive only); user lifecycle (create, edit, suspend, activate, archive, restore, admin password reset), one-time initial passwords with forced change at first sign-in, login/security events, session list and revoke (own and, with permission, others'), role grant/revoke with history, permission overrides (allow/deny, deny wins), custom roles with scope limits, protected CEO/Super Admin roles, employees, departments, designations, salary-structure foundation, manager spending-limit foundation (Global→Company→Branch→Manager), planned permissions (listed, not grantable), CEO dashboard people cards and manager table, pages `/users`, `/users/new`, `/users/{id}`, `/managers`, `/managers/{id}`, `/employees`, `/departments`, `/designations`, `/roles`, `/sessions`, forced password-change screen, EN/BN strings.
Changed: `AccessService` (status check, overrides, explicit deny), `AuthController` and `AuthenticateApi` (events, forced password change, last activity), `SettingsResolver` (manager limit), dashboard summary (`people`).
Not done by design: accounting, expense workflow, payroll, attendance, 2FA, email delivery, Phase 04.



## Unreleased - company workspace tabs
- CEO sidebar group "Company workspaces" lists every company whose workspace is ready; each link opens that company's own menu in a new browser tab (`?company=` picks the company; per-tab memory). Setup now promotes planned education modules and switches the workspace on for authorised companies. New sectors add their workspace the same way.
- CRM overview: period filter (all, today, week from Saturday, month, year), serial lead list, same-width compact cards; unassigned, conversion and admission-outcome cards removed. Migration `2026_12_22_000001` archives the Website, TikTok, YouTube and Google lead sources of Life Support IT on the owner's instruction (restorable on the Lead sources tab). Same-time leads now keep entry order.

## Unreleased - LSIT-010E student attendance (Education workspace)
- New `/education/attendance` (inside the Life Support IT `/education` workspace, not `/ceo`): dashboard, take attendance (branch, course, batch, date, session; roster from enrolled students; present / absent / late / approved leave; mark all present; save draft; submit), history, daily report, monthly register, student / batch / course / instructor-submission reports, correction requests, manager review (approve or return).
- Migration `2026_12_25_000001_phase10e_attendance` (additive): `edu_attendance_sessions`, `edu_attendance_records`, `edu_attendance_corrections`. New permissions `education.attendance.view|take|manage`; new role Instructor; module `student_attendance` implemented and enabled for authorised education companies by `lsit:setup`.
- Education dashboard (`/education`) gets a real attendance block and a "Take Attendance" quick action; all existing sections are unchanged. `/ceo` and its APIs are NOT touched.

## Unreleased - LSIT-010F-01 exams and results (Education workspace)
- New `/education/exams` (inside the Life Support IT `/education` workspace; `/ceo` and its APIs untouched): overview with 16 live cards, examinations list and create form with configurable components, exam schedule (day, week, month), marks entry grid (`/education/exams/{id}/marks`), results, merit list, 15 reports with CSV and print, grading settings (exam categories and grading policies).
- Migration `2026_12_26_000001_phase10f_exams_results` (additive): `edu_exam_categories`, `edu_grading_policies`, `edu_grading_ranges`, `edu_exams`, `edu_exam_components`, `edu_exam_roster`, `edu_exam_marks`, `edu_exam_results`, `edu_exam_reviews`, `edu_exam_schedule_changes`, `edu_exam_corrections`. Module `examinations` is now implemented. New permissions `education.exam.view|manage|settings|marks|review|approve|publish|correct|correct_approve|export`.
- Services: `ResultCalculator` (one exact integer calculation), `ExamService`, `ExamInsights`, `ExamSettings`, `ExamNotifier`. Education dashboard gets an exams block and quick actions (Create Exam, Enter Marks, View Results); student profile gets an Exams and Results section.
- No financial change, no certificate generation, no CEO provider wiring (contract only).

## Unreleased - LSIT-010F-02 certificates (Education workspace)
- New `/education/certificates` (inside `/education`; `/ceo` and its APIs untouched): overview (8 cards), Generate (student, eligibility, preview, issue, download, print), Bulk (idempotent issue, ZIP, combined PDF), History (open, correction request/approval, revoke), Verification (number or link, optional camera QR scan on explicit click), Reports (8 reports, CSV, print), Template Settings (numbering, policy, locked template map).
- Certificate PDFs are drawn on the owner's ORIGINAL design: `resources/certificate/master-v1.pdf` is the original with only the sample student text removed (not covered); `CertificatePdf` (FPDI + TCPDF) overlays the mapped fields and a real vector QR. Rebuild script `scripts/certificate/build_master.py`; visual regression `scripts/certificate/compare.py`. The original PDF (a real student's data) is NOT in the repository.
- Migration `2026_12_27_000001_phase10f_certificates` (additive): templates, template versions, sequences, certificates, events, corrections. Permissions `education.certificate.*` (12). Module `certificates` implemented.
- Public `/verify/certificate/{token}` (no login, throttled, noindex): number, name, course, duration, issue date, status only.
- Composer: `setasign/fpdi`, `tecnickcom/tcpdf` (^6). Fonts: Tinos, Roboto (Apache-2.0).
- Education dashboard gets a certificates block and a Generate Certificate quick action; student profile gets a Certificates section. No financial change, no CEO wiring (provider contract `CertificateService::dashboardBlock` only).

## Unreleased - admission form sections
- `/education/admission` regrouped into Admission (date, student ID, course, batch, class start date from the batch, class days/time), Student, Contact, Fee and payment, Source, Extra. The unclear "ST batch" field is now "Old batch number (optional)" in an Extra section with an explanation. Batch list now sends start date, days and time. No database change.

## Unreleased - impossible year guard
- Batch dates (education) must be in 2000-2100 and student dates in 1940-2100; the batch form date pickers have the same limits. Fixes a typo such as year 0206 being saved. No database change.

## Unreleased - admission without batch, coloured sections
- Students can be admitted with no batch and given one later: new "Give batch" box on the student profile, "Waiting for batch" filter and badge in the students list (`GET /education/students?no_batch=1`). Empty-batch message explains this. Admission form sections each have one soft colour. No database change.

## Unreleased - batch list and course completed fixes
- Admission/profile: the batch payload now sends class days as a list (it crashed the admission form once a batch was picked) and the branch name; batches of the course in OTHER branches are listed disabled under a heading so it is clear why the branch has none. Profile header gets "Mark course completed" / "Mark running again" buttons. A status-only, batch-only or payment-date-only update no longer re-validates old stored values (could block saving). No database change.
