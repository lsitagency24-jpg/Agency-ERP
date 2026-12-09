<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class SetupAndAuditTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    public function test_setup_is_idempotent_and_never_creates_users(): void
    {
        $this->seedWorld();
        $counts = fn () => AccessService::runAsSystem(fn () => [
            Company::query()->count(), \App\Models\Branch::query()->count(),
            \App\Models\Role::query()->count(), \App\Models\Permission::query()->count(), Setting::query()->count(),
        ]);
        $first = $counts();
        $this->seedWorld();
        $this->seedWorld();
        $this->assertSame($first, $counts());
        $this->assertSame(6, $first[0]);
        $this->assertSame(0, User::query()->count());
    }

    public function test_setup_promotes_planned_education_modules_and_switches_workspace_on_for_authorised_companies(): void
    {
        $this->seedWorld();
        // Simulate a live database created before Phase 10A: registry rows still planned, company rows missing.
        \Illuminate\Support\Facades\DB::table('modules')->whereIn('key', ['education', 'courses', 'batches'])->update(['status' => 'planned']);
        $ids = \Illuminate\Support\Facades\DB::table('modules')->whereIn('key', ['education', 'courses', 'batches'])->pluck('id');
        \Illuminate\Support\Facades\DB::table('company_modules')->whereIn('module_id', $ids)->delete();
        $this->seedWorld();
        $co = Company::withoutGlobalScopes()->where('code', 'LSIT-IT')->first();
        $this->assertTrue(app(\App\Services\Education\EducationService::class)->workspaceEnabled($co));
        $off = Company::withoutGlobalScopes()->where('code', 'DRIVING')->first();
        $this->assertFalse(app(\App\Services\Education\EducationService::class)->workspaceEnabled($off));
    }

    public function test_expense_threshold_default_is_bdt_3000_in_settings(): void
    {
        $this->seedWorld();
        $row = Setting::query()->where('key', 'expenses.approval_threshold')->firstOrFail();
        $this->assertSame(300000, $row->value['amount_minor']);
        $this->assertSame('BDT', $row->value['currency']);
    }

    public function test_audit_chain_verifies_and_detects_tampering(): void
    {
        $this->seedWorld();
        $logger = app(AuditLogger::class);
        $logger->record('test.one', ['actor' => null]);
        $logger->record('test.two', ['actor' => null]);
        $this->assertNull($logger->verify());

        \Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'test.one')->update(['action' => 'test.changed']);
        $this->assertNotNull($logger->verify());
    }

    public function test_audit_rows_are_immutable_through_the_model(): void
    {
        $this->seedWorld();
        $row = app(AuditLogger::class)->record('test.row', ['actor' => null]);
        $this->expectException(\LogicException::class);
        $row->update(['action' => 'x']);
    }

    public function test_audit_redacts_secrets(): void
    {
        $this->seedWorld();
        $row = app(AuditLogger::class)->record('test.redact', ['actor' => null, 'new' => ['password' => 'Abc-123-Abc-123', 'note' => 'ok']]);
        $this->assertStringNotContainsString('Abc-123', json_encode($row->fresh()->toArray()));
    }

    public function test_create_admin_command_refuses_duplicate_email_and_prints_no_password(): void
    {
        $this->seedWorld();
        $this->artisan('lsit:create-admin', ['--name' => 'Owner', '--email' => 'owner@example.test', '--role' => 'ceo', '--generate' => true])
            ->doesntExpectOutputToContain('Password:')->assertSuccessful();
        $this->assertSame(1, User::query()->count());
        $this->artisan('lsit:create-admin', ['--name' => 'Other', '--email' => 'OWNER@example.test', '--role' => 'ceo', '--generate' => true])->assertFailed();
        $this->assertSame(1, User::query()->count());
        foreach (glob(storage_path('app/private/setup/admin-credentials-*.txt')) ?: [] as $f) {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($f)), -4));
            @unlink($f);
        }
    }

    public function test_sensitive_files_are_not_inside_the_public_directory(): void
    {
        foreach (['.env', '.env.example', 'composer.json', 'artisan', 'storage', 'vendor', 'database'] as $name) {
            $this->assertFileDoesNotExist(public_path($name), "$name must not be web-accessible");
        }
        $body = $this->followingRedirects()->get('/.env')->getContent(); // guests are sent to the login shell, never a file
        $this->assertStringNotContainsString('APP_KEY', $body);
        $this->assertStringNotContainsString('DB_PASSWORD', $body);
    }
}
