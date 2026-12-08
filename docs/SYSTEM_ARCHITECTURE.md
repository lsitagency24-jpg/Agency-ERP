# System Architecture

Status: **Proposed** (Phase 00). Nothing here is implemented. Items needing the owner's decision are listed in `DECISION_LOG.md` as Unresolved.

## 1. Audit basis and limits

The Phase 00 audit ran inside a disposable cloud development sandbox (Ubuntu 24.04, PHP 8.3.6, Composer 2.8.12, Node 22, Redis 7 installed but not running, no MySQL/MariaDB, no Nginx). That sandbox is **not** the production server and contains no existing project.
The production server (`lsitoffice.lsitagency.com`) was **not accessible** from the sandbox (network policy blocked the host), so its PHP/MySQL/Redis/web-server/SSL/disk/memory facts are **unknown**. Required non-secret information is listed in `DEPLOYMENT_GUIDE.md` §1.

## 2. Proposed technology stack

Registry versions were looked up read-only on the audit date (2026-12-08). They are candidates, not pinned. Pin exact versions in Phase 01 with a lockfile after a smoke test.

| Layer | Proposal | Registry latest seen | Notes |
|-------|----------|----------------------|-------|
| Language | PHP 8.3 (or newer if production offers it) | sandbox 8.3.6 | Laravel 13 requires PHP ^8.3 |
| Backend | Laravel 13.x | 13.46.0 | Alternative: Laravel 12 if production PHP < 8.3 |
| Frontend bridge | Inertia.js 3 + React 19 | inertia-laravel 3.8.0, @inertiajs/react 3.11.0, react 19.3.1 | **Change from "plain SPA + API"**: see §2.1 |
| Language (FE) | TypeScript | 7.0.2 | Confirm ESLint/Vite tool compatibility; fall back to latest 5.x if not clean |
| Styling | Tailwind CSS 4 | 4.3.5 | CSS-variable design tokens |
| Components | shadcn/ui (Radix-based, copied into repo) | — | Accessible; owned code |
| Build | Vite | 8.4.2 | |
| Charts | Recharts | 3.11.0 | |
| Auth | Laravel Fortify (headless) + session cookies + TOTP 2FA | fortify 1.44.0 | |
| Authorization | Custom scoped RBAC (see §6) | — | spatie/laravel-permission 8.6.0 considered, not chosen |
| Database | MySQL 8.4 LTS (MariaDB 10.11/11.4 LTS acceptable if that is what the host offers) | not installed in sandbox | **Unresolved** — depends on production |
| Cache/queue/session | Redis 7 where available; otherwise database drivers | 7.0.15 present | Must work without Redis |
| Web server | Nginx + PHP-FPM | not present | Apache acceptable |
| Process mgmt | Supervisor (queue workers), cron (scheduler) | — | Needs VPS/SSH |
| Spreadsheet import | maatwebsite/excel 4.x or openspout (decide Phase 11) | excel 4.0.7 | |
| Testing | Pest/PHPUnit, Vitest, Playwright | Playwright preinstalled in sandbox | |

### 2.1 Proposed change from the preferred stack
Preferred: "Laravel backend, React frontend". Proposal: **Inertia.js** to join them instead of a separate token-authenticated SPA.
Reasons: one session-cookie auth model with built-in CSRF; server-side routing and authorization on every page request; no second API surface to secure; fewer moving parts for a small team; React + TypeScript + Tailwind + shadcn/ui + Recharts are all unchanged. Cost: tighter backend/frontend coupling; a mobile app would later need a separate API (planned as a thin API layer when portals/mobile are authorized).
This is **Proposed**, to be approved.

## 3. Modular monolith layout

One deployable Laravel application. Business code is grouped by module under `modules/` (PSR-4 namespace `Modules\`). A module owns its migrations, models, services, policies, HTTP layer, translations and tests. Modules talk through contracts and domain events, never by writing each other's tables.

```
lsit-business-os/
├── app/                      # framework glue only (providers, console, exception handler)
├── bootstrap/  config/  public/  routes/  storage/  vendor/
├── database/
│   ├── migrations/           # framework + shared-kernel migrations only
│   └── seeders/              # permission catalog, business types, base CoA templates (no passwords)
├── modules/
│   ├── Core/                 # shared kernel: Money, Currency, CompanyScope, BelongsToCompany, Sequences, Settings, Files, Audit hooks
│   ├── Organization/         # organizations, companies, business types, branches, departments, company modules
│   ├── Identity/             # users, auth, 2FA, sessions, devices, login history
│   ├── Access/               # roles, permissions, scoped assignments, policy engine
│   ├── Audit/                # audit_logs, security_events (append-only)
│   ├── Localization/         # locales, formatting, translation loading
│   ├── Notifications/
│   ├── Accounting/           # ledger accounts, periods, journals, reports, consolidation
│   ├── Treasury/             # cash/bank/MFS accounts, fund transfers, reconciliation
│   ├── Expenses/             # requests, approval policies, approvals, payments
│   ├── Hr/                   # employees, attendance, leave, payroll
│   ├── ManagerControl/       # check-in/out, daily closing, targets, KPIs
│   ├── Dashboard/            # CEO Command Center queries
│   ├── Education/            # shared engine (admissions, courses, batches, fees, exams, certificates)
│   ├── Agency/               # shared engine (leads, clients, projects, quotations, invoices, packages)
│   ├── Driving/
│   ├── Land/
│   ├── Tasks/
│   ├── Assets/
│   └── Migration/            # import center
├── resources/
│   ├── js/
│   │   ├── app.tsx
│   │   ├── components/ui/    # shadcn primitives
│   │   ├── components/       # app-level shared components (DataTable, FilterBar, StatusBadge, ...)
│   │   ├── layouts/          # AppShell, AuthLayout
│   │   ├── modules/<name>/   # pages per module
│   │   ├── lib/  hooks/  types/
│   │   └── i18n/             # en/*.json, bn/*.json
│   ├── css/tokens.css        # design tokens (light/dark)
│   └── views/app.blade.php
├── tests/                    # cross-module, isolation, architecture tests
├── docs/
└── CLAUDE.md
```

Each module: `Domain/` (entities, value objects, rules), `Application/` (services/actions), `Http/` (controllers, requests, resources), `Policies/`, `Database/Migrations`, `Lang/`, `Tests/`.
Module-boundary rule is enforced by an architecture test (e.g. Education must not import Land classes).
Phases 05–08 add engines; company differences are data (company_modules, settings, categories), not forks.

## 4. Company isolation strategy (single database, shared schema)

Decision (Proposed): one MySQL database; every tenant-owned table carries `company_id NOT NULL` (and `branch_id` where branch-scoped).
Why not database-per-company: consolidated reporting, inter-company transfers and shared engines would become cross-database work, and operations (backups, migrations) multiply six-fold.

Controls, layered so one failure is not a breach:
1. **Global scope** (`BelongsToCompany` trait): every query on a tenant model is filtered to the user's authorized company/branch set resolved by the server from `user_assignments`. The company switcher only *narrows* within that set and is re-validated on every request.
2. **Auto-fill and immutability:** `company_id` is set from context on create and can never be changed by mass assignment.
3. **Composite foreign keys:** child tables reference `(company_id, id)` of parents so a row cannot point at another company's parent (e.g. a journal line cannot use another company's account).
4. **Policies:** every controller action authorizes `permission + scope`. Route-model binding is scoped so a foreign ID returns 404.
5. **Explicit group context:** consolidated reports run only through `GroupReportingContext`, which requires the `reports.consolidated.view` permission, logs the access, and is the only code allowed to lift the scope.
6. **Jobs and events** carry `company_id`; workers re-establish the scope.
7. **Files:** storage path and `files.company_id` checked on every download.
8. **Automated tests:** a suite enumerates every model that has `company_id` and asserts scope, cross-company reads/writes fail, composite FKs reject mismatches, and CEO group access is audited.

Group-level (non-tenant) tables: organizations, business_types, modules catalog, permissions catalog, currencies.

## 5. Authentication strategy
- Laravel Fortify (headless) with session cookies, `HttpOnly`, `Secure`, `SameSite=Lax`; CSRF on all state-changing requests.
- Passwords hashed with Argon2id (bcrypt fallback if the PHP build lacks Argon2); breached/weak password rejection; no default passwords; staff accounts created only by authorized administrators (invitation or admin-set one-time password with forced change). No public registration.
- TOTP two-factor authentication **mandatory** for CEO, Super Admin, Accountant and any user holding financial-approval permissions; recovery codes; 2FA required again for sensitive actions (re-auth).
- Rate limiting and temporary lockout on login, password reset, 2FA.
- Database-backed session records (device, IP, user agent, last activity) with user- and admin-initiated revocation; idle and absolute timeouts.
- Login history and security events recorded.
- Future student/client portals: separate guard and routes, separate account type with no staff assignments (**Unresolved** detail in `DECISION_LOG.md`).

## 6. Authorization strategy
- Permission catalog: `module.resource.action` (e.g. `accounting.journal.post`, `expenses.request.approve`).
- Roles are named bundles of permissions per organization; system roles are seeded but editable; custom roles allowed.
- **Scoped assignments:** `user_assignments(user, role, scope_type = group|company|branch, scope_id)`. A grant at group scope covers all companies; company covers its branches.
- Optional per-user permission overrides (allow/deny) with expiry and reason, audited.
- Module gate: a permission only works if the module is enabled for that company (`company_modules`).
- Enforcement points: Laravel Gates/Policies, form requests, query scopes, and queued-job checks. No `if ($user->role === 'ceo')` anywhere; an architecture test greps for role-name checks.
- Hard guardrails independent of roles: nobody — including CEO and Super Admin — has a permission to edit/delete posted journals, delete audit logs, or alter closed periods; corrections go through reversal/adjustment workflows.

## 7. Accounting architecture (summary; full rules in `ACCOUNTING_RULES.md`)
- Modular `Accounting` + `Treasury` + `Expenses` modules; all money via `Core\Money` (integer minor units + ISO currency code).
- Per-company ledger (own chart of accounts, periods, numbering). Group view is computed, not stored.
- Journal lifecycle: draft → posted → (reversed by a new entry). Posting runs in one DB transaction that locks the period, validates balance, assigns a gapless number, writes lines, writes the audit event.
- DB-level protection of posted rows (triggers deny UPDATE/DELETE) in addition to application rules.
- Inter-company: mirrored entries in both companies with due-to/due-from accounts; consolidation eliminates matching pairs.
- Sub-ledgers (receivables/payables) via invoice/payment documents that always resolve to journal entries.

## 8. Private file storage strategy
- Files live on a private disk outside the web root; database `files` row holds company_id, owner type/id, original name, stored random name, MIME (server-detected), size, SHA-256, uploader.
- Served only through an authorized controller that checks permission + company scope, streams the file, sets `Content-Disposition` and `X-Content-Type-Options: nosniff`; optional short-lived signed URLs.
- Upload validation: size limits, MIME/extension allow-list, no executable types, random storage names, optional ClamAV scan.
- Storage abstraction allows moving to S3-compatible private object storage later.
- Access to financial documents is logged.

## 9. Backup strategy
- Database: nightly logical dump (single-transaction) plus binary-log point-in-time recovery if the host allows; pre-deployment snapshot every release.
- Files: nightly incremental copy of the private disk.
- Encryption: backups encrypted before leaving the server (age/GPG); keys stored separately from the backups.
- Off-site copy to a different provider/region; retention e.g. 14 daily, 8 weekly, 12 monthly (to be confirmed).
- Monthly restore test into staging, results recorded. A backup that has not been restored is not trusted.
- Backup success/failure creates a notification and security event.

## 10. Staging environment
- Separate subdomain (e.g. `staging-office.lsitagency.com`, **to be approved**), separate database, separate `.env`/secrets, separate storage.
- Protected by HTTP basic auth or IP allow-list plus the app's own login. Not indexed.
- Uses seeded sample data or anonymized data only; real client/student/financial data never copied to staging unmasked.
- All migrations and imports are rehearsed here first (dry-run → staging → production).

## 11. Production deployment architecture (proposed)

```
Internet → Cloudflare/DNS → Nginx (TLS, security headers, rate limits)
                              ├─ PHP-FPM 8.3 → Laravel app (releases/ + current symlink)
                              ├─ Supervisor → queue workers (Redis or database queue)
                              └─ cron → php artisan schedule:run
                        MySQL 8.4 (private, bound to localhost/private net)
                        Redis 7 (localhost only, password)
                        Private storage disk + encrypted off-site backups
```
- Release flow: tag in Git → CI tests → deploy script builds assets, takes DB backup, enables maintenance mode, `migrate --force` (only reviewed, non-destructive migrations), swaps symlink, runs smoke checks, disables maintenance mode; one-command rollback of code (database rollbacks are never automatic).
- `.env` outside Git; secrets in the server's protected environment; `APP_DEBUG=false`; generic error pages with an error-reference ID; logs without secrets or personal data.
- Server hardening: SSH keys only, firewall (80/443 + restricted SSH), fail2ban, unattended security updates, separate non-root deploy user, least-privilege DB user (no DROP in the runtime account).
- Must not overwrite other sites on the same host; separate virtual host, PHP-FPM pool and directory.

## 12. Cross-cutting
- **Time:** DB stores UTC; UI converts to Asia/Dhaka; business "dates" (e.g. accounting date, period) stored as DATE in company local time with explicit semantics.
- **Localization:** translation keys in `resources/js/i18n/{en,bn}` and `modules/*/Lang`; no literals in components; number/date/currency formatting by locale.
- **Observability:** structured logs, error tracking (self-hosted or approved SaaS with PII scrubbing), health check endpoint, queue/failed-job alerts.
- **Performance:** reporting uses indexed aggregates; heavy consolidations run as queued jobs with cached snapshots that are invalidated on posting.

## Phase 04 accounting module (implemented)
`app/Services/Accounting/`: BookAccess, BookService, PeriodService, JournalService, LedgerService, ChartService, FinancialAccountService, OpeningBalanceService, AccountingPoster, AccountingVerifier. Controllers in `Api/V1/Accounting/`. Lock order when posting: entry -> accounts -> period -> sequence. Frontend: `resources/js/pages/accounting/`.
