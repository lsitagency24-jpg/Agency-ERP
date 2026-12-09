<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'invoices';

    protected $fillable = ['company_id', 'branch_id', 'party_id', 'number', 'invoice_date', 'due_date', 'currency', 'reference', 'category_id', 'category_name', 'notes', 'terms', 'subtotal_minor', 'discount_minor', 'tax_minor', 'total_minor', 'status', 'entry_id', 'issued_by', 'issued_at', 'cancel_reason', 'idempotency_key', 'created_by'];

    protected function casts(): array
    {
        return ['invoice_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'issued_at' => 'datetime', 'subtotal_minor' => 'integer', 'discount_minor' => 'integer', 'tax_minor' => 'integer', 'total_minor' => 'integer'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }
}
