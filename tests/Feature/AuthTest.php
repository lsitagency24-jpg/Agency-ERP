<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        RateLimiter::clear('x');
    }

    public function test_valid_login_succeeds_and_session_id_changes(): void
    {
        $this->makeUser('ceo@example.test', 'ceo');
        $this->withSession([])->getJson('/api/v1/me')->assertStatus(401);
        $before = session()->getId();

        $this->postJson('/api/v1/auth/login', ['login' => 'ceo@example.test', 'password' => self::PASSWORD])->assertOk();
        $this->assertAuthenticated();
        $this->assertNotSame($before, session()->getId());
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('home_path', '/ceo');
    }

    public function test_wrong_password_and_unknown_user_give_identical_generic_error(): void
    {
        $this->makeUser('a@example.test', 'ceo');
        $wrong = $this->postJson('/api/v1/auth/login', ['login' => 'a@example.test', 'password' => 'nope-nope-nope']);
        $unknown = $this->postJson('/api/v1/auth/login', ['login' => 'ghost@example.test', 'password' => 'nope-nope-nope']);
        $wrong->assertStatus(401);
        $this->assertSame($wrong->json(), $unknown->json());
        $this->assertGuest();
    }

    public function test_inactive_user_cannot_sign_in(): void
    {
        $this->makeUser('off@example.test', 'ceo', active: false);
        $this->postJson('/api/v1/auth/login', ['login' => 'off@example.test', 'password' => self::PASSWORD])->assertStatus(401);
        $this->assertGuest();
    }

    public function test_login_is_throttled_after_five_failures(): void
    {
        $this->makeUser('t@example.test', 'ceo');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => 't@example.test', 'password' => 'bad-bad-bad-1'])->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/login', ['login' => 't@example.test', 'password' => self::PASSWORD])
            ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
        $this->assertGuest();
    }

    public function test_logout_ends_session_and_is_audited(): void
    {
        $user = $this->makeUser('l@example.test', 'ceo');
        $this->actingAs($user)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertGuest();
        $this->assertTrue(AuditLog::query()->where('action', 'auth.logout')->exists());
    }

    public function test_failed_login_audit_never_stores_the_password_or_raw_identifier(): void
    {
        $this->postJson('/api/v1/auth/login', ['login' => 'secret-typed-here', 'password' => 'Hunter2-Hunter2']);
        $dump = json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString('Hunter2', $dump);
        $this->assertStringNotContainsString('secret-typed-here', $dump);
    }

    public function test_no_public_registration_route_exists(): void
    {
        foreach (['/register', '/api/v1/auth/register', '/api/v1/register'] as $uri) {
            $status = $this->postJson($uri, ['name' => 'x', 'email' => 'x@example.test', 'password' => self::PASSWORD])->getStatusCode();
            $this->assertContains($status, [404, 405], "$uri must not accept registrations");
        }
        $this->assertSame(0, \App\Models\User::query()->count());
    }

    public function test_password_recovery_is_honest_when_mail_is_not_configured(): void
    {
        config(['lsit.mail_configured' => false]);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'a@example.test'])
            ->assertStatus(503)->assertJsonPath('code', 'mail_not_configured');
    }

    public function test_change_password_enforces_rules_and_current_password(): void
    {
        $user = $this->makeUser('p@example.test', 'ceo');
        $this->actingAs($user)->postJson('/api/v1/auth/change-password', ['current_password' => 'wrong', 'password' => 'New-Password-123', 'password_confirmation' => 'New-Password-123'])->assertStatus(422);
        $this->actingAs($user)->postJson('/api/v1/auth/change-password', ['current_password' => self::PASSWORD, 'password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);
        $this->actingAs($user)->postJson('/api/v1/auth/change-password', ['current_password' => self::PASSWORD, 'password' => 'New-Password-123', 'password_confirmation' => 'New-Password-123'])->assertOk();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('New-Password-123', $user->fresh()->password));
    }
}
