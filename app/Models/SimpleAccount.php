<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class SimpleAccount extends Model
{
    use BelongsToCompany, HasUuid;

    public const TYPES = ['cash', 'office_cash', 'petty_cash', 'bank', 'bkash', 'nagad', 'rocket', 'other'];

    protected $fillable = ['company_id', 'branch_id', 'name', 'name_bn', 'type', 'currency', 'opening_minor', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['opening_minor' => 'integer'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }
}
