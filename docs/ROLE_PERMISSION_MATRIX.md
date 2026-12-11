# Role and Permission Matrix

Status: **Proposed**. Roles are required by the owner (Approved); the default permission grants below are a starting proposal that the owner must review. All grants are data (editable roles), not hardcoded checks.

## 1. Model
- Permission key format: `module.resource.action` (e.g. `accounting.journal.post`).
- Role = named bundle of permissions. Assignment = (user, role, scope) where scope is **group**, **company** or **branch**. Higher scope covers lower scope.
- A permission works only if the module is enabled for the company.
- Server-side enforcement through policies; the UI hides what the user cannot do, but hiding is never the control.

## 2. Roles

| Role | Scope typically | Purpose |
|------|-----------------|---------|
| CEO | group | Full business access across companies, including consolidated reports and approvals |
| Super Admin | group | Centralized system administration (users, roles, companies, modules, settings, security) |
| Company Manager | company | Runs one company; approves within policy |
| Branch Manager | branch | Runs one branch |
| Accountant | company (or group) | Maintains books; posts and reverses entries within rules |
| HR Manager | company (or group) | Employees, attendance, leave, payroll preparation |
| Employee | company/branch | Own tasks, check-in/out, own records |
| Student (future) | portal | Own admission, fees, attendance, results |
| Client (future) | portal | Own projects, invoices, documents |

## 3. Guardrails that hold for every role
- No role may edit or delete a posted journal entry, delete audit/security logs, or change a locked period. Only reversal/adjustment entries through the authorized workflow.
- CEO full business access does not bypass accounting integrity, audit logging or security controls; CEO actions are logged like anyone else's.
- Sensitive permissions (marked ◆) require two-factor authentication.
- Super Admin administrative access does not automatically include financial data access (see Unresolved U-04 in `DECISION_LOG.md`).

## 4. Default matrix (Proposed)
Legend: ● allowed · ○ own records only · ◐ within policy limit / needs approval · — not granted. Scope applies as assigned.

| Permission area | CEO | Super Admin | Company Mgr | Branch Mgr | Accountant | HR Mgr | Employee |
|-----------------|:---:|:-----------:|:-----------:|:----------:|:----------:|:------:|:--------:|
| Organization: manage companies/branches ◆ | ● | ● | — | — | — | — | — |
| Organization: view own companies/branches | ● | ● | ● | ● | ● | ● | ○ |
| Users: create/disable, reset 2FA ◆ | ● | ● | — | — | — | ◐ HR staff only | — |
| Roles/permissions: edit ◆ | ● | ● | — | — | — | — | — |
| Modules: enable/disable per company ◆ | ● | ● | — | — | — | — | — |
| Settings: group-level | ● | ● | — | — | — | — | — |
| Settings: company-level | ● | ● | ● | — | — | — | — |
| Accounting: view ledger/reports | ● | — (U-04) | ● | ◐ branch | ● | — | — |
| Accounting: create/post journals ◆ | ◐ | — | — | — | ● | — | — |
| Accounting: reverse/adjust ◆ | ● | — | — | — | ● (with reason) | — | — |
| Accounting: close/lock period ◆ | ● | — | — | — | ◐ propose | — | — |
| Consolidated group reports ◆ | ● | — | — | — | ◐ if granted | — | — |
| Treasury: transfers between accounts | ● | — | ◐ | ◐ | ● | — | — |
| Inter-company/group fund transfer ◆ | ● | — | ◐ request | — | ◐ prepare | — | — |
| Expenses: request | ● | — | ● | ● | ● | ● | ● |
| Expenses: approve (≤ policy limit) | ● | — | ● ≤ BDT 3,000 default | ● ≤ branch limit | — | — | — |
| Expenses: approve (> limit) ◆ | ● | — | — | — | — | — | — |
| Expenses: record payment | ● | — | ◐ | ◐ | ● | — | — |
| HR: employee records | ● | ◐ view | ◐ view | ◐ view | — | ● | ○ |
| HR: payroll prepare/approve ◆ | ● approve | — | — | — | ◐ post | ● prepare | ○ own payslip |
| Attendance: check-in/out | ● | ● | ● | ● | ● | ● | ● |
| Attendance: view team | ● | — | ● | ● branch | — | ● | — |
| Manager Control Center (view others) | ● | — | ● own company | ● own branch | — | — | — |
| Daily closing: submit | — | — | ● | ● | ◐ | — | — |
| Tasks: create/assign | ● | — | ● | ● | — | — | ○ |
| Education / Agency / Driving / Land modules | ● | — | ● | ● branch | ◐ finance parts | — | ◐ assigned |
| Documents: upload/view | ● | ◐ | ● | ● | ● finance | ● HR | ○ |
| Audit logs: view ◆ | ● | ● | ◐ company | — | ◐ finance | — | — |
| Devices/sessions: view & revoke ◆ | ● | ● | ◐ company | — | — | — | ○ own sessions |
| Data import (dry-run) | ◐ | ◐ | — | — | ● | — | — |
| Data import (commit) ◆ | ● authorizes | — | — | — | ◐ after authorization | — | — |

Notes: Company Manager and Branch Manager limits come from `approval_policies`, not code. "—" for Super Admin on finance is the proposal; the owner decides (U-04).

## 5. Permission catalog groups (initial keys, Phase 01 seeds those marked P01)
- `organization.company.*`, `organization.branch.*`, `organization.department.*` (P01)
- `identity.user.*`, `identity.session.*`, `identity.device.*` (P01)
- `access.role.*`, `access.assignment.*` (P01)
- `modules.company_module.manage` (P01)
- `settings.*` (P01) · `audit.log.view` (P01)
- `accounting.*`, `treasury.*`, `expenses.*` (Phase 02)
- `dashboard.ceo.view`, `reports.consolidated.view` (Phase 03)
- `manager_control.*` (Phase 04) · `education.*`, `agency.*`, `driving.*`, `land.*` (Phases 05–08) · `hr.*` (Phase 09) · `tasks.*`, `assets.*` (Phase 10) · `migration.*` (Phase 11)

## 6. Testing requirement
Every permission key has a test proving: allowed in scope, denied out of scope, denied when module disabled, denied for other company. See `TESTING_STRATEGY.md`.

## 7. Phase 02 additions — implemented permissions (sandbox)
Status: **Implemented** in code and tests (not deployed). Seeded by `lsit:setup` from `config/lsit.php`; existing role grants are never removed, new keys are only added.

| Permission | Purpose | CEO | Super Admin | Company Manager | Others |
|---|---|---|---|---|---|
| `organization.company.create` | Create a company | ● | ● | — | — |
| `organization.company.update` | Edit company details, logo | ● | ● | — | — |
| `organization.company.archive` | Activate / deactivate / archive / restore a company | ● | ● | — | — |
| `organization.branch.create` | Create a branch / operating unit | ● | ● | — | — |
| `organization.branch.update` | Edit a branch | ● | ● | — | — |
| `organization.branch.archive` | Activate / deactivate / archive / restore a branch | ● | ● | — | — |
| `organization.business_type.view` | See business types | ● | ● | — | — |
| `organization.business_type.manage` | Create/edit/archive/restore business types and templates | ● | ● | — | — |
| `organization.company_module.view` | See module registry and a company's module states | ● | ● | ○ read-only | — |
| `organization.company_module.manage` | Enable/disable modules, apply template | ● | ● | — | — |
| `organization.company_settings.view` | See effective expense threshold | ● | ● | ○ read-only | — |
| `organization.company_settings.manage` | Change company/branch expense threshold override | ● | ● | — | — |
| `organization.activity.view` | Company activity history tab | ● | ● | ○ read-only | — |

Rules proven by tests: permissions are scoped (group/company/branch); a Company Manager cannot create companies/branches or edit modules/settings and sees only own company; "All companies" context requires group-wide access; enabling a module grants no permission; every route checks the permission **on the server** (hiding buttons is not the control). Upgrade check (sandbox, Phase 01 DB copy): CEO went from 12 to 25 permissions, Company Manager received no create/manage permission. Owner review of this default matrix is still pending (it remains **Proposed** for the owner).

## 8. Phase 03 additions (implemented, sandbox)
**Evaluation order (server side):** account active → permission granted by a role at a scope covering the company/branch → explicit user **deny** override wins over everything → user **allow** override only for implemented permissions the grantor holds → module availability → ownership.
**New keys (implemented):** `identity.user.create|update|status|password_reset`, `identity.assignment.manage`, `identity.session.view|revoke`, `access.permission.manage`, `workforce.manager.view|manage`, `workforce.employee.view|manage`, `workforce.department.manage`, `workforce.designation.manage`, `workforce.employment.view`, `workforce.compensation.view|manage`.
**Planned keys (listed, cannot be granted):** `accounting.*` (9), `operations.*` (8), `reports.*` (2), `security.device.manage`.
**Delegation rules:** you can only grant a role whose permissions you hold at that scope (dashboard landing permissions excepted); only the CEO can grant/remove/edit protected roles; nobody changes their own access; the last active CEO cannot be suspended, archived or demoted; a role still in use cannot be archived. Salary visibility needs `workforce.compensation.view` (HR Manager does not have it by default).
**Role scope limits:** custom roles carry the widest scope they may be given (branch < company < group).

## Safe-delete permissions (Phase 03.2) — CEO only by default
`organization.business_type.delete`, `organization.company.delete`, `organization.branch.delete`, `identity.user.delete`, `workforce.lookup.delete` (departments and designations). All marked sensitive. Existing installations receive them on the next `lsit:setup` run (new permissions are attached to existing roles only when first created, so the CEO role gets them and other roles do not).

## Phase 04 accounting permissions (implemented)
Eighteen keys: `accounting.chart.view|manage`, `book.manage`, `financial_account.manage`, `cashbank.view`, `opening.manage|authorize`, `period.manage|close|reopen`, `journal.view|draft|post|reverse|control_post`, `ledger.view`, `trial_balance.view`, `statement.view`.
- CEO: all. Super Admin: view, configure and draft only (cannot post, reverse, authorize, close or reopen). Accountant: view, draft, post, opening.manage and reports. Managers and employees: none.
- A company book needs the permission at group or company scope; the group treasury book needs group scope. Posting to a control account manually needs `accounting.journal.control_post` (CEO).
- Roles keep their previous planned `accounting.*` keys untouched; they stay `planned` and cannot be granted.

## Simple Accounts permissions (implemented)
`simple.entry.view`, `simple.entry.record`, `simple.entry.void` (module accounting). Granted to CEO/Super Admin, company and branch managers and accountants through `lsit:setup`.


## Phase 05 permissions
`simple.category.manage`, `simple.account.manage`, `simple.entry.approve`, `simple.recurring.manage`. CEO and Super Admin get all four. Company manager: category, account, recurring (not approve). Accountant: recurring. Approval is never granted to the person who recorded the expense by default.

## Phase 10A permissions (implemented, sandbox)
| Permission | CEO | Super Admin | Company Manager | Branch Manager |
|---|---|---|---|---|
| education.dashboard.view | yes | yes | yes | yes |
| education.category.view | yes | yes | yes | yes |
| education.category.manage | yes | yes | yes | no |
| education.course.view | yes | yes | yes | yes |
| education.course.manage (sensitive: sets fees) | yes | yes | yes | no |
| education.batch.view | yes | yes | yes | yes |
| education.batch.manage | yes | yes | yes | yes (own branch only) |
The company module `education` must be switched on. Batches are filtered by branch assignment.

## Organisation hierarchy gap analysis (LSIT-ORG-001)
| Requirement | Status |
|---|---|
| Hierarchy CEO > Super Admin > Company Manager > Branch Manager > Staff | Implemented (roles and scoped assignments) |
| No privilege escalation, no self change, protected roles | Implemented (`UserAccess`) |
| Company Manager creates staff accounts, assigns branches/roles | Missing: role has view only (needs `identity.user.create` etc. with scope-limited delegation) |
| Company-scoped custom roles and editable templates (Admission Officer, Instructor, ...) | Missing: roles are organisation-wide |
| Record scopes own / assigned / department | Missing (branch and company scopes exist) |
| Review workflow Draft > Submitted > Reviewed > Approved/Returned | Missing (expense approval exists for expenses only) |
| Manager dashboard, staff dashboard | Missing (generic dashboards only) |
| Role-based sidebar | Implemented (server filters by permission, module and status) |
| Expense limit 3,000 BDT not inherited by staff | Implemented |

## Phase 10B CRM roles
CEO, Super Admin, Company Manager: all `crm.*`. Branch Manager: all except `crm.source.manage` and `crm.campaign.manage`. New roles: Receptionist (view assigned, create, followups), Admission Officer, Customer Support Officer, Marketing Officer (campaigns), Follow-up Officer (own follow-ups). Own-record rule: `crm.lead.view_assigned` = records assigned to or created by the user; `crm.lead.view` = every lead in the granted branch scope. Review: staff submit with `crm.lead.edit`, managers decide with `crm.review.manage`. Reports need `crm.report.view`, CSV needs `crm.report.export`. Marketing officers cannot record the expense itself unless they also hold `simple.entry.record`.

## Phase 10E attendance roles
`education.attendance.view`, `.take` and `.manage` (sensitive) go to CEO, Super Admin, Company Manager and Branch Manager. New role Instructor: view + take only, limited to batches assigned to them; cannot review or approve corrections.

## Phase 10F exam permissions (LSIT-010F-01)
`education.exam.view|manage|settings|marks|review|approve|publish|correct|correct_approve|export`. CEO, Super Admin, Company Manager: all. Branch Manager: view, manage, marks, review, correct, export (branch only). Instructor: view, marks, correct (own batches or exams assigned to them). Approving a result needs a different user from the one who submitted it; approving a correction needs a different user from the requester. settings, approve, publish and correct_approve are sensitive.

## Certificate permissions (LSIT-010F-02)
`education.certificate.view|draft|approve*|issue*|download|bulk*|correct|correct_approve*|revoke*|template*|numbering*|reports` (* sensitive). CEO, Super Admin, Company Manager: all. Branch Manager: view, draft, approve, issue, download, bulk, correct, reports (own branches). Instructors: none. No self-approval of drafts or corrections.
