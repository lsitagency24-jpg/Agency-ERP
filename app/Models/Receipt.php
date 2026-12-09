<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Receipt extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'receipts';

    protected $fillable = ['company_id', 'branch_id', 'party_id', 'number', 'received_on', 'amount_minor', 'account_id', 'payment_method', 'reference', 'note', 'advance_minor', 'advance_applied_minor', 'status', 'idempotency_key', 'received_by'];

    protected function casts(): array
    {
        return ['received_on' => 'date:Y-m-d', 'amount_minor' => 'integer', 'advance_minor' => 'integer', 'advance_applied_minor' => 'integer'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }
}
