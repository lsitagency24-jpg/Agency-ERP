# Phase 05 Completion Report — Smart Income, Expense & Transaction Management (v0.5.0)

Status: built and tested in the sandbox on branch `phase-05-simple-finance`. **Not deployed.** Awaiting owner review and an explicit "live push".

## 1. Scope decision
Built on the live Simple Accounts tables (`simple_entries`, `simple_payments`), by owner decision A-P5-1. The Phase 04 double-entry ledger and journal posting are not used, so there is one set of figures.

## 2. What was built
1. Dynamic income and expense categories with one level of subcategories, English and Bangla names, archive instead of delete, duplicate/cycle/depth checks. Name snapshot kept on each entry.
2. Per-company editable starter categories and a "Cash in Hand" account, seeded only when a company has none (`lsit:setup`).
3. Payment accounts: cash, office cash, petty cash, bank, bKash, Nagad, Rocket, other; balance = opening + received − active expenses.
4. Pages: `/finance/income`, `/finance/expenses`, `/finance/transactions`, `/finance/categories/{income|expense}`, `/finance/accounts`, `/finance/recurring`, `/finance/reports`, `/finance/document/:id`.
5. Transactions list with server-side filters, search, sorting, pagination, detail dialog with status history and attachments.
6. Receipt / voucher page (print). Drafts and non-recorded entries show a banner "not proof of payment".
7. Private attachments (≤5 MB, ≤5 per entry, mime and magic-byte checks, authenticated download, `nosniff`).
8. Recurring expense templates; generation creates **draft** expenses only, with a unique period index and up to 12 catch-up periods.
9. Correction and reversal with a reason of 5+ characters; originals are never edited.
10. Reports by category, branch, manager, account, company.
11. Manager finance panel on `/accounts`; CEO overview shows pending requests and held funds.
12. Expense approval gate, split detection, idempotency keys, per-company numbering (`INC-yy-000001`, `EXP-yy-000001`), audit logging.

## 3. Approval gate
Limit from settings (global default BDT 3,000, overridable per company, branch, manager). Over the limit becomes `pending_approval`; exactly at the limit is recorded. Same creator, company, category and day with a total above the limit sets a split flag. Approve and reject need `simple.entry.approve` (CEO, super admin). A correction that would need approval is refused. A policy snapshot is stored with the entry.

## 4. Accounting definitions
Earned income is only `nature=earned`. Government fees, deposits and advances are "held funds", reported separately and never counted as revenue. Reports show net cash movement and say it is not profit; no category profit is calculated.

## 5. Permissions
New: `simple.category.manage`, `simple.account.manage`, `simple.entry.approve`, `simple.recurring.manage`. Server-enforced; company and branch scope applied to every query; cross-scope answers 404.

## 6. Database
Additive migration `2026_12_15_000001` (see `DATABASE_DESIGN.md`). No existing migration edited. Money stays in integer minor units; the API uses decimal strings.

## 7. Tests (run in this sandbox)
- PHPUnit: 192 tests, 190 passed, 2 skipped, 0 failed (24 new in `FinanceTest.php`).
- Vitest: 15/15. `tsc`: clean. `npm run build`: OK.
- Browser checks (Playwright, throwaway database): `finance-check.cjs` ALL PASSED (sidebar, scenarios A–D, CEO integration, drafts, accounts, reports, Bangla labels, no overflow at 1024/768/390, no console errors); `phase04a-check.cjs` ALL PASSED.
- `simple-accounts-check.cjs` was retired because its free-text entry form no longer exists; `finance-check.cjs` covers those flows.
- Screenshots: `docs/screenshots/phase05/`.

## 8. Honest limits — not done or not verified
- Not on the double-entry ledger: no journals, no accounting periods, no category-to-chart-of-accounts mapping.
- No PDF export (browser print only). No automatic scheduler for recurring templates (generation is a button/action).
- Numbering and idempotency concurrency was not tested on MariaDB in this run (SQLite tests only; `lockForUpdate` is used).
- MFA, a verified backup and a restore test are not in place. **This phase must not be declared ready for real financial posting.**
- Not deployed. Live deploy needs the owner's "live push"; post-deploy runs the migration and `lsit:setup` (seeds categories, accounts, permissions). Take a database backup first.

## 9. Not started
Phase 06 and later. No further phase is started without written authorization.
