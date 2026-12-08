<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes a plain-SQL backup of the ERP tables only (the hosting database may be shared with other
 * software, whose tables are never read or copied). Files are created with mode 0600.
 */
class DatabaseBackup
{
    /** Tables that belong to this application (exact names) and prefixes of its pivot/log tables. */
    private const TABLES = ['migrations', 'organizations', 'business_types', 'companies', 'branches', 'departments', 'users',
        'password_reset_tokens', 'sessions', 'roles', 'permissions', 'role_permissions', 'user_role_assignments', 'modules',
        'company_modules', 'settings', 'user_preferences', 'audit_logs', 'notifications', 'cache', 'cache_locks', 'jobs',
        'job_batches', 'failed_jobs'];

    /** @return array{tables:int, rows:int, bytes:int, companies:int, users:int} */
    public function write(string $file): array
    {
        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the backup folder.');
        }
        $fh = @fopen($file, 'w');
        if (! $fh) {
            throw new RuntimeException('Cannot write the backup file.');
        }
        @chmod($file, 0600);

        $pdo = DB::connection()->getPdo();
        $driver = DB::connection()->getDriverName();
        $rows = 0;
        $counts = [];
        fwrite($fh, '-- LSIT Business OS backup '.gmdate('c')."\n");
        if ($driver !== 'sqlite') {
            fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n");
        }
        foreach ($this->tables($driver) as $table) {
            $create = $driver === 'sqlite'
                ? (string) DB::scalar("SELECT sql FROM sqlite_master WHERE type='table' AND name = ?", [$table])
                : (string) (array_values((array) DB::selectOne("SHOW CREATE TABLE `$table`"))[1] ?? '');
            fwrite($fh, "DROP TABLE IF EXISTS `$table`;\n$create;\n");
            $n = 0;
            foreach (DB::table($table)->cursor() as $row) {
                $vals = array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), (array) $row);
                fwrite($fh, "INSERT INTO `$table` VALUES (".implode(',', $vals).");\n");
                $n++;
            }
            $counts[$table] = $n;
            $rows += $n;
        }
        if ($driver !== 'sqlite') {
            fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        }
        fclose($fh);
        clearstatcache(true, $file);

        $bytes = (int) filesize($file);
        if ($bytes < 200 || ! isset($counts['migrations'])) {
            @unlink($file);
            throw new RuntimeException('The backup looks empty, so it was discarded.');
        }

        return ['tables' => count($counts), 'rows' => $rows, 'bytes' => $bytes,
            'companies' => $counts['companies'] ?? 0, 'users' => $counts['users'] ?? 0];
    }

    /** @return list<string> */
    private function tables(string $driver): array
    {
        $names = $driver === 'sqlite'
            ? DB::table('sqlite_master')->where('type', 'table')->pluck('name')->all()
            : array_map(fn ($r) => array_values((array) $r)[0], DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));

        return array_values(array_filter($names, fn ($t) => in_array($t, self::TABLES, true)
            || preg_match('/^(user_|login_|personal_)/', (string) $t) === 1));
    }
}
