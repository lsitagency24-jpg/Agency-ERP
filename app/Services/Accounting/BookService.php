<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\JournalSequence;
use App\Models\Company;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Creates accounting books and applies the chart-of-accounts templates. Everything here is idempotent:
 * running it again creates nothing new and never edits an account an accountant already changed.
 * No amounts are ever created.
 */
class BookService
{
    public function __construct(private AuditLogger $audit) {}

    public function ensureCompanyBook(Company $company, ?User $actor): AccountingBook
    {
        return DB::transaction(function () use ($company, $actor) {
            $book = AccountingBook::query()->where('company_id', $company->id)->first();
            $created = false;
            if (! $book) {
                $book = AccountingBook::query()->create([
                    'company_id' => $company->id, 'code' => $company->code, 'name' => $company->name.' — Books', 'name_bn' => $company->name_bn ? $company->name_bn.' — হিসাব বই' : null,
                    'kind' => AccountingBook::KIND_COMPANY, 'base_currency' => $company->functional_currency ?: 'BDT', 'created_by' => $actor?->id,
                ]);
                $created = true;
            }
            JournalSequence::query()->firstOrCreate(['accounting_book_id' => $book->id], ['last_number' => 0]);
            $family = config('lsit.business_types.'.($company->businessType?->code ?? 'other').'.template', 'other');
            $made = $this->applyTemplate($book, $family, $actor);
            if ($created || $made) {
                $this->audit->record($created ? 'accounting.book.created' : 'accounting.chart.initialized', [
                    'actor' => $actor?->id, 'company_id' => $company->id, 'subject_type' => 'accounting_book', 'subject_id' => $book->uuid,
                    'new' => ['code' => $book->code, 'template' => $family, 'accounts_created' => $made],
                ]);
            }

            return $book;
        });
    }

    public function ensureGroupBook(?User $actor): AccountingBook
    {
        return DB::transaction(function () use ($actor) {
            $book = AccountingBook::query()->whereNull('company_id')->where('kind', AccountingBook::KIND_GROUP)->first();
            $created = false;
            if (! $book) {
                $book = AccountingBook::query()->create([
                    'company_id' => null, 'code' => 'GROUP', 'name' => 'Group Treasury', 'name_bn' => 'গ্রুপ ট্রেজারি',
                    'kind' => AccountingBook::KIND_GROUP, 'base_currency' => config('lsit.default_currency', 'BDT'), 'created_by' => $actor?->id,
                ]);
                $created = true;
            }
            JournalSequence::query()->firstOrCreate(['accounting_book_id' => $book->id], ['last_number' => 0]);
            $made = $this->applyTemplate($book, null, $actor);
            if ($created || $made) {
                $this->audit->record($created ? 'accounting.book.created' : 'accounting.chart.initialized', [
                    'actor' => $actor?->id, 'subject_type' => 'accounting_book', 'subject_id' => $book->uuid, 'new' => ['code' => 'GROUP', 'accounts_created' => $made],
                ]);
            }

            return $book;
        });
    }

    /** Group treasury uses only the common structure (no business revenue lines). @return int accounts created */
    public function applyTemplate(AccountingBook $book, ?string $family, ?User $actor): int
    {
        $rows = config('accounting.templates.common');
        if ($family !== null && $book->kind === AccountingBook::KIND_COMPANY) {
            $rows = array_merge($rows, config('accounting.templates.'.$family, config('accounting.templates.other')));
        }
        $byCode = Account::query()->where('accounting_book_id', $book->id)->pluck('id', 'code')->all();
        $made = 0;
        foreach ($rows as [$code, $name, $nameBn, $class, $normal, $subtype, $flags, $parent]) {
            if (isset($byCode[$code])) {
                continue;
            }
            $account = Account::query()->create([
                'accounting_book_id' => $book->id, 'parent_id' => $parent ? ($byCode[$parent] ?? null) : null,
                'code' => $code, 'name' => $name, 'name_bn' => $nameBn, 'account_class' => $class, 'subtype' => $subtype,
                'normal_balance' => $normal, 'allow_posting' => ! str_contains($flags, 's'), 'is_control' => str_contains($flags, 'c'),
                'is_system' => str_contains($flags, 'y'), 'is_active' => true, 'created_by' => $actor?->id,
            ]);
            $byCode[$code] = $account->id;
            $made++;
        }

        return $made;
    }

    /** The book must be usable for the requested change. */
    public function assertActive(AccountingBook $book): void
    {
        if ($book->status !== 'active') {
            throw new RuleViolation('book_inactive', 'This accounting book is not active.', 409);
        }
    }
}
