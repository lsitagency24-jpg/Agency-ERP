# Accounting Rules

Status: rules marked "Approved" come directly from the owner's requirements. Mechanisms are **Proposed**. Nothing is implemented (Phase 02).

## 1. Money representation (Approved)
- Amounts are stored as integer minor units (BDT: 1 taka = 100 paisa) with an ISO currency code. Alternative exact DECIMAL only if approved.
- No floating point anywhere in financial calculation, storage, or JSON transport (amounts travel as strings or integers).
- Rounding: banker's-neutral half-up at defined points only (line allocation, FX conversion); rounding remainder is assigned to a documented line so entries still balance.
- Default currency BDT. Other currencies supported per transaction with a stored FX rate.

## 2. Double entry (Approved)
- Every posted journal entry has debits = credits, in transaction currency and in the company's functional currency.
- A journal line has either a debit or a credit, never both, never negative.
- Entries have ≥ 2 lines and belong to exactly one company.

## 3. Journal lifecycle (Proposed)
`draft → posted → reversed(by a new entry)`.
- Posting runs in one DB transaction: lock period row → validate period open → validate balance and accounts (postable, same company, active) → assign gapless number → write lines → write audit log.
- Posted entries are immutable: application checks plus database triggers deny UPDATE/DELETE.
- **Corrections (Approved):** authorized reversal entry (mirror lines, links both ways) and, if needed, a new adjusting entry. Reversal requires a reason and a permission; it is dated in an open period.
- Drafts may be edited/deleted by their author until posted.

## 4. Periods and locking (Approved)
- Period states: open → closed → locked. Closed can be reopened only by an authorized user with a logged reason; locked cannot be reopened (adjustments go into the next open period).
- Posting into closed/locked periods is rejected.
- Year-end closing entries are explicit, reviewable journal entries.

## 5. Chart of accounts (Proposed)
- Per company, with types: asset, liability, equity, revenue, expense; hierarchical; only leaf accounts postable.
- Seed templates per business type (education, agency, driving, land) that the accountant can edit; system accounts (cash, receivables, advances, client-held funds, inter-company, retained earnings) cannot be deleted.
- Accounts used in posted lines cannot be deleted, only deactivated.

## 6. Treasury accounts and reconciliation
- Cash, bank and mobile-financial-service accounts (bKash, Nagad, etc.) are treasury accounts, each backed by one ledger account.
- Daily cash reconciliation: expected balance (ledger) vs counted cash; difference recorded as a discrepancy record and, when approved, an adjusting entry to a discrepancy account. Never silently altered.
- Bank/MFS reconciliation against statements arrives in Phase 02+.

## 7. Revenue, collections and receivables (Approved separation)
Keep five things separate, each with its own data and report line:
1. **Invoiced revenue** (earned/billed): Dr Receivable, Cr Revenue.
2. **Collected payments:** Dr Cash/Bank/MFS, Cr Receivable.
3. **Advance payments** received before service/invoice: Dr Cash, Cr Customer advances (liability); applied against invoices later.
4. **Actual cash balances:** from treasury accounts only.
5. **Outstanding receivables:** open invoice balances (aging).
Profit = recognized revenue − expenses, never cash received.

## 8. Government fees and client-held funds (Approved)
- Amounts collected on behalf of government or a client (e.g. land registration/government fees, refundable deposits) are **liabilities** (client funds / government fee payable), not revenue.
- Only the company's own service charge becomes revenue. Passing the fee to the government clears the liability.
- Reports show them separately; they never inflate revenue or profit.

## 9. Funds and transfers (Approved)
- Funds: central **group fund**, **company funds**, **branch funds**. Proposed model: the group fund is a company record flagged `is_group_treasury`, with its own ledger; branch funds are treasury accounts tagged with the branch.
- **A transfer between internal accounts never creates revenue or expense.**
  - Same company (cash → bank, branch → branch): Dr destination treasury, Cr source treasury.
  - Between companies / to or from the group fund: mirrored entries in each company's books using inter-company due-to / due-from accounts (or equity contribution/distribution accounts when it is capital, as decided by policy), both created in one transaction, linked by `fund_transfers`.
- Transfers above policy limits need approval; both entries post or neither does.

## 10. Shared expense allocation (Approved)
- A shared expense (e.g. office rent for several companies) is paid by one entity, then allocated by a stored rule (fixed %, headcount, revenue, manual).
- Allocation produces expense in each company and an inter-company receivable/payable with the paying entity. Allocation basis and period are recorded and auditable.

## 11. Owner investments and withdrawals (Approved)
- Investment: Dr cash/bank, Cr owner capital (equity). Withdrawal: Dr owner drawings (equity), Cr cash/bank. Neither touches revenue or expense.

## 12. Fixed assets, budgets (Approved, details later)
- Fixed assets: cost, purchase date, useful life, method; depreciation journals generated and reviewable; disposal entries.
- Budgets: per company/branch/account/period; actual vs budget variance reports.

## 13. Expense workflow (Approved separation)
Four separate records: **request → approval → payment → posted journal.**
- Approval policy resolution: most specific rule wins (branch+role > role > branch > company > group default).
- Default: manager can approve up to **BDT 3,000** per expense; above that the CEO or authorized management must approve. Limits configurable by company, branch, role, policy; daily aggregate limit configurable.
- **Split detection:** flag when the same requester (or payee/category) submits multiple expenses within a configurable window whose total exceeds the limit while each is below it; flagged items require the higher approver.
- Attachments (receipt/voucher) stored privately; approval history immutable.
- An approved request is not an expense in the books until payment is recorded and posted (accrual option: post on approval as payable — to be decided, U-07).

## 14. Multi-currency (Approved)
- Each line stores transaction currency amount, rate, and functional-currency amount.
- Unrealized/realized FX differences go to explicit gain/loss accounts. Rates are dated and immutable once used.
- International clients (agency) can be invoiced and paid in foreign currencies.

## 15. Consolidation (Approved)
- Group reports aggregate company ledgers in the reporting currency.
- **Eliminate** inter-company transactions: due-to/due-from balances and matching revenue/expense pairs between group companies are removed from the consolidated totals; transfers and allocations net to zero.
- Consolidation runs only with the group-reporting permission and is audited. An unmatched inter-company item is shown as an exception, not silently dropped.

## 16. Required reports (Approved)
Profit & Loss, Balance Sheet, Cash Flow Statement, Trial Balance, General Ledger, daily cash reconciliation, receivables and payables aging, and consolidated versions. Every number traces to journal lines (drill-down).
Cash-flow method (direct vs indirect) — Unresolved (U-08).

## 17. Audit trail (Approved)
- Every create, post, reverse, approve, reject, close-period, reopen and transfer is recorded with actor, time, IP, old/new values and request ID in append-only audit logs.
- Document numbers (invoice, receipt, voucher, journal) are gapless per company and series.

## 18. Invariant checks (to be automated)
- Σ debits = Σ credits per entry, per company, per period.
- Trial balance total debits = total credits at all times.
- Treasury ledger balance = Σ posted lines of its account.
- No journal line references an account of another company.
- Consolidated inter-company balance after elimination = 0.

## Phase 04 — as implemented
- Books: one per company plus one group treasury book; branch is a dimension. A book needs the company's `accounting` module enabled.
- Money: integer minor units (paisa), BDT only; strings in the API; no floats anywhere (PHP `Money`, frontend BigInt).
- Journal lifecycle: draft -> posted -> reversed, or draft -> cancelled. Posting needs: balanced (debits = credits, > 0), >= 2 lines, postable and active accounts, an open period, no control-account manual posting without `control_post`. Posted entries cannot be edited or deleted; a reversal is a new entry with mirrored lines linked both ways.
- Numbers: `JE-{book}-{000001}`, gapless, assigned at posting. Idempotency by (book, key) and (book, source module, source id).
- Reports use posted + reversed entries only. Trial balance proves debits = credits, not correct classification. P&L is accrual basis. Balance sheet adds current (unclosed) earnings. Uninitialized or empty books are labelled, never shown as proof of zero.
- Cash/bank/MFS: each financial account has its own ledger account under 1110/1120/1130; balance = ledger. Only a masked identifier (last 4-6 digits) may be stored; full numbers, PINs, passwords are refused.
- Opening balances: draft -> awaiting verification -> posted (separate authorize permission); no auto-balancing line; clearing account (3900) must be zero for the book to become `initialized`.
- Periods: monthly periods per fiscal year; close needs no drafts; lock is final; reopen needs a reason (>= 10 chars) and applies to closed periods only.
- Integration contract for future modules: `AccountingPoster` requires `source_module`, `source_id`, `idempotency_key`; the `manual` source is refused. Internal transfers never create revenue or expense. Consolidation with elimination is NOT implemented.
- Integrity: `php artisan lsit:accounting-verify [--json]` (read-only; exit 1 on errors) checks balance, sequences, period membership, reversal links and orphan lines.
