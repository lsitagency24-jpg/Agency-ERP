<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches'); // null = every branch of the company
            $t->string('campaign_no', 30);
            $t->string('name', 160);
            $t->foreignId('source_id')->nullable()->constrained('crm_sources');
            $t->string('platform', 60)->nullable();
            $t->string('objective', 255)->nullable();
            $t->foreignId('category_id')->nullable()->constrained('course_categories');
            $t->foreignId('course_id')->nullable()->constrained('courses');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->unsignedBigInteger('budget_minor')->default(0);
            $t->string('status', 12)->default('draft'); // draft|active|paused|completed|cancelled
            $t->foreignId('owner_user_id')->nullable()->constrained('users');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'campaign_no']);
            $t->index(['company_id', 'status']);
        });

        // One expense can belong to one campaign only (unique), so spending is never counted twice.
        Schema::create('crm_campaign_expenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained('crm_campaigns');
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('simple_entry_id')->constrained('simple_entries');
            $t->unique('simple_entry_id');
            $t->foreignId('linked_by')->nullable()->constrained('users');
            $t->timestamp('created_at')->nullable();
            $t->index('campaign_id');
        });
        // crm_leads.campaign_id already exists; SQLite cannot add a constraint to an existing column, MariaDB can.
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('crm_leads', fn (Blueprint $t) => $t->foreign('campaign_id')->references('id')->on('crm_campaigns'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_campaign_expenses');
        Schema::dropIfExists('crm_campaigns');
    }
};
