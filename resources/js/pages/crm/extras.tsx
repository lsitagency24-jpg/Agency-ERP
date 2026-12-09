import { DataTable } from '@/components/DataTable';
import { Button, Card, Field, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api, basePath } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Dialog } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, TextDialog, useFmt, type CrmCompany } from './kit';

const KEYS = ['leads', 'source_summary', 'branch_summary', 'course_interest', 'priority_status', 'followup_performance', 'staff_activity', 'lost_reasons', 'unassigned', 'campaign_performance', 'daily_leads'];
type Report = { data: { key: string; columns: string[]; rows: (string | number | null)[][]; truncated?: boolean } };

/** Reports tab: pick a report and dates, see it, print it or download it as CSV (the server makes formula-like text safe). */
export function ReportsTab({ company }: { company: CrmCompany }) {
    const { t, toast } = useApp();
    const [key, setKey] = useState('source_summary'); const [from, setFrom] = useState(''); const [to, setTo] = useState('');
    const qs = new URLSearchParams({ company: company.id, ...(from ? { from } : {}), ...(to ? { to } : {}) }).toString();
    const r = useFetch<Report>(`/crm/reports/${key}?${qs}`, [key, qs]);
    const label = (c: string, v: string | number | null) => (v !== null && (c === 'status' || c === 'priority') ? t((c === 'status' ? `crm.s.${v}` : `crm.pr.${v}`) as MessageKey) : v ?? '—');
    const download = async () => {
        try {
            const res = await fetch(`${basePath()}/api/v1/crm/reports/${key}?${qs}&format=csv`, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!res.ok) throw new Error(String(res.status));
            const url = URL.createObjectURL(await res.blob());
            const a = document.createElement('a'); a.href = url; a.download = `crm-${key}.csv`; document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(url);
        } catch { toast('error', t('crm.failed')); }
    };
    const d = r.data?.data;
    return (
        <div data-testid="crm-reports">
            <div className="mb-3 flex flex-wrap items-end gap-3">
                <Field label={t('crm.rep.pick')} id="rp-k"><SelectInput id="rp-k" value={key} onChange={(e) => setKey(e.target.value)} data-testid="rep-key">{KEYS.map((k) => <option key={k} value={k}>{t(`crm.rep.${k}` as MessageKey)}</option>)}</SelectInput></Field>
                <Field label={t('crm.rep.from')} id="rp-f"><TextInput id="rp-f" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
                <Field label={t('crm.rep.to')} id="rp-t"><TextInput id="rp-t" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
                {company.can.export && <Button variant="secondary" onClick={() => void download()} data-testid="rep-csv">{t('crm.rep.csv')}</Button>}
                <Button variant="secondary" onClick={() => window.print()}>{t('crm.rep.print')}</Button>
            </div>
            {company.can.export && <p className="mb-2 text-xs text-muted">{t('crm.rep.csvNote')}</p>}
            {d?.truncated && <p className="mb-2 text-xs text-muted">{t('crm.rep.trunc')}</p>}
            <Card flush><DataTable caption={t(`crm.rep.${key}` as MessageKey)} loading={r.loading && !r.data} rows={(d?.rows ?? []).map((row, i) => ({ id: String(i), row }))} rowKey={(x) => x.id} pageSize={50} empty={{ title: t('crm.rep.empty'), icon: 'layers' }}
                columns={(d?.columns ?? []).map((c, idx) => ({ key: c, header: t(`crm.rc.${c}` as MessageKey), render: (x: { row: (string | number | null)[] }) => label(c, x.row[idx]) }))} /></Card>
        </div>
    );
}

type Note = { id: string; type: string; meta: { lead?: string; lead_no?: string; name?: string }; read: boolean; at: string };

/** Bell + dialog: due and overdue follow-ups, assignments, returned reviews. Opening it also computes what is due now. */
export function NotificationsButton() {
    const { t } = useApp();
    const [open, setOpen] = useState(false);
    const f = useFmt();
    const n = useFetch<{ data: { items: Note[]; unread: number } }>('/crm/notifications', []);
    const unread = n.data?.data.unread ?? 0;
    const text = (x: Note) => t(`crm.nt.${x.type}` as MessageKey).replace('{name}', x.meta.name ?? '').replace('{lead_no}', x.meta.lead_no ?? '');
    return (
        <>
            <Button variant="secondary" onClick={() => { n.reload(); setOpen(true); }} data-testid="crm-bell">{t('crm.nt.bell')}{unread > 0 && <StatusBadge tone="danger"><span data-testid="crm-unread">{unread}</span></StatusBadge>}</Button>
            {open && (
                <Dialog open title={t('crm.nt.title')} onClose={() => setOpen(false)}>
                    {(n.data?.data.items ?? []).length === 0 ? <p className="text-sm text-muted">{t('crm.nt.none')}</p> : (
                        <ul className="max-h-[60vh] space-y-2 overflow-y-auto text-sm" data-testid="crm-notes">{n.data!.data.items.map((x) => (
                            <li key={x.id} className={`rounded-lg border border-border p-2 ${x.read ? 'text-muted' : 'font-medium'}`}>
                                {x.meta.lead ? <Link className="text-link hover:underline" to={`/education/crm/leads/${x.meta.lead}`} onClick={() => setOpen(false)}>{text(x)}</Link> : text(x)}
                                <span className="block text-xs text-muted">{f.dt(x.at)}</span></li>))}</ul>)}
                    <div className="mt-3 flex justify-end gap-2"><Button variant="secondary" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
                        {unread > 0 && <Button onClick={async () => { await api('POST', '/crm/notifications/read', { all: true }); n.reload(); }} data-testid="crm-readall">{t('crm.nt.markAll')}</Button>}</div>
                </Dialog>)}
        </>
    );
}

type Rev = { at: string; from: string; to: string; note: string | null; by: string | null };

/** Optional manager review of one lead: staff submit, managers review, approve or return with a reason. */
export function ReviewPanel({ leadId, status, canEdit, canReview, history, onChanged }: { leadId: string; status: string; canEdit: boolean; canReview: boolean; history: Rev[]; onChanged: () => void }) {
    const { t, toast } = useApp();
    const f = useFmt();
    const [ret, setRet] = useState(false); const [busy, setBusy] = useState(false);
    const go = async (decision: string, note?: string) => {
        setBusy(true);
        try { await api('POST', `/crm/leads/${leadId}/review`, { decision, note: note ?? null }); toast('success', t('crm.saved')); onChanged(); } catch (e) { toast('error', apiFail(e, t('crm.failed'))); throw e; } finally { setBusy(false); }
    };
    const tone = status === 'approved' || status === 'reviewed' ? 'success' : status === 'returned' ? 'danger' : status === 'submitted' ? 'warning' : 'neutral';
    return (
        <div data-testid="lead-review"><Card>
            <h3 className="mb-2 text-sm font-semibold">{t('crm.rv.title')}</h3>
            <p className="mb-3 text-sm">{t('crm.rv.status')}: <StatusBadge tone={tone}>{t(`crm.rv.${status}` as MessageKey)}</StatusBadge></p>
            <div className="mb-3 flex flex-wrap gap-2">
                {canEdit && (status === 'none' || status === 'returned') && <Button variant="secondary" loading={busy} onClick={() => void go('submitted').catch(() => {})} data-testid="rv-submit">{t('crm.rv.submit')}</Button>}
                {canReview && status === 'submitted' && <>
                    <Button variant="secondary" loading={busy} onClick={() => void go('reviewed').catch(() => {})}>{t('crm.rv.markReviewed')}</Button>
                    <Button loading={busy} onClick={() => void go('approved').catch(() => {})} data-testid="rv-approve">{t('crm.rv.approve')}</Button>
                    <Button variant="secondary" onClick={() => setRet(true)} data-testid="rv-return">{t('crm.rv.return')}</Button></>}
            </div>
            <h4 className="mb-1 text-xs font-semibold text-muted">{t('crm.rv.history')}</h4>
            {history.length === 0 ? <p className="text-sm text-muted">{t('crm.rv.empty')}</p> : (
                <ul className="space-y-1 text-sm" data-testid="rv-history">{history.map((h, i) => <li key={i}>{f.dt(h.at)} · {t(`crm.rv.${h.from}` as MessageKey)} → <b>{t(`crm.rv.${h.to}` as MessageKey)}</b> <span className="text-muted">{h.by ? `(${h.by})` : ''}</span>{h.note && <span className="block text-muted">{h.note}</span>}</li>)}</ul>)}
            {ret && <TextDialog title={t('crm.rv.return')} label={t('crm.rv.note')} onClose={() => setRet(false)} onSubmit={async (text) => { await go('returned', text); setRet(false); }} />}
        </Card></div>
    );
}
