# Implementation Status

Last updated: 2026-12-08 (Phase 01 live; Phase 02 built and tested in the sandbox, NOT deployed).
This is the honest status board. An item moves to **Implemented** only when code exists and is tested; "Deployed" is tracked separately.

## Summary
- Phase 01 (Core Foundation) was built and tested in the sandbox, then **deployed live** at https://lsitoffice.lsitagency.com/ (same folder as plush-mediumblue-jellyfish-58.hostingersite.com) on the owner's explicit instruction, **without a backup** and replacing the old WordPress site (files moved, not deleted). See `KNOWN_ISSUES.md` K-13..K-17.
- Stack as built: Laravel 13 / PHP 8.3, React 19 + TypeScript + Tailwind 4 + Vite, session auth, REST `/api/v1`, MariaDB/MySQL (SQLite for tests/dev only).
- Tests: 27 PHPUnit (SQLite and MariaDB 10.11), 7 Vitest, 22 browser checks — all passed in the sandbox. See `TESTING_REPORT.md` for what was **not** executed.
- Repository: local Git, branch `main`; Phase 01 files are uncommitted; no remote configured.

## Phase status
| Phase | Status |
|-------|--------|
| 00 Initialization and audit | Done |
| 01 Core foundation | **Live** (owner-instructed deploy); live checks limited to public routes and a wrong-password login; owner sign-in not yet confirmed |
| 02 Company, branch & dynamic business management | **Built and tested in the sandbox (v0.2.0); NOT deployed** — blocked: no server write channel, no verified backup (K-18) |
| 04 Central accounting and double-entry engine | **Built and tested in the sandbox (v0.4.0); NOT deployed** — see `PHASE_04_COMPLETION_REPORT.md` |
| 05–13 | Planned; Not authorized |

## Phase 01 modules
| Area | Status |
|------|--------|
| Standalone Laravel + React app, REST API, session/CSRF auth | Implemented (sandbox) |
| Login, logout, password change, throttling, audit of auth events | Implemented (sandbox) |
| Password recovery by email | Implemented but honest 503 until mail is configured; **not tested with real mail** |
| Companies, branches, departments tables; 6 companies + 7 branches seeded by `lsit:setup` | Implemented (sandbox) |
| Scoped RBAC (group / company / branch), 17 permissions, 7 roles, server-side checks, IDOR 404 | Implemented (sandbox) |
| Module registry (implemented vs planned) | Implemented (sandbox) |
| Append-only hash-chained audit log + `lsit:audit-verify` | Implemented (sandbox) |
| Secure first-admin CLI (`lsit:create-admin`), no default passwords, no registration | Implemented (sandbox) |
| App shell: sidebar from server navigation, topbar, search, company/branch switcher, light/dark, EN/BN | Implemented (sandbox) |
| Dashboards: CEO, Super Admin, Manager, Employee (real counts only; no finance figures) | Implemented (sandbox) |
| Companies, Branches, Settings, Audit Logs, Account pages | Implemented (sandbox, read-only except account) |
| Expense approval threshold BDT 3,000 stored in settings | Implemented (stored; no expense module yet) |
| Two-factor authentication | Planned |
| Backups, mail provider | Planned / owner input needed |
| Create/edit users and roles | Planned (user/role UI not part of Phase 02) |

## Phase 02 modules (sandbox; not deployed)
| Area | Status |
|------|--------|
| Company create/edit/activate/deactivate/archive/restore, logo upload, search/filter/sort/paging | Implemented (sandbox) |
| Add Company form (5 sections, one DB transaction, duplicate-submit guard) and Company Profile (Overview, Branches, Modules, Settings, Activity tabs) | Implemented (sandbox) |
| Branch / operating-unit management (5 types, primary unit, unique code per company) | Implemented (sandbox) |
| Dynamic business types (+ editable module templates) | Implemented (sandbox) |
| Module registry (≈50 modules, 5 families; implemented vs planned vs enabled; essential modules locked) | Implemented (sandbox); only 5 core modules are operational, the rest are **Planned** |
| Expense-threshold inheritance Global→Company→Branch (minor units) | Implemented (stored; no expense module yet) |
| 13 new permissions, ~43 API endpoints, additive migration, audit of every lifecycle action | Implemented (sandbox) |
| Switcher rules (All companies only for group-wide users; archived hidden; inactive flagged) | Implemented (sandbox) |
| Release zip + one-time updater | Built and simulated in the sandbox; **never run on production** |
| Deployment of Phase 02 to lsitoffice.lsitagency.com | **Not done** (blocked) |
| Employees, manager workflow, payroll, accounting, income/expenses, admissions, agency projects, driving/land management, device monitoring | Planned (out of scope; Phase 03+ not started) |

Tests (sandbox): 71 PHPUnit (SQLite and MariaDB 10.11), 11 Vitest, typecheck, build, 44 browser checks — see `TESTING_REPORT.md`.

## Later phases (all Planned, Not authorized)
Accounting engine, treasury, expenses · CEO/Manager control centers, daily closing · Education engine · Agency engine · Driving Academy · Land Consultancy · HR/payroll · Tasks/assets/inventory · Migration center · Automation/reporting/backup · Full test pass and production deployment · Portals, endpoint agent, Google Sheets (Future).

## Phase 00 audit results (facts, with limits)

Sandbox where the audit ran (NOT production):
- OS Ubuntu 24.04.5 LTS, 4 CPU, 15 GiB RAM, ~61 GiB free disk.
- PHP 8.3.6 (extensions include intl, mbstring, pdo_mysql, redis, sodium, gd, zip, curl, openssl), Composer 2.8.12, Node 22.23.5, npm 10.9.9, pnpm 10.28.0, yarn 1.22.22, Git 2.43.0.
- Redis 7.0.15 installed but not running. MySQL/MariaDB not installed. Nginx/Apache not installed. Docker CLI present, daemon not running.
- Working directory was empty; no existing repository, WordPress or application files.

Not available / not checked:
- Production server OS, PHP, Composer, Node, database, Redis, web server, SSL, disk, memory, existing site files, deployment setup: **unknown** (host blocked from the sandbox; no server access was provided or attempted).
- Whether an existing site is already deployed at lsitoffice.lsitagency.com: **unknown**.
- No tests were run (no code exists).

## Last verified
Sandbox only, 2026-12-08: see `TESTING_REPORT.md`. Nothing is deployed; the live WordPress site was not modified by Phase 01 work.

## Phase 03 modules (sandbox; not deployed) — v0.3.0
| Area | Status |
|---|---|
| User create/edit/suspend/activate/archive/restore, admin password reset, one-time password, forced change | Implemented, tested |
| Login history, session list/revoke (own + permitted others) | Implemented, tested (session listing needs the database session driver) |
| Roles (7 system + custom), duplicate, archive, protected roles, scope limits | Implemented, tested |
| Permission catalog with Planned flag, overrides (deny wins), anti-escalation, last-CEO protection | Implemented, tested |
| Employees (types/statuses, one company, authorised branches), departments, designations | Implemented, tested |
| Salary structure (history, exact minor units, restricted view) | Foundation only — no payroll |
| Manager spending limit Global→Company→Branch→Manager | Foundation only — no expense workflow uses it |
| Dashboard people cards + manager table, navigation, EN/BN, mobile | Implemented, browser-checked (Chromium) |
| 2FA, email delivery of passwords/resets, attendance, payroll, accounting | Planned / not started |
**Deployment of Phase 03: NOT done.** See `PHASE_03_COMPLETION_REPORT.md` and `KNOWN_ISSUES.md` K-30.

## Phase 03.1 — UI/UX & design system (sandbox; not deployed)
Implemented: design tokens, light/dark themes, typography scale, app shell (sidebar/header), CEO dashboard redesign, shared component library and DataTable standard, responsive checks at 1920/1440/1366/1024/768/390, Bangla and dark screenshots. No backend change. **Deployment: not done** — awaiting owner review. See `PHASE_03_1_COMPLETION_REPORT.md`.

## Phase 03.2 — Safe delete (sandbox; not deployed)
Implemented and tested: delete for business types, companies, branches, users, departments, designations with in-use protection, audit and CEO-only permissions. **Deployment: not done**, awaiting owner approval.


## Phase 10B - CRM engine for Life Support IT (steps 1-3: backend, screens, marketing campaigns; sandbox, not deployed)
- Phase 10A admission + students (form, camera photo, profile, fee invoice and payments, CRM source link) implemented in the sandbox; exams and certificates still planned. Not deployed.
- Marketing dashboard (today/month/total cards, charts, SMS count records) implemented in the sandbox; not deployed.
- Step 4b: notifications (in-app), reports + CSV, manager review implemented. Phase 10B complete in the sandbox; see the completion report. Not deployed.
- Step 4a: CEO overview provider, Education dashboard cards and quick actions implemented. Notifications, CRM reports/CSV, review workflow, completion report still Planned.
- Step 3 marketing: campaigns, lead attribution, spend via Phase 05 expenses, cost per lead with valid data only. Linking an existing expense exists in the API only (no screen yet). Notifications, dashboards, CEO provider, reports still Planned.
- Step 2 screens: CRM page and lead profile implemented (marketing, notifications, reports, CEO provider still Planned).
- Implemented and tested: sources, leads, office visitors, duplicate warning, assignment with history, pipeline and priority, follow-ups, timeline, overview metrics, `/api/v1/crm`, permissions and roles.
- Planned (not built): screens and sidebar activation (Visitors and Follow-up, Marketing stay Planned), marketing campaigns and expense link, notifications, Education and CEO dashboard integration, CRM reports and CSV export, review workflow, duplicate merge, admission handoff UI.

## Phase 10A - Education workspace foundation (v0.10.0-step1, sandbox, not deployed)
- Implemented: course categories (CRUD, archive, Bangla names), courses (fee in minor units, duration, branches, archive), class batches (branch isolated, instructor from staff, class days and time, capacity), education dashboard (real figures, unbuilt modules marked Planned), company workspace sidebar, CEO overview education block, audit logs.
- Planned (not built): students, admission, attendance, exams and results, certificates, leads and follow-ups, marketing, complaints, tasks, assets, class routine, IT plans.
- Not verified: MariaDB run of the new migration, backup restore, MFA.

## Phase 06 step 1 - Customers, invoices, payments, receivables (v0.6.0-step1, sandbox, not deployed)
- Implemented: customers with duplicate warning and statement, draft/issue/cancel invoices with line items, invoice numbering, partial and multi-invoice payments, customer advances and applying them, receivables with aging, printable invoice and money receipt, CEO overview receivables and advances, EN+BN UI.
- Not implemented: supplier bills and payables, credit notes, refunds, fund transfers, treasury, owner investment/withdrawal, inter-company, tax, PDF export, accrual revenue at invoice issue, journals. Concurrency on MariaDB not run.

## Phase 05 - Smart income/expense (v0.5.0, sandbox, not deployed)
- Implemented: categories and subcategories (EN/BN), payment accounts, income and expense entry, transactions list with filters, approval gate and pending approval, split detection, idempotency, numbering, attachments, correction and reversal, drafts, recurring drafts, reports, manager panel, CEO overview lines, printable receipt/voucher, EN+BN UI, audit entries.
- Not implemented: chart-of-accounts mapping, accounting periods, PDF export (print only), automatic recurring scheduler (generation is by action), MariaDB concurrency test for numbering.

## Simple Accounts (sandbox, not deployed)
- Implemented: income/expense entries, partial payments, void, per-sector summary, by-work-type table, CEO overview integration, EN+BN UI.
- Not implemented: per-sector cash management, invoices, approvals, daily closing, exports (shown as Planned).

## Phase 04A - CEO overview (sandbox, not deployed)
- Implemented: aggregation API, filters, preferences, ledger-based financial overview, company/branch/manager panels, alerts, EN+BN UI, auto refresh. 
- Not implemented (shown as such, never zero): leads, lead sources, categories, cash collection, daily closing, attendance, expense approvals, inter-company elimination, export formats.

- LSIT-010E student attendance implemented in the Education workspace (`/education/attendance`) and the Education dashboard (sandbox, not deployed): take / draft / submit, history, daily, monthly, student, batch, course and instructor reports, corrections, manager review. CEO integration deferred (decision A-P10E-4). Current active sector: Life Support IT Institute `/education`.

- LSIT-010F-01 exams and results implemented in the Education workspace (`/education/exams`) (sandbox, not deployed until the owner types "live push"): categories, exams with components, scheduling with conflict checks, roster snapshot, exam attendance, marks entry grid, central result calculator, grading policies, review/approve/publish workflow, corrections with revisions, retakes, merit list, marksheet (browser print), student profile section, 15 reports with CSV, in-app notifications. CEO integration and certificates are not started.

- LSIT-010F-02 certificates implemented in the Education workspace (`/education/certificates`, `CertificateService`, `CertificatePdf`) (sandbox, not deployed until the owner types "live push"). Bangla-script names are blocked (PDF engine cannot shape Bengali); MariaDB migration/concurrency run NOT executed. See `docs/PHASE_10F_02_CERTIFICATE_COMPLETION_REPORT.md`.
- LSIT-010H-01 monthly management report implemented in the sandbox (`MonthlyReportService`, `ReportCollector`, `ReportTemplates`, `ReportDocument`; screens `/education/reports/monthly`, `/ceo/monthly-reports`, `/ceo/report-templates`), not deployed until the owner types "live push".
- LSIT-010I centre staff (hire, own attendance), staff attendance review, monthly salary (as an ordinary expense) and daily cash closing implemented in the sandbox (`App\Services\Education\Staff`, `/education/staff*`, `/education/cash`, `/education/my-attendance`), not deployed until the owner types "live push". NOT built: automatic absent marking, salary deductions rules, payroll runs, shifts/late-time rules, cash handouts as accounting entries.
- LSIT-010I-2 office desk (assignments, complaints, assets, monthly budget plan, daily staff report) and the Management / Staff section sidebar implemented in the sandbox (`OfficeService`, `/education/assignments|complaints|assets|budget|my-work|daily-reports`), not deployed until the owner types "live push". NOT built: attachments on complaints, budget-vs-actual comparison, reminders for late daily reports.
- LSIT-010I-4 manager tracking page for the CEO and manager self-attendance/daily report implemented in the sandbox (`TrackingService`, `/education/tracking`), not deployed until the owner types "live push". NOT built: automatic alerts, late-arrival rules, weekly off days.
- LSIT-010I-5 late rule (after 10:30), monthly tracking report with pie charts implemented in the sandbox, not deployed until the owner types "live push". NOT built: leave marking for managers, alerts to the CEO, per-branch office hours, CSV/PDF export of the monthly tracking report.
