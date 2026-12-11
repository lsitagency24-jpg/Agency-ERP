<?php

namespace Tests\Feature;

use App\Models\EduStaff;
use App\Models\SimpleAccount;
use App\Models\User;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** LSIT-010I: hiring staff, their own attendance, monthly salary, daily cash. */
class StaffCashTest extends TestCase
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

    /** Hire through the API as the branch manager; returns the staff row. */
    private function hire(User $m, string $name = 'Rahim Uddin', ?string $salary = '12000'): array
    {
        $this->actingAs($m);
        $res = $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => $name, 'phone' => '01711'.random_int(100000, 999999), 'title' => 'Teacher', 'monthly_salary' => $salary])->assertCreated();

        return $res->json();
    }

    private function staffUser(array $hired): User
    {
        $u = User::withoutGlobalScopes()->where('username', $hired['username'])->firstOrFail();
        $u->forceFill(['must_change_password' => false])->save(); // the first-login password change is tested elsewhere

        return $u;
    }

    private function cashAccount(): SimpleAccount
    {
        return SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => 'Cash in Hand'])->firstOrFail();
    }

    // ----------------------------------------------------------------- hiring

    public function test_branch_manager_hires_staff_who_can_only_do_attendance(): void
    {
        $m = $this->manager();
        $h = $this->hire($m);
        $this->assertNotEmpty($h['initial_password']);
        $this->assertSame('Teacher', $h['data']['title']);
        $this->assertSame('12000.00', $h['data']['monthly_salary']);
        $staff = $this->staffUser($h);
        // The new account has an employee record and the branch-scoped staff role.
        $this->assertSame(1, DB::table('employees')->where('user_id', $staff->id)->count());
        $this->actingAs($staff);
        $this->getJson(self::API.'/my-attendance')->assertOk()->assertJsonPath('data.is_staff', true);
        // Nothing about people, money or cash.
        $this->getJson(self::API.'/staff?company='.$this->co.'&branch='.$this->ram)->assertForbidden();
        $this->getJson(self::API.'/salary?company='.$this->co.'&branch='.$this->ram.'&year=2026&month=12')->assertForbidden();
        $this->getJson(self::API.'/cash?company='.$this->co.'&branch='.$this->ram.'&date='.now('Asia/Dhaka')->toDateString())->assertForbidden();
        $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => 'Someone', 'phone' => '01711000000'])->assertForbidden();
    }

    public function test_manager_cannot_hire_or_see_staff_of_another_branch(): void
    {
        $m = $this->manager();
        $h = $this->hire($m);
        $other = $this->manager('CHATKHIL', 'other@example.test');
        $this->actingAs($other);
        $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => 'X', 'phone' => '01712345678'])->assertForbidden();
        $this->getJson(self::API.'/staff?company='.$this->co.'&branch='.$this->ram)->assertForbidden();
        $id = $h['data']['id'];
        $this->putJson(self::API.'/staff/'.$id, ['title' => 'Boss'])->assertNotFound();
        $this->postJson(self::API.'/staff/'.$id.'/stop')->assertNotFound();
        $this->assertSame('Teacher', EduStaff::query()->where('uuid', $id)->value('title'));
    }

    public function test_stopping_staff_blocks_the_sign_in_and_restart_opens_it(): void
    {
        $m = $this->manager();
        $h = $this->hire($m);
        $id = $h['data']['id'];
        $this->postJson(self::API.'/staff/'.$id.'/stop')->assertOk()->assertJsonPath('data.status', 'stopped');
        $u = $this->staffUser($h)->refresh();
        $this->assertFalse((bool) $u->is_active);
        $this->postJson(self::API.'/staff/'.$id.'/restart')->assertOk();
        $this->assertTrue((bool) $u->refresh()->is_active);
    }

    // ------------------------------------------------------------ attendance

    public function test_staff_gives_own_attendance_once_and_manager_corrects_with_a_note(): void
    {
        $m = $this->manager();
        $h = $this->hire($m);
        $id = $h['data']['id'];
        $this->actingAs($this->staffUser($h));
        $this->postJson(self::API.'/my-attendance/check-out')->assertStatus(409); // must arrive first
        $a = $this->postJson(self::API.'/my-attendance/check-in')->assertOk()->json('data.today');
        $this->assertSame('present', $a['status']);
        $this->assertSame('self', $a['source']);
        $this->postJson(self::API.'/my-attendance/check-in')->assertOk(); // pressing twice changes nothing
        $this->assertSame(1, DB::table('edu_staff_attendance')->count());
        $this->postJson(self::API.'/my-attendance/check-out')->assertOk()->assertJsonPath('data.today.check_out', fn ($v) => $v !== null);

        $this->actingAs($m);
        $date = now('Asia/Dhaka')->toDateString();
        $day = $this->getJson(self::API.'/staff-attendance/day?company='.$this->co.'&branch='.$this->ram.'&date='.$date)->assertOk()->json('data');
        $this->assertSame(1, $day['summary']['present']);
        $this->postJson(self::API.'/staff-attendance/mark', ['staff' => $id, 'date' => $date, 'status' => 'late'])->assertStatus(422)->assertJsonPath('code', 'note_required');
        $this->postJson(self::API.'/staff-attendance/mark', ['staff' => $id, 'date' => $date, 'status' => 'late', 'note' => 'Came at 11'])->assertOk()->assertJsonPath('data.status', 'late')->assertJsonPath('data.source', 'manager');
        $this->postJson(self::API.'/staff-attendance/mark', ['staff' => $id, 'date' => now('Asia/Dhaka')->addDay()->toDateString(), 'status' => 'present'])->assertStatus(422)->assertJsonPath('code', 'future_date');
        $y = now('Asia/Dhaka');
        $mon = $this->getJson(self::API.'/staff-attendance/month?company='.$this->co.'&branch='.$this->ram.'&year='.$y->year.'&month='.$y->month)->assertOk()->json('data.staff.0');
        $this->assertSame(1, $mon['late']);
        $this->assertSame(0, $mon['present']);
        // A staff member cannot touch the manager screens.
        $this->actingAs($this->staffUser($h));
        $this->postJson(self::API.'/staff-attendance/mark', ['staff' => $id, 'date' => $date, 'status' => 'present'])->assertForbidden();
    }

    // ---------------------------------------------------------------- salary

    public function test_salary_is_recorded_once_as_an_ordinary_expense_and_totals_match(): void
    {
        $m = $this->manager();
        $a = $this->hire($m, 'Rahim', '1000');
        $b = $this->hire($m, 'Karim', '2500');
        $y = now('Asia/Dhaka')->year;
        $mo = now('Asia/Dhaka')->month;
        $acc = $this->cashAccount()->uuid;
        $sheet = $this->getJson(self::API.'/salary?company='.$this->co.'&branch='.$this->ram.'&year='.$y.'&month='.$mo)->assertOk()->json('data');
        $this->assertSame('3500.00', $sheet['totals']['monthly']);
        $this->assertSame('0.00', $sheet['totals']['paid']);
        $pay = $this->postJson(self::API.'/salary/pay', ['staff' => $a['data']['id'], 'year' => $y, 'month' => $mo, 'account' => $acc, 'method' => 'cash'])->assertCreated()->json('data');
        $this->assertSame('1000.00', $pay['amount']);
        $this->assertSame(1, DB::table('simple_entries')->where(['kind' => 'expense', 'amount_minor' => 100000])->count());
        // The same month cannot be paid twice.
        $this->postJson(self::API.'/salary/pay', ['staff' => $a['data']['id'], 'year' => $y, 'month' => $mo, 'account' => $acc])->assertStatus(409)->assertJsonPath('code', 'already_paid');
        $this->assertSame(1, DB::table('edu_salary_payments')->count());
        $this->assertSame(1, DB::table('simple_entries')->where('kind', 'expense')->where('reference', sprintf('SAL-%04d%02d', $y, $mo))->count());
        $sheet = $this->getJson(self::API.'/salary?company='.$this->co.'&branch='.$this->ram.'&year='.$y.'&month='.$mo)->json('data');
        $this->assertSame('paid', collect($sheet['staff'])->firstWhere('id', $a['data']['id'])['payment']['state']);
        $this->assertNull(collect($sheet['staff'])->firstWhere('id', $b['data']['id'])['payment']);
        $this->assertSame('1000.00', $sheet['totals']['paid']);
    }

    public function test_salary_cannot_be_set_or_paid_by_staff_or_another_branch(): void
    {
        $m = $this->manager();
        $h = $this->hire($m);
        $id = $h['data']['id'];
        $y = now('Asia/Dhaka')->year;
        $mo = now('Asia/Dhaka')->month;
        $this->actingAs($this->staffUser($h));
        $this->putJson(self::API.'/staff/'.$id, ['monthly_salary' => '99999'])->assertForbidden();
        $this->actingAs($this->manager('CHATKHIL', 'o@example.test'));
        $this->postJson(self::API.'/salary/pay', ['staff' => $id, 'year' => $y, 'month' => $mo, 'account' => $this->cashAccount()->uuid])->assertNotFound();
        $this->assertSame(0, DB::table('edu_salary_payments')->count());
    }

    // ------------------------------------------------------------------ cash

    public function test_daily_cash_expected_comes_from_the_accounts_and_difference_needs_a_reason(): void
    {
        $m = $this->manager();
        $this->cashAccount()->forceFill(['opening_minor' => 500000])->save();
        $this->actingAs($m);
        $date = now('Asia/Dhaka')->toDateString();
        $q = '?company='.$this->co.'&branch='.$this->ram.'&date='.$date;
        $start = $this->getJson(self::API.'/cash'.$q)->assertOk()->json('data');
        $this->assertGreaterThan(0, $start['accounts']);
        // Record a 700 cash expense through the normal path; expected cash must drop by exactly that.
        $cat = DB::table('simple_categories')->where(['company_id' => $this->company('LSIT-IT')->id, 'kind' => 'expense'])->whereNull('parent_id')->value('uuid');
        $this->postJson('/api/v1/finance/expenses', ['company' => $this->co, 'branch' => $this->ram, 'entry_date' => $date, 'amount' => '700', 'category_id' => $cat, 'account_id' => $this->cashAccount()->uuid, 'payment_method' => 'cash', 'idempotency_key' => 'cash-test-1'])->assertSuccessful();
        $after = $this->getJson(self::API.'/cash'.$q)->json('data');
        $this->assertSame(number_format((float) $start['expected'] - 700, 2, '.', ''), $after['expected']);
        $this->assertEqualsWithDelta((float) $after['opening'] + (float) $after['cash_in'] - (float) $after['cash_out'], (float) $after['expected'], 0.001);
        // Counting a different amount needs a reason.
        $this->postJson(self::API.'/cash/close', ['company' => $this->co, 'branch' => $this->ram, 'date' => $date, 'counted' => '1.00'])->assertStatus(422)->assertJsonPath('code', 'note_required');
        $ok = $this->postJson(self::API.'/cash/close', ['company' => $this->co, 'branch' => $this->ram, 'date' => $date, 'counted' => $after['expected']])->assertOk()->json('data');
        $this->assertSame('0.00', $ok['difference']);
        // Closing again the same day updates the same row (one closing per day).
        $this->postJson(self::API.'/cash/close', ['company' => $this->co, 'branch' => $this->ram, 'date' => $date, 'counted' => '1.00', 'note' => 'Recount'])->assertOk();
        $this->assertSame(1, DB::table('edu_cash_closings')->count());
        // Closing changes no financial record.
        $this->assertSame(1, DB::table('simple_entries')->where('kind', 'expense')->count());
    }

    public function test_cash_given_to_people_is_a_follow_up_list_that_settles(): void
    {
        $m = $this->manager();
        $this->actingAs($m);
        $date = now('Asia/Dhaka')->toDateString();
        $h = $this->postJson(self::API.'/cash/handouts', ['company' => $this->co, 'branch' => $this->ram, 'given_on' => $date, 'given_to' => 'Mr. Karim', 'amount' => '500', 'purpose' => 'Printing'])->assertCreated()->json('data');
        $this->assertSame('500.00', $h['remaining']);
        $this->postJson(self::API.'/cash/handouts/'.$h['id'].'/settle', ['returned' => '600'])->assertStatus(422)->assertJsonPath('code', 'over_returned');
        $this->postJson(self::API.'/cash/handouts/'.$h['id'].'/settle', ['returned' => '200'])->assertOk()->assertJsonPath('data.remaining', '300.00')->assertJsonPath('data.status', 'open');
        $this->postJson(self::API.'/cash/handouts/'.$h['id'].'/settle', ['returned' => '300'])->assertOk()->assertJsonPath('data.status', 'settled');
        // It is a memo only: no accounting record was created.
        $this->assertSame(0, DB::table('simple_entries')->count());
        // Another branch's manager cannot settle it.
        $this->actingAs($this->manager('CHATKHIL', 'o@example.test'));
        $this->postJson(self::API.'/cash/handouts/'.$h['id'].'/settle', ['returned' => '1'])->assertNotFound();
    }

    public function test_manager_picks_and_changes_the_username_and_resets_a_lost_password(): void
    {
        $m = $this->manager();
        $this->actingAs($m);
        // No phone or email needed: the sign-in name is enough. A chosen name is kept exactly.
        $a = $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => 'Rahim Uddin', 'username' => 'Rahim.U'])->assertCreated()->json();
        $this->assertSame('rahim.u', $a['username']);
        // A name already used, or one with spaces, is refused (never silently renamed).
        $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => 'Another', 'username' => 'rahim.u'])->assertStatus(422)->assertJsonPath('code', 'username_taken');
        $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => 'Another', 'username' => 'bad name'])->assertStatus(422)->assertJsonPath('code', 'invalid_username');
        $b = $this->postJson(self::API.'/staff', ['company' => $this->co, 'branch' => $this->ram, 'name' => 'Karim Ali'])->assertCreated()->json();
        $this->assertNotEmpty($b['username']);
        // Change the username later; the old one stops working, taken names are refused.
        $id = $a['data']['id'];
        $this->putJson(self::API.'/staff/'.$id, ['username' => $b['username']])->assertStatus(422)->assertJsonPath('code', 'username_taken');
        $this->putJson(self::API.'/staff/'.$id, ['username' => 'rahim.new'])->assertOk();
        $this->assertSame(1, User::withoutGlobalScopes()->where('username', 'rahim.new')->count());
        // Reset: a new one-time password that must be changed; the old password no longer matches.
        $u = User::withoutGlobalScopes()->where('username', 'rahim.new')->firstOrFail();
        $oldHash = $u->password;
        $res = $this->postJson(self::API.'/staff/'.$id.'/reset-password')->assertOk()->json();
        $this->assertSame('rahim.new', $res['username']);
        $this->assertNotSame($a['initial_password'], $res['initial_password']);
        $u->refresh();
        $this->assertNotSame($oldHash, $u->password);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($res['initial_password'], $u->password));
        $this->assertTrue((bool) $u->must_change_password);
        // Another branch's manager cannot reset it; staff cannot either.
        $this->actingAs($this->manager('CHATKHIL', 'other@example.test'));
        $this->postJson(self::API.'/staff/'.$id.'/reset-password')->assertNotFound();
        $u->forceFill(['must_change_password' => false])->save();
        $this->actingAs($u);
        $this->postJson(self::API.'/staff/'.$id.'/reset-password')->assertForbidden();
    }
}
