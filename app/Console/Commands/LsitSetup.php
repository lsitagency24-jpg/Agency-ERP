<?php

namespace App\Console\Commands;

use App\Services\SetupService;
use Illuminate\Console\Command;

class LsitSetup extends Command
{
    protected $signature = 'lsit:setup';

    protected $description = 'Idempotently create the business group, companies, branches, roles, permissions, modules and default settings (creates no users).';

    public function handle(SetupService $setup): int
    {
        $created = $setup->run();
        $this->info('Foundation setup finished. Records created in this run:');
        foreach ($created as $name => $count) {
            $this->line(sprintf('  %-16s %d', $name, $count));
        }
        $this->line('Running it again is safe: existing records are left untouched.');

        return self::SUCCESS;
    }
}
