<?php

namespace App\Services\Education\Staff;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EduSalaryPayment;
use App\Models\EduStaff;
use App\Models\EduStaffAttendance;
use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Models\SimpleEntry;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SimpleAccounts\FinanceService;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * LSIT-010I monthly salary. A payment is one ordinary expense created through FinanceService::record (so categories, accounts, the manager's
 * expense limit and approval all apply as for any other expense). One salary per staff member per month; paying twice is impossible.
 * No second ledger, no journals.
 */
class SalaryService
{
    public function __construct(private StaffService $staff, private FinanceService $finance, private AccessService $access, private AuditLogger $audit) {}

    private function period(int $y, int $m): void
    {
        if ($m < 1 || $m > 12 || $y < 2020 || $y > 2100) {
            throw new RuleViolation('invalid_period', 'Choose a valid month.', 422);
        }
    }

    /** What the expense is doing right now, in words the manager understands. */
    private function stateOf(?SimpleEntry $e): ?string
    {
        return match ($e?->status) {
            'active' => 'paid', 'pending_approval' => 'waiting_approval', 'draft' => 'draft', 'rejected' => 'rejected', 'cancelled' => 'cancelled', default => null,
        };
    }

    public function sheet(Company $c, Branch $b, int $year, int $month): array
    {
        $this->period($year, $month);
        $from = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Dhaka');
        $rows = EduStaff::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'is_manager' => false])->orderByDesc('status')->orderBy('id')->get();
        $users = User::withoutGlobalScopes()->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');
        $pay = EduSalaryPayment::query()->whereIn('staff_id', $rows->pluck('id'))->where(['period_year' => $year, 'period_month' => $month])->get()->keyBy('staff_id');
        $entries = SimpleEntry::withoutGlobalScopes()->whereIn('id', $pay->pluck('entry_id'))->get()->keyBy('id');
        $att = EduStaffAttendance::query()->whereIn('staff_id', $rows->pluck('id'))->whereBetween('work_date', [$from->toDateString(), $from->endOfMonth()->toDateString()])->get()->groupBy('staff_id');
        $list = $rows->map(function (EduStaff $s) use ($users, $pay, $entries, $att) {
            $p = $pay[$s->id] ?? null;
            $a = $att[$s->id] ?? collect();
            $state = $p ? $this->stateOf($entries[$p->entry_id] ?? null) : null;

            return ['id' => $s->uuid, 'name' => $users[$s->user_id]->name ?? '', 'name_bn' => $users[$s->user_id]->name_bn ?? null, 'title' => $s->title, 'staff_status' => $s->status,
                'monthly_salary' => $s->monthly_salary_minor !== null ? Money::format((int) $s->monthly_salary_minor) : null,
                'present' => $a->where('status', 'present')->count(), 'late' => $a->where('status', 'late')->count(), 'absent' => $a->where('status', 'absent')->count(), 'leave' => $a->where('status', 'leave')->count(),
                'payment' => $p ? ['amount' => Money::format((int) $p->amount_minor), 'paid_on' => $p->paid_on->toDateString(), 'state' => $state, 'txn_no' => $entries[$p->entry_id]->txn_no ?? null] : null,
                'can_pay' => $s->status === 'active' && $s->monthly_salary_minor !== null && (! $p || in_array($state, ['rejected', 'cancelled'], true))];
        })->all();
        $accounts = SimpleAccount::withoutGlobalScopes()->where('company_id', $c->id)->where('status', 'active')->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $b->id))->orderBy('name')->get()
            ->map(fn ($a) => ['id' => $a->uuid, 'name' => $a->name, 'name_bn' => $a->name_bn, 'type' => $a->type])->all();
        $total = collect($list)->filter(fn ($r) => $r['monthly_salary'] !== null && $r['staff_status'] === 'active')->sum(fn ($r) => Money::parse($r['monthly_salary']));
        $paid = collect($list)->filter(fn ($r) => ($r['payment']['state'] ?? null) === 'paid')->sum(fn ($r) => Money::parse($r['payment']['amount']));

        return ['year' => $year, 'month' => $month, 'staff' => $list, 'accounts' => $accounts, 'totals' => ['monthly' => Money::format((int) $total), 'paid' => Money::format((int) $paid)]];
    }

    /** The company's salary category, created once when none exists yet. */
    private function category(Company $c, Branch $b, User $actor): SimpleCategory
    {
        $found = SimpleCategory::withoutGlobalScopes()->where(['company_id' => $c->id, 'kind' => 'expense', 'status' => 'active'])->whereNull('parent_id')
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $b->id))
            ->where(fn ($q) => $q->where('name', 'like', '%salar%')->orWhere('name_bn', 'like', '%বেতন%'))->orderBy('id')->first();
        if ($found) {
            return $found;
        }

        return AccessService::runAsSystem(fn () => SimpleCategory::query()->create(['company_id' => $c->id, 'kind' => 'expense', 'name' => 'Staff salary', 'name_bn' => 'কর্মীদের বেতন',
            'reporting_group' => 'salary', 'source_module' => 'education_salary', 'status' => 'active', 'created_by' => $actor->id]));
    }

    public function pay(string $staffUuid, int $year, int $month, string $accountUuid, ?string $amount, ?string $method, ?string $note): array
    {
        $this->period($year, $month);
        $s = $this->staff->find($staffUuid, 'education.salary.manage');
        $actor = $this->staff->me();
        if ($s->status !== 'active') {
            throw new RuleViolation('staff_stopped', 'This staff member is stopped.', 409);
        }
        try {
            $minor = $amount !== null && trim($amount) !== '' ? Money::parse(trim($amount)) : (int) $s->monthly_salary_minor;
        } catch (InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', 'Amount is not valid.', 422);
        }
        if ($minor <= 0) {
            throw new RuleViolation('no_salary', 'Set this staff member\'s monthly salary first.', 422);
        }
        $c = Company::withoutGlobalScopes()->findOrFail($s->company_id);
        $b = Branch::withoutGlobalScopes()->findOrFail($s->branch_id);
        $name = User::withoutGlobalScopes()->find($s->user_id)?->name ?? '';

        return DB::transaction(function () use ($s, $year, $month, $accountUuid, $minor, $method, $note, $actor, $c, $b, $name) {
            EduStaff::query()->lockForUpdate()->find($s->id); // two clicks at once wait for each other
            $old = EduSalaryPayment::query()->where(['staff_id' => $s->id, 'period_year' => $year, 'period_month' => $month])->first();
            if ($old) {
                $st = $this->stateOf(SimpleEntry::withoutGlobalScopes()->find($old->entry_id));
                if (! in_array($st, ['rejected', 'cancelled'], true)) {
                    throw new RuleViolation('already_paid', 'This month\'s salary is already recorded for this staff member.', 409);
                }
            }
            $cat = $this->category($c, $b, $actor);
            $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();
            $entry = $this->finance->record($actor, ['company' => $c->uuid, 'branch' => $b->uuid, 'kind' => 'expense', 'entry_date' => $today, 'amount' => Money::format($minor),
                'category_id' => $cat->uuid, 'account_id' => $accountUuid, 'payment_method' => $method ?: null, 'party' => $name,
                'description' => sprintf('Salary %04d-%02d — %s', $year, $month, $name), 'reference' => sprintf('SAL-%04d%02d', $year, $month), 'idempotency_key' => 'edu-salary:'.Str::uuid()]);
            if ($old) {
                $old->forceFill(['entry_id' => $entry->id, 'amount_minor' => $minor, 'paid_on' => $today, 'note' => $note ?: null, 'created_by' => $actor->id])->save();
            } else {
                EduSalaryPayment::query()->create(['company_id' => $c->id, 'branch_id' => $b->id, 'staff_id' => $s->id, 'period_year' => $year, 'period_month' => $month, 'amount_minor' => $minor,
                    'entry_id' => $entry->id, 'paid_on' => $today, 'note' => $note ?: null, 'created_by' => $actor->id]);
            }
            $this->audit->record('education.salary.recorded', ['company_id' => $c->id, 'branch_id' => $b->id, 'subject_type' => 'edu_staff', 'subject_id' => $s->uuid, 'new' => ['period' => sprintf('%04d-%02d', $year, $month), 'entry' => $entry->txn_no]]);

            return ['state' => $this->stateOf($entry->refresh()), 'txn_no' => $entry->txn_no, 'amount' => Money::format($minor)];
        });
    }
}
