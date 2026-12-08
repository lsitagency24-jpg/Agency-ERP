<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\AccountingBook;
use App\Models\Branch;
use App\Services\Accounting\BookAccess;
use Illuminate\Http\Request;

/** Shared helpers: book resolution through BookAccess (404 outside scope), branch lookup, date validation. */
trait ResolvesBooks
{
    protected function book(Request $request, string $permission): AccountingBook
    {
        $uuid = (string) ($request->input('book') ?? $request->query('book'));
        if (strlen($uuid) !== 26) {
            throw new RuleViolation('book_required', 'Choose an accounting book.', 422);
        }

        return app(BookAccess::class)->find($uuid, $permission);
    }

    protected function branchId(AccountingBook $book, ?string $uuid): ?int
    {
        if (! $uuid) {
            return null;
        }
        $id = $book->company_id ? Branch::withoutGlobalScopes()->where('uuid', $uuid)->where('company_id', $book->company_id)->value('id') : null;
        if (! $id) {
            throw new RuleViolation('invalid_branch', 'The branch does not belong to this book.', 422);
        }

        return $id;
    }

    protected function present(AccountingBook $b): array
    {
        return [
            'uuid' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn, 'kind' => $b->kind, 'base_currency' => $b->base_currency,
            'legal_entity_status' => $b->legal_entity_status, 'initialization_status' => $b->initialization_status,
            'opening_date' => $b->opening_date?->toDateString(), 'status' => $b->status,
            'company' => $b->company_id ? ['uuid' => $b->company->uuid, 'name' => $b->company->name, 'name_bn' => $b->company->name_bn, 'code' => $b->company->code] : null,
        ];
    }
}
