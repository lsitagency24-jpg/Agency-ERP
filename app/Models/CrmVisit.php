<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CrmVisit extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'crm_visits';


    protected $fillable = ['lead_id', 'company_id', 'branch_id', 'visited_at', 'purpose', 'contact_person', 'notes', 'recorded_by'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'visited_at' => 'datetime', 'completed_at' => 'datetime', 'occurred_at' => 'datetime', 'created_at' => 'datetime', 'meta' => 'array', 'is_communication' => 'boolean'];
    }

    public function branchColumn(): string
    {
        return 'branch_id';
    }

    public function accessPermission(): string
    {
        return 'crm.lead.view_assigned';
    }
}
