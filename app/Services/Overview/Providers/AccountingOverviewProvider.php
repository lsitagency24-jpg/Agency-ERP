<?php

namespace App\Services\Overview\Providers;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\FinancialPeriod;
use App\Models\Company;
use App\Services\Accounting\BookAccess;
use App\Services\Accounting\LedgerService;
use App\Services\Overview\OverviewFilters;
use App\Services\Overview\OverviewProvider;
use App\Support\Money;

/** The only authoritative financial source: posted journal lines of the Phase 04 books. */
class AccountingOverviewProvider implements OverviewProvider
{
    public const SUBTYPES = [
        'receivables' => ['receivable'],
        'payables' => ['payable', 'salary_payable', 'rent_payable'],
        'customer_advances' => ['customer_advance', 'unearned_revenue'],
        'govt_fees' => ['government_fees'],
        'client_funds' => ['client_funds'],
    ];
    private const CASH = ['cash_in_hand', 'office_cash_counter', 'petty_cash'];
    private const MFS = ['bkash', 'nagad', 'rocket', 'other_mfs'];

    public function __construct(private BookAccess $access, private LedgerService $ledger) {}

    public function key(): string
    {
        return 'accounting';
    }

    public function requiredModule(): ?string
    {
        return 'accounting';
    }

    public function definitions(): array
    {
        return [
            'revenue' => ['period', 'Earned operating revenue from posted journals (accrual). Not cash received, not customer advances, not owner investment.'],
            'other_income' => ['period', 'Other income accounts from posted journals.'],
            'expenses' => ['period', 'Direct costs + operating expenses + other expenses from posted journals.'],
            'net_profit' => ['period', 'Revenue + other income - expenses.'],
            'receivables' => ['balance', 'Balance of receivable accounts as of the end date.'],
            'payables' => ['balance', 'Balance of payable, salary payable and rent payable accounts as of the end date.'],
            'cash' => ['balance', 'Cash-in-hand, office counter and petty cash accounts as of the end date.'],
            'bank' => ['balance', 'Bank accounts as of the end date.'],
            'mfs' => ['balance', 'Mobile banking accounts as of the end date.'],
            'customer_advances' => ['balance', 'Customer advances and unearned revenue (liabilities, not revenue).'],
            'govt_fees' => ['balance', 'Government fees payable (held for authorities, not revenue).'],
            'client_funds' => ['balance', 'Client funds held (not revenue).'],
            'cash_collection' => ['period', 'Actual collections. Needs the income and payments module; not derivable from the ledger alone.'],
        ];
    }

    public function availability(Company $company): string
    {
        $book = AccountingBook::query()->where('company_id', $company->id)->first();

        return ! $book || $book->initialization_status === 'not_configured' ? 'not_configured' : ($book->initialization_status === 'initialized' ? 'available' : 'partially_available');
    }

    public function bookFor(Company $company): ?AccountingBook
    {
        return AccountingBook::query()->where('company_id', $company->id)->first();
    }

    /**
     * Financial amounts (integer minor units) of one book. Returns availability, a reason, and either null amounts
     * or the real figures. $branchId filters one branch dimension of a company book.
     */
    public function amounts(?AccountingBook $book, OverviewFilters $f, ?int $branchId = null, bool $withCash = true): array
    {
        if (! $book) {
            return ['availability' => 'not_configured', 'reason' => 'no_book', 'amounts' => null];
        }
        if (! $this->access->allows($book, 'accounting.statement.view')) {
            return ['availability' => 'restricted', 'reason' => 'permission', 'amounts' => null, 'book' => $book->uuid];
        }
        if ($book->initialization_status === 'not_configured') {
            return ['availability' => 'not_configured', 'reason' => 'book_not_initialized', 'amounts' => null, 'book' => $book->uuid];
        }
        $pl = $this->ledger->profitLoss($book, $f->from ?? '0001-01-01', $f->to, $branchId);
        $t = $pl['totals'];
        $m = fn (string $k) => Money::parseSigned($t[$k]);
        $expenses = $m('direct_cost') + $m('operating_expense') + $m('other_expense');
        $balances = $this->ledger->closingBalances($book, $f->to, $branchId);
        $accounts = Account::query()->where('accounting_book_id', $book->id)->get(['id', 'subtype']);
        $sumOf = function (array $subtypes) use ($accounts, $balances) {
            $n = 0;
            foreach ($accounts as $a) {
                if (in_array($a->subtype, $subtypes, true)) {
                    $n += $balances[$a->id] ?? 0;
                }
            }

            return $n;
        };
        $amounts = [
            'revenue' => $m('revenue'), 'other_income' => $m('other_income'), 'expenses' => $expenses, 'net_profit' => $m('revenue') + $m('other_income') - $expenses,
            'receivables' => $sumOf(self::SUBTYPES['receivables']), 'payables' => $sumOf(self::SUBTYPES['payables']),
            'customer_advances' => $sumOf(self::SUBTYPES['customer_advances']), 'govt_fees' => $sumOf(self::SUBTYPES['govt_fees']), 'client_funds' => $sumOf(self::SUBTYPES['client_funds']),
        ];
        if ($withCash && $this->access->allows($book, 'accounting.cashbank.view')) {
            // Straight from the ledger by account subtype, so opening balances held directly in 1110/1120/1130 count too.
            $g = ['cash' => $sumOf(['cash']), 'bank' => $sumOf(['bank']), 'mfs' => $sumOf(['mfs']), 'other' => $sumOf(['other_financial'])];
            $amounts += $g + ['cash_total' => array_sum($g)];
        }

        return [
            'availability' => $book->initialization_status === 'initialized' ? ($pl['has_postings'] || ($amounts['cash_total'] ?? 0) !== 0 ? 'available' : 'no_records') : 'partially_available',
            'reason' => $book->initialization_status === 'initialized' ? null : 'opening_balances_not_confirmed',
            'amounts' => $amounts, 'book' => $book->uuid, 'initialization_status' => $book->initialization_status,
        ];
    }

    /** Alerts that really exist today (accounting only). */
    public function alerts(AccountingBook $book, OverviewFilters $f): array
    {
        $out = [];
        if ($this->access->allows($book, 'accounting.journal.view')) {
            $drafts = \App\Models\Accounting\JournalEntry::query()->where('accounting_book_id', $book->id)->where('status', 'draft')->count();
            if ($drafts > 0) {
                $out[] = ['key' => 'draft_journals', 'count' => $drafts, 'severity' => 'info', 'book' => $book->uuid, 'to' => '/accounting/journals'];
            }
        }
        if ($book->initialization_status === 'initialized' && $this->access->allows($book, 'accounting.chart.view')) {
            $open = FinancialPeriod::query()->where('accounting_book_id', $book->id)->where('status', 'open')
                ->where('starts_on', '<=', $f->today)->where('ends_on', '>=', $f->today)->exists();
            if (! $open) {
                $out[] = ['key' => 'no_open_period', 'count' => 1, 'severity' => 'warning', 'book' => $book->uuid, 'to' => '/accounting/periods'];
            }
        }

        return $out;
    }
}
