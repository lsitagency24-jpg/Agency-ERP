<?php

namespace App\Console\Commands;

use App\Services\DatabaseBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Runs from the hosting Cron Job (every minute). Cheap when nothing changed. When a new code version
 * has been deployed by Git, it takes a database backup first and only then applies the additive
 * database updates. It never drops, truncates or resets anything.
 */
class LsitPostDeploy extends Command
{
    protected $signature = 'lsit:post-deploy
        {--legacy= : First run only: folder of the previous app install to copy .env and uploads from (copied, never moved)}
        {--data-dir= : Override the data folder (default: sibling folder "lsit-data")}
        {--version-file= : Override the deployed-version file (default: DEPLOY_VERSION in the code folder)}
        {--force : Retry a version that previously failed}
        {--status : Only print the last result}';

    protected $description = 'After a Git deploy: backup the database, run additive migrations and idempotent setup, record the result.';

    private const MAX_ATTEMPTS = 3;

    private string $stateDir = '';

    public function handle(DatabaseBackup $backup): int
    {
        $versionFile = $this->option('version-file') ?: base_path('DEPLOY_VERSION');
        $version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '';

        $dataDir = app()->bound('lsit.data_dir') ? app('lsit.data_dir') : null;
        if ($dataDir === null && is_file(base_path('.env'))) {
            $this->stateDir = storage_path('app/deploy');
        } elseif ($dataDir === null) {
            return $this->prepareDataDir();
        } else {
            $this->stateDir = $dataDir;
        }
        if (! is_dir($this->stateDir) && ! @mkdir($this->stateDir, 0700, true) && ! is_dir($this->stateDir)) {
            $this->error('Cannot create the state folder.');

            return self::FAILURE;
        }
        $state = $this->readState();

        if ($this->option('status')) {
            $this->line(json_encode($state ?: ['status' => 'no deployment recorded yet', 'code_version' => $version], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        if ($version === '') {
            return self::SUCCESS; // not a Git-deployed tree: nothing to do
        }
        if (($state['version'] ?? null) === $version) {
            if (($state['status'] ?? '') === 'ok') {
                return self::SUCCESS;
            }
            if (! $this->option('force') && ($state['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
                return self::FAILURE; // gave up; use --force after fixing the cause
            }
        }

        $lock = fopen($this->stateDir.'/post-deploy.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return self::SUCCESS; // another run is in progress
        }
        $attempts = (($state['version'] ?? null) === $version ? ($state['attempts'] ?? 0) : 0) + 1;

        try {
            $this->log("Deploy $version detected (attempt $attempts).");
            $file = $this->stateDir.'/backups/db-before-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $version).'-'.gmdate('Ymd-His').'.sql';
            $info = $backup->write($file);
            $this->log(sprintf('Backup OK: %d tables, %d rows, %d companies, %d users, %d bytes (%s).',
                $info['tables'], $info['rows'], $info['companies'], $info['users'], $info['bytes'], basename($file)));
            $this->pruneBackups();

            foreach (['migrate' => ['--force' => true], 'lsit:setup' => [], 'lsit:audit-verify' => [], 'config:clear' => [], 'route:clear' => [], 'view:clear' => [], 'event:clear' => []] as $cmd => $args) {
                $code = Artisan::call($cmd, $args);
                if ($code !== 0) {
                    throw new \RuntimeException("Step '$cmd' failed (exit $code).");
                }
                $this->log("Step OK: $cmd");
            }
            $this->writeState(['version' => $version, 'status' => 'ok', 'at' => gmdate('c'), 'attempts' => $attempts, 'backup' => basename($file)]);
            $this->log("Deploy $version finished OK.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->writeState(['version' => $version, 'status' => 'failed', 'at' => gmdate('c'), 'attempts' => $attempts,
                'message' => get_class($e).': '.substr($e->getMessage(), 0, 300)]);
            $this->log("Deploy $version FAILED: ".get_class($e).' — the database backup (if written) is in the backups folder; nothing was dropped.');

            return self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** First run on a freshly deployed tree: create the data folder and copy .env + uploads from the old install. */
    private function prepareDataDir(): int
    {
        $legacy = (string) $this->option('legacy');
        $target = (string) ($this->option('data-dir') ?: dirname(base_path()).'/lsit-data');
        if ($legacy === '' || ! is_file($legacy.'/.env')) {
            $this->error('No .env found. Pass --legacy=<folder of the previous install> once, or create the data folder by hand.');

            return self::FAILURE;
        }
        if (is_file($target.'/.env')) {
            return self::SUCCESS;
        }
        foreach (['', '/storage/app/private', '/storage/framework/cache/data', '/storage/framework/sessions', '/storage/framework/views', '/storage/logs', '/backups'] as $d) {
            @mkdir($target.$d, 0700, true);
        }
        // Copy (never move) so the previous install keeps working until the owner removes it.
        copy($legacy.'/.env', $target.'/.env');
        @chmod($target.'/.env', 0600);
        if (is_dir($legacy.'/storage/app/private')) {
            $this->copyDir($legacy.'/storage/app/private', $target.'/storage/app/private');
        }
        $this->info('Data folder prepared. The next run will continue the update.');

        return self::SUCCESS;
    }

    private function copyDir(string $from, string $to): void
    {
        @mkdir($to, 0700, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$from/$f") ? $this->copyDir("$from/$f", "$to/$f") : @copy("$from/$f", "$to/$f");
        }
    }

    private function pruneBackups(): void
    {
        $files = glob($this->stateDir.'/backups/db-before-*.sql') ?: [];
        rsort($files);
        foreach (array_slice($files, 14) as $old) {
            @unlink($old);
        }
    }

    private function readState(): array
    {
        $f = $this->stateDir.'/deploy-state.json';

        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }

    private function writeState(array $state): void
    {
        file_put_contents($this->stateDir.'/deploy-state.json', json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);
        @chmod($this->stateDir.'/deploy-state.json', 0600);
    }

    private function log(string $line): void
    {
        $dir = $this->stateDir.'/logs';
        @mkdir($dir, 0700, true);
        file_put_contents($dir.'/post-deploy.log', '['.gmdate('c').'] '.$line."\n", FILE_APPEND | LOCK_EX);
        $this->line($line);
    }
}
