<?php

/**
 * MariaDB/MySQL concurrency check for the accounting engine (SQLite cannot test row locks).
 * Usage (against a THROWAWAY database only; it runs migrate:fresh):
 *   DB_CONNECTION=mariadb DB_HOST=… DB_DATABASE=… DB_USERNAME=… DB_PASSWORD=… php tests/concurrency/accounting-concurrency.php
 * It starts several PHP processes that race on the same journal entries and then checks the ledger.
 */

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\JournalEntry;
use App\Models\CompanyModule;
use App\Models\Module;
use App\Models\Organization;
use App\Models\User;
use App\Services\Accounting\AccountingVerifier;
use App\Services\Accounting\BookService;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\PeriodService;
use App\Services\AssignmentService;
use App\Services\SetupService;
use App\Support\Access\AccessService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = $argv[1] ?? 'main';

if ($mode === 'worker') {
    [$_, $_, $action, $payload] = $argv;
    $out = [];
    AccessService::runAsSystem(function () use ($action, $payload, &$out) {
        $svc = app(JournalService::class);
        $actor = User::query()->first();
        foreach (explode(',', $payload) as $uuid) {
            try {
                $entry = JournalEntry::query()->where('uuid', $uuid)->firstOrFail();
                if ($action === 'post') {
                    $r = $svc->post($entry, $actor);
                    $out[] = $r['replayed'] ? 'replayed' : 'posted';
                } else {
                    $svc->reverse($entry, 'concurrency test reversal', '2027-03-11', $actor);
                    $out[] = 'reversed';
                }
            } catch (Throwable $e) {
                $out[] = 'error:'.class_basename($e).':'.($e instanceof App\Exceptions\RuleViolation ? $e->errorCode : mb_substr($e->getMessage(), 0, 80));
            }
        }
    });
    echo json_encode($out);
    exit(0);
}

// ---- main ----
fwrite(STDOUT, "Resetting the throwaway database…\n");
Artisan::call('migrate:fresh', ['--force' => true]);
app(SetupService::class)->run();
$result = AccessService::runAsSystem(function () {
    $org = Organization::query()->firstOrFail();
    $user = User::query()->create(['organization_id' => $org->id, 'name' => 'Concurrency', 'email' => 'c@example.test', 'password' => 'Correct-Horse-9-Battery', 'is_active' => true]);
    $company = App\Models\Company::query()->where('code', 'LSIT-IT')->firstOrFail();
    CompanyModule::query()->updateOrCreate(['company_id' => $company->id, 'module_id' => Module::query()->where('key', 'accounting')->value('id')], ['is_enabled' => true]);
    $book = app(BookService::class)->ensureCompanyBook($company, $user);
    app(PeriodService::class)->createFiscalYear($book, 'FY2027', '2027-01-01', '2027-12-31', $user);
    $acct = fn ($code) => Account::query()->where('accounting_book_id', $book->id)->where('code', $code)->value('uuid');
    $mk = function (string $amount) use ($book, $acct, $user) {
        return app(JournalService::class)->createDraft($book, ['entry_date' => '2027-03-10', 'lines' => [['account' => $acct('1110'), 'debit' => $amount], ['account' => $acct('3100'), 'credit' => $amount]]], $user)->uuid;
    };
    return ['book' => $book->id, 'same' => $mk('100.00'), 'many' => array_map(fn ($i) => $mk(number_format($i + 1, 2, '.', '')), range(1, 20))];
});

$run = function (array $jobs): array {
    $procs = [];
    foreach ($jobs as [$action, $payload]) {
        $cmd = [PHP_BINARY, __FILE__, 'worker', $action, $payload];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
        $procs[] = [$p, $pipes];
    }
    $res = [];
    foreach ($procs as [$p, $pipes]) {
        $res[] = json_decode(stream_get_contents($pipes[1]), true) ?? ['crash:'.trim(stream_get_contents($pipes[2]))];
        proc_close($p);
    }

    return $res;
};

$ok = true;
$check = function (string $name, bool $pass, string $detail = '') use (&$ok) {
    $ok = $ok && $pass;
    fwrite(STDOUT, ($pass ? 'PASS  ' : 'FAIL  ').$name.($detail ? ' — '.$detail : '')."\n");
};

// 1. Eight processes race to post the SAME draft.
$r = $run(array_fill(0, 8, ['post', $result['same']]));
$flat = array_merge(...$r);
$check('same draft posted by 8 processes: exactly one real posting', count(array_keys($flat, 'posted')) === 1 && count(array_keys($flat, 'replayed')) === 7, json_encode(array_count_values($flat)));
$lines = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('e.uuid', $result['same'])->count();
$check('the ledger is affected exactly once (2 lines)', $lines === 2, "lines=$lines");

// 2. Four processes post five different drafts each; numbers must stay unique and gapless.
$chunks = array_chunk($result['many'], 5);
$r = $run(array_map(fn ($c) => ['post', implode(',', $c)], $chunks));
$flat = array_merge(...$r);
$check('20 drafts posted by 4 concurrent processes without errors', count(array_keys($flat, 'posted')) === 20, json_encode(array_count_values($flat)));
$numbers = DB::table('journal_entries')->whereNotNull('number')->orderBy('id')->pluck('number')->all();
$seq = array_map(fn ($n) => (int) substr($n, -6), $numbers);
sort($seq);
$check('journal numbers are unique and gapless (1..21)', $seq === range(1, 21), 'count='.count($seq));
$check('journal_sequences matches', (int) DB::table('journal_sequences')->value('last_number') === 21);

// 3. Four processes try to reverse the same posted entry.
$r = $run(array_fill(0, 4, ['reverse', $result['same']]));
$flat = array_merge(...$r);
$check('same entry reversed by 4 processes: exactly one reversal', count(array_keys($flat, 'reversed')) === 1, json_encode(array_count_values($flat)));
$check('only one reversal row exists', DB::table('journal_entries')->where('source_module', 'reversal')->count() === 1);

// 4. Integrity.
$findings = AccessService::runAsSystem(fn () => app(AccountingVerifier::class)->run());
$check('lsit:accounting-verify finds nothing', $findings === [], json_encode($findings));

fwrite(STDOUT, ($ok ? "\nALL CONCURRENCY CHECKS PASSED\n" : "\nSOME CHECKS FAILED\n"));
exit($ok ? 0 : 1);
