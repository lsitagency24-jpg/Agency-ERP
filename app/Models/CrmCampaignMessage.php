<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CrmCampaignMessage extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'crm_campaign_messages';

    protected $fillable = ['company_id', 'branch_id', 'campaign_id', 'sent_on', 'messages', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['sent_on' => 'date:Y-m-d', 'messages' => 'integer'];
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
