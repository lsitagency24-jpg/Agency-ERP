import { ErrorState } from '@/components/States';
import { Button, Card, PageHeader, SelectInput } from '@/components/ui';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import type { MessageKey } from '@/i18n';
import { nm, useCrmScope } from './kit';
import { NotificationsButton, ReportsTab } from './extras';
import { FollowupsTab, LeadFormDialog, LeadsTab, OverviewTab, PipelineTab, SourcesTab, VisitorsTab } from './tabs';

const TABS = ['overview', 'leads', 'visitors', 'followups', 'sources', 'pipeline', 'reports'] as const;

/** One CRM page with compact tabs: overview, leads, visitors, follow-ups, sources and pipeline. */
export default function CrmPage() {
    const { t, locale } = useApp();
    const sc = useCrmScope();
    const [sp, setSp] = useSearchParams();
    const nav = useNavigate();
    const tab = (TABS as readonly string[]).includes(sp.get('tab') ?? '') ? (sp.get('tab') as (typeof TABS)[number]) : 'overview';
    const [dlg, setDlg] = useState<'lead' | 'visitor' | null>(sp.get('new') === 'lead' ? 'lead' : sp.get('new') === 'visitor' ? 'visitor' : null);
    const [rev, setRev] = useState(0);
    const init = Object.fromEntries([...sp.entries()].filter(([k]) => k !== 'new'));
    const go = (to: string, extra: Record<string, string> = {}) => setSp({ tab: to, ...extra });

    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('crm.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('crm.noWorkspace')}</p></Card>;
    const c = sc.company;
    return (
        <>
            <PageHeader title={t('crm.title')} description={t('crm.sub')} actions={(
                <span className="flex flex-wrap gap-2"><NotificationsButton />{c?.can.create && <><Button onClick={() => setDlg('lead')} data-testid="add-lead">{t('crm.add.lead')}</Button><Button variant="secondary" onClick={() => setDlg('visitor')} data-testid="add-visitor">{t('crm.add.visitor')}</Button></>}</span>)} />
            {sc.companies.length > 1 && (
                <label className="ov-field ov-inline mb-3">{t('crm.company')}<SelectInput value={c?.id ?? ''} onChange={(e) => sc.setCompany(e.target.value)} data-testid="crm-company">{sc.companies.map((x) => <option key={x.id} value={x.id}>{nm(x, locale)}</option>)}</SelectInput></label>)}
            <div className="mb-4 flex flex-wrap gap-1 border-b border-border" role="tablist" data-testid="crm-tabs">
                {TABS.filter((x) => x !== 'reports' || c?.can.reports).map((x) => (
                    <button key={x} type="button" role="tab" aria-selected={tab === x} data-testid={`tab-${x}`} onClick={() => go(x)}
                        className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === x ? 'border-primary font-semibold' : 'border-transparent text-muted hover:text-fg'}`}>{t(`crm.tab.${x}` as MessageKey)}</button>))}
            </div>
            {c && (
                <div key={`${c.id}-${rev}`}>
                    {tab === 'overview' && <OverviewTab company={c} go={go} />}
                    {tab === 'leads' && <LeadsTab company={c} init={init} onAddLead={() => setDlg('lead')} onAddVisitor={() => setDlg('visitor')} />}
                    {tab === 'visitors' && <VisitorsTab company={c} />}
                    {tab === 'followups' && <FollowupsTab company={c} methods={sc.meta?.methods ?? []} init={init} />}
                    {tab === 'sources' && <SourcesTab company={c} canonical={['facebook_instagram', 'whatsapp', 'messenger', 'phone', 'office_visit', 'reference', 'website', 'tiktok', 'youtube', 'google', 'paid_ads', 'organic', 'unknown', 'other']} />}
                    {tab === 'pipeline' && <PipelineTab company={c} />}
                    {tab === 'reports' && c.can.reports && <ReportsTab company={c} />}
                </div>)}
            {c && dlg && <LeadFormDialog mode={dlg} company={c} onClose={() => setDlg(null)} onDone={(id) => { setDlg(null); setRev((n) => n + 1); if (dlg === 'lead') nav(`/education/crm/leads/${id}`); }} />}
        </>
    );
}
