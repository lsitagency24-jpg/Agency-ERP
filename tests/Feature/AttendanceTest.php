<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\SimpleAccount;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** LSIT-010E: student attendance inside the education workspace. */
class AttendanceTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';

    private string $course;

    private string $batch;

    private string $batch2;

    private array $students = [];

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
    }

    private function co(): string
    {
        return $this->company('LSIT-IT')->uuid;
    }

    private function mkBatch(string $name, ?string $instructor = null, string $branch = 'RAMGANJ'): string
    {
        return $this->postJson(self::API.'/batches', ['company' => $this->co(), 'branch' => $this->branch($branch)->uuid, 'course' => $this->course, 'code' => 'B-'.random_int(1000, 9999), 'name' => $name,
            'start_date' => now('Asia/Dhaka')->subDays(30)->toDateString(), 'expected_end_date' => now('Asia/Dhaka')->addDays(60)->toDateString(), 'class_days' => ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'],
            'class_time_start' => '10:00', 'class_time_end' => '12:00', 'capacity' => '30', 'status' => 'running', 'instructor_id' => $instructor])->assertCreated()->json('data.id');
    }

    private function enrol(string $batch, int $n, string $branch = 'RAMGANJ', int $offset = 0): void
    {
        $acc = SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => 'Cash in Hand'])->value('uuid');
        for ($i = 1; $i <= $n; $i++) {
            $r = $this->postJson(self::API.'/students', ['company' => $this->co(), 'branch' => $this->branch($branch)->uuid, 'course' => $this->course, 'batch' => $batch, 'name' => 'Student '.($offset + $i),
                'mobile' => '0171'.str_pad((string) ($offset + $i + (int) crc32($batch) % 1000), 7, '0', STR_PAD_LEFT), 'admission_date' => now('Asia/Dhaka')->toDateString(), 'fee' => '1000', 'paid' => '0'])->assertCreated();
            $this->students[$batch][] = $r->json('data.id');
        }
    }

    private function emp(string $name, ?object $user = null): string
    {
        return AccessService::runAsSystem(fn () => Employee::query()->create(['company_id' => $this->company('LSIT-IT')->id, 'employee_code' => 'E-'.random_int(100, 999), 'name' => $name, 'user_id' => $user?->id])->uuid);
    }

    private function today(): string
    {
        return now('Asia/Dhaka')->toDateString();
    }

    private function marks(string $batch, string $status = 'present', array $override = []): array
    {
        return array_map(fn ($id) => ['student' => $id, 'status' => $override[$id] ?? $status], $this->students[$batch]);
    }

    private function take(string $batch, array $records, bool $submit = true, ?string $date = null)
    {
        return $this->postJson(self::API.'/attendance/sessions', ['batch' => $batch, 'date' => $date ?? $this->today(), 'records' => $records, 'submit' => $submit]);
    }

    public function test_roster_lists_exactly_the_active_students_of_the_batch(): void
    {
        $a = $this->mkBatch('Morning');
        $b = $this->mkBatch('Evening');
        $this->enrol($a, 3);
        $this->enrol($b, 2, 'RAMGANJ', 50);
        $r = $this->getJson(self::API.'/attendance/roster?batch='.$a.'&date='.$this->today())->assertOk()->json('data');
        $this->assertCount(3, $r['students']);
        $this->assertEqualsCanonicalizing($this->students[$a], array_column($r['students'], 'id'));
        $this->assertTrue($r['can_take']);
        $this->assertNull($r['session']);
    }

    public function test_draft_then_submit_then_duplicate_is_blocked(): void
    {
        $a = $this->mkBatch('Morning');
        $this->enrol($a, 3);
        $this->take($a, array_slice($this->marks($a), 0, 2), false)->assertCreated()->assertJsonPath('data.status', 'draft');
        $this->take($a, array_slice($this->marks($a), 0, 2), true)->assertStatus(422)->assertJsonPath('code', 'incomplete');
        $this->take($a, $this->marks($a, 'present', [$this->students[$a][0] => 'absent']), true)->assertCreated()->assertJsonPath('data.status', 'submitted');
        $this->take($a, $this->marks($a), true)->assertStatus(409)->assertJsonPath('code', 'already_submitted');
        $this->assertSame(1, \App\Models\AttendanceSession::query()->count());
        $this->assertSame(3, \App\Models\AttendanceRecord::query()->count());
    }

    public function test_future_date_is_rejected(): void
    {
        $a = $this->mkBatch('Morning');
        $this->enrol($a, 1);
        $this->take($a, $this->marks($a), true, now('Asia/Dhaka')->addDays(2)->toDateString())->assertStatus(422);
    }

    public function test_percentage_counts_late_as_attended_and_leave_is_excluded(): void
    {
        $a = $this->mkBatch('Morning');
        $this->enrol($a, 4);
        [$s1, $s2, $s3, $s4] = $this->students[$a];
        $this->take($a, $this->marks($a, 'present', [$s2 => 'absent', $s3 => 'late', $s4 => 'leave']))->assertCreated();
        $d = $this->getJson(self::API.'/attendance/dashboard?company='.$this->co())->assertOk()->json('data');
        $this->assertSame(1, $d['records']['present']);
        $this->assertSame(1, $d['records']['absent']);
        $this->assertSame(1, $d['records']['late']);
        $this->assertSame(1, $d['records']['leave']);
        $this->assertEquals(66.7, $d['rate']);
        $this->assertSame(1, $d['classes_today']);
        $this->assertSame(0, $d['pending']);
    }

    public function test_pending_counts_classes_without_submission(): void
    {
        $this->enrol($this->mkBatch('Morning'), 2);
        $d = $this->getJson(self::API.'/attendance/dashboard?company='.$this->co())->assertOk()->json('data');
        $this->assertSame(1, $d['classes_today']);
        $this->assertSame(1, $d['pending']);
        $this->assertNull($d['rate']);
    }

    public function test_instructor_sees_only_own_batches(): void
    {
        $inst = $this->makeUser('inst@example.test', 'instructor', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $mine = $this->mkBatch('Mine', $this->emp('Sir', $inst));
        $other = $this->mkBatch('Other');
        $this->enrol($mine, 2);
        $this->enrol($other, 2, 'RAMGANJ', 80);
        $this->actingAs($inst);
        app(AccessService::class)->forget();
        $o = $this->getJson(self::API.'/attendance/options?company='.$this->co())->assertOk()->json('data');
        $this->assertTrue($o['can']['take']);
        $this->assertFalse($o['can']['manage']);
        $ids = array_column(array_filter($o['batches'], fn ($b) => $b['mine']), 'id');
        $this->assertSame([$mine], $ids);
        $this->take($mine, $this->marks($mine))->assertCreated();
        $this->take($other, $this->marks($other))->assertStatus(404);
        $this->postJson(self::API.'/attendance/sessions/'.\App\Models\AttendanceSession::query()->first()->uuid.'/review', ['decision' => 'approve'])->assertStatus(403);
    }

    public function test_manager_review_and_correction_flow(): void
    {
        $inst = $this->makeUser('inst@example.test', 'instructor', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $a = $this->mkBatch('Mine', $this->emp('Sir', $inst));
        $this->enrol($a, 2);
        $this->actingAs($inst);
        app(AccessService::class)->forget();
        $sid = $this->take($a, $this->marks($a))->assertCreated()->json('data.id');
        $this->postJson(self::API.'/attendance/sessions/'.$sid.'/corrections', ['reason' => 'Wrong mark', 'changes' => [['student' => $this->students[$a][0], 'status' => 'absent']]])->assertCreated();
        $this->postJson(self::API.'/attendance/sessions/'.$sid.'/corrections', ['reason' => 'Again', 'changes' => [['student' => $this->students[$a][1], 'status' => 'absent']]])->assertStatus(409);
        $this->actingAs($this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        app(AccessService::class)->forget();
        $cid = $this->getJson(self::API.'/attendance/corrections?company='.$this->co().'&status=pending')->assertOk()->json('data.0.id');
        $this->postJson(self::API.'/attendance/corrections/'.$cid.'/decide', ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $r = $this->getJson(self::API.'/attendance/roster?batch='.$a.'&date='.$this->today())->assertOk()->json('data.students');
        $this->assertSame('absent', collect($r)->firstWhere('id', $this->students[$a][0])['status']);
        $this->postJson(self::API.'/attendance/sessions/'.$sid.'/review', ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'reviewed');
    }

    public function test_branch_manager_cannot_reach_another_branch(): void
    {
        $a = $this->mkBatch('Ramganj');
        $this->enrol($a, 1);
        $this->take($a, $this->marks($a))->assertCreated();
        $this->actingAs($this->makeUser('bm2@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('CHATKHIL')));
        app(AccessService::class)->forget();
        $this->getJson(self::API.'/attendance/roster?batch='.$a.'&date='.$this->today())->assertStatus(404);
        $this->assertSame([], $this->getJson(self::API.'/attendance/sessions?company='.$this->co())->assertOk()->json('data'));
        $this->take($a, $this->marks($a))->assertStatus(404);
    }

    public function test_reports_return_real_figures(): void
    {
        $a = $this->mkBatch('Morning');
        $this->enrol($a, 2);
        $this->take($a, $this->marks($a, 'present', [$this->students[$a][1] => 'absent']))->assertCreated();
        foreach (['daily', 'monthly', 'students', 'batches', 'courses', 'instructors'] as $t) {
            $this->getJson(self::API.'/attendance/report/'.$t.'?company='.$this->co().'&batch='.$a.'&from='.substr($this->today(), 0, 7).'-01&to='.$this->today())->assertOk();
        }
        $rows = $this->getJson(self::API.'/attendance/report/batches?company='.$this->co())->assertOk()->json('data');
        $this->assertNotEmpty($rows);
    }

    public function test_unknown_report_and_other_company_are_refused(): void
    {
        $this->getJson(self::API.'/attendance/report/nope?company='.$this->co())->assertStatus(404);
        $this->getJson(self::API.'/attendance/options?company='.$this->company('LSIT-AGENCY')->uuid)->assertStatus(409);
    }

    public function test_education_dashboard_carries_attendance_block_and_ceo_payload_is_untouched(): void
    {
        $a = $this->mkBatch('Morning');
        $this->enrol($a, 2);
        $this->take($a, $this->marks($a))->assertCreated();
        $d = $this->getJson(self::API.'/dashboard?company='.$this->co())->assertOk()->json('data');
        $this->assertSame('ok', $d['attendance']['state']);
        $this->assertSame(2, $d['attendance']['records']['present']);
        $this->assertTrue($d['attendance']['can_take']);
        $this->assertArrayHasKey('upcoming_classes', $d);
    }
}
