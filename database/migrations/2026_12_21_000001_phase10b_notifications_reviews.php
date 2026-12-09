<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // In-app notifications. dedupe_key is unique per user so a due follow-up or an assignment is announced once.
        Schema::create('crm_notifications', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('user_id')->constrained('users');
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('lead_id')->nullable()->constrained('crm_leads');
            $t->string('type', 30); // followup_due | followup_overdue | assigned | unassigned | review_returned
            $t->string('dedupe_key', 80);
            $t->json('meta')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['user_id', 'dedupe_key']);
            $t->index(['user_id', 'read_at']);
        });
        // Review history (staff submit, manager reviews/approves/returns). crm_leads.review_status holds the current state.
        Schema::create('crm_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lead_id')->constrained('crm_leads');
            $t->foreignId('company_id')->constrained('companies');
            $t->string('from_status', 12);
            $t->string('to_status', 12);
            $t->string('note', 255)->nullable();
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->timestamp('created_at')->nullable();
            $t->index(['lead_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_reviews');
        Schema::dropIfExists('crm_notifications');
    }
};
