<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person interested in the company's services. One row per person/inquiry; visits and contacts are events, not new leads. */
class CrmLead extends Model
{
    use BelongsToCompany, HasUuid;

    public const PRIORITIES = ['hot', 'warm', 'cool'];
    public const STATUSES = ['new', 'contacted', 'interested', 'follow_up_required', 'admission_pending', 'enrolled', 'lost', 'archived'];
    /** Statuses a lead can be moved to by hand (enrolled needs a valid admission; archived has its own action). */
    public const MANUAL = ['new', 'contacted', 'interested', 'follow_up_required', 'admission_pending', 'lost'];
    public const OPEN = ['new', 'contacted', 'interested', 'follow_up_required', 'admission_pending'];

    protected $table = 'crm_leads';

    protected $fillable = ['company_id', 'branch_id', 'lead_no', 'name', 'name_bn', 'phone', 'phone_norm', 'alt_phone', 'alt_phone_norm', 'email', 'whatsapp', 'area', 'source_id', 'channel',
        'category_id', 'course_id', 'preferred_batch_id', 'campaign_id', 'priority', 'status', 'archived_from', 'assigned_user_id', 'responsible_user_id', 'created_by', 'review_status',
        'lost_reason', 'notes', 'last_activity_at', 'conversion_ref', 'converted_at'];

    protected function casts(): array
    {
        return ['last_activity_at' => 'datetime', 'converted_at' => 'datetime'];
    }

    public function branchColumn(): string
    {
        return 'branch_id';
    }

    public function accessPermission(): string
    {
        return 'crm.lead.view_assigned';
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CrmSource::class, 'source_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CourseCategory::class, 'category_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
