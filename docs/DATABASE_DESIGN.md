# Database Design — Initial Blueprint

Status: **Proposed design only.** No migration has been written or run. Names and columns are a blueprint for Phase 01/02 and may be refined with owner approval.

## 1. Conventions
- Engine InnoDB, charset `utf8mb4`, collation `utf8mb4_0900_ai_ci` (MySQL) or the MariaDB equivalent.
- Primary keys: `BIGINT UNSIGNED AUTO_INCREMENT` internally plus a `uuid` (CHAR(26) ULID) column on externally-referenced entities for URLs and imports.
- Tenant-owned tables: `company_id` NOT NULL (+ `branch_id` NULL/NOT NULL as appropriate), indexed; composite unique `(company_id, id)` enabling composite FKs.
- Money: `BIGINT` minor units + `currency_code CHAR(3)`. FX rates `DECIMAL(18,8)`. Never FLOAT/DOUBLE.
- Timestamps: `created_at`, `updated_at` stored UTC. Accounting dates use `DATE`.
- Soft delete (`deleted_at`) only for master data (companies, branches, users, employees). Financial and audit rows are never soft-deleted or hard-deleted; they are reversed/voided with a new row.
- Every table: `created_by`, `updated_by` (nullable FK users) where meaningful.
- Statuses are string columns with CHECK constraints (or lookup tables), not magic integers.

## 2. Entity-relationship overview

```mermaid
erDiagram
  organizations ||--o{ companies : has
  business_types ||--o{ companies : classifies
  companies ||--o{ branches : has
  companies ||--o{ departments : has
  branches  ||--o{ departments : "optional"
  companies ||--o{ employees : employs
  users ||--o| employees : "may be"
  users ||--o{ user_assignments : granted
  roles ||--o{ user_assignments : "role in"
  roles ||--o{ role_permissions : contains
  permissions ||--o{ role_permissions : in
  modules ||--o{ company_modules : "enabled as"
  companies ||--o{ company_modules : enables
  users ||--o{ user_sessions : opens
  registered_devices ||--o{ user_sessions : "used by"
  companies ||--o{ ledger_accounts : owns
  companies ||--o{ financial_periods : has
  companies ||--o{ journal_entries : books
  journal_entries ||--|{ journal_lines : contains
  ledger_accounts ||--o{ journal_lines : "posted to"
  ledger_accounts ||--o| treasury_accounts : backs
  companies ||--o{ expense_requests : raises
  expense_requests ||--o{ expense_approvals : "decided by"
  companies ||--o{ fund_transfers : "from/to"
  users ||--o{ notifications : receives
  users ||--o{ audit_logs : acts
```

## 3. Tables

### 3.1 Organization (group-level and tenant structure)

| Table | Key columns | Notes |
|-------|-------------|-------|
| `organizations` | id, uuid, name, legal_name, base_currency (default BDT), timezone (Asia/Dhaka), default_locale | One row now (the LSIT group); supports a future second group |
| `business_types` | id, code (education, agency, driving, land, …), name_key, default_modules (JSON) | Group-level catalog; drives which modules a new company gets |
| `companies` | id, uuid, organization_id, business_type_id, code (unique), name, name_bn, functional_currency, fiscal_year_start_month, status, is_group_treasury (bool) | `is_group_treasury` marks the central group fund entity (see ACCOUNTING_RULES §9) |
| `branches` | id, company_id, code (unique per company), name, name_bn, address, phone, status | UNIQUE(company_id, id) |
| `departments` | id, company_id, branch_id NULL, name, name_bn, parent_department_id NULL | FK (company_id, branch_id) → branches |

### 3.2 Identity and access

| Table | Key columns | Notes |
|-------|-------------|-------|
| `users` | id, uuid, organization_id, name, email (unique), password (hash), locale, is_active, two_factor_secret (encrypted), two_factor_confirmed_at, must_change_password, last_login_at | Staff only in Phase 01. Future portal accounts via separate account type/table (Unresolved) |
| `roles` | id, organization_id, key (unique), name_key, is_system, description | Seeded system roles + custom roles |
| `permissions` | id, key (unique, `module.resource.action`), module_key, name_key, is_sensitive | Catalog, seeded from code |
| `role_permissions` | role_id, permission_id | PK(role_id, permission_id) |
| `user_assignments` | id, user_id, role_id, scope_type (group/company/branch), company_id NULL, branch_id NULL, starts_at, ends_at NULL, granted_by | CHECK scope consistency; unique active (user, role, scope) |
| `user_permission_overrides` | id, user_id, permission_id, effect (allow/deny), scope…, reason, expires_at | Rare, audited |
| `modules` | id, key (unique), name_key, depends_on (JSON), is_core | Catalog: accounting, education, agency, … |
| `company_modules` | company_id, module_id, is_enabled, enabled_at, config (JSON) | PK(company_id, module_id) |
| `settings` | id, scope_type (organization/company/branch/user), scope_id, key, value (JSON), updated_by | UNIQUE(scope_type, scope_id, key); includes approval defaults, locale defaults |

### 3.3 Staff, devices, sessions

| Table | Key columns | Notes |
|-------|-------------|-------|
| `employees` | id, uuid, company_id, branch_id NULL, department_id NULL, user_id NULL UNIQUE, employee_no (unique per company), full_name, name_bn, designation, join_date, status, salary_structure_id NULL | **One company per employee**: company_id NOT NULL, single row per person; transfers recorded in an employment history table (Phase 09) |
| `registered_devices` | id, company_id, name, device_type, identifier_hash, registered_by, registration_status (pending/approved/revoked), disclosed_to_user_at, last_seen_at | Only company-managed, disclosed devices. No covert data |
| `user_sessions` | id (session id hash), user_id, device_id NULL, ip_address, user_agent, started_at, last_activity_at, revoked_at, revoked_by | Backs session history and revocation |
| `login_history` | id, user_id NULL, email_attempted, outcome, ip_address, user_agent, occurred_at | Append-only |

### 3.4 Audit and notifications

| Table | Key columns | Notes |
|-------|-------------|-------|
| `audit_logs` | id, occurred_at, actor_user_id, company_id NULL, branch_id NULL, action, subject_type, subject_id, old_values (JSON, redacted), new_values (JSON, redacted), ip_address, request_id, prev_hash, row_hash | **Append-only**: DB trigger blocks UPDATE/DELETE; hash chain detects tampering |
| `security_events` | id, occurred_at, user_id NULL, event_type, severity, ip_address, details (JSON) | Failed logins, 2FA changes, session revocation, permission changes, export/download of sensitive files |
| `notifications` | id, user_id, company_id NULL, type, data (JSON), read_at, created_at | Delivered in-app; email later |

### 3.5 Accounting foundation

| Table | Key columns | Notes |
|-------|-------------|-------|
| `currencies` | code PK, name_key, minor_unit_digits, symbol | BDT = 2 |
| `exchange_rates` | id, from_code, to_code, rate DECIMAL(18,8), rate_date, source | Dated, immutable once used |
| `ledger_accounts` (chart of accounts) | id, company_id, code, name, name_bn, type (asset/liability/equity/revenue/expense), subtype, parent_id, normal_balance, is_postable, currency_code NULL, is_system, status | UNIQUE(company_id, code); UNIQUE(company_id, id) |
| `treasury_accounts` | id, company_id, branch_id NULL, ledger_account_id, kind (cash/bank/mfs), name, currency_code, bank_name, account_ref_masked, status | Cash/bank/mobile-financial-service accounts; each backed by one ledger account. FK (company_id, ledger_account_id) |
| `financial_periods` | id, company_id, fiscal_year, period_no, start_date, end_date, status (open/closed/locked), closed_by, closed_at | UNIQUE(company_id, fiscal_year, period_no); no overlaps |
| `number_sequences` | company_id, scope_key (e.g. JV-2026), next_value | Row-locked to give gapless numbers |
| `journal_entries` | id, uuid, company_id, branch_id NULL, entry_no (unique per company), entry_date, period_id, status (draft/posted/reversed), source_type, source_id, memo, currency_code, total_debit_minor, total_credit_minor, reverses_entry_id NULL, reversed_by_entry_id NULL, posted_by, posted_at | CHECK total_debit = total_credit when posted; UPDATE/DELETE of posted rows blocked by trigger |
| `journal_lines` | id, journal_entry_id, company_id, line_no, ledger_account_id, branch_id NULL, debit_minor, credit_minor, currency_code, fx_rate, base_debit_minor, base_credit_minor, counterparty_company_id NULL, memo, dimension fields (department_id, project_ref) | CHECK (debit_minor = 0 XOR credit_minor = 0), both ≥ 0; composite FK (company_id, ledger_account_id) |
| `approval_policies` | id, company_id NULL(group default), branch_id NULL, role_id NULL, per_transaction_limit_minor, daily_aggregate_limit_minor NULL, currency_code, approver_permission, priority, is_active | Default BDT 3,000 per transaction for managers; most specific policy wins |
| `expense_requests` | id, uuid, company_id, branch_id, requested_by, category_id, payee, amount_minor, currency_code, description, expense_date, status (draft/submitted/approved/rejected/paid/cancelled), requires_approval, split_flag, journal_entry_id NULL | Separate from payment and posting |
| `expense_approvals` | id, expense_request_id, step_no, approver_user_id, decision (approved/rejected), decided_at, comment, policy_id | Immutable history |
| `expense_payments` | id, expense_request_id, treasury_account_id, paid_amount_minor, paid_at, paid_by, voucher_no, journal_entry_id | Actual payment record |
| `fund_transfers` | id, uuid, from_company_id, from_treasury_account_id, to_company_id, to_treasury_account_id, amount_minor, currency_code, fx_rate NULL, kind (internal/inter_company/group_fund), status (draft/approved/posted/reversed), from_journal_entry_id, to_journal_entry_id, requested_by, approved_by, reason | CHECK from ≠ to; produces mirrored journals, never revenue/expense |
| `files` | id, uuid, company_id, disk, path, original_name, mime, size, sha256, uploaded_by, attachable_type, attachable_id | Private storage index |

Phase 02+ adds: invoices, receipts, budgets, fixed_assets, allocations, bank_reconciliations. Engine tables (students, courses, batches, leads, projects, land_cases, …) arrive in their phases.

## 4. Integrity rules enforced in the database
1. Composite FKs `(company_id, x_id)` for every tenant child → parent.
2. CHECK constraints on journal lines, scope consistency in `user_assignments`, one-active-company per employee.
3. Triggers: block UPDATE/DELETE on `audit_logs`, `security_events`, `login_history`, `expense_approvals`, posted `journal_entries` and their `journal_lines`.
4. Unique indexes for codes, numbers and natural keys per company.
5. Runtime DB user has no DROP/ALTER/TRUNCATE; migrations run with a separate privileged user.

## 5. Indexing guidance
- Every tenant table: index `(company_id, created_at)`; reporting tables add `(company_id, entry_date)`, `(company_id, ledger_account_id, entry_date)`.
- Audit: `(company_id, occurred_at)`, `(subject_type, subject_id)`, `(actor_user_id, occurred_at)`.

## 6. Open design questions
See `DECISION_LOG.md`: group-treasury modelling, one-user-many-roles scope semantics, portal account storage, CoA template per business type, fiscal year definition.

## 7. Phase 02 changes (implemented in migration `2026_12_10_000001_phase02_company_branch_management`)
Status: **Implemented** (sandbox, SQLite + MariaDB 10.11). **Additive only**: no table or column dropped, no data rewritten; safe on a populated database (verified by in-place upgrade simulations). Never edit this migration after it is applied — add a new one.

| Table | Added | Notes |
|---|---|---|
| `business_types` | `description`, `description_bn`, `status` (default `active`) | `default_modules` (JSON) is the editable module template. `code` is immutable (route key). Archived types cannot be chosen for new companies. |
| `companies` | `description`, `email`, `phone`, `whatsapp`, `website`, `address`, `established_on`, `logo_path`, `timezone` (default `Asia/Dhaka`), `preferred_locale`, `created_by`, `updated_by`; index (`status`, `business_type_id`) | `status` vocabulary: `active | inactive | archived`. `logo_path` is a private-disk path never exposed by the API. Name uniqueness is enforced in the application (not by a DB index). |
| `branches` | `branch_type` (default `branch_office`), `email`, `opened_on`, `created_by`, `updated_by`; index (`company_id`, `status`) | Exactly one primary unit per company is enforced in the application. `company_id` is immutable. |
| `modules` | `family` (indexed) | common / education / agency / driving / land / system. `status` implemented|planned lives in config and registry rows. |
| `company_modules` | `updated_by` | `is_enabled` per company; `operational` is computed (`enabled && implemented`). |

Settings use the existing `settings` table (scopes organization / company / branch; key `expenses.approval_threshold`, integer minor units + currency). A missing override row means "inherit" (Global → Company → Branch).
Retention: nothing is physically deleted; archive is the removal mechanism. Audit rows for all lifecycle actions are append-only and hash-chained.

## 8. Phase 03 changes (migration `2026_12_11_000001_phase03_users_workforce`, additive only)
- `users`: name_bn, phone, address, photo_path, status (active|suspended|archived), must_change_password, last_activity_at, password_changed_at, suspended_at, status_reason, created_by, updated_by. Existing `is_active=false` rows become `suspended`.
- `roles`: status, scope_limit (branch|company|group), is_protected (CEO, Super Admin). `permissions`: status (implemented|planned). `departments`: uuid, status, description.
- New: `designations`, `employees` (single company, unique code per company, optional unique user link), `employee_branches` (composite FK keeps branch inside the employee's company), `compensation_profiles` (integer minor units, effective_from/to history), `user_permission_overrides` (allow|deny with scope), `assignment_history`, `login_events` (no passwords, tokens or raw session ids).
- Manager spending limit is stored in `settings` (`scope_type='user'`, key `expenses.manager_limit`).
- `down()` is intentionally empty; production is never rolled back by migration.

## Phase 04 tables (implemented, migration `2026_12_12_000001_phase04_accounting`)
`accounting_books` (company_id nullable unique, kind, legal_entity_status, initialization_status) · `chart_of_accounts` · `fiscal_years` · `financial_periods` · `journal_sequences` · `journal_entries` (unique: book+number, book+idempotency_key `je_book_idem_unique`, book+source `je_book_source_unique`) · `journal_lines` · `financial_accounts` (no balance column) · `opening_balance_batches` (unique posted marker `ob_book_posted_unique`) · `opening_balance_items`. Amounts are unsigned bigint minor units; MariaDB index names are kept under 64 characters.


## Phase 05 tables (migration 2026_12_15_000001)
`simple_categories` (company, kind income/expense, parent, name EN/BN, status), `simple_accounts` (company, optional branch, type, opening balance), `simple_attachments` (private path, mime, size), `simple_recurring` (template, next_due), `simple_sequences` (per-company numbering), `simple_status_history`. `simple_entries` gains txn_no, category/subcategory ids, nature, account, payment method, reference, idempotency_key, corrects_id, approval fields, policy_snapshot, split_flag, recurring link. Unique: company+txn_no, company+idempotency_key, recurring_id+recurring_due. Money stays in integer minor units.

## Phase 10A education tables (implemented)
- `course_categories` (company, code, name, name_bn, sort_order, status; unique company+code and company+name).
- `courses` (company, category, code, name, name_bn, description, duration_value/unit, total_classes, `fee_minor`, currency, all_branches, status; unique company+code).
- `course_branches` (course, branch) when a course is not offered at every branch.
- `class_batches` (company, branch, course, code, name, instructor_employee_id, start_date, expected_end_date, class_days, class_time_start/end, capacity, status; unique company+code).

## Phase 10B CRM tables (migrations 2026_12_19..21)
- `crm_sources`, `crm_leads` (one primary source; `phone_norm`; `review_status`; `campaign_id`), `crm_lead_courses`, `crm_visits`, `crm_followups`, `crm_activities` (`is_communication` only for staff-recorded contact), `crm_assignments`, `crm_status_history`.
- `crm_campaign_messages` (uuid, company_id, branch_id null, campaign_id null, sent_on, messages count, note, created_by): SMS count records only; no money is stored here.
- `edu_students` (uuid, company_id, branch_id, student_code unique per company, lead_id, source_id, course_id, batch_id, st_batch, admission_date, personal fields, photo_path (private disk), party_id, invoice_id, fee_minor snapshot, next_payment_date, status active|completed|dropped). Money lives in the linked Phase 06 invoice/receipts only.
- `crm_campaigns` (budget in minor units, status draft/active/paused/completed/cancelled), `crm_campaign_expenses` (unique `simple_entry_id`: one expense, one campaign).
- `crm_notifications` (unique `user_id + dedupe_key`), `crm_reviews` (review history).
- The foreign key `crm_leads.campaign_id -> crm_campaigns` is added on MariaDB only (SQLite cannot add it); the tests ran on SQLite.

## Phase 10E - student attendance (additive)
- `edu_attendance_sessions` (uuid, company, branch, course, batch, session_date, slot main|s2|s3, status draft|submitted|reviewed|returned, instructor_employee_id, taken_by, submitted_at, reviewed_by/at, review_note; UNIQUE batch + date + slot).
- `edu_attendance_records` (session, student, status present|absent|late|leave, note; UNIQUE session + student).
- `edu_attendance_corrections` (session, requested_by, reason, changes json, status pending|approved|rejected, decided_by/at). No global access scope: `AttendanceService` applies company, branch and own-batch rules to every query.

## Phase 10F - exams and results (additive, LSIT-010F-01)
- `edu_exam_categories` (company, code, name, name_bn, defaults json, status active|archived). `edu_grading_policies` (company, name, status, is_default, effective_from, course_ids) with `edu_grading_ranges` (min/max percent, grade, grade_point, is_pass; ranges validated: no overlap, no gap, 0 to 100).
- `edu_exams` (uuid, company, branch, course, batch, category, grading_policy, code UNIQUE per company, date/times, venue, examiner, pass_percent, status, result_status, snapshot json frozen when results start, version for optimistic locking, retake_of_exam_id, attempt_type/no, submitted/approved/published by+at). `edu_exam_components` (name, kind, max, pass, required, order, examiner).
- `edu_exam_roster` (frozen student snapshot, exam attendance present|absent|excused|null, eligible, removed_reason; UNIQUE exam + student). `edu_exam_marks` (component attendance, nullable marks; null never means zero; UNIQUE exam + student + component).
- `edu_exam_results` (published rows only: uuid, unique reference, revision, is_current, outcome pass|fail|absent|incomplete, obtained, maximum, percent, grade, components json; UNIQUE exam + student + revision). `edu_exam_reviews` (workflow history), `edu_exam_schedule_changes`, `edu_exam_corrections` (changes json, requester, decider). No global access scope: `ExamService::scoped()` applies company, branch and own-exam rules.

## Phase 10F - certificates (additive, LSIT-010F-02)
`edu_certificate_templates`, `edu_certificate_template_versions` (layout JSON, sha256, locked flag), `edu_certificate_sequences` (prefix, padding, next_number, policy), `edu_certificates` (unique code and public_token, immutable `snapshot` JSON, pdf path/sha256, unique nullable `active_key` = student id while draft/awaiting/issued to block duplicates), `edu_certificate_events`, `edu_certificate_corrections`.
