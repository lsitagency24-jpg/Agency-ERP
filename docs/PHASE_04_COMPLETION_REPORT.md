# Phase 04 — Central Accounting & Double-Entry Financial Engine: Completion Report

Status: **built and tested in the sandbox (v0.4.0); NOT deployed.** Branch `phase-04-accounting`. Awaiting owner review.

## 1. Executive summary
Phase 04 adds the central double-entry accounting engine: books, chart of accounts, financial accounts, journals, opening balances, periods, ledger, trial balance, P&L, balance sheet, cash/bank summary, permissions, audit, an integrity command and 12 EN/BN pages. Built and tested in the sandbox (v0.4.0, branch `phase-04-accounting`). **NOT deployed.**

## 2. Scope delivered
Everything listed in the owner's LSIT-004 scope for the accounting engine. See sections below.

## 3. Out of scope / not started
Manager income and expense UI, expense approval workflow, invoices, fund-transfer workflow, daily closing, payroll, imports, CEO financial dashboard, Phase 05.

## 4. Pre-existing system review
Phases 01-03.2 are live. Phase 04 is additive: one migration, new services/controllers/routes/pages. Three older test assertions that said accounting was 'planned' were updated.

## 5. Accounting books
One book per company plus one group treasury book; branch is a dimension. Initialization needs the company's accounting module enabled. `legal_entity_status` stays `unconfirmed` until the owner decides (Unresolved).

## 6. Chart of accounts
Hierarchical, with templates: common, education, agency, driving, land. Summary vs posting accounts, control accounts, system accounts, archive/restore, circular-hierarchy guard.

## 7. Financial accounts
Cash in hand, office counter, petty cash, bank, bKash, Nagad, Rocket, other MFS. Each has its own ledger account. No stored balance. Only masked identifiers (<= 6 digits); full numbers/PINs/passwords are refused.

## 8. Journal engine
draft -> posted -> reversed / cancelled. Balanced (debits = credits > 0), >= 2 lines, postable accounts, open period. Gapless numbers `JE-{book}-{000001}` assigned at posting. Idempotent by key and by source.

## 9. Immutability and corrections
Posted entries cannot be changed (model guards, no PATCH/DELETE routes). Mistakes are fixed by a linked reversal entry with a reason.

## 10. Concurrency
Lock order entry -> accounts -> period -> sequence. MariaDB multi-process test: duplicate posts give 1 posted + replays; numbers unique and gapless; concurrent reversals give exactly one.

## 11. Opening balances
Draft -> awaiting verification -> posted with a separate authorize permission; no automatic balancing; book is `initialized` only if the clearing account is zero.

## 12. Financial periods
Fiscal year supplied by the user, monthly periods generated. Close (no drafts), lock (final), reopen (reason >= 10 chars, closed only).

## 13. Reports
General ledger with running balance across pages, trial balance, P&L (accrual), balance sheet with current earnings, account balances, cash and bank. Uninitialized/empty books are labelled, never shown as proof of zero.

## 14. Consolidation
Marked unavailable: no inter-company elimination exists, so no group totals are shown.

## 15. Permissions
18 `accounting.*` permissions. CEO all; Super Admin view/configure/draft only; Accountant view/draft/post/opening.manage/reports; managers and employees none. Manual posting to control accounts needs `control_post`.

## 16. Security and audit
Server-side authorization, 404 outside scope, throttled write routes, financial actions in the append-only hash-chained audit log. Limits: see Known issues.

## 17. Integration contract
`AccountingPoster` is the only way later modules post (source_module, source_id, idempotency_key required; `manual` refused).

## 18. Integrity command
`php artisan lsit:accounting-verify [--json]` (read-only, exit 1 on error). Clean after the browser run; tamper detection covered by a test.

## 19. API
35 routes under `/api/v1/accounting`; see `API_DOCUMENTATION.md`. Money is a decimal string; JSON numbers rejected.

## 20. Frontend
12 pages (overview, books, chart, cash/bank, journals list/form/detail, ledger, trial balance, opening balances, periods, reports) with loading, empty, validation, success and error states; FINANCE sidebar group; English and Bangla; exact BigInt money helpers.

## 21. Database
One additive migration with a working `down()`. Index names kept under MariaDB's 64-character limit. See `DATABASE_DESIGN.md`.

## 22. Tests executed
PHPUnit SQLite 141 (139 passed, 2 skipped); PHPUnit MariaDB 10.11 141 (139 passed, 2 skipped); MariaDB concurrency script passed; Vitest 15 passed; typecheck and build clean; browser check passed (desktop, 390 px, dark, Bangla); both verifiers clean.

## 23. Tests NOT executed
Anything on the live site or live data; real bank/MFS reconciliation; load tests; MFA; backup/restore drill; Firefox/Safari; screen-reader audit.

## 24. Screenshots
`docs/screenshots/phase04/` (desktop light, mobile, dark, Bangla). Taken on a throw-away database with test data; no credentials shown.

## 25. Deployment status
NOT deployed. Not pushed to `main` or `deploy`. The sandbox cannot reach the live site.

## 26. Deployment plan and rollback
Verified backup -> `lsit:post-deploy` (additive migrate, `lsit:setup`, verify) -> `lsit:accounting-verify` -> read-only look at pages. Rollback: restore the backup; the migration `down()` drops only Phase 04 tables.

## 27. Production data safety
No test journals may be posted on the live database. No `migrate:fresh`. Existing data untouched by design.

## 28. Known issues
K-38 to K-42: app-level immutability only; no foreign currency or consolidation; no MFA or verified backup; audit viewer not sensitivity-scoped; no branch picker on the journal form.

## 29. Decisions
A-P4-1 to A-P4-9 in `DECISION_LOG.md`. Unresolved: legal-entity status per company, inter-book transfer accounting, per-company fiscal-year dates.

## 30. Owner actions needed
Decide: deploy now or after backup/MFA; whether real financial entry waits for MFA and a verified backup; legal-entity status of each company; approve Phase 05 in writing when ready.

## 31. Next phase
Not started. Requires explicit written authorization.

