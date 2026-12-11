<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Module;
use App\Models\UserPreference;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class BranchAndRegistryTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
    }

    private function ceo()
    {
        return $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    // ---------- Branches ----------

    public function test_create_branch_generates_code_and_audits(): void
    {
        $it = $this->company('LSIT-IT');
        $res = $this->ceo()->postJson('/api/v1/branches', [
            'company_id' => $it->uuid, 'name' => 'Feni IT Center', 'branch_type' => 'training_center',
            'address' => 'Feni', 'email' => 'feni@test.example', 'opened_on' => '2024-02-01',
        ])->assertCreated();
        $this->assertSame('FIC', $res->json('data.code'));
        $this->assertSame('training_center', $res->json('data.branch_type'));
        $this->assertSame('active', $res->json('data.status'));
        $branch = $this->branch('FIC');
        $this->assertSame($it->id, $branch->company_id);
        $this->assertTrue(AuditLog::query()->where('action', 'branch.created')->where('branch_id', $branch->id)->where('company_id', $it->id)->exists());
    }

    public function test_duplicate_branch_code_blocked_per_company_but_allowed_across_companies(): void
    {
        $it = $this->company('LSIT-IT');
        $driving = $this->company('DRIVING');
        $this->ceo();
        $this->postJson('/api/v1/branches', ['company_id' => $it->uuid, 'name' => 'Another', 'code' => 'ramganj'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/branches', ['company_id' => $driving->uuid, 'name' => 'Ramganj Driving', 'code' => 'RAMGANJ'])->assertCreated();
        $this->postJson('/api/v1/branches', ['company_id' => $it->uuid, 'name' => 'ramganj it center'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/branches', ['company_id' => $it->uuid, 'name' => 'X', 'code' => 'bad code!'])->assertStatus(422);
        $this->assertSame(1, Branch::withoutGlobalScopes()->where('company_id', $it->id)->where('code', 'RAMGANJ')->count());
    }

    public function test_branch_needs_valid_visible_company_and_cannot_move_between_companies(): void
    {
        $it = $this->company('LSIT-IT');
        $driving = $this->company('DRIVING');
        $this->ceo();
        $this->postJson('/api/v1/branches', ['company_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'name' => 'Ghost'])->assertStatus(404);
        $this->postJson('/api/v1/branches', ['name' => 'No company'])->assertStatus(422);
        $this->patchJson('/api/v1/branches/'.$this->branch('RAMGANJ')->uuid, ['company_id' => $driving->uuid])->assertStatus(422);
        $this->assertSame($it->id, $this->branch('RAMGANJ')->company_id);
        $this->expectException(\LogicException::class);
        Branch::withoutGlobalScopes()->find($this->branch('RAMGANJ')->id)->update(['company_id' => $driving->id]);
    }

    public function test_branch_cross_company_access_is_blocked(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $it = $this->company('LSIT-IT');
        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency));
        $this->getJson('/api/v1/branches/'.$this->branch('RAMGANJ')->uuid)->assertStatus(404);
        $this->assertContains($this->postJson('/api/v1/branches', ['company_id' => $it->uuid, 'name' => 'Sneaky'])->status(), [403, 404]);
        $this->getJson('/api/v1/branches?company='.$it->uuid)->assertStatus(404);
        $this->assertContains($this->postJson('/api/v1/branches/'.$this->branch('RAMGANJ')->uuid.'/archive')->status(), [403, 404]);
        $this->assertSame('active', $this->branch('RAMGANJ')->status);
        // Their own company is visible but they hold no create permission
        $this->postJson('/api/v1/branches', ['company_id' => $agency->uuid, 'name' => 'Own'])->assertStatus(403);
        $this->assertCount(1, $this->getJson('/api/v1/branches')->json('data'));
    }

    public function test_branch_manager_cannot_create_or_edit(): void
    {
        $ram = $this->branch('RAMGANJ');
        $this->actingAs($this->makeUser('b@example.test', 'branch_manager', AccessService::BRANCH, null, $ram));
        $this->patchJson('/api/v1/branches/'.$ram->uuid, ['name' => 'Renamed'])->assertStatus(403);
        $this->postJson('/api/v1/branches', ['company_id' => $this->company('LSIT-IT')->uuid, 'name' => 'More'])->assertStatus(403);
        $this->assertSame('Ramganj IT Center', $ram->fresh()->name);
    }

    public function test_branch_lifecycle_and_primary_unit_rules(): void
    {
        $driving = $this->company('DRIVING');
        $main = $this->branch('MAIN') ?? null;
        $primary = Branch::withoutGlobalScopes()->where('company_id', $driving->id)->where('is_primary_unit', true)->firstOrFail();
        $this->ceo();
        $this->postJson('/api/v1/branches/'.$primary->uuid.'/archive')->assertStatus(422)->assertJsonPath('code', 'primary_unit');

        $new = $this->postJson('/api/v1/branches', ['company_id' => $driving->uuid, 'name' => 'Second Yard', 'is_primary_unit' => true])->assertCreated();
        $this->assertTrue($new->json('data.is_primary_unit'));
        $this->assertFalse($primary->fresh()->is_primary_unit, 'only one primary unit per company');
        $base = '/api/v1/branches/'.$primary->uuid;
        $this->postJson("$base/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson("$base/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->assertCount(1, $this->getJson('/api/v1/branches?company='.$driving->uuid)->json('data'));
        $this->assertCount(2, $this->getJson('/api/v1/branches?company='.$driving->uuid.'&status=all')->json('data'));
        $this->postJson("$base/restore")->assertOk()->assertJsonPath('data.status', 'active');
        // Phase 03.2: an unused branch can now be deleted for real; archive remains the way to keep history.
        $this->deleteJson($base)->assertOk();
        $this->assertNull(Branch::withoutGlobalScopes()->withTrashed()->where('uuid', $primary->uuid)->first());
        foreach (['branch.deactivated', 'branch.archived', 'branch.restored'] as $a) {
            $this->assertTrue(AuditLog::query()->where('action', $a)->exists(), $a);
        }
    }

    public function test_inactive_or_archived_company_rejects_new_branches(): void
    {
        $land = $this->company('LAND');
        $this->ceo();
        $this->postJson('/api/v1/companies/'.$land->uuid.'/deactivate')->assertOk();
        $this->postJson('/api/v1/branches', ['company_id' => $land->uuid, 'name' => 'New'])->assertStatus(422)->assertJsonPath('code', 'company_not_active');
        $this->postJson('/api/v1/companies/'.$land->uuid.'/activate')->assertOk();
        $this->postJson('/api/v1/branches', ['company_id' => $land->uuid, 'name' => 'New'])->assertCreated();
    }

    public function test_branch_search_filter_sort_pagination(): void
    {
        $this->ceo();
        $this->assertCount(2, $this->getJson('/api/v1/branches?q=it center')->json('data'));
        $it = $this->company('LSIT-IT');
        $this->assertCount(2, $this->getJson('/api/v1/branches?company='.$it->uuid)->json('data'));
        $this->assertSame(7, $this->getJson('/api/v1/branches')->json('meta.total'));
        $this->assertSame(['CHATKHIL', 'RAMGANJ'], collect($this->getJson('/api/v1/branches?company='.$it->uuid.'&sort=code')->json('data'))->pluck('code')->all());
        $this->assertCount(5, $this->getJson('/api/v1/branches?per_page=5')->json('data'));
        $this->getJson('/api/v1/branches?status=bogus')->assertStatus(422);
    }

    // ---------- Business types ----------

    public function test_business_types_are_data_and_manageable(): void
    {
        $this->ceo();
        $list = $this->getJson('/api/v1/business-types')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['education', 'agency', 'driving', 'land', 'other'], collect($list)->pluck('code')->all());
        $this->assertSame(2, collect($list)->firstWhere('code', 'education')['companies_count']);

        $res = $this->postJson('/api/v1/business-types', [
            'name' => 'Healthcare Services', 'name_bn' => 'স্বাস্থ্যসেবা', 'description' => 'Clinics', 'default_modules' => ['customers', 'accounting'],
        ])->assertCreated();
        $this->assertSame('healthcare_services', $res->json('data.code'));
        $this->postJson('/api/v1/business-types', ['name' => 'healthcare services'])->assertStatus(422);
        $this->postJson('/api/v1/business-types', ['name' => 'Bad', 'default_modules' => ['no_such_module']])->assertStatus(422);

        $this->patchJson('/api/v1/business-types/healthcare_services', ['name' => 'Health Care', 'name_bn' => 'হেলথ কেয়ার', 'default_modules' => ['crm']])
            ->assertOk()->assertJsonPath('data.name', 'Health Care')->assertJsonPath('data.default_modules.0', 'crm');
        $this->patchJson('/api/v1/business-types/healthcare_services', ['code' => 'changed'])->assertStatus(422);
        foreach (['business_type.created', 'business_type.updated'] as $a) {
            $this->assertTrue(AuditLog::query()->where('action', $a)->exists(), $a);
        }
    }

    public function test_business_type_in_use_cannot_be_deleted_and_changing_type_keeps_data(): void
    {
        $this->ceo();
        $this->deleteJson('/api/v1/business-types/education')->assertStatus(409)->assertJsonPath('code', 'in_use');   // used by companies: must be archived instead
        $this->assertNotNull(BusinessType::query()->where('code', 'education')->first());

        $mp = $this->company('MOBILE-POINT');
        $before = CompanyModule::withoutGlobalScopes()->where('company_id', $mp->id)->count();
        $this->patchJson('/api/v1/companies/'.$mp->uuid, ['business_type' => 'agency'])->assertOk()->assertJsonPath('data.business_type.code', 'agency');
        $this->assertSame($before, CompanyModule::withoutGlobalScopes()->where('company_id', $mp->id)->count(), 'changing type must not touch module data');
        $this->assertSame('Mobile Point', $mp->fresh()->name);
    }

    public function test_archived_business_type_cannot_be_chosen_but_existing_companies_keep_it(): void
    {
        $this->ceo();
        $this->postJson('/api/v1/business-types/land/archive')->assertOk()->assertJsonPath('data.status', 'archived');
        $this->postJson('/api/v1/business-types/land/archive')->assertStatus(422);
        $this->postJson('/api/v1/companies', ['name' => 'New Land Co', 'business_type' => 'land'])->assertStatus(422);
        $this->patchJson('/api/v1/companies/'.$this->company('DRIVING')->uuid, ['business_type' => 'land'])->assertStatus(422);
        $this->patchJson('/api/v1/companies/'.$this->company('LAND')->uuid, ['description' => 'still fine'])->assertOk()->assertJsonPath('data.business_type.code', 'land');
        $this->postJson('/api/v1/business-types/land/restore')->assertOk()->assertJsonPath('data.status', 'active');
    }

    // ---------- Module registry ----------

    public function test_registry_has_all_families_and_only_core_modules_are_implemented(): void
    {
        $this->ceo();
        $rows = collect($this->getJson('/api/v1/modules')->assertOk()->json('data'));
        foreach (['common', 'education', 'agency', 'driving', 'land', 'system'] as $family) {
            $this->assertTrue($rows->contains('family', $family), $family);
        }
        foreach (['leads', 'quotations', 'vehicles', 'license_tracking', 'case_management', 'deed_records', 'payroll', 'daily_closing'] as $k) {
            $this->assertSame('planned', $rows->firstWhere('key', $k)['status'], $k);
        }
        // Phase 04: accounting is real; Phase 10A adds education, courses, batches. Every other non-core module is still planned.
        $this->assertEqualsCanonicalizing(['dashboard', 'organization', 'access', 'audit', 'settings', 'accounting', 'finance', 'education', 'courses', 'batches', 'education_crm', 'students', 'admissions', 'student_attendance', 'examinations', 'certificates'], $rows->where('status', 'implemented')->pluck('key')->all());
        $this->assertSame('implemented', $rows->firstWhere('key', 'finance')['status']);
    }

    public function test_planned_modules_can_be_configured_but_are_never_operational(): void
    {
        $c = $this->company('LSIT-AGENCY');
        $this->ceo();
        $res = $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['quotations' => true, 'projects' => false]])->assertOk();
        $row = collect($res->json('data'))->firstWhere('key', 'quotations');
        $this->assertTrue($row['enabled']);
        $this->assertSame('planned', $row['status']);
        $this->assertFalse($row['operational'], 'a planned module is never presented as working');
        $profile = $this->getJson('/api/v1/companies/'.$c->uuid)->json('data');
        $this->assertGreaterThan($profile['operational_modules_count'], $profile['enabled_modules_count']);
        $this->assertSame(6, $profile['operational_modules_count'], '5 core modules + accounting (enabled by the common template)');
    }

    public function test_essential_modules_cannot_be_disabled_and_unknown_keys_are_rejected(): void
    {
        $c = $this->company('LAND');
        $this->ceo();
        $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['audit' => false]])->assertStatus(422);
        $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['nonsense' => true]])->assertStatus(422);
        $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['crm' => 'maybe']])->assertStatus(422);
        $audit = Module::query()->where('key', 'audit')->value('id');
        $this->assertTrue(CompanyModule::withoutGlobalScopes()->where(['company_id' => $c->id, 'module_id' => $audit])->value('is_enabled'));
    }

    public function test_enabling_and_disabling_modules_grants_no_permission_and_deletes_nothing(): void
    {
        $c = $this->company('LAND');
        $perms = \App\Models\Permission::query()->count();
        $links = \Illuminate\Support\Facades\DB::table('role_permissions')->count();
        $this->ceo();
        $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['crm' => true]])->assertOk();
        $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['crm' => false]])->assertOk();
        $this->assertSame($perms, \App\Models\Permission::query()->count());
        $this->assertSame($links, \Illuminate\Support\Facades\DB::table('role_permissions')->count());
        $this->assertTrue(CompanyModule::withoutGlobalScopes()->where('company_id', $c->id)->where('module_id', Module::query()->where('key', 'crm')->value('id'))->exists(), 'row kept, only flagged off');
        $this->assertTrue(AuditLog::query()->where('action', 'company.modules_updated')->where('company_id', $c->id)->exists());
    }

    public function test_apply_template_is_idempotent_and_never_removes(): void
    {
        $c = $this->company('LAND');
        $this->ceo();
        $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['crm' => false, 'quotations' => true]])->assertOk();
        $count = CompanyModule::withoutGlobalScopes()->where('company_id', $c->id)->count();
        $first = $this->postJson('/api/v1/companies/'.$c->uuid.'/modules/apply-template', ['business_type' => 'agency'])->assertOk();
        $second = $this->postJson('/api/v1/companies/'.$c->uuid.'/modules/apply-template', ['business_type' => 'agency'])->assertOk();
        $this->assertGreaterThan($count, CompanyModule::withoutGlobalScopes()->where('company_id', $c->id)->count());
        $this->assertSame([], $second->json('changes.added'));
        $rows = collect($second->json('data'));
        $this->assertFalse($rows->firstWhere('key', 'crm')['enabled'], 'explicitly disabled module stays disabled');
        $this->assertTrue($rows->firstWhere('key', 'quotations')['enabled']);
        $this->assertTrue($rows->firstWhere('key', 'deed_records')['enabled'], 'existing land config is never removed');
        $this->assertNotEmpty($first->json('changes.added'));
    }

    public function test_template_applies_from_database_not_hardcoded_company(): void
    {
        $this->ceo();
        $type = $this->postJson('/api/v1/business-types', ['name' => 'Retail', 'default_modules' => ['customers', 'accounting']])->json('data.code');
        $company = $this->postJson('/api/v1/companies', ['name' => 'Retail One', 'business_type' => $type])->json('data');
        $enabled = collect($this->getJson('/api/v1/companies/'.$company['id'].'/modules')->json('data'))->where('enabled', true)->pluck('key')->all();
        $this->assertContains('customers', $enabled);
        $this->assertContains('accounting', $enabled);
        $this->assertNotContains('students', $enabled);
    }

    public function test_archived_company_modules_and_settings_are_read_only(): void
    {
        $c = $this->company('LAND');
        $this->ceo()->postJson('/api/v1/companies/'.$c->uuid.'/archive')->assertOk();
        $this->putJson('/api/v1/companies/'.$c->uuid.'/modules', ['modules' => ['crm' => true]])->assertStatus(422);
        $this->putJson('/api/v1/companies/'.$c->uuid.'/settings', ['timezone' => 'Asia/Dhaka'])->assertStatus(422);
    }

    // ---------- Context switching ----------

    public function test_group_user_can_pick_all_companies_manager_cannot(): void
    {
        $this->ceo();
        $this->postJson('/api/v1/me/context', ['company_id' => null])->assertOk()->assertJsonPath('context.company_id', null);
        $this->getJson('/api/v1/me')->assertJsonPath('can_view_all_companies', true);
    }

    public function test_manager_context_is_limited_assigned_and_self_heals(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $it = $this->company('LSIT-IT');
        $user = $this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency);
        $this->actingAs($user);

        $me = $this->getJson('/api/v1/me')->assertOk();
        $me->assertJsonPath('can_view_all_companies', false)->assertJsonPath('context.company_id', $agency->uuid);
        $this->assertCount(1, $me->json('companies'));
        $this->postJson('/api/v1/me/context', ['company_id' => $it->uuid])->assertStatus(404);
        $this->postJson('/api/v1/me/context', ['company_id' => null])->assertStatus(403);
        $this->postJson('/api/v1/me/context', ['company_id' => $agency->uuid, 'branch_id' => $this->branch('RAMGANJ')->uuid])->assertStatus(404);
        $this->postJson('/api/v1/me/context', ['company_id' => 'zzzzzzzzzzzzzzzzzzzzzzzzzz'])->assertStatus(404);
    }

    public function test_changing_company_clears_branch_and_archived_context_is_handled(): void
    {
        $it = $this->company('LSIT-IT');
        $driving = $this->company('DRIVING');
        $ceo = $this->makeUser('ceo@example.test', 'ceo');
        $this->actingAs($ceo);
        $this->postJson('/api/v1/me/context', ['company_id' => $it->uuid, 'branch_id' => $this->branch('RAMGANJ')->uuid])
            ->assertOk()->assertJsonPath('context.branch_id', $this->branch('RAMGANJ')->uuid);
        $this->postJson('/api/v1/me/context', ['company_id' => $driving->uuid])->assertOk()->assertJsonPath('context.branch_id', null);
        $this->postJson('/api/v1/me/context', ['company_id' => $it->uuid, 'branch_id' => $this->branch('RAMGANJ')->uuid])->assertOk();

        $this->postJson('/api/v1/branches/'.$this->branch('RAMGANJ')->uuid.'/archive')->assertOk();
        $me = $this->getJson('/api/v1/me')->assertOk();
        $me->assertJsonPath('context.company_id', $it->uuid)->assertJsonPath('context.branch_id', null);
        $this->postJson('/api/v1/me/context', ['company_id' => $it->uuid, 'branch_id' => $this->branch('RAMGANJ')->uuid])->assertStatus(422);

        $this->postJson('/api/v1/companies/'.$it->uuid.'/archive')->assertOk();
        $me = $this->getJson('/api/v1/me')->assertOk();
        $me->assertJsonPath('context.company_id', null);
        $this->assertNotContains($it->uuid, collect($me->json('companies'))->pluck('id')->all());
        $this->postJson('/api/v1/me/context', ['company_id' => $it->uuid])->assertStatus(422);
        $this->assertSame(null, UserPreference::query()->where('user_id', $ceo->id)->value('current_company_id'));
    }

    public function test_inactive_company_stays_in_switcher_flagged(): void
    {
        $land = $this->company('LAND');
        $this->ceo()->postJson('/api/v1/companies/'.$land->uuid.'/deactivate')->assertOk();
        $row = collect($this->getJson('/api/v1/me')->json('companies'))->firstWhere('id', $land->uuid);
        $this->assertSame('inactive', $row['status']);
        $this->postJson('/api/v1/me/context', ['company_id' => $land->uuid])->assertOk();
    }

    // ---------- Activity history / audit ----------

    public function test_activity_history_is_scoped_and_permissioned(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $driving = $this->company('DRIVING');
        $this->ceo()->patchJson('/api/v1/companies/'.$agency->uuid, ['description' => 'a'])->assertOk();
        $this->patchJson('/api/v1/companies/'.$driving->uuid, ['description' => 'd'])->assertOk();
        $res = $this->getJson('/api/v1/companies/'.$agency->uuid.'/activity')->assertOk();
        $this->assertSame(['company.updated'], collect($res->json('data'))->pluck('action')->unique()->values()->all());
        $this->assertSame('Test ceo@example.test', $res->json('data.0.actor'));

        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $driving));
        $this->getJson('/api/v1/companies/'.$agency->uuid.'/activity')->assertStatus(404);
        $this->getJson('/api/v1/companies/'.$driving->uuid.'/activity')->assertOk();
        $this->actingAs($this->makeUser('b@example.test', 'branch_manager', AccessService::BRANCH, null, $this->branch('RAMGANJ')));
        $this->getJson('/api/v1/companies/'.$this->company('LSIT-IT')->uuid.'/activity')->assertStatus(403);
    }

    public function test_audit_chain_stays_intact_after_all_phase_02_operations(): void
    {
        $this->ceo();
        $c = $this->postJson('/api/v1/companies', ['name' => 'Chain Co', 'business_type' => 'agency', 'initial_branch' => ['name' => 'HQ']])->json('data.id');
        $this->putJson("/api/v1/companies/$c/settings", ['expense_threshold_minor' => 1000]);
        $this->postJson("/api/v1/companies/$c/deactivate");
        $this->postJson("/api/v1/companies/$c/archive");
        $this->postJson('/api/v1/business-types', ['name' => 'Chain Type']);
        $this->assertNull(app(AuditLogger::class)->verify());
        $this->assertTrue(AuditLog::query()->count() > 6);
    }

    public function test_audit_rows_never_contain_secrets_or_storage_paths(): void
    {
        $this->ceo();
        $c = $this->postJson('/api/v1/companies', ['name' => 'Secret Co', 'business_type' => 'other'])->json('data.id');
        $dump = json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString('password', strtolower($dump));
        $this->assertStringNotContainsString('company-logos', $dump);
        $this->assertStringNotContainsString(self::PASSWORD, $dump);
    }

    public function test_api_responses_never_leak_internal_ids_or_paths(): void
    {
        $this->ceo();
        $c = $this->company('LSIT-IT');
        $json = $this->getJson('/api/v1/companies/'.$c->uuid)->getContent();
        $this->assertStringNotContainsString('logo_path', $json);
        $this->assertStringNotContainsString('organization_id', $json);
        $this->assertStringNotContainsString('created_by', $json);
        $this->assertStringNotContainsString('"business_type_id"', $json);
    }
}
