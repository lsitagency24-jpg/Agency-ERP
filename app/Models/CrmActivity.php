<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CrmActivity extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'crm_activities';

    public $timestamps = false;

    protected $fillable = ['lead_id', 'company_id', 'branch_id', 'type', 'is_communication', 'actor_user_id', 'description', 'meta', 'occurred_at', 'created_at'];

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
