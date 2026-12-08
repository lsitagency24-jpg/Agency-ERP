<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalLine;
use App\Models\Accounting\OpeningBalanceBatch;
use App\Models\Accounting\OpeningBalanceItem;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Opening balances: draft → awaiting verification → posted (one posted batch per book, enforced by a unique
 * marker). Posting produces one balanced opening journal entry; the book is "initialized" only when the
 * opening-balance clearing account is back to zero. The system never invents amounts.
 */
class OpeningBalanceService
{
    public function __construct(private AuditLogger $audit, private LedgerService $ledger) {}

    /** Creates or replaces the draft batch of a book. */
    public function saveDraft(AccountingBook $book, string $asOf, array $items, ?string $notes, ?User $actor): OpeningBalanceBatch
    {
        return DB::transaction(function () use ($book, $asOf, $items, $notes, $actor) {
            AccountingBook::query()->whereKey($book->id)->lockForUpdate()->first();
            if (OpeningBalanceBatch::query()->where('accounting_book_id', $book->id)->where('status', 'posted')->exists()) {
                throw new RuleViolation('already_initialized', 'Opening balances were already posted for this book.', 409);
            }
            $batch = OpeningBalanceBatch::query()->where('accounting_book_id', $book->id)->whereIn('status', ['draft', 'awaiting_verification'])->lockForUpdate()->first()
                ?? new OpeningBalanceBatch(['accounting_book_id' => $book->id, 'created_by' => $actor?->id]);
            $batch->fill(['as_of_date' => $asOf, 'notes' => $notes, 'status' => 'draft', 'submitted_by' => null, 'submitted_at' => null])->save();
            OpeningBalanceItem::query()->where('opening_balance_batch_id', $batch->id)->delete();
            foreach ($items as $i => $it) {
                $n = $i + 1;
                $account = Account::query()->where('accounting_book_id', $book->id)->where('uuid', $it['account'] ?? '')->first();
                if (! $account || ! $account->allow_posting) {
                    throw new RuleViolation('invalid_account', "Row $n: pick a posting account of this book.", 422);
                }
                try {
                    $dr = Money::parse($it['debit'] ?? null);
                    $cr = Money::parse($it['credit'] ?? null);
                } catch (InvalidArgumentException $e) {
                    throw new RuleViolation('invalid_amount', "Row $n: ".$e->getMessage(), 422);
                }
                if (($dr > 0) === ($cr > 0)) {
                    throw new RuleViolation('invalid_amount', "Row $n needs either a debit or a credit amount (not both, not zero).", 422);
                }
                $branchId = null;
                if (! empty($it['branch'])) {
                    $branchId = $book->company_id ? Branch::withoutGlobalScopes()->where('uuid', $it['branch'])->where('company_id', $book->company_id)->value('id') : null;
                    if (! $branchId) {
                        throw new RuleViolation('invalid_branch', "Row $n: invalid branch.", 422);
                    }
                }
                OpeningBalanceItem::query()->create(['opening_balance_batch_id' => $batch->id, 'account_id' => $account->id, 'branch_id' => $branchId, 'debit_minor' => $dr, 'credit_minor' => $cr, 'memo' => isset($it['memo']) ? mb_substr((string) $it['memo'], 0, 255) : null]);
            }
            $book->forceFill(['initialization_status' => 'draft_opening', 'opening_date' => $asOf])->save();
            $this->audit->record('accounting.opening.draft_saved', ['actor' => $actor?->id, 'company_id' => $book->company_id, 'subject_type' => 'opening_batch', 'subject_id' => $batch->uuid, 'new' => ['book' => $book->code, 'as_of' => $asOf, 'rows' => count($items)]]);

            return $batch;
        });
    }

    public function preview(OpeningBalanceBatch $batch): array
    {
        $items = $batch->items()->with('account:id,uuid,code,name,account_class')->get();
        $dr = (int) $items->sum('debit_minor');
        $cr = (int) $items->sum('credit_minor');

        return [
            'total_debit' => Money::format($dr), 'total_credit' => Money::format($cr), 'difference' => Money::format($dr - $cr), 'balanced' => $dr === $cr && $dr > 0,
            'rows' => $items->map(fn ($i) => ['account' => $i->account->uuid, 'code' => $i->account->code, 'name' => $i->account->name, 'debit' => Money::format($i->debit_minor), 'credit' => Money::format($i->credit_minor), 'memo' => $i->memo])->all(),
        ];
    }

    public function submit(OpeningBalanceBatch $batch, ?User $actor): OpeningBalanceBatch
    {
        return DB::transaction(function () use ($batch, $actor) {
            $b = OpeningBalanceBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($b->status !== 'draft') {
                throw new RuleViolation('invalid_state', 'Only a draft can be submitted for verification.', 409);
            }
            if (! $this->preview($b)['balanced']) {
                throw new RuleViolation('unbalanced', 'Opening balances must balance (total debits = total credits) before verification. No balancing line is added automatically.', 422);
            }
            $b->forceFill(['status' => 'awaiting_verification', 'submitted_by' => $actor?->id, 'submitted_at' => now()->utc()])->save();
            $book = AccountingBook::query()->findOrFail($b->accounting_book_id);
            $book->forceFill(['initialization_status' => 'awaiting_verification'])->save();
            $this->audit->record('accounting.opening.submitted', ['actor' => $actor?->id, 'company_id' => $book->company_id, 'subject_type' => 'opening_batch', 'subject_id' => $b->uuid, 'new' => ['book' => $book->code]]);

            return $b;
        });
    }

    /** Posts the opening journal. Needs the authorize permission (checked by the controller). */
    public function post(OpeningBalanceBatch $batch, ?User $actor, JournalService $journals): JournalEntry
    {
        return DB::transaction(function () use ($batch, $actor, $journals) {
            $b = OpeningBalanceBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($b->status === 'posted') {
                throw new RuleViolation('already_posted', 'These opening balances are already posted.', 409);
            }
            if ($b->status !== 'awaiting_verification') {
                throw new RuleViolation('invalid_state', 'Submit the opening balances for verification first.', 409);
            }
            $book = AccountingBook::query()->whereKey($b->accounting_book_id)->lockForUpdate()->firstOrFail();
            if (OpeningBalanceBatch::query()->where('accounting_book_id', $book->id)->where('status', 'posted')->exists()) {
                throw new RuleViolation('already_initialized', 'Opening balances were already posted for this book.', 409);
            }
            if (! $this->preview($b)['balanced']) {
                throw new RuleViolation('unbalanced', 'Opening balances are not balanced.', 422);
            }
            $lines = $b->items()->with('account:id,uuid')->get()->map(fn ($i) => [
                'account' => $i->account->uuid, 'branch' => $i->branch_id ? Branch::withoutGlobalScopes()->whereKey($i->branch_id)->value('uuid') : null,
                'debit' => Money::format($i->debit_minor), 'credit' => Money::format($i->credit_minor), 'description' => $i->memo ?: 'Opening balance',
            ])->all();
            $draft = $journals->createDraft($book, [
                'entry_date' => $b->as_of_date->toDateString(), 'reference' => 'OPENING', 'description' => 'Opening balances', 'source_module' => 'opening_balance',
                'source_id' => $b->uuid, 'idempotency_key' => 'opening:'.$b->uuid, 'lines' => $lines,
            ], $actor);
            $draft->forceFill(['is_opening' => true])->save();
            $posted = $journals->post($draft, $actor)['entry'];

            $b->forceFill(['status' => 'posted', 'posted_marker' => 1, 'journal_entry_id' => $posted->id, 'posted_by' => $actor?->id, 'posted_at' => now()->utc()])->save();
            $clearing = Account::query()->where('accounting_book_id', $book->id)->where('subtype', 'opening_clearing')->first();
            $clearingBalance = $clearing ? ($this->ledger->closingBalances($book, '9999-12-31')[$clearing->id] ?? 0) : 0;
            $book->forceFill(['initialization_status' => $clearingBalance === 0 ? 'initialized' : 'awaiting_verification'])->save();
            $this->audit->record('accounting.opening.posted', ['actor' => $actor?->id, 'company_id' => $book->company_id, 'subject_type' => 'opening_batch', 'subject_id' => $b->uuid, 'new' => ['book' => $book->code, 'journal' => $posted->number, 'clearing_balance' => Money::format($clearingBalance), 'status' => $book->initialization_status]]);

            return $posted;
        });
    }
}
