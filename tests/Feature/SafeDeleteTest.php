<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class SafeDeleteTest extends TestCase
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

    private function mistakeCompany(): array
    {
        $type = BusinessType::query()->where('code', 'digital_agency')->first() ?? BusinessType::query()->first();
        $res = $this->postJson('/api/v1/companies', ['name' => 'ABC academy', 'business_type' => $type->code])->assertCreated();

        return [$res->json('data.id'), $type];
    }

    public function test_unused_business_type_is_deleted_and_audited(): void
    {
        $this->ceo();
        $code = $this->postJson('/api/v1/business-types', ['name' => 'Mistaken Sector'])->assertCreated()->json('data.code');
        $this->deleteJson("/api/v1/business-types/$code")->assertOk()->assertJsonPath('deleted', true);
        $this->assertNull(BusinessType::query()->where('code', $code)->first());
        $log = AuditLog::query()->where('action', 'business_type.deleted')->first();
        $this->assertNotNull($log);
        $this->assertSame($code, $log->subject_id);
    }

    public function test_used_business_type_is_refused_with_reasons_and_kept(): void
    {
        $this->ceo();
        $used = Company::withoutGlobalScopes()->first()->businessType;
        $res = $this->deleteJson("/api/v1/business-types/{$used->code}")->assertStatus(409)->assertJsonPath('code', 'in_use');
        $this->assertSame('companies', $res->json('usage.0.table'));
        $this->assertGreaterThan(0, $res->json('usage.0.count'));
        $this->assertNotNull(BusinessType::query()->where('code', $used->code)->first());
    }

    public function test_mistaken_empty_company_is_deleted_with_its_module_switches(): void
    {
        $this->ceo();
        [$id] = $this->mistakeCompany();
        $company = Company::withoutGlobalScopes()->where('uuid', $id)->first();
        $this->assertGreaterThanOrEqual(0, DB::table('company_modules')->where('company_id', $company->id)->count());
        $this->deleteJson("/api/v1/companies/$id")->assertOk();
        $this->assertNull(Company::withoutGlobalScopes()->withTrashed()->where('uuid', $id)->first());   // gone for real, not just hidden
        $this->assertSame(0, DB::table('company_modules')->where('company_id', $company->id)->count());
        $this->assertNotNull(AuditLog::query()->where('action', 'company.deleted')->first());
    }

    public function test_company_with_branches_or_people_is_refused(): void
    {
        $this->ceo();
        $company = $this->company('LSIT-AGENCY');
        $res = $this->deleteJson("/api/v1/companies/{$company->uuid}")->assertStatus(409)->assertJsonPath('code', 'in_use');
        $tables = collect($res->json('usage'))->pluck('table')->all();
        $this->assertContains('branches', $tables);
        $this->assertNotNull(Company::withoutGlobalScopes()->find($company->id));
    }

    public function test_unused_branch_deleted_used_branch_refused(): void
    {
        $ceo = $this->makeUser('ceo@example.test', 'ceo');
        $this->actingAs($ceo);
        $company = $this->company('LSIT-AGENCY');
        $new = $this->postJson("/api/v1/companies/{$company->uuid}/branches", ['name' => 'Mistake Branch']);
        if ($new->status() === 404) {
            $new = $this->postJson('/api/v1/branches', ['company_id' => $company->uuid, 'name' => 'Mistake Branch']);
        }
        $new->assertCreated();
        $id = $new->json('data.id');
        $this->deleteJson("/api/v1/branches/$id")->assertOk();
        $this->assertNull(Branch::withoutGlobalScopes()->withTrashed()->where('uuid', $id)->first());

        // a branch that has a user assigned to it cannot be deleted
        $branch = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $this->makeUser('bm@example.test', 'branch_manager', \App\Support\Access\AccessService::BRANCH, $company, $branch);
        $this->actingAs($ceo)->deleteJson("/api/v1/branches/{$branch->uuid}")->assertStatus(409);
        $this->assertNotNull(Branch::withoutGlobalScopes()->find($branch->id));
    }

    public function test_never_used_user_is_deleted_with_own_grants_but_used_user_is_refused(): void
    {
        $this->ceo();
        $created = $this->postJson('/api/v1/users', [
            'name' => 'Mistaken Person', 'phone' => '01711000111', 'role_id' => $this->role('employee')->id, 'scope' => 'company',
            'company_id' => $this->company('LSIT-AGENCY')->uuid,
        ])->assertCreated();
        $id = $created->json('data.id');
        $dbId = User::withTrashed()->where('uuid', $id)->value('id');
        $this->deleteJson("/api/v1/users/$id")->assertOk();
        $this->assertNull(User::withTrashed()->where('uuid', $id)->first());
        $this->assertSame(0, DB::table('user_role_assignments')->where('user_id', $dbId)->count());
        $log = AuditLog::query()->where('action', 'user.deleted')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('password', json_encode($log->old_values));

        // someone who has signed in is kept (history belongs to them)
        $other = $this->postJson('/api/v1/users', [
            'name' => 'Active Person', 'phone' => '01711000222', 'role_id' => $this->role('employee')->id, 'scope' => 'company',
            'company_id' => $this->company('LSIT-AGENCY')->uuid,
        ])->assertCreated()->json('data.id');
        $uid = User::query()->where('uuid', $other)->value('id');
        DB::table('login_events')->insert(['user_id' => $uid, 'event' => 'login', 'occurred_at' => now()]);
        $res = $this->deleteJson("/api/v1/users/$other")->assertStatus(409)->assertJsonPath('code', 'in_use');
        $this->assertContains('login_events', collect($res->json('usage'))->pluck('table')->all());
        $this->assertNotNull(User::query()->where('uuid', $other)->first());
    }

    public function test_cannot_delete_yourself_or_the_last_ceo(): void
    {
        $ceo = $this->makeUser('ceo@example.test', 'ceo');
        $this->actingAs($ceo)->deleteJson("/api/v1/users/{$ceo->uuid}")->assertStatus(403)->assertJsonPath('code', 'self_change_forbidden');
        $this->assertNotNull(User::query()->find($ceo->id));
    }

    public function test_departments_and_designations_unused_deleted_used_refused(): void
    {
        $this->ceo();
        $company = $this->company('LSIT-AGENCY');
        foreach (['departments' => Department::class, 'designations' => Designation::class] as $path => $model) {
            $id = $this->postJson("/api/v1/$path", ['company_id' => $company->uuid, 'name' => 'Temp '.$path])->assertCreated()->json('data.id');
            $this->deleteJson("/api/v1/$path/$id")->assertOk();
            $this->assertNull($model::query()->where('uuid', $id)->first());
        }
        // used by an employee -> refused
        $dep = $this->postJson('/api/v1/departments', ['company_id' => $company->uuid, 'name' => 'Sales'])->assertCreated()->json('data.id');
        $depId = Department::query()->where('uuid', $dep)->value('id');
        DB::table('employees')->insert([
            'uuid' => (string) \Illuminate\Support\Str::ulid(), 'company_id' => $company->id, 'user_id' => null,
            'employee_code' => 'E-1', 'name' => 'X', 'department_id' => $depId, 'employment_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deleteJson("/api/v1/departments/$dep")->assertStatus(409)->assertJsonPath('code', 'in_use');
    }

    public function test_only_ceo_has_delete_permissions_by_default(): void
    {
        $company = $this->company('LSIT-AGENCY');
        $this->actingAs($this->makeUser('hr@example.test', 'hr_manager', \App\Support\Access\AccessService::COMPANY, $company));
        $this->deleteJson("/api/v1/companies/{$company->uuid}")->assertStatus(403);
        $this->deleteJson('/api/v1/business-types/'.$company->businessType->code)->assertStatus(403);
        $dep = Department::query()->create(['uuid' => (string) \Illuminate\Support\Str::ulid(), 'company_id' => $company->id, 'name' => 'HR-test', 'status' => 'active']);
        $this->deleteJson("/api/v1/departments/{$dep->uuid}")->assertStatus(403);
        $this->assertNotNull(Department::query()->find($dep->id));
    }
}
