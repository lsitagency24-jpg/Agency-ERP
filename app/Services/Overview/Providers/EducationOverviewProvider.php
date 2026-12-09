<?php

namespace App\Services\Overview\Providers;

use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Student;
use App\Services\Overview\OverviewFilters;
use Carbon\CarbonImmutable;

/**
 * Education sector provider (Phase 10A). Supplies only what the built modules can really answer: courses, categories and
 * batches. Attendance, certificate and fee-outstanding metrics stay unavailable until those modules exist,
 * so the CEO overview never shows an invented zero for them. Reads go through the scoped models (company/branch isolation).
 */
class EducationOverviewProvider extends SectorProvider
{
    /** Metrics this provider can compute today. */
    public const BUILT = ['courses_active', 'batches_active', 'batches_upcoming', 'students_total', 'admissions_new'];

    public function availability(Company $company): string
    {
        $has = Course::query()->where('company_id', $company->id)->exists() || ClassBatch::query()->where('company_id', $company->id)->exists();

        return $has ? 'partially_available' : 'no_records';
    }

    public function metrics(Company $company, OverviewFilters $f): array
    {
        $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();
        $batches = fn () => ClassBatch::query()->where('company_id', $company->id)->when($f->branch, fn ($q) => $q->where('branch_id', $f->branch->id));

        $students = fn () => Student::query()->where('company_id', $company->id)->when($f->branch, fn ($q) => $q->where('branch_id', $f->branch->id));

        return [
            'students_total' => $students()->where('status', 'active')->count(),
            'admissions_new' => $students()->when($f->from, fn ($q) => $q->where('admission_date', '>=', $f->from))->where('admission_date', '<=', $f->to)->count(),
            'courses_active' => Course::query()->where('company_id', $company->id)->where('status', 'active')->count(),
            'batches_active' => $batches()->where('status', 'running')->count(),
            'batches_upcoming' => $batches()->where('status', 'planned')->where('start_date', '>', $today)->count(),
        ];
    }

    /** Course categories with their active course and running batch counts (no money split by category: not allocated yet). */
    public function categories(Company $company): array
    {
        return CourseCategory::query()->where('company_id', $company->id)->where('status', 'active')->orderBy('sort_order')->orderBy('name')->get()->map(function ($c) use ($company) {
            $courseIds = Course::query()->where('category_id', $c->id)->where('status', 'active')->pluck('id');

            return ['name' => $c->name, 'name_bn' => $c->name_bn, 'courses' => $courseIds->count(),
                'batches_running' => ClassBatch::query()->where('company_id', $company->id)->whereIn('course_id', $courseIds)->where('status', 'running')->count()];
        })->all();
    }
}
