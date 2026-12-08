# Project Overview — LSIT Business OS

Status of this document: **Approved** business context (from the owner's Master Prompt 001), with **Proposed** structure marked.

## 1. Purpose

A single platform where the CEO and authorized management can see and control every company,
branch, employee, manager, finance record, student, client, project, task and operation of the group.
Each company keeps isolated operational and financial records; authorized users can see consolidated group reports.

Production domain: https://lsitoffice.lsitagency.com/

## 2. Group structure

```
Group Organization
 └─ Company
     └─ Branch
         └─ Department
             └─ Manager / Employee
```

New companies, branches, managers, service categories, course categories and modules must be addable
**without changing existing company-specific source code** (configuration and data, not code forks).

## 3. Initial companies (Approved)

| # | Company | Type | Engine | Branches / notes |
|---|---------|------|--------|------------------|
| 1 | Life Support IT Institute | Education & Training | Education engine | Ramganj IT Center, Chatkhil IT Center |
| 2 | LSIT Agency | Digital Agency | Agency engine | International clients, multi-currency |
| 3 | Driving Academy | Driving Training | Driving module (reuses education fee/admission parts where sensible) | Vehicles, fuel, maintenance |
| 4 | Mobile Point | Technical Education | Education engine (reused) | Practical training, equipment |
| 5 | Ramganj Land Consultancy (রামগঞ্জ ভূমি কনসালটেন্সি) | Land consultancy & services | Land services module | Namjari, deed, khatian, case files; future land courses (education engine) |
| 6 | Women's Fight Agency | Digital Agency | Agency engine (reused) | Growth Partnership packages, subscriptions, content/animation, Business Kit |

Reuse rule: Life Support IT + Mobile Point share one education engine; LSIT Agency + Women's Fight Agency share one agency engine.
Company-specific differences are expressed through configuration, company modules and extension tables — not copied code.

## 4. Main capability areas

1. Organization, users, roles and permissions (server-enforced, configurable).
2. Central double-entry accounting with group/company/branch funds and consolidation.
3. Expense request → approval → payment → posting workflow.
4. Manager Control Center (attendance, activity, daily closing, targets) with transparent, disclosed monitoring only.
5. HR and payroll integrated with accounting.
6. CEO Command Center (live consolidated dashboard).
7. Company engines: education, agency, driving, land.
8. Tasks, assets, inventory, office operations.
9. Data migration center for historical Excel/CSV/Sheets data.
10. English + Bangla localization, BDT default, Asia/Dhaka time.
11. Future student and client portals.

## 5. Users

CEO, Super Admin, Company Manager, Branch Manager, Accountant, HR Manager, Employee, and (future) Student and Client.
See `ROLE_PERMISSION_MATRIX.md`.

## 6. What exists today

Nothing is built yet. See `IMPLEMENTATION_STATUS.md`. Phase 00 only produces the audit, architecture proposal and these documents.

## 7. Document map

| File | Purpose |
|------|---------|
| `MASTER_REQUIREMENTS.md` | Full approved requirement list |
| `SYSTEM_ARCHITECTURE.md` | Proposed stack, modules, isolation, auth, storage, backup, deployment |
| `DATABASE_DESIGN.md` | Initial database blueprint |
| `ROLE_PERMISSION_MATRIX.md` | Roles, permission naming, default matrix |
| `ACCOUNTING_RULES.md` | Accounting invariants and flows |
| `DESIGN_SYSTEM.md` | Visual and interaction rules |
| `SECURITY_POLICY.md` | Security requirements and controls |
| `DEVELOPMENT_ROADMAP.md` | Phases 00–13 and Phase 01 checklist |
| `IMPLEMENTATION_STATUS.md` | Honest status board |
| `CHANGELOG.md` | Change history |
| `DECISION_LOG.md` | Decisions and open questions |
| `TESTING_STRATEGY.md` | Test layers and mandatory suites |
| `DEPLOYMENT_GUIDE.md` | Environments, release and backup procedure (proposed) |
| `DATA_MIGRATION_PLAN.md` | Import center plan |
