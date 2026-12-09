<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CrmSource extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'crm_sources';

    protected $fillable = ['company_id', 'code', 'name', 'name_bn', 'description', 'color', 'canonical', 'sort_order', 'status', 'created_by'];

    public function accessPermission(): string
    {
        return 'crm.lead.view_assigned';
    }
}
