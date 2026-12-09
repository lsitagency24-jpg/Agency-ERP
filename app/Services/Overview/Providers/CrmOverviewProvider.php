<?php

namespace App\Services\Overview\Providers;

use App\Models\Company;
use App\Models\CrmLead;
use App\Models\SimpleEntry;
use App\Services\Crm\CrmQuery;
use App\Services\Overview\OverviewFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CRM lead provider for the CEO overview (Phase 10B). Mandatory integration: every figure comes from CrmQuery::metrics (the single
 * lead definition), through the scoped lead query, so company, branch and own-record rules apply. Period metrics use leads created in
 * the selected dates; backlog metrics (open, unassigned, follow-ups) are current. Nothing is invented: no data = no_records.
 */
class CrmOverviewProvider extends SectorProvider
{
    public function __construct(string $key, ?string $module, array $metrics, private CrmQuery $q)
    {
        parent::__construct($key, $module, $metrics);
    }

    public function availability(Company $company): string
    {
        return $this->q->leads()->where('crm_leads.company_id', $company->id)->exists() ? 'available' : 'no_records';
    }

    private function base(array $companyIds, ?int $branchId): Builder
    {
        return $this->q->leads()->whereIn('crm_leads.company_id', $companyIds ?: [0])->when($branchId, fn ($x) => $x->where('crm_leads.branch_id', $branchId));
    }

    /** Lead metrics (config('overview.lead_metrics') keys) for the given companies, optionally one branch. */
    public function aggregate(array $companyIds, ?int $branchId, OverviewFilters $f): array
    {
        $base = $this->base($companyIds, $branchId);
        $now = $this->q->metrics(clone $base);
        $period = clone $base;
        if ($f->from) {
            $period->where('crm_leads.created_at', '>=', CarbonImmutable::parse($f->from, 'Asia/Dhaka')->startOfDay()->utc());
        }
        $period->where('crm_leads.created_at', '<=', CarbonImmutable::parse($f->to, 'Asia/Dhaka')->endOfDay()->utc());
        $p = $this->q->metrics($period);
        $awaiting = (clone $base)->whereIn('crm_leads.status', CrmLead::OPEN)
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('crm_activities')->whereColumn('crm_activities.lead_id', 'crm_leads.id')->where('crm_activities.is_communication', true))->count();

        return ['total' => $p['total'], 'new' => $p['new'], 'today' => $now['today'], 'followups_today' => $now['followups_today'], 'followups_overdue' => $now['followups_overdue'],
            'converted' => $p['enrolled'], 'lost' => $p['lost'], 'active' => $now['active'], 'conversion_rate' => $p['conversion_rate'], 'unassigned' => $now['unassigned'], 'awaiting_first_contact' => $awaiting];
    }

    public function metrics(Company $company, OverviewFilters $f): array
    {
        return $this->aggregate([$company->id], $f->branch?->id, $f);
    }

    /** Primary-source distribution merged across companies by canonical source (each lead once; unknown stays visible). */
    public function sources(array $companyIds, ?int $branchId, OverviewFilters $f): array
    {
        $rows = [];
        foreach ($this->q->bySource($this->base($companyIds, $branchId)) as $r) {
            $k = $r['canonical'] ?: $r['name'];
            $rows[$k] = ['key' => $k, 'name' => $r['name'], 'name_bn' => $r['name_bn'], 'leads' => ($rows[$k]['leads'] ?? 0) + $r['leads']];
        }
        usort($rows, fn ($a, $b) => $b['leads'] <=> $a['leads']);

        return array_values($rows);
    }

    /** Marketing cost facts from real linked expenses: recorded spend, leads attributed to campaigns, cost per lead only when both are real. */
    public function cost(array $companyIds): array
    {
        $spent = (int) DB::table('crm_campaign_expenses as x')->join('simple_entries as e', 'e.id', '=', 'x.simple_entry_id')->whereIn('x.company_id', $companyIds ?: [0])->where('e.status', 'active')->sum('e.amount_minor');
        $pending = (int) DB::table('crm_campaign_expenses as x')->join('simple_entries as e', 'e.id', '=', 'x.simple_entry_id')->whereIn('x.company_id', $companyIds ?: [0])->where('e.status', 'pending_approval')->sum('e.amount_minor');
        $leads = $this->base($companyIds, null)->whereNotNull('crm_leads.campaign_id')->where('crm_leads.status', '!=', 'archived')->count();
        $cpl = $spent > 0 && $leads > 0 ? intdiv($spent + intdiv($leads, 2), $leads) : null;
        unset($pending);

        return ['spent_minor' => $spent, 'pending_minor' => $pending ?? 0, 'campaign_leads' => $leads, 'cost_per_lead_minor' => $cpl, 'available' => $spent > 0 && $leads > 0];
    }
}
