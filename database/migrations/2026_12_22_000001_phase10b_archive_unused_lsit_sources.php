<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner instruction: Life Support IT does not use the Website, TikTok, YouTube and Google lead sources.
 * They are archived (never deleted, history keeps pointing at them) and can be restored on the Lead sources tab.
 */
return new class extends Migration
{
    public function up(): void
    {
        $company = DB::table('companies')->where('code', 'LSIT-IT')->value('id');
        if ($company) {
            DB::table('crm_sources')->where('company_id', $company)->whereIn('canonical', ['website', 'tiktok', 'youtube', 'google'])->where('status', 'active')->update(['status' => 'archived']);
        }
    }

    public function down(): void
    {
        // Not reversed: restoring is a deliberate action on the Lead sources tab.
    }
};
