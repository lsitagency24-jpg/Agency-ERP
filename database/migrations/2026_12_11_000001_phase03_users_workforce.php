<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 03 — additive only: no existing column or table is dropped, renamed or rewritten. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('name_bn')->nullable()->after('name');
            $table->string('phone', 30)->nullable()->after('username');
            $table->text('address')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('status', 12)->default('active')->index();   // active | suspended | archived
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('status_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
        });
        // Accounts that were already switched off keep that meaning.
        DB::table('users')->where('is_active', false)->update(['status' => 'suspended']);

        Schema::table('roles', function (Blueprint $table) {
            $table->string('status', 12)->default('active');
            $table->string('scope_limit', 10)->default('group');      // broadest scope this role may be given at
            $table->boolean('is_protected')->default(false);
        });
        DB::table('roles')->whereIn('key', ['ceo', 'super_admin'])->update(['is_protected' => true]);

        Schema::table('permissions', function (Blueprint $table) {
            $table->string('status', 12)->default('implemented');     // implemented | planned
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->string('uuid', 26)->nullable()->unique();
            $table->string('status', 12)->default('active');
            $table->string('description')->nullable();
        });

        Schema::create('designations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->string('status', 12)->default('active');
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();   // exactly one company
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('employee_code', 30);
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('designation_id')->nullable()->constrained('designations')->nullOnDelete();
            $table->unsignedBigInteger('reporting_employee_id')->nullable();
            $table->date('joining_date')->nullable();
            $table->string('employment_type', 20)->default('full_time');
            $table->string('employment_status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'employee_code']);
            $table->index(['company_id', 'employment_status']);
            $table->foreign('reporting_employee_id')->references('id')->on('employees')->nullOnDelete();
        });

        Schema::create('employee_branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->timestamps();
            $table->unique(['employee_id', 'branch_id']);
            $table->foreign(['company_id', 'branch_id'])->references(['company_id', 'id'])->on('branches')->restrictOnDelete();
        });

        Schema::create('compensation_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 26)->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('salary_type', 20);                        // fixed_monthly | daily_wage | commission | combined
            $table->unsignedBigInteger('monthly_amount_minor')->nullable();
            $table->unsignedBigInteger('daily_rate_minor')->nullable();
            $table->json('commission')->nullable();
            $table->char('currency', 3)->default('BDT');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'effective_from']);
        });

        Schema::create('user_permission_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->restrictOnDelete();
            $table->string('effect', 5);                              // allow | deny
            $table->string('scope_type', 10);
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('scope_key', 40);
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'permission_id', 'scope_key']);
        });

        Schema::create('assignment_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('action', 30);
            $table->string('role_key', 60)->nullable();
            $table->string('scope_type', 10)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('occurred_at', 6)->index();
        });

        Schema::create('login_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('event', 30)->index();                     // login | failed | logout | password_changed | password_reset | session_revoked | suspended ...
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('session_ref', 16)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('occurred_at', 6)->index();
        });
    }

    public function down(): void
    {
        // Intentionally empty: additive migration, never rolled back on production data.
    }
};
