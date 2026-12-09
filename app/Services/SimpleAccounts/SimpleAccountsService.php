<?php

namespace App\Services\SimpleAccounts;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SimpleEntry;
use App\Models\SimplePayment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Overview\OverviewFilters;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Simple income and expense records, per company. Replaces nothing in the double-entry ledger; it is a separate,
 * easy view of "income collected, expenses, profit and dues". Amounts are integer minor units, API money is a string.
 *  - collected = payments received in the period (cash view)
 *  - expenses  = expense entries dated in the period
 *  - profit    = collected - expenses
 *  - dues      = income billed up to the end date minus payments received up to the end date
 */
class SimpleAccountsService
{
    public function __construct(private AccessService $access, private AuditLogger $audit) {}

    /**
     * Rows the user may see: every row of companies where the user has company-wide access, plus rows of the
     * specific branches they are assigned to (branch-scoped users).
     */
    public function visible($q, string $table = 'simple_entries')
    {
        $cids = $this->access->companyIds('simple.entry.view');
        $cids ??= Company::withoutGlobalScopes()->pluck('id')->all();
        $full = array_values(array_filter($cids, fn ($id) => $this->access->can('simple.entry.view', $id)));
        $branches = $this->access->branchIds('simple.entry.view');

        return $q->where(function ($w) use ($full, $branches, $table) {
            $w->whereIn($table.'.company_id', $full ?: [0]);
            if ($branches) {
                $w->orWhereIn($table.'.branch_id', $branches);
            }
        });
    }

    private function entries(OverviewFilters $f, ?string $category)
    {
        $q = SimpleEntry::query()->where('simple_entries.status', 'active');
        if ($f->company) {
            $q->where('simple_entries.company_id', $f->company->id);
        }
        if ($f->branch) {
            $q->where('simple_entries.branch_id', $f->branch->id);
        }
        $this->visible($q);
        if ($category !== null && $category !== '') {
            $q->where('simple_entries.category', $category === '__none' ? null : $category);
        }

        return $q;
    }

    /** @return array{amounts:array,by_company:array,by_category:array} */
    public function summary(OverviewFilters $f, ?string $category = null): array
    {
        $from = $f->from ?? '0001-01-01';
        $to = $f->to;
        $rows = []; // key "company|category" => counters
        $add = function (int $company, ?string $cat, string $field, int $v) use (&$rows) {
            $k = $company.'|'.($cat ?? '');
            $rows[$k] ??= ['company' => $company, 'category' => $cat, 'billed' => 0, 'collected' => 0, 'expenses' => 0, 'dues_billed' => 0, 'dues_paid' => 0, 'held' => 0];
            $rows[$k][$field] += $v;
        };
        $grouped = fn ($q) => $q->selectRaw('simple_entries.company_id c, simple_entries.category cat, SUM(simple_entries.amount_minor) s')->groupBy('simple_entries.company_id', 'simple_entries.category');

        foreach ($grouped($this->entries($f, $category)->where('kind', 'income')->where('nature', 'earned')->whereBetween('entry_date', [$from, $to]))->get() as $r) {
            $add((int) $r->c, $r->cat, 'billed', (int) $r->s);
        }
        foreach ($grouped($this->entries($f, $category)->where('kind', 'expense')->whereBetween('entry_date', [$from, $to]))->get() as $r) {
            $add((int) $r->c, $r->cat, 'expenses', (int) $r->s);
        }
        foreach ($grouped($this->entries($f, $category)->where('kind', 'income')->where('nature', 'earned')->where('entry_date', '<=', $to))->get() as $r) {
            $add((int) $r->c, $r->cat, 'dues_billed', (int) $r->s);
        }
        foreach ($grouped($this->entries($f, $category)->where('kind', 'income')->where('nature', '!=', 'earned')->whereBetween('entry_date', [$from, $to]))->get() as $r) {
            $add((int) $r->c, $r->cat, 'held', (int) $r->s);
        }
        $pay = fn () => SimplePayment::query()->join('simple_entries', 'simple_entries.id', '=', 'simple_payments.simple_entry_id')
            ->whereIn('simple_payments.simple_entry_id', $this->entries($f, $category)->where('kind', 'income')->where('nature', 'earned')->select('simple_entries.id'))
            ->selectRaw('simple_entries.company_id c, simple_entries.category cat, SUM(simple_payments.amount_minor) s')->groupBy('simple_entries.company_id', 'simple_entries.category');
        foreach ($pay()->whereBetween('simple_payments.paid_on', [$from, $to])->get() as $r) {
            $add((int) $r->c, $r->cat, 'collected', (int) $r->s);
        }
        foreach ($pay()->where('simple_payments.paid_on', '<=', $to)->get() as $r) {
            $add((int) $r->c, $r->cat, 'dues_paid', (int) $r->s);
        }

        $fold = function (array $set): array {
            $a = ['billed' => 0, 'collected' => 0, 'expenses' => 0, 'dues_billed' => 0, 'dues_paid' => 0, 'held' => 0];
            foreach ($set as $r) {
                foreach ($a as $k => $_) {
                    $a[$k] += $r[$k];
                }
            }

            return $a;
        };
        $fmt = fn (array $a) => [
            'billed' => Money::format($a['billed']), 'collected' => Money::format($a['collected']), 'expenses' => Money::format($a['expenses']),
            'held' => Money::format($a['held']), 'profit' => Money::format($a['collected'] - $a['expenses']), 'dues' => Money::format($a['dues_billed'] - $a['dues_paid']),
        ];

        $companies = Company::query()->where('status', '!=', 'archived')->when($f->company, fn ($q) => $q->whereKey($f->company->id))
            ->when($f->businessType, fn ($q) => $q->where('business_type_id', $f->businessType->id))->orderBy('name')->get();
        $allowed = $companies->pluck('id')->all();
        $rows = array_filter($rows, fn ($r) => in_array($r['company'], $allowed, true));

        $byCompany = $companies->map(function (Company $c) use ($rows, $fold, $fmt) {
            $mine = array_filter($rows, fn ($r) => $r['company'] === $c->id);

            return ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn, 'code' => $c->code, 'has_records' => (bool) $mine] + ['amounts' => $fmt($fold($mine))];
        })->values()->all();

        $cats = [];
        foreach ($rows as $r) {
            $cats[$r['category'] ?? ''][] = $r;
        }
        $byCategory = [];
        foreach ($cats as $name => $set) {
            $byCategory[] = ['category' => $name === '' ? null : $name, 'amounts' => $fmt($fold($set))];
        }
        usort($byCategory, fn ($a, $b) => strcmp((string) $a['category'], (string) $b['category']));

        return ['amounts' => $fmt($fold($rows)), 'by_company' => $byCompany, 'by_category' => $byCategory, 'has_records' => (bool) $rows];
    }

    /** Expense requests above the limit that wait for a decision (visible to this user). */
    public function pendingRequests(): array
    {
        $q = SimpleEntry::query()->where(['kind' => 'expense', 'status' => 'pending_approval']);
        $this->visible($q);

        return ['count' => (clone $q)->count(), 'total' => Money::format((int) (clone $q)->sum('amount_minor'))];
    }

    /** Paid so far for one income entry. */
    public function paid(SimpleEntry $e): int
    {
        return (int) $e->payments()->sum('amount_minor');
    }

    /** Eager-load set that present() expects. */
    public const WITH = ['company', 'branch', 'categoryRef', 'subcategoryRef', 'account', 'creator'];

    public function present(SimpleEntry $e, ?int $paid = null): array
    {
        $e->loadMissing(self::WITH);
        $income = $e->kind === SimpleEntry::INCOME;
        $paid ??= ! $income || $e->nature !== 'earned' ? ($e->status === 'active' ? (int) $e->amount_minor : 0) : $this->paid($e);
        $name = fn ($c) => $c ? ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn] : null;
        $status = $e->status;

        return [
            'id' => $e->uuid, 'txn_no' => $e->txn_no, 'kind' => $e->kind, 'nature' => $e->nature, 'entry_date' => $e->entry_date->toDateString(),
            'category' => $e->categoryRef?->name ?? $e->category, 'category_ref' => $name($e->categoryRef), 'subcategory_ref' => $name($e->subcategoryRef),
            'party' => $e->party, 'description' => $e->description, 'reference' => $e->reference, 'payment_method' => $e->payment_method,
            'status' => $status, 'approval' => $e->approval, 'split_flag' => (bool) $e->split_flag,
            'posting_status' => match ($status) { 'active' => 'posted', 'draft' => 'unposted', 'pending_approval' => 'awaiting_approval', default => $status },
            'payment_status' => $status !== 'active' ? 'unpaid' : (! $income || $e->nature !== 'earned' || $paid >= (int) $e->amount_minor ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid')),
            'void_reason' => in_array($status, ['void', 'cancelled'], true) ? $e->void_reason : null, 'approval_note' => $e->approval_note,
            'amount' => Money::format((int) $e->amount_minor), 'paid' => Money::format($paid),
            'due' => Money::format($income && $e->nature === 'earned' && $status === 'active' ? max(0, (int) $e->amount_minor - $paid) : 0),
            'company' => $e->company ? ['id' => $e->company->uuid, 'name' => $e->company->name, 'name_bn' => $e->company->name_bn] : null,
            'branch' => $e->branch ? ['id' => $e->branch->uuid, 'name' => $e->branch->name, 'name_bn' => $e->branch->name_bn] : null,
            'account' => $e->account ? ['id' => $e->account->uuid, 'name' => $e->account->name, 'name_bn' => $e->account->name_bn, 'type' => $e->account->type] : null,
            'created_by' => $e->creator ? ['id' => $e->creator->uuid, 'name' => $e->creator->name] : null, 'created_at' => $e->created_at?->utc()->toIso8601String(),
            'corrects' => $e->corrects_id ? SimpleEntry::query()->whereKey($e->corrects_id)->value('txn_no') : null,
        ];
    }

    private function money(string $label, ?string $value, bool $allowZero = false): int
    {
        try {
            $m = Money::parse($value);
        } catch (InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', "$label is not a valid amount.", 422);
        }
        if ($m <= 0 && ! $allowZero) {
            throw new RuleViolation('invalid_amount', "$label must be more than zero.", 422);
        }

        return $m;
    }

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    private function checkDate(string $d): void
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', 'Date must be YYYY-MM-DD.', 422);
        }
        if ($d > $this->today()) {
            throw new RuleViolation('future_date', 'The date cannot be in the future.', 422);
        }
    }

    public function create(User $actor, array $in): SimpleEntry
    {
        return app(FinanceService::class)->record($actor, $in);
    }

    public function addPayment(User $actor, SimpleEntry $e, array $in): SimpleEntry
    {
        if ($e->kind !== SimpleEntry::INCOME || $e->nature !== 'earned') {
            throw new RuleViolation('not_income', 'Only earned income entries can receive payments.', 422);
        }
        if (! $this->access->can('simple.entry.record', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot record entries for this company.', 403);
        }
        $this->checkDate($in['paid_on']);
        if ($in['paid_on'] < $e->entry_date->toDateString()) {
            throw new RuleViolation('before_entry', 'Payment date cannot be before the entry date.', 422);
        }
        $amount = $this->money('Payment', $in['amount']);

        return DB::transaction(function () use ($actor, $e, $in, $amount) {
            $locked = SimpleEntry::query()->lockForUpdate()->findOrFail($e->id);
            if ($locked->status !== 'active') {
                throw new RuleViolation('entry_void', 'This entry is not recorded or is cancelled.', 409);
            }
            $accountId = null;
            if (! empty($in['account_id'])) {
                $acc = \App\Models\SimpleAccount::query()->where('uuid', $in['account_id'])->where('company_id', $locked->company_id)->where('status', 'active')->first();
                if (! $acc || ($acc->branch_id !== null && $acc->branch_id !== $locked->branch_id)) {
                    throw new RuleViolation('invalid_account', 'Choose a valid payment account.', 422);
                }
                $accountId = $acc->id;
            }
            $due = (int) $locked->amount_minor - $this->paid($locked);
            if ($amount > $due) {
                throw new RuleViolation('over_due', 'Payment is more than the due amount.', 422);
            }
            SimplePayment::query()->create(['simple_entry_id' => $locked->id, 'company_id' => $locked->company_id, 'account_id' => $accountId, 'payment_method' => $in['payment_method'] ?? null, 'amount_minor' => $amount, 'paid_on' => $in['paid_on'], 'note' => ($in['note'] ?? null) ?: null, 'created_by' => $actor->id]);
            $this->audit->record('simple.entry.payment_added', ['company_id' => $locked->company_id, 'branch_id' => $locked->branch_id, 'subject_type' => 'simple_entry', 'subject_id' => $locked->uuid, 'new' => ['amount' => Money::format($amount)]]);

            return $locked->load(['company', 'branch']);
        });
    }

    public function void(User $actor, SimpleEntry $e, string $reason): SimpleEntry
    {
        if (! $this->access->can('simple.entry.void', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot cancel entries for this company.', 403);
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new RuleViolation('reason_required', 'Give a reason (at least 5 characters).', 422);
        }

        return DB::transaction(function () use ($actor, $e, $reason) {
            $locked = SimpleEntry::query()->lockForUpdate()->findOrFail($e->id);
            if ($locked->status === 'void') {
                throw new RuleViolation('already_void', 'This entry is already cancelled.', 409);
            }
            if ($locked->status !== 'active') {
                throw new RuleViolation('not_voidable', 'Only recorded entries are reversed. Cancel drafts and requests instead.', 409);
            }
            DB::table('simple_status_history')->insert(['simple_entry_id' => $locked->id, 'from_status' => 'active', 'to_status' => 'void', 'note' => trim($reason), 'actor_id' => $actor->id, 'created_at' => now()]);
            $locked->forceFill(['status' => 'void', 'void_reason' => trim($reason), 'voided_by' => $actor->id, 'voided_at' => now()])->save();
            $this->audit->record('simple.entry.voided', ['company_id' => $locked->company_id, 'branch_id' => $locked->branch_id, 'subject_type' => 'simple_entry', 'subject_id' => $locked->uuid, 'new' => ['reason' => trim($reason), 'txn_no' => $locked->txn_no]]);

            return $locked->load(['company', 'branch']);
        });
    }
}
