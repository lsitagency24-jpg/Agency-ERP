<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SMS / bulk message records (counts only: money stays in the Phase 05 expenses linked to campaigns). Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_campaign_messages', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches'); // null = every branch
            $t->foreignId('campaign_id')->nullable()->constrained('crm_campaigns');
            $t->date('sent_on');
            $t->unsignedInteger('messages');
            $t->string('note', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'sent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_campaign_messages');
    }
};
