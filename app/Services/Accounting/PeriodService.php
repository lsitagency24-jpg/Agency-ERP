<?php

namespace App\Services\Accounting;

use App\Exceptions\RuleViolation;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\FinancialPeriod;
use App\Models\Accounting\FiscalYear;
use App\Models\Accounting\JournalEntry;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fiscal years and monthly periods. Dates are plain business dates (Asia/Dhaka); nothing assumes a legally
 * required fiscal year: the owner chooses the start and end.
 */
class PeriodService
{
    public function __construct(private AuditLogger $audit) {}

    public function createFiscalYear(AccountingBook $book, string $name, string $startsOn, string $endsOn, ?User $actor): FiscalYear
    {
        $start = CarbonImmutable::parse($startsOn)->startOfDay();
        $end = CarbonImmutable::parse($endsOn)->startOfDay();
        if ($end->lessThan($start) || $start->diffInDays($end) > 400) {
            throw new RuleViolation('invalid_range', 'The fiscal year must end after it starts and span at most about one year.');
        }

        return DB::transaction(function () use ($book, $name, $start, $end, $actor) {
            AccountingBook::query()->whereKey($book->id)->lockForUpdate()->first(); // serialise period changes per book
            $overlap = FinancialPeriod::query()->where('accounting_book_id', $book->id)
                ->where('starts_on', '<=', $end->toDateString())->where('ends_on', '>=', $start->toDateString())->exists();
            if ($overlap) {
                throw new RuleViolation('period_overlap', 'This range overlaps an existing financial period of the same book.', 409);
            }
            if (FiscalYear::query()->where('accounting_book_id', $book->id)->where('name', $name)->exists()) {
                throw new RuleViolation('duplicate_name', 'A fiscal year with this name already exists.', 409);
            }
            $year = FiscalYear::query()->create(['accounting_book_id' => $book->id, 'name' => $name, 'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString(), 'created_by' => $actor?->id]);
            $cursor = $start;
            $count = 0;
            while ($cursor->lessThanOrEqualTo($end)) {
                $periodEnd = $cursor->endOfMonth()->startOfDay();
                if ($periodEnd->greaterThan($end)) {
                    $periodEnd = $end;
                }
                FinancialPeriod::query()->create([
                    'accounting_book_id' => $book->id, 'fiscal_year_id' => $year->id, 'name' => $cursor->format('Y-m'),
                    'starts_on' => $cursor->toDateString(), 'ends_on' => $periodEnd->toDateString(), 'status' => 'open',
                ]);
                $cursor = $periodEnd->addDay();
                $count++;
            }
            $this->audit->record('accounting.fiscal_year.created', [
                'actor' => $actor?->id, 'company_id' => $book->company_id, 'subject_type' => 'fiscal_year', 'subject_id' => $year->id,
                'new' => ['book' => $book->code, 'name' => $name, 'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString(), 'periods' => $count],
            ]);

            return $year;
        });
    }

    public function periodFor(AccountingBook $book, string $date, bool $lock = false): ?FinancialPeriod
    {
        $q = FinancialPeriod::query()->where('accounting_book_id', $book->id)->where('starts_on', '<=', $date)->where('ends_on', '>=', $date);
        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->first();
    }

    public function close(FinancialPeriod $period, ?User $actor, bool $lock = false): FinancialPeriod
    {
        return DB::transaction(function () use ($period, $actor, $lock) {
            $p = FinancialPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            $wanted = $lock ? 'locked' : 'closed';
            if ($lock ? $p->status !== 'closed' : $p->status !== 'open') {
                throw new RuleViolation('invalid_state', $lock ? 'Only a closed period can be locked.' : 'Only an open period can be closed.', 409);
            }
            if (! $lock) {
                $drafts = JournalEntry::query()->where('accounting_book_id', $p->accounting_book_id)->where('status', 'draft')
                    ->whereBetween('entry_date', [$p->starts_on->toDateString(), $p->ends_on->toDateString()])->count();
                if ($drafts > 0) {
                    throw new RuleViolation('open_drafts', "The period still has $drafts draft journal entries. Post or cancel them first.", 422, ['drafts' => $drafts]);
                }
                $unbalanced = $this->unbalancedEntries($p);
                if ($unbalanced > 0) {
                    throw new RuleViolation('unbalanced_entries', 'Integrity check failed: the period contains unbalanced posted entries. Run lsit:accounting-verify.', 422);
                }
            }
            $p->forceFill(['status' => $wanted, 'closed_by' => $actor?->id, 'closed_at' => now()->utc()])->save();
            $book = AccountingBook::query()->find($p->accounting_book_id);
            $this->audit->record($lock ? 'accounting.period.locked' : 'accounting.period.closed', [
                'actor' => $actor?->id, 'company_id' => $book?->company_id, 'subject_type' => 'financial_period', 'subject_id' => $p->uuid,
                'new' => ['book' => $book?->code, 'period' => $p->name, 'status' => $wanted],
            ]);

            return $p;
        });
    }

    public function reopen(FinancialPeriod $period, string $reason, ?User $actor): FinancialPeriod
    {
        if (mb_strlen(trim($reason)) < 10) {
            throw new RuleViolation('reason_required', 'A reason of at least 10 characters is required to reopen a period.');
        }

        return DB::transaction(function () use ($period, $reason, $actor) {
            $p = FinancialPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            if ($p->status === 'locked') {
                throw new RuleViolation('period_locked', 'A locked period cannot be reopened. Post the adjustment in the next open period.', 409);
            }
            if ($p->status !== 'closed') {
                throw new RuleViolation('invalid_state', 'Only a closed period can be reopened.', 409);
            }
            $p->forceFill(['status' => 'open', 'reopen_reason' => trim($reason), 'reopened_by' => $actor?->id, 'reopened_at' => now()->utc()])->save();
            $book = AccountingBook::query()->find($p->accounting_book_id);
            $this->audit->record('accounting.period.reopened', [
                'actor' => $actor?->id, 'company_id' => $book?->company_id, 'subject_type' => 'financial_period', 'subject_id' => $p->uuid,
                'new' => ['book' => $book?->code, 'period' => $p->name, 'reason' => trim($reason)],
            ]);

            return $p;
        });
    }

    private function unbalancedEntries(FinancialPeriod $p): int
    {
        return (int) DB::table('journal_entries as e')
            ->join('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->where('e.accounting_book_id', $p->accounting_book_id)->whereIn('e.status', JournalEntry::COUNTED)
            ->whereBetween('e.entry_date', [$p->starts_on->toDateString(), $p->ends_on->toDateString()])
            ->groupBy('e.id')->havingRaw('SUM(l.debit_minor) <> SUM(l.credit_minor)')->get(['e.id'])->count();
    }
}
