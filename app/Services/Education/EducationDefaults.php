<?php

namespace App\Services\Education;

use App\Models\Company;
use App\Models\CourseCategory;
use App\Models\ExamCategory;

/** Editable starting course categories. Seeds a listed company only when it has no category at all, so edits and archives are never undone. */
class EducationDefaults
{
    public function seedAll(): int
    {
        $n = 0;
        foreach ((array) config('lsit.education_templates.categories', []) as $code => $set) {
            $company = Company::withoutGlobalScopes()->where('code', $code)->first();
            if (! $company || CourseCategory::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
                continue;
            }
            $order = 0;
            foreach ($set as $name => $bn) {
                CourseCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'code' => strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $name)), 'name' => $name, 'name_bn' => $bn, 'sort_order' => ++$order * 10]);
                $n++;
            }
        }

        return $n;
    }

    public const EXAM_CATEGORIES = ['Weekly Exam' => 'সাপ্তাহিক পরীক্ষা', 'Monthly Exam' => 'মাসিক পরীক্ষা', 'Class Test' => 'ক্লাস টেস্ট', 'Theory Exam' => 'তত্ত্বীয় পরীক্ষা', 'Practical Exam' => 'ব্যবহারিক পরীক্ষা',
        'Viva Exam' => 'মৌখিক পরীক্ষা', 'Midterm Exam' => 'মধ্যবর্তী পরীক্ষা', 'Final Exam' => 'চূড়ান্ত পরীক্ষা', 'Assignment Assessment' => 'অ্যাসাইনমেন্ট মূল্যায়ন', 'Project Assessment' => 'প্রজেক্ট মূল্যায়ন',
        'Retake Exam' => 'পুনরায় পরীক্ষা', 'Improvement Exam' => 'উন্নতি পরীক্ষা', 'Custom Exam' => 'কাস্টম পরীক্ষা'];

    /** Editable starting exam categories for the listed education companies; seeds only a company that has none, so edits and archives stay. */
    public function seedExamCategories(): int
    {
        $n = 0;
        foreach (array_keys((array) config('lsit.education_templates.categories', [])) as $code) {
            $company = Company::withoutGlobalScopes()->where('code', $code)->first();
            if (! $company || ExamCategory::query()->where('company_id', $company->id)->exists()) {
                continue;
            }
            $order = 0;
            foreach (self::EXAM_CATEGORIES as $name => $bn) {
                ExamCategory::query()->create(['company_id' => $company->id, 'code' => strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $name)), 'name' => $name, 'name_bn' => $bn, 'sort_order' => ++$order * 10]);
                $n++;
            }
        }

        return $n;
    }
}
