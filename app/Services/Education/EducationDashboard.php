<?php

namespace App\Services\Education;

use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Invoice;
use App\Services\Crm\CrmQuery;
use App\Services\Crm\CrmService;
use App\Services\Overview\OverviewFilters;
use App\Support\Access\AccessService;
use App\Services\SimpleAccounts\InvoiceService;
use App\Services\SimpleAccounts\SimpleAccountsService;
use Carbon\CarbonImmutable;

/**
 * Education workspace dashboard. Every number is a database query. Modules that are not built yet (students, admissions,
 * leads, follow-ups) return state "planned" and never a zero. Money figures come from the shared Simple Accounts
 * and billing services; they are company-wide until student admission links invoices to courses.
 */
class EducationDashboard
{
    public function __construct(private SimpleAccountsService $simple, private InvoiceService $billing, private CrmQuery $crmQuery, private CrmService $crm, private AccessService $access, private AttendanceService $attendance, private ExamInsights $exams, private \App\Services\Education\Certificates\CertificateService $certs) {}

    /** Certificates block: real figures when the module is on and the user may view it; planned otherwise (never an invented zero). */
    private function certBlock(Company $c): array
    {
        if (! $this->certs->moduleOn($c) || (! $this->access->can('education.certificate.view', $c->id) && $this->access->branchIds('education.certificate.view') === [])) {
            return ['state' => 'planned'];
        }

        return ['state' => 'ok'] + $this->certs->dashboardBlock($c) + ['can_generate' => $this->access->can('education.certificate.draft', $c->id) || $this->access->branchIds('education.certificate.draft') !== []];
    }

    /** Real CRM figures (CrmQuery definition) when the CRM is on for the company and the user may enter it; null otherwise (cards stay Planned, never zero). */
    private function crmBlock(Company $c, ?Branch $branch): ?array
    {
        if (! $this->crm->crmEnabled($c) || ! $this->access->can('crm.lead.view_assigned', $c->id, $branch?->id) && ! $this->access->hasAnywhere('crm.lead.view_assigned')) {
            return null;
        }
        $m = $this->crmQuery->metrics($this->crmQuery->leads()->where('crm_leads.company_id', $c->id)->when($branch, fn ($q) => $q->where('crm_leads.branch_id', $branch->id)));
        $can = fn (string $p) => $this->access->can($p, $c->id, $branch?->id) || ($branch === null && $this->access->hasAnywhere($p));

        return ['metrics' => $m, 'can' => ['lead' => $can('crm.lead.create'), 'followup' => $can('crm.followup.manage'), 'campaign' => $can('crm.campaign.manage')]];
    }

    private function f(Company $c, ?Branch $b, string $range, ?string $from, string $to): OverviewFilters
    {
        $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();

        return new OverviewFilters($range, $from, $to, $today, $c, $b, null, null, null, null);
    }

    public function build(Company $c, ?Branch $branch): array
    {
        $now = CarbonImmutable::now('Asia/Dhaka');
        $today = $now->toDateString();
        $all = $this->simple->summary($this->f($c, $branch, 'all_time', null, $today))['amounts'];
        $batches = fn () => ClassBatch::query()->where('company_id', $c->id)->when($branch, fn ($q) => $q->where('branch_id', $branch->id));

        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $now->startOfMonth()->subMonths($i);
            $a = $this->simple->summary($this->f($c, $branch, 'custom', $m->toDateString(), $m->endOfMonth()->toDateString()))['amounts'];
            $months[] = ['month' => $m->format('Y-m'), 'collected' => $a['collected'], 'expenses' => $a['expenses']];
        }

        $recv = $this->billing->receivables(['company' => $c->uuid] + ($branch ? ['branch' => $branch->uuid] : []));
        $upcoming = collect($recv['invoices'] ?? [])->filter(fn ($i) => ($i['due_date'] ?? null) && $i['due_date'] >= $today)->sortBy('due_date')->take(8)->values();

        $classes = $batches()->where('status', 'running')->get()->map(fn ($b) => $this->presentClass($b))->values();

        $branches = Branch::query()->where('company_id', $c->id)->where('status', 'active')->when($branch, fn ($q) => $q->whereKey($branch->id))->orderBy('name')->get()->map(function ($b) use ($c) {
            $a = $this->simple->summary($this->f($c, $b, 'all_time', null, CarbonImmutable::now('Asia/Dhaka')->toDateString()))['amounts'];

            return ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn,
                'batches_running' => ClassBatch::query()->where('branch_id', $b->id)->where('status', 'running')->count(),
                'batches_planned' => ClassBatch::query()->where('branch_id', $b->id)->where('status', 'planned')->count(),
                'collected' => $a['collected'], 'dues' => $a['dues']];
        })->values();

        $planned = ['state' => 'planned'];
        $students = fn () => \App\Models\Student::query()->where('company_id', $c->id)->when($branch, fn ($q) => $q->where('branch_id', $branch->id));
        $crm = $this->crmBlock($c, $branch);

        return [
            'company' => ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn],
            'branch' => $branch ? ['id' => $branch->uuid, 'name' => $branch->name, 'name_bn' => $branch->name_bn] : null,
            'cards' => [
                'students_total' => ['state' => 'count', 'value' => $students()->where('status', 'active')->count()], 'admissions_today' => ['state' => 'count', 'value' => $students()->where('admission_date', $today)->count()],
                'leads_total' => $crm ? ['state' => 'count', 'value' => $crm['metrics']['total']] : $planned, 'leads_today' => $crm ? ['state' => 'count', 'value' => $crm['metrics']['today']] : $planned,
                'collection_total' => ['state' => 'ok', 'value' => $all['collected']],
                'due_total' => ['state' => 'ok', 'value' => $all['dues']],
            ],
            'education' => [
                'courses_active' => Course::query()->where('company_id', $c->id)->where('status', 'active')->count(),
                'categories_active' => CourseCategory::query()->where('company_id', $c->id)->where('status', 'active')->count(),
                'batches_running' => $batches()->where('status', 'running')->count(),
                'batches_planned' => $batches()->where('status', 'planned')->count(),
                'batches_upcoming' => $batches()->where('status', 'planned')->where('start_date', '>', $today)->count(),
            ],
            'twelve_months' => $months,
            'upcoming_payments' => $upcoming,
            'upcoming_classes' => $classes,
            'lead_pipeline' => $crm ? ['state' => 'ok', 'pipeline' => $crm['metrics']['pipeline'], 'ready_for_admission' => $crm['metrics']['ready_for_admission']] : $planned,
            'todays_work' => $crm ? ['state' => 'ok', 'followups_today' => $crm['metrics']['followups_today'], 'followups_overdue' => $crm['metrics']['followups_overdue'], 'new_today' => $crm['metrics']['today'], 'unassigned' => $crm['metrics']['unassigned']] : $planned,
            'crm' => $crm ? ['can' => $crm['can']] : null,
            'attendance' => $this->attendance->visibleTo($c) ? ['state' => 'ok'] + $this->attendance->dashboard($c, $branch) + ['can_take' => $this->attendance->options($c)['can']['take']] : ['state' => 'planned'],
            'exams' => $this->exams->dashboardBlock($c, $branch) ?? ['state' => 'planned'],
            'certificates' => $this->certBlock($c),
            'branches' => $branches,
            'money_scope' => 'company_wide',
        ];
    }

    /** Running batch that meets today, with its time (real schedule data only). */
    private function presentClass(ClassBatch $b): array
    {
        $course = Course::query()->find($b->course_id);
        $dow = strtolower(substr(CarbonImmutable::now('Asia/Dhaka')->format('D'), 0, 3));

        return ['batch' => $b->name, 'code' => $b->code, 'course' => $course?->name, 'course_bn' => $course?->name_bn, 'branch' => Branch::query()->find($b->branch_id)?->name,
            'days' => $b->class_days ? explode(',', $b->class_days) : [], 'time_start' => $b->class_time_start, 'time_end' => $b->class_time_end,
            'today' => $b->class_days ? in_array($dow, explode(',', $b->class_days), true) : false];
    }
}
