<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class FinancialParty extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'financial_parties';

    protected $fillable = ['company_id', 'branch_id', 'code', 'type', 'name', 'name_bn', 'phone', 'email', 'address', 'organization', 'tax_id', 'notes', 'status', 'created_by'];

    protected function casts(): array
    {
        return [];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }
}
