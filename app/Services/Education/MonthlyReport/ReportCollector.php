<?php

namespace App\Services\Education\MonthlyReport;

use App\Models\Company;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Employee;
use App\Models\Receipt;
use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads figures for one company + branch + month from the modules that really exist (LSIT-010H-01).
 * It only READS. A value that cannot be known is null ("not available") and is never turned into zero.
 *
 * Definitions (shown to the owner in the report notes):
 *  - New customer = a student record admitted in the month. Existing = active student admitted before the month.
 *  - Departed = not available (the student table keeps no completion date): entered manually.
 *  - Sales = invoices issued in the month. New customer sales = invoices of customers admitted in the month.
 *  - Cash collected = recorded payments received in the month (customer advances are held funds, not collections).
 *  - Current cash = balance of the company's cash accounts of this branch (and company-wide cash accounts) at month end.
 *  - Current due = issued invoices up to month end minus payments received up to month end.
 *  - Income = earned income recognised in the month; expense = recorded (active) expenses. Pending or draft are ignored.
 */
class ReportCollector
{
    private array $memo = [];

    public function __construct(private Company $company, private int $branchId, private string $from, private string $to) {}

    public static function monthRange(int $year, int $month): array
    {
        $a = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Dhaka');

        return [$a->toDateString(), $a->endOfMonth()->toDateString()];
    }

    private function startUtc(): string
    {
        return CarbonImmutable::parse($this->from, 'Asia/Dhaka')->startOfDay()->utc()->toDateTimeString();
    }

    private function endUtc(): string
    {
        return CarbonImmutable::parse($this->to, 'Asia/Dhaka')->endOfDay()->utc()->toDateTimeString();
    }

    private function students()
    {
        return DB::table('edu_students')->where('company_id', $this->company->id)->where('branch_id', $this->branchId);
    }

    private function newPartyIds(): array
    {
        return $this->memo['newParties'] ??= $this->students()->whereBetween('admission_date', [$this->from, $this->to])->whereNotNull('party_id')->pluck('party_id')->all();
    }

    private function invoices()
    {
        return DB::table('invoices')->where('company_id', $this->company->id)->where('branch_id', $this->branchId)->where('status', 'issued');
    }

    private function paidOn($entryIds, ?string $from, string $to): int
    {
        return (int) DB::table('simple_payments')->whereIn('simple_entry_id', $entryIds)->when($from, fn ($q) => $q->where('paid_on', '>=', $from))->where('paid_on', '<=', $to)->sum('amount_minor');
    }

    private function entries()
    {
        return DB::table('simple_entries')->where('company_id', $this->company->id)->where('branch_id', $this->branchId)->where('status', 'active');
    }

    // ------------------------------------------------------------ public

    /** One figure. $row is the template row (for match keywords and ref). Returns [value|null, note|null]. */
    public function value(string $source, array $row = [], array $ctx = []): array
    {
        $src = preg_replace('/^auto:/', '', $source);

        return match ($src) {
            'new_customers' => [$this->students()->whereBetween('admission_date', [$this->from, $this->to])->count(), 'Students admitted in the month.'],
            'old_customers' => [$this->students()->where('admission_date', '<', $this->from)->where('status', 'active')->count(), 'Active students admitted before the month.'],
            'departed' => [null, 'The student table has no completion date. Enter manually.'],
            'current_total' => [$this->students()->where('admission_date', '<=', $this->to)->where('status', 'active')->count(), 'Active students admitted up to the month end, counted when the report is refreshed.'],
            'visitors' => [DB::table('crm_visits')->where('company_id', $this->company->id)->where('branch_id', $this->branchId)->whereBetween('visited_at', [$this->startUtc(), $this->endUtc()])->count(), 'Visits recorded in the CRM.'],
            'leads' => [DB::table('crm_leads')->where('company_id', $this->company->id)->where('branch_id', $this->branchId)->where('status', '!=', 'archived')->whereBetween('created_at', [$this->startUtc(), $this->endUtc()])->count(), 'New CRM leads created in the month.'],
            'active_leads' => [DB::table('crm_leads')->where('company_id', $this->company->id)->where('branch_id', $this->branchId)->whereNotIn('status', ['archived', 'lost', 'enrolled'])->count(), 'Open CRM leads (not lost, enrolled or archived), counted when refreshed.'],
            'category_new' => [$this->categoryCount((int) ($row['ref'] ?? 0), true), 'Students admitted in the month in this service category.'],
            'category_old' => [$this->categoryCount((int) ($row['ref'] ?? 0), false), 'Active students admitted before the month in this service category.'],
            'new_sales' => [$this->newSales(), 'Invoices issued in the month to customers admitted in the month.'],
            'new_cash' => [$this->newCash(), 'Payments received in the month on those customers\' invoices.'],
            'new_due' => [$this->newDue(), 'New customers\' invoices minus payments up to the month end.'],
            'old_cash' => [$this->oldCash(), 'All other payments received in the month. Customer advances are not collections.'],
            'current_cash' => $this->currentCash(),
            'current_due' => [$this->currentDue(), 'Issued invoices up to the month end minus payments up to the month end.'],
            'expense_match' => $this->expenseMatch($row),
            'expense_other' => $this->expenseOther(),
            'total_income' => $this->income(),
            'total_expense' => [$this->expenseTotal(), 'Recorded (active) expenses of the month. Pending and draft requests are not counted.'],
            default => [null, 'No data source is connected for this field.'],
        };
    }

    // ------------------------------------------------------------ figures

    private function categoryCount(int $categoryId, bool $new): ?int
    {
        if (! $categoryId) {
            return null;
        }
        $courseIds = Course::withoutGlobalScopes()->where('company_id', $this->company->id)->where('category_id', $categoryId)->pluck('id');
        $q = $this->students()->whereIn('course_id', $courseIds);

        return $new ? $q->whereBetween('admission_date', [$this->from, $this->to])->count() : $q->where('admission_date', '<', $this->from)->where('status', 'active')->count();
    }

    private function newInvoices()
    {
        $ids = $this->newPartyIds();

        return $this->invoices()->whereIn('party_id', $ids ?: [0]);
    }

    private function newSales(): int
    {
        return (int) $this->newInvoices()->whereBetween('invoice_date', [$this->from, $this->to])->sum('total_minor');
    }

    private function newCash(): int
    {
        $e = $this->newInvoices()->whereNotNull('entry_id')->pluck('entry_id');

        return $e->isEmpty() ? 0 : $this->paidOn($e, $this->from, $this->to);
    }

    private function totalCash(): int
    {
        return (int) DB::table('simple_payments')->join('simple_entries', 'simple_entries.id', '=', 'simple_payments.simple_entry_id')
            ->where('simple_entries.company_id', $this->company->id)->where('simple_entries.branch_id', $this->branchId)->where('simple_entries.status', 'active')->where('simple_entries.kind', 'income')
            ->whereBetween('simple_payments.paid_on', [$this->from, $this->to])->sum('simple_payments.amount_minor');
    }

    private function oldCash(): int
    {
        return max(0, $this->totalCash() - $this->newCash());
    }

    private function newDue(): int
    {
        $inv = $this->newInvoices()->whereBetween('invoice_date', [$this->from, $this->to])->get(['total_minor', 'entry_id']);
        $paid = $inv->pluck('entry_id')->filter()->all();

        return max(0, (int) $inv->sum('total_minor') - ($paid ? $this->paidOn($paid, null, $this->to) : 0));
    }

    private function currentDue(): int
    {
        $inv = $this->invoices()->where('invoice_date', '<=', $this->to)->get(['total_minor', 'entry_id']);
        $paid = $inv->pluck('entry_id')->filter()->all();

        return max(0, (int) $inv->sum('total_minor') - ($paid ? $this->paidOn($paid, null, $this->to) : 0));
    }

    private function currentCash(): array
    {
        $acc = SimpleAccount::withoutGlobalScopes()->where('company_id', $this->company->id)->where('type', 'cash')->where('status', 'active')
            ->where(fn ($q) => $q->where('branch_id', $this->branchId)->orWhereNull('branch_id'))->get();
        if ($acc->isEmpty()) {
            return [null, 'No active cash account exists for this branch. Enter manually.'];
        }
        $ids = $acc->pluck('id');
        $in = (int) DB::table('simple_payments')->join('simple_entries', 'simple_entries.id', '=', 'simple_payments.simple_entry_id')->where('simple_entries.status', 'active')
            ->whereIn('simple_payments.account_id', $ids)->where('simple_payments.paid_on', '<=', $this->to)->sum('simple_payments.amount_minor');
        $adv = (int) Receipt::withoutGlobalScopes()->where('status', 'active')->whereIn('account_id', $ids)->where('received_on', '<=', $this->to)->sum('advance_minor');
        $out = (int) DB::table('simple_entries')->where('kind', 'expense')->where('status', 'active')->whereIn('account_id', $ids)->where('entry_date', '<=', $this->to)->sum('amount_minor');
        $bal = (int) $acc->sum('opening_minor') + $in + $adv - $out;
        $shared = $acc->whereNull('branch_id')->isNotEmpty();

        return [$bal, 'Cash account balance at the month end (opening + received - paid), not the sum of collections.'.($shared ? ' Includes company-wide cash accounts.' : '')];
    }

    private function expenseCategories(): array
    {
        return $this->memo['expcats'] ??= SimpleCategory::withoutGlobalScopes()->where('company_id', $this->company->id)->where('kind', 'expense')->get(['id', 'name', 'name_bn'])->all();
    }

    /** category id => row key, first row whose keywords match wins; null when nothing matches. */
    private function expenseTotalsByCategory(): array
    {
        return $this->memo['expsum'] ??= $this->entries()->where('kind', 'expense')->whereBetween('entry_date', [$this->from, $this->to])->groupBy('category_id')->selectRaw('category_id c, SUM(amount_minor) s')->pluck('s', 'c')->map(fn ($v) => (int) $v)->all();
    }

    /** Expense rows of the template (with their keywords), set by the report service before collecting. */
    private array $rowsForMatch = [];

    public function setExpenseRows(array $rows): void
    {
        $this->rowsForMatch = $rows;
        unset($this->memo['mapping']);
    }

    /** category id => row key. The first row (in template order) whose keywords appear in the category name wins. */
    private function mapping(): array
    {
        return $this->memo['mapping'] ??= (function () {
            $taken = [];
            foreach ($this->rowsForMatch as $r) {
                $kw = array_values(array_filter(array_map('mb_strtolower', (array) ($r['match'] ?? []))));
                foreach ($this->expenseCategories() as $c) {
                    $hay = mb_strtolower($c->name.' '.($c->name_bn ?? ''));
                    if (! isset($taken[$c->id]) && $kw && collect($kw)->contains(fn ($k) => str_contains($hay, $k))) {
                        $taken[$c->id] = $r['key'] ?? '';
                    }
                }
            }

            return $taken;
        })();
    }

    private function expenseMatch(array $row): array
    {
        $ids = array_keys(array_filter($this->mapping(), fn ($k) => $k === ($row['key'] ?? '')));
        if ($ids === []) {
            return [null, 'No expense category is mapped to this row. Enter manually or ask the CEO to map it.'];
        }
        $by = $this->expenseTotalsByCategory();
        $names = array_map(fn ($c) => $c->name, array_filter($this->expenseCategories(), fn ($c) => in_array($c->id, $ids, true)));

        return [(int) collect($ids)->sum(fn ($i) => $by[$i] ?? 0), 'Recorded expenses of: '.implode(', ', $names).'.'];
    }

    private function expenseOther(): array
    {
        if ($this->expenseCategories() === []) {
            return [null, 'No expense category exists. Enter manually.'];
        }
        $mapped = $this->mapping();
        $other = 0;
        foreach ($this->expenseTotalsByCategory() as $cat => $sum) {
            if (! isset($mapped[(int) $cat])) {
                $other += $sum;
            }
        }

        return [$other, 'Everything recorded in the month that is not in the rows above (including entries with no category).'];
    }

    private function income(): array
    {
        $v = (int) $this->entries()->where('kind', 'income')->where('nature', 'earned')->whereBetween('entry_date', [$this->from, $this->to])->sum('amount_minor');

        return [$v, 'Earned income recognised in the month (issued invoices and other earned income). Customer advances and held funds are not income.'];
    }

    private function expenseTotal(): int
    {
        return (int) $this->entries()->where('kind', 'expense')->whereBetween('entry_date', [$this->from, $this->to])->sum('amount_minor');
    }

    // ------------------------------------------------------------ default rows

    /** Rows for sections that list live records. Each: [key, label, ref]. */
    public function defaultRows(string $from): array
    {
        if ($from === 'course_categories') {
            return CourseCategory::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', 'active')->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn ($c) => ['key' => 'cat_'.$c->id, 'label' => $c->name_bn ?: $c->name, 'ref' => $c->id])->all();
        }
        if ($from === 'staff') {
            return Employee::withoutGlobalScopes()->where('company_id', $this->company->id)->where('employment_status', 'active')->orderBy('name')->get()
                ->map(fn ($e) => ['key' => 'emp_'.$e->id, 'label' => $e->name_bn ?: $e->name, 'ref' => $e->id])->all();
        }

        return [];
    }
}
