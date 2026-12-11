<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** LSIT-010I: centre staff, their own attendance, monthly salary payments and daily cash closing. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edu_staff', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('user_id')->constrained('users');
            $t->foreignId('employee_id')->nullable()->constrained('employees');
            $t->string('title', 80)->nullable();
            $t->unsignedBigInteger('monthly_salary_minor')->nullable();
            $t->date('joined_on')->nullable();
            $t->string('status', 12)->default('active'); // active | stopped
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique('user_id');
            $t->index(['company_id', 'branch_id', 'status']);
        });

        Schema::create('edu_staff_attendance', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('staff_id')->constrained('edu_staff');
            $t->date('work_date');
            $t->dateTime('check_in_at')->nullable();
            $t->dateTime('check_out_at')->nullable();
            $t->string('status', 10); // present | late | absent | leave
            $t->string('source', 10)->default('self'); // self | manager
            $t->string('note', 255)->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['staff_id', 'work_date']);
            $t->index(['company_id', 'branch_id', 'work_date']);
        });

        Schema::create('edu_salary_payments', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('staff_id')->constrained('edu_staff');
            $t->unsignedSmallInteger('period_year');
            $t->unsignedTinyInteger('period_month');
            $t->unsignedBigInteger('amount_minor');
            $t->foreignId('entry_id')->constrained('simple_entries'); // the ordinary expense this payment created
            $t->date('paid_on');
            $t->string('note', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['staff_id', 'period_year', 'period_month']); // one salary per staff per month
        });

        Schema::create('edu_cash_closings', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->date('close_date');
            $t->bigInteger('opening_minor');
            $t->bigInteger('cash_in_minor');
            $t->bigInteger('cash_out_minor');
            $t->bigInteger('expected_minor');
            $t->bigInteger('counted_minor');
            $t->bigInteger('difference_minor');
            $t->string('note', 255)->nullable();
            $t->foreignId('closed_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'branch_id', 'close_date']);
        });

        Schema::create('edu_cash_handouts', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->date('given_on');
            $t->string('given_to', 120);
            $t->unsignedBigInteger('amount_minor');
            $t->string('purpose', 255)->nullable();
            $t->unsignedBigInteger('returned_minor')->default(0);
            $t->string('status', 10)->default('open'); // open | settled
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'branch_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['edu_cash_handouts', 'edu_cash_closings', 'edu_salary_payments', 'edu_staff_attendance', 'edu_staff'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
