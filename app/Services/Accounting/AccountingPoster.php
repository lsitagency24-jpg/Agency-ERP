<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\AccountingBook;
use App\Models\User;

/**
 * Integration contract for FUTURE modules (student fees, invoices, payroll, transfers…).
 * They must call post(); they must never write to journal tables directly (JournalService is the only writer).
 *
 * $request: book (AccountingBook), date (Y-m-d), source_module, source_id, idempotency_key, description,
 *           reference, lines[] = {account: uuid, debit: "100.00"|credit: "100.00", branch?: uuid, description?}
 * Result:   {status: 'posted'|'replayed', number, journal (uuid), reversal_reference: ?uuid}
 * A repeated call with the same idempotency_key (or source record) never posts twice.
 * One request = one accounting book. A transfer between two books needs two linked requests (reciprocal
 * entries); that workflow is a later phase.
 */
class AccountingPoster
{
    public function __construct(private JournalService $journals) {}

    public function post(array $request, ?User $actor = null): array
    {
        /** @var AccountingBook|null $book */
        $book = $request['book'] ?? null;
        if (! $book instanceof AccountingBook) {
            throw new RuleViolation('invalid_request', 'An accounting book is required.');
        }
        foreach (['source_module', 'source_id', 'idempotency_key'] as $required) {
            if (empty($request[$required])) {
                throw new RuleViolation('invalid_request', "$required is required for module postings.");
            }
        }
        if ($request['source_module'] === 'manual') {
            throw new RuleViolation('invalid_request', 'Module postings cannot use the manual source.');
        }
        $draft = $this->journals->createDraft($book, [
            'entry_date' => $request['date'], 'reference' => $request['reference'] ?? null, 'description' => $request['description'] ?? null,
            'source_module' => $request['source_module'], 'source_id' => (string) $request['source_id'], 'idempotency_key' => $request['idempotency_key'], 'lines' => $request['lines'] ?? [],
        ], $actor);
        $result = $this->journals->post($draft, $actor);
        $entry = $result['entry'];

        return ['status' => $result['replayed'] ? 'replayed' : 'posted', 'number' => $entry->number, 'journal' => $entry->uuid, 'reversal_reference' => $entry->reversed_by_entry_id
            ? \App\Models\Accounting\JournalEntry::query()->whereKey($entry->reversed_by_entry_id)->value('uuid') : null];
    }
}
