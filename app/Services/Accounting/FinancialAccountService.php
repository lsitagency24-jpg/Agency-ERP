<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\FinancialAccount;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Cash / bank / mobile-money accounts. Internal records only: no bank connection, no credentials, no stored balance. */
class FinancialAccountService
{
    public function __construct(private AuditLogger $audit) {}

    public function create(AccountingBook $book, array $d, ?User $actor): FinancialAccount
    {
        [$parentCode, $subtype] = config('accounting.financial_account_types.'.$d['type']) ?? throw new RuleViolation('invalid_type', 'Unknown financial account type.');
        $masked = $this->mask($d['masked_identifier'] ?? null);

        return DB::transaction(function () use ($book, $d, $actor, $parentCode, $subtype, $masked) {
            $branchId = null;
            if (! empty($d['branch'])) {
                $branchId = $book->company_id ? Branch::withoutGlobalScopes()->where('uuid', $d['branch'])->where('company_id', $book->company_id)->value('id') : null;
                if (! $branchId) {
                    throw new RuleViolation('invalid_branch', 'The branch does not belong to this company.', 422);
                }
            }
            if (! empty($d['responsible_user']) && ! User::query()->where('uuid', $d['responsible_user'])->exists()) {
                throw new RuleViolation('invalid_user', 'The responsible user was not found.', 422);
            }
            if (! empty($d['account'])) {
                $ledger = Account::query()->where('accounting_book_id', $book->id)->where('uuid', $d['account'])->lockForUpdate()->first();
                if (! $ledger || $ledger->account_class !== 'asset' || ! $ledger->allow_posting) {
                    throw new RuleViolation('invalid_ledger_account', 'Pick a posting asset account of this book.', 422);
                }
                if (FinancialAccount::query()->where('account_id', $ledger->id)->exists()) {
                    throw new RuleViolation('ledger_already_linked', 'That ledger account is already linked to a financial account.', 409);
                }
            } else {
                $ledger = $this->createLedgerAccount($book, $d['display_name'], $parentCode, $subtype, $actor);
            }
            $fa = FinancialAccount::query()->create([
                'accounting_book_id' => $book->id, 'company_id' => $book->company_id, 'branch_id' => $branchId, 'account_id' => $ledger->id, 'type' => $d['type'],
                'display_name' => $d['display_name'], 'provider' => $d['provider'] ?? null, 'masked_identifier' => $masked,
                'responsible_user_id' => ! empty($d['responsible_user']) ? User::query()->where('uuid', $d['responsible_user'])->value('id') : null,
                'currency' => $book->base_currency, 'status' => 'active', 'description' => $d['description'] ?? null, 'created_by' => $actor?->id,
            ]);
            $this->audit->record('accounting.financial_account.created', [
                'actor' => $actor?->id, 'company_id' => $book->company_id, 'branch_id' => $branchId, 'subject_type' => 'financial_account', 'subject_id' => $fa->uuid,
                'new' => ['book' => $book->code, 'type' => $fa->type, 'name' => $fa->display_name, 'ledger' => $ledger->code],
            ]);

            return $fa;
        });
    }

    public function update(FinancialAccount $fa, array $d, ?User $actor): FinancialAccount
    {
        $fa->fill(array_filter([
            'display_name' => $d['display_name'] ?? null, 'provider' => $d['provider'] ?? null, 'description' => $d['description'] ?? null,
            'masked_identifier' => array_key_exists('masked_identifier', $d) ? $this->mask($d['masked_identifier']) : null,
            'status' => $d['status'] ?? null,
        ], fn ($v) => $v !== null))->save();
        $book = AccountingBook::query()->findOrFail($fa->accounting_book_id);
        $this->audit->record('accounting.financial_account.updated', [
            'actor' => $actor?->id, 'company_id' => $book->company_id, 'subject_type' => 'financial_account', 'subject_id' => $fa->uuid,
            'new' => ['book' => $book->code, 'name' => $fa->display_name, 'status' => $fa->status],
        ]);

        return $fa;
    }

    /** Only the last few digits may be kept. Longer digit strings (account numbers, PIN-like values) are refused. */
    private function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (strlen(preg_replace('/\D/', '', $value)) > 6 || ! preg_match('/^[\d\sXx*\-•]{1,32}$/u', $value)) {
            throw new RuleViolation('unsafe_identifier', 'Store only the last 4–6 digits (for example ****1234). Never enter full account numbers, PINs or passwords.', 422);
        }

        return $value;
    }

    private function createLedgerAccount(AccountingBook $book, string $name, string $parentCode, string $subtype, ?User $actor): Account
    {
        $parent = Account::query()->where('accounting_book_id', $book->id)->where('code', $parentCode)->first();
        if (! $parent) {
            throw new RuleViolation('chart_not_initialized', 'Initialize the chart of accounts first.', 409);
        }
        // A posting parent (like Cash in Hand) cannot have children: put the new account beside it, under the group parent.
        $holder = $parent->allow_posting ? Account::query()->find($parent->parent_id) : $parent;
        $n = 1;
        do {
            $code = $parent->code.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            $n++;
        } while (Account::query()->where('accounting_book_id', $book->id)->where('code', $code)->exists() && $n < 100);

        return Account::query()->create([
            'accounting_book_id' => $book->id, 'parent_id' => $holder?->id, 'code' => $code, 'name' => $name, 'account_class' => 'asset', 'subtype' => $subtype,
            'normal_balance' => 'debit', 'allow_posting' => true, 'is_control' => false, 'is_system' => false, 'is_active' => true, 'created_by' => $actor?->id,
        ]);
    }
}
