<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class SimpleRecurring extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'simple_recurring';

    protected $fillable = ['company_id', 'branch_id', 'category_id', 'account_id', 'title', 'payee', 'amount_minor', 'frequency', 'next_due', 'responsible_id', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'next_due' => 'date:Y-m-d'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }
}
