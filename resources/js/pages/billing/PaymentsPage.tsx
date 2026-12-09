import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, LinkButton, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog, Taka } from '../accounts/shared';
import { apiFail, nm, type BillOpts, type Page, type Rcpt } from './kit';
import { ReceiveDialog } from './ReceiveDialog';

type Open = { data: { invoices: { id: string; number: string; outstanding: string }[] } };

export default function PaymentsPage() {
    const { t, locale, toast } = useApp();
    const [adv, setAdv] = useState(false); const [page, setPage] = useState(1);
    const qs = new URLSearchParams({ page: String(page), ...(adv ? { advance: '1' } : {}) }).toString();
    const list = useFetch<Page<Rcpt>>(`/finance/payments?${qs}`, []);
    const bopt = useFetch<BillOpts>('/finance/billing/options', []);
    const canReceive = (bopt.data?.data.companies ?? []).some((c) => c.can_receive);
    const [recv, setRecv] = useState(false);
    const [detail, setDetail] = useState<string | null>(null);
    const det = useFetch<{ data: Rcpt }>(detail ? `/finance/payments/${detail}` : null, [detail]);
    const d = det.data?.data;
    const open = useFetch<Open>(d && d.party && Number(d.advance_available) > 0 ? `/finance/receivables?party=${d.party.id}` : null, [d?.id, d?.advance_available]);
    const [apply, setApply] = useState({ invoice: '', amount: '' }); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const reload = () => { list.reload(); det.reload(); open.reload(); };
    const doApply = async () => {
        if (!d) return; setBusy(true); setErr('');
        try { await api('POST', `/finance/payments/${d.id}/apply-advance`, { invoice: apply.invoice, amount: apply.amount.trim() }); toast('success', t('bil.saved')); setApply({ invoice: '', amount: '' }); reload(); } catch (e) { setErr(apiFail(e, t('bil.failed'))); } finally { setBusy(false); }
    };
    const rows = list.data?.data ?? [];
    return (
        <>
            <PageHeader title={t('bil.pay.title')} description={t('bil.pay.sub')} actions={canReceive ? <Button onClick={() => setRecv(true)} data-testid="receive-payment">{t('bil.pay.new')}</Button> : undefined} />
            <div className="ov-bar mb-4"><div className="ov-bar-row"><label className="ov-field ov-inline"><input type="checkbox" checked={adv} onChange={(e) => { setPage(1); setAdv(e.target.checked); }} /> {t('bil.pay.advancesOnly')}</label></div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('bil.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('bil.pay.title')} loading={list.loading && !list.data} rows={rows} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('bil.none'), icon: 'briefcase' }}
                    columns={[
                        { key: 'n', header: t('bil.pay.number'), render: (r) => <button type="button" className="font-medium text-link hover:underline" onClick={() => { setErr(''); setDetail(r.id); }}>{r.number}</button> },
                        { key: 'c', header: t('bil.col.customer'), render: (r) => <span>{r.party ? nm(r.party, locale) : '—'}<span className="block text-xs text-muted">{nm(r.company, locale)}</span></span> },
                        { key: 'd', header: t('bil.col.date'), render: (r) => r.received_on },
                        { key: 'm', header: t('bil.col.method'), render: (r) => (r.payment_method ? t(`fin.method.${r.payment_method}` as MessageKey) : '—') },
                        { key: 'a', header: t('bil.col.account'), render: (r) => (r.account ? nm(r.account, locale) : '—') },
                        { key: 't', header: t('bil.col.amount'), className: 'text-right', render: (r) => <Taka v={r.amount} /> },
                        { key: 'v', header: t('bil.col.advance'), className: 'text-right', render: (r) => <Taka v={r.advance_available} /> },
                    ]} />
            </Card>
            {list.data && list.data.meta.last_page > 1 && <div className="mt-3 flex items-center justify-end gap-2 text-sm"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span>{page} / {list.data.meta.last_page}</span><Button variant="secondary" disabled={page >= list.data.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></div>}
            {recv && <ReceiveDialog open onClose={() => setRecv(false)} onDone={reload} />}
            <Dialog open={!!detail} title={d?.number ?? t('bil.pay.title')} onClose={() => setDetail(null)}>
                {det.loading && !d && <p role="status" className="text-sm text-muted">{t('common.loading')}</p>}
                {det.error && <ErrorState onRetry={det.reload} title={t('bil.loadError')} />}
                {d && (
                    <div className="space-y-3 text-sm" data-testid="payment-detail">
                        <p>{d.party && nm(d.party, locale)} · {d.received_on} · <Taka v={d.amount} /></p>
                        <div><p className="font-medium">{t('bil.pay.allocations')}</p>
                            <ul>{(d.allocations ?? []).map((a, i) => <li key={i} className="flex justify-between"><span>{a.invoice}{a.kind === 'advance' ? ` · ${t('bil.pay.advanceKind')}` : ''}</span><Taka v={a.amount} /></li>)}
                                {Number(d.advance) > 0 && <li className="flex justify-between"><span>{t('bil.col.advance')}</span><Taka v={d.advance} /></li>}</ul></div>
                        {Number(d.advance_available) > 0 && (
                            <div className="space-y-2 rounded-md border border-border p-2" data-testid="apply-advance">
                                <p className="font-medium">{t('bil.pay.advanceLeft')}: <Taka v={d.advance_available} /></p>
                                <Field label={t('bil.pay.applyTo')} id="a-inv"><SelectInput id="a-inv" value={apply.invoice} onChange={(e) => setApply({ ...apply, invoice: e.target.value })}><option value="">—</option>{(open.data?.data.invoices ?? []).map((i) => <option key={i.id} value={i.id}>{i.number} · ৳{i.outstanding}</option>)}</SelectInput></Field>
                                <Field label={t('bil.pay.applyAmount')} id="a-amt"><TextInput id="a-amt" inputMode="decimal" value={apply.amount} onChange={(e) => setApply({ ...apply, amount: e.target.value })} /></Field>
                                <Button disabled={!apply.invoice || !apply.amount} loading={busy} onClick={doApply}>{t('bil.pay.applyAdvance')}</Button>
                            </div>)}
                        {err && <p role="alert" className="text-danger-fg">{err}</p>}
                        <div className="flex justify-end"><LinkButton variant="secondary" to={`/finance/payments/${d.id}/receipt`}>{t('bil.inv.print')}</LinkButton></div>
                    </div>
                )}
            </Dialog>
        </>
    );
}
