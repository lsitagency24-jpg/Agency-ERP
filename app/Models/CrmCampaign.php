<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CrmCampaign extends Model
{
    use BelongsToCompany, HasUuid;

    public const STATUSES = ['draft', 'active', 'paused', 'completed', 'cancelled'];

    protected $table = 'crm_campaigns';

    protected $fillable = ['company_id', 'branch_id', 'campaign_no', 'name', 'source_id', 'platform', 'objective', 'category_id', 'course_id', 'starts_on', 'ends_on', 'budget_minor', 'status', 'owner_user_id', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'budget_minor' => 'integer'];
    }

    public function accessPermission(): string
    {
        return 'crm.campaign.view';
    }

    public function branchColumn(): string
    {
        return 'branch_id';
    }
}
