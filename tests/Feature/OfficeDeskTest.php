<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** LSIT-010I-2: assignments, complaints, assets, monthly budget plan and daily staff reports. */
class OfficeDeskTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';

    private string $co;
    private string $ram;
    private string $chat;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Carbon::setTestNow(\Carbon\CarbonImmutable::now('Asia/Dhaka')->setTime(9, 0)); // on time, whatever the real clock says
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->co = $this->company('LSIT-IT')->uuid;
        $this->ram = $this->branch('RAMGANJ')->uuid;
        $this->chat = $this->branch('CHATKHIL')->uuid;
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function manager(string $branch = 'RAMGANJ', string $email = 'bm@example.test'): User
    {
        return $this->makeUser($email, 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch($branch));
    }

    /** @return array{0:User,1:string} the staff user and the staff public id */
    private function staff(User $m, string $name = 'Rahim Uddin'): array
    {
        $this->actingAs($m);
        $h = $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => $name, 'phone' => '01711'.random_int(100000, 999999)])->assertCreated()->json();
        $u = User::withoutGlobalScopes()->where('username', $h['username'])->firstOrFail();
        $u->forceFill(['must_change_password' => false])->save();

        return [$u, $h['data']['id']];
    }

    private function q(): string
    {
        return '?company='.$this->co.'&branch='.$this->ram;
    }

    public function test_assignment_given_to_staff_who_marks_it_done_and_cannot_touch_others(): void
    {
        $m = $this->manager();
        [$staff, $sid] = $this->staff($m);
        [$staff2] = $this->staff($m, 'Karim Ali');
        $this->actingAs($m);
        $a = $this->postJson(self::API.'/office/assignment'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Collect fee list', 'staff' => $sid, 'date' => '2026-12-20'])->assertCreated()->json('data');
        $this->assertSame('open', $a['status']);
        // Staff of this branch only; a made-up staff id is refused.
        $this->postJson(self::API.'/office/assignment'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'X', 'staff' => str_repeat('A', 26)])->assertStatus(422);
        // The other staff member cannot see or finish it; the assignee can.
        $this->actingAs($staff2);
        $this->getJson(self::API.'/my-work')->assertOk()->assertJsonCount(0, 'data.assignments');
        $this->postJson(self::API.'/my-work/assignments/'.$a['id'].'/done')->assertNotFound();
        $this->actingAs($staff);
        $this->getJson(self::API.'/my-work')->assertOk()->assertJsonCount(1, 'data.assignments');
        $this->postJson(self::API.'/my-work/assignments/'.$a['id'].'/done')->assertOk()->assertJsonPath('data.status', 'done');
        // Staff cannot use the manager screens.
        $this->getJson(self::API.'/office/assignment'.$this->q())->assertForbidden();
        $this->postJson(self::API.'/office/complaint'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'x'])->assertForbidden();
    }

    public function test_complaint_needs_a_solution_to_be_closed_and_assets_and_other_branch_are_protected(): void
    {
        $m = $this->manager();
        $this->actingAs($m);
        $c = $this->postJson(self::API.'/office/complaint'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Fan is broken', 'extra' => 'Student'])->assertCreated()->json('data');
        $this->assertSame('received', $c['status']);
        $this->putJson(self::API.'/office/complaint/'.$c['id'], ['status' => 'resolved'])->assertStatus(422);
        $this->putJson(self::API.'/office/complaint/'.$c['id'], ['status' => 'resolved', 'note' => 'Fan changed'])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->putJson(self::API.'/office/complaint/'.$c['id'], ['status' => 'nonsense'])->assertStatus(422);
        $as = $this->postJson(self::API.'/office/asset'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Computer', 'quantity' => 12, 'extra' => 'Lab 1'])->assertCreated()->json('data');
        $this->assertSame(12, $as['quantity']);
        $this->postJson(self::API.'/office/asset'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Bad', 'quantity' => 0])->assertStatus(422);
        $this->getJson(self::API.'/office/asset'.$this->q())->assertOk()->assertJsonCount(1, 'data.rows');
        // Another branch's manager sees nothing and cannot change it.
        $other = $this->manager('CHATKHIL', 'other@example.test');
        $this->actingAs($other);
        $this->getJson(self::API.'/office/asset'.$this->q())->assertForbidden();
        $this->putJson(self::API.'/office/asset/'.$as['id'], ['status' => 'damaged'])->assertNotFound();
        $this->deleteJson(self::API.'/office/budget/'.$as['id'])->assertNotFound();
        $this->assertSame(2, DB::table('edu_office_records')->count());
    }

    public function test_budget_is_a_plan_with_a_monthly_total_and_posts_nothing(): void
    {
        $m = $this->manager();
        $this->actingAs($m);
        $entries = DB::table('simple_entries')->count();
        $this->postJson(self::API.'/office/budget'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Rent', 'amount' => '15000', 'period' => '2026-12'])->assertCreated();
        $b = $this->postJson(self::API.'/office/budget'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Internet', 'amount' => '1500.50', 'period' => '2026-12'])->assertCreated()->json('data');
        $this->postJson(self::API.'/office/budget'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Old', 'amount' => '100', 'period' => '2026-11'])->assertCreated();
        $this->postJson(self::API.'/office/budget'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Bad', 'amount' => '-5', 'period' => '2026-12'])->assertStatus(422);
        $this->postJson(self::API.'/office/budget'.$this->q(), ['company' => $this->co, 'branch' => $this->ram, 'title' => 'Bad', 'amount' => '5', 'period' => '2026-13'])->assertStatus(422);
        $this->getJson(self::API.'/office/budget'.$this->q().'&period=2026-12')->assertOk()->assertJsonPath('data.total', '16500.50')->assertJsonCount(2, 'data.rows');
        $this->deleteJson(self::API.'/office/budget/'.$b['id'])->assertOk();
        $this->getJson(self::API.'/office/budget'.$this->q().'&period=2026-12')->assertJsonPath('data.total', '15000.00');
        $this->assertSame($entries, DB::table('simple_entries')->count());
    }

    public function test_daily_report_once_a_day_and_manager_sees_who_did_not_send(): void
    {
        $m = $this->manager();
        [$staff] = $this->staff($m);
        $this->staff($m, 'Karim Ali');
        $this->actingAs($staff);
        $this->postJson(self::API.'/my-work/report', ['details' => 'Took two classes'])->assertCreated();
        $this->postJson(self::API.'/my-work/report', ['details' => 'Took two classes and fee follow-up'])->assertCreated();
        $this->postJson(self::API.'/my-work/report', ['details' => '  '])->assertStatus(422);
        $this->assertSame(1, DB::table('edu_office_records')->where('kind', 'daily_report')->count());
        $this->actingAs($m);
        $d = $this->getJson(self::API.'/office-reports'.$this->q().'&date='.now('Asia/Dhaka')->toDateString())->assertOk()->json('data');
        $this->assertCount(1, $d['rows']);
        $this->assertSame('Took two classes and fee follow-up', $d['rows'][0]['details']);
        $this->assertCount(1, $d['not_submitted']);
        // A CEO-level user has no branch to work in, so the report endpoint refuses them.
        $this->actingAs($this->makeUser('ceo0@example.test', 'ceo'));
        $this->postJson(self::API.'/my-work/report', ['details' => 'x'])->assertForbidden();
        $this->actingAs($m);
        $this->actingAs($this->manager('CHATKHIL', 'o@example.test'));
        $this->getJson(self::API.'/office-reports'.$this->q())->assertForbidden();
    }

    public function test_workspace_menu_has_management_and_staff_sections(): void
    {
        $m = $this->manager();
        [$staff] = $this->staff($m);
        $this->actingAs($m);
        $g = collect($this->getJson('/api/v1/me')->assertOk()->json('workspaces.education'))->mapWithKeys(fn ($x) => [$x['group'] => collect($x['items'])->pluck('key')->all()]);
        foreach (['edu_assign', 'edu_complaints', 'edu_assets', 'edu_staff_team', 'edu_staff_attendance', 'edu_salary', 'edu_budget', 'edu_monthly_report'] as $key) {
            $this->assertContains($key, $g['edu_management'] ?? [], "manager menu lacks $key");
        }
        foreach (['edu_cash', 'edu_daily_reports'] as $key) {
            $this->assertContains($key, $g['edu_staff_work'] ?? []);
        }
        $this->actingAs($staff);
        $s = collect($this->getJson('/api/v1/me')->assertOk()->json('workspaces.education'))->mapWithKeys(fn ($x) => [$x['group'] => collect($x['items'])->pluck('key')->all()]);
        $this->assertArrayNotHasKey('edu_management', $s->all());
        $this->assertEqualsCanonicalizing(['edu_attendance', 'edu_my_attendance', 'edu_my_work'], $s['edu_staff_work'] ?? []);
    }

    public function test_branch_manager_opens_the_education_dashboard_of_their_own_branch_only(): void
    {
        $this->actingAs($this->manager());
        $this->getJson(self::API.'/dashboard?company='.$this->co.'&branch='.$this->ram)->assertOk();
        $this->getJson(self::API.'/dashboard?company='.$this->co.'&branch='.$this->chat)->assertNotFound();
        $this->getJson(self::API.'/dashboard?company='.$this->co)->assertForbidden();
    }

    public function test_manager_gives_own_attendance_and_report_and_the_ceo_tracks_it(): void
    {
        $m = $this->manager();
        [$staff] = $this->staff($m);
        $this->actingAs($m);
        // The manager checks in like staff, but is never part of the staff list, salary sheet or staff attendance.
        $this->postJson(self::API.'/my-attendance/check-in')->assertOk();
        $this->postJson(self::API.'/my-work/report', ['details' => 'Visited all classes'])->assertCreated();
        $list = $this->getJson(self::API.'/staff?company='.$this->co.'&branch='.$this->ram)->assertOk()->json('data');
        $this->assertCount(1, $list);
        $day = $this->getJson(self::API.'/staff-attendance/day?company='.$this->co.'&branch='.$this->ram.'&date='.now('Asia/Dhaka')->toDateString())->assertOk()->json('data');
        $this->assertSame(1, $day['summary']['total']);
        $myRow = DB::table('edu_staff')->where('is_manager', true)->first();
        $this->assertNotNull($myRow);
        $this->postJson(self::API.'/staff-attendance/mark', ['staff' => $myRow->uuid, 'date' => now('Asia/Dhaka')->toDateString(), 'status' => 'absent'])->assertNotFound();
        $this->postJson(self::API.'/staff/'.$myRow->uuid.'/reset-password')->assertNotFound();
        // A branch manager cannot open the tracking page; the CEO can.
        $this->getJson(self::API.'/tracking?company='.$this->co)->assertForbidden();
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
        $t = $this->getJson(self::API.'/tracking?company='.$this->co)->assertOk()->json('data');
        $row = collect($t['branches'])->firstWhere('branch.id', $this->ram);
        $this->assertSame('present', $row['managers'][0]['status']);
        $this->assertTrue($row['managers'][0]['report']);
        $this->assertSame(1, $row['staff']['total']);
        $this->assertSame(0, $row['staff']['present']);
        $this->assertFalse($row['cash']['closed']);
        $this->assertCount(7, $row['week']);
        $this->assertTrue($row['week'][6]['manager_present']);
        $this->getJson(self::API.'/tracking?company='.$this->co.'&date=2999-01-01')->assertStatus(422);
        unset($staff);
    }

    public function test_arriving_after_the_office_start_is_late_and_shows_in_the_monthly_tracking(): void
    {
        // Wednesday 16 Dec 2026, 10:31 in Dhaka: one minute after the 10:30 start.
        \Illuminate\Support\Carbon::setTestNow(\Carbon\CarbonImmutable::create(2026, 12, 16, 10, 31, 0, 'Asia/Dhaka'));
        $m = $this->manager();
        [$staff] = $this->staff($m);
        $this->actingAs($m);
        $this->postJson(self::API.'/my-attendance/check-in')->assertOk()->assertJsonPath('data.today.status', 'late')->assertJsonPath('data.office_start', '10:30');
        \Illuminate\Support\Carbon::setTestNow(\Carbon\CarbonImmutable::create(2026, 12, 16, 10, 30, 0, 'Asia/Dhaka'));
        $this->actingAs($staff);
        $this->postJson(self::API.'/my-attendance/check-in')->assertOk()->assertJsonPath('data.today.status', 'present');
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
        $row = collect($this->getJson(self::API.'/tracking?company='.$this->co.'&month=2026-12')->assertOk()->json('data.branches'))->firstWhere('branch.id', $this->ram);
        $ms = $row['month_summary'];
        $this->assertSame(14, $ms['working_days']); // 1-16 Dec without the two Fridays (4 and 11)
        $this->assertSame(1, $ms['manager']['late']);
        $this->assertSame(0, $ms['manager']['not_marked']);
        $this->assertSame(1, $ms['staff']['present']);
        $this->assertCount(1, $ms['late_list']);
        $this->assertTrue($ms['late_list'][0]['is_manager']);
        $this->assertSame('10:31', $ms['late_list'][0]['check_in']);
        $this->getJson(self::API.'/tracking?company='.$this->co.'&month=2999-01')->assertStatus(422);
        $this->getJson(self::API.'/tracking?company='.$this->co.'&month=bad')->assertStatus(422);
    }
}
