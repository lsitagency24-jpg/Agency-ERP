<?php

namespace App\Services\Education;

use App\Exceptions\RuleViolation;
use App\Models\Company;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\GradingPolicy;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Illuminate\Support\Facades\DB;

/** Exam categories and grading policies (permission education.exam.settings). Renaming or archiving never touches old exams: exams keep a frozen snapshot. */
class ExamSettings
{
    public function __construct(private ExamService $exams, private AuditLogger $audit, private AccessService $access) {}

    private function log(string $action, Company $c, string $type, string $id, array $new = []): void
    {
        $this->audit->record($action, ['company_id' => $c->id, 'branch_id' => null, 'subject_type' => $type, 'subject_id' => $id, 'new' => $new]);
    }

    private function text(mixed $v, int $max, bool $req, string $label): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            if ($req) {
                throw new RuleViolation('invalid_input', "$label is required.", 422);
            }

            return null;
        }
        if (mb_strlen($v) > $max) {
            throw new RuleViolation('invalid_input', "$label is too long.", 422);
        }

        return $v;
    }

    private function courseIds(Company $c, mixed $list): ?array
    {
        $list = array_values(array_filter((array) $list));
        if (! $list) {
            return null;
        }
        $ok = Course::withoutGlobalScopes()->where('company_id', $c->id)->whereIn('uuid', $list)->pluck('uuid')->all();
        if (count($ok) !== count(array_unique($list))) {
            throw new RuleViolation('invalid_course', 'Choose courses of this company.', 422);
        }

        return $ok;
    }

    // ------------------------------------------------------------ categories

    public function categories(Company $c): array
    {
        return ExamCategory::query()->where('company_id', $c->id)->orderBy('sort_order')->orderBy('name')->get()->map(fn ($x) => $this->presentCategory($x))->values()->all();
    }

    private function presentCategory(ExamCategory $x): array
    {
        return ['id' => $x->uuid, 'code' => $x->code, 'name' => $x->name, 'name_bn' => $x->name_bn, 'status' => $x->status, 'course_ids' => $x->course_ids, 'defaults' => $x->defaults,
            'exams' => Exam::query()->where('category_id', $x->id)->count()];
    }

    public function saveCategory(string $companyUuid, ?string $uuid, array $in): array
    {
        $c = $this->exams->company($companyUuid, 'education.exam.settings');
        $x = $uuid ? (ExamCategory::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first() ?: throw new RuleViolation('not_found', 'Category not found.', 404)) : new ExamCategory(['company_id' => $c->id]);
        $name = $this->text($in['name'] ?? ($x->name ?? ''), 120, true, 'Name');
        $code = strtoupper($this->text($in['code'] ?? ($x->code ?: preg_replace('/[^A-Za-z0-9]+/', '-', $name)), 30, true, 'Code'));
        if (ExamCategory::query()->where(['company_id' => $c->id, 'code' => $code])->when($x->exists, fn ($q) => $q->where('id', '!=', $x->id))->exists()) {
            throw new RuleViolation('duplicate_code', 'This category code is already used.', 422);
        }
        $defaults = null;
        if (isset($in['defaults']) && is_array($in['defaults'])) {
            $p = $in['defaults']['pass_percent'] ?? null;
            if ($p !== null && $p !== '' && (! is_numeric($p) || $p < 0 || $p > 100)) {
                throw new RuleViolation('invalid_pass', 'Default pass percentage must be between 0 and 100.', 422);
            }
            $defaults = array_filter(['pass_percent' => $p === '' ? null : $p, 'components' => $in['defaults']['components'] ?? null], fn ($v) => $v !== null);
        }
        $x->fill(['name' => $name, 'name_bn' => $this->text($in['name_bn'] ?? ($x->name_bn ?? ''), 120, false, 'Bangla name'), 'code' => $code, 'sort_order' => (int) ($in['sort_order'] ?? $x->sort_order ?? 100),
            'course_ids' => array_key_exists('courses', $in) ? $this->courseIds($c, $in['courses']) : $x->course_ids, 'defaults' => array_key_exists('defaults', $in) ? ($defaults ?: null) : $x->defaults])->save();
        $this->log($uuid ? 'education.exam_category.updated' : 'education.exam_category.created', $c, 'exam_category', $x->uuid, ['name' => $x->name]);

        return $this->presentCategory($x);
    }

    public function archiveCategory(string $companyUuid, string $uuid, bool $archive): array
    {
        $c = $this->exams->company($companyUuid, 'education.exam.settings');
        $x = ExamCategory::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first() ?: throw new RuleViolation('not_found', 'Category not found.', 404);
        $x->update(['status' => $archive ? 'archived' : 'active']);
        $this->log('education.exam_category.'.($archive ? 'archived' : 'restored'), $c, 'exam_category', $x->uuid);

        return $this->presentCategory($x);
    }

    // ------------------------------------------------------------ grading policies

    public function policies(Company $c): array
    {
        return GradingPolicy::query()->where('company_id', $c->id)->orderBy('name')->get()->map(fn ($p) => $this->presentPolicy($p))->values()->all();
    }

    private function presentPolicy(GradingPolicy $p): array
    {
        return ['id' => $p->uuid, 'name' => $p->name, 'status' => $p->status, 'is_default' => $p->is_default, 'effective_from' => $p->effective_from?->toDateString(), 'course_ids' => $p->course_ids,
            'ranges' => DB::table('edu_grading_ranges')->where('policy_id', $p->id)->orderBy('min_percent')->get()->map(fn ($r) => ['min' => (string) $r->min_percent, 'max' => (string) $r->max_percent, 'grade' => $r->grade, 'point' => $r->grade_point !== null ? (string) $r->grade_point : null, 'is_pass' => (bool) $r->is_pass])->values(),
            'exams' => Exam::query()->where('grading_policy_id', $p->id)->count()];
    }

    public function savePolicy(string $companyUuid, ?string $uuid, array $in): array
    {
        $c = $this->exams->company($companyUuid, 'education.exam.settings');
        $p = $uuid ? (GradingPolicy::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first() ?: throw new RuleViolation('not_found', 'Policy not found.', 404)) : new GradingPolicy(['company_id' => $c->id]);
        $ranges = [];
        foreach ((array) ($in['ranges'] ?? []) as $i => $r) {
            $g = $this->text($r['grade'] ?? '', 12, true, 'Grade');
            foreach (['min', 'max'] as $k) {
                if (! isset($r[$k]) || ! is_numeric($r[$k])) {
                    throw new RuleViolation('invalid_range', 'Each range needs a minimum and maximum percentage.', 422);
                }
            }
            $pt = $r['point'] ?? null;
            if ($pt !== null && $pt !== '' && (! is_numeric($pt) || $pt < 0 || $pt > 99)) {
                throw new RuleViolation('invalid_range', 'Grade point must be a number.', 422);
            }
            $ranges[] = ['min_percent' => number_format((float) $r['min'], 2, '.', ''), 'max_percent' => number_format((float) $r['max'], 2, '.', ''), 'grade' => $g, 'grade_point' => ($pt === null || $pt === '') ? null : number_format((float) $pt, 2, '.', ''), 'is_pass' => (bool) ($r['is_pass'] ?? true), 'sort_order' => ($i + 1) * 10];
        }
        if (($err = ResultCalculator::rangeError($ranges)) !== null) {
            throw new RuleViolation('invalid_ranges', $err, 422);
        }
        $eff = trim((string) ($in['effective_from'] ?? ''));
        if ($eff !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $eff)) {
            throw new RuleViolation('invalid_date', 'Effective date is not valid.', 422);
        }

        return DB::transaction(function () use ($c, $p, $in, $ranges, $eff, $uuid) {
            $p->fill(['name' => $this->text($in['name'] ?? ($p->name ?? ''), 120, true, 'Policy name'), 'effective_from' => $eff ?: null, 'is_default' => (bool) ($in['is_default'] ?? $p->is_default),
                'course_ids' => array_key_exists('courses', $in) ? $this->courseIds($c, $in['courses']) : $p->course_ids])->save();
            if ($p->is_default) {
                GradingPolicy::query()->where('company_id', $c->id)->where('id', '!=', $p->id)->update(['is_default' => false]);
            }
            DB::table('edu_grading_ranges')->where('policy_id', $p->id)->delete();
            foreach ($ranges as $r) {
                DB::table('edu_grading_ranges')->insert($r + ['policy_id' => $p->id]);
            }
            $this->log($uuid ? 'education.grading_policy.updated' : 'education.grading_policy.created', $c, 'grading_policy', $p->uuid, ['name' => $p->name, 'ranges' => count($ranges)]);

            return $this->presentPolicy($p);
        });
    }

    public function archivePolicy(string $companyUuid, string $uuid, bool $archive): array
    {
        $c = $this->exams->company($companyUuid, 'education.exam.settings');
        $p = GradingPolicy::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first() ?: throw new RuleViolation('not_found', 'Policy not found.', 404);
        $p->update(['status' => $archive ? 'archived' : 'active', 'is_default' => $archive ? false : $p->is_default]);
        $this->log('education.grading_policy.'.($archive ? 'archived' : 'restored'), $c, 'grading_policy', $p->uuid);

        return $this->presentPolicy($p);
    }
}
