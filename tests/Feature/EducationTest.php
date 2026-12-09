<?php

namespace Tests\Feature;

use App\Models\CourseCategory;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 10A: education workspace foundation (categories, courses, batches, dashboard, isolation). */
class EducationTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function co(): string
    {
        return $this->company('LSIT-IT')->uuid;
    }

    private function cat(string $name = 'Microsoft Office'): string
    {
        return $this->getJson(self::API.'/categories?company='.$this->co().'&q='.urlencode($name))->assertOk()->json('data.0.id');
    }

    private function course(array $extra = [])
    {
        return $this->postJson(self::API.'/courses', $extra + ['company' => $this->co(), 'category_id' => $this->cat(), 'code' => 'MS-101', 'name' => 'MS Office Basic', 'fee' => '4500.50', 'duration_value' => '3', 'duration_unit' => 'months']);
    }

    private function batch(string $course, string $branchCode = 'RAMGANJ', array $extra = [])
    {
        return $this->postJson(self::API.'/batches', $extra + ['company' => $this->co(), 'branch' => $this->branch($branchCode)->uuid, 'course' => $course, 'code' => 'B-'.random_int(100, 999), 'name' => 'Morning',
            'start_date' => '2026-02-01', 'expected_end_date' => '2026-05-01', 'class_days' => ['sat', 'mon'], 'class_time_start' => '10:00', 'class_time_end' => '12:00', 'capacity' => '30']);
    }

    public function test_course_code_is_created_automatically_in_serial(): void
    {
        $cat = $this->getJson(self::API.'/categories?company='.$this->co())->assertOk()->json('data.0.id');
        $a = $this->postJson(self::API.'/courses', ['company' => $this->co(), 'name' => 'Auto One', 'category_id' => $cat, 'fee' => '1000', 'all_branches' => true])->assertCreated()->json('data.code');
        $b = $this->postJson(self::API.'/courses', ['company' => $this->co(), 'name' => 'Auto Two', 'category_id' => $cat, 'fee' => '1000', 'all_branches' => true, 'code' => ''])->assertCreated()->json('data.code');
        $this->assertSame(str_pad((string) ((int) $a + 1), 4, '0', STR_PAD_LEFT), $b);
    }

    public function test_initial_categories_exist_only_for_authorised_education_companies_and_are_editable(): void
    {
        $names = collect($this->getJson(self::API.'/categories?company='.$this->co())->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Digital Marketing', 'Graphics Design', 'Microsoft Office', 'Other Courses'], $names);
        $mp = CourseCategory::withoutGlobalScopes()->where('company_id', $this->company('MOBILE-POINT')->id)->pluck('name')->sort()->values()->all();
        $this->assertSame(['Mobile Servicing', 'Other Courses', 'Practical Training', 'Software and Flashing'], $mp);
        $this->assertSame(0, CourseCategory::withoutGlobalScopes()->where('company_id', $this->company('LSIT-AGENCY')->id)->count());
        $id = $this->cat('Graphics Design');
        $this->putJson(self::API."/categories/$id", ['name' => 'Graphic Design', 'name_bn' => 'গ্রাফিক ডিজাইন'])->assertOk()->assertJsonPath('data.name', 'Graphic Design');
        $this->postJson(self::API.'/categories', ['company' => $this->co(), 'name' => 'Graphic Design'])->assertStatus(409)->assertJsonPath('code', 'duplicate');
        $this->postJson(self::API.'/categories', ['company' => $this->co(), 'name' => 'Web Development', 'name_bn' => 'ওয়েব ডেভেলপমেন্ট'])->assertCreated();
        $this->postJson(self::API."/categories/$id/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->postJson(self::API."/categories/$id/restore")->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_course_crud_exact_fee_validation_and_archive_rules(): void
    {
        $id = $this->course()->assertCreated()->assertJsonPath('data.fee', '4500.50')->json('data.id');
        $this->course()->assertStatus(409)->assertJsonPath('code', 'duplicate');
        $this->course(['code' => 'X1', 'fee' => '-5'])->assertStatus(422)->assertJsonPath('code', 'invalid_fee');
        $this->course(['code' => 'X2', 'duration_value' => '0'])->assertStatus(422)->assertJsonPath('code', 'invalid_duration');
        $this->course(['code' => 'X3', 'all_branches' => false, 'branches' => []])->assertStatus(422)->assertJsonPath('code', 'branches_required');
        $this->putJson(self::API."/courses/$id", ['fee' => '5000'])->assertOk()->assertJsonPath('data.fee', '5000.00');
        $b = $this->batch($id)->assertCreated()->json('data.id');
        $this->putJson(self::API."/batches/$b", ['status' => 'running'])->assertOk();
        $this->postJson(self::API."/courses/$id/archive")->assertStatus(409)->assertJsonPath('code', 'course_in_use');
        $this->putJson(self::API."/batches/$b", ['status' => 'completed'])->assertOk();
        $this->postJson(self::API."/courses/$id/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->getJson(self::API.'/courses?company='.$this->co().'&status=archived')->assertJsonPath('meta.total', 1);
    }

    public function test_batch_rules_branch_applicability_dates_and_instructor(): void
    {
        $c = $this->course(['all_branches' => false, 'branches' => [$this->branch('RAMGANJ')->uuid]])->assertCreated()->json('data.id');
        $this->batch($c, 'CHATKHIL')->assertStatus(422)->assertJsonPath('code', 'course_not_offered');
        $this->batch($c, 'RAMGANJ', ['expected_end_date' => '2026-01-01'])->assertStatus(422)->assertJsonPath('code', 'invalid_dates');
        $this->batch($c, 'RAMGANJ', ['class_days' => ['xyz']])->assertStatus(422)->assertJsonPath('code', 'invalid_days');
        $this->batch($c, 'RAMGANJ', ['class_time_start' => '12:00', 'class_time_end' => '10:00'])->assertStatus(422)->assertJsonPath('code', 'invalid_time');
        $this->batch($c, 'RAMGANJ', ['capacity' => '0'])->assertStatus(422)->assertJsonPath('code', 'invalid_capacity');
        $this->batch($c, 'RAMGANJ', ['instructor_id' => str_repeat('A', 26)])->assertStatus(422)->assertJsonPath('code', 'invalid_instructor');
        $b = $this->batch($c, 'RAMGANJ', ['code' => 'RG-1'])->assertCreated()->json('data.id');
        $this->batch($c, 'RAMGANJ', ['code' => 'RG-1'])->assertStatus(409);
        $this->putJson(self::API."/batches/$b", ['branch' => $this->branch('CHATKHIL')->uuid])->assertStatus(422)->assertJsonPath('code', 'branch_locked');
        $this->postJson(self::API."/batches/$b/archive")->assertOk()->assertJsonPath('data.status', 'archived');
    }

    public function test_branch_manager_sees_and_manages_only_own_branch_and_company_isolation_holds(): void
    {
        $c = $this->course()->assertCreated()->json('data.id');
        $mine = $this->batch($c, 'RAMGANJ', ['code' => 'R-1'])->assertCreated()->json('data.id');
        $other = $this->batch($c, 'CHATKHIL', ['code' => 'C-1'])->assertCreated()->json('data.id');

        $bm = $this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $this->actingAs($bm);
        $codes = collect($this->getJson(self::API.'/batches?company='.$this->co())->assertOk()->json('data'))->pluck('code')->all();
        $this->assertSame(['R-1'], $codes);
        $this->getJson(self::API."/batches/$other")->assertStatus(404);
        $this->putJson(self::API."/batches/$mine", ['name' => 'Evening'])->assertOk();
        $this->postJson(self::API.'/batches', ['company' => $this->co(), 'branch' => $this->branch('CHATKHIL')->uuid, 'course' => $c, 'code' => 'Z', 'name' => 'Z', 'start_date' => '2026-03-01'])->assertStatus(403);
        $this->postJson(self::API.'/courses', ['company' => $this->co(), 'category_id' => $this->cat(), 'code' => 'N', 'name' => 'N'])->assertStatus(403);

        $wfa = $this->makeUser('wfa@example.test', 'company_manager', AccessService::COMPANY, $this->company('WFA'));
        $this->actingAs($wfa);
        $this->getJson(self::API."/batches/$mine")->assertStatus(404);
        $this->getJson(self::API.'/dashboard?company='.$this->co())->assertStatus(422)->assertJsonPath('code', 'invalid_company');
    }

    public function test_workspace_is_off_for_companies_without_the_education_module_and_dashboard_is_honest(): void
    {
        $this->getJson(self::API.'/dashboard?company='.$this->company('LSIT-AGENCY')->uuid)->assertStatus(409)->assertJsonPath('code', 'workspace_off');
        $c = $this->course()->assertCreated()->json('data.id');
        $this->batch($c, 'RAMGANJ', ['code' => 'R-1', 'status' => 'running'])->assertCreated();
        $d = $this->getJson(self::API.'/dashboard?company='.$this->co())->assertOk()->json('data');
        $this->assertSame('count', $d['cards']['students_total']['state']);
        $this->assertSame('count', $d['cards']['leads_total']['state'], 'the CRM is on for this company, so leads are a real count');
        $this->assertSame(0, $d['cards']['leads_total']['value']);
        $this->assertTrue($d['crm']['can']['lead']);
        $this->assertSame('ok', $d['cards']['collection_total']['state']);
        $this->assertSame('0.00', $d['cards']['collection_total']['value']);
        $this->assertSame(1, $d['education']['courses_active']);
        $this->assertSame(1, $d['education']['batches_running']);
        $this->assertCount(12, $d['twelve_months']);
        $this->assertCount(2, $d['branches']);
    }

    public function test_audit_trail_is_written(): void
    {
        $this->course()->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['action' => 'education.course.created']);
    }

    public function test_ceo_overview_gets_real_education_figures_automatically(): void
    {
        $c = $this->course()->assertCreated()->json('data.id');
        $this->batch($c, 'RAMGANJ', ['code' => 'R-1', 'status' => 'running'])->assertCreated();
        $rows = collect($this->getJson('/api/v1/ceo/overview?range=all_time')->assertOk()->json('companies'));
        $it = $rows->firstWhere('code', 'LSIT-IT');
        $this->assertSame(1, $it['education']['metrics']['courses_active']);
        $this->assertSame(1, $it['education']['metrics']['batches_active']);
        $this->assertContains('attendance_rate', $it['education']['unavailable']);
        $this->assertCount(4, $it['education']['categories']);
        $this->assertNull($rows->firstWhere('code', 'LSIT-AGENCY')['education']);
    }

    public function test_sidebar_workspace_is_permission_filtered_and_global_nav_is_unchanged(): void
    {
        $me = $this->getJson('/api/v1/me')->assertOk()->json();
        $global = collect($me['navigation'])->pluck('group')->all();
        $this->assertContains('education_workspace', $global);
        $this->assertContains('accounting', $global);
        $ws = collect($me['workspaces']['education'])->flatMap(fn ($g) => $g['items'])->keyBy('key');
        $this->assertSame('/education/courses', $ws['edu_courses']['path']);
        $this->assertSame('/education/students', $ws['edu_students']['path']);
        $this->assertSame('/education/admission', $ws['edu_admission']['path']);

        $this->actingAs($this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $me = $this->getJson('/api/v1/me')->assertOk()->json();
        $keys = collect($me['workspaces']['education'])->flatMap(fn ($g) => $g['items'])->where('status', 'implemented')->pluck('key')->all();
        $this->assertContains('edu_batches', $keys);
        $this->assertNotContains('edu_categories_manage', $keys);
        $this->assertNotContains('edu_users', $keys);

        $this->actingAs($this->makeUser('wfa@example.test', 'company_manager', AccessService::COMPANY, $this->company('WFA')));
        $me = $this->getJson('/api/v1/me')->assertOk()->json();
        $this->assertSame([], $me['workspaces']['education']);
        $this->assertNotContains('education_workspace', collect($me['navigation'])->pluck('group')->all());
    }
}
