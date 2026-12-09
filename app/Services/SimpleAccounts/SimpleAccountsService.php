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
            $rows[$k] ??= ['company' => $company, 'category' => $cat, 'billed' => 0, 'collected' => 0, 'expenses' => 0, 'dues_billed' => 0, 'dues_paid' => 0];
            $rows[$k][$field] += $v;
        };
        $grouped = fn ($q) => $q->selectRaw('simple_entries.company_id c, simple_entries.category cat, SUM(simple_entries.amount_minor) s')->groupBy('simple_entries.company_id', 'simple_entries.category');

        foreach ($grouped($this->entries($f, $category)->where('kind', 'income')->whereBetween('entry_date', [$from, $to]))->get() as $r) {
            $add((int) $r->c, $r->cat, 'billed', (int) $r->s);
        }
        foreach ($grouped($this->entries($f, $category)->where('kind', 'expense')->whereBetween('entry_date', [$from, $to]))->get() as $r) {
            $add((int) $r->c, $r->cat, 'expenses', (int) $r->s);
        }
        foreach ($grouped($this->entries($f, $category)->where('kind', 'income')->where('entry_date', '<=', $to))->get() as $r) {
            $add((int) $r->c, $r->cat, 'dues_billed', (int) $r->s);
        }
        $pay = fn () => SimplePayment::query()->join('simple_entries', 'simple_entries.id', '=', 'simple_payments.simple_entry_id')
            ->whereIn('simple_payments.simple_entry_id', $this->entries($f, $category)->where('kind', 'income')->select('simple_entries.id'))
            ->selectRaw('simple_entries.company_id c, simple_entries.category cat, SUM(simple_payments.amount_minor) s')->groupBy('simple_entries.company_id', 'simple_entries.category');
        foreach ($pay()->whereBetween('simple_payments.paid_on', [$from, $to])->get() as $r) {
            $add((int) $r->c, $r->cat, 'collected', (int) $r->s);
        }
        foreach ($pay()->where('simple_payments.paid_on', '<=', $to)->get() as $r) {
            $add((int) $r->c, $r->cat, 'dues_paid', (int) $r->s);
        }

        $fold = function (array $set): array {
            $a = ['billed' => 0, 'collected' => 0, 'expenses' => 0, 'dues_billed' => 0, 'dues_paid' => 0];
            foreach ($set as $r) {
                foreach ($a as $k => $_) {
                    $a[$k] += $r[$k];
                }
            }

            return $a;
        };
        $fmt = fn (array $a) => [
            'billed' => Money::format($a['billed']), 'collected' => Money::format($a['collected']), 'expenses' => Money::format($a['expenses']),
            'profit' => Money::format($a['collected'] - $a['expenses']), 'dues' => Money::format($a['dues_billed'] - $a['dues_paid']),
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

    /** Paid so far for one income entry. */
    public function paid(SimpleEntry $e): int
    {
        return (int) $e->payments()->sum('amount_minor');
    }

    public function present(SimpleEntry $e, ?int $paid = null): array
    {
        $paid ??= $e->kind === SimpleEntry::INCOME ? $this->paid($e) : (int) $e->amount_minor;

        return [
            'id' => $e->uuid, 'kind' => $e->kind, 'entry_date' => $e->entry_date->toDateString(), 'category' => $e->category, 'party' => $e->party,
            'description' => $e->description, 'status' => $e->status, 'void_reason' => $e->status === 'void' ? $e->void_reason : null,
            'amount' => Money::format((int) $e->amount_minor), 'paid' => Money::format($paid), 'due' => Money::format($e->kind === SimpleEntry::INCOME ? max(0, (int) $e->amount_minor - $paid) : 0),
            'company' => $e->company ? ['id' => $e->company->uuid, 'name' => $e->company->name, 'name_bn' => $e->company->name_bn] : null,
            'branch' => $e->branch ? ['id' => $e->branch->uuid, 'name' => $e->branch->name, 'name_bn' => $e->branch->name_bn] : null,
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
        $company = Company::query()->where('uuid', $in['company'])->where('status', '!=', 'archived')->first();
        if (! $company) {
            throw new RuleViolation('invalid_company', 'Company not found.', 422);
        }
        $branch = null;
        if (! empty($in['branch'])) {
            $branch = Branch::query()->where('uuid', $in['branch'])->where('company_id', $company->id)->where('status', '!=', 'archived')->first();
            if (! $branch) {
                throw new RuleViolation('invalid_branch', 'Branch not found for this company.', 422);
            }
        }
        if (! $branch && ! $this->access->can('simple.entry.record', $company->id)) {
            throw new RuleViolation('branch_required', 'Choose one of your branches.', 422);
        }
        if (! $this->access->can('simple.entry.record', $company->id, $branch?->id)) {
            throw new RuleViolation('forbidden', 'You cannot record entries for this company.', 403);
        }
        $this->checkDate($in['entry_date']);
        $amount = $this->money('Amount', $in['amount']);
        $kind = $in['kind'];
        $received = 0;
        if ($kind === SimpleEntry::INCOME) {
            $received = array_key_exists('received', $in) && $in['received'] !== null && $in['received'] !== '' ? $this->money('Received', $in['received'], true) : $amount;
            if ($received > $amount) {
                throw new RuleViolation('over_received', 'Received cannot be more than the amount.', 422);
            }
        }

        return DB::transaction(function () use ($actor, $company, $branch, $in, $amount, $kind, $received) {
            $e = SimpleEntry::query()->create([
                'company_id' => $company->id, 'branch_id' => $branch?->id, 'kind' => $kind, 'entry_date' => $in['entry_date'],
                'category' => ($in['category'] ?? null) ?: null, 'party' => ($in['party'] ?? null) ?: null, 'description' => ($in['description'] ?? null) ?: null,
                'amount_minor' => $amount, 'created_by' => $actor->id,
            ]);
            if ($received > 0) {
                SimplePayment::query()->create(['simple_entry_id' => $e->id, 'company_id' => $company->id, 'amount_minor' => $received, 'paid_on' => $in['entry_date'], 'created_by' => $actor->id]);
            }
            $this->audit->record('simple.entry.created', ['company_id' => $company->id, 'branch_id' => $branch?->id, 'subject_type' => 'simple_entry', 'subject_id' => $e->uuid,
                'new' => ['kind' => $kind, 'amount' => Money::format($amount), 'received' => Money::format($received)]]);

            return $e->load(['company', 'branch']);
        });
    }

    public function addPayment(User $actor, SimpleEntry $e, array $in): SimpleEntry
    {
        if ($e->kind !== SimpleEntry::INCOME) {
            throw new RuleViolation('not_income', 'Only income entries can receive payments.', 422);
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
                throw new RuleViolation('entry_void', 'This entry is cancelled.', 409);
            }
            $due = (int) $locked->amount_minor - $this->paid($locked);
            if ($amount > $due) {
                throw new RuleViolation('over_due', 'Payment is more than the due amount.', 422);
            }
            SimplePayment::query()->create(['simple_entry_id' => $locked->id, 'company_id' => $locked->company_id, 'amount_minor' => $amount, 'paid_on' => $in['paid_on'], 'note' => ($in['note'] ?? null) ?: null, 'created_by' => $actor->id]);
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
            $locked->forceFill(['status' => 'void', 'void_reason' => trim($reason), 'voided_by' => $actor->id, 'voided_at' => now()])->save();
            $this->audit->record('simple.entry.voided', ['company_id' => $locked->company_id, 'branch_id' => $locked->branch_id, 'subject_type' => 'simple_entry', 'subject_id' => $locked->uuid, 'new' => ['reason' => trim($reason)]]);

            return $locked->load(['company', 'branch']);
        });
    }
}
