# Decision Log

Three sections: **Approved** (owner decided), **Proposed** (suggested, awaiting approval), **Unresolved** (open questions that need an answer). Never treat Proposed as Approved.
Date format YYYY-MM-DD.

## A. Approved decisions (owner, Master Prompt 001)

| ID | Date | Decision |
|----|------|----------|
| A-01 | 2026-12-08 | Product name: LSIT Business OS; production domain https://lsitoffice.lsitagency.com/ |
| A-02 | 2026-12-08 | Architecture direction: modular monolith |
| A-03 | 2026-12-08 | Preferred stack: Laravel, React, TypeScript, Tailwind, shadcn/ui or equivalent, MySQL, Redis (where supported), Recharts, Git, VPS, Nginx or compatible. Final versions chosen after environment audit |
| A-04 | 2026-12-08 | Six initial companies and their modules (see `MASTER_REQUIREMENTS.md`); education engine shared by Life Support IT and Mobile Point; agency engine shared by LSIT Agency and Women's Fight Agency |
| A-05 | 2026-12-08 | Hierarchy Group → Company → Branch → Department → Manager → Employee; one company per employee |
| A-06 | 2026-12-08 | Configurable permissions, not hardcoded roles; server-side authorization only |
| A-07 | 2026-12-08 | Default currency BDT; exact money arithmetic; double entry; posted entries immutable (reversal/adjustment only) |
| A-08 | 2026-12-08 | Default manager approval limit BDT 3,000; configurable by company, branch, role, policy; daily aggregate limits; split-transaction flagging |
| A-09 | 2026-12-08 | Transparent monitoring only; covert surveillance prohibited |
| A-10 | 2026-12-08 | Palette (#111C30, #365CCE, #F4F6FA, #101827, #168B62, #D97706, #DC5260); Inter + Hind Siliguri/Noto Sans Bengali; light and dark modes |
| A-11 | 2026-12-08 | English + Bangla, Asia/Dhaka, timestamps stored consistently |
| A-12 | 2026-12-08 | No historical data import without preview, validation, reconciliation and explicit authorization |
| A-13 | 2026-12-08 | Roadmap Phases 00–13; only the authorized phase is built |
| A-14 | 2026-12-08 | No default production passwords; no public registration for administrative accounts |
| A-15 | 2026-12-08 | Phase 01 prompt (Direct Live Server Development): **standalone Laravel + React + TypeScript + Tailwind + Vite app**, session auth, REST `/api/v1`, independent MariaDB/MySQL DB; not a WordPress plugin/theme; WordPress preserved; explicit approval before any domain cut-over. Supersedes P-02 (Inertia) and the earlier "WordPress theme" idea |
| A-16 | 2026-12-08 | Owner: use the plush preview site for previewing; build in the sandbox first and do not touch the live server until approved |

## B. Proposed decisions (need owner approval)

| ID | Proposal | Reason |
|----|----------|--------|
| P-01 | Laravel 13.x on PHP 8.3+ (fall back to Laravel 12 if production PHP is lower) | Latest stable seen; PHP 8.3 available in sandbox |
| P-02 | ~~Inertia.js 3 + React 19~~ **Superseded by A-15** (React SPA + REST). Original text: Inertia.js 3 + React 19 instead of a separate token-based SPA | Single session/CSRF auth model, server-side authorization on each page, smaller attack surface; React/TS/Tailwind/shadcn/Recharts unchanged. Trade-off: a future mobile app needs a separate API |
| P-03 | Single database with `company_id` on every tenant table, global scope, composite FKs, isolation tests; no database-per-company | Consolidation and inter-company transfers; operational simplicity |
| P-04 | Custom scoped RBAC (group/company/branch assignments) instead of spatie/laravel-permission | Spatie teams give one scope dimension; we need hierarchical scope |
| P-05 | Fortify (headless) + TOTP 2FA mandatory for privileged roles; Argon2id hashing | Controlled auth without prebuilt registration flows |
| P-06 | Integer minor units + currency code for money; `fx_rate DECIMAL(18,8)` | Exactness; no floats |
| P-07 | DB triggers to block UPDATE/DELETE on posted journals and on audit/security tables, plus hash-chained audit logs | Defence in depth beyond app code |
| P-08 | Group fund modelled as a company-like record (`is_group_treasury`) with its own ledger | Keeps ledger logic uniform |
| P-09 | Staging at a separate subdomain with separate DB, basic-auth/IP-protected, sample data only | Safe rehearsal of migrations/imports |
| P-10 | Self-hosted fonts; accessible text shades added beside the brand colours (brand colours fail AA for small text in several pairs — see `DESIGN_SYSTEM.md`) | Accessibility |
| P-11 | Repository layout `modules/<Name>` with PSR-4 `Modules\` and architecture tests | Enforce module independence |
| P-12 | Backup: nightly encrypted DB + file backups off-site, monthly restore tests | Recoverability |

## C. Unresolved decisions / questions

| ID | Question | Needed from | Blocks |
|----|----------|-------------|--------|
| U-01 | *(Partly answered: the connected account is Hostinger shared hosting, LiteSpeed, PHP 8.3, MariaDB 12.3, no SSH/Composer/Node via our tools; lsitoffice subdomain not found there.)* **Where will production run?** Real VPS with SSH/root, or shared/managed hosting (the owner's other sites use Hostinger-style hosting)? Is lsitoffice.lsitagency.com already pointed at a server, and is anything deployed there (e.g. WordPress)? | Owner | Phase 01 deployment, stack feasibility |
| U-02 | Production versions: PHP (≥ 8.3?), MySQL vs MariaDB and version, Redis available?, Nginx or Apache, SSH/Composer/Node/cron/Supervisor available? | Owner / host panel | Final stack pinning |
| U-03 | Git remote: where does the repository live (GitHub org/account, GitLab, self-hosted)? Who has access? | Owner | Phase 01 start |
| U-04 | Should Super Admin see financial data by default, or only administrative functions (CEO grants finance access explicitly)? | Owner | Role matrix |
| U-05 | Can a person hold roles in more than one company (e.g. accountant for two companies) given "one employee belongs to one company"? Proposal: employment is single-company, but user *access* assignments may span companies | Owner | Assignment model |
| U-06 | Student/client portal accounts: same `users` table with account type, or separate tables? | Owner (low priority) | Portal phase |
| U-07 | Expense accounting timing: post on approval (payable) or only on payment? | Owner / accountant | Phase 02 |
| U-08 | Cash-flow statement method: direct or indirect (or both)? | Accountant | Phase 02 |
| U-09 | *(Phase 01 uses Hind Siliguri and shows Bangla digits in the Bangla UI — owner may change.)* Bangla font: Hind Siliguri or Noto Sans Bengali? Display Bangla digits by default? Lakh/crore grouping? | Owner | Phase 01 UI |
| U-10 | Backup targets: acceptable data loss (RPO) and recovery time (RTO); off-site provider; retention periods | Owner | Backup design |
| U-11 | Fiscal year start (July–June, or January–December) per company | Accountant | Periods |
| U-12 | Chart-of-accounts templates per business type: provided by the accountant or drafted by us for review? | Accountant | Phase 02 |
| U-13 | Legal/tax/record-retention requirements in Bangladesh (VAT/tax invoices, retention years, data protection) | Accountant / legal | Phase 02, security |
| U-14 | Staging subdomain name and who may access it | Owner | Phase 01 |
| U-15 | Language of in-app Bangla terminology for accounting terms (glossary review) | Owner / accountant | Phase 01–02 |
| U-16 | Whether Driving Academy reuses the education engine for admissions/fees or has its own module | Owner | Phase 05/07 planning |
| U-17 | Email/SMS provider for notifications and password-reset links | Owner | Phase 01 (email) / 12 |
| U-19 | How far back must historical data be loaded, and may pre-cut-over history be stored as non-posting reference records instead of re-posted journals? | Owner / accountant | Phase 11 |
| U-18 | Is there an existing WordPress/Novamira site that should link to or replace any part of this system? Treated as out of scope until stated | Owner | Scope |

## D. Change history of this log
- 2026-12-08: initial population in Phase 00.
- 2026-12-08: Phase 01 — added A-15, A-16; superseded P-02; annotated U-01, U-09.

## E. Phase 02 decisions (2026-12-08)
Recorded as **Proposed-and-implemented** where the owner prompt was silent; the owner may change any of them.
- **E-01 Status vocabulary.** Companies and branches use `active | inactive | archived`. Inactive = no new operational records (no new branches), still listed and reportable, flagged in the switcher. Archived = hidden from default lists/switcher/context, read-only, restorable. Restore returns to `active`. There is no hard delete anywhere (DELETE → 405).
- **E-02 Primary operating unit.** A company has at most one primary unit; creating a company can create one initial unit; branch `company_id` can never change.
- **E-03 Business types are data.** Code is generated and immutable; archive/restore only; a type in use cannot disappear; editing a template never changes existing companies.
- **E-04 Module state model.** Registry status (implemented/planned) is separate from per-company enabled; `operational = enabled && implemented`; only the 5 core modules are implemented and essential. Enabling grants no permission; disabling deletes nothing; templates only add missing rows.
- **E-05 Threshold.** Default BDT 3,000 = 300000 minor units; inheritance Global → Company → Branch; changing it needs `organization.company_settings.manage`.
- **E-06 Name uniqueness** is checked in the application, not by a DB constraint (avoids touching populated tables).
- **E-07 Logos** png/jpg/webp only, ≤ 1 MB, private disk, served by an authorized route.
- **E-08 Release mechanism.** Because no server write channel exists, deployment is by a pre-built zip plus a one-time token-protected updater (`deploy/phase02-updater.php`) that backs up the DB, swaps the app folder, migrates, and auto-rolls back on failure. **Not yet used on production.**
- **Unresolved (needs owner):** U-19 deployment channel for Phase 02 (SSH/Git deploy vs File Manager + updater); U-20 dedicated database instead of the shared old WordPress DB; U-21 git remote for the repository.
- 2026-12-08: Phase 02 — added E-01..E-08, U-19..U-21.

## F. Git auto-deploy decisions (2026-12-08, Proposed — awaiting the probe result and owner go-ahead)
- **F-01** `main` is never auto-deployed. A separate built `deploy` branch is. Pushing the deploy branch requires the owner's explicit "push".
- **F-02** Runtime data (`.env`, uploads, sessions, logs, backups) lives in `lsit-data`, a sibling of the code folder; bootstrap switches to it only when `lsit-data/.env` exists (or `LSIT_DATA_DIR` is set), so development and tests are unchanged.
- **F-03** Database changes after a deploy are applied by a cron-driven `lsit:post-deploy` that always backs up first and never drops/truncates; failures stop after 3 attempts.
- **F-04** Only ERP tables are backed up (the database is shared with the old WordPress tables, which are never read).
- **F-05** The webroot is the code folder; a root `.htaccess` exposes only `public/`.
- U-22 (open): confirm Hostinger deploy behaviour (does it remove untracked files?) via the probe; U-23: dedicated database still recommended.

### Phase 03 decisions (Approved by the owner's LSIT-003 prompt unless noted)
- A-P3-1: One account per person; managers and employees are accounts with a role, not separate login types.
- A-P3-2: Account status is `active|suspended|archived`, separate from employment status; ending employment suspends login (never deletes).
- A-P3-3: Initial/reset passwords are system-generated one-time values; no administrator-chosen passwords; forced change at first sign-in.
- A-P3-4: Explicit deny overrides always win; planned permissions cannot be granted.
- A-P3-5: Manager limit order Global → Company → Branch → Manager; a manager override cannot exceed the inherited level unless a group-level administrator explicitly allows it (Proposed rule, implemented; owner to confirm).
- Unresolved: 2FA design; email provider; whether HR may see salaries (currently no).

## Phase 03.1 decisions
- A-P31-1 (Approved by owner brief): the Phase 03.1 palette (primary #4F46E5, sidebar #0F172A, bg #F8FAFC ...) replaces the Phase 00 palette. Darker `*-fg` text shades are derived so text passes WCAG AA (documented in `DESIGN_SYSTEM.md`).
- A-P31-2: icons stay in the in-repo inline SVG set (Lucide drawing style) instead of adding the `lucide-react` package, following "no unnecessary dependencies". Revisit if the icon set grows large.
- A-P31-3: date inputs use the native browser control (accessible, no dependency) instead of a custom calendar.
- A-P31-4: UI-only phase; no API, database or permission change.

## Phase 03.2 decisions (safe delete)
- A-P32-1 (Approved by owner, 2026-12-09): add real Delete for business types, companies, branches, users, departments and designations. Replaces the earlier "archive is the only removal" rule for these records.
- A-P32-2: "Safe" means: physical delete only when nothing references the record; otherwise refuse (409 `in_use`) and offer Archive. Never cascade-delete business data. Audit history is never deleted (it is append-only and keeps the deleted record's name/code).
- A-P32-3: Delete permissions are separate from manage/archive and granted to the CEO role only by default (administrators can change role bundles). Super Admin and HR keep Archive.
- A-P32-4: A user who ever signed in or acted keeps the account (history belongs to a person); archive/suspend it instead.
- Unresolved: whether other record types added later (accounting, students, projects) should also get Delete. Default recommendation: no — financial records are reversed, not deleted (`ACCOUNTING_RULES.md`).

## Phase 04 decisions (accounting)
- A-P4-1 (Implemented): money is stored as integer minor units; the API exchanges decimal strings and rejects JSON numbers. Max single amount 9,999,999,999,999 minor.
- A-P4-2: one accounting book per company plus one group treasury book; branch is a dimension, not a book. Branch-scoped grants do not open books.
- A-P4-3: journal numbers (`JE-{book}-{000001}`) are assigned only at posting under a row lock, so the sequence is gapless. Drafts have no number.
- A-P4-4: posted entries are immutable at application/model level; corrections are new reversal entries. No database triggers or CHECK constraints (shared-hosting risk); a privileged DB administrator could still tamper (see K-38).
- A-P4-5: balances are always derived from journal lines (posted + reversed count; drafts and cancelled never). No stored balance column anywhere.
- A-P4-6: opening balances need a separate authorize permission; no balancing line is ever added automatically. The book becomes `initialized` only if the opening-clearing account is zero after posting.
- A-P4-7: foreign-currency posting is refused (`foreign_currency_planned`); only the book's base currency (BDT) is posted.
- A-P4-8: consolidated group reporting is marked unavailable until inter-company elimination exists.
- A-P4-9: financial audit reuses the append-only hash-chained `AuditLogger` with `accounting.*` actions.
- A-P4A-1 (Proposed): the week starts on Saturday (`config/overview.php` `week_starts_on`). Owner to confirm.
- A-P4A-2: consolidation = sum of company books (`sum_of_company_books`); inter-company elimination is reported as `not_built`. Central treasury (group book) is shown only on the unfiltered group view.
- A-P4A-3: cash and bank balances are derived from account subtypes (cash, bank, mfs), not only financial-account rows. Cash collection is NOT shown (needs the income/payments module).
- A-P4A-4: dashboard is aggregation only; no CEO-owned tables. Category and lead-source filters are accepted but marked not applied until their modules exist.
- A-P4A-5 (mandatory rule): every future sector module must pass "CEO Overview Integration" (register its provider and metrics, availability states, tests) before it is accepted.

## Simple Accounts decisions (owner, 2026-12-09)
- A-SA-1 (Approved): the Phase 04 ledger is hidden from the sidebar, not deleted; its routes and tests remain.
- A-SA-2 (Approved): the manager/accountant of each company enters income and expenses.
- A-SA-3: collected = payments received in the period; expenses = entries in the period; profit = collected - expenses; dues = billed up to end date - paid up to end date. Expenses count as paid in full.
- A-SA-4: entries are voided with a reason (5+ characters), never deleted. Simple figures are not double-entry and are not audited as a ledger.
- A-SA-5 (Proposed): each sector will later get its own cash management on top of this.

## Phase 10A decisions (owner prompt LSIT-010A)
- A-P10A-1 (Approved): no legacy import; the screenshot only guides menu structure. Fresh functionality inside the existing ERP.
- A-P10A-2: the workspace is an extra sidebar mode, not a replacement. The global sidebar gains one entry; `/education/*` shows the company menu. Planned items are disabled and never linkable.
- A-P10A-3: dashboard collection and due are company-wide (Simple Accounts) until admission links invoices to courses; the page says so.
- A-P10A-4: course fee changes never alter past invoices; later admission phases must keep their own fee snapshot.
- A-P10A-5 (Resolved 2026-12-10, owner asked for the matching sector to be made ready: Mobile Point is authorised and gets its own starter categories). Original note: Mobile Point already has the education modules switched on from its template; its workspace works as soon as a user there holds education permissions. Confirm whether to switch it off until you authorise it.
- A-P10A-6: Phase 10A was started before Phase 06 steps 2-3 and Phase 07-09 by the owner's instruction. Phase 06 step 2 backend sits on branch `phase-06-step2` (unmerged, unfinished).

## Org hierarchy architecture (owner prompt LSIT-ORG-001) - permanent requirement
- CEO > Super Admin > Company Manager > Branch Manager > Staff. Every future sector module must follow it: company-scoped roles and permissions, ONE ENTRY multiple automatic reports, configurable review lifecycle (Draft, Submitted, Reviewed, Approved or Returned), no staff edit of posted financial records, manager expense authority never inherited by staff.
- Already implemented in Phase 03: users, roles, per-assignment scope (group, company, branch), delegation guards (no self change, no escalation, protected roles CEO-only), departments and designations, employee to one company, session control, password reset.
- NOT yet implemented (planned as its own step): company-scoped custom roles and editable role templates (roles are organisation-wide today), company manager rights to create staff and roles (the role has view only), record-level scopes (own, assigned, department), review workflow tables, manager and staff dashboards, staff activity metrics.

## Phase 06 decisions (owner)
- A-P6-1 (Approved, 2026-12-09): Phase 06 is built on Simple Accounts (cash basis). No Phase 04 journals, no accounting periods. Income counts when money is received, not when an invoice is issued, so "revenue recognised at issue" from the Phase 06 brief is NOT met.
- A-P6-2 (Approved): delivery in three steps with a "live push" per step (1: customers, invoices, payments, receivables; 2: supplier bills, credit notes, refunds; 3: fund transfers, treasury, owner money, remaining reports).
- A-P6-3: an advance is money held for a customer. It raises the account balance at receipt but is not income until applied to an invoice.
- A-P6-4 (Unresolved): tax rules and invoice numbering reset policy (currently per company per year, never reused).

## Phase 05 decisions (owner, 2026-12-09)
- A-P5-1 (Approved): Phase 05 is built on Simple Accounts (`simple_entries`); the Phase 04 double-entry ledger and journal posting are NOT used, so there is one set of figures.
- A-P5-2: held funds (government fees, deposits, advances) are not earned income; only `nature=earned` counts as income.
- A-P5-3: expense over the limit (default 3,000 BDT, settings inheritance global-company-branch-manager) goes to pending approval; approval needs `simple.entry.approve`; a correction that would need approval is refused.
- A-P5-4: entries are never edited after recording; correction and reversal create history, never overwrite.
- A-P5-5 (Proposed): category-to-chart-of-accounts mapping, accounting periods and PDF export are deferred.
- Not claimed: MFA, verified backup/restore test and a MariaDB concurrency run for these paths; real financial posting is not declared ready.

- Unresolved (needs owner): whether each company is a separate legal entity (`legal_entity_status` stays `unconfirmed`); inter-book transfer accounting; fiscal-year dates per company (user supplies them).

## Phase 10B (CRM) decisions
- A-P10B-1: the CRM is a reusable engine switched on per company through module `education_crm`; only Life Support IT is authorised (owner prompt LSIT-010B). Other sectors need separate instructions.
- A-P10B-2: `crm.lead.view_assigned` lets staff enter the CRM and see leads assigned to or created by them; `crm.lead.view` shows every lead in the granted company or branch.
- A-P10B-3: total leads = every lead that is not archived; pipeline groups (hot, warm, cool of open leads, enrolled, lost) add up to that total. Follow-up counts are records; `*_leads` counts are distinct leads.
- A-P10B-4 (Unresolved): the Phase 07 approval workflow is not built. Marketing expenses will use the existing Phase 05 expense approval gate (BDT 3,000 manager limit) until Phase 07 exists.
- A-P10B-5 (Unresolved): duplicate-lead merge is not built; duplicates are warned about, linked to the existing lead, or confirmed as separate people.

- A-P10B-6 (Approved by owner's step plan): marketing spend is never stored in the CRM. It is a normal Phase 05 expense linked once to a campaign; spent = recorded (approved) only, waiting expenses are shown as pending. Cost per lead exists only with recorded spend and at least one campaign lead.
- A-P10B-7 (Implemented): CRM reports and CSV read the scoped lead query; CSV text that starts with `=`, `+`, `-`, `@`, tab or CR is stored with a leading apostrophe; every export is audited.
- A-P10B-8 (Implemented): notifications are computed when a user opens them (the Hostinger scheduler is not verified); each event is stored once per user.
- A-P10B-9 (Proposed): manager review is optional per lead (none, submitted, reviewed/approved/returned) and never blocks routine CRM work. A per-module review policy is not configurable yet.
- A-P10B-10 (Unresolved): admission hand-off. The CRM only marks a lead "ready for admission" and keeps `conversion_ref`; no student is created until the Admission module exists (Phase 10A later step).
- A-P10B-11 (Implemented, owner not yet confirmed): SMS is recorded as a count only. Cost per message = spend of campaigns whose platform is "SMS" divided by recorded messages; no cost is invented when either is missing. Cost per lead = campaign spend / campaign leads. Branch Managers can read the marketing dashboard but not add SMS records.
- A-P10A-1 (Approved by owner on 2026-12-10, "onumoti daw" after the question about officer permissions): Admission Officer needs `simple.entry.view`, `simple.entry.record`, `finance.party.manage`, `finance.invoice.manage`, `finance.payment.record` because the fee invoice and receipts go through the Phase 05/06 services. This lets an officer see and record income for their branch. Expense approval limits are unchanged and are never inherited.
- A-P10A-2 (Implemented): admission money = one issued invoice per student (customer named "Name (ID)") plus receipts; the fee is a snapshot on the student; invoices are never edited. Discounts, installment plans and refunds are not built yet.
- A-P10E-1 (Scope correction, owner message LSIT-010E): the active sector is Life Support IT Institute, workspace `/education`. All upcoming Education tasks target `/education`; do not switch to the CEO dashboard or another company unless the owner says so. Attendance is built only in the Education workspace.
- A-P10E-2 (Implemented): one attendance session per batch + date + class session (main, second, third); only submitted or reviewed sessions are counted; a submitted session is locked and changed only through a correction request that a manager approves. Attendance rate = (present + late) / (present + late + absent); approved leave is not counted. Dashboards separate student-class records from unique students.
- A-P10E-3 (Implemented, owner not yet confirmed): an Instructor sees and records only batches where he or she is the assigned instructor (batch instructor employee linked to the user account). Branch and company managers see their own branch or company. Managers may also record attendance and review submissions.
- A-P10E-4 (Deferred, owner approval needed): CEO overview integration of attendance. `AttendanceService::dashboard()` is the reusable data provider; it is NOT wired into `/ceo`, its sidebar or its APIs, as instructed.

- A-P10F-1 (LSIT-010F-01, Approved by owner prompt): exams and results live only in `/education/exams`. Exam lifecycle (draft, scheduled, in progress, completed, cancelled) is separate from result lifecycle (not started, entry, submitted, review, approved, published, returned).
- A-P10F-2: Result maths is integer hundredths in `ResultCalculator`; absent is never zero; missing required marks make the student incomplete and block approval and publication; a required component that is absent is a fail; grade range maximum is exclusive except 100; no default grading policy is switched on automatically (an editable example can be loaded).
- A-P10F-3: Nobody approves marks they submitted. Published results are never edited: a correction (request, separate approver) creates revision n+1 and keeps the original. Retake and improvement attempts are separate exams linked to the original.
- A-P10F-4: Merit list is per exam, equal results share a position (1, 1, 3), absent and incomplete are not ranked.
- U-P10F-1 (Unresolved, owner to decide): certificate eligibility rules, weighted components, common exams across batches, withheld results, attendance-based exam eligibility threshold. Not invented; `certificate-data` endpoint only exposes facts.
- D-P10F-1 (Deferred): CEO overview provider for exams (contract is `EducationDashboard` exams block + `ExamInsights::dashboardBlock`); wired only when the owner asks.

- A-P10F-2 (LSIT-010F-02, Approved by owner prompt): the original certificate PDF is the locked master design. Dynamic sample text is removed from the content stream (never covered), only mapped fields and a vector QR are overlaid. Number (LSIT000001 format, row-locked sequence) and the random public token are assigned only at issue, in the same transaction as the PDF; a PDF failure rolls the number back. Issued certificates are never edited: a correction creates a new certificate and supersedes the old; revoke changes public status at once. Fees never block. No attendance or marks threshold is invented: eligibility = completed status or a published pass, or an authorised manual confirmation with a written note (policy configurable). Unresolved: Bangla-script names (needs a shaping-capable engine and a Bengali font), Times New Roman/Roboto are replaced by metric-compatible Tinos/Roboto for new text.

- A-P10H-1 (LSIT-010H-01, Approved by owner prompt): the monthly report is a versioned template; published versions are immutable and old reports keep their version. Submit locks the report on the server; only the CEO corrects it, as numbered revisions with a reason; no return-to-manager step.
- A-P10I-1 (LSIT-010I, Approved by owner answers): salary is recorded as an ordinary expense through `FinanceService::record` (manager limit and approval apply, one per staff per month); staff give their own attendance and the manager corrects it; the daily cash is a closing against the accounts' expected cash; staff may only take student attendance and give their own attendance.
- A-P10I-2 (assumption, Unresolved U-P10I-1): "cash given to people" is a follow-up memo, not an accounting entry; a real expense must still be recorded on the expense page. No weekly-off or late-time rules exist yet, so unmarked days are never counted absent automatically. Staff take student attendance only for batches where they are the assigned instructor.
- A-P10I-3 (LSIT-010I-2, Approved by the owner's list, mapping is an assumption, Unresolved U-P10I-2): the owner's Management and Staff section lists were mapped to: Create Assignment = work assignments; Management Attendance = the existing student attendance review for managers; Monthly Budget = a plan only (no comparison with real expenses, never posts); Daily Report = one text report per staff member per day; Staff section also shows the manager's Daily Cash page because the owner listed it there. One generic table `edu_office_records` holds all five kinds (kind-specific rules in `OfficeService`). Please confirm the meaning of each item.
- A-P10I-4 (LSIT-010I-3, owner request): staff sign-in is by username (phone/email optional); the manager may reset a staff password (one-time, forced change). Staff accounts never reset their own password here (use Change password).
- A-P10I-5 (LSIT-010I-4, owner request): the CEO tracks branch managers from records the branch already keeps (own attendance, staff reports, cash closing, work, complaints). The manager's attendance is self-reported (press a button), like staff; there is no location, device or hidden tracking. Unresolved U-P10I-3: no rule yet for late arrival time, weekly off days or alerts/notifications to the CEO when a manager misses a day; Branch Manager cannot see the tracking page by design.
- A-P10I-6 (LSIT-010I-5, owner request: late after 10:30 and a monthly report with pie charts): office start 10:30 Asia/Dhaka for every centre, one config value, not per branch. ASSUMPTION (Unresolved U-P10I-4): Friday is the weekly off day and is not counted as a missed day in tracking summaries; days with no record are shown as "no record", never turned into absent. Please confirm the start time, the weekly off day and whether Saturday or other days are off.
- A-P10H-2 (Approved by owner message): the manager must tick a declaration checklist before submitting (banking and bKash figures given, damaged equipment handed to the IT Solution team, no personal cash in company accounts, report accurate). Added by Claude and not requested: cash/bank/bKash balance check, all-sections review, lock acknowledgement. The CEO can edit the list in the template builder.
- D-P10H-1 (Decision, owner to confirm): "total income / expense" in the report are the management-declared figures taken from earned income and active expense entries; they do not change the books. Departed customers, equipment, attendance and skills are manual because the system has no source for them.
- U-P10H-1 (Unresolved): employees have no branch, so the staff list is company-wide; the header company selector is independent of the Education workspace company (not changed).
