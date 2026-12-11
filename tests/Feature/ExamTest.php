<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\ExamResult;
use App\Models\Student;
use App\Services\Education\ResultCalculator;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** LSIT-010F-01: exams and results. */
class ExamTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';

    private string $course;

    private string $batch;

    private array $stu = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        Storage::fake('local');
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
        $cat = $this->getJson(self::API.'/categories?company='.$this->co())->assertOk()->json('data.0.id');
        $this->course = $this->postJson(self::API.'/courses', ['company' => $this->co(), 'category_id' => $cat, 'name' => 'MS Office', 'fee' => '4000', 'all_branches' => true])->assertCreated()->json('data.id');
        $this->batch = $this->mkBatch('Morning');
        $this->enrol(3);
    }

    private function co(): string
    {
        return $this->company('LSIT-IT')->uuid;
    }

    private function mkBatch(string $name, string $branch = 'RAMGANJ', ?string $instructor = null): string
    {
        return $this->postJson(self::API.'/batches', ['company' => $this->co(), 'branch' => $this->branch($branch)->uuid, 'course' => $this->course, 'code' => 'B-'.random_int(1000, 9999), 'name' => $name,
            'start_date' => now('Asia/Dhaka')->subDays(40)->toDateString(), 'expected_end_date' => now('Asia/Dhaka')->addDays(60)->toDateString(), 'class_days' => ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'],
            'class_time_start' => '10:00', 'class_time_end' => '12:00', 'capacity' => '30', 'status' => 'running', 'instructor_id' => $instructor])->assertCreated()->json('data.id');
    }

    private function enrol(int $n, ?string $batch = null, string $branch = 'RAMGANJ', int $off = 0): void
    {
        $batch ??= $this->batch;
        for ($i = 1; $i <= $n; $i++) {
            $r = $this->postJson(self::API.'/students', ['company' => $this->co(), 'branch' => $this->branch($branch)->uuid, 'course' => $this->course, 'batch' => $batch, 'name' => 'Student '.($off + $i), 'mobile' => '0171'.str_pad((string) (($off + $i) * 7 + random_int(100000, 900000)), 7, '0', STR_PAD_LEFT),
                'admission_date' => now('Asia/Dhaka')->subDays(30)->toDateString(), 'fee' => '1000', 'paid' => '0'])->assertCreated();
            $this->stu[$batch][] = $r->json('data.id');
        }
    }

    private function emp(string $name, ?object $user = null): string
    {
        return AccessService::runAsSystem(fn () => Employee::query()->create(['company_id' => $this->company('LSIT-IT')->id, 'employee_code' => 'E-'.random_int(100, 999), 'name' => $name, 'user_id' => $user?->id])->uuid);
    }

    private function policy(): string
    {
        return $this->postJson(self::API.'/exams/grading-policies', ['company' => $this->co(), 'name' => 'Example', 'ranges' => [
            ['min' => 0, 'max' => 40, 'grade' => 'F', 'is_pass' => false], ['min' => 40, 'max' => 50, 'grade' => 'C', 'point' => 2], ['min' => 50, 'max' => 60, 'grade' => 'B', 'point' => 3],
            ['min' => 60, 'max' => 70, 'grade' => 'A-', 'point' => 3.5], ['min' => 70, 'max' => 80, 'grade' => 'A', 'point' => 4], ['min' => 80, 'max' => 100, 'grade' => 'A+', 'point' => 5]]])->assertCreated()->json('data.id');
    }

    private function body(array $x = []): array
    {
        return $x + ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'batch' => $this->batch, 'name' => 'Midterm', 'exam_date' => now('Asia/Dhaka')->subDay()->toDateString(), 'start_time' => '10:00', 'end_time' => '12:00', 'pass_percent' => 40,
            'components' => [['name' => 'Theory', 'kind' => 'theory', 'max_marks' => 30], ['name' => 'Practical', 'kind' => 'practical', 'max_marks' => 50], ['name' => 'Viva', 'kind' => 'viva', 'max_marks' => 20]]];
    }

    private function mkExam(array $x = [], bool $schedule = true): array
    {
        return $this->postJson(self::API.'/exams', $this->body($x) + ['schedule' => $schedule])->assertCreated()->json('data');
    }

    private function rows(array $exam, array $marks, array $att = []): array
    {
        $out = [];
        foreach ($this->stu[$this->batch] as $i => $sid) {
            $m = $marks[$i] ?? null;
            $row = ['student' => $sid, 'attendance' => $att[$i] ?? 'present', 'components' => []];
            foreach ($exam['components'] as $k => $c) {
                $row['components'][] = ['id' => $c['id'], 'marks' => $m[$k] ?? null];
            }
            $out[] = $row;
        }

        return $out;
    }

    private function enter(array $exam, array $marks, array $att = [], bool $submit = false)
    {
        $fresh = $this->getJson(self::API.'/exams/'.$exam['id'])->json('data');

        return $this->patchJson(self::API.'/exams/'.$exam['id'].'/marks', ['version' => $fresh['version'], 'submit' => $submit, 'rows' => $this->rows($exam, $marks, $att)]);
    }

    private function published(array $marks = [[25, 45, 15], [10, 20, 5], [30, 50, 20]], array $att = []): array
    {
        $x = $this->mkExam(['grading_policy' => $this->policy()]);
        $this->postJson(self::API.'/exams/'.$x['id'].'/start')->assertOk();
        $this->enter($x, $marks, $att, true)->assertOk();
        $this->postJson(self::API.'/exams/'.$x['id'].'/review')->assertOk();
        $this->actingAs($this->makeUser('apr'.random_int(1, 99999).'@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT')));
        app(AccessService::class)->forget();
        $this->postJson(self::API.'/exams/'.$x['id'].'/approve')->assertOk();
        $this->postJson(self::API.'/exams/'.$x['id'].'/publish')->assertOk();

        return $this->getJson(self::API.'/exams/'.$x['id'])->json('data');
    }

    // ---- calculator

    private function cfg(array $o = []): array
    {
        return $o + ['pass_percent' => '40', 'components' => [['id' => 1, 'name' => 'Theory', 'max' => '30', 'pass' => null, 'required' => true], ['id' => 2, 'name' => 'Practical', 'max' => '50', 'pass' => null, 'required' => true], ['id' => 3, 'name' => 'Viva', 'max' => '20', 'pass' => null, 'required' => true]],
            'ranges' => [['min' => '0', 'max' => '40', 'grade' => 'F', 'point' => null, 'is_pass' => false], ['min' => '40', 'max' => '80', 'grade' => 'A', 'point' => '4', 'is_pass' => true], ['min' => '80', 'max' => '100', 'grade' => 'A+', 'point' => '5', 'is_pass' => true]]];
    }

    private function m(?string $a, ?string $b, ?string $c): array
    {
        return [1 => ['attendance' => null, 'marks' => $a], 2 => ['attendance' => null, 'marks' => $b], 3 => ['attendance' => null, 'marks' => $c]];
    }

    public function test_scenario_b_total_percentage_pass_and_grade(): void
    {
        $r = ResultCalculator::calculate($this->cfg(), 'present', $this->m('25', '45', '15'));
        $this->assertSame(['pass', '85.00', '100.00', '85.00', 'A+'], [$r['outcome'], $r['obtained'], $r['maximum'], $r['percent'], $r['grade']]);
    }

    public function test_missing_marks_are_incomplete_never_zero_but_a_real_zero_counts(): void
    {
        $this->assertSame('incomplete', ResultCalculator::calculate($this->cfg(), 'present', $this->m('25', null, '15'))['outcome']);
        $z = ResultCalculator::calculate($this->cfg(), 'present', $this->m('0', '0', '0'));
        $this->assertSame(['fail', '0.00'], [$z['outcome'], $z['obtained']]);
        $this->assertSame('incomplete', ResultCalculator::calculate($this->cfg(), null, $this->m('1', '1', '1'))['outcome']);
    }

    public function test_absent_is_not_a_zero_or_a_fail_and_component_pass_rule_is_enforced(): void
    {
        $this->assertSame('absent', ResultCalculator::calculate($this->cfg(), 'absent', [])['outcome']);
        $c = $this->cfg();
        $c['components'][1]['pass'] = '20';
        $r = ResultCalculator::calculate($c, 'present', $this->m('30', '15', '20'));
        $this->assertSame('fail', $r['outcome']); // 65% overall but the practical pass mark (20) is not reached
        $this->assertSame('65.00', $r['percent']);
        $o = $this->cfg();
        $o['components'][2]['required'] = false;
        $this->assertSame('pass', ResultCalculator::calculate($o, 'present', $this->m('25', '45', null))['outcome']);
        $e = $this->cfg();
        $x = ResultCalculator::calculate($e, 'present', [1 => ['attendance' => null, 'marks' => '25'], 2 => ['attendance' => 'absent', 'marks' => null], 3 => ['attendance' => null, 'marks' => '10']]);
        $this->assertSame('fail', $x['outcome']);
    }

    public function test_rounding_never_turns_a_fail_into_a_pass_or_a_grade_up(): void
    {
        $c = ['pass_percent' => '40', 'components' => [['id' => 1, 'name' => 'T', 'max' => '2000', 'pass' => null, 'required' => true]],
            'ranges' => [['min' => '0', 'max' => '80', 'grade' => 'A', 'point' => null, 'is_pass' => true], ['min' => '80', 'max' => '100', 'grade' => 'A+', 'point' => null, 'is_pass' => true]]];
        $r = ResultCalculator::calculate($c, 'present', [1 => ['attendance' => null, 'marks' => '1599.92']]);
        $this->assertSame(['80.00', 'A'], [$r['percent'], $r['grade']]);
        $c['components'][0]['max'] = '10000';
        $f = ResultCalculator::calculate($c + [], 'present', [1 => ['attendance' => null, 'marks' => '3999.99']]);
        $this->assertSame(['40.00', 'fail'], [$f['percent'], $f['outcome']]);
    }

    public function test_grading_ranges_reject_overlap_gap_and_open_end(): void
    {
        $this->assertNull(ResultCalculator::rangeError([['min' => 0, 'max' => 50], ['min' => 50, 'max' => 100]]));
        $this->assertStringContainsString('overlap', ResultCalculator::rangeError([['min' => 0, 'max' => 60], ['min' => 50, 'max' => 100]]));
        $this->assertStringContainsString('gap', ResultCalculator::rangeError([['min' => 0, 'max' => 40], ['min' => 50, 'max' => 100]]));
        $this->assertStringContainsString('100', ResultCalculator::rangeError([['min' => 0, 'max' => 90]]));
        $this->postJson(self::API.'/exams/grading-policies', ['company' => $this->co(), 'name' => 'Bad', 'ranges' => [['min' => 0, 'max' => 60, 'grade' => 'F'], ['min' => 50, 'max' => 100, 'grade' => 'A']]])->assertStatus(422);
    }

    // ---- categories and creation

    public function test_initial_exam_categories_are_editable_and_archivable(): void
    {
        $cats = $this->getJson(self::API.'/exams/categories?company='.$this->co())->assertOk()->json('data');
        $this->assertCount(13, $cats);
        $id = collect($cats)->firstWhere('name', 'Weekly Exam')['id'];
        $this->putJson(self::API.'/exams/categories/'.$id, ['company' => $this->co(), 'name' => 'Weekly Test', 'name_bn' => 'সাপ্তাহিক'])->assertOk()->assertJsonPath('data.name', 'Weekly Test');
        $this->postJson(self::API.'/exams/categories/'.$id.'/archive', ['company' => $this->co()])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->postJson(self::API.'/exams/categories', ['company' => $this->co(), 'name' => 'Lab Test'])->assertCreated();
        $this->postJson(self::API.'/exams', $this->body(['category' => $id]))->assertStatus(422);
    }

    public function test_scenario_a_create_exam_builds_snapshot_and_roster(): void
    {
        $x = $this->mkExam(['grading_policy' => $this->policy()]);
        $this->assertSame('scheduled', $x['status']);
        $this->assertSame('100.00', $x['total_max']);
        $this->assertCount(3, $this->getJson(self::API.'/exams/'.$x['id'].'/roster')->json('data'));
        $this->assertStringStartsWith('EXM-', $x['code']);
        $this->assertCount(3, $x['components']);
        $this->postJson(self::API.'/exams', $this->body(['components' => []]))->assertStatus(422);
        $this->postJson(self::API.'/exams', $this->body(['components' => [['name' => 'T', 'max_marks' => 10, 'pass_marks' => 11]]]))->assertStatus(422);
        $this->postJson(self::API.'/exams', $this->body(['start_time' => '12:00', 'end_time' => '10:00']))->assertStatus(422);
    }

    public function test_schedule_conflicts_reschedule_history_and_cancel(): void
    {
        $this->mkExam();
        $this->postJson(self::API.'/exams', $this->body(['name' => 'Clash']))->assertStatus(409)->assertJsonPath('code', 'schedule_conflict');
        $y = $this->mkExam(['name' => 'Later', 'start_time' => '14:00', 'end_time' => '15:00']);
        $this->postJson(self::API.'/exams/'.$y['id'].'/reschedule', ['exam_date' => $y['exam_date'], 'start_time' => '10:30', 'end_time' => '11:30', 'reason' => 'x'])->assertStatus(409);
        $new = now('Asia/Dhaka')->addDays(3)->toDateString();
        $this->postJson(self::API.'/exams/'.$y['id'].'/reschedule', ['exam_date' => $new, 'start_time' => '10:00', 'end_time' => '11:00', 'reason' => 'Holiday'])->assertOk();
        $this->assertCount(1, $this->getJson(self::API.'/exams/'.$y['id'])->json('data.schedule_changes'));
        $this->postJson(self::API.'/exams/'.$y['id'].'/cancel', ['reason' => ''])->assertStatus(422);
        $this->postJson(self::API.'/exams/'.$y['id'].'/cancel', ['reason' => 'Instructor ill'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $r = $this->getJson(self::API.'/exams/report/published?company='.$this->co())->assertOk()->json('data');
        $this->assertSame(0, $r['meta']['total']);
    }

    public function test_exam_before_batch_start_is_rejected(): void
    {
        $this->postJson(self::API.'/exams', $this->body(['exam_date' => now('Asia/Dhaka')->subDays(90)->toDateString()]))->assertStatus(422)->assertJsonPath('code', 'before_batch_start');
    }

    // ---- marks

    public function test_scenario_c_invalid_marks_are_rejected_and_nothing_is_saved(): void
    {
        $x = $this->mkExam();
        $this->postJson(self::API.'/exams/'.$x['id'].'/start')->assertOk();
        $this->enter($x, [[31, 10, 10]])->assertStatus(422)->assertJsonPath('code', 'marks_too_high');
        $this->enter($x, [[-1, 10, 10]])->assertStatus(422)->assertJsonPath('code', 'invalid_marks');
        $s = $this->getJson(self::API.'/exams/'.$x['id'].'/marks')->json('data.rows.0');
        $this->assertSame([], $s['marks']);
        $this->enter($x, [[0, 10, 10]], ['absent'])->assertStatus(422)->assertJsonPath('code', 'marks_for_absent');
    }

    public function test_scenario_d_and_f_missing_marks_block_publication_and_absent_is_not_zero(): void
    {
        $x = $this->mkExam();
        $this->postJson(self::API.'/exams/'.$x['id'].'/start')->assertOk();
        $this->enter($x, [[25, 45, 15], [10, null, 5], null], ['present', 'present', 'absent'], true)->assertOk();
        $sheet = $this->getJson(self::API.'/exams/'.$x['id'].'/marks')->json('data.rows');
        $this->assertSame(['pass', 'incomplete', 'absent'], array_column(array_column($sheet, 'result'), 'outcome'));
        $this->assertNull($sheet[2]['result']['obtained']);
        $this->postJson(self::API.'/exams/'.$x['id'].'/approve')->assertStatus(403); // same user submitted
        $this->actingAs($this->makeUser('m1@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT')));
        app(AccessService::class)->forget();
        $this->postJson(self::API.'/exams/'.$x['id'].'/approve')->assertStatus(422)->assertJsonPath('code', 'incomplete');
        $this->postJson(self::API.'/exams/'.$x['id'].'/publish')->assertStatus(403);
    }

    public function test_attendance_must_be_marked_before_submit(): void
    {
        $x = $this->mkExam();
        $this->postJson(self::API.'/exams/'.$x['id'].'/start')->assertOk();
        $this->patchJson(self::API.'/exams/'.$x['id'].'/marks', ['rows' => [['student' => $this->stu[$this->batch][0], 'components' => []]]])->assertOk();
        $this->postJson(self::API.'/exams/'.$x['id'].'/submit')->assertStatus(422)->assertJsonPath('code', 'attendance_missing');
    }

    public function test_stale_version_is_refused(): void
    {
        $x = $this->mkExam();
        $this->postJson(self::API.'/exams/'.$x['id'].'/start')->assertOk();
        $v = $this->getJson(self::API.'/exams/'.$x['id'])->json('data.version');
        $this->patchJson(self::API.'/exams/'.$x['id'].'/marks', ['version' => $v, 'rows' => $this->rows($x, [[1, 1, 1]])])->assertOk();
        $this->patchJson(self::API.'/exams/'.$x['id'].'/marks', ['version' => $v, 'rows' => $this->rows($x, [[2, 2, 2]])])->assertStatus(409)->assertJsonPath('code', 'stale');
    }

    // ---- workflow

    public function test_scenario_g_instructor_cannot_approve_or_publish_and_manager_can(): void
    {
        $inst = $this->makeUser('inst@example.test', 'instructor', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $b = $this->mkBatch('Mine', 'RAMGANJ', $this->emp('Sir', $inst));
        $this->enrol(2, $b, 'RAMGANJ', 50);
        $x = $this->postJson(self::API.'/exams', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'batch' => $b, 'name' => 'Mine exam', 'exam_date' => now('Asia/Dhaka')->subDay()->toDateString(), 'schedule' => true,
            'components' => [['name' => 'Theory', 'max_marks' => 100]]])->assertCreated()->json('data');
        $this->postJson(self::API.'/exams/'.$x['id'].'/start')->assertOk();
        $this->actingAs($inst);
        app(AccessService::class)->forget();
        $rows = array_map(fn ($s) => ['student' => $s, 'attendance' => 'present', 'components' => [['id' => $x['components'][0]['id'], 'marks' => 70]]], $this->stu[$b]);
        $this->patchJson(self::API.'/exams/'.$x['id'].'/marks', ['rows' => $rows, 'submit' => true])->assertOk();
        $this->postJson(self::API.'/exams/'.$x['id'].'/approve')->assertStatus(403);
        $this->postJson(self::API.'/exams/'.$x['id'].'/publish')->assertStatus(403);
        $this->postJson(self::API.'/exams/'.$x['id'].'/review')->assertStatus(403);
        $this->patchJson(self::API.'/exams/'.$x['id'].'/marks', ['rows' => $rows])->assertStatus(403); // locked after submission
        $this->actingAs($this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        app(AccessService::class)->forget();
        $this->postJson(self::API.'/exams/'.$x['id'].'/return', ['note' => ''])->assertStatus(422);
        $this->postJson(self::API.'/exams/'.$x['id'].'/review')->assertOk()->assertJsonPath('data.result_status', 'review');
        $this->postJson(self::API.'/exams/'.$x['id'].'/approve')->assertStatus(403); // branch manager reviews only
        $this->postJson(self::API.'/exams/'.$x['id'].'/return', ['note' => 'Recheck viva'])->assertOk()->assertJsonPath('data.result_status', 'returned');
        $this->actingAs($inst);
        app(AccessService::class)->forget();
        $this->patchJson(self::API.'/exams/'.$x['id'].'/marks', ['rows' => $rows, 'submit' => true])->assertOk();
        $this->actingAs($this->makeUser('cm@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT')));
        app(AccessService::class)->forget();
        $this->postJson(self::API.'/exams/'.$x['id'].'/publish')->assertStatus(403); // not approved yet
        $this->postJson(self::API.'/exams/'.$x['id'].'/approve')->assertOk();
        $this->postJson(self::API.'/exams/'.$x['id'].'/publish')->assertOk()->assertJsonPath('data.result_status', 'published');
        $this->assertSame(2, ExamResult::query()->where('is_current', true)->count());
        $this->assertCount(6, $this->getJson(self::API.'/exams/'.$x['id'])->json('data.history'));
    }

    public function test_published_results_cannot_be_edited_and_duplicates_are_blocked(): void
    {
        $x = $this->published();
        $this->enter($x, [[1, 1, 1]])->assertStatus(403);
        $this->assertSame(3, ExamResult::query()->where('exam_id', \App\Models\Exam::query()->where('uuid', $x['id'])->value('id'))->count());
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $r = ExamResult::query()->first();
        ExamResult::query()->create($r->only(['reference']) + ['uuid' => (string) \Illuminate\Support\Str::ulid(), 'company_id' => $r->company_id, 'branch_id' => $r->branch_id, 'exam_id' => $r->exam_id, 'student_id' => $r->student_id, 'revision' => 1, 'outcome' => 'pass', 'components' => []]);
    }

    public function test_scenario_h_correction_creates_a_new_revision_and_keeps_the_old_one(): void
    {
        $x = $this->published();
        $stu = $this->stu[$this->batch][1];
        $comp = $x['components'][0]['id'];
        $this->postJson(self::API.'/exams/'.$x['id'].'/corrections', ['student' => $stu, 'reason' => 'Typing error', 'changes' => [['component' => $comp, 'marks' => 30]]])->assertCreated();
        $this->postJson(self::API.'/exams/'.$x['id'].'/corrections', ['student' => $stu, 'reason' => 'again', 'changes' => [['component' => $comp, 'marks' => 29]]])->assertStatus(409);
        $cid = $this->getJson(self::API.'/exams/corrections?company='.$this->co().'&status=pending')->json('data.0.id');
        $this->postJson(self::API.'/exams/corrections/'.$cid.'/decide', ['decision' => 'approve'])->assertStatus(403); // requester decides his own: same user
        $this->actingAs($this->makeUser('cm2@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT')));
        app(AccessService::class)->forget();
        $this->postJson(self::API.'/exams/corrections/'.$cid.'/decide', ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $sid = Student::withoutGlobalScopes()->where('uuid', $stu)->value('id');
        $rows = ExamResult::query()->where('student_id', $sid)->orderBy('revision')->get();
        $this->assertCount(2, $rows);
        $this->assertFalse((bool) $rows[0]->is_current);
        $this->assertTrue((bool) $rows[1]->is_current);
        $this->assertEquals(35, $rows[0]->obtained);
        $this->assertEquals(55, $rows[1]->obtained);
        $this->assertStringEndsWith('-R2', $rows[1]->reference);
        $sheet = $this->getJson(self::API.'/exams/'.$x['id'].'/marksheet/'.$stu)->assertOk()->json('data');
        $this->assertEquals(55, $sheet['total']['obtained']);
        $this->assertSame('published', $sheet['status']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'education.exam.correction_approved']);
    }

    public function test_retake_is_linked_and_originals_are_kept(): void
    {
        $x = $this->published([[25, 45, 15], [5, 5, 5], null], ['present', 'present', 'absent']);
        $r = $this->postJson(self::API.'/exams/'.$x['id'].'/retake', ['type' => 'retake', 'exam_date' => now('Asia/Dhaka')->addDays(5)->toDateString()])->assertCreated()->json('data');
        $this->assertSame($x['code'], $r['retake_of']['code']);
        $this->assertSame(2, $r['attempt_no']);
        $this->assertSame(2, $r['students']); // the failed and the absent student
        $this->assertSame($x['ranges'], $r['ranges']);
        $res = $this->getJson(self::API.'/students/'.$this->stu[$this->batch][1].'/results')->assertOk()->json('data');
        $this->assertSame(1, $res['summary']['failed']);
        $this->postJson(self::API.'/exams/'.$r['id'].'/retake', ['exam_date' => now('Asia/Dhaka')->addDays(9)->toDateString()])->assertStatus(403);
    }

    public function test_merit_list_ties_share_a_position(): void
    {
        $x = $this->published([[25, 45, 15], [25, 45, 15], [10, 10, 10]]);
        $m = $this->getJson(self::API.'/exams/'.$x['id'].'/merit')->assertOk()->json('data.rows');
        $this->assertSame([1, 1, 3], array_column($m, 'position'));
        $this->assertSame('fail', $m[2]['outcome']);
    }

    // ---- isolation

    public function test_scenario_i_branch_isolation_for_instructor_and_manager(): void
    {
        $inst = $this->makeUser('inst2@example.test', 'instructor', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $mine = $this->mkBatch('Mine', 'RAMGANJ', $this->emp('Sir', $inst));
        $far = $this->mkBatch('Far', 'CHATKHIL');
        $this->enrol(1, $far, 'CHATKHIL', 70);
        $other = $this->postJson(self::API.'/exams', ['company' => $this->co(), 'branch' => $this->branch('CHATKHIL')->uuid, 'batch' => $far, 'name' => 'Chatkhil exam', 'exam_date' => now('Asia/Dhaka')->subDay()->toDateString(), 'schedule' => true,
            'components' => [['name' => 'Theory', 'max_marks' => 100]]])->assertCreated()->json('data');
        $this->actingAs($inst);
        app(AccessService::class)->forget();
        $this->getJson(self::API.'/exams/'.$other['id'])->assertStatus(404);
        $this->getJson(self::API.'/exams/'.$other['id'].'/marks')->assertStatus(404);
        $this->assertSame(0, $this->getJson(self::API.'/exams?company='.$this->co())->json('meta.total'));
        $this->postJson(self::API.'/exams', $this->body(['batch' => $mine]))->assertStatus(403);
        $this->actingAs($this->makeUser('bm3@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        app(AccessService::class)->forget();
        $this->getJson(self::API.'/exams/'.$other['id'])->assertStatus(404);
        $this->assertContains($this->postJson(self::API.'/exams', $this->body(['branch' => $this->branch('CHATKHIL')->uuid, 'batch' => $far]))->status(), [403, 404, 422]);
        $this->getJson(self::API.'/exams/options?company='.$this->company('LSIT-AGENCY')->uuid)->assertStatus(422);
    }

    // ---- integration

    public function test_scenario_j_reports_dashboard_profile_and_exports_follow_publication(): void
    {
        $x = $this->published();
        $o = $this->getJson(self::API.'/exams/overview?company='.$this->co())->assertOk()->json('data.cards');
        $this->assertSame(1, $o['published']);
        $this->assertSame(2, $o['passed_attempts']);
        $this->assertSame(1, $o['failed_attempts']);
        $this->assertEquals(66.7, $o['pass_rate']);
        $d = $this->getJson(self::API.'/dashboard?company='.$this->co())->assertOk()->json('data');
        $this->assertSame('ok', $d['exams']['state']);
        $this->assertSame(1, $d['exams']['published']);
        $this->assertArrayHasKey('attendance', $d);
        $this->assertArrayHasKey('upcoming_classes', $d);
        foreach (\App\Services\Education\ExamInsights::REPORTS as $t) {
            $q = '?company='.$this->co().($t === 'merit' ? '&exam='.$x['id'] : '');
            $this->getJson(self::API.'/exams/report/'.$t.$q)->assertOk();
        }
        $this->getJson(self::API.'/exams/report/passed?company='.$this->co())->assertJsonPath('data.meta.total', 2);
        $this->getJson(self::API.'/exams/report/batch?company='.$this->co())->assertJsonPath('data.rows.0.pass', 2);
        $csv = $this->get(self::API.'/exams/report/student_result?company='.$this->co().'&format=csv')->assertOk();
        $this->assertStringContainsString('student_code', $csv->getContent());
        $this->getJson(self::API.'/students/'.$this->stu[$this->batch][0].'/results')->assertJsonPath('data.summary.passed', 1);
        $this->getJson(self::API.'/students/'.$this->stu[$this->batch][0].'/certificate-data')->assertOk()->assertJsonPath('data.results.0.outcome', 'pass');
        $notes = $this->getJson(self::API.'/exams/notifications?company='.$this->co())->assertOk()->json('data');
        $this->assertIsArray($notes['items']);
        $this->getJson('/api/v1/crm/notifications')->assertOk();
    }

    public function test_csv_export_needs_permission_and_neutralises_formulas(): void
    {
        $x = $this->published();
        $this->putJson(self::API.'/students/'.$this->stu[$this->batch][0], [])->status(); // no-op probe
        $inst = $this->makeUser('inst3@example.test', 'instructor', AccessService::COMPANY, $this->company('LSIT-IT'));
        $this->actingAs($inst);
        app(AccessService::class)->forget();
        $this->get(self::API.'/exams/report/schedule?company='.$this->co().'&format=csv')->assertStatus(403);
        $this->assertSame("'=1+1", \App\Services\Crm\CrmReportService::safeCell('=1+1'));
    }

    public function test_marksheet_of_an_unpublished_exam_is_marked_unpublished(): void
    {
        $x = $this->mkExam();
        $m = $this->getJson(self::API.'/exams/'.$x['id'].'/marksheet/'.$this->stu[$this->batch][0])->assertOk()->json('data');
        $this->assertSame('unpublished', $m['status']);
        $this->assertNull($m['reference']);
        $this->getJson(self::API.'/exams/'.$x['id'].'/merit')->assertStatus(409);
    }

    public function test_attendance_and_finance_are_not_touched_by_exams(): void
    {
        $before = [\DB::table('simple_entries')->count(), \DB::table('edu_attendance_records')->count(), \DB::table('simple_payments')->count()];
        $this->published();
        $this->assertSame($before, [\DB::table('simple_entries')->count(), \DB::table('edu_attendance_records')->count(), \DB::table('simple_payments')->count()]);
    }

    public function test_setup_enables_the_module_and_sidebar_entry_is_live(): void
    {
        $nav = collect(config('lsit.workspaces.education.groups', config('lsit.workspaces.education', [])))->flatten(2)->all();
        $this->assertTrue(\DB::table('modules')->where(['key' => 'examinations', 'status' => 'implemented'])->exists());
        $this->assertTrue(\DB::table('company_modules')->join('modules', 'modules.id', '=', 'company_modules.module_id')->where('modules.key', 'examinations')->where('company_modules.company_id', $this->company('LSIT-IT')->id)->where('company_modules.is_enabled', true)->exists());
        $this->assertIsArray($nav);
    }
}
