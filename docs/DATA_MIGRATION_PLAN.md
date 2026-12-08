# Data Migration Plan

Status: requirements **Approved** (owner); design **Proposed**; implementation **Planned for Phase 11** (earlier phases only prepare staging tables and opening-balance concepts). No data has been received, inspected or imported.

## 1. Sources
Existing historical records live in Excel and Google Sheets. Supported inputs: `.xlsx`, `.csv` first; Google Sheets later via authorized integration (read-only scope, owner-approved, per-sheet consent) or by exporting to xlsx/csv.

## 2. Principles
1. Nothing is written to production financial tables without preview, validation, reconciliation and explicit written authorization.
2. Imports go to **staging tables** first; the live tables are touched only at the "commit" step.
3. Every import is a **batch** with an ID, source file hash, mapping version, company/branch assignment, actor, and full history.
4. Imports are repeatable and idempotent where possible (natural-key matching, duplicate detection).
5. Historical transaction dates are preserved (accounting date ≠ import date) and must fall into open or explicitly opened historical periods.

## 3. Workflow (Proposed)

| Step | What happens | Writes live data? |
|------|--------------|:----------------:|
| 1 Upload | File stored privately; hash recorded; no parsing side effects | No |
| 2 Select target | Choose company, branch, data type (students, clients, payments, expenses, opening balances, …) | No |
| 3 Map columns | Map sheet columns → system fields; save mapping templates per source; Bangla/English headers and number/date formats handled | No |
| 4 Parse + validate | Types, required fields, enums, dates (Dhaka), currency, amounts as exact decimals; row-level errors | No |
| 5 Duplicate detection | Match on configurable keys (phone, email, name+date, receipt no.) within the company; show suspected duplicates and chosen action (skip/merge/import) | No |
| 6 Preview | Counts, totals, sample rows, per-account sums, errors/warnings | No |
| 7 Dry-run | Executes the full import inside a transaction and rolls back; reports what would be created | No |
| 8 Reconcile | Opening balances and totals compared with source figures (e.g. sheet totals, last known cash balance); differences must be explained | No |
| 9 Authorize | Named authorized user (CEO / designated accountant) approves the batch with 2FA re-auth; approval recorded | No |
| 10 Commit | Writes in a DB transaction in chunks; financial rows become journal entries in the correct historical periods; batch marked committed | Yes |
| 11 Verify | Post-import reports compared with source; discrepancy report | — |
| 12 Rollback | Allowed for **unposted** batches (entities/draft rows created by the batch are removed by batch ID); **posted** journals are never deleted — corrected by reversal entries | — |

## 4. Data types and order (Proposed)
1. Reference data: categories, courses, services, payment methods.
2. People/entities: students, clients, instructors, employees.
3. Operational records: admissions, batches, projects, land files.
4. Receivable/payable documents: invoices, installments.
5. Payments and expenses.
6. Opening balances (cash, bank, MFS, receivables, payables, equity) as a single reviewed opening-balance journal per company.
Each company is migrated independently; cross-company mixes are rejected.

## 5. Opening balance reconciliation
- Choose a cut-over date per company.
- Opening balances are entered as a balanced opening journal (difference to opening equity, shown explicitly).
- Reconciliation report: system balance vs source balance per account; signed off before any later-period history is loaded.
- Historical detail before the cut-over may be loaded as non-posting reference records if full re-posting is not required (owner decision, U-19 to be added when data is seen).

## 6. Validation rules (examples)
Amounts positive decimals with ≤ 2 fraction digits for BDT; currency in supported list; dates not in the future and not before the company start; receipt numbers unique per company/series; installment totals ≤ course fee; government-fee amounts classified as client-held funds; branch must belong to company; negative balances flagged.

## 7. Error and audit outputs
Downloadable error report (row number, column, message in the user's language); import history screen (who, when, file hash, counts, status); audit log entries for upload, mapping change, dry-run, authorization, commit, rollback; files retained per retention policy.

## 8. Security
Uploads are private, size/type limited, scanned if scanner available; formulas and macros in spreadsheets are never executed (cells read as values; CSV injection neutralized on export); imports run under the importing user's company scope; Google Sheets credentials, if ever used, are kept out of source code and requested through the secure credential flow.

## 9. Testing
Dry-run writes nothing (test); rollback restores state (test); duplicate detection (test); reconciliation mismatch blocks authorization (test); posted-batch rollback refused (test). Rehearse every real import on staging with a copy of the file before production.

## 10. Inputs needed later (not now)
Sample (anonymized) sheets per company, current cash/bank balances at the cut-over date, list of outstanding dues, existing numbering (receipt/invoice) to continue, fiscal-year conventions, and the owner's decision on how far back history must be loaded.
