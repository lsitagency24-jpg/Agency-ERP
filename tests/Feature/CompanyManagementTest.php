<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class CompanyManagementTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Storage::fake('local');
    }

    private function ceo()
    {
        return $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function payload(array $over = []): array
    {
        return array_merge(['name' => 'Bright Future Traders', 'business_type' => 'other'], $over);
    }

    public function test_ceo_creates_company_with_branch_and_modules_in_one_transaction(): void
    {
        $res = $this->ceo()->postJson('/api/v1/companies', $this->payload([
            'name_bn' => 'ব্রাইট', 'email' => 'info@bright.test', 'phone' => '+880 1700-000000', 'website' => 'https://bright.test',
            'established_on' => '2020-01-15', 'expense_threshold_minor' => 500000,
            'initial_branch' => ['name' => 'Main Office', 'code' => 'main', 'address' => 'Dhaka'],
            'modules' => ['keys' => ['accounting', 'crm']],
        ]))->assertCreated();

        $this->assertSame('active', $res->json('data.status'));
        $this->assertSame('BFT', $res->json('data.code'));
        $this->assertSame(1, $res->json('data.branches_count'));
        $this->assertSame(500000, $res->json('data.threshold.amount_minor'));
        $this->assertSame('company', $res->json('data.threshold.source'));

        $company = $this->company('BFT');
        $branch = $company->branches()->withoutGlobalScopes()->first();
        $this->assertSame('MAIN', $branch->code);
        $this->assertTrue($branch->is_primary_unit);

        $mods = $this->getJson('/api/v1/companies/'.$company->uuid.'/modules')->json('data');
        $enabled = collect($mods)->where('enabled', true)->pluck('key')->sort()->values()->all();
        $this->assertSame(['access', 'accounting', 'audit', 'crm', 'dashboard', 'organization', 'settings'], $enabled);
        $this->assertTrue(AuditLog::query()->where('action', 'company.created')->where('company_id', $company->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'branch.created')->where('company_id', $company->id)->exists());
    }

    public function test_company_without_modules_key_gets_its_type_template(): void
    {
        $res = $this->ceo()->postJson('/api/v1/companies', $this->payload(['business_type' => 'driving']))->assertCreated();
        $mods = $this->getJson('/api/v1/companies/'.$res->json('data.id').'/modules')->json('data');
        $this->assertContains('vehicles', collect($mods)->where('enabled', true)->pluck('key')->all());
        $this->assertNotContains('students', collect($mods)->where('enabled', true)->pluck('key')->all());
    }

    public function test_optional_fields_stay_empty_and_nothing_is_invented(): void
    {
        $res = $this->ceo()->postJson('/api/v1/companies', $this->payload(['email' => '', 'description' => '  ']))->assertCreated();
        foreach (['email', 'phone', 'whatsapp', 'website', 'address', 'established_on', 'name_bn', 'description'] as $f) {
            $this->assertNull($res->json("data.$f"), $f);
        }
        $this->assertSame(0, $res->json('data.branches_count'));
        $this->assertSame('BDT', $res->json('data.currency'));
        $this->assertSame('Asia/Dhaka', $res->json('data.timezone'));
        $this->assertSame(300000, $res->json('data.threshold.amount_minor'));
        $this->assertSame('organization', $res->json('data.threshold.source'));
    }

    public function test_manager_cannot_create_company_and_cannot_elevate(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency));
        $this->postJson('/api/v1/companies', $this->payload())->assertStatus(403);
        $this->patchJson('/api/v1/companies/'.$agency->uuid, ['name' => 'Hacked'])->assertStatus(403);
        $this->postJson('/api/v1/companies/'.$agency->uuid.'/archive')->assertStatus(403);
        $this->putJson('/api/v1/companies/'.$agency->uuid.'/settings', ['expense_threshold_minor' => 9])->assertStatus(403);
        $this->putJson('/api/v1/companies/'.$agency->uuid.'/modules', ['modules' => ['crm' => true]])->assertStatus(403);
        $this->postJson('/api/v1/business-types', ['name' => 'X'])->assertStatus(403);
        $this->assertSame('LSIT Agency', $agency->fresh()->name);
    }

    public function test_manager_with_explicit_scoped_permission_can_edit_only_own_company(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $driving = $this->company('DRIVING');
        $user = $this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency);
        $role = $this->role('company_manager');
        $role->permissions()->attach(\App\Models\Permission::query()->where('key', 'organization.company.update')->value('id'));
        app(AccessService::class)->forget();
        $this->actingAs($user);

        $this->patchJson('/api/v1/companies/'.$agency->uuid, ['description' => 'Updated by manager'])->assertOk();
        $this->patchJson('/api/v1/companies/'.$driving->uuid, ['description' => 'x'])->assertStatus(404);
    }

    public function test_unauthenticated_requests_are_rejected_on_new_endpoints(): void
    {
        $c = $this->company('LAND');
        foreach (['get' => ['/companies/'.$c->uuid.'/modules', '/companies/'.$c->uuid.'/settings', '/companies/'.$c->uuid.'/activity', '/business-types', '/modules']] as $m => $uris) {
            foreach ($uris as $u) {
                $this->getJson('/api/v1'.$u)->assertStatus(401);
            }
        }
        $this->postJson('/api/v1/companies', $this->payload())->assertStatus(401);
        $this->postJson('/api/v1/branches', [])->assertStatus(401);
    }

    public function test_duplicate_company_name_is_rejected_case_insensitively(): void
    {
        $this->ceo()->postJson('/api/v1/companies', $this->payload(['name' => 'life support it institute']))
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/companies', $this->payload())->assertCreated();
        $this->postJson('/api/v1/companies', $this->payload(['name' => 'BRIGHT FUTURE TRADERS']))->assertStatus(422);
    }

    public function test_generated_codes_never_collide(): void
    {
        $a = $this->ceo()->postJson('/api/v1/companies', $this->payload(['name' => 'Alpha Beta Co']))->json('data.code');
        $b = $this->postJson('/api/v1/companies', $this->payload(['name' => 'Alpha Bravo Cafe']))->json('data.code');
        $this->assertNotSame($a, $b);
        $this->assertSame(Company::withoutGlobalScopes()->count(), Company::withoutGlobalScopes()->distinct('code')->count('code'));
    }

    public function test_validation_rules(): void
    {
        $this->ceo();
        $bad = [
            ['email' => 'nope'], ['website' => 'javascript:alert(1)'], ['phone' => 'abc'], ['established_on' => '2999-01-01'],
            ['business_type' => 'nonexistent'], ['timezone' => 'Mars/Base'], ['currency' => 'bdt'], ['expense_threshold_minor' => -1],
            ['expense_threshold_minor' => 12.5], ['initial_branch' => ['code' => 'X1']],
        ];
        foreach ($bad as $over) {
            $this->postJson('/api/v1/companies', $this->payload($over))->assertStatus(422);
        }
        $this->assertSame(6, Company::withoutGlobalScopes()->count());
    }

    public function test_update_records_before_and_after_in_audit_and_ignores_code(): void
    {
        $c = $this->company('WFA');
        $this->ceo()->patchJson('/api/v1/companies/'.$c->uuid, ['description' => 'New text', 'phone' => '+8801711111111'])->assertOk();
        $log = AuditLog::query()->where('action', 'company.updated')->latest('id')->first();
        $this->assertSame('New text', $log->new_values['description']);
        $this->assertNull($log->old_values['description']);

        $this->patchJson('/api/v1/companies/'.$c->uuid, ['code' => 'HACK'])->assertStatus(422);
        $this->patchJson('/api/v1/companies/'.$c->uuid, ['status' => 'archived'])->assertStatus(422);
        $this->assertSame('WFA', $c->fresh()->code);
        $count = AuditLog::query()->count();
        $this->patchJson('/api/v1/companies/'.$c->uuid, ['description' => 'New text'])->assertOk();
        $this->assertSame($count, AuditLog::query()->count(), 'a no-op update must not write an audit row');
    }

    public function test_status_lifecycle_activate_deactivate_archive_restore(): void
    {
        $c = $this->company('LAND');
        $base = '/api/v1/companies/'.$c->uuid;
        $this->ceo()->postJson("$base/activate")->assertStatus(422);
        $this->postJson("$base/restore")->assertStatus(422);
        $this->postJson("$base/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson("$base/deactivate")->assertStatus(422);
        $this->postJson("$base/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson("$base/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->postJson("$base/activate")->assertStatus(422);
        $this->postJson("$base/restore")->assertOk()->assertJsonPath('data.status', 'active');
        foreach (['company.deactivated', 'company.activated', 'company.archived', 'company.restored'] as $action) {
            $this->assertTrue(AuditLog::query()->where('action', $action)->exists(), $action);
        }
        $this->assertNotNull(Company::withoutGlobalScopes()->find($c->id), 'archive must never delete the row');
        $this->deleteJson($base)->assertStatus(409)->assertJsonPath('code', 'in_use');   // has branches/people: delete refused, row kept
        $this->assertNotNull(Company::withoutGlobalScopes()->find($c->id));
    }

    public function test_archived_hidden_by_default_but_listed_with_filter_and_data_kept(): void
    {
        $c = $this->company('LAND');
        $this->ceo()->postJson('/api/v1/companies/'.$c->uuid.'/archive')->assertOk();
        $res = $this->getJson('/api/v1/companies')->assertOk();
        $this->assertCount(5, $res->json('data'));
        $this->assertSame(1, $res->json('summary.archived'));
        $this->assertCount(1, $this->getJson('/api/v1/companies?status=archived')->json('data'));
        $this->assertCount(6, $this->getJson('/api/v1/companies?status=all')->json('data'));
        $this->getJson('/api/v1/companies/'.$c->uuid)->assertOk()->assertJsonPath('data.status', 'archived');
    }

    public function test_search_filter_sort_and_pagination(): void
    {
        $this->ceo();
        $this->assertSame(['Mobile Point'], collect($this->getJson('/api/v1/companies?q=mobile')->json('data'))->pluck('name')->all());
        $this->assertSame(['Mobile Point'], collect($this->getJson('/api/v1/companies?q=MOBILE-POINT')->json('data'))->pluck('name')->all());
        $this->assertCount(2, $this->getJson('/api/v1/companies?business_type=agency')->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/companies?q='.urlencode('%'))->json('data'), 'wildcards are escaped');

        $names = collect($this->getJson('/api/v1/companies?sort=name&dir=desc')->json('data'))->pluck('name')->all();
        $sorted = $names;
        rsort($sorted, SORT_NATURAL | SORT_FLAG_CASE);
        $this->assertSame($sorted, $names);
        $this->getJson('/api/v1/companies?sort=password')->assertStatus(422);

        $p = $this->getJson('/api/v1/companies?per_page=5&page=2')->assertOk();
        $this->assertCount(1, $p->json('data'));
        $this->assertSame(6, $p->json('meta.total'));
        $this->assertSame(2, $p->json('meta.last_page'));
        $this->getJson('/api/v1/companies?sort=business_type')->assertOk();
    }

    public function test_company_profile_has_real_counts_and_no_fake_numbers(): void
    {
        $it = $this->company('LSIT-IT');
        $this->makeUser('m1@example.test', 'company_manager', AccessService::COMPANY, $it);
        $this->makeUser('b1@example.test', 'branch_manager', AccessService::BRANCH, $it, $this->branch('RAMGANJ'));
        $res = $this->ceo()->getJson('/api/v1/companies/'.$it->uuid)->assertOk();
        $this->assertSame(2, $res->json('data.branches_count'));
        $this->assertSame(2, $res->json('data.assigned_users_count'));
        $this->assertSame(10, $res->json('data.operational_modules_count') - 5, 'accounting, the eight education modules (education, courses, batches, students, admissions, student_attendance, examinations, certificates) and the Education CRM are operational beyond the core set for Life Support IT');
        $this->assertGreaterThan(5, $res->json('data.enabled_modules_count'));
        $this->assertArrayNotHasKey('revenue', $res->json('data'));
        $this->assertTrue($res->json('data.abilities.update'));
    }

    public function test_logo_upload_validates_type_size_and_content_and_serves_authorized_only(): void
    {
        $c = $this->company('LAND');
        $this->ceo();
        $png = UploadedFile::fake()->image('logo.png', 120, 120);
        $this->post('/api/v1/companies/'.$c->uuid.'/logo', ['logo' => $png], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.has_logo', true);
        $path = $c->fresh()->logo_path;
        $this->assertStringStartsWith('company-logos/', $path);
        $this->assertStringNotContainsString('logo.png', $path);
        Storage::disk('local')->assertExists($path);
        $this->get('/api/v1/companies/'.$c->uuid.'/logo')->assertOk()->assertHeader('Content-Type', 'image/png');

        $json = ['Accept' => 'application/json'];
        $this->post('/api/v1/companies/'.$c->uuid.'/logo', ['logo' => UploadedFile::fake()->create('x.php', 5, 'application/x-php')], $json)->assertStatus(422);
        $this->post('/api/v1/companies/'.$c->uuid.'/logo', ['logo' => UploadedFile::fake()->createWithContent('evil.png', '<?php system($_GET[1]);')], $json)->assertStatus(422);
        $this->post('/api/v1/companies/'.$c->uuid.'/logo', ['logo' => UploadedFile::fake()->createWithContent('a.svg', '<svg onload="alert(1)"/>')], $json)->assertStatus(422);
        $this->post('/api/v1/companies/'.$c->uuid.'/logo', ['logo' => UploadedFile::fake()->image('big.png', 100, 100)->size(2048)], $json)->assertStatus(422);
        $this->assertSame($path, $c->fresh()->logo_path, 'a rejected upload must not replace the logo');

        $this->deleteJson('/api/v1/companies/'.$c->uuid.'/logo')->assertOk()->assertJsonPath('data.has_logo', false);
        Storage::disk('local')->assertMissing($path);

        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $this->company('DRIVING')));
        $this->get('/api/v1/companies/'.$c->uuid.'/logo')->assertStatus(404);
    }

    public function test_settings_inheritance_global_company_branch(): void
    {
        $it = $this->company('LSIT-IT');
        $ram = $this->branch('RAMGANJ');
        $this->ceo();
        $u = '/api/v1/companies/'.$it->uuid.'/settings';

        $s = $this->getJson($u)->assertOk()->json('data');
        $this->assertSame(300000, $s['expense_approval_threshold']['effective_amount_minor']);
        $this->assertTrue($s['expense_approval_threshold']['inherited']);
        $this->assertSame('organization', $s['expense_approval_threshold']['source']);

        $s = $this->putJson($u, ['expense_threshold_minor' => 450000, 'timezone' => 'Asia/Kolkata', 'preferred_locale' => 'bn'])->assertOk()->json('data');
        $this->assertSame(450000, $s['expense_approval_threshold']['effective_amount_minor']);
        $this->assertFalse($s['expense_approval_threshold']['inherited']);
        $this->assertSame('Asia/Kolkata', $s['timezone']);
        $this->assertSame(300000, $s['expense_approval_threshold']['global_amount_minor']);

        $b = $this->patchJson('/api/v1/branches/'.$ram->uuid, ['expense_threshold_minor' => 100000])->assertOk()->json('data');
        $this->assertSame(100000, $b['threshold']['amount_minor']);
        $this->assertSame('branch', $b['threshold']['source']);
        $b = $this->getJson($u)->json('data.branches');
        $this->assertSame('branch', collect($b)->firstWhere('code', 'RAMGANJ')['source']);
        $this->assertSame('company', collect($b)->firstWhere('code', 'CHATKHIL')['source']);

        // null = inherit again
        $this->patchJson('/api/v1/branches/'.$ram->uuid, ['expense_threshold_minor' => null])->assertOk()->assertJsonPath('data.threshold.source', 'company');
        $this->putJson($u, ['expense_threshold_minor' => null])->assertOk()->assertJsonPath('data.expense_approval_threshold.inherited', true);
        $this->assertSame(0, Setting::query()->where('scope_type', 'company')->where('key', 'expenses.approval_threshold')->count());
        // the global value was never touched
        $this->assertSame(300000, Setting::query()->where('scope_type', 'organization')->where('key', 'expenses.approval_threshold')->first()->value['amount_minor']);
        foreach (['company.expense_threshold_changed', 'branch.expense_threshold_changed', 'company.settings_updated'] as $a) {
            $this->assertTrue(AuditLog::query()->where('action', $a)->exists(), $a);
        }
        $this->putJson($u, ['expense_threshold_minor' => 'abc'])->assertStatus(422);
        $this->putJson($u, ['expense_threshold_minor' => -5])->assertStatus(422);
    }

    public function test_changing_branch_threshold_needs_settings_permission(): void
    {
        $it = $this->company('LSIT-IT');
        $ram = $this->branch('RAMGANJ');
        $user = $this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $it);
        $this->role('company_manager')->permissions()->attach(\App\Models\Permission::query()->whereIn('key', ['organization.branch.update'])->pluck('id'));
        app(AccessService::class)->forget();
        $this->actingAs($user);
        $this->patchJson('/api/v1/branches/'.$ram->uuid, ['address' => 'Somewhere'])->assertOk();
        $this->patchJson('/api/v1/branches/'.$ram->uuid, ['expense_threshold_minor' => 1])->assertStatus(403);
    }

    public function test_existing_data_is_preserved_by_setup_rerun(): void
    {
        $this->ceo();
        $ids = Company::withoutGlobalScopes()->orderBy('id')->pluck('uuid', 'code')->all();
        $this->patchJson('/api/v1/companies/'.$this->company('LAND')->uuid, ['description' => 'edited'])->assertOk();
        $this->postJson('/api/v1/companies/'.$this->company('DRIVING')->uuid.'/modules/apply-template')->assertOk();
        $this->putJson('/api/v1/companies/'.$this->company('DRIVING')->uuid.'/modules', ['modules' => ['vehicles' => false]])->assertOk();

        app(\App\Services\SetupService::class)->run();
        $this->assertSame($ids, Company::withoutGlobalScopes()->orderBy('id')->pluck('uuid', 'code')->all());
        $this->assertSame('edited', $this->company('LAND')->description);
        $vehicles = collect($this->getJson('/api/v1/companies/'.$this->company('DRIVING')->uuid.'/modules')->json('data'))->firstWhere('key', 'vehicles');
        $this->assertFalse($vehicles['enabled'], 'setup must not re-enable a module an administrator disabled');
        $this->assertSame(7, \App\Models\Branch::withoutGlobalScopes()->count());
        $this->assertNull(app(AuditLogger::class)->verify(), 'audit chain intact');
    }
}
