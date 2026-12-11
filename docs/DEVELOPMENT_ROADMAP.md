# Development Roadmap

Status: phase list is **Approved** (owner). Scope notes and checklist are **Proposed**.
Rule: only the explicitly authorized phase may be built. Finishing a phase never auto-starts the next.

## Phase overview

| Phase | Name | Status |
|------:|------|--------|
| 00 | Project initialization and architecture audit | Done |
| 01 | Core foundation | Done, live |
| 02 | Company, branch and dynamic business management | Done, live |
| 03 | Users, managers, employees, roles and permissions | Done, live |
| 03.1 / 03.2 | UI design system / safe delete | Done, live |
| 04 | Central accounting and double-entry engine | Built and tested in the sandbox (v0.4.0), NOT deployed |
| 05 onward | Per the owner's phase prompts and the module registry (e.g. income/expense in 05, import/export in 16) | Planned; not authorized |

The original Phase 00 plan (accounting as Phase 02, dashboard as Phase 03, etc.) is superseded: the owner's later prompts renumbered the phases. Treat the module registry (`config/lsit.php`) and each owner prompt as authoritative for numbering.

Note (Proposed): Phase 04 (daily closing, cash discrepancies) and Phase 03 (dashboard) read accounting data, so Phase 02 must be solid first. Phase 09 payroll posts to Phase 02. Notifications and backup basics are pulled forward as needed but their full scope stays in Phase 12.

## Per-phase Definition of Done (all phases)
Code reviewed · migrations versioned and reversible where safe · automated tests written and passing (isolation + permission tests included) · docs updated (`IMPLEMENTATION_STATUS`, `CHANGELOG`, `DECISION_LOG`, affected design docs) · works on staging · loading/empty/error/validation states present · no fake buttons · English and Bangla strings present · no secrets committed · owner demo and written sign-off.

## Phase 01 — Implementation checklist (NOT started)

**A. Secure project initialization**
- [ ] Confirm approvals and production facts (see `DEPLOYMENT_GUIDE.md` §1) and resolve U-01…U-03.
- [ ] Create the Git repository on the approved remote; protected `main`; branch strategy (trunk with short-lived feature branches); commit conventions.
- [ ] Scaffold Laravel (pinned version, lockfile) with Inertia + React + TypeScript + Tailwind + shadcn/ui + Vite.
- [ ] `.gitignore` (verify `.env`, `storage`, `vendor`, `node_modules`), `.env.example` with placeholders only, secret-scan pre-commit hook.
- [ ] Code quality: Pint, PHPStan/Larastan (level agreed), ESLint, Prettier, TypeScript strict.
- [ ] CI pipeline: lint, static analysis, tests, `composer audit`, `npm audit`.
- [ ] Local/dev environment instructions (DB + Redis via approved method) in the deployment guide.
- [ ] Module skeleton (`modules/` PSR-4) and architecture tests (module boundaries, no role-name checks).

**B. Database foundation**
- [ ] DB connection settings, strict SQL mode, utf8mb4, UTC.
- [ ] Core migrations: organizations, business_types, companies, branches, departments, currencies, settings, modules, company_modules.
- [ ] `Core\Money` value object, `BelongsToCompany` trait, `CompanyScope`, composite-FK helper, ULID support.
- [ ] Seeders: business types, module catalog, permission catalog, system roles (no users/passwords).

**C. User authentication**
- [ ] Users table, Fortify login/logout, password reset via single-use link, forced password change.
- [ ] TOTP 2FA setup, recovery codes, mandatory-2FA policy for privileged roles.
- [ ] Rate limiting, lockout, login history, session records and revocation screen.
- [ ] Secure first-admin creation console command (password entered at run-time, nothing stored in repo).
- [ ] No public registration route (test asserts it).

**D. Company management**
- [ ] Company CRUD (create, edit, deactivate; no hard delete), business type selection, default module set.
- [ ] Company switcher service (server-validated).

**E. Branch management**
- [ ] Branch CRUD per company; departments basic CRUD.
- [ ] Seed/Setup wizard for the six companies and the two initial branches **only after owner approves data** (names in `MASTER_REQUIREMENTS.md`).

**F. Roles and permissions**
- [ ] roles, permissions, role_permissions, user_assignments (scoped), overrides.
- [ ] Policy engine (Gate integration), scoped query helpers, permission-checked route middleware.
- [ ] Role/permission admin UI; user assignment UI.
- [ ] Permission matrix tests + tenant-isolation test suite (blocking CI).

**G. Dynamic module management**
- [ ] Module catalog, enable/disable per company, dependency check, gate integration.
- [ ] Navigation built from enabled modules + permissions; disabled modules return 404.

**H. Application shell**
- [ ] AppShell: collapsible sidebar, top bar, company/branch switcher, global search (users/companies/branches only in Phase 01), notification bell (in-app, minimal), breadcrumbs.
- [ ] Shared components: DataTable, FilterBar, StatusBadge, ConfirmDialog, Skeleton, EmptyState, ErrorState, form components.
- [ ] Dashboard placeholder page that honestly shows "Planned" (no fake data).

**I. Light and dark modes**
- [ ] Token CSS, theme toggle (light/dark/system) persisted per user, no flash on load, contrast verification of final shades.

**J. Bangla and English localization**
- [ ] i18n setup (keys, namespaces), language switch persisted per user, Asia/Dhaka formatting, BDT formatter, Bangla font choice, missing-key CI check.

**K. Initial audit logging**
- [ ] `audit_logs` (append-only, hash chain), `security_events`, model auditing trait, redaction rules, audit log viewer (permissioned), tests for tamper resistance.

**Phase 01 exit criteria:** all of the above implemented and tested; staging deployed; isolation and permission suites green; docs updated; owner sign-off. Not included: accounting, dashboards with data, any company engine.

## Later phases — scope pointers (Proposed)
- **02** ledger accounts, periods, journals, treasury, transfers, expense workflow, invoices/receipts, core reports, consolidation, reconciliation.
- **03** CEO dashboard, filters, KPIs from validated queries, alert rules.
- **04** check-in/out, daily closing, targets, KPIs, device inventory UI, transparency page.
- **05** education engine (admissions, courses, batches, fees, exams, certificates) for Life Support IT and Mobile Point.
- **06** agency engine for LSIT Agency and Women's Fight Agency (+ packages, subscriptions, Business Kit).
- **07** driving: schedules, vehicles, fuel, maintenance, license tracking.
- **08** land: services, files, applications, government fees, delivery tracking.
- **09** HR/payroll with accounting posting. **10** tasks, assets, inventory. **11** import center and historical load. **12** automation, notifications, reports, backups hardening. **13** full testing, security review, production go-live.


## Phase 04A - CEO overview (built in sandbox, awaiting owner approval to deploy)
Every future sector module must include "CEO Overview Integration" (provider, metrics, availability states, tests) as a mandatory acceptance requirement.

- LSIT-010F-02 certificates: built in the sandbox (awaiting owner "live push"). STOP: nothing after it is authorized.
