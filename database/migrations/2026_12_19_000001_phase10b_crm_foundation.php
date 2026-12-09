<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 10B step 1: reusable CRM engine (sources, leads, interests, visits, follow-ups, activities, assignments, status history). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_sources', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('code', 40);
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->string('description', 255)->nullable();
            $t->string('color', 9)->nullable();
            $t->string('canonical', 30)->default('other'); // group-level mapping key, e.g. facebook_instagram
            $t->unsignedInteger('sort_order')->default(0);
            $t->string('status', 12)->default('active'); // active | archived
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'name']);
        });

        Schema::create('crm_leads', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->string('lead_no', 20);
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->string('phone', 30);
            $t->string('phone_norm', 20)->index();
            $t->string('alt_phone', 30)->nullable();
            $t->string('alt_phone_norm', 20)->nullable()->index();
            $t->string('email')->nullable();
            $t->string('whatsapp', 30)->nullable();
            $t->string('area')->nullable();
            $t->foreignId('source_id')->constrained('crm_sources'); // primary acquisition source (one per lead)
            $t->string('channel', 20)->nullable(); // current contact channel
            $t->foreignId('category_id')->nullable()->constrained('course_categories');
            $t->foreignId('course_id')->nullable()->constrained('courses'); // primary course interest
            $t->foreignId('preferred_batch_id')->nullable()->constrained('class_batches');
            $t->unsignedBigInteger('campaign_id')->nullable()->index(); // FK added with the marketing step
            $t->string('priority', 8)->default('warm'); // hot | warm | cool
            $t->string('status', 24)->default('new');
            $t->string('archived_from', 24)->nullable();
            $t->foreignId('assigned_user_id')->nullable()->constrained('users');
            $t->foreignId('responsible_user_id')->nullable()->constrained('users');
            $t->foreignId('created_by')->constrained('users');
            $t->string('review_status', 12)->default('none'); // none | submitted | reviewed | approved | returned
            $t->string('lost_reason')->nullable();
            $t->text('notes')->nullable();
            $t->timestamp('last_activity_at')->nullable();
            $t->string('conversion_ref', 40)->nullable(); // future admission reference
            $t->timestamp('converted_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'lead_no']);
            $t->index(['company_id', 'status']);
            $t->index(['company_id', 'branch_id', 'status']);
            $t->index(['company_id', 'source_id']);
            $t->index(['assigned_user_id', 'status']);
        });

        Schema::create('crm_lead_courses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lead_id')->constrained('crm_leads')->cascadeOnDelete();
            $t->foreignId('course_id')->constrained('courses');
            $t->unique(['lead_id', 'course_id']);
        });

        Schema::create('crm_visits', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('lead_id')->constrained('crm_leads');
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->timestamp('visited_at')->index();
            $t->string('purpose', 160)->nullable();
            $t->string('contact_person', 120)->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('recorded_by')->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'branch_id', 'visited_at']);
        });

        Schema::create('crm_followups', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('lead_id')->constrained('crm_leads');
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('assigned_user_id')->nullable()->constrained('users');
            $t->timestamp('due_at')->index(); // UTC
            $t->string('method', 20)->default('phone');
            $t->string('purpose', 160)->nullable();
            $t->string('priority', 8)->default('warm');
            $t->text('notes')->nullable();
            $t->string('expected_next_action')->nullable();
            $t->string('status', 12)->default('scheduled'); // scheduled | completed | rescheduled | cancelled
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('completed_by')->nullable()->constrained('users');
            $t->text('outcome')->nullable();
            $t->string('cancel_reason')->nullable();
            $t->unsignedBigInteger('rescheduled_from_id')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'status', 'due_at']);
            $t->index(['assigned_user_id', 'status', 'due_at']);
            $t->index(['lead_id', 'status']);
        });

        Schema::create('crm_activities', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('lead_id')->constrained('crm_leads');
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->string('type', 30);
            $t->boolean('is_communication')->default(false); // true only when staff recorded an actual contact
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->text('description')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('occurred_at');
            $t->timestamp('created_at')->nullable();
            $t->index(['lead_id', 'occurred_at']);
            $t->index(['company_id', 'type', 'occurred_at']);
            $t->index(['actor_user_id', 'occurred_at']);
        });

        Schema::create('crm_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lead_id')->constrained('crm_leads');
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('from_user_id')->nullable()->constrained('users');
            $t->foreignId('to_user_id')->nullable()->constrained('users');
            $t->foreignId('assigned_by')->constrained('users');
            $t->string('note')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['lead_id', 'id']);
            $t->index(['to_user_id', 'created_at']);
        });

        Schema::create('crm_status_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lead_id')->constrained('crm_leads');
            $t->foreignId('company_id')->constrained('companies');
            $t->string('from_status', 24)->nullable();
            $t->string('to_status', 24);
            $t->string('reason')->nullable();
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->timestamp('created_at')->nullable();
            $t->index(['lead_id', 'id']);
            $t->index(['company_id', 'to_status', 'created_at']);
        });
    }
};
