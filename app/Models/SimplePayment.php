<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class SimplePayment extends Model
{
    use BelongsToCompany, HasUuid;

    protected $fillable = ['simple_entry_id', 'company_id', 'amount_minor', 'paid_on', 'note', 'created_by', 'account_id', 'payment_method'];

    protected function casts(): array
    {
        return ['paid_on' => 'date:Y-m-d', 'amount_minor' => 'integer'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }
}
