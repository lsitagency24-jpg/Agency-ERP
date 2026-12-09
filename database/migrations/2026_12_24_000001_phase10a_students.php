<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Students admitted through the admission form. Money lives in the linked invoice (Phase 06); nothing is stored twice. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edu_students', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->string('student_code', 40);
            $t->foreignId('lead_id')->nullable()->constrained('crm_leads');
            $t->foreignId('source_id')->nullable()->constrained('crm_sources');
            $t->foreignId('course_id')->constrained('courses');
            $t->foreignId('batch_id')->nullable()->constrained('class_batches');
            $t->string('st_batch', 60)->nullable();
            $t->date('admission_date');
            $t->string('name', 160);
            $t->string('name_bn', 160)->nullable();
            $t->string('father_name', 160)->nullable();
            $t->string('mother_name', 160)->nullable();
            $t->string('address', 255)->nullable();
            $t->date('date_of_birth')->nullable();
            $t->string('gender', 10)->nullable();
            $t->string('religion', 30)->nullable();
            $t->string('mobile', 30);
            $t->string('guardian_mobile', 30)->nullable();
            $t->string('email', 160)->nullable();
            $t->string('education', 160)->nullable();
            $t->string('photo_path', 255)->nullable();
            $t->foreignId('party_id')->nullable()->constrained('financial_parties');
            $t->foreignId('invoice_id')->nullable()->constrained('invoices');
            $t->unsignedBigInteger('fee_minor')->default(0);
            $t->date('next_payment_date')->nullable();
            $t->string('status', 16)->default('active'); // active | completed | dropped
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'student_code']);
            $t->index(['company_id', 'admission_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('edu_students');
    }
};
