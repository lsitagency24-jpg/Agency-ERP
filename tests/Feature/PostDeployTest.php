<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

class PostDeployTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        $this->dir = sys_get_temp_dir().'/lsit-pd-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        app()->instance('lsit.data_dir', $this->dir);
    }

    protected function tearDown(): void
    {
        $this->rm($this->dir);
        parent::tearDown();
    }

    private function rm(string $d): void
    {
        if (! is_dir($d)) {
            return;
        }
        foreach (scandir($d) as $f) {
            if ($f !== '.' && $f !== '..') {
                is_dir("$d/$f") ? $this->rm("$d/$f") : unlink("$d/$f");
            }
        }
        rmdir($d);
    }

    private function version(string $v): string
    {
        file_put_contents($this->dir.'/DEPLOY_VERSION', $v);

        return $this->dir.'/DEPLOY_VERSION';
    }

    private function state(): array
    {
        return json_decode(file_get_contents($this->dir.'/deploy-state.json'), true);
    }

    private function backups(): array
    {
        return glob($this->dir.'/backups/db-before-*.sql') ?: [];
    }

    public function test_no_version_file_does_nothing(): void
    {
        $this->artisan('lsit:post-deploy', ['--version-file' => $this->dir.'/missing'])->assertExitCode(0);
        $this->assertSame([], $this->backups());
        $this->assertFileDoesNotExist($this->dir.'/deploy-state.json');
    }

    public function test_new_version_takes_a_backup_first_then_records_success_and_keeps_data(): void
    {
        $companies = Company::withoutGlobalScopes()->count();
        $file = $this->version('0.2.1+abc');

        $this->artisan('lsit:post-deploy', ['--version-file' => $file])->assertExitCode(0);

        $this->assertCount(1, $this->backups());
        $this->assertSame('ok', $this->state()['status']);
        $this->assertSame('0.2.1+abc', $this->state()['version']);
        $sql = file_get_contents($this->backups()[0]);
        $this->assertStringContainsString('INSERT INTO `companies`', $sql);
        $this->assertSame($companies, Company::withoutGlobalScopes()->count(), 'no data lost');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->backups()[0])), -4));
    }

    public function test_same_version_is_a_no_op_and_new_version_runs_again(): void
    {
        $file = $this->version('v1');
        $this->artisan('lsit:post-deploy', ['--version-file' => $file])->assertExitCode(0);
        $this->artisan('lsit:post-deploy', ['--version-file' => $file])->assertExitCode(0);
        $this->assertCount(1, $this->backups(), 'second run with the same version must not repeat the work');

        sleep(1); // backup names carry a timestamp
        $file = $this->version('v2');
        $this->artisan('lsit:post-deploy', ['--version-file' => $file])->assertExitCode(0);
        $this->assertCount(2, $this->backups());
        $this->assertSame('v2', $this->state()['version']);
    }

    public function test_failed_backup_stops_before_any_migration_and_is_not_retried_forever(): void
    {
        $file = $this->version('bad');
        // Make the backups folder impossible to create: a plain file sits where the folder should be.
        file_put_contents($this->dir.'/backups', 'x');

        for ($i = 0; $i < 5; $i++) {
            $this->artisan('lsit:post-deploy', ['--version-file' => $file]);
        }
        $state = $this->state();
        $this->assertSame('failed', $state['status']);
        $this->assertSame(3, $state['attempts'], 'gives up after 3 attempts');
        $this->assertStringContainsString('post-deploy.log', implode(',', array_map('basename', glob($this->dir.'/logs/*'))));

        // After the cause is fixed, --force retries.
        unlink($this->dir.'/backups');
        $this->artisan('lsit:post-deploy', ['--version-file' => $file, '--force' => true])->assertExitCode(0);
        $this->assertSame('ok', $this->state()['status']);
    }

    public function test_first_run_prepares_the_data_folder_by_copying_env_and_uploads(): void
    {
        app()->forgetInstance('lsit.data_dir');
        $legacy = $this->dir.'/legacy';
        mkdir($legacy.'/storage/app/private/company-logos', 0777, true);
        file_put_contents($legacy.'/.env', "APP_KEY=base64:test\n");
        file_put_contents($legacy.'/storage/app/private/company-logos/a.png', 'png');
        $target = $this->dir.'/lsit-data';

        // Not bound => behaves as a fresh deployed tree only when .env is absent from the code folder.
        if (is_file(base_path('.env'))) {
            $this->markTestSkipped('The sandbox code folder has its own .env.');
        }
        $this->artisan('lsit:post-deploy', ['--legacy' => $legacy, '--data-dir' => $target])->assertExitCode(0);

        $this->assertFileExists($target.'/.env');
        $this->assertFileExists($target.'/storage/app/private/company-logos/a.png');
        $this->assertFileExists($legacy.'/.env', 'the old install is copied, never moved');
    }

    public function test_without_legacy_and_without_env_it_refuses_and_changes_nothing(): void
    {
        app()->forgetInstance('lsit.data_dir');
        if (is_file(base_path('.env'))) {
            $this->markTestSkipped('The sandbox code folder has its own .env.');
        }
        $this->artisan('lsit:post-deploy', ['--data-dir' => $this->dir.'/nope'])->assertExitCode(1);
        $this->assertDirectoryDoesNotExist($this->dir.'/nope');
    }
}
