<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use Illuminate\Console\Command;

class LsitAuditVerify extends Command
{
    protected $signature = 'lsit:audit-verify';

    protected $description = 'Verify the audit log hash chain (detects edited or deleted history).';

    public function handle(AuditLogger $audit): int
    {
        $broken = $audit->verify();
        if ($broken === null) {
            $this->info('Audit log chain is intact.');

            return self::SUCCESS;
        }
        $this->error('Audit log chain is broken at row '.$broken.'.');

        return self::FAILURE;
    }
}
