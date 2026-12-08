<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\AccountingBook;
use App\Support\Access\AccessService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Accounting-book scope. A company book needs the permission at group or company scope; the group treasury
 * book needs it at group scope only. Branch-scoped grants do not open a book (books are company-wide ledgers).
 * A book the user may not see answers 404, never 403, so existence is not leaked across companies.
 */
class BookAccess
{
    public function __construct(private AccessService $access) {}

    public function allows(AccountingBook $book, string $permission): bool
    {
        return $book->company_id === null
            ? $this->access->can($permission)
            : $this->access->can($permission, $book->company_id);
    }

    /** @return Builder<AccountingBook> */
    public function visible(string $permission): Builder
    {
        $query = AccountingBook::query();
        $ids = $this->access->companyIds($permission);
        if ($ids === null) { // group-wide grant
            return $query;
        }

        return $query->whereIn('company_id', $ids ?: [0]);
    }

    public function find(string $uuid, string $permission): AccountingBook
    {
        $book = AccountingBook::query()->where('uuid', $uuid)->first();
        if (! $book || ! $this->allows($book, $permission)) {
            throw new RuleViolation('not_found', 'Accounting book not found.', 404);
        }

        return $book;
    }

    /** Throws 404 when the model's book is outside the user's scope for the permission. */
    public function guard(AccountingBook $book, string $permission): AccountingBook
    {
        if (! $this->allows($book, $permission)) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }

        return $book;
    }
}
