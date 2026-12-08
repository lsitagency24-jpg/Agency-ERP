<?php

namespace App\Services\Accounting;

use App\Models\Accounting\JournalEntry;
use Illuminate\Support\Facades\DB;

/** Read-only integrity checks over the ledger. Never repairs anything. */
class AccountingVerifier
{
    /** @return array<int,array{severity:string,check:string,detail:string,ids:array}> */
    public function run(): array
    {
        $f = [];
        $add = function (string $sev, string $check, string $detail, array $ids = []) use (&$f) {
            $f[] = ['severity' => $sev, 'check' => $check, 'detail' => $detail, 'ids' => array_slice($ids, 0, 20)];
        };

        $counted = "('".implode("','", JournalEntry::COUNTED)."')";

        $bad = DB::table('journal_entries as e')->leftJoin('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')->whereIn('e.status', JournalEntry::COUNTED)
            ->groupBy('e.id', 'e.number')->havingRaw('COALESCE(SUM(l.debit_minor),0) <> COALESCE(SUM(l.credit_minor),0)')->pluck('e.number', 'e.id')->all();
        if ($bad) {
            $add('error', 'posted_entry_balances', 'Posted entries whose debits differ from credits.', array_values($bad));
        }

        $few = DB::table('journal_entries as e')->leftJoin('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')->whereIn('e.status', JournalEntry::COUNTED)
            ->groupBy('e.id', 'e.number')->havingRaw('COUNT(l.id) < 2')->pluck('e.number', 'e.id')->all();
        if ($few) {
            $add('error', 'missing_lines', 'Posted entries with fewer than 2 lines.', array_values($few));
        }

        $cross = DB::table('journal_lines as l')->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where(fn ($q) => $q->whereColumn('a.accounting_book_id', '<>', 'l.accounting_book_id')->orWhereColumn('e.accounting_book_id', '<>', 'l.accounting_book_id'))->pluck('l.id')->all();
        if ($cross) {
            $add('error', 'book_mismatch', 'Lines whose account or entry belongs to a different accounting book.', $cross);
        }

        $branch = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->leftJoin('branches as b', 'b.id', '=', 'l.branch_id')
            ->whereNotNull('l.branch_id')->where(fn ($q) => $q->whereNull('b.id')->orWhereColumn('b.company_id', '<>', 'e.company_id'))->pluck('l.id')->all();
        if ($branch) {
            $add('error', 'branch_dimension', 'Lines with a branch that is missing or belongs to another company.', $branch);
        }

        $both = DB::table('journal_lines')->where(fn ($q) => $q->where(fn ($x) => $x->where('debit_minor', '>', 0)->where('credit_minor', '>', 0))->orWhere(fn ($x) => $x->where('debit_minor', 0)->where('credit_minor', 0)))->pluck('id')->all();
        if ($both) {
            $add('error', 'line_amounts', 'Lines with both or neither of debit and credit.', $both);
        }

        $dupSource = DB::table('journal_entries')->whereNotNull('source_id')->whereIn('status', JournalEntry::COUNTED)->where('source_module', '<>', 'manual')
            ->groupBy('accounting_book_id', 'source_module', 'source_id')->havingRaw('COUNT(*) > 1')->pluck('source_id')->all();
        if ($dupSource) {
            $add('error', 'duplicate_source', 'The same source record is posted more than once.', $dupSource);
        }

        $dupNumber = DB::table('journal_entries')->whereNotNull('number')->groupBy('accounting_book_id', 'number')->havingRaw('COUNT(*) > 1')->pluck('number')->all();
        if ($dupNumber) {
            $add('error', 'duplicate_number', 'Journal numbers used more than once.', $dupNumber);
        }

        $noNumber = DB::table('journal_entries')->whereIn('status', JournalEntry::COUNTED)->whereNull('number')->pluck('id')->all();
        if ($noNumber) {
            $add('error', 'missing_number', 'Posted entries without a journal number.', $noNumber);
        }

        $badRev = DB::table('journal_entries as r')->leftJoin('journal_entries as o', 'o.id', '=', 'r.reverses_entry_id')->whereNotNull('r.reverses_entry_id')
            ->where(fn ($q) => $q->whereNull('o.id')->orWhere('o.status', '<>', 'reversed')->orWhereColumn('o.reversed_by_entry_id', '<>', 'r.id')->orWhereColumn('o.accounting_book_id', '<>', 'r.accounting_book_id'))
            ->pluck('r.number')->all();
        if ($badRev) {
            $add('error', 'reversal_links', 'Reversal entries whose link to the original is inconsistent.', $badRev);
        }

        $noPeriod = DB::table('journal_entries as e')->leftJoin('financial_periods as p', 'p.id', '=', 'e.financial_period_id')->whereIn('e.status', JournalEntry::COUNTED)
            ->where(fn ($q) => $q->whereNull('p.id')->orWhereColumn('p.accounting_book_id', '<>', 'e.accounting_book_id')->orWhereColumn('e.entry_date', '<', 'p.starts_on')->orWhereColumn('e.entry_date', '>', 'p.ends_on'))->pluck('e.number')->all();
        if ($noPeriod) {
            $add('error', 'period_consistency', 'Posted entries outside their financial period.', $noPeriod);
        }

        $overlap = DB::table('financial_periods as a')->join('financial_periods as b', fn ($j) => $j->on('a.accounting_book_id', '=', 'b.accounting_book_id')->on('a.id', '<', 'b.id'))
            ->whereColumn('a.starts_on', '<=', 'b.ends_on')->whereColumn('a.ends_on', '>=', 'b.starts_on')->pluck('a.id')->all();
        if ($overlap) {
            $add('error', 'period_overlap', 'Overlapping financial periods.', $overlap);
        }

        $draftInClosed = DB::table('journal_entries as e')->join('financial_periods as p', fn ($j) => $j->on('p.accounting_book_id', '=', 'e.accounting_book_id'))
            ->where('e.status', 'draft')->whereColumn('e.entry_date', '>=', 'p.starts_on')->whereColumn('e.entry_date', '<=', 'p.ends_on')->whereIn('p.status', ['closed', 'locked'])->pluck('e.uuid')->all();
        if ($draftInClosed) {
            $add('warning', 'draft_in_closed_period', 'Draft entries dated inside a closed or locked period (they cannot be posted).', $draftInClosed);
        }

        $opening = DB::table('opening_balance_batches')->where('status', 'posted')->groupBy('accounting_book_id')->havingRaw('COUNT(*) > 1')->pluck('accounting_book_id')->all();
        if ($opening) {
            $add('error', 'duplicate_opening', 'More than one posted opening-balance batch for a book.', $opening);
        }

        $unlinked = DB::table('financial_accounts as f')->join('chart_of_accounts as a', 'a.id', '=', 'f.account_id')->whereColumn('a.accounting_book_id', '<>', 'f.accounting_book_id')->pluck('f.uuid')->all();
        if ($unlinked) {
            $add('error', 'financial_account_book', 'Financial accounts linked to a ledger account of another book.', $unlinked);
        }

        return $f;
    }
}
