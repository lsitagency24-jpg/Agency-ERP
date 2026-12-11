<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class Phase03PeopleTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
    }

    private function ceo(): static
    {
        return $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function roleId(string $key): int
    {
        return $this->role($key)->id;
    }

    private function newUser(array $over = [], ?string $roleKey = 'employee', string $scope = 'company', ?string $company = 'LSIT-AGENCY')
    {
        $payload = array_merge([
            'name' => 'Rahim Uddin', 'phone' => '+880 1711-222333', 'role_id' => $this->roleId($roleKey), 'scope' => $scope,
            'company_id' => $company ? $this->company($company)->uuid : null,
        ], $over);

        return $this->postJson('/api/v1/users', $payload);
    }

    public function test_ceo_creates_user_with_one_time_password_and_forced_change(): void
    {
        $res = $this->ceo()->newUser()->assertCreated();
        $pw = $res->json('initial_password');
        $this->assertGreaterThanOrEqual(12, strlen($pw));
        $this->assertSame('01711222333', $res->json('data.phone'));        // normalised phone
        $this->assertTrue($res->json('data.must_change_password'));
        $this->assertNull($res->json('data.email'));                       // placeholder email never shown
        $u = User::query()->where('uuid', $res->json('data.id'))->first();
        $this->assertNotSame($pw, $u->password);                           // hashed
        $this->assertTrue(\Hash::check($pw, $u->password));
        // the password appears nowhere in the audit trail
        $this->assertStringNotContainsString($pw, json_encode(\App\Models\AuditLog::query()->get()->toArray()));
        $this->assertSame(1, \App\Models\AssignmentHistory::query()->where('user_id', $u->id)->count());
    }

    public function test_usernames_are_unique_and_duplicates_rejected(): void
    {
        $this->ceo();
        $a = $this->newUser(['name' => 'Same Name'])->assertCreated()->json('data.username');
        $b = $this->newUser(['name' => 'Same Name', 'phone' => '01799999999'])->assertCreated()->json('data.username');
        $this->assertNotSame($a, $b);
        $this->newUser(['username' => $a, 'phone' => '01788888888'])->assertStatus(422)->assertJsonPath('code', 'duplicate_username');
        $this->newUser(['phone' => '01711222333'])->assertStatus(422)->assertJsonPath('code', 'duplicate_phone');
    }

    public function test_create_is_rolled_back_on_failure(): void
    {
        $this->ceo();
        $before = User::query()->count();
        $this->newUser(['email' => 'dup@example.test'])->assertCreated();
        $this->newUser(['email' => 'dup@example.test', 'phone' => '01700000001'])->assertStatus(422);
        $this->assertSame($before + 1, User::query()->count());
    }

    public function test_idempotency_key_blocks_duplicate_submit(): void
    {
        $this->ceo();
        $h = ['Idempotency-Key' => 'abc-123'];
        $this->postJson('/api/v1/users', ['name' => 'X Y', 'role_id' => $this->roleId('employee'), 'scope' => 'company', 'company_id' => $this->company('LSIT-AGENCY')->uuid], $h)->assertCreated();
        $this->postJson('/api/v1/users', ['name' => 'X Y2', 'role_id' => $this->roleId('employee'), 'scope' => 'company', 'company_id' => $this->company('LSIT-AGENCY')->uuid], $h)->assertStatus(409);
    }

    public function test_company_manager_cannot_see_or_touch_other_company_users(): void
    {
        $this->ceo();
        $other = $this->newUser([], 'employee', 'company', 'DRIVING')->assertCreated()->json('data.id');
        $mine = $this->newUser(['phone' => '01755555555'], 'employee', 'company', 'LSIT-AGENCY')->assertCreated()->json('data.id');
        $mgr = $this->makeUser('mgr@example.test', 'company_manager', 'company', $this->company('LSIT-AGENCY'));
        $this->actingAs($mgr);
        $this->getJson("/api/v1/users/$mine")->assertOk();
        $this->getJson("/api/v1/users/$other")->assertNotFound();                  // IDOR: invisible, not forbidden
        $ids = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($mine));
        $this->assertFalse($ids->contains($other));
        $this->postJson("/api/v1/users/$mine/suspend")->assertForbidden();         // no identity.user.status
        $this->postJson('/api/v1/users', ['name' => 'N', 'role_id' => $this->roleId('employee'), 'scope' => 'company', 'company_id' => $this->company('LSIT-AGENCY')->uuid])->assertForbidden();
    }

    public function test_suspend_blocks_login_and_archive_restore_cycle(): void
    {
        $this->ceo();
        $res = $this->newUser()->assertCreated();
        $id = $res->json('data.id');
        $username = $res->json('data.username');
        $this->postJson("/api/v1/users/$id/suspend", ['reason' => 'Review'])->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['login' => $username, 'password' => $res->json('initial_password')])->assertStatus(401);
        $this->actingAs(User::query()->where('email', 'ceo@example.test')->first());
        $this->postJson("/api/v1/users/$id/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson("/api/v1/users/$id/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->postJson("/api/v1/users/$id/restore")->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson("/api/v1/users/$id/restore")->assertStatus(422);          // invalid state
    }

    public function test_cannot_suspend_self_or_last_ceo(): void
    {
        $ceo = $this->makeUser('ceo@example.test', 'ceo');
        $this->actingAs($ceo);
        $this->postJson("/api/v1/users/{$ceo->uuid}/suspend")->assertForbidden()->assertJsonPath('code', 'self_change_forbidden');
        $admin = $this->makeUser('sa@example.test', 'super_admin');
        $this->actingAs($admin);
        // the only CEO cannot be suspended even by another administrator
        $this->postJson("/api/v1/users/{$ceo->uuid}/suspend")->assertStatus(422)->assertJsonPath('code', 'last_administrator');
    }

    public function test_admin_password_reset_revokes_and_forces_change(): void
    {
        $this->ceo();
        $created = $this->newUser()->assertCreated();
        $id = $created->json('data.id');
        $res = $this->postJson("/api/v1/users/$id/reset-password")->assertOk();
        $pw = $res->json('initial_password');
        $this->assertNotSame($created->json('initial_password'), $pw);
        $u = User::query()->where('uuid', $id)->first();
        $this->assertTrue($u->must_change_password);
        $this->assertTrue(\Hash::check($pw, $u->password));
        $this->assertStringNotContainsString($pw, json_encode(\App\Models\AuditLog::query()->get()->toArray()));
        $this->assertStringNotContainsString($pw, json_encode(\App\Models\LoginEvent::query()->get()->toArray()));
    }

    public function test_no_privilege_escalation_when_granting_roles(): void
    {
        $this->ceo();
        $target = $this->newUser()->assertCreated()->json('data.id');
        // custom role that may manage assignments but is not CEO
        $role = $this->postJson('/api/v1/roles', ['name' => 'People Admin', 'scope_limit' => 'company',
            'permissions' => ['identity.user.view', 'identity.assignment.manage', 'dashboard.manager.view']])->assertCreated();
        $delegate = $this->makeUser('pa@example.test', 'employee', 'company', $this->company('LSIT-AGENCY'));
        app(\App\Services\AssignmentService::class)->grant($delegate, Role::query()->find($role->json('data.id')), 'company', $this->company('LSIT-AGENCY'));
        $this->actingAs($delegate);
        // cannot grant CEO / super admin (protected)
        $this->postJson("/api/v1/users/$target/roles", ['role_id' => $this->roleId('ceo'), 'scope' => 'group'])->assertForbidden();
        // cannot grant a role holding permissions it does not itself hold
        $this->postJson("/api/v1/users/$target/roles", ['role_id' => $this->roleId('hr_manager'), 'scope' => 'company', 'company_id' => $this->company('LSIT-AGENCY')->uuid])
            ->assertForbidden()->assertJsonPath('code', 'privilege_escalation');
        // cannot grant outside own company
        $this->postJson("/api/v1/users/$target/roles", ['role_id' => $this->roleId('employee'), 'scope' => 'company', 'company_id' => $this->company('DRIVING')->uuid])->assertForbidden();
    }

    public function test_planned_permissions_cannot_be_granted(): void
    {
        $this->ceo();
        $this->postJson('/api/v1/roles', ['name' => 'Fake Accountant', 'permissions' => ['accounting.income.record']])->assertStatus(422)->assertJsonPath('code', 'planned_permission');
        $target = $this->newUser()->assertCreated()->json('data.id');
        $this->putJson("/api/v1/users/$target/overrides", ['permission' => 'accounting.income.record', 'effect' => 'allow', 'scope' => 'group'])->assertStatus(422)->assertJsonPath('code', 'planned_permission');
        $perms = collect($this->getJson('/api/v1/permissions')->assertOk()->json('data'));
        $this->assertSame('planned', $perms->firstWhere('key', 'accounting.income.record')['status']);
    }

    public function test_explicit_deny_override_wins_and_is_audited(): void
    {
        $this->ceo();
        $created = $this->newUser(['name' => 'Nasrin'], 'hr_manager', 'company', 'LSIT-AGENCY')->assertCreated();
        $id = $created->json('data.id');
        $u = User::query()->where('uuid', $id)->first();
        $this->assertTrue(app(AccessService::class)->forget() === null);
        $this->actingAs($u);
        $this->assertTrue(app(AccessService::class)->can('workforce.employee.manage', $this->company('LSIT-AGENCY')->id));
        $this->actingAs($this->makeUser('ceo2@example.test', 'ceo'));
        $this->putJson("/api/v1/users/$id/overrides", ['permission' => 'workforce.employee.manage', 'effect' => 'deny', 'scope' => 'company', 'company_id' => $this->company('LSIT-AGENCY')->uuid])->assertOk();
        app(AccessService::class)->forget();
        $this->actingAs($u->refresh());
        $this->assertFalse(app(AccessService::class)->can('workforce.employee.manage', $this->company('LSIT-AGENCY')->id));
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'user.permission_override')->exists());
    }

    public function test_custom_role_lifecycle_and_protection(): void
    {
        $this->ceo();
        $r = $this->postJson('/api/v1/roles', ['name' => 'Front Desk', 'permissions' => ['dashboard.employee.view']])->assertCreated();
        $rid = $r->json('data.id');
        $dup = $this->postJson("/api/v1/roles/$rid/duplicate", ['name' => 'Front Desk Copy'])->assertCreated();
        $this->assertSame(['dashboard.employee.view'], $dup->json('data.permissions'));
        $this->patchJson('/api/v1/roles/'.$this->roleId('ceo'), ['name' => 'Hacked'])->assertForbidden();
        $this->postJson('/api/v1/roles/'.$this->roleId('employee').'/archive')->assertForbidden();
        $this->postJson("/api/v1/roles/$rid/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        // archived role cannot be assigned
        $this->newUser(['role_id' => (int) $rid])->assertStatus(422);
        // role in use cannot be archived
        $used = $dup->json('data.id');
        $this->newUser(['role_id' => (int) $used, 'phone' => '01744444444'])->assertCreated();
        $this->postJson("/api/v1/roles/$used/archive")->assertStatus(422)->assertJsonPath('code', 'role_in_use');
        // all seven system roles still exist
        $this->assertSame(14, Role::query()->where('is_system', true)->count()); // +1: education_staff (LSIT-010I)
    }

    public function test_employee_profile_branches_and_company_isolation(): void
    {
        $this->ceo();
        $ag = $this->company('LSIT-AGENCY');
        $it = $this->company('LSIT-IT');
        $branch = $this->branch('RAMGANJ');
        $dept = $this->postJson('/api/v1/departments', ['company_id' => $ag->uuid, 'name' => 'Design'])->assertCreated()->json('data.id');
        $desig = $this->postJson('/api/v1/designations', ['company_id' => $it->uuid, 'name' => 'Instructor'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/departments', ['company_id' => $ag->uuid, 'name' => 'Design'])->assertStatus(422);
        // designation from another company rejected
        $this->postJson('/api/v1/employees', ['company_id' => $ag->uuid, 'name' => 'Karim', 'designation_id' => $desig])->assertStatus(422)->assertJsonPath('code', 'invalid_reference');
        // branch from another company rejected
        $this->postJson('/api/v1/employees', ['company_id' => $ag->uuid, 'name' => 'Karim', 'branch_ids' => [$branch->uuid]])->assertStatus(422)->assertJsonPath('code', 'invalid_branch');
        $e = $this->postJson('/api/v1/employees', ['company_id' => $it->uuid, 'name' => 'Karim', 'department_id' => null, 'designation_id' => $desig, 'branch_ids' => [$branch->uuid], 'employment_type' => 'part_time'])->assertCreated();
        $this->assertSame('LSIT-IT-E0001', $e->json('data.employee_code'));
        $this->assertCount(1, $e->json('data.branches'));
        $this->postJson('/api/v1/employees', ['company_id' => $it->uuid, 'name' => 'Salma'])->assertCreated()->assertJsonPath('data.employee_code', 'LSIT-IT-E0002');
        // another company's manager cannot see it
        $this->actingAs($this->makeUser('m@example.test', 'company_manager', 'company', $ag));
        $this->getJson('/api/v1/employees/'.$e->json('data.id'))->assertNotFound();
        $this->assertCount(0, $this->getJson('/api/v1/employees')->json('data'));
    }

    public function test_ending_employment_suspends_account_and_blocks_reactivation(): void
    {
        $this->ceo();
        $ag = $this->company('LSIT-AGENCY');
        $c = $this->newUser(['employee' => ['employment_type' => 'full_time']])->assertCreated();
        $uid = $c->json('data.id');
        $emp = \App\Models\Employee::query()->whereHas('user', fn ($q) => $q->where('uuid', $uid))->first();
        $this->assertSame('active', $emp->employment_status);
        $this->postJson("/api/v1/employees/{$emp->uuid}/status", ['status' => 'terminated'])->assertOk();
        $this->assertSame('suspended', User::query()->where('uuid', $uid)->value('status'));
        $this->postJson("/api/v1/users/$uid/activate")->assertStatus(422)->assertJsonPath('code', 'employment_ended');
        // login status and employment status are separate: on-leave keeps login
        $this->postJson("/api/v1/employees/{$emp->uuid}/status", ['status' => 'active'])->assertOk();
        $this->postJson("/api/v1/users/$uid/activate")->assertOk();
        $this->postJson("/api/v1/employees/{$emp->uuid}/status", ['status' => 'on_leave'])->assertOk();
        $this->assertSame('active', User::query()->where('uuid', $uid)->value('status'));
    }

    public function test_compensation_uses_exact_minor_units_history_and_restricted_visibility(): void
    {
        $this->ceo();
        $it = $this->company('LSIT-IT');
        $eid = $this->postJson('/api/v1/employees', ['company_id' => $it->uuid, 'name' => 'Karim'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/employees/$eid/compensation", ['salary_type' => 'fixed_monthly', 'monthly_amount_minor' => 2500050, 'effective_from' => '2026-01-01'])->assertOk();
        $res = $this->postJson("/api/v1/employees/$eid/compensation", ['salary_type' => 'combined', 'monthly_amount_minor' => 3000000, 'commission' => ['percent' => 2.5], 'effective_from' => '2026-07-01'])->assertOk();
        $rows = $res->json('data.compensation');
        $this->assertCount(2, $rows);
        $this->assertSame(3000000, $rows[0]['monthly_amount_minor']);
        $this->assertSame('2026-06-30', $rows[1]['effective_to']);              // previous closed, history kept
        $this->postJson("/api/v1/employees/$eid/compensation", ['salary_type' => 'daily_wage', 'effective_from' => '2026-08-01'])->assertStatus(422);
        // HR manager can see the employee but not the salary
        $hr = $this->makeUser('hr@example.test', 'hr_manager', 'company', $it);
        $this->actingAs($hr);
        $show = $this->getJson("/api/v1/employees/$eid")->assertOk();
        $this->assertFalse($show->json('compensation_visible'));
        $this->assertArrayNotHasKey('compensation', $show->json('data'));
        $this->postJson("/api/v1/employees/$eid/compensation", ['salary_type' => 'fixed_monthly', 'monthly_amount_minor' => 1, 'effective_from' => '2026-09-01'])->assertForbidden();
        // amounts never reach the audit log
        $this->assertStringNotContainsString('2500050', json_encode(\App\Models\AuditLog::query()->get()->toArray()));
    }

    public function test_manager_expense_limit_hierarchy(): void
    {
        $this->ceo();
        $ag = $this->company('LSIT-AGENCY');
        $mgr = $this->newUser(['name' => 'Mgr'], 'company_manager', 'company', 'LSIT-AGENCY')->assertCreated()->json('data.id');
        $show = $this->getJson("/api/v1/managers/$mgr")->assertOk();
        $this->assertSame(300000, $show->json('data.expense_limit.amount_minor'));      // BDT 3,000 global default
        $this->assertSame('organization', $show->json('data.expense_limit.source'));
        $this->putJson("/api/v1/managers/$mgr/expense-limit", ['amount_minor' => 200000])->assertOk()->assertJsonPath('data.amount_minor', 200000);
        // above inherited limit needs explicit confirmation
        $this->putJson("/api/v1/managers/$mgr/expense-limit", ['amount_minor' => 900000])->assertStatus(422)->assertJsonPath('code', 'above_limit');
        $this->putJson("/api/v1/managers/$mgr/expense-limit", ['amount_minor' => 900000, 'allow_above' => true])->assertOk()->assertJsonPath('data.amount_minor', 900000);
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'manager.expense_limit_changed')->count() >= 2);
        // company level lowers the inherited value and the manager override is capped by it unless allowed
        $this->putJson("/api/v1/managers/$mgr/expense-limit", ['amount_minor' => null])->assertOk();
        $this->putJson('/api/v1/companies/'.$ag->uuid.'/settings', ['expense_threshold_minor' => 100000])->assertOk();
        $this->getJson("/api/v1/managers/$mgr")->assertJsonPath('data.expense_limit.amount_minor', 100000)->assertJsonPath('data.expense_limit.source', 'company');
        $this->putJson("/api/v1/managers/$mgr/expense-limit", ['amount_minor' => 250000])->assertStatus(422);
    }

    public function test_sessions_and_login_history_are_scoped_and_safe(): void
    {
        $this->ceo();
        $c = $this->newUser()->assertCreated();
        $id = $c->json('data.id');
        $this->getJson("/api/v1/users/$id/login-history")->assertOk();
        $this->getJson("/api/v1/users/$id/sessions")->assertOk()->assertJsonStructure(['data', 'supported']);
        $emp = $this->makeUser('e@example.test', 'employee', 'company', $this->company('LSIT-AGENCY'));
        $this->actingAs($emp);
        $this->getJson("/api/v1/users/$id/sessions")->assertForbidden();
        $this->getJson('/api/v1/me/sessions')->assertOk();
        $this->getJson('/api/v1/me/login-history')->assertOk();
    }

    public function test_dashboard_people_cards_are_real_counts_and_scoped(): void
    {
        $this->ceo();
        $this->newUser(['name' => 'A'], 'employee')->assertCreated();
        $this->newUser(['name' => 'B', 'phone' => '01766666666'], 'company_manager')->assertCreated();
        $s = $this->getJson('/api/v1/users/summary')->assertOk()->json('data');
        $this->assertSame(3, $s['total']);          // ceo + 2
        $this->assertSame(1, $s['managers']);
        $this->assertSame(1, $s['employees']);
        $dash = $this->getJson('/api/v1/dashboard')->assertOk();
        $this->assertSame(3, $dash->json('people.cards.total'));
        $this->assertCount(1, $dash->json('people.managers'));
        // a branch-level employee sees no people block
        $this->actingAs($this->makeUser('emp@example.test', 'employee', 'branch', $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $this->assertNull($this->getJson('/api/v1/dashboard')->json('people'));
    }

    public function test_audit_chain_stays_intact_after_people_changes(): void
    {
        $this->ceo();
        $id = $this->newUser()->assertCreated()->json('data.id');
        $this->postJson("/api/v1/users/$id/suspend")->assertOk();
        $this->postJson("/api/v1/users/$id/reset-password")->assertOk();
        $this->assertNull(app(AuditLogger::class)->verify());
    }

    public function test_first_login_forces_password_change_before_anything_else(): void
    {
        $this->ceo();
        $c = $this->newUser(['email' => 'new@example.test'])->assertCreated();
        $pw = $c->json('initial_password');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['login' => 'new@example.test', 'password' => $pw])->assertOk()->assertJsonPath('must_change_password', true);
        $this->getJson('/api/v1/companies')->assertStatus(403)->assertJsonPath('code', 'password_change_required');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('user.must_change_password', true);
        $this->postJson('/api/v1/auth/change-password', ['current_password' => $pw, 'password' => 'Brand-New-Passw0rd-77', 'password_confirmation' => 'Brand-New-Passw0rd-77'])->assertOk();
        $this->getJson('/api/v1/companies')->assertOk();
        $this->assertTrue(\App\Models\LoginEvent::query()->where('event', 'login')->exists());
    }
}
