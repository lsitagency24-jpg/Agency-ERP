<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalLine;
use App\Models\Accounting\JournalSequence;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of journal tables. Posted entries are append-only: corrections are reversal entries.
 * Lock order inside post(): entry → accounts → period → sequence (kept identical everywhere to avoid deadlocks).
 */
class JournalService
{
    public function __construct(private AuditLogger $audit, private PeriodService $periods, private AccessService $access) {}

    /**
     * @param array{entry_date:string, reference?:?string, description?:?string, source_module?:string, source_id?:?string, idempotency_key?:?string, lines:array<int,array<string,mixed>>} $data
     */
    public function createDraft(AccountingBook $book, array $data, ?User $actor): JournalEntry
    {
        $source = $data['source_module'] ?? 'manual';

        return DB::transaction(function () use ($book, $data, $actor, $source) {
            if (! empty($data['idempotency_key'])) {
                $existing = JournalEntry::query()->where('accounting_book_id', $book->id)->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing; // safe replay of the same request
                }
            }
            if ($source !== 'manual' && ! empty($data['source_id'])) {
                $dup = JournalEntry::query()->where('accounting_book_id', $book->id)->where('source_module', $source)->where('source_id', $data['source_id'])->first();
                if ($dup) {
                    throw new RuleViolation('duplicate_source', 'This source record has already been posted.', 409, ['journal' => $dup->uuid]);
                }
            }
            $lines = $this->normalizeLines($book, $data['lines'] ?? [], false);
            try {
                $entry = JournalEntry::query()->create([
                    'accounting_book_id' => $book->id, 'company_id' => $book->company_id, 'entry_date' => $data['entry_date'],
                    'reference' => $data['reference'] ?? null, 'description' => $data['description'] ?? null,
                    'source_module' => $source, 'source_id' => $data['source_id'] ?? null, 'idempotency_key' => $data['idempotency_key'] ?? null,
                    'status' => JournalEntry::DRAFT, 'created_by' => $actor?->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new RuleViolation('duplicate_source', 'This journal was already created.', 409);
            }
            $this->writeLines($entry, $lines);
            $this->audit->record('accounting.journal.draft_created', $this->ctx($book, $entry, $actor, ['reference' => $entry->reference, 'lines' => count($lines)]));

            return $entry;
        });
    }

    public function updateDraft(JournalEntry $entry, array $data, ?User $actor): JournalEntry
    {
        return DB::transaction(function () use ($entry, $data, $actor) {
            $locked = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== JournalEntry::DRAFT) {
                throw new RuleViolation('not_draft', 'Only a draft journal entry can be edited. Posted entries are corrected by reversal.', 409);
            }
            $book = AccountingBook::query()->findOrFail($locked->accounting_book_id);
            $lines = $this->normalizeLines($book, $data['lines'] ?? [], false);
            $locked->fill(array_intersect_key($data, array_flip(['entry_date', 'reference', 'description'])))->save();
            JournalLine::query()->where('journal_entry_id', $locked->id)->delete();
            $this->writeLines($locked, $lines);
            $this->audit->record('accounting.journal.draft_updated', $this->ctx($book, $locked, $actor, ['lines' => count($lines)]));

            return $locked;
        });
    }

    public function cancelDraft(JournalEntry $entry, string $reason, ?User $actor): JournalEntry
    {
        return DB::transaction(function () use ($entry, $reason, $actor) {
            $locked = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== JournalEntry::DRAFT) {
                throw new RuleViolation('not_draft', 'Only an unposted draft can be cancelled.', 409);
            }
            // Free the source/idempotency identifiers so the source can be submitted again; the cancelled row stays for history.
            $locked->forceFill(['status' => JournalEntry::CANCELLED, 'correction_reason' => trim($reason), 'source_id' => null, 'idempotency_key' => null])->save();
            $book = AccountingBook::query()->findOrFail($locked->accounting_book_id);
            $this->audit->record('accounting.journal.cancelled', $this->ctx($book, $locked, $actor, ['reason' => trim($reason)]));

            return $locked;
        });
    }

    /** @return array{entry:JournalEntry, replayed:bool} replayed=true when it was already posted (safe duplicate response) */
    public function post(JournalEntry $entry, ?User $actor): array
    {
        return DB::transaction(function () use ($entry, $actor) {
            $e = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if (in_array($e->status, JournalEntry::COUNTED, true)) {
                return ['entry' => $e, 'replayed' => true];
            }
            if ($e->status !== JournalEntry::DRAFT) {
                throw new RuleViolation('not_postable', 'Only a draft can be posted.', 409);
            }
            $book = AccountingBook::query()->findOrFail($e->accounting_book_id);
            if ($book->status !== 'active') {
                throw new RuleViolation('book_inactive', 'This accounting book is not active.', 409);
            }
            $this->postLocked($e, $book, $actor);
            $this->audit->record('accounting.journal.posted', $this->ctx($book, $e, $actor, ['number' => $e->number, 'total' => Money::format($e->total_minor), 'source' => $e->source_module]));

            return ['entry' => $e->refresh(), 'replayed' => false];
        });
    }

    /** Reverses a posted entry with a NEW balanced entry; the original lines stay untouched. */
    public function reverse(JournalEntry $entry, string $reason, ?string $date, ?User $actor): JournalEntry
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw new RuleViolation('reason_required', 'A reason is required to reverse an entry.');
        }

        return DB::transaction(function () use ($entry, $reason, $date, $actor) {
            $orig = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($orig->status === JournalEntry::REVERSED) {
                throw new RuleViolation('already_reversed', 'This entry has already been reversed.', 409);
            }
            if ($orig->status !== JournalEntry::POSTED) {
                throw new RuleViolation('not_posted', 'Only a posted entry can be reversed.', 409);
            }
            if ($orig->reverses_entry_id !== null) {
                throw new RuleViolation('reversal_of_reversal', 'A reversal cannot itself be reversed. Create a new adjusting entry instead.', 409);
            }
            if ($orig->is_opening) {
                throw new RuleViolation('opening_not_reversible', 'Opening balances cannot be reversed here.', 409);
            }
            $book = AccountingBook::query()->findOrFail($orig->accounting_book_id);
            $rev = JournalEntry::query()->create([
                'accounting_book_id' => $book->id, 'company_id' => $book->company_id, 'entry_date' => $date ?: now('Asia/Dhaka')->toDateString(),
                'reference' => $orig->number, 'description' => 'Reversal of '.$orig->number.': '.trim($reason), 'source_module' => 'reversal',
                'source_id' => $orig->uuid, 'idempotency_key' => 'reversal:'.$orig->uuid, 'status' => JournalEntry::DRAFT, 'created_by' => $actor?->id,
                'reverses_entry_id' => $orig->id, 'correction_reason' => trim($reason),
            ]);
            foreach (JournalLine::query()->where('journal_entry_id', $orig->id)->orderBy('position')->get() as $l) {
                JournalLine::query()->create([
                    'journal_entry_id' => $rev->id, 'accounting_book_id' => $book->id, 'account_id' => $l->account_id, 'branch_id' => $l->branch_id,
                    'debit_minor' => $l->credit_minor, 'credit_minor' => $l->debit_minor, 'currency' => $l->currency, 'description' => $l->description, 'position' => $l->position,
                ]);
            }
            $this->postLocked($rev, $book, $actor, true);
            $orig->forceFill(['status' => JournalEntry::REVERSED, 'reversed_by_entry_id' => $rev->id])->save();
            $this->audit->record('accounting.journal.reversed', $this->ctx($book, $orig, $actor, ['reversal' => $rev->number, 'reason' => trim($reason)]));

            return $rev->refresh();
        });
    }

    /** Validates and writes the posting fields. Caller holds the transaction and the entry lock. */
    private function postLocked(JournalEntry $e, AccountingBook $book, ?User $actor, bool $isReversal = false): void
    {
        $rows = JournalLine::query()->where('journal_entry_id', $e->id)->orderBy('position')->get();
        $input = $rows->map(fn ($l) => ['account_id' => $l->account_id, 'branch_id' => $l->branch_id, 'debit_minor' => $l->debit_minor, 'credit_minor' => $l->credit_minor, 'currency' => $l->currency])->all();
        $this->assertLinesPostable($book, $input, $e->source_module, $isReversal);

        $debit = (int) $rows->sum('debit_minor');
        $credit = (int) $rows->sum('credit_minor');
        if ($rows->count() < 2 || $debit !== $credit || $debit <= 0) {
            throw new RuleViolation('unbalanced', 'Total debits must equal total credits and be greater than zero. Debit '.Money::format($debit).' vs credit '.Money::format($credit).'.', 422, ['debit' => Money::format($debit), 'credit' => Money::format($credit)]);
        }
        $date = $e->entry_date->toDateString();
        $period = $this->periods->periodFor($book, $date, true);
        if (! $period) {
            throw new RuleViolation('no_period', 'There is no financial period for '.$date.'. Create the fiscal year first.', 422);
        }
        if ($period->status !== 'open') {
            throw new RuleViolation('period_closed', 'The period '.$period->name.' is '.$period->status.'. Posting is not allowed.', 422);
        }
        $seq = JournalSequence::query()->firstOrCreate(['accounting_book_id' => $book->id], ['last_number' => 0]);
        $seq = JournalSequence::query()->whereKey($seq->id)->lockForUpdate()->firstOrFail();
        $next = $seq->last_number + 1;
        $seq->forceFill(['last_number' => $next])->save();

        $e->forceFill([
            'number' => 'JE-'.$book->code.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT), 'status' => JournalEntry::POSTED,
            'financial_period_id' => $period->id, 'posted_by' => $actor?->id, 'posted_at' => now()->utc(),
            'posted_date' => now('Asia/Dhaka')->toDateString(), 'total_minor' => $debit,
        ])->save();
    }

    /**
     * Normalises client lines (decimal strings → minor units) and validates what a draft must already satisfy.
     * Balance and period are checked only when posting.
     *
     * @return array<int,array<string,mixed>>
     */
    public function normalizeLines(AccountingBook $book, array $lines, bool $requireBalanced): array
    {
        if (count($lines) > 200) {
            throw new RuleViolation('too_many_lines', 'A journal entry can have at most 200 lines.');
        }
        $uuids = array_values(array_filter(array_map(fn ($l) => $l['account'] ?? null, $lines)));
        $accounts = Account::query()->where('accounting_book_id', $book->id)->whereIn('uuid', $uuids)->get()->keyBy('uuid');
        $out = [];
        foreach (array_values($lines) as $i => $l) {
            $n = $i + 1;
            $account = $accounts[$l['account'] ?? ''] ?? null;
            if (! $account) {
                throw new RuleViolation('invalid_account', "Line $n: the account does not belong to this accounting book.", 422, ['line' => $n]);
            }
            try {
                $debit = Money::parse($l['debit'] ?? null);
                $credit = Money::parse($l['credit'] ?? null);
            } catch (InvalidArgumentException $ex) {
                throw new RuleViolation('invalid_amount', "Line $n: ".$ex->getMessage().' Use plain numbers with at most 2 decimals.', 422, ['line' => $n]);
            }
            if ($debit > 0 && $credit > 0) {
                throw new RuleViolation('debit_and_credit', "Line $n has both a debit and a credit.", 422, ['line' => $n]);
            }
            if ($debit === 0 && $credit === 0) {
                throw new RuleViolation('zero_amount', "Line $n must have an amount greater than zero.", 422, ['line' => $n]);
            }
            $branchId = null;
            if (! empty($l['branch'])) {
                if ($book->company_id === null) {
                    throw new RuleViolation('invalid_branch', "Line $n: the group treasury book has no branch dimension.", 422, ['line' => $n]);
                }
                $branchId = Branch::withoutGlobalScopes()->where('uuid', $l['branch'])->where('company_id', $book->company_id)->value('id');
                if (! $branchId) {
                    throw new RuleViolation('invalid_branch', "Line $n: the branch does not belong to this company.", 422, ['line' => $n]);
                }
            }
            $currency = strtoupper((string) ($l['currency'] ?? $book->base_currency));
            if ($currency !== $book->base_currency) {
                throw new RuleViolation('foreign_currency_planned', 'Foreign-currency posting is planned and not enabled yet. Use '.$book->base_currency.'.', 422);
            }
            $out[] = [
                'account_id' => $account->id, 'branch_id' => $branchId, 'debit_minor' => $debit, 'credit_minor' => $credit, 'currency' => $currency,
                'description' => isset($l['description']) ? mb_substr((string) $l['description'], 0, 255) : null, 'position' => $n,
            ];
        }

        return $out;
    }

    /** Posting-time account rules: same book, active, posting-enabled, control accounts guarded. */
    private function assertLinesPostable(AccountingBook $book, array $lines, string $source, bool $isReversal): void
    {
        $ids = array_unique(array_column($lines, 'account_id'));
        $accounts = Account::query()->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
        foreach ($lines as $i => $l) {
            $a = $accounts[$l['account_id']] ?? null;
            $n = $i + 1;
            if (! $a || $a->accounting_book_id !== $book->id) {
                throw new RuleViolation('cross_book', "Line $n: the account belongs to a different accounting book.", 422);
            }
            if (! $a->is_active && ! $isReversal) {
                throw new RuleViolation('account_inactive', "Line $n: account {$a->code} is archived.", 422);
            }
            if (! $a->allow_posting) {
                throw new RuleViolation('summary_account', "Line $n: account {$a->code} is a summary account and cannot be posted to.", 422);
            }
            if ($a->is_control && $source === 'manual' && ! $this->access->can('accounting.journal.control_post', $book->company_id)) {
                throw new RuleViolation('control_account', "Line $n: account {$a->code} is a control account. Manual posting needs the control-account permission.", 403);
            }
            if (! empty($l['branch_id'])) {
                $ok = $book->company_id !== null && Branch::withoutGlobalScopes()->whereKey($l['branch_id'])->where('company_id', $book->company_id)->exists();
                if (! $ok) {
                    throw new RuleViolation('invalid_branch', "Line $n: invalid branch dimension.", 422);
                }
            }
        }
    }

    private function writeLines(JournalEntry $entry, array $lines): void
    {
        foreach ($lines as $l) {
            JournalLine::query()->create($l + ['journal_entry_id' => $entry->id, 'accounting_book_id' => $entry->accounting_book_id]);
        }
    }

    private function ctx(AccountingBook $book, JournalEntry $e, ?User $actor, array $new): array
    {
        return ['actor' => $actor?->id, 'company_id' => $book->company_id, 'subject_type' => 'journal_entry', 'subject_id' => $e->uuid, 'new' => ['book' => $book->code] + $new];
    }
}
