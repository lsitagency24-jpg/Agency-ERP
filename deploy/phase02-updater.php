<?php
/**
 * LSIT Business OS — one-time release updater (non-destructive).
 *
 * Upload together with the release zip into the SITE DOCROOT (hPanel File Manager), edit the three
 * CONFIG lines + TOKEN, open  https://<site>/phase02-updater.php?token=<TOKEN>  to see the pre-flight
 * report, then add  &confirm=yes  to run. The script deletes itself and the zip when it succeeds.
 *
 * What it does, in order (stops and rolls back on the first failure):
 *   1. pre-flight checks (paths, .env, zip, DB connection, disk space)
 *   2. writes a SQL backup of every ERP table to  <APP_DIR>/../lsit-backups/  (mode 0600, outside the docroot)
 *   3. unpacks the release next to the live app, copies the existing .env and storage/app/private across
 *   4. swaps directories (old app kept as <APP_DIR>.bak-<time>; old public build kept as build.bak-<time>)
 *   5. runs  migrate --force  (additive migrations only)  and  lsit:setup  (idempotent)  and  lsit:audit-verify
 *   6. on any failure: swaps the old directories back (the database migration is additive, so old code still works)
 * It never touches other sites, never drops/truncates anything, and never prints secrets.
 */
declare(strict_types=1);

// ---------- CONFIG (edit these) ----------
const APP_DIR = '/home/u849379485/lsit-business-os';          // live application folder (outside docroot)
const DOCROOT = '/home/u849379485/domains/lsitagency.com/public_html/lsitoffice';   // CHECK in hPanel: the docroot of the ERP subdomain
const ZIP     = __DIR__ . '/lsit-business-os-RELEASE.zip';    // release zip uploaded next to this file
const TOKEN   = 'CHANGE-ME-TO-A-LONG-RANDOM-STRING';          // one-time secret; never reuse
// -----------------------------------------

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
if (TOKEN === 'CHANGE-ME-TO-A-LONG-RANDOM-STRING' || !isset($_GET['token']) || !hash_equals(TOKEN, (string) $_GET['token'])) {
    http_response_code(404);
    exit("Not found.\n");
}
@set_time_limit(600);
$run = ($_GET['confirm'] ?? '') === 'yes';
$stamp = date('Ymd-His');
$log = [];
$say = function (string $m) use (&$log) { $log[] = $m; echo $m . "\n"; @ob_flush(); @flush(); };

function envValue(string $file, string $key): ?string {
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*=\s*(.*)$/', $line, $m)) {
            return trim($m[1], " \t\"'");
        }
    }
    return null;
}

function rrmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) { if ($f === '.' || $f === '..') continue; $p = "$d/$f"; (is_dir($p) && !is_link($p)) ? rrmdir($p) : @unlink($p); }
    @rmdir($d);
}
function rcopy(string $from, string $to): void {
    if (is_file($from)) { @mkdir(dirname($to), 0775, true); copy($from, $to); return; }
    @mkdir($to, 0775, true);
    foreach (scandir($from) as $f) { if ($f === '.' || $f === '..') continue; rcopy("$from/$f", "$to/$f"); }
}

$say('LSIT Business OS updater — ' . ($run ? 'RUN' : 'PRE-FLIGHT ONLY (add &confirm=yes to run)'));
$problems = [];
$envFile = APP_DIR . '/.env';
if (!is_dir(APP_DIR) || !is_file(APP_DIR . '/artisan')) $problems[] = 'APP_DIR does not look like the ERP application.';
if (!is_file($envFile)) $problems[] = 'APP_DIR/.env is missing.';
if (!is_dir(DOCROOT) || !is_file(DOCROOT . '/index.php')) $problems[] = 'DOCROOT does not look like the ERP docroot (index.php missing).';
if (!is_file(ZIP)) $problems[] = 'Release zip not found next to this script.';
if (!class_exists('ZipArchive')) $problems[] = 'PHP zip extension is not available.';
if (version_compare(PHP_VERSION, '8.3.0', '<')) $problems[] = 'PHP 8.3+ required, found ' . PHP_VERSION;
if (is_dir(APP_DIR) && @disk_free_space(APP_DIR) !== false && disk_free_space(APP_DIR) < 400 * 1024 * 1024) $problems[] = 'Less than 400 MB free disk space.';

$pdo = null;
if (!$problems) {
    try {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', envValue($envFile, 'DB_HOST') ?? '127.0.0.1', envValue($envFile, 'DB_PORT') ?? '3306', envValue($envFile, 'DB_DATABASE'));
        $pdo = new PDO($dsn, envValue($envFile, 'DB_USERNAME'), envValue($envFile, 'DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $say('OK  database connection');
    } catch (Throwable $e) { $problems[] = 'Cannot connect to the database (' . get_class($e) . ').'; }
}
if ($problems) { foreach ($problems as $p) $say('FAIL ' . $p); exit("\nNothing was changed.\n"); }
foreach (['app folder', 'docroot', '.env', 'release zip', 'zip extension', 'PHP ' . PHP_VERSION, 'disk space'] as $c) $say("OK  $c");
if (!$run) exit("\nPre-flight passed. Nothing was changed. Add &confirm=yes to run the update.\n");

// ---------- 2. database backup ----------
$backupDir = dirname(APP_DIR) . '/lsit-backups';
@mkdir($backupDir, 0700, true);
$sqlFile = "$backupDir/db-before-update-$stamp.sql";
$fh = fopen($sqlFile, 'w'); chmod($sqlFile, 0600);
$tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
$erp = ['migrations', 'organizations', 'business_types', 'companies', 'branches', 'departments', 'users', 'password_reset_tokens', 'sessions', 'roles', 'permissions', 'role_permissions',
        'user_role_assignments', 'modules', 'company_modules', 'settings', 'user_preferences', 'audit_logs', 'notifications', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];
$counts = [];
fwrite($fh, "-- LSIT Business OS backup $stamp\nSET FOREIGN_KEY_CHECKS=0;\n");
foreach ($tables as $t) {
    if (!in_array($t, $erp, true) && !preg_match('/^(user_|login_|personal_)/', $t)) continue;
    $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
    fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n$create;\n");
    $n = 0;
    foreach ($pdo->query("SELECT * FROM `$t`", PDO::FETCH_ASSOC) as $row) {
        $vals = array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row);
        fwrite($fh, "INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n"); $n++;
    }
    $counts[$t] = $n;
}
fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n"); fclose($fh);
if (filesize($sqlFile) < 1000 || ($counts['companies'] ?? 0) < 1) { @unlink($sqlFile); $say('FAIL backup looks empty; stopping, nothing changed.'); exit; }
$say(sprintf('OK  database backup written (%d tables, %d companies, %d users, %s bytes) to %s', count($counts), $counts['companies'], $counts['users'] ?? 0, number_format(filesize($sqlFile)), basename($sqlFile)));
$say('    NOTE: this file is outside the docroot. Download it via File Manager if you want an off-server copy.');

// ---------- 3. unpack ----------
$new = APP_DIR . '.new-' . $stamp;
$old = APP_DIR . '.bak-' . $stamp;
$zip = new ZipArchive();
if ($zip->open(ZIP) !== true) { $say('FAIL cannot open zip'); exit; }
mkdir($new, 0775, true);
$zip->extractTo($new); $zip->close();
if (!is_file("$new/artisan") || !is_file("$new/vendor/autoload.php")) { rrmdir($new); $say('FAIL release zip is incomplete; nothing changed.'); exit; }
copy($envFile, "$new/.env"); chmod("$new/.env", 0600);
if (is_dir(APP_DIR . '/storage/app/private')) rcopy(APP_DIR . '/storage/app/private', "$new/storage/app/private");
foreach (['framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $d) @mkdir("$new/storage/$d", 0775, true);
@mkdir("$new/bootstrap/cache", 0775, true);
$version = trim((string) @file_get_contents("$new/VERSION"));
$say("OK  release $version unpacked; .env and private storage carried over");

// public files
$build = DOCROOT . '/build'; $buildNew = DOCROOT . '/build.new-' . $stamp; $buildOld = DOCROOT . '/build.bak-' . $stamp;
rcopy("$new/public/build", $buildNew);

$swapped = false; $buildSwapped = false;
$pubFiles = ['robots.txt', 'theme-init.js'];
$rollback = function () use (&$swapped, &$buildSwapped, $old, $new, $build, $buildOld, $buildNew, $say, $pubFiles, $stamp) {
    foreach ($pubFiles as $f) { if (is_file(DOCROOT . "/$f.bak-$stamp")) @rename(DOCROOT . "/$f.bak-$stamp", DOCROOT . "/$f"); }
    if ($buildSwapped) { @rename($build, $buildNew); @rename($buildOld, $build); }
    if ($swapped) { @rename(APP_DIR, $new); @rename($old, APP_DIR); }
    $say('ROLLED BACK: the previous application and assets are live again.');
};

try {
    // ---------- 4. swap ----------
    if (!rename(APP_DIR, $old)) throw new RuntimeException('cannot move current app aside');
    if (!rename($new, APP_DIR)) { rename($old, APP_DIR); throw new RuntimeException('cannot move new app into place'); }
    $swapped = true;
    if (is_dir($build)) { if (!rename($build, $buildOld)) throw new RuntimeException('cannot move old build aside'); }
    if (!rename($buildNew, $build)) throw new RuntimeException('cannot move new build into place');
    $buildSwapped = true;
    foreach ($pubFiles as $f) {
        if (!is_file(APP_DIR . "/public/$f")) continue;
        if (is_file(DOCROOT . "/$f")) copy(DOCROOT . "/$f", DOCROOT . "/$f.bak-$stamp");
        copy(APP_DIR . "/public/$f", DOCROOT . "/$f");
    }
    $say('OK  new application and assets are in place (old ones kept as *.bak-' . $stamp . ')');

    // ---------- 5. migrate + setup (in-process; exec functions are not needed) ----------
    require APP_DIR . '/vendor/autoload.php';
    $app = require APP_DIR . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    foreach ([['migrate', ['--force' => true]], ['lsit:setup', []], ['lsit:audit-verify', []], ['optimize:clear', []]] as [$cmd, $args]) {
        $code = $kernel->call($cmd, $args);
        $out = trim($kernel->output());
        $say("--- php artisan $cmd (exit $code)\n" . preg_replace('/(password|secret|token|key)\S*/i', '$1[hidden]', $out));
        if ($code !== 0) throw new RuntimeException("$cmd failed");
    }
} catch (Throwable $e) {
    $say('FAIL ' . get_class($e) . ': ' . $e->getMessage());
    $rollback();
    exit("\nUpdate failed and was rolled back. Database backup: $sqlFile\n");
}

// ---------- 6. finish ----------
$say("\nSUCCESS: release $version is live. Verify the site, then delete the *.bak-$stamp folders when you are satisfied.");
$say('Rollback (if needed): rename ' . basename(APP_DIR) . ' -> ' . basename(APP_DIR) . '.failed, rename ' . basename($old) . ' -> ' . basename(APP_DIR) . ', and build.bak-' . $stamp . ' -> build. The database changes are additive, so the old code keeps working.');
@unlink(ZIP);
@unlink(__FILE__);
$say('The updater and the zip have been deleted.');
