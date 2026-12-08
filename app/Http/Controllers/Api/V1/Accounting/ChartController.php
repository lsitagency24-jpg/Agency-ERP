<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Accounting\Account;
use App\Models\Accounting\FinancialAccount;
use App\Services\Accounting\BookAccess;
use App\Services\Accounting\ChartService;
use App\Services\Accounting\FinancialAccountService;
use App\Services\Accounting\LedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChartController extends Controller
{
    use ResolvesBooks;

    public function __construct(private BookAccess $access, private ChartService $chart, private FinancialAccountService $financial, private LedgerService $ledger) {}

    public function accounts(Request $request): JsonResponse
    {
        $request->validate(['class' => ['nullable', Rule::in(config('accounting.classes'))], 'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in(['active', 'archived', 'all'])]]);
        $book = $this->book($request, 'accounting.chart.view');
        $q = Account::query()->where('accounting_book_id', $book->id)->with('parent:id,uuid')->orderBy('code');
        if ($request->query('class')) {
            $q->where('account_class', $request->query('class'));
        }
        if ($request->query('status', 'active') !== 'all') {
            $q->where('is_active', $request->query('status', 'active') === 'active');
        }
        if (($term = trim((string) $request->query('q'))) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
            $q->where(fn ($w) => $w->where('code', 'like', $like)->orWhere('name', 'like', $like)->orWhere('name_bn', 'like', $like));
        }
        $balances = $this->access->allows($book, 'accounting.ledger.view') ? $this->ledger->closingBalances($book, '9999-12-31') : null;

        return response()->json(['data' => $q->get()->map(fn (Account $a) => $this->presentAccount($a) + ($balances !== null ? ['balance' => \App\Support\Money::format($balances[$a->id] ?? 0)] : []))->values(), 'book' => $this->present($book->load('company'))]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.chart.manage');
        $d = $request->validate([
            'code' => ['required', 'regex:/^\d{4,8}$/'], 'name' => ['required', 'string', 'max:150'], 'name_bn' => ['nullable', 'string', 'max:150'],
            'account_class' => ['required', Rule::in(config('accounting.classes'))], 'subtype' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'normal_balance' => ['nullable', Rule::in(['debit', 'credit'])], 'parent' => ['nullable', 'string', 'size:26'], 'allow_posting' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->presentAccount($this->chart->create($book, $d, $request->user())->load('parent:id,uuid'))], 201);
    }

    public function updateAccount(Request $request, string $uuid): JsonResponse
    {
        $account = $this->account($uuid, 'accounting.chart.manage');
        $d = $request->validate([
            'code' => ['sometimes', 'regex:/^\d{4,8}$/'], 'name' => ['sometimes', 'string', 'max:150'], 'name_bn' => ['nullable', 'string', 'max:150'],
            'account_class' => ['sometimes', Rule::in(config('accounting.classes'))], 'subtype' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'normal_balance' => ['sometimes', Rule::in(['debit', 'credit'])], 'parent' => ['nullable', 'string', 'size:26'], 'allow_posting' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->presentAccount($this->chart->update($account, $d, $request->user())->load('parent:id,uuid'))]);
    }

    public function archiveAccount(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->presentAccount($this->chart->setActive($this->account($uuid, 'accounting.chart.manage'), false, $request->user()))]);
    }

    public function restoreAccount(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->presentAccount($this->chart->setActive($this->account($uuid, 'accounting.chart.manage'), true, $request->user()))]);
    }

    public function financialAccounts(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.cashbank.view');
        $balances = $this->ledger->closingBalances($book, '9999-12-31');
        $rows = FinancialAccount::query()->where('accounting_book_id', $book->id)->with('ledgerAccount:id,uuid,code,name')->orderBy('type')->orderBy('display_name')->get();
        $branches = \App\Models\Branch::withoutGlobalScopes()->whereIn('id', $rows->pluck('branch_id')->filter())->pluck('name', 'id');

        return response()->json(['data' => $rows->map(fn ($f) => [
            'uuid' => $f->uuid, 'type' => $f->type, 'display_name' => $f->display_name, 'provider' => $f->provider, 'masked_identifier' => $f->masked_identifier, 'status' => $f->status,
            'currency' => $f->currency, 'description' => $f->description, 'branch' => $f->branch_id ? ($branches[$f->branch_id] ?? null) : null,
            'ledger_account' => ['uuid' => $f->ledgerAccount->uuid, 'code' => $f->ledgerAccount->code, 'name' => $f->ledgerAccount->name],
            'balance' => \App\Support\Money::format($balances[$f->account_id] ?? 0),
        ])->values(), 'book' => $this->present($book->load('company'))]);
    }

    public function storeFinancialAccount(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.financial_account.manage');
        $d = $request->validate([
            'type' => ['required', Rule::in(\App\Models\Accounting\FinancialAccount::TYPES)], 'display_name' => ['required', 'string', 'max:150'], 'provider' => ['nullable', 'string', 'max:100'],
            'masked_identifier' => ['nullable', 'string', 'max:32'], 'branch' => ['nullable', 'string', 'size:26'], 'responsible_user' => ['nullable', 'string', 'size:26'],
            'account' => ['nullable', 'string', 'size:26'], 'description' => ['nullable', 'string', 'max:500'],
        ]);
        $fa = $this->financial->create($book, $d, $request->user());

        return response()->json(['data' => ['uuid' => $fa->uuid, 'display_name' => $fa->display_name, 'type' => $fa->type]], 201);
    }

    public function updateFinancialAccount(Request $request, string $uuid): JsonResponse
    {
        $fa = FinancialAccount::query()->where('uuid', $uuid)->first();
        $book = $fa ? $this->access->guard($fa->book, 'accounting.financial_account.manage') : throw new RuleViolation('not_found', 'Not found.', 404);
        $d = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:150'], 'provider' => ['nullable', 'string', 'max:100'], 'masked_identifier' => ['nullable', 'string', 'max:32'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])], 'description' => ['nullable', 'string', 'max:500'],
        ]);
        $this->financial->update($fa, $d, $request->user());

        return response()->json(['data' => ['uuid' => $fa->uuid, 'display_name' => $fa->display_name, 'status' => $fa->status]]);
    }

    private function account(string $uuid, string $permission): Account
    {
        $a = Account::query()->where('uuid', $uuid)->with('book')->first();
        if (! $a) {
            throw new RuleViolation('not_found', 'Account not found.', 404);
        }
        $this->access->guard($a->book, $permission);

        return $a;
    }

    private function presentAccount(Account $a): array
    {
        return [
            'uuid' => $a->uuid, 'code' => $a->code, 'name' => $a->name, 'name_bn' => $a->name_bn, 'account_class' => $a->account_class, 'subtype' => $a->subtype,
            'normal_balance' => $a->normal_balance, 'allow_posting' => $a->allow_posting, 'is_control' => $a->is_control, 'is_system' => $a->is_system,
            'is_active' => $a->is_active, 'description' => $a->description, 'parent' => $a->parent?->uuid,
        ];
    }
}
