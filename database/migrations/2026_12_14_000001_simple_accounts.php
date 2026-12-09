<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Simple income and expense records per company (additive). Amounts are integer minor units. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simple_entries', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches');
            $t->string('kind', 10); // income | expense
            $t->date('entry_date');
            $t->string('category', 80)->nullable();
            $t->string('party', 120)->nullable();
            $t->string('description', 255)->nullable();
            $t->unsignedBigInteger('amount_minor');
            $t->string('status', 10)->default('active'); // active | void
            $t->string('void_reason', 255)->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users');
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'kind', 'entry_date']);
        });

        Schema::create('simple_payments', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('simple_entry_id')->constrained('simple_entries');
            $t->foreignId('company_id')->constrained('companies');
            $t->unsignedBigInteger('amount_minor');
            $t->date('paid_on');
            $t->string('note', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'paid_on']);
        });
    }
};
