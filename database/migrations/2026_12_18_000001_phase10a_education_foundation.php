<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 10A: education foundation (course categories, courses, course branch applicability, class batches). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_categories', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('code', 40);
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->string('status', 12)->default('active'); // active | inactive | archived
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'name']);
        });

        Schema::create('courses', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('category_id')->constrained('course_categories');
            $t->string('code', 40);
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->text('description')->nullable();
            $t->unsignedInteger('duration_value')->nullable();
            $t->string('duration_unit', 10)->nullable(); // days | weeks | months | hours
            $t->unsignedInteger('total_classes')->nullable();
            $t->unsignedBigInteger('fee_minor')->default(0);
            $t->string('currency', 3)->default('BDT');
            $t->boolean('all_branches')->default(true);
            $t->string('status', 12)->default('active'); // active | inactive | archived
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->index(['company_id', 'status']);
            $t->index(['company_id', 'category_id']);
        });

        Schema::create('course_branches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained('branches');
            $t->unique(['course_id', 'branch_id']);
        });

        Schema::create('class_batches', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('course_id')->constrained('courses');
            $t->string('code', 40);
            $t->string('name');
            $t->foreignId('instructor_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->date('start_date');
            $t->date('expected_end_date')->nullable();
            $t->string('class_days', 40)->nullable(); // comma list: sat,sun,mon...
            $t->string('class_time_start', 5)->nullable(); // HH:MM
            $t->string('class_time_end', 5)->nullable();
            $t->unsignedInteger('capacity')->nullable();
            $t->string('status', 12)->default('planned'); // planned | running | completed | archived
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->index(['company_id', 'branch_id', 'status']);
            $t->index(['course_id']);
        });
    }

    public function down(): void {}
};
