import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { Dialog } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, nm, useCrmScope, type CrmCompany, type Page } from './kit';
import { MarketingOverview } from './MarketingOverview';

type Ref = { id: string; name: string; name_bn: string | null };
type Camp = {
    id: string; campaign_no: string; name: string; status: string; company_id: string; branch: { id: string; name: string } | null; source: Ref | null; platform: string | null; objective: string | null;
    starts_on: string; ends_on: string | null; course: Ref | null; owner: string | null; budget: string; spent: string; pending: string; remaining: string; over_budget: boolean; leads: number; enrolled: number;
    ready_for_admission: number; cost_per_lead: string | null; cost_per_lead_note: string | null; notes: string | null;
    expenses?: { id: string; txn_no: string | null; date: string; amount: string; status: string; description: string | null; party: string | null }[];
};
type Analytics = { data: { campaigns: number; active: number; budget: string; spent: string; pending: string; leads: number; enrolled: number; cost_per_lead: string | null; cost_per_lead_note: string | null } };
type CampOpts = { data: { categories: Ref[]; accounts: (Ref & { branch: string | null })[]; methods: string[] } };

const TONE: Record<string, 'neutral' | 'success' | 'warning' | 'danger' | 'primary' | 'info'> = { draft: 'neutral', active: 'success', paused: 'warning', completed: 'primary', cancelled: 'danger' };
const NEXT: Record<string, string[]> = { draft: ['active', 'cancelled'], active: ['paused', 'completed', 'cancelled'], paused: ['active', 'completed', 'cancelled'], completed: [], cancelled: [] };
const bdt = (v: string) => `৳ ${Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

function CampBadge({ s }: { s: string }) {
    const { t } = useApp();
    return <StatusBadge tone={TONE[s] ?? 'neutral'}>{t(`crm.mk.st.${s}` as MessageKey)}</StatusBadge>;
}
function Kpi({ label, value, note, testId }: { label: string; value: string | number; note?: string; testId: string }) {
    return <Card className="min-h-[76px]"><p className="text-xs text-muted">{label}</p><p className="mt-1 text-xl font-semibold tnum" data-testid={testId}>{value}</p>{note && <p className="mt-1 text-xs text-muted">{note}</p>}</Card>;
}
const cplView = (v: string | null, note: string | null, t: (k: MessageKey) => string) => (v ? bdt(v) : '—') + '|' + (v ? '' : note === 'no_leads' ? t('crm.mk.cplNoLeads') : note === 'no_recorded_spend' ? t('crm.mk.cplNoSpend') : '');

function CampaignForm({ company, camp, onClose, onDone }: { company: CrmCompany; camp?: Camp; onClose: () => void; onDone: (id: string) => void }) {
    const { t, locale, toast } = useApp();
    const [v, setV] = useState({ name: camp?.name ?? '', branch: camp?.branch?.id ?? company.branches[0]?.id ?? '', source: camp?.source?.id ?? '', platform: camp?.platform ?? '', objective: camp?.objective ?? '', starts_on: camp?.starts_on ?? '', ends_on: camp?.ends_on ?? '',
        budget: camp ? camp.budget : '', course: camp?.course?.id ?? '', notes: camp?.notes ?? '' });
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const set = (k: keyof typeof v, x: string) => setV((s) => ({ ...s, [k]: x }));
    return (
        <Dialog open title={camp ? t('crm.mk.edit') : t('crm.mk.new')} onClose={onClose}>
            <form className="space-y-3" onSubmit={async (e) => {
                e.preventDefault(); setBusy(true); setErr('');
                try {
                    const body = { company: company.id, branch: v.branch, name: v.name, source: v.source || null, platform: v.platform || null, objective: v.objective || null, starts_on: v.starts_on, ends_on: v.ends_on || null, budget: v.budget || '0', course: v.course || null, notes: v.notes || null };
                    const r = camp ? await api<{ data: Camp }>('PUT', `/crm/campaigns/${camp.id}`, body) : await api<{ data: Camp }>('POST', '/crm/campaigns', body);
                    toast('success', t('crm.saved')); onDone(r.data.id);
                } catch (x) { setErr(apiFail(x, t('crm.failed'))); } finally { setBusy(false); }
            }}>
                <Field label={t('crm.mk.f.name')} id="m-n"><TextInput id="m-n" required value={v.name} onChange={(e) => set('name', e.target.value)} /></Field>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.mk.f.branch')} id="m-b"><SelectInput id="m-b" value={v.branch} disabled={!!camp} onChange={(e) => set('branch', e.target.value)}>{company.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></Field>
                    <Field label={t('crm.mk.f.source')} id="m-s"><SelectInput id="m-s" value={v.source} onChange={(e) => set('source', e.target.value)}><option value="">—</option>{company.sources.map((s) => <option key={s.id} value={s.id}>{nm(s, locale)}</option>)}</SelectInput></Field>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.mk.f.start')} id="m-st"><TextInput id="m-st" type="date" required value={v.starts_on} onChange={(e) => set('starts_on', e.target.value)} /></Field>
                    <Field label={t('crm.mk.f.end')} id="m-en"><TextInput id="m-en" type="date" value={v.ends_on} onChange={(e) => set('ends_on', e.target.value)} /></Field>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.mk.f.budget')} id="m-bu"><TextInput id="m-bu" inputMode="decimal" value={v.budget} onChange={(e) => set('budget', e.target.value)} /></Field>
                    <Field label={t('crm.mk.f.platform')} id="m-pl"><TextInput id="m-pl" value={v.platform} onChange={(e) => set('platform', e.target.value)} /></Field>
                </div>
                <Field label={t('crm.mk.f.course')} id="m-c"><SelectInput id="m-c" value={v.course} onChange={(e) => set('course', e.target.value)}><option value="">—</option>{company.courses.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                <Field label={t('crm.mk.f.objective')} id="m-o"><TextInput id="m-o" value={v.objective} onChange={(e) => set('objective', e.target.value)} /></Field>
                <Field label={t('crm.mk.f.notes')} id="m-no"><TextArea id="m-no" rows={2} value={v.notes} onChange={(e) => set('notes', e.target.value)} /></Field>
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="camp-save">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}

function ExpenseForm({ company, camp, onClose, onDone }: { company: CrmCompany; camp: Camp; onClose: () => void; onDone: () => void }) {
    const { t, locale, toast } = useApp();
    const o = useFetch<CampOpts>(`/crm/campaigns/options?company=${company.id}`, [company.id]);
    const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Dhaka' });
    const [v, setV] = useState({ entry_date: today, amount: '', category_id: '', account_id: '', payment_method: '', party: '', description: '' });
    const [key] = useState(() => (crypto.randomUUID ? crypto.randomUUID().replace(/-/g, '') : String(Date.now())));
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const set = (k: keyof typeof v, x: string) => setV((s) => ({ ...s, [k]: x }));
    const cats = o.data?.data.categories ?? []; const accs = (o.data?.data.accounts ?? []).filter((a) => !a.branch || a.branch === camp.branch?.id);
    return (
        <Dialog open title={t('crm.mk.exp.add')} onClose={onClose}>
            <form className="space-y-3" onSubmit={async (e) => {
                e.preventDefault(); setBusy(true); setErr('');
                try {
                    const r = await api<{ data: { status: string } }>('POST', `/crm/campaigns/${camp.id}/expenses`, { ...v, category_id: v.category_id || cats[0]?.id, payment_method: v.payment_method || null, party: v.party || null, description: v.description || null, idempotency_key: key });
                    toast('success', t(r.data.status === 'pending_approval' ? 'crm.mk.expPending' : 'crm.mk.expAdded')); onDone();
                } catch (x) { setErr(apiFail(x, t('crm.failed'))); } finally { setBusy(false); }
            }}>
                <p className="text-sm text-muted">{t('crm.mk.exp.hint')}</p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.mk.exp.date')} id="x-d"><TextInput id="x-d" type="date" required max={today} value={v.entry_date} onChange={(e) => set('entry_date', e.target.value)} /></Field>
                    <Field label={t('crm.mk.exp.amount')} id="x-a"><TextInput id="x-a" required inputMode="decimal" value={v.amount} onChange={(e) => set('amount', e.target.value)} data-testid="exp-amount" /></Field>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.mk.exp.category')} id="x-c"><SelectInput id="x-c" value={v.category_id || cats[0]?.id || ''} onChange={(e) => set('category_id', e.target.value)}>{cats.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                    <Field label={t('crm.mk.exp.account')} id="x-ac"><SelectInput id="x-ac" required value={v.account_id} onChange={(e) => set('account_id', e.target.value)}><option value="">{t('crm.pick')}</option>{accs.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)}</option>)}</SelectInput></Field>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.mk.exp.method')} id="x-m"><SelectInput id="x-m" value={v.payment_method} onChange={(e) => set('payment_method', e.target.value)}><option value="">—</option>{(o.data?.data.methods ?? []).map((m) => <option key={m} value={m}>{m}</option>)}</SelectInput></Field>
                    <Field label={t('crm.mk.exp.party')} id="x-p"><TextInput id="x-p" value={v.party} onChange={(e) => set('party', e.target.value)} /></Field>
                </div>
                <Field label={t('crm.mk.exp.desc')} id="x-de"><TextInput id="x-de" value={v.description} onChange={(e) => set('description', e.target.value)} /></Field>
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} disabled={!v.account_id} data-testid="exp-save">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}

/** /education/marketing: campaign list with totals. */
export default function MarketingPage() {
    const { t, locale } = useApp();
    const sc = useCrmScope();
    const nav = useNavigate();
    const [sp] = useSearchParams();
    const [status, setStatus] = useState(''); const [q, setQ] = useState(''); const [dlg, setDlg] = useState(sp.get('new') === '1');
    const c = sc.company;
    const qs = new URLSearchParams({ company: c?.id ?? '', ...(status ? { status } : {}), ...(q ? { q } : {}), per_page: '100' }).toString();
    const list = useFetch<Page<Camp>>(c ? `/crm/campaigns?${qs}` : null, [qs]);
    const an = useFetch<Analytics>(c ? `/crm/campaigns/analytics?company=${c.id}` : null, [c?.id]);
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('crm.loadError')} />;
    if (!sc.loading && !c) return <Card><p className="text-sm text-muted">{t('crm.mk.noWorkspace')}</p></Card>;
    const a = an.data?.data;
    const [cpl, cplNote] = a ? cplView(a.cost_per_lead, a.cost_per_lead_note, t).split('|') : ['—', ''];
    return (
        <>
            <PageHeader title={t('crm.mk.title')} description={t('crm.mk.sub')} actions={c?.can.campaigns ? <Button onClick={() => setDlg(true)} data-testid="camp-new">{t('crm.mk.new')}</Button> : undefined} />
            {sc.companies.length > 1 && <label className="ov-field ov-inline mb-3">{t('crm.company')}<SelectInput value={c?.id ?? ''} onChange={(e) => sc.setCompany(e.target.value)}>{sc.companies.map((x) => <option key={x.id} value={x.id}>{nm(x, locale)}</option>)}</SelectInput></label>}
            {c && <MarketingOverview company={c} campaigns={(list.data?.data ?? []).map((x) => ({ id: x.id, name: x.name, campaign_no: x.campaign_no }))} />}
            {a && (
                <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="mk-kpis">
                    <Kpi label={t('crm.mk.k.campaigns')} value={a.campaigns} testId="mk-campaigns" /><Kpi label={t('crm.mk.k.active')} value={a.active} testId="mk-active" />
                    <Kpi label={t('crm.mk.k.budget')} value={bdt(a.budget)} testId="mk-budget" /><Kpi label={t('crm.mk.k.spent')} value={bdt(a.spent)} testId="mk-spent" />
                    <Kpi label={t('crm.mk.k.pending')} value={bdt(a.pending)} testId="mk-pending" /><Kpi label={t('crm.mk.k.leads')} value={a.leads} testId="mk-leads" />
                    <Kpi label={t('crm.mk.k.enrolled')} value={a.enrolled} testId="mk-enrolled" /><Kpi label={t('crm.mk.k.cpl')} value={cpl} note={cplNote || t('crm.mk.cplHint')} testId="mk-cpl" />
                </div>)}
            <div className="mb-3 flex flex-wrap gap-2">
                <TextInput aria-label={t('crm.mk.search')} placeholder={t('crm.mk.search')} value={q} onChange={(e) => setQ(e.target.value)} />
                <SelectInput aria-label={t('crm.mk.col.status')} value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('crm.mk.allStatus')}</option>{['draft', 'active', 'paused', 'completed', 'cancelled'].map((s) => <option key={s} value={s}>{t(`crm.mk.st.${s}` as MessageKey)}</option>)}</SelectInput>
            </div>
            <Card flush><DataTable caption={t('crm.mk.title')} loading={list.loading && !list.data} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('crm.none'), icon: 'layers' }}
                columns={[
                    { key: 'no', header: t('crm.mk.col.no'), render: (r) => <Link className="text-link hover:underline" to={`/education/marketing/${r.id}`}>{r.campaign_no}</Link> },
                    { key: 'n', header: t('crm.mk.col.name'), render: (r) => <span className="font-medium">{r.name}</span> },
                    { key: 's', header: t('crm.mk.col.status'), render: (r) => <CampBadge s={r.status} /> },
                    { key: 'd', header: t('crm.mk.col.dates'), render: (r) => `${r.starts_on}${r.ends_on ? ' → ' + r.ends_on : ''}` },
                    { key: 'b', header: t('crm.mk.col.budget'), className: 'text-right', render: (r) => bdt(r.budget) },
                    { key: 'sp', header: t('crm.mk.col.spent'), className: 'text-right', render: (r) => <span className={r.over_budget ? 'text-danger-fg' : ''}>{bdt(r.spent)}</span> },
                    { key: 'l', header: t('crm.mk.col.leads'), className: 'text-right', render: (r) => r.leads },
                    { key: 'c', header: t('crm.mk.col.cpl'), className: 'text-right', render: (r) => (r.cost_per_lead ? bdt(r.cost_per_lead) : '—') },
                ]} /></Card>
            {c && dlg && <CampaignForm company={c} onClose={() => setDlg(false)} onDone={(id) => { setDlg(false); nav(`/education/marketing/${id}`); }} />}
        </>
    );
}

/** /education/marketing/:id: one campaign with money, leads and expenses. */
export function CampaignPage() {
    const { id = '' } = useParams();
    const { t, toast } = useApp();
    const sc = useCrmScope();
    const d = useFetch<{ data: Camp }>(`/crm/campaigns/${id}`, []);
    const [dlg, setDlg] = useState<'edit' | 'exp' | null>(null); const [busy, setBusy] = useState(false);
    if (d.error && !d.data) return <ErrorState onRetry={d.reload} title={d.error.status === 404 ? t('crm.none') : t('crm.loadError')} />;
    const c = d.data?.data;
    if (!c) return <Card><p className="text-sm text-muted">{t('common.loading')}</p></Card>;
    const company = sc.companies.find((x) => x.id === c.company_id) ?? sc.company;
    const can = company?.can.campaigns;
    const move = async (to: string) => {
        if (to === 'cancelled' && !window.confirm(t('crm.mk.confirmCancel'))) return;
        setBusy(true);
        try { await api('POST', `/crm/campaigns/${c.id}/status`, { status: to }); toast('success', t('crm.saved')); d.reload(); } catch (e) { toast('error', apiFail(e, t('crm.failed'))); } finally { setBusy(false); }
    };
    const [cpl, cplNote] = cplView(c.cost_per_lead, c.cost_per_lead_note, t).split('|');
    const closed = c.status === 'completed' || c.status === 'cancelled';
    return (
        <>
            <p className="mb-2 text-sm"><Link className="text-link hover:underline" to="/education/marketing">‹ {t('crm.mk.back')}</Link></p>
            <PageHeader title={`${c.name} · ${c.campaign_no}`} description={[c.platform, c.branch?.name, `${c.starts_on}${c.ends_on ? ' → ' + c.ends_on : ''}`].filter(Boolean).join(' · ')} actions={can ? (
                <span className="flex flex-wrap gap-2" data-testid="camp-actions">
                    {!closed && <Button variant="secondary" onClick={() => setDlg('edit')} data-testid="camp-edit">{t('crm.act.edit')}</Button>}
                    {NEXT[c.status].map((s) => <Button key={s} variant="secondary" loading={busy} onClick={() => void move(s)} data-testid={`camp-${s}`}>{t(`crm.mk.act.${s}` as MessageKey)}</Button>)}
                </span>) : undefined} />
            <div className="mb-3 flex flex-wrap items-center gap-2"><CampBadge s={c.status} />{c.objective && <span className="text-sm text-muted">{c.objective}</span>}</div>
            {c.over_budget && <p role="alert" className="mb-3 text-sm text-danger-fg" data-testid="camp-over">{t('crm.mk.overBudget')}</p>}
            <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="camp-kpis">
                <Kpi label={t('crm.mk.k.budget')} value={bdt(c.budget)} testId="c-budget" /><Kpi label={t('crm.mk.k.spent')} value={bdt(c.spent)} testId="c-spent" />
                <Kpi label={t('crm.mk.k.pending')} value={bdt(c.pending)} testId="c-pending" /><Kpi label={t('crm.mk.remaining')} value={bdt(c.remaining)} testId="c-remaining" />
                <Kpi label={t('crm.mk.k.leads')} value={c.leads} testId="c-leads" /><Kpi label={t('crm.mk.k.enrolled')} value={c.enrolled} testId="c-enrolled" />
                <Kpi label={t('crm.mk.k.cpl')} value={cpl} note={cplNote || t('crm.mk.cplHint')} testId="c-cpl" />
            </div>
            <Card flush>
                <div className="flex items-center justify-between p-3"><h2 className="text-sm font-semibold">{t('crm.mk.exp.title')}</h2>
                    {can && !closed && <Button onClick={() => setDlg('exp')} data-testid="exp-add">{t('crm.mk.exp.add')}</Button>}</div>
                <DataTable caption={t('crm.mk.exp.title')} loading={false} rows={c.expenses ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('crm.mk.exp.none'), icon: 'layers' }}
                    columns={[
                        { key: 'd', header: t('crm.mk.exp.date'), render: (r) => r.date },
                        { key: 'n', header: t('crm.mk.exp.ref'), render: (r) => r.txn_no ?? '—' },
                        { key: 'a', header: t('crm.mk.exp.amount'), className: 'text-right', render: (r) => bdt(r.amount) },
                        { key: 's', header: t('crm.mk.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : r.status === 'pending_approval' ? 'warning' : 'neutral'}>{t(`crm.mk.es.${r.status}` as MessageKey)}</StatusBadge> },
                        { key: 'p', header: t('crm.mk.exp.party'), render: (r) => r.party ?? '—' },
                        { key: 'x', header: t('crm.mk.exp.desc'), render: (r) => r.description ?? '—' },
                    ]} />
            </Card>
            {company && dlg === 'edit' && <CampaignForm company={company} camp={c} onClose={() => setDlg(null)} onDone={() => { setDlg(null); d.reload(); }} />}
            {company && dlg === 'exp' && <ExpenseForm company={company} camp={c} onClose={() => setDlg(null)} onDone={() => { setDlg(null); d.reload(); }} />}
        </>
    );
}
