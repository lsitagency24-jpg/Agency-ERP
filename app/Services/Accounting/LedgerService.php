<?php

namespace App\Services\Accounting;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\JournalEntry;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the ledger. The only source of truth is posted (and reversed) journal lines; drafts and
 * cancelled entries never count. All sums are integer minor units; results are formatted from integers.
 */
class LedgerService
{
    private function base(AccountingBook $book, ?int $branchId = null)
    {
        $q = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.accounting_book_id', $book->id)->whereIn('e.status', JournalEntry::COUNTED);
        if ($branchId) {
            $q->where('l.branch_id', $branchId);
        }

        return $q;
    }

    /**
     * Per-account opening / period / closing totals.
     *
     * @return array<int,array<string,mixed>> keyed by account id
     */
    public function accountTotals(AccountingBook $book, ?string $from, string $to, ?int $branchId = null): array
    {
        $from ??= '0001-01-01';
        $rows = $this->base($book, $branchId)->where('e.entry_date', '<=', $to)->groupBy('l.account_id')
            ->selectRaw('l.account_id,
                SUM(CASE WHEN e.entry_date < ? THEN l.debit_minor ELSE 0 END) AS open_dr,
                SUM(CASE WHEN e.entry_date < ? THEN l.credit_minor ELSE 0 END) AS open_cr,
                SUM(CASE WHEN e.entry_date >= ? THEN l.debit_minor ELSE 0 END) AS per_dr,
                SUM(CASE WHEN e.entry_date >= ? THEN l.credit_minor ELSE 0 END) AS per_cr', [$from, $from, $from, $from])->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->account_id] = ['open_dr' => (int) $r->open_dr, 'open_cr' => (int) $r->open_cr, 'per_dr' => (int) $r->per_dr, 'per_cr' => (int) $r->per_cr];
        }

        return $out;
    }

    /** Net balance in the account's normal direction (negative = abnormal balance). */
    public static function natural(string $normal, int $debit, int $credit): int
    {
        return $normal === 'debit' ? $debit - $credit : $credit - $debit;
    }

    public function trialBalance(AccountingBook $book, ?string $from, string $to, ?int $branchId = null): array
    {
        $totals = $this->accountTotals($book, $from, $to, $branchId);
        $accounts = Account::query()->where('accounting_book_id', $book->id)->orderBy('code')->get();
        $rows = [];
        $sum = ['open_dr' => 0, 'open_cr' => 0, 'per_dr' => 0, 'per_cr' => 0, 'close_dr' => 0, 'close_cr' => 0];
        foreach ($accounts as $a) {
            $t = $totals[$a->id] ?? null;
            if (! $t) {
                continue; // accounts without postings are omitted from the report
            }
            $open = $t['open_dr'] - $t['open_cr'];
            $close = $open + $t['per_dr'] - $t['per_cr'];
            $row = [
                'account' => $a->uuid, 'code' => $a->code, 'name' => $a->name, 'name_bn' => $a->name_bn, 'class' => $a->account_class,
                'open_dr' => max($open, 0), 'open_cr' => max(-$open, 0), 'per_dr' => $t['per_dr'], 'per_cr' => $t['per_cr'],
                'close_dr' => max($close, 0), 'close_cr' => max(-$close, 0),
            ];
            foreach ($sum as $k => $_) {
                $sum[$k] += $row[$k];
            }
            $rows[] = $row;
        }
        $fmt = fn (array $r) => array_map(fn ($v) => is_int($v) ? Money::format($v) : $v, $r);
        $balanced = $sum['close_dr'] === $sum['close_cr'] && $sum['per_dr'] === $sum['per_cr'] && $sum['open_dr'] === $sum['open_cr'];

        return [
            'rows' => array_map($fmt, $rows), 'totals' => $fmt($sum),
            'balanced' => $balanced, 'branch_filtered' => $branchId !== null,
            // A branch is a dimension of its company's books: a single branch need not balance on its own.
            'balance_applies' => $branchId === null,
            'has_postings' => $rows !== [],
            'note' => 'A balanced trial balance shows that debits equal credits; it does not prove that every transaction was classified correctly.',
        ];
    }

    /** Ledger of one account with deterministic ordering and running balance that stays correct across pages. */
    public function accountLedger(AccountingBook $book, Account $account, ?string $from, ?string $to, ?int $branchId, array $filters, int $page, int $per): array
    {
        $from ??= '0001-01-01';
        $to ??= '9999-12-31';
        $sign = $account->normal_balance === 'debit' ? 1 : -1;
        $opening = $this->base($book, $branchId)->where('l.account_id', $account->id)->where('e.entry_date', '<', $from)
            ->selectRaw('COALESCE(SUM(l.debit_minor),0) AS dr, COALESCE(SUM(l.credit_minor),0) AS cr')->first();
        $openingBalance = $sign * ((int) $opening->dr - (int) $opening->cr);

        $win = '(ORDER BY e.entry_date, e.id, l.position, l.id ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW)';
        $inner = $this->base($book, $branchId)->where('l.account_id', $account->id)->whereBetween('e.entry_date', [$from, $to])
            ->selectRaw('l.id AS line_id, e.uuid AS journal, e.number, e.entry_date, e.reference, e.description AS entry_description, l.description AS line_description,
                e.source_module, e.posted_by, l.debit_minor, l.credit_minor,
                SUM(l.debit_minor) OVER '.$win.' AS run_dr, SUM(l.credit_minor) OVER '.$win.' AS run_cr');
        $outer = DB::query()->fromSub($inner, 't');
        if (! empty($filters['reference'])) {
            $outer->where('t.reference', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $filters['reference']).'%');
        }
        if (! empty($filters['source_module'])) {
            $outer->where('t.source_module', $filters['source_module']);
        }
        $total = (clone $outer)->count();
        $rows = $outer->orderBy('t.entry_date')->orderBy('t.line_id')->forPage($page, $per)->get();

        $periodTotals = $this->base($book, $branchId)->where('l.account_id', $account->id)->whereBetween('e.entry_date', [$from, $to])
            ->selectRaw('COALESCE(SUM(l.debit_minor),0) AS dr, COALESCE(SUM(l.credit_minor),0) AS cr')->first();
        $users = DB::table('users')->whereIn('id', $rows->pluck('posted_by')->filter()->unique()->all())->pluck('name', 'id');

        return [
            'account' => ['uuid' => $account->uuid, 'code' => $account->code, 'name' => $account->name, 'normal_balance' => $account->normal_balance],
            'opening_balance' => Money::format($openingBalance),
            'period_debit' => Money::format((int) $periodTotals->dr),
            'period_credit' => Money::format((int) $periodTotals->cr),
            'closing_balance' => Money::format($openingBalance + $sign * ((int) $periodTotals->dr - (int) $periodTotals->cr)),
            'rows' => $rows->map(fn ($r) => [
                'journal' => $r->journal, 'number' => $r->number, 'date' => substr((string) $r->entry_date, 0, 10), 'reference' => $r->reference,
                'description' => $r->line_description ?: $r->entry_description, 'debit' => Money::format((int) $r->debit_minor), 'credit' => Money::format((int) $r->credit_minor),
                'running_balance' => Money::format($openingBalance + $sign * ((int) $r->run_dr - (int) $r->run_cr)), 'source' => $r->source_module, 'posted_by' => $users[$r->posted_by] ?? null,
            ])->all(),
            'total' => $total, 'page' => $page, 'per_page' => $per,
        ];
    }

    /** Natural-direction closing balance per account id at a date. @return array<int,int> */
    public function closingBalances(AccountingBook $book, string $to, ?int $branchId = null): array
    {
        $accounts = Account::query()->where('accounting_book_id', $book->id)->pluck('normal_balance', 'id');
        $out = [];
        foreach ($this->accountTotals($book, null, $to, $branchId) as $id => $t) {
            $out[$id] = self::natural($accounts[$id] ?? 'debit', $t['open_dr'] + $t['per_dr'], $t['open_cr'] + $t['per_cr']);
        }

        return $out;
    }

    public function profitLoss(AccountingBook $book, string $from, string $to, ?int $branchId = null): array
    {
        $totals = $this->accountTotals($book, $from, $to, $branchId);
        $accounts = Account::query()->where('accounting_book_id', $book->id)->orderBy('code')->get();
        $sections = ['revenue' => [], 'direct_cost' => [], 'operating_expense' => [], 'other_income' => [], 'other_expense' => []];
        $sum = array_fill_keys(array_keys($sections), 0);
        foreach ($accounts as $a) {
            $t = $totals[$a->id] ?? null;
            if (! $t || ! in_array($a->account_class, ['revenue', 'direct_cost', 'operating_expense', 'other'], true)) {
                continue;
            }
            $amount = self::natural($a->normal_balance, $t['per_dr'], $t['per_cr']);
            if ($amount === 0) {
                continue;
            }
            $key = $a->account_class === 'other' ? ($a->normal_balance === 'credit' ? 'other_income' : 'other_expense') : $a->account_class;
            $sections[$key][] = ['code' => $a->code, 'name' => $a->name, 'name_bn' => $a->name_bn, 'amount' => Money::format($amount)];
            $sum[$key] += $amount;
        }
        $gross = $sum['revenue'] - $sum['direct_cost'];
        $net = $gross - $sum['operating_expense'] + $sum['other_income'] - $sum['other_expense'];

        return [
            'basis' => 'accrual (from posted journal entries; revenue is not cash received and expenses are not cash paid)',
            'from' => $from, 'to' => $to, 'sections' => $sections,
            'totals' => array_map([Money::class, 'format'], $sum + ['gross_profit' => $gross, 'net_profit' => $net]),
            'has_postings' => array_sum(array_map('count', $sections)) > 0,
        ];
    }

    public function balanceSheet(AccountingBook $book, string $asOf, ?int $branchId = null): array
    {
        $totals = $this->accountTotals($book, null, $asOf, $branchId);
        $accounts = Account::query()->where('accounting_book_id', $book->id)->orderBy('code')->get();
        $sections = ['asset' => [], 'liability' => [], 'equity' => []];
        $sum = ['asset' => 0, 'liability' => 0, 'equity' => 0];
        $earnings = 0;
        foreach ($accounts as $a) {
            $t = $totals[$a->id] ?? null;
            if (! $t) {
                continue;
            }
            $dr = $t['open_dr'] + $t['per_dr'];
            $cr = $t['open_cr'] + $t['per_cr'];
            if (isset($sections[$a->account_class])) {
                $amount = self::natural($a->normal_balance, $dr, $cr);
                if ($amount !== 0) {
                    $sections[$a->account_class][] = ['code' => $a->code, 'name' => $a->name, 'name_bn' => $a->name_bn, 'amount' => Money::format($amount)];
                }
                // Contra/abnormal balances reduce the class total in the class's own direction.
                $classNatural = $a->account_class === 'asset' ? $dr - $cr : $cr - $dr;
                $sum[$a->account_class] += $classNatural;
            } else {
                $earnings += $cr - $dr; // revenue/expense accounts: accumulated result not yet closed to retained earnings
            }
        }
        $equityTotal = $sum['equity'] + $earnings;

        return [
            'as_of' => $asOf, 'sections' => $sections,
            'current_earnings' => Money::format($earnings),
            'totals' => ['asset' => Money::format($sum['asset']), 'liability' => Money::format($sum['liability']), 'equity' => Money::format($sum['equity']), 'equity_with_earnings' => Money::format($equityTotal), 'liability_and_equity' => Money::format($sum['liability'] + $equityTotal)],
            'balanced' => $sum['asset'] === $sum['liability'] + $equityTotal,
            'has_postings' => $totals !== [],
            'note' => 'Current earnings are the accumulated result of revenue and expense accounts that have not been closed to retained earnings.',
        ];
    }

    /** Balances of the cash/bank/mobile financial accounts of a book. */
    public function cashAndBank(AccountingBook $book, string $asOf, ?int $branchId = null): array
    {
        $balances = $this->closingBalances($book, $asOf, $branchId);
        $rows = DB::table('financial_accounts as f')->join('chart_of_accounts as a', 'a.id', '=', 'f.account_id')
            ->where('f.accounting_book_id', $book->id)->orderBy('f.type')->orderBy('f.display_name')
            ->get(['f.uuid', 'f.display_name', 'f.type', 'f.provider', 'f.masked_identifier', 'f.status', 'a.id as account_id', 'a.code', 'f.branch_id']);
        $total = 0;
        $out = [];
        foreach ($rows as $r) {
            $bal = $balances[$r->account_id] ?? 0;
            $total += $bal;
            $out[] = ['uuid' => $r->uuid, 'name' => $r->display_name, 'type' => $r->type, 'provider' => $r->provider, 'masked_identifier' => $r->masked_identifier, 'status' => $r->status, 'ledger_code' => $r->code, 'balance' => Money::format($bal)];
        }

        return ['as_of' => $asOf, 'accounts' => $out, 'total' => Money::format($total)];
    }
}
