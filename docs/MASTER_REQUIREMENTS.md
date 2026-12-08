# Master Requirements

Source: owner's Master Development Prompt 001 (Phase 00). Everything here is **Approved requirement** unless tagged otherwise.
Status of every item in this file: **Planned** (nothing implemented). IDs are stable; reference them in tests and commits.

## R1. Business objective
- R1.1 Central platform for CEO and authorized management to monitor and control all companies, branches, employees, managers, finances, students, clients, projects, tasks and operations.
- R1.2 Per-company isolation of operational and financial records; authorized consolidated group reporting.
- R1.3 CEO: full business access. Super Admin: centralized administrative access. Managers/employees: only authorized companies, branches, modules, records.
- R1.4 Add companies, branches, managers, service categories, course categories and modules without changing existing company-specific source code.

## R2. Companies and modules

### Company 01 — Life Support IT Institute (Education)
Branches: Ramganj IT Center, Chatkhil IT Center.
Modules: student admission; course categories; dynamic courses; batch management; student attendance; instructor management; course fees; installments and outstanding balances; examinations; certificates; branch accounting; admission CRM.
Initial course categories: Microsoft Office, Graphics Design, Digital Marketing, plus dynamically created categories.

### Company 02 — LSIT Agency (Digital Agency)
Modules: lead management; client management; dynamic service categories; project management; task assignment; website development projects; Facebook marketing; digital marketing; video production; video advertisements; monthly recurring clients; quotations; invoices; payments; project costing; international clients; multi-currency transactions.

### Company 03 — Driving Academy
Modules: student admissions; training packages; driving schedules; instructor management; vehicle management; fuel expenses; vehicle maintenance; driving license service tracking; training fees; outstanding balances; certificates; accounting.

### Company 04 — Mobile Point (Technical Education)
Modules: mobile training courses; student admissions; batch management; practical training; equipment management; training fees; outstanding balances; certificates; accounting. **Reuse the common education engine.**

### Company 05 — Ramganj Land Consultancy (রামগঞ্জ ভূমি কনসালটেন্সি)
Modules: client management; land service categories; namjari services; deed registration; khatian services; lost deed search; certified copy services; case and file management; application tracking; document management; government fees; service charges; payment collection; delivery tracking; outstanding balances; accounting; future land training courses.

### Company 06 — Women's Fight Agency (Digital Agency)
**Reuse the LSIT Agency engine.** Additional: Monthly Growth Partnership packages; subscription clients; content production; animation video production; Business Kit delivery.

- R2.7 All company-specific clients, employees, projects, accounting records and documents remain isolated per company.

## R3. Technology direction (owner preference; final versions decided after audit)
Modular Monolith · Laravel · React · TypeScript · Tailwind CSS · shadcn/ui (or equivalent accessible system) · MySQL · Redis (queues/cache where supported) · Laravel-compatible secure auth · Recharts · private file storage · Git · VPS deployment · Nginx or compatible server.
Do not install/upgrade system packages in the audit phase; do not replace existing technology automatically.

## R4. Organizational architecture
- R4.1 Hierarchy: Group → Companies → Branches → Departments → Managers → Employees.
- R4.2 Dynamic company and branch creation.
- R4.3 Multiple managers per company; company-level and branch-level manager assignments.
- R4.4 Each employee belongs to exactly one company.
- R4.5 Individual user accounts; configurable role-based permissions; feature and module permissions.
- R4.6 Company-scoped and branch-scoped database access; CEO cross-company access; Super Admin centralized access.
- R4.7 Future student and client portals.
- R4.8 Authorization enforced on the server, never by frontend visibility.

## R5. Roles
CEO, Super Admin, Company Manager, Branch Manager, Accountant, HR Manager, Employee, Future Student, Future Client.
Permissions are configurable, not hardcoded role checks. CEO full business access does **not** bypass accounting integrity, security or audit controls.

## R6. Central accounting
Chart of accounts; general ledger; income; expenses; journal entries; cash, bank and mobile financial service accounts; receivables; payables; opening balances; central group fund; company funds; branch funds; inter-company transfers; shared expense allocation; owner investments; owner withdrawals; fixed assets; budgets; expense approval; invoice and receipt generation; profit and loss; balance sheet; cash flow; trial balance; daily cash reconciliation; financial period locking; financial audit trails; multi-currency; consolidated group reports.
- R6.1 Default currency BDT. Exact decimals / integer minor units only; never floating point for balances.
- R6.2 Every posted journal entry balances.
- R6.3 Internal-account transfers create no artificial revenue or expense.
- R6.4 Consolidation eliminates applicable inter-company transactions and balances.
- R6.5 Posted transactions are never silently overwritten or deleted; corrections use authorized reversal and adjustment entries.
- R6.6 Separate: invoiced revenue, collected payments, advance payments, actual cash balances, profit, outstanding receivables.
- R6.7 Government fees and client-held funds are classified separately from earned service revenue where applicable.

## R7. Expense approval
- R7.1 Default manager approval threshold BDT 3,000; above it needs CEO/authorized management approval.
- R7.2 Threshold configurable by company, branch, role and authorized policy.
- R7.3 Configurable daily aggregate limits.
- R7.4 Flag potentially split transactions that avoid limits.
- R7.5 Separate expense request, approval, actual payment, and posted accounting entry.
- R7.6 Attachments, receipts, vouchers, approval history.

## R8. Manager tracking and accountability (transparent only)
Manual check-in/out; attendance history; login history; session history; last application activity; daily activity timeline; task and deadline tracking; daily collection tracking; expense tracking; daily closing report; cash discrepancy reporting; monthly targets; configurable KPIs; manager remarks; approval history; report submission status.
- R8.1 Device monitoring limited to authorized, disclosed, company-managed devices: device inventory, name and registration status, authorized sessions, last application connection, optional future-agent heartbeat, session revocation, security event log.
- R8.2 **Prohibited:** covert surveillance, keystroke capture, private message monitoring, webcam/microphone recording, hidden screenshots, personal-device tracking.
- R8.3 A browser cannot see OS activity; do not pretend it can.
- R8.4 Any future endpoint agent needs separate approval, clear employee notice, restricted access and defined retention.
- R8.5 Keep application activity, actual attendance and productivity metrics separate. Being logged in is not proof of productive work.

## R9. HR
Employee profiles; single-company employment assignments; departments; designations; attendance; leave; fixed monthly salary; daily wages; commission; combined structures; bonuses; salary advances; payroll; payslips; employee documents; performance history; employee tasks. Payroll posts to the accounting engine.

## R10. CEO Command Center
Consolidated revenue, expenses, net profit; cash and bank balances; receivables and payables; company, branch and manager performance; manager activity; daily report submission; cash discrepancies; pending approvals; student admissions; new clients; running projects; overdue tasks; monthly targets; alerts.
Filters: today, yesterday, weekly, monthly, yearly, custom range, company, branch, manager, category.
All production metrics come from validated database queries. No hardcoded financial data.

## R11. Design system
Professional enterprise dashboard (not a generic template): desktop-first and responsive; collapsible sidebar; top navigation; company/branch switcher; global search; notification center; breadcrumbs; accessible tables; advanced filters; pagination; skeletons; empty/error states; confirmation dialogs; consistent status indicators; professional charts; keyboard accessibility; light and dark mode. Colours: navy #111C30, primary #365CCE, light bg #F4F6FA, dark bg #101827, success #168B62, warning #D97706, danger #DC5260. Fonts: Inter (English); Hind Siliguri or Noto Sans Bengali (Bangla). Avoid heavy gradients, oversized headings, needless animation, excessive cards.

## R12. Localization
English and Bangla; language switching; translatable navigation and labels; Asia/Dhaka timezone; BDT formatting; other currencies where needed; consistent dates; timestamps stored consistently (UTC) and converted for display; no hardcoded interface text.

## R13. Data migration
Excel, CSV, future authorized Google Sheets; column mapping; preview; validation; duplicate detection; error reports; import history; dry-run; company/branch assignment; historical dates; opening balance reconciliation; safe rollback of unposted batches. Never import historical financial data to production without preview, validation, reconciliation and explicit authorization.

## R14. Security
See `SECURITY_POLICY.md`. Includes: secure auth, password hashing, RBAC, company and branch isolation, server validation, CSRF, XSS/SQLi prevention, rate limiting, secure sessions, 2FA for privileged users, private document storage, authorized downloads, audit and security logging, encrypted backups, secret management, production error protection, DB integrity constraints, automated tenant-isolation tests. No exposed secrets, no default production passwords, no public registration for administrative accounts.

## R15. Development governance
The 18 rules are reproduced in `CLAUDE.md` and apply to every session.

## R16. Documentation
The 16 documents in this folder are mandatory and must be kept current.
