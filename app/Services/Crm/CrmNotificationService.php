<?php

namespace App\Services\Crm;

use App\Models\CrmFollowup;
use App\Models\CrmLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * In-app CRM notifications. Due and overdue follow-ups are computed when the user opens their notifications (the Hostinger
 * scheduler is not verified, so nothing here depends on a cron). Each event is stored once per user (unique dedupe key).
 * Reads go through CrmQuery::leads(), so a user is only told about records they may see.
 */
class CrmNotificationService
{
    public const SOON_MINUTES = 60;
    private const MAX_UNASSIGNED = 20;

    public function __construct(private CrmQuery $q, private \App\Support\Access\AccessService $access) {}

    /** Store one notification (no-op when the same event was already announced to that user). */
    public function push(int $userId, int $companyId, ?int $leadId, string $type, string $dedupe, array $meta = []): void
    {
        DB::table('crm_notifications')->insertOrIgnore(['uuid' => (string) Str::ulid(), 'user_id' => $userId, 'company_id' => $companyId, 'lead_id' => $leadId, 'type' => $type, 'dedupe_key' => $dedupe,
            'meta' => json_encode($meta), 'created_at' => now()]);
    }

    private function leadMeta(CrmLead $l, array $extra = []): array
    {
        return ['lead' => $l->uuid, 'lead_no' => $l->lead_no, 'name' => $l->name] + $extra;
    }

    /** Create the notifications that are due now for this user (follow-ups they own; unassigned leads when they can assign). */
    public function sync(User $user): void
    {
        $now = CarbonImmutable::now();
        $soon = $now->addMinutes(self::SOON_MINUTES);
        $visible = $this->q->leads()->select('crm_leads.id');
        $fus = CrmFollowup::query()->whereIn('lead_id', $visible)->where('status', 'scheduled')->where('due_at', '<=', $soon)
            ->where(fn ($w) => $w->where('assigned_user_id', $user->id)->orWhere(fn ($x) => $x->whereNull('assigned_user_id')->where('created_by', $user->id)))
            ->orderBy('due_at')->limit(100)->get();
        foreach ($fus as $f) {
            $lead = CrmLead::query()->find($f->lead_id);
            if (! $lead || in_array($lead->status, ['archived', 'lost', 'enrolled'], true)) {
                continue;
            }
            $overdue = $f->due_at < $now;
            $this->push($user->id, $f->company_id, $lead->id, $overdue ? 'followup_overdue' : 'followup_due', ($overdue ? 'fo:' : 'fd:').$f->id, $this->leadMeta($lead, ['followup' => $f->uuid, 'due_at' => $f->due_at->toIso8601String()]));
        }
        if ($this->access->hasAnywhere('crm.lead.assign')) {
            $un = $this->q->leads()->whereIn('crm_leads.status', CrmLead::OPEN)->whereNull('crm_leads.assigned_user_id')->orderBy('crm_leads.id')->limit(self::MAX_UNASSIGNED)->get();
            foreach ($un as $l) {
                $this->push($user->id, $l->company_id, $l->id, 'unassigned', 'un:'.$l->id, $this->leadMeta($l));
            }
        }
    }

    /** Newest first. Notifications whose lead is no longer visible to the user are left out. */
    public function listFor(User $user, int $limit = 40): array
    {
        $this->sync($user);
        $visible = $this->q->leads()->pluck('crm_leads.id')->all();
        $rows = DB::table('crm_notifications')->where('user_id', $user->id)->where('type', 'not like', 'exam\\_%')->where('type', 'not like', 'mr\\_%')->where(fn ($w) => $w->whereNull('lead_id')->orWhereIn('lead_id', $visible ?: [0]))->orderByDesc('id')->limit($limit)->get();
        $items = $rows->map(fn ($r) => ['id' => $r->uuid, 'type' => $r->type, 'meta' => json_decode($r->meta ?: '{}', true), 'read' => $r->read_at !== null, 'at' => CarbonImmutable::parse($r->created_at)->toIso8601String()])->values()->all();

        return ['items' => $items, 'unread' => collect($items)->where('read', false)->count()];
    }

    public function markRead(User $user, ?array $uuids): int
    {
        $q = DB::table('crm_notifications')->where('user_id', $user->id)->where('type', 'not like', 'exam\\_%')->where('type', 'not like', 'mr\\_%')->whereNull('read_at');
        if ($uuids !== null) {
            $q->whereIn('uuid', $uuids ?: ['-']);
        }

        return $q->update(['read_at' => now()]);
    }
}
