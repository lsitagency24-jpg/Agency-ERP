<?php

namespace App\Console\Commands;

use App\Services\Accounting\AccountingVerifier;
use App\Support\Access\AccessService;
use Illuminate\Console\Command;

class LsitAccountingVerify extends Command
{
    protected $signature = 'lsit:accounting-verify {--json : Print the findings as JSON}';

    protected $description = 'Read-only ledger integrity check. Never repairs or changes any record.';

    public function handle(AccountingVerifier $verifier): int
    {
        $findings = AccessService::runAsSystem(fn () => $verifier->run());
        if ($this->option('json')) {
            $this->line(json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif (! $findings) {
            $this->info('Accounting integrity: OK (no inconsistencies found).');
        } else {
            foreach ($findings as $x) {
                $this->line(strtoupper($x['severity']).'  '.$x['check'].' — '.$x['detail'].' ['.implode(', ', $x['ids']).']');
            }
        }

        return collect($findings)->contains('severity', 'error') ? self::FAILURE : self::SUCCESS;
    }
}
