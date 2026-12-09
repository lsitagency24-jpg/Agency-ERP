<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 06 step 1: financial parties, invoices, receipts (payments) and allocations. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_parties', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches');
            $t->string('code', 40);
            $t->string('type', 12)->default('customer'); // customer | supplier | both
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('email')->nullable();
            $t->string('address')->nullable();
            $t->string('organization')->nullable();
            $t->string('tax_id', 60)->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 12)->default('active'); // active | archived
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->index(['company_id', 'phone']);
            $t->index(['company_id', 'name']);
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches');
            $t->foreignId('party_id')->constrained('financial_parties');
            $t->string('number', 40)->nullable();
            $t->date('invoice_date');
            $t->date('due_date')->nullable();
            $t->string('currency', 3)->default('BDT');
            $t->string('reference')->nullable();
            $t->foreignId('category_id')->nullable()->constrained('simple_categories');
            $t->string('category_name')->nullable();
            $t->text('notes')->nullable();
            $t->text('terms')->nullable();
            $t->bigInteger('subtotal_minor')->default(0);
            $t->bigInteger('discount_minor')->default(0);
            $t->bigInteger('tax_minor')->default(0);
            $t->bigInteger('total_minor')->default(0);
            $t->string('status', 12)->default('draft'); // draft | issued | cancelled
            $t->foreignId('entry_id')->nullable()->constrained('simple_entries');
            $t->foreignId('issued_by')->nullable()->constrained('users');
            $t->timestamp('issued_at')->nullable();
            $t->string('cancel_reason')->nullable();
            $t->string('idempotency_key', 80)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'number']);
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['company_id', 'status', 'due_date']);
            $t->index(['party_id', 'status']);
        });

        Schema::create('invoice_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $t->string('description');
            $t->foreignId('category_id')->nullable()->constrained('simple_categories');
            $t->unsignedBigInteger('qty_x100'); // quantity in hundredths
            $t->bigInteger('unit_minor');
            $t->bigInteger('discount_minor')->default(0);
            $t->bigInteger('line_minor');
            $t->unsignedSmallInteger('position')->default(0);
        });

        Schema::create('receipts', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches');
            $t->foreignId('party_id')->constrained('financial_parties');
            $t->string('number', 40);
            $t->date('received_on');
            $t->bigInteger('amount_minor');
            $t->foreignId('account_id')->constrained('simple_accounts');
            $t->string('payment_method', 20)->nullable();
            $t->string('reference')->nullable();
            $t->text('note')->nullable();
            $t->bigInteger('advance_minor')->default(0);          // received with no invoice (customer advance)
            $t->bigInteger('advance_applied_minor')->default(0);  // part of the advance later applied to invoices
            $t->string('status', 12)->default('active');
            $t->string('idempotency_key', 80)->nullable();
            $t->foreignId('received_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'number']);
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['party_id', 'received_on']);
        });

        Schema::create('receipt_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receipt_id')->constrained('receipts');
            $t->foreignId('invoice_id')->constrained('invoices');
            $t->bigInteger('amount_minor');
            $t->string('kind', 10)->default('payment'); // payment (cash received now) | advance (earlier advance applied)
            $t->foreignId('simple_payment_id')->nullable()->constrained('simple_payments');
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['invoice_id']);
        });
    }

    public function down(): void
    {
        foreach (['receipt_allocations', 'receipts', 'invoice_items', 'invoices', 'financial_parties'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
