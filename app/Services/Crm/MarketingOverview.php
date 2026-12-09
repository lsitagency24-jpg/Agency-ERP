<?php

namespace App\Services\Crm;

use App\Exceptions\RuleViolation;
use App\Models\Company;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignMessage;
use App\Models\CrmVisit;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Marketing dashboard numbers: ad cost, messages, leads and visitors for today, this month and all time, plus a monthly series.
 * Ad cost is only the recorded (active) Phase 05 expenses linked to campaigns; nothing is entered twice and nothing is estimated.
 * Cost per message uses the spend of campaigns whose platform is "SMS" divided by the messages recorded in the same period.
 */
class MarketingOverview
{
    public function __construct(private CrmQuery $q, private CrmService $crm, private AuditLogger $audit, private AccessService $access) {}

    /** Company-wide right, or a right at some branch of the company (branch managers read their own branch only: every query below is access-scoped). */
    private function mayView(Company $c): void
    {
        if (! $this->access->can('crm.campaign.view', $c->id) && ($this->access->branchIds('crm.campaign.view') ?? []) === []) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this here.', 403);
        }
    }

    private function cost(array $campaignIds, ?string $from, ?string $to, bool $smsOnly = false): int
    {
        if (! $campaignIds) {
            return 0;
        }
        $q = DB::table('crm_campaign_expenses as x')->join('simple_entries as e', 'e.id', '=', 'x.simple_entry_id')->join('crm_campaigns as c', 'c.id', '=', 'x.campaign_id')
            ->whereIn('x.campaign_id', $campaignIds)->where('e.status', 'active');
        if ($smsOnly) {
            $q->whereRaw("LOWER(TRIM(c.platform)) = 'sms'");
        }
        if ($from) {
            $q->where('e.entry_date', '>=', $from);
        }
        if ($to) {
            $q->where('e.entry_date', '<=', $to);
        }

        return (int) $q->sum('e.amount_minor');
    }

    /** @return array<string,mixed> */
    private function window(Company $c, array $ids, ?string $from, ?string $to): array
    {
        $lo = $from ? CarbonImmutable::parse($from, CrmService::TZ)->startOfDay()->utc() : null;
        $hi = $to ? CarbonImmutable::parse($to, CrmService::TZ)->endOfDay()->utc() : null;
        $leads = $this->q->leads()->where('crm_leads.company_id', $c->id)->where('crm_leads.status', '!=', 'archived');
        $visits = CrmVisit::query()->where('company_id', $c->id);
        $msgs = CrmCampaignMessage::query()->where('company_id', $c->id);
        if ($lo) {
            $leads->where('crm_leads.created_at', '>=', $lo);
            $visits->where('visited_at', '>=', $lo);
            $msgs->where('sent_on', '>=', $from);
        }
        if ($hi) {
            $leads->where('crm_leads.created_at', '<=', $hi);
            $visits->where('visited_at', '<=', $hi);
            $msgs->where('sent_on', '<=', $to);
        }
        $campaignLeads = (clone $leads)->whereNotNull('crm_leads.campaign_id')->count();
        $cost = $this->cost($ids, $from, $to);
        $smsCost = $this->cost($ids, $from, $to, true);
        $messages = (int) $msgs->sum('messages');

        return [
            'ad_cost' => Money::format($cost), 'messages' => $messages, 'leads' => (clone $leads)->count(), 'visitors' => $visits->count(),
            'campaign_leads' => $campaignLeads,
            'cost_per_lead' => ($cost > 0 && $campaignLeads > 0) ? Money::format(intdiv($cost + intdiv($campaignLeads, 2), $campaignLeads)) : null,
            'cost_per_message' => ($smsCost > 0 && $messages > 0) ? Money::format(intdiv($smsCost + intdiv($messages, 2), $messages)) : null, // minor units (paisa) per message
            'sms_cost' => Money::format($smsCost),
        ];
    }

    /** @return array<string,mixed> */
    public function build(Company $c): array
    {
        $this->mayView($c);
        $now = CarbonImmutable::now(CrmService::TZ);
        $today = $now->toDateString();
        $month = $now->startOfMonth()->toDateString();
        $ids = CrmCampaign::query()->where('company_id', $c->id)->pluck('id')->all();

        $series = [];
        for ($m = 1; $m <= 12; $m++) {
            $s = $now->setDate($now->year, $m, 1)->startOfMonth();
            $w = $this->window($c, $ids, $s->toDateString(), $s->endOfMonth()->toDateString());
            $series[] = ['month' => $m, 'ad_cost' => $w['ad_cost'], 'messages' => $w['messages'], 'leads' => $w['leads'], 'visitors' => $w['visitors']];
        }

        return ['today' => $this->window($c, $ids, $today, $today), 'month' => $this->window($c, $ids, $month, $today), 'total' => $this->window($c, $ids, null, null),
            'series' => $series, 'year' => $now->year, 'sms_note' => 'Cost per message = spend on campaigns whose platform is SMS / messages recorded in the same period.'];
    }

    // ------------------------------------------------------------------ message records

    /** @return array<int,array<string,mixed>> */
    public function messages(Company $c, int $limit = 20): array
    {
        $this->mayView($c);

        return CrmCampaignMessage::query()->where('company_id', $c->id)->orderByDesc('sent_on')->orderByDesc('id')->limit($limit)->get()->map(fn ($m) => $this->present($m))->all();
    }

    private function present(CrmCampaignMessage $m): array
    {
        $camp = $m->campaign_id ? CrmCampaign::query()->find($m->campaign_id) : null;

        return ['id' => $m->uuid, 'sent_on' => $m->sent_on->toDateString(), 'messages' => $m->messages, 'note' => $m->note, 'campaign' => $camp ? ['id' => $camp->uuid, 'name' => $camp->name, 'campaign_no' => $camp->campaign_no] : null];
    }

    public function addMessages(User $actor, Company $c, array $in): array
    {
        $this->crm->need('crm.campaign.manage', $c);
        $n = $in['messages'] ?? null;
        if (! is_numeric($n) || (int) $n != $n || (int) $n < 1 || (int) $n > 10000000) {
            throw new RuleViolation('invalid_messages', 'Enter the number of messages as a whole number from 1 to 10,000,000.', 422);
        }
        $date = (string) ($in['sent_on'] ?? '');
        try {
            $d = CarbonImmutable::createFromFormat('Y-m-d', $date, CrmService::TZ);
        } catch (\Throwable) {
            $d = false;
        }
        if (! $d || $d->toDateString() !== $date) {
            throw new RuleViolation('invalid_date', 'Enter the date the messages were sent.', 422);
        }
        if ($d->isAfter(CarbonImmutable::now(CrmService::TZ)->endOfDay())) {
            throw new RuleViolation('invalid_date', 'The date cannot be in the future.', 422);
        }
        $camp = null;
        if (! empty($in['campaign'])) {
            $camp = CrmCampaign::query()->where(['uuid' => (string) $in['campaign'], 'company_id' => $c->id])->first() ?: throw new RuleViolation('invalid_campaign', 'Choose a campaign of this company.', 422);
        }
        $note = trim((string) ($in['note'] ?? ''));
        if (mb_strlen($note) > 255) {
            throw new RuleViolation('invalid_input', 'The note is too long.', 422);
        }
        $row = CrmCampaignMessage::query()->create(['company_id' => $c->id, 'branch_id' => $camp?->branch_id, 'campaign_id' => $camp?->id, 'sent_on' => $date, 'messages' => (int) $n, 'note' => $note ?: null, 'created_by' => $actor->id]);
        $this->audit->record('crm.messages.added', ['company_id' => $c->id, 'branch_id' => $row->branch_id, 'subject_type' => 'crm_campaign_message', 'subject_id' => $row->uuid, 'new' => ['messages' => (int) $n, 'sent_on' => $date]]);

        return $this->present($row);
    }

    public function removeMessages(User $actor, string $uuid): void
    {
        $row = CrmCampaignMessage::query()->where('uuid', $uuid)->first() ?: throw new RuleViolation('not_found', 'Record not found.', 404);
        $c = Company::query()->findOrFail($row->company_id);
        $this->crm->need('crm.campaign.manage', $c);
        $row->delete();
        $this->audit->record('crm.messages.removed', ['company_id' => $c->id, 'branch_id' => $row->branch_id, 'subject_type' => 'crm_campaign_message', 'subject_id' => $uuid, 'old' => ['messages' => $row->messages, 'sent_on' => $row->sent_on->toDateString()]]);
    }
}
