<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Chart-of-accounts rules: unique codes, class ranges, acyclic same-class hierarchy, protected system accounts. */
class ChartService
{
    public function __construct(private AuditLogger $audit, private LedgerService $ledger) {}

    public function create(AccountingBook $book, array $d, ?User $actor): Account
    {
        return DB::transaction(function () use ($book, $d, $actor) {
            $this->assertCodeInRange($d['code'], $d['account_class']);
            if (Account::query()->where('accounting_book_id', $book->id)->where('code', $d['code'])->exists()) {
                throw new RuleViolation('duplicate_code', 'This account code is already used in this book.', 409);
            }
            $parent = $this->parent($book, $d['parent'] ?? null);
            if ($parent) {
                $this->assertParentOk($parent, $d['account_class']);
            }
            $account = Account::query()->create([
                'accounting_book_id' => $book->id, 'parent_id' => $parent?->id, 'code' => $d['code'], 'name' => $d['name'], 'name_bn' => $d['name_bn'] ?? null,
                'account_class' => $d['account_class'], 'subtype' => $d['subtype'] ?? null,
                'normal_balance' => $d['normal_balance'] ?? config('accounting.default_normal.'.$d['account_class']),
                'allow_posting' => $d['allow_posting'] ?? true, 'is_control' => false, 'is_system' => false, 'description' => $d['description'] ?? null,
                'is_active' => true, 'created_by' => $actor?->id,
            ]);
            $this->audit->record('accounting.account.created', $this->ctx($book, $account, $actor, ['code' => $account->code, 'name' => $account->name, 'class' => $account->account_class]));

            return $account;
        });
    }

    public function update(Account $account, array $d, ?User $actor): Account
    {
        return DB::transaction(function () use ($account, $d, $actor) {
            $a = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $book = AccountingBook::query()->findOrFail($a->accounting_book_id);
            $used = $a->hasPostings();
            $structural = ['code', 'account_class', 'normal_balance', 'subtype', 'allow_posting', 'is_control'];
            $changed = [];
            foreach ($structural as $k) {
                if (array_key_exists($k, $d) && $d[$k] != $a->{$k}) {
                    $changed[] = $k;
                }
            }
            if ($a->is_system && $changed) {
                throw new RuleViolation('system_account', 'This is a system account. Only its names and description can be edited.', 409);
            }
            if ($used && array_intersect($changed, ['account_class', 'normal_balance', 'allow_posting', 'code'])) {
                throw new RuleViolation('account_in_use', 'This account already has postings, so its class, balance direction, code and posting flag can no longer change.', 409);
            }
            $class = $d['account_class'] ?? $a->account_class;
            $code = $d['code'] ?? $a->code;
            $this->assertCodeInRange($code, $class);
            if ($code !== $a->code && Account::query()->where('accounting_book_id', $book->id)->where('code', $code)->exists()) {
                throw new RuleViolation('duplicate_code', 'This account code is already used in this book.', 409);
            }
            if (array_key_exists('allow_posting', $d) && ! $d['allow_posting'] && $used) {
                throw new RuleViolation('account_in_use', 'An account with postings cannot become a summary account.', 409);
            }
            if (array_key_exists('parent', $d)) {
                $parent = $this->parent($book, $d['parent']);
                if ($parent) {
                    $this->assertParentOk($parent, $class);
                    $cursor = $parent;
                    while ($cursor) { // refuse circular hierarchies
                        if ($cursor->id === $a->id) {
                            throw new RuleViolation('circular_hierarchy', 'An account cannot be placed under itself or one of its own children.', 422);
                        }
                        $cursor = $cursor->parent_id ? Account::query()->find($cursor->parent_id) : null;
                    }
                }
                $d['parent_id'] = $parent?->id;
            }
            $before = $a->only(['code', 'name', 'name_bn', 'account_class', 'subtype', 'normal_balance', 'allow_posting', 'parent_id', 'description']);
            $a->fill(array_intersect_key($d, array_flip(['code', 'name', 'name_bn', 'account_class', 'subtype', 'normal_balance', 'allow_posting', 'description', 'parent_id'])))->save();
            $this->audit->record('accounting.account.updated', $this->ctx($book, $a, $actor, ['after' => $a->only(array_keys($before))], $before));

            return $a;
        });
    }

    public function setActive(Account $account, bool $active, ?User $actor): Account
    {
        return DB::transaction(function () use ($account, $active, $actor) {
            $a = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $book = AccountingBook::query()->findOrFail($a->accounting_book_id);
            if (! $active) {
                if ($a->is_system) {
                    throw new RuleViolation('system_account', 'System accounts cannot be archived.', 409);
                }
                if (Account::query()->where('parent_id', $a->id)->where('is_active', true)->exists()) {
                    throw new RuleViolation('has_active_children', 'Archive or move the child accounts first.', 409);
                }
                $balance = $this->ledger->closingBalances($book, '9999-12-31')[$a->id] ?? 0;
                if ($balance !== 0) {
                    throw new RuleViolation('non_zero_balance', 'An account with a balance cannot be archived. Clear the balance first.', 409);
                }
            } elseif ($a->parent_id && ! Account::query()->whereKey($a->parent_id)->value('is_active')) {
                throw new RuleViolation('parent_archived', 'Restore the parent account first.', 409);
            }
            $a->forceFill(['is_active' => $active])->save();
            $this->audit->record($active ? 'accounting.account.restored' : 'accounting.account.archived', $this->ctx($book, $a, $actor, ['code' => $a->code]));

            return $a;
        });
    }

    private function parent(AccountingBook $book, ?string $uuid): ?Account
    {
        if (! $uuid) {
            return null;
        }
        $p = Account::query()->where('accounting_book_id', $book->id)->where('uuid', $uuid)->first();
        if (! $p) {
            throw new RuleViolation('invalid_parent', 'The parent account does not belong to this book.', 422);
        }

        return $p;
    }

    private function assertParentOk(Account $parent, string $class): void
    {
        if ($parent->account_class !== $class) {
            throw new RuleViolation('parent_class_mismatch', 'A child account must have the same class as its parent.', 422);
        }
        if ($parent->allow_posting) {
            throw new RuleViolation('parent_not_summary', 'Only a summary (non-posting) account can have child accounts.', 422);
        }
    }

    private function assertCodeInRange(string $code, string $class): void
    {
        [$lo, $hi] = config('accounting.ranges.'.$class) ?? [0, 0];
        $prefix = (int) substr($code, 0, 4);
        if (! preg_match('/^\d{4,8}$/', $code) || $prefix < $lo || $prefix > $hi) {
            throw new RuleViolation('code_out_of_range', "Account codes for $class accounts must be 4–8 digits starting between $lo and $hi.", 422);
        }
    }

    private function ctx(AccountingBook $book, Account $a, ?User $actor, array $new, ?array $old = null): array
    {
        return ['actor' => $actor?->id, 'company_id' => $book->company_id, 'subject_type' => 'ledger_account', 'subject_id' => $a->uuid, 'old' => $old, 'new' => ['book' => $book->code] + $new];
    }
}
