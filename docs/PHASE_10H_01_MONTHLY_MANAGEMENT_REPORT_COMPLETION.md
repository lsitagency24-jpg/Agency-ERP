# LSIT-010H-01 Monthly Management Report: completion report

Status: implemented and tested in the sandbox. **Not deployed** until the owner types "live push".

## Screens and routes
- Manager: `/education/reports/monthly` (list, create, editor, submit, PDF, print). API `/api/v1/education/monthly-reports`.
- CEO: `/ceo/monthly-reports` (counts, branches, inbox, review, correct, approve, comment, notifications). API `/api/v1/ceo/monthly-reports`.
- CEO template builder: `/ceo/report-templates`. API `/api/v1/ceo/report-templates`.
- There is no PUT/DELETE for reports (405).

## PDF to system mapping
| # | Section of office.pdf | Source |
|---|---|---|
| 1 | Admission, visitors, leads | students admitted in month, `crm_visits`, `crm_leads`; departed customers manual |
| 2 | Customers by service | students per course category (new / existing) |
| 3 | Sales and cash | issued invoices, payments, cash-account balances |
| 4 | Expenses | active expense entries mapped by category keywords; "Other" = unmapped |
| 5 | Office equipment | manual |
| 6 | Staff attendance | staff list from employees, counts manual |
| 7 | New skills | manual |
| 8 | Total income, expense, profit | earned income and active expense entries; profit calculated |
| 9 | Problems | manual, 10 rows |
Last page: manager's declaration checklist (must be fully ticked to submit).

## Rules enforced on the server
Draft: responsible manager or assigned staff edit. Submit: responsible manager only, transactional, idempotent, snapshot with SHA-256, then locked. Corrections: CEO only, reason of 5+ letters, numbered revision, original untouched. One official report per branch and month. Branch and company isolation (404 outside scope). Notifications reuse `crm_notifications` with `mr_*` types.

## Tests (honest status)
- `MonthlyReportTest`: 19 tests, 18 passed, 1 skipped (env-gated sample PDF generator), 231 assertions: PASS.
- Full suite `php artisan test`: 339 tests, 336 passed, 3 skipped, run before the declaration checklist was added; PASS. After the checklist only `MonthlyReportTest` was re-run (PASS); the full suite has not been re-run since.
- `npm run typecheck`, `npm run build`: PASS.
- Playwright E2E on a throw-away SQLite DB (create, edit, save, add row, PDF, tick declarations, submit, lock, CEO inbox, correction with reason, original view, approve, template publish v2, mobile): PASS.
- MariaDB migration: NOT EXECUTED. Production backup tool: not verified.

## Known limits
Staff list is company-wide (no employee branch). Equipment, attendance, skills and departed customers are manual. Current cash includes company-wide cash accounts. PDFs are generated on demand from stored snapshots. Notifications are created at submit and when the CEO opens the notifications list (no cron). The report font has no tick glyph, so ticked lines print an X in a box.

## Company selector investigation
The Education pages use their own company picker (`lsit.edu.company`, only education-enabled companies); the header company/branch selector is a separate global filter. They are not linked by design; no change made. Not reproduced from the screenshot state.
