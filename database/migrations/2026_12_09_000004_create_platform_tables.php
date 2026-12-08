<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->string('description')->nullable();
            $table->boolean('is_core')->default(false);
            // implemented | planned. Planned modules are never presented as working.
            $table->string('status', 20)->default('planned');
            $table->unsignedSmallInteger('phase')->nullable();
            $table->timestamps();
        });

        Schema::create('company_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('module_id')->constrained('modules')->restrictOnDelete();
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('enabled_at')->nullable();
            $table->json('config')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'module_id']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('scope_type', 20);          // organization | company | branch
            $table->unsignedBigInteger('scope_id');
            $table->string('key', 100);
            $table->json('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['scope_type', 'scope_id', 'key']);
        });

        Schema::create('user_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('locale', 5)->default('en');
            $table->string('theme', 10)->default('light');
            $table->boolean('sidebar_collapsed')->default(false);
            $table->unsignedBigInteger('current_company_id')->nullable();
            $table->unsignedBigInteger('current_branch_id')->nullable();
            $table->timestamps();
            $table->foreign('current_company_id')->references('id')->on('companies')->nullOnDelete();
            $table->foreign('current_branch_id')->references('id')->on('branches')->nullOnDelete();
        });

        // Append-only. Rows are never updated or deleted by the application.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at', 6)->index();
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('action', 80)->index();
            $table->string('subject_type', 60)->nullable();
            $table->string('subject_id', 40)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('request_id', 40)->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('row_hash', 64);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('user_preferences');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('company_modules');
        Schema::dropIfExists('modules');
    }
};
