# CLAUDE.md — LSIT Business OS

Standing instructions for every Claude session working in this repository.
Read this file fully, then read the documents listed under "Read before you work".

## What this project is

LSIT Business OS is a long-term, production-grade, multi-company ERP and central
business management platform for the LSIT group of businesses.
Production domain: https://lsitoffice.lsitagency.com/

It is NOT a CRM demo, a WordPress dashboard, or a throwaway prototype.

## Current status

- Phase 00 (initialization and architecture audit): done.
- Phase 01 (core foundation): built, tested and deployed live (owner-instructed, no backup — K-13). Laravel + React SPA, REST `/api/v1`. See `docs/TESTING_REPORT.md` and `docs/KNOWN_ISSUES.md`.
- Phase 02 (company, branch & dynamic business management): built and tested (v0.2.0); live since the 2026-12-09 Git cutover together with Phase 03 (owner confirmed the live dashboard from a screenshot). See `docs/PHASE_02_COMPLETION_REPORT.md`.
- Phase 03 (users, managers, employees, roles & permissions): built and tested (v0.3.0); live since the 2026-12-09 Git cutover (`deploy` branch, Hostinger auto-deploy). See `docs/PHASE_03_COMPLETION_REPORT.md`, `docs/KNOWN_ISSUES.md` K-30.
- Phase 03.1 (enterprise UI/UX & global design system): built and tested in the sandbox on branch `phase-03-1-ui`, **not deployed**, awaiting owner review. All UI work must follow `docs/DESIGN_SYSTEM.md`.
- Phase 04 (central accounting & double-entry financial engine): built and tested in the sandbox on branch `phase-04-accounting` (v0.4.0), **not deployed**, awaiting owner review. See `docs/PHASE_04_COMPLETION_REPORT.md`.
- Phase 04A (CEO business intelligence & full company overview): built and tested in the sandbox on branch `phase-04a-ceo-overview` (v0.4.1), **not deployed**. See `docs/CEO_FULL_OVERVIEW_COMPLETION_REPORT.md`.
- Phase 05 (smart income, expense & transaction management): v0.5.0, **live** (pushed on the owner's "live push"), built on Simple Accounts. See `docs/PHASE_05_COMPLETION_REPORT.md`.
- Phase 06 (invoices, payments, dues, treasury): owner-approved, delivered in three steps on Simple Accounts. Step 1 (customers, invoices, payments, receivables) is **live** (v0.6.0-step1).
- Phase 06 step 2: backend built on branch `phase-06-step2` (unmerged, no screens yet). Step 3 not started.
- Phase 10A (education foundation for Life Support IT Institute): v0.10.0-step1 **live** (pushed on the owner's "live push"). Students, admission, attendance, exams, certificates are planned.
- Phase 10B (CRM, visitors, follow-ups, marketing for Life Support IT): complete in the sandbox (backend, screens, marketing, CEO provider, dashboards, notifications, reports/CSV, review) on branches `phase-10b-crm` / `phase-10b-step3`, **not deployed**. See `docs/PHASE_10B_CRM_MARKETING_COMPLETION_REPORT.md`. STOP: Phase 10C not started.
- **ACTIVE SECTOR (LSIT-010E scope correction):** Life Support IT Institute, workspace `/education`. All upcoming Education tasks (attendance, exams, certificates, routines) are built inside `/education`. Do NOT switch to the CEO dashboard (`/ceo`), its sidebar or its APIs, and do not start other companies, unless the owner says so. CEO integration of a new Education module is documented and deferred until the owner asks.
- LSIT-010E student attendance: implemented in the sandbox (`/education/attendance`, `AttendanceService`), not deployed until the owner types "live push".
- LSIT-010F-01 exams and results: implemented in the sandbox (`/education/exams`, `ExamService`, `ResultCalculator`), not deployed until the owner types "live push". 
- LSIT-010F-02 certificates: implemented in the sandbox (`/education/certificates`, `CertificateService`, `CertificatePdf`), not deployed until the owner types "live push". STOP after 010F-02.
- LSIT-010I centre staff, staff attendance, salary and daily cash: implemented in the sandbox (`/education/staff`, `/education/cash`), not deployed until the owner types "live push".
- LSIT-010I-2 office desk (assignments, complaints, assets, budget plan, daily report) and Management / Staff section menu: implemented in the sandbox, not deployed until the owner types "live push".
- LSIT-010I-4 manager tracking (CEO page) and manager self-attendance: implemented in the sandbox, not deployed until the owner types "live push".
- LSIT-010H-01 monthly management report: implemented in the sandbox (`/education/reports/monthly`, `/ceo/monthly-reports`, `/ceo/report-templates`), not deployed until the owner types "live push".
- Phase 07 to 09 and later: NOT started. Do not start a phase without explicit written authorization from the owner.
- See `docs/IMPLEMENTATION_STATUS.md` for the truth. Run `php artisan test`, `npm test`, `npm run typecheck`, `npm run build` before claiming anything works.

## Read before you work

Always read first:
1. `docs/IMPLEMENTATION_STATUS.md` — what really exists vs. what is only planned.
2. `docs/DECISION_LOG.md` — approved, proposed and unresolved decisions.
3. `docs/DEVELOPMENT_ROADMAP.md` — which phase is authorized.

Then read what your task touches:

| If you touch...                         | Read                                   |
|-----------------------------------------|----------------------------------------|
| Any new feature or scope question       | `docs/MASTER_REQUIREMENTS.md`          |
| Code structure, modules, infrastructure | `docs/SYSTEM_ARCHITECTURE.md`          |
| Tables, migrations, models              | `docs/DATABASE_DESIGN.md`              |
| Roles, permissions, policies            | `docs/ROLE_PERMISSION_MATRIX.md`       |
| Money, journals, reports, expenses      | `docs/ACCOUNTING_RULES.md`             |
| UI, components, colours, i18n           | `docs/DESIGN_SYSTEM.md`                |
| Auth, files, logs, secrets, devices     | `docs/SECURITY_POLICY.md`              |
| Tests                                   | `docs/TESTING_STRATEGY.md`             |
| Deploy, servers, backups                | `docs/DEPLOYMENT_GUIDE.md`             |
| Importing Excel/Sheets data             | `docs/DATA_MIGRATION_PLAN.md`          |

Documents separate five kinds of statements. Never confuse them:
**Approved** (owner decided) · **Proposed** (suggested, not yet approved) ·
**Unresolved** (open question) · **Implemented** (exists in code and tested) · **Future/Planned**.
Do not treat Proposed or Planned items as built or as final.

## Non-negotiable rules (from the owner's governance list)

1. Inspect existing code before changing anything. Review uncommitted changes (`git status`, `git diff`) first.
2. Preserve existing working features.
3. Never run destructive production operations without explicit authorization. Never reset or drop a production database. Never overwrite unrelated applications or hosting directories.
4. Use Git. Use versioned database migrations only. Never edit an already-applied migration; add a new one.
5. Write automated tests for every new module. Never claim a test passed unless you ran it.
6. Document every architectural change (update the relevant doc, `DECISION_LOG.md`, `CHANGELOG.md`, `IMPLEMENTATION_STATUS.md`).
7. Keep modules independent and reusable. Do not duplicate business logic. Education engine is shared by Life Support IT and Mobile Point; agency engine is shared by LSIT Agency and Women's Fight Agency.
8. Financial operations run inside database transactions.
9. Every screen needs loading, empty, validation, success and error states.
10. Never add fake working buttons or present unfinished modules as functional. Hide or mark them "Planned".
11. Never deploy incomplete features to production.
12. Do only the authorized phase. Do not automatically start the next phase.

## Phase 02 conventions (implemented)
- Company/branch status is `active | inactive | archived`; archive hides a record and keeps history; restore → active. **Superseded in Phase 03.2:** unused records can also be physically deleted (safe delete, CEO-only permissions); anything referenced elsewhere answers 409 `in_use` and must be archived instead. Never bypass `App\Services\SafeDelete`.
- Module state = registry `implemented|planned` + per-company `enabled`; only implemented AND enabled is operational. Never present a Planned module as working.
- Expense threshold lives in `settings` (Global→Company→Branch inheritance, integer minor units); changing it needs `organization.company_settings.manage`.
- Production updates: additive migrations only; never `migrate:fresh/reset`; deploy via the release zip + updater (`docs/DEPLOYMENT_GUIDE.md`) only after a verified backup and owner approval.

## Hard technical rules

- **Authorization is enforced on the server.** Frontend visibility is never a security control.
- **No hardcoded role checks** (`if role == 'ceo'`). Check permissions through policies/gates.
- **Company isolation:** every tenant-owned table has `company_id`; every tenant-owned model uses the company scope; cross-company access happens only through explicit, audited group-reporting services.
- **Money:** integer minor units (or exact DECIMAL) plus a currency code. Never `float`/`double` for money. Default currency BDT.
- **Posted journal entries are immutable.** Fix mistakes with reversal and adjustment entries. Every posted entry must balance.
- **Internal transfers** never create revenue or expense. Consolidated reports eliminate inter-company items.
- **Secrets:** never put passwords, API keys, tokens or `.env` values in code, docs, logs, screenshots, commits or reports. No default production passwords. No public registration for staff accounts.
- **Monitoring limits:** no covert surveillance (no keystroke capture, hidden screenshots, webcam/microphone, private messages, personal-device tracking). Only disclosed, company-managed devices and in-app activity.
- **Time:** store UTC, display Asia/Dhaka. **Text:** no hardcoded UI strings; use translation keys (English + Bangla).
- Dashboard numbers come from validated database queries, never hardcoded data.

## Working style

- Be honest in reports: say what was not run, not verified, or not possible. Do not fabricate results.
- When a requirement is ambiguous, record it as Unresolved in `DECISION_LOG.md` and ask; do not guess on money, security or data-isolation questions.
- Keep the owner's language simple in conversation. Technical detail belongs in the docs.
- Ask before taking any outward-facing or hard-to-reverse action (deploying, sending, deleting, pushing to remotes).

## Update duties at the end of every task

- `docs/IMPLEMENTATION_STATUS.md` — move items between Planned / In progress / Implemented only when true.
- `docs/CHANGELOG.md` — what changed.
- `docs/DECISION_LOG.md` — any new decision or newly resolved question.

## Phase 03 conventions (implemented)
- Account status `active|suspended|archived` (users) vs employment status (employees) are separate. Passwords are only ever system-generated one-time values; never log or audit them.
- Permission checks stay in `AccessService` (deny overrides win); delegation rules live in `UserAccess` (no self-change, protected roles CEO-only, anti-escalation, last-CEO guard). Cross-scope targets answer 404.
- Planned permissions have `status='planned'` and can never be granted. Salary/limit are foundations only.

## Phase 04 conventions (implemented)
- Accounting lives in `App\Services\Accounting`. Posted journals are immutable; fix with reversal. Never add UPDATE/DELETE routes for journals, never store a balance column, never use floats for money (API money is decimal strings).
- Other modules post only through `AccountingPoster` (needs source_module, source_id, idempotency_key; no `manual`). Book access goes through `BookAccess` (404 outside scope).
- Run `php artisan lsit:accounting-verify` and `lsit:audit-verify` after any change touching the ledger. Do not post test journals on production.

## Phase 04A conventions (implemented)
- The CEO overview is aggregation only (`App\Services\Overview`); never add manual CEO tables. Figures come from the Phase 04 ledger and module providers; missing modules answer `not_implemented`, never zero.
- **CEO Overview Integration is a mandatory acceptance requirement for every future sector module** (register a provider and its metrics in `config/overview.php`, expose availability states, add tests, show data on `/ceo` automatically).

## Simple Accounts conventions (implemented)
- Day-to-day accounts use `App\Services\SimpleAccounts` (entries + payments, minor units, void not delete). The Phase 04 ledger stays but is hidden from the sidebar; do not delete it.
- The CEO overview financial section reads simple figures; new sector modules still register providers per Phase 04A.

## Phase 06 conventions (step 1 implemented)
- Billing lives in `App\Services\SimpleAccounts\InvoiceService`. An issued invoice is ONE earned `simple_entries` row created through `FinanceService::record`; customer payments are `SimpleAccountsService::addPayment`. Never add a second ledger or post journals.
- Invoice math is integer-only (qty in hundredths, half-up rounding). Never edit an issued invoice; cancel only drafts. Unshared payment amounts need an explicit advance confirmation.

## Phase 05 conventions (implemented)
- Finance lives in `App\Services\SimpleAccounts\FinanceService` (single create path `record()`), `FinanceReports`, `FinanceDefaults`. Never create `simple_entries` outside `record()`; never edit a recorded entry (reverse or correct).
- Only `nature=earned` income counts as revenue; held funds are reported separately. Expense approval gate uses `SettingsResolver::managerLimit`; approval needs `simple.entry.approve`.
- Attachments are private (`local` disk) and served only through the authenticated controller.

## Phase 10A conventions (implemented)
- Education lives in `App\Services\Education` (`EducationService`, `EducationDashboard`, `EducationDefaults`). Every route needs the company module `education` ON and the matching `education.*` permission; batches are branch-scoped. Never hardcode company or branch IDs.
- The workspace sidebar comes from `config('lsit.workspaces')` through `NavigationBuilder::workspace()`; the global sidebar is not changed except one entry. Planned items stay disabled.
- Dashboards show real figures or "Planned"; never an invented zero. New education modules must add their metrics to `EducationOverviewProvider` (CEO overview).

## PERMANENT ARCHITECTURE: organisation hierarchy (LSIT-ORG-001) - applies to every sector phase
- Hierarchy: CEO > Super Admin > Company Manager > Branch Manager > Staff. Every staff member belongs to one company and works through an individual account with company-scoped roles and granular permissions (view, create, edit, archive, submit, review, approve, assign, export, manage) and record scopes (own, assigned, department, branch, company).
- ONE ENTRY, MULTIPLE AUTOMATIC REPORTS: a staff entry must feed the staff, branch manager, company manager, company reports and the CEO overview through the module's provider, with no duplicate entry. Money comes from the accounting source only; pending, reviewed, approved and posted must be distinguishable.
- Operational records keep company, branch, department, created-by, assigned staff, responsible manager, timestamps, review status and review history. Review lifecycle (Draft, Submitted, Reviewed, Approved or Returned) is configurable per module; do not require approval for routine work unless the module policy says so.
- Staff never edit or delete posted financial records. A manager's expense authority (default 3,000 BDT) is never inherited by staff. Company managers cannot grant beyond their own delegation, cannot create CEO, Super Admin or unrestricted manager accounts, and cannot touch other companies.
- Do not impose one company's workflow on another. Wait for the owner's sector instructions. Status of this architecture: see the gap table in `docs/ROLE_PERMISSION_MATRIX.md`.

## Phase 10B conventions (implemented)
- CSV exports go through `CrmReportService::safeCell` (formula-injection protection) and are audited. Notifications are computed on open and stored once per user.
- Campaign spend is never stored in the CRM: add it through `CampaignService::addExpense` (Phase 05 `FinanceService::record`); one expense links to one campaign. Cost per lead only with recorded spend and at least one lead.
- CRM lives in `App\Services\Crm` (`CrmService` writes, `CrmQuery` reads and the single metric definition, `CrmDefaults`). Every route needs module `education_crm` ON for the company plus the matching `crm.*` permission; own-record rule via `CrmQuery::leads()`.
- Never create leads outside `CrmService::createLead`/`recordVisitor`; never count visits or activities as leads; one primary source per lead; sources are archived, never deleted. Dashboards must call `CrmQuery::metrics`, not their own queries.

## Education attendance conventions (LSIT-010E, implemented)
- Attendance lives in `App\Services\Education\AttendanceService`; every query is scoped there (company, manager branches, instructor's own batches). One session per batch + date + slot; only submitted/reviewed sessions count; a submitted session changes only through an approved correction. Rate = (present + late) / (present + late + absent); leave excluded. Never count student-class records as unique students.
- `AttendanceService::dashboard()` is the reusable provider for future CEO integration (not wired).

## Education exams conventions (LSIT-010F-01, implemented)
- Exams live in `App\Services\Education` (`ExamService` writes and scope, `ResultCalculator` is the ONLY place that computes totals, pass and grades, `ExamInsights` reads, reports and dashboard block, `ExamSettings` categories and grading policies). Never compute results in controllers or the frontend; absent is never zero; missing required marks mean incomplete.
- Exam lifecycle and result lifecycle are separate. No self-approval. Published results are immutable: corrections create a new revision; retakes are linked exams. The grading and component configuration is snapshotted when results start; never change it afterwards.
- `ExamInsights::dashboardBlock` is the reusable provider for a future CEO integration (not wired). Exam notifications reuse `crm_notifications` with `exam_*` types and are excluded from the CRM bell.

## Education certificates conventions (LSIT-010F-02, implemented)
- Certificates live in `App\Services\Education\Certificates` (`CertificateService` workflow and scope, `CertificatePdf` renderer, `CertificateLayout` field map, `CertificateFormat`). The locked master `resources/certificate/master-v1.pdf` is the owner's original design with sample text removed; never cover text with white boxes and never commit the original PDF (it holds a real student's data). Rebuild only with `scripts/certificate/build_master.py`, then run `scripts/certificate/compare.py`.
- Number and public token exist only after issue (same transaction as the PDF). Downloads serve the stored PDF (hash-checked); never regenerate an issued certificate. Corrections create a new certificate; the public page shows only number, name, course, duration, date and status.
- `CertificateService::dashboardBlock` is the reusable provider for a future CEO integration (not wired).

## Monthly report conventions (LSIT-010H-01, implemented)
- Lives in `App\Services\Education\MonthlyReport` (`MonthlyReportService` workflow and scope, `ReportCollector` system figures, `ReportTemplates` versioned structure, `ReportPresenter`, `ReportDocument` PDF/print). Template versions are immutable; reports keep their version. Unavailable values stay empty, never zero.
- Submit is transactional and idempotent, needs every declaration ticked, and locks on the server. Only the CEO corrects (numbered revision plus reason); never touch ledger, students, invoices or attendance from the report.

## Centre staff conventions (LSIT-010I, implemented)
- Lives in `App\Services\Education\Staff` (`StaffService` hire and scope, `StaffAttendanceService`, `SalaryService`, `CashService`). Every query is scoped by company and branch there; another branch answers 404/403. Staff accounts use the fixed `education_staff` role and never see money.
- Salary is ONE expense through `FinanceService::record` (never a second ledger); one payment per staff per month. Daily cash expected figures come only from the accounts; closing changes no financial record. Unmarked staff days are never turned into absent automatically.
- Office desk (LSIT-010I-2) lives in `App\Services\Education\Office\OfficeService` (table `edu_office_records`, one row kind per screen). Managers need `education.office.manage`, staff `education.office.self`; a staff member only sees work given to them and writes one daily report a day. The monthly budget is a plan: never post it to the accounts.
- Manager tracking (LSIT-010I-4): `TrackingService` is read-only and needs `education.tracking.view` (never given to branch managers). A branch manager's own attendance/report uses a hidden `edu_staff` row with `is_manager=true`; every staff list, salary and attendance screen must exclude it and `StaffService::find` must keep refusing it.
- Late rule and month tracking (LSIT-010I-5): `config('lsit.education_office')` holds the office start (late = after it) and weekly off days; check-in sets `late` on the server, never on the client. Tracking month figures count working days only and never turn missing records into absent.
