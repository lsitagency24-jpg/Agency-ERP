import { DataTable } from '@/components/DataTable';
import { Button, Card, Field, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog } from '../accounts/shared';
import { apiFail, dhakaNow, type CrmCompany } from './kit';
import { Kpi, Section } from './tabs';

type Win = { ad_cost: string; messages: number; leads: number; visitors: number; campaign_leads: number; cost_per_lead: string | null; cost_per_message: string | null; sms_cost: string };
type Mk = { data: { today: Win; month: Win; total: Win; year: number; series: { month: number; ad_cost: string; messages: number; leads: number; visitors: number }[] } };
type Msg = { id: string; sent_on: string; messages: number; note: string | null; campaign: { id: string; name: string; campaign_no: string } | null };

const bdt = (v: string) => `৳${Number(v).toLocaleString('en-US', { maximumFractionDigits: 2 })}`;
const MONTHS = ['J', 'F', 'M', 'A', 'M', 'J', 'J', 'A', 'S', 'O', 'N', 'D'];

/** Simple grouped bars (one value scale per chart; nothing is rescaled between series). */
function Bars({ title, rows, series, testId }: { title: string; rows: Record<string, number>[]; series: { key: string; label: string; color: string }[]; testId: string }) {
    const max = Math.max(1, ...rows.flatMap((r) => series.map((s) => r[s.key] ?? 0)));
    const SLOT = 30, H = 90, bw = (SLOT - 6) / series.length;
    return (
        <div className="rounded-xl border border-border bg-surface p-3" data-testid={testId}>
            <p className="mb-1 text-xs font-medium">{title}</p>
            <svg viewBox={`0 0 ${12 * SLOT} ${H + 14}`} className="h-36 w-full" preserveAspectRatio="none" role="img" aria-label={title}>
                <line x1="0" x2={12 * SLOT} y1={H} y2={H} stroke="currentColor" opacity="0.15" />
                {rows.map((r, i) => series.map((s, j) => {
                    const v = r[s.key] ?? 0;
                    const h = v > 0 ? Math.max(2, Math.round((v / max) * H)) : 0;
                    return <rect key={`${i}-${s.key}`} x={i * SLOT + 3 + j * bw} y={H - h} width={bw - 1} height={h} rx={1.5} fill={s.color}><title>{`${MONTHS[i]}: ${s.label} ${v}`}</title></rect>;
                }))}
                {MONTHS.map((m, i) => <text key={i} x={i * SLOT + SLOT / 2} y={H + 11} fontSize="8" textAnchor="middle" fill="currentColor" opacity="0.6">{m}</text>)}
            </svg>
            <p className="mt-1 flex flex-wrap gap-3 text-[11px] text-muted">{series.map((s) => <span key={s.key}><span className="mr-1 inline-block h-2 w-2 rounded-sm" style={{ background: s.color }} />{s.label}</span>)}</p>
        </div>
    );
}

function MsgForm({ company, campaigns, onClose, onDone }: { company: CrmCompany; campaigns: { id: string; name: string; campaign_no: string }[]; onClose: () => void; onDone: () => void }) {
    const { t, toast } = useApp();
    const [v, setV] = useState({ sent_on: dhakaNow().slice(0, 10), messages: '', campaign: '', note: '' });
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    return (
        <Dialog open title={t('crm.mo.add')} onClose={onClose}>
            <form className="space-y-3" onSubmit={async (e) => {
                e.preventDefault(); setBusy(true); setErr('');
                try { await api('POST', '/crm/campaigns/messages', { company: company.id, sent_on: v.sent_on, messages: v.messages, campaign: v.campaign || null, note: v.note || null }); toast('success', t('crm.saved')); onDone(); } catch (x) { setErr(apiFail(x, t('crm.failed'))); } finally { setBusy(false); }
            }}>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.mo.date')} id="mo-d"><TextInput id="mo-d" type="date" required value={v.sent_on} max={dhakaNow().slice(0, 10)} onChange={(e) => setV({ ...v, sent_on: e.target.value })} /></Field>
                    <Field label={t('crm.mo.count')} id="mo-n"><TextInput id="mo-n" required inputMode="numeric" value={v.messages} onChange={(e) => setV({ ...v, messages: e.target.value.replace(/\D/g, '') })} data-testid="mo-count" /></Field>
                </div>
                <Field label={t('crm.mo.campaign')} id="mo-c"><SelectInput id="mo-c" value={v.campaign} onChange={(e) => setV({ ...v, campaign: e.target.value })}><option value="">—</option>{campaigns.map((c) => <option key={c.id} value={c.id}>{c.campaign_no} · {c.name}</option>)}</SelectInput></Field>
                <Field label={t('crm.mo.note')} id="mo-t"><TextInput id="mo-t" value={v.note} onChange={(e) => setV({ ...v, note: e.target.value })} /></Field>
                <p className="text-xs text-muted">{t('crm.mo.hint')}</p>
                {err && <p className="text-sm text-danger-fg" role="alert">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="mo-save">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}

/** Marketing dashboard block on /education/marketing: today, this month, all time, yearly charts and SMS records. */
export function MarketingOverview({ company, campaigns }: { company: CrmCompany; campaigns: { id: string; name: string; campaign_no: string }[] }) {
    const { t, toast } = useApp();
    const mk = useFetch<Mk>(`/crm/campaigns/marketing?company=${company.id}`, [company.id]);
    const ms = useFetch<{ data: Msg[] }>(`/crm/campaigns/messages?company=${company.id}`, [company.id]);
    const [dlg, setDlg] = useState(false);
    const d = mk.data?.data;
    if (!d) return null;
    const none = (v: string | null) => (v ? bdt(v) : '—');
    const reload = () => { mk.reload(); ms.reload(); };
    const remove = async (m: Msg) => {
        if (!window.confirm(t('crm.mo.confirmRemove'))) return;
        try { await api('DELETE', `/crm/campaigns/messages/${m.id}`); toast('success', t('crm.saved')); reload(); } catch (e) { toast('error', apiFail(e, t('crm.failed'))); }
    };
    const rows = d.series.map((s) => ({ ad_cost: Number(s.ad_cost), messages: s.messages, leads: s.leads, visitors: s.visitors }));
    return (
        <div className="mb-5 space-y-3" data-testid="mk-overview">
            <Section title={t('crm.mo.today')}>
                <div className="kpi-grid">
                    <Kpi tone="success" label={t('crm.mo.todayCost')} value={bdt(d.today.ad_cost)} testId="mo-today-cost" />
                    <Kpi tone="info" label={t('crm.mo.todaySms')} value={d.today.messages} testId="mo-today-sms" />
                    <Kpi tone="warning" label={t('crm.mo.cpm')} value={none(d.total.cost_per_message)} testId="mo-cpm" />
                    <Kpi tone="danger" label={t('crm.mo.todayLead')} value={d.today.leads} testId="mo-today-lead" />
                    <Kpi tone="primary" label={t('crm.mo.cpl')} value={none(d.total.cost_per_lead)} testId="mo-cpl" />
                    <Kpi tone="info" label={t('crm.mo.todayVisitor')} value={d.today.visitors} testId="mo-today-visitor" />
                    <Kpi tone="success" label={t('crm.mo.monthVisitor')} value={d.month.visitors} testId="mo-month-visitor" />
                </div>
                <p className="mt-1 text-[11px] text-muted">{t('crm.mo.costNote')}</p>
            </Section>
            <Section title={t('crm.mo.overview')}>
                <div className="kpi-grid">
                    <Kpi tone="success" label={t('crm.mo.mCost')} value={bdt(d.month.ad_cost)} testId="mo-m-cost" />
                    <Kpi tone="info" label={t('crm.mo.mSms')} value={d.month.messages} testId="mo-m-sms" />
                    <Kpi tone="danger" label={t('crm.mo.mLead')} value={d.month.leads} testId="mo-m-lead" />
                    <Kpi tone="warning" label={t('crm.mo.mVisitor')} value={d.month.visitors} testId="mo-m-visitor" />
                    <Kpi tone="success" label={t('crm.mo.tCost')} value={bdt(d.total.ad_cost)} testId="mo-t-cost" />
                    <Kpi tone="info" label={t('crm.mo.tSms')} value={d.total.messages} testId="mo-t-sms" />
                    <Kpi tone="danger" label={t('crm.mo.tLead')} value={d.total.leads} testId="mo-t-lead" />
                    <Kpi tone="warning" label={t('crm.mo.tVisitor')} value={d.total.visitors} testId="mo-t-visitor" />
                </div>
            </Section>
            <Section title={`${t('crm.mo.chart')} ${d.year}`}>
                <div className="grid gap-3 md:grid-cols-2">
                    <Bars testId="mo-chart-cost" title={t('crm.mo.chartCost')} rows={rows} series={[{ key: 'ad_cost', label: t('crm.mo.adCost'), color: 'var(--success)' }]} />
                    <Bars testId="mo-chart-growth" title={t('crm.mo.chartGrowth')} rows={rows} series={[{ key: 'leads', label: t('crm.mo.leads'), color: 'var(--danger)' }, { key: 'visitors', label: t('crm.mo.visitors'), color: 'var(--info)' }, { key: 'messages', label: t('crm.mo.sms'), color: 'var(--warning)' }]} />
                </div>
            </Section>
            <Section title={t('crm.mo.records')} testId="mo-records">
                {company.can.campaigns && <div className="mb-2"><Button variant="secondary" onClick={() => setDlg(true)} data-testid="mo-add">{t('crm.mo.add')}</Button></div>}
                <Card flush>
                    <DataTable caption={t('crm.mo.records')} loading={ms.loading && !ms.data} rows={ms.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('crm.mo.none'), icon: 'layers' }}
                        columns={[
                            { key: 'd', header: t('crm.mo.date'), render: (r) => r.sent_on },
                            { key: 'n', header: t('crm.mo.count'), className: 'text-right', render: (r) => r.messages.toLocaleString('en-US') },
                            { key: 'c', header: t('crm.mo.campaign'), render: (r) => (r.campaign ? `${r.campaign.campaign_no} · ${r.campaign.name}` : '—') },
                            { key: 't', header: t('crm.mo.note'), render: (r) => r.note ?? '—' },
                            { key: 'x', header: '', render: (r) => (company.can.campaigns ? <button type="button" className="text-link text-sm hover:underline" onClick={() => void remove(r)}>{t('crm.mo.remove')}</button> : null) },
                        ]} />
                </Card>
            </Section>
            {dlg && <MsgForm company={company} campaigns={campaigns} onClose={() => setDlg(false)} onDone={() => { setDlg(false); reload(); }} />}
        </div>
    );
}

