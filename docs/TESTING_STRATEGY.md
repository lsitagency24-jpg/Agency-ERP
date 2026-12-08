# Testing Strategy

Status: **Proposed**. No tests exist yet (no code). A test result may be reported only if it was actually run.

## 1. Principles
Every new module ships with automated tests (governance rule 9). Security, isolation and money tests are blocking: a failure stops release. Tests use factories and generated data only — never production data.

## 2. Layers

| Layer | Tooling (proposed) | Scope |
|-------|--------------------|-------|
| Unit | Pest / PHPUnit | Money, rounding, policy resolution, split detection, numbering, value objects |
| Feature (HTTP) | Pest + Laravel test client | Controllers, policies, validation, auth flows, file downloads |
| Database/integration | Pest with real MySQL/MariaDB (same engine as production), `RefreshDatabase` on test DB only | Constraints, composite FKs, triggers, transactions, concurrency (locks, gapless numbers) |
| Architecture | Pest arch tests | Module boundaries, no role-name checks, no float money, no raw SQL without bindings, models with `company_id` use the scope |
| Frontend unit/component | Vitest + Testing Library | Components, i18n, formatting, state handling |
| Accessibility | axe via Playwright | Keyboard paths, contrast, labels on key pages |
| End-to-end | Playwright (Chromium) | Login+2FA, switcher, create company/branch, permissions UI, light/dark, language switch |
| Static analysis | Larastan, TypeScript strict, ESLint | Every commit |
| Dependency/security | `composer audit`, `npm audit`, secret scan | Every CI run |
| Performance | Query-count and slow-query checks on reports; load test before go-live | Phase 13 |

## 3. Mandatory suites

### 3.1 Tenant isolation (blocking)
- Enumerate all Eloquent models that have `company_id`; assert each uses the company scope.
- For each tenant resource: user of company A cannot list, read, update, delete or download company B's record (expect 404).
- Branch-scoped user cannot see other branches' data.
- Composite FKs reject cross-company references (e.g. journal line → other company's account).
- Queued jobs and events keep company context.
- CEO/group access works only through the group-reporting context and is audited.
- Switcher cannot select an unauthorized company (request tampering test).

### 3.2 Authorization
- For each permission key: allowed in scope; denied out of scope; denied when module disabled; denied to other roles.
- No code path decides by role name (arch test).
- Permission changes take effect immediately; revoked sessions fail.

### 3.3 Authentication and sessions
Login, lockout/rate limit, password reset single-use and expiry, forced password change, 2FA enrol/verify/recovery, mandatory-2FA policy, no public registration route, session timeout and revocation, no account enumeration.

### 3.4 Accounting (Phase 02, blocking)
- Property tests: random balanced entries always post; unbalanced never post.
- Posted entry cannot be updated or deleted (app **and** DB trigger).
- Reversal produces exact mirror; double reversal rejected.
- Closed/locked period rejects posting.
- Transfers between internal accounts leave P&L unchanged.
- Inter-company transfers: both sides post or neither; consolidation eliminates to zero.
- Money arithmetic: no floats; rounding allocation sums exactly.
- Concurrency: parallel postings produce unique, gapless numbers.
- Trial balance equality after every test scenario.
- Government-fee and client-fund receipts never appear as revenue.
- Approval: BDT 3,000 default, policy precedence, daily aggregate limit, split-flag detection, separation of request/approval/payment/posting.

### 3.5 Audit
Audit rows are created for every sensitive action; cannot be updated/deleted; hash chain verifies; secrets redacted.

### 3.6 Files
Authorized download only; foreign-company file → 404; disallowed type rejected; stored outside web root; access logged.

### 3.7 Localization
All UI keys exist in `en` and `bn` (CI check); no hardcoded strings (lint rule); date/time/BDT formatting tests in Asia/Dhaka.

### 3.8 Migration/import (Phase 11)
Dry-run writes nothing; validation errors reported; duplicates detected; rollback of unposted batch restores state; opening balance reconciliation must match before authorization.

## 4. Environments and data
- CI: ephemeral DB of the production engine/version. Local: same.
- Staging: sample/anonymized data only; E2E smoke after each deploy.
- Production: no destructive tests; only read-only health checks.

## 5. Quality gates (CI)
Lint → static analysis → unit/feature/DB tests → arch + isolation suites → frontend tests → build → E2E smoke → audits. Merge to `main` requires all green and review. Coverage targets proposed: ≥ 90% for Accounting/Access/Identity logic, ≥ 70% overall (to be agreed); coverage is a guide, the mandatory suites above are the gate.

## 6. Reporting honesty
Test reports state which suites ran, on which environment, and which were skipped. Do not mark a feature Implemented in `IMPLEMENTATION_STATUS.md` until its tests ran green.
