<?php

namespace App\Services\Crm;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\CrmCampaign;
use App\Models\CrmLead;
use App\Models\CrmSource;
use App\Models\SimpleEntry;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SimpleAccounts\FinanceService;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10B step 3: marketing campaigns, lead attribution and campaign spend.
 * Money is never stored here: a campaign expense is an ordinary Phase 05 expense (FinanceService::record, with its own approval limit)
 * linked once to the campaign. Spend is read from those entries by status, so nothing is posted or counted twice.
 */
class CampaignService
{
    public function __construct(private CrmService $crm, private FinanceService $finance, private AuditLogger $audit, private AccessService $access) {}

    private function log(string $action, CrmCampaign $c, array $new = []): void
    {
        $this->audit->record($action, ['company_id' => $c->company_id, 'branch_id' => $c->branch_id, 'subject_type' => 'crm_campaign', 'subject_id' => $c->uuid, 'new' => $new]);
    }

    public function find(string $uuid): CrmCampaign
    {
        $c = CrmCampaign::query()->where('uuid', $uuid)->first();
        if (! $c) {
            throw new RuleViolation('not_found', 'Campaign not found.', 404);
        }

        return $c;
    }

    private function text(mixed $v, int $max, bool $req = false, string $label = 'This field'): ?string
    {
        $v = trim((string) ($v ?? ''));
        if ($v === '') {
            if ($req) {
                throw new RuleViolation('required', "$label is required.", 422);
            }

            return null;
        }
        if (mb_strlen($v) > $max) {
            throw new RuleViolation('too_long', "$label is too long (max $max).", 422);
        }

        return $v;
    }

    private function date(mixed $v, string $label, bool $req): ?string
    {
        if ($v === null || $v === '') {
            if ($req) {
                throw new RuleViolation('invalid_date', "$label is required.", 422);
            }

            return null;
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', "$label must be YYYY-MM-DD.", 422);
        }

        return (string) $v;
    }

    private function nextNo(Company $c): string
    {
        $n = (int) CrmCampaign::query()->withoutGlobalScopes()->where('company_id', $c->id)->count() + 1;
        do {
            $no = 'CMP-'.str_pad((string) $n++, 5, '0', STR_PAD_LEFT);
        } while (CrmCampaign::query()->withoutGlobalScopes()->where(['company_id' => $c->id, 'campaign_no' => $no])->exists());

        return $no;
    }

    /** Create (no $camp) or edit a campaign. */
    public function save(User $actor, array $in, ?CrmCampaign $camp = null): CrmCampaign
    {
        $c = $camp ? Company::query()->findOrFail($camp->company_id) : $this->crm->company((string) ($in['company'] ?? ''));
        $branch = null;
        $branchUuid = $in['branch'] ?? ($camp ? Branch::query()->whereKey($camp->branch_id)->value('uuid') : null);
        if ($branchUuid) {
            $branch = $this->crm->branch($c, $branchUuid);
        }
        $this->crm->need('crm.campaign.manage', $c, $branch?->id);
        if (! $branch && ! $this->access->can('crm.campaign.manage', $c->id)) {
            throw new RuleViolation('branch_required', 'Choose a branch.', 422);
        }
        $data = [];
        if (! $camp || array_key_exists('name', $in)) {
            $data['name'] = $this->text($in['name'] ?? '', 160, true, 'Campaign name');
        }
        if (! $camp || array_key_exists('starts_on', $in)) {
            $data['starts_on'] = $this->date($in['starts_on'] ?? null, 'Start date', true);
        }
        if (array_key_exists('ends_on', $in)) {
            $data['ends_on'] = $this->date($in['ends_on'], 'End date', false);
        }
        $start = $data['starts_on'] ?? $camp?->starts_on?->toDateString();
        $end = array_key_exists('ends_on', $data) ? $data['ends_on'] : $camp?->ends_on?->toDateString();
        if ($start && $end && $end < $start) {
            throw new RuleViolation('invalid_dates', 'The end date cannot be before the start date.', 422);
        }
        if (array_key_exists('budget', $in) || ! $camp) {
            try {
                $b = Money::parse((string) ($in['budget'] ?? '0'));
            } catch (\InvalidArgumentException) {
                throw new RuleViolation('invalid_amount', 'Budget is not a valid amount.', 422);
            }
            if ($b < 0) {
                throw new RuleViolation('invalid_amount', 'Budget cannot be negative.', 422);
            }
            $data['budget_minor'] = $b;
        }
        foreach (['platform' => 60, 'objective' => 255, 'notes' => 4000] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $data[$k] = $this->text($in[$k], $max);
            }
        }
        if (array_key_exists('source', $in)) {
            $data['source_id'] = $in['source'] ? CrmSource::query()->where(['uuid' => $in['source'], 'company_id' => $c->id])->value('id') ?? throw new RuleViolation('invalid_source', 'Choose a valid lead source.', 422) : null;
        }
        if (array_key_exists('category', $in)) {
            $data['category_id'] = $in['category'] ? CourseCategory::query()->where(['uuid' => $in['category'], 'company_id' => $c->id])->value('id') ?? throw new RuleViolation('invalid_category', 'Choose a valid category.', 422) : null;
        }
        if (array_key_exists('course', $in)) {
            $data['course_id'] = $in['course'] ? Course::query()->where(['uuid' => $in['course'], 'company_id' => $c->id])->value('id') ?? throw new RuleViolation('invalid_course', 'Choose a valid course.', 422) : null;
        }
        if (array_key_exists('owner', $in)) {
            $data['owner_user_id'] = $in['owner'] ? User::query()->where('uuid', $in['owner'])->value('id') ?? throw new RuleViolation('invalid_owner', 'Choose a valid staff member.', 422) : null;
        }

        return DB::transaction(function () use ($actor, $c, $branch, $camp, $data) {
            if (! $camp) {
                $camp = CrmCampaign::query()->create($data + ['company_id' => $c->id, 'branch_id' => $branch?->id, 'campaign_no' => $this->nextNo($c), 'status' => 'draft', 'created_by' => $actor->id]);
                $this->log('crm.campaign.created', $camp, ['no' => $camp->campaign_no]);
            } else {
                $camp->forceFill($data)->save();
                $this->log('crm.campaign.updated', $camp, array_keys($data));
            }

            return $camp->refresh();
        });
    }

    private const FLOW = ['draft' => ['active', 'cancelled'], 'active' => ['paused', 'completed', 'cancelled'], 'paused' => ['active', 'completed', 'cancelled'], 'completed' => [], 'cancelled' => []];

    public function setStatus(User $actor, CrmCampaign $camp, string $to): CrmCampaign
    {
        $c = Company::query()->findOrFail($camp->company_id);
        $this->crm->need('crm.campaign.manage', $c, $camp->branch_id);
        if (! in_array($to, self::FLOW[$camp->status] ?? [], true)) {
            throw new RuleViolation('invalid_transition', 'This campaign cannot move from '.$camp->status.' to '.$to.'.', 422);
        }
        $from = $camp->status;
        $camp->forceFill(['status' => $to])->save();
        $this->log('crm.campaign.status', $camp, ['from' => $from, 'to' => $to]);

        return $camp;
    }

    // ------------------------------------------------------------- expenses

    /** Record a NEW marketing expense through Phase 05 and link it. The Phase 05 approval limit applies unchanged. */
    public function addExpense(User $actor, CrmCampaign $camp, array $in): array
    {
        $c = Company::query()->findOrFail($camp->company_id);
        $this->crm->need('crm.campaign.manage', $c, $camp->branch_id);
        if (in_array($camp->status, ['completed', 'cancelled'], true)) {
            throw new RuleViolation('campaign_closed', 'This campaign is closed; it cannot take new expenses.', 409);
        }
        $branchUuid = $camp->branch_id ? Branch::query()->whereKey($camp->branch_id)->value('uuid') : ($in['branch'] ?? null);
        $key = 'crm-campaign-'.$camp->uuid.'-'.($in['idempotency_key'] ?? bin2hex(random_bytes(8)));
        $dup = false;
        $entry = DB::transaction(function () use ($actor, $c, $camp, $in, $branchUuid, $key, &$dup) {
            $entry = $this->finance->record($actor, [
                'company' => $c->uuid, 'branch' => $branchUuid, 'kind' => 'expense', 'entry_date' => $in['entry_date'] ?? '', 'amount' => $in['amount'] ?? '',
                'category_id' => $in['category_id'] ?? null, 'account_id' => $in['account_id'] ?? null, 'payment_method' => $in['payment_method'] ?? null,
                'party' => $in['party'] ?? null, 'description' => ($in['description'] ?? null) ?: ('Campaign '.$camp->campaign_no.' - '.$camp->name),
                'reference' => $camp->campaign_no, 'idempotency_key' => $key, 'action' => 'submit',
            ], $dup);
            DB::table('crm_campaign_expenses')->insertOrIgnore(['campaign_id' => $camp->id, 'company_id' => $c->id, 'simple_entry_id' => $entry->id, 'linked_by' => $actor->id, 'created_at' => now()]);
            if (! $dup) {
                $this->log('crm.campaign.expense_added', $camp, ['entry' => $entry->txn_no]);
            }

            return $entry;
        });

        return ['entry' => $entry, 'duplicate' => $dup];
    }

    /** Link an EXISTING expense (same company) that is not linked to any campaign yet. */
    public function linkExpense(User $actor, CrmCampaign $camp, string $entryUuid): SimpleEntry
    {
        $c = Company::query()->findOrFail($camp->company_id);
        $this->crm->need('crm.campaign.manage', $c, $camp->branch_id);
        $entry = SimpleEntry::query()->where(['uuid' => $entryUuid, 'company_id' => $c->id, 'kind' => 'expense'])->first();
        if (! $entry) {
            throw new RuleViolation('not_found', 'Expense not found.', 404);
        }
        if ($camp->branch_id && $entry->branch_id !== $camp->branch_id) {
            throw new RuleViolation('branch_mismatch', 'This expense belongs to another branch.', 422);
        }
        if (! in_array($entry->status, ['active', 'pending_approval', 'draft'], true)) {
            throw new RuleViolation('invalid_expense', 'Only draft, pending or recorded expenses can be linked.', 422);
        }
        if (DB::table('crm_campaign_expenses')->where('simple_entry_id', $entry->id)->exists()) {
            throw new RuleViolation('already_linked', 'This expense is already linked to a campaign.', 409);
        }
        DB::table('crm_campaign_expenses')->insert(['campaign_id' => $camp->id, 'company_id' => $c->id, 'simple_entry_id' => $entry->id, 'linked_by' => $actor->id, 'created_at' => now()]);
        $this->log('crm.campaign.expense_linked', $camp, ['entry' => $entry->txn_no]);

        return $entry;
    }

    public function unlinkExpense(User $actor, CrmCampaign $camp, string $entryUuid): void
    {
        $c = Company::query()->findOrFail($camp->company_id);
        $this->crm->need('crm.campaign.manage', $c, $camp->branch_id);
        $id = SimpleEntry::query()->where(['uuid' => $entryUuid, 'company_id' => $c->id])->value('id');
        if (! $id || ! DB::table('crm_campaign_expenses')->where(['campaign_id' => $camp->id, 'simple_entry_id' => $id])->delete()) {
            throw new RuleViolation('not_found', 'This expense is not linked to the campaign.', 404);
        }
        $this->log('crm.campaign.expense_unlinked', $camp, ['entry' => $entryUuid]);
    }

    // ------------------------------------------------------------- reads

    /** Spend by approval state. spent = recorded (approved and posted); pending = waiting for approval. Rejected, cancelled and void never count. */
    public function spend(array $campaignIds): array
    {
        $out = [];
        $rows = DB::table('crm_campaign_expenses as x')->join('simple_entries as e', 'e.id', '=', 'x.simple_entry_id')->whereIn('x.campaign_id', $campaignIds ?: [0])
            ->whereIn('e.status', ['active', 'pending_approval', 'draft'])->groupBy('x.campaign_id', 'e.status')->selectRaw('x.campaign_id, e.status, SUM(e.amount_minor) as amt, COUNT(*) as n')->get();
        foreach ($rows as $r) {
            $k = $r->status === 'active' ? 'spent' : ($r->status === 'pending_approval' ? 'pending' : 'draft');
            $out[$r->campaign_id][$k] = (int) $r->amt;
            $out[$r->campaign_id][$k.'_count'] = (int) $r->n;
        }

        return $out;
    }

    public function leadStats(array $campaignIds): array
    {
        $out = [];
        $rows = CrmLead::query()->whereIn('campaign_id', $campaignIds ?: [0])->where('status', '!=', 'archived')->groupBy('campaign_id')
            ->selectRaw("campaign_id, COUNT(*) as leads, SUM(CASE WHEN status='enrolled' THEN 1 ELSE 0 END) as enrolled, SUM(CASE WHEN status='admission_pending' THEN 1 ELSE 0 END) as ready")->get();
        foreach ($rows as $r) {
            $out[$r->campaign_id] = ['leads' => (int) $r->leads, 'enrolled' => (int) $r->enrolled, 'ready' => (int) $r->ready];
        }

        return $out;
    }

    private function ref($m): array
    {
        return ['id' => $m->uuid, 'name' => $m->name, 'name_bn' => $m->name_bn];
    }

    /** One campaign as the API shows it. Cost per lead exists ONLY when recorded spend and at least one lead both exist. */
    public function present(CrmCampaign $camp, ?array $spend = null, ?array $leads = null, bool $detail = false): array
    {
        $spend ??= $this->spend([$camp->id])[$camp->id] ?? [];
        $leads ??= $this->leadStats([$camp->id])[$camp->id] ?? ['leads' => 0, 'enrolled' => 0, 'ready' => 0];
        $spent = (int) ($spend['spent'] ?? 0);
        $pending = (int) ($spend['pending'] ?? 0);
        $cpl = ($spent > 0 && $leads['leads'] > 0) ? intdiv($spent + intdiv($leads['leads'], 2), $leads['leads']) : null;
        $out = [
            'id' => $camp->uuid, 'campaign_no' => $camp->campaign_no, 'name' => $camp->name, 'status' => $camp->status,
            'company_id' => Company::query()->whereKey($camp->company_id)->value('uuid'),
            'branch' => $camp->branch_id ? ['id' => Branch::query()->whereKey($camp->branch_id)->value('uuid'), 'name' => Branch::query()->whereKey($camp->branch_id)->value('name')] : null,
            'source' => $camp->source_id ? $this->ref(CrmSource::query()->withoutGlobalScopes()->find($camp->source_id)) : null,
            'platform' => $camp->platform, 'objective' => $camp->objective, 'starts_on' => $camp->starts_on?->toDateString(), 'ends_on' => $camp->ends_on?->toDateString(),
            'category' => $camp->category_id ? $this->ref(CourseCategory::query()->withoutGlobalScopes()->find($camp->category_id)) : null,
            'course' => $camp->course_id ? $this->ref(Course::query()->withoutGlobalScopes()->find($camp->course_id)) : null,
            'owner' => $camp->owner_user_id ? User::query()->whereKey($camp->owner_user_id)->value('name') : null,
            'budget' => Money::format((int) $camp->budget_minor), 'spent' => Money::format($spent), 'pending' => Money::format($pending),
            'remaining' => Money::format(max(0, (int) $camp->budget_minor - $spent)), 'over_budget' => $camp->budget_minor > 0 && ($spent + $pending) > $camp->budget_minor,
            'leads' => $leads['leads'], 'enrolled' => $leads['enrolled'], 'ready_for_admission' => $leads['ready'],
            'cost_per_lead' => $cpl === null ? null : Money::format($cpl),
            'cost_per_lead_note' => $cpl === null ? ($leads['leads'] === 0 ? 'no_leads' : 'no_recorded_spend') : null,
            'notes' => $camp->notes, 'created_at' => $camp->created_at?->toIso8601String(),
        ];
        if ($detail) {
            $out['expenses'] = DB::table('crm_campaign_expenses as x')->join('simple_entries as e', 'e.id', '=', 'x.simple_entry_id')->where('x.campaign_id', $camp->id)->orderByDesc('e.entry_date')
                ->get(['e.uuid', 'e.txn_no', 'e.entry_date', 'e.amount_minor', 'e.status', 'e.description', 'e.party'])
                ->map(fn ($e) => ['id' => $e->uuid, 'txn_no' => $e->txn_no, 'date' => $e->entry_date, 'amount' => Money::format((int) $e->amount_minor), 'status' => $e->status, 'description' => $e->description, 'party' => $e->party])->all();
        }

        return $out;
    }
}
