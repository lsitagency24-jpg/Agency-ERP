<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** LSIT-010I-2: centre office records (assignments, complaints, assets, monthly budget plan, daily reports). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edu_office_records', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->string('kind', 16); // assignment | complaint | asset | budget | daily_report
            $t->string('title', 190);
            $t->text('details')->nullable();
            $t->foreignId('staff_id')->nullable()->constrained('edu_staff'); // assignee, or the author of a daily report
            $t->date('on_date')->nullable(); // due date / complaint date / report date
            $t->string('period', 7)->nullable(); // budget month YYYY-MM
            $t->unsignedBigInteger('amount_minor')->nullable(); // budget plan line (a plan, never a ledger entry)
            $t->unsignedInteger('quantity')->nullable(); // assets
            $t->string('extra', 120)->nullable(); // complaint source / asset place
            $t->string('status', 16);
            $t->text('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'branch_id', 'kind', 'status']);
            $t->index(['staff_id', 'kind', 'on_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('edu_office_records');
    }
};
