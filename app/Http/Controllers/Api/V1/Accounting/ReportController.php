<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Accounting\Account;
use App\Services\Accounting\BookAccess;
use App\Services\Accounting\LedgerService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    use ResolvesBooks;

    public function __construct(private BookAccess $access, private LedgerService $ledger) {}

    public function ledger(Request $request): JsonResponse
    {
        $request->validate(['account' => ['required', 'string', 'size:26'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'reference' => ['nullable', 'string', 'max:100'], 'source' => ['nullable', 'string', 'max:40']]);
        $book = $this->book($request, 'accounting.ledger.view');
        $account = Account::query()->where('accounting_book_id', $book->id)->where('uuid', $request->query('account'))->first() ?? throw new RuleViolation('not_found', 'Account not found.', 404);
        $per = min(200, max(10, (int) $request->query('per_page', 50)));

        return response()->json(['data' => $this->ledger->accountLedger($book, $account, $request->query('from'), $request->query('to'), $this->branchId($book, $request->query('branch')),
            ['reference' => $request->query('reference'), 'source_module' => $request->query('source')], max(1, (int) $request->query('page', 1)), $per),
            'basis' => 'posted journal lines only (drafts excluded); reversed entries and their reversals both appear on their own dates']);
    }

    public function trialBalance(Request $request): JsonResponse
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d']]);
        $book = $this->book($request, 'accounting.trial_balance.view');

        return response()->json(['data' => $this->ledger->trialBalance($book, $request->query('from'), $request->query('to'), $this->branchId($book, $request->query('branch'))) + ['initialization_status' => $book->initialization_status]]);
    }

    public function profitLoss(Request $request): JsonResponse
    {
        $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $book = $this->book($request, 'accounting.statement.view');

        return response()->json(['data' => $this->ledger->profitLoss($book, $request->query('from'), $request->query('to'), $this->branchId($book, $request->query('branch'))) + ['initialization_status' => $book->initialization_status]]);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $request->validate(['as_of' => ['required', 'date_format:Y-m-d']]);
        $book = $this->book($request, 'accounting.statement.view');

        return response()->json(['data' => $this->ledger->balanceSheet($book, $request->query('as_of'), $this->branchId($book, $request->query('branch'))) + ['initialization_status' => $book->initialization_status]]);
    }

    public function accountBalances(Request $request): JsonResponse
    {
        $request->validate(['as_of' => ['required', 'date_format:Y-m-d']]);
        $book = $this->book($request, 'accounting.statement.view');
        $balances = $this->ledger->closingBalances($book, $request->query('as_of'), $this->branchId($book, $request->query('branch')));
        $accounts = Account::query()->where('accounting_book_id', $book->id)->whereIn('id', array_keys($balances))->orderBy('code')->get();

        return response()->json(['data' => ['as_of' => $request->query('as_of'), 'rows' => $accounts->map(fn ($a) => ['code' => $a->code, 'name' => $a->name, 'name_bn' => $a->name_bn, 'class' => $a->account_class, 'normal_balance' => $a->normal_balance, 'balance' => Money::format($balances[$a->id])])->values(),
            'has_postings' => $accounts->isNotEmpty(), 'initialization_status' => $book->initialization_status]]);
    }

    public function cashBank(Request $request): JsonResponse
    {
        $request->validate(['as_of' => ['required', 'date_format:Y-m-d']]);
        $book = $this->book($request, 'accounting.cashbank.view');

        return response()->json(['data' => $this->ledger->cashAndBank($book, $request->query('as_of'), $this->branchId($book, $request->query('branch'))) + ['initialization_status' => $book->initialization_status]]);
    }
}
