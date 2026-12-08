<?php

namespace Tests\Feature;

use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
    }

    public function test_guest_gets_401_on_every_protected_api_route(): void
    {
        foreach (['/me', '/dashboard', '/companies', '/branches', '/settings', '/audit-logs'] as $uri) {
            $this->getJson('/api/v1'.$uri)->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/logout')->assertStatus(401);
        $this->postJson('/api/v1/auth/change-password')->assertStatus(401);
    }

    public function test_group_ceo_sees_all_six_companies(): void
    {
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
        $this->getJson('/api/v1/companies')->assertOk()->assertJsonCount(6, 'data');
    }

    public function test_company_manager_sees_only_their_company(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency));

        $res = $this->getJson('/api/v1/companies')->assertOk();
        $this->assertSame(['LSIT-AGENCY'], collect($res->json('data'))->pluck('code')->all());
    }

    public function test_foreign_company_returns_404_not_403_idor(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $other = $this->company('DRIVING');
        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency));

        $this->getJson('/api/v1/companies/'.$other->uuid)->assertStatus(404);
        $this->getJson('/api/v1/companies/'.$agency->uuid)->assertOk();
        $this->getJson('/api/v1/companies/does-not-exist')->assertStatus(404);
    }

    public function test_branch_manager_is_limited_to_their_branch(): void
    {
        $ramganj = $this->branch('RAMGANJ');
        $chatkhil = $this->branch('CHATKHIL');
        $this->actingAs($this->makeUser('b@example.test', 'branch_manager', AccessService::BRANCH, null, $ramganj));

        $codes = collect($this->getJson('/api/v1/branches')->assertOk()->json('data'))->pluck('code')->all();
        $this->assertSame(['RAMGANJ'], $codes);
        $this->getJson('/api/v1/branches/'.$chatkhil->uuid)->assertStatus(404);
        $this->getJson('/api/v1/branches/'.$ramganj->uuid)->assertOk();
    }

    public function test_employee_cannot_open_settings_or_audit_logs(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $this->actingAs($this->makeUser('e@example.test', 'employee', AccessService::COMPANY, $agency));
        $this->getJson('/api/v1/settings')->assertStatus(403);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
    }

    public function test_dashboard_counts_follow_scope_and_hide_setup_from_non_admins(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency));
        $json = $this->getJson('/api/v1/dashboard')->assertOk()->json();
        $this->assertSame(1, $json['counts']['companies']);
        $this->assertNull($json['setup']);
        $this->assertNull($json['recent_activity']);
    }

    public function test_user_without_any_role_gets_no_home_and_no_data(): void
    {
        $user = AccessService::runAsSystem(fn () => \App\Models\User::query()->create([
            'organization_id' => \App\Models\Organization::query()->firstOrFail()->id,
            'name' => 'Nobody', 'email' => 'n@example.test', 'password' => self::PASSWORD, 'is_active' => true,
        ]));
        $this->actingAs($user);
        $this->getJson('/api/v1/companies')->assertStatus(403);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('home_path', null);
    }

    public function test_cannot_switch_context_to_an_unauthorised_company(): void
    {
        $agency = $this->company('LSIT-AGENCY');
        $other = $this->company('DRIVING');
        $this->actingAs($this->makeUser('m@example.test', 'company_manager', AccessService::COMPANY, $agency));
        $this->postJson('/api/v1/me/context', ['company_id' => $other->uuid, 'branch_id' => null])->assertStatus(404);
    }

    public function test_page_urls_are_guarded_on_the_server(): void
    {
        $this->get('/ceo')->assertRedirect('/login');
        $this->get('/settings')->assertRedirect('/login');
        $this->get('/login')->assertOk();

        $agency = $this->company('LSIT-AGENCY');
        $this->actingAs($this->makeUser('e@example.test', 'employee', AccessService::COMPANY, $agency));
        $this->get('/settings')->assertRedirect('/employee');
        $this->get('/login')->assertRedirect('/employee');
    }

    public function test_security_headers_are_sent(): void
    {
        $res = $this->get('/login');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $res->assertHeader('X-Frame-Options');
        $this->assertStringContainsString("default-src 'self'", $res->headers->get('Content-Security-Policy'));
        $this->getJson('/api/v1/me')->assertHeader('Cache-Control');
    }
}
