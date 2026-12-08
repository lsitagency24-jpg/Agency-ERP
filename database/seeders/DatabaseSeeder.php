<?php

namespace Database\Seeders;

use App\Services\SetupService;
use Illuminate\Database\Seeder;

/** Seeds the foundation only. No users, no passwords. Idempotent. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        app(SetupService::class)->run();
    }
}
