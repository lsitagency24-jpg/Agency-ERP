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
