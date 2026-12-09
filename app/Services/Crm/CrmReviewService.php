<?php

namespace App\Services\Crm;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Optional manager review of a lead record (none -> submitted -> reviewed | approved | returned). Routine CRM work never needs it;
 * staff may submit a lead for review and a manager with crm.review.manage decides. Every step is kept in crm_reviews and the audit log.
 */
class CrmReviewService
{
    public function __construct(private CrmService $crm, private AuditLogger $audit, private CrmNotificationService $notes) {}

    public function decide(User $actor, CrmLead $lead, string $to, ?string $note = null): CrmLead
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $b = Branch::query()->findOrFail($lead->branch_id);
        $from = $lead->review_status;
        $note = $note !== null ? trim($note) : null;
        if ($note !== null && mb_strlen($note) > 255) {
            throw new RuleViolation('too_long', 'The note is too long (max 255).', 422);
        }
        if ($to === 'submitted') {
            $this->crm->need('crm.lead.edit', $c, $b->id);
            if (! in_array($from, ['none', 'returned'], true)) {
                throw new RuleViolation('invalid_transition', 'This lead is already waiting for or past review.', 422);
            }
        } elseif (in_array($to, ['reviewed', 'approved', 'returned'], true)) {
            $this->crm->need('crm.review.manage', $c, $b->id);
            if ($from !== 'submitted') {
                throw new RuleViolation('invalid_transition', 'Only a lead submitted for review can be reviewed.', 422);
            }
            if ($to === 'returned' && mb_strlen((string) $note) < 5) {
                throw new RuleViolation('reason_required', 'Give a reason (at least 5 characters) when returning a lead.', 422);
            }
        } else {
            throw new RuleViolation('invalid_decision', 'Unknown review decision.', 422);
        }

        return DB::transaction(function () use ($actor, $lead, $from, $to, $note, $c) {
            $lead->forceFill(['review_status' => $to])->save();
            DB::table('crm_reviews')->insert(['lead_id' => $lead->id, 'company_id' => $c->id, 'from_status' => $from, 'to_status' => $to, 'note' => $note ?: null, 'actor_user_id' => $actor->id, 'created_at' => now()]);
            $this->audit->record('crm.lead.review_'.$to, ['company_id' => $lead->company_id, 'branch_id' => $lead->branch_id, 'subject_type' => 'crm_lead', 'subject_id' => $lead->uuid, 'new' => ['from' => $from, 'to' => $to]]);
            if ($to === 'returned' && $lead->assigned_user_id && $lead->assigned_user_id !== $actor->id) {
                $this->notes->push($lead->assigned_user_id, $lead->company_id, $lead->id, 'review_returned', 'rr:'.$lead->id.':'.now()->timestamp, ['lead' => $lead->uuid, 'lead_no' => $lead->lead_no, 'name' => $lead->name, 'note' => $note]);
            }

            return $lead->refresh();
        });
    }

    public function history(CrmLead $lead): array
    {
        return DB::table('crm_reviews')->where('lead_id', $lead->id)->orderByDesc('id')->get()->map(fn ($r) => ['at' => $r->created_at, 'from' => $r->from_status, 'to' => $r->to_status, 'note' => $r->note,
            'by' => $r->actor_user_id ? User::query()->whereKey($r->actor_user_id)->value('name') : null])->all();
    }
}
