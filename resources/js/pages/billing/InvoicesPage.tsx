import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, LinkButton, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { todayDhaka } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Dialog, Taka } from '../accounts/shared';
import type { FOptions } from '../finance/kit';
import { apiFail, nm, PayPill, previewTotals, type BillOpts, type Inv, type Page, type Party } from './kit';
import { ReceiveDialog } from './ReceiveDialog';

type Line = { description: string; qty: string; unit: string; disc: string };
const blankLine: Line = { description: '', qty: '1', unit: '', disc: '' };
type Draft = { id: string | null; party: string; invoice_date: string; due_date: string; reference: string; category_id: string; notes: string; terms: string; discount: string; lines: Line[]; key: string };

export default function InvoicesPage() {
    const { t, locale, toast } = useApp();
    const [f, setF] = useState({ status: '', payment_status: '', q: '' }); const [page, setPage] = useState(1);
    const qs = new URLSearchParams({ page: String(page), ...Object.fromEntries(Object.entries(f).filter(([, v]) => v)) }).toString();
    const list = useFetch<Page<Inv>>(`/finance/invoices?${qs}`, []);
    const bopt = useFetch<BillOpts>('/finance/billing/options', []);
    const fopt = useFetch<{ data: FOptions }>('/finance/options', []);
    const parties = useFetch<Page<Party>>('/finance/parties?per_page=100', []);
    const canInvoice = (bopt.data?.data.companies ?? []).filter((c) => c.can_invoice).map((c) => c.id);
    const usable = (parties.data?.data ?? []).filter((p) => canInvoice.includes(p.company.id));
    const [draft, setDraft] = useState<Draft | null>(null);
    const [detail, setDetail] = useState<string | null>(null);
    const det = useFetch<{ data: Inv }>(detail ? `/finance/invoices/${detail}` : null, [detail]);
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const [issueFor, setIssueFor] = useState<Inv | null>(null);
    const [cancel, setCancel] = useState<{ inv: Inv; reason: string } | null>(null);
    const [recv, setRecv] = useState<Inv | null>(null);
    const reload = () => { list.reload(); det.reload(); parties.reload(); };
    const set = (p: Partial<typeof f>) => { setPage(1); setF((x) => ({ ...x, ...p })); };

    const newDraft = (): Draft => ({ id: null, party: '', invoice_date: todayDhaka(), due_date: '', reference: '', category_id: '', notes: '', terms: '', discount: '', lines: [{ ...blankLine }], key: `inv-${Date.now()}-${Math.random().toString(36).slice(2, 10)}` });
    const editDraft = (i: Inv) => setDraft({ id: i.id, party: i.party?.id ?? '', invoice_date: i.invoice_date, due_date: i.due_date ?? '', reference: i.reference ?? '', category_id: '', notes: i.notes ?? '', terms: i.terms ?? '', discount: i.discount === '0.00' ? '' : i.discount,
        lines: (i.items ?? []).map((x) => ({ description: x.description, qty: x.quantity, unit: x.unit_price, disc: x.discount === '0.00' ? '' : x.discount })), key: '' });
    const party = draft ? usable.find((p) => p.id === draft.party) : undefined;
    const cats = (fopt.data?.data.categories ?? []).filter((c) => c.kind === 'income' && c.status === 'active' && party && c.company === party.company.id);
    const totals = draft ? previewTotals(draft.lines, draft.discount) : null;

    const run = async (fn: () => Promise<unknown>, after?: () => void) => {
        setBusy(true); setErr('');
        try { await fn(); toast('success', t('bil.saved')); after?.(); reload(); } catch (e) { setErr(apiFail(e, t('bil.failed'))); } finally { setBusy(false); }
    };
    const saveDraft = () => draft && party && run(async () => {
        const body = { party: draft.party, invoice_date: draft.invoice_date, due_date: draft.due_date || null, reference: draft.reference || null, category_id: draft.category_id || null, notes: draft.notes || null, terms: draft.terms || null, discount: draft.discount.trim() || null,
            items: draft.lines.map((l) => ({ description: l.description, quantity: l.qty.trim() || '1', unit_price: l.unit.trim(), discount: l.disc.trim() || null })) };
        if (draft.id) await api('PUT', `/finance/invoices/${draft.id}`, body);
        else await api('POST', '/finance/invoices', { ...body, company: party.company.id, branch: party.branch?.id ?? null, idempotency_key: draft.key });
    }, () => setDraft(null));
    const setLine = (i: number, p: Partial<Line>) => setDraft((d) => d && ({ ...d, lines: d.lines.map((l, n) => (n === i ? { ...l, ...p } : l)) }));
    const rows = list.data?.data ?? []; const d = det.data?.data;

    return (
        <>
            <PageHeader title={t('bil.inv.title')} description={t('bil.inv.sub')} actions={canInvoice.length > 0 ? <Button onClick={() => { setErr(''); setDraft(newDraft()); }} data-testid="new-invoice">{t('bil.inv.new')}</Button> : undefined} />
            <div className="ov-bar mb-4" role="search"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('bil.col.status')}<SelectInput value={f.status} onChange={(e) => set({ status: e.target.value })}><option value="">{t('bil.inv.all')}</option>{['draft', 'issued', 'cancelled'].map((s) => <option key={s} value={s}>{t(`bil.st.${s}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('bil.inv.paid')}<SelectInput value={f.payment_status} onChange={(e) => set({ payment_status: e.target.value })}><option value="">{t('bil.inv.allPay')}</option>{['unpaid', 'partial', 'paid', 'overdue'].map((s) => <option key={s} value={s}>{t(`bil.pay.${s}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline flex-1">{t('bil.f.search')}<TextInput value={f.q} onChange={(e) => set({ q: e.target.value })} /></label>
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('bil.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('bil.inv.title')} loading={list.loading && !list.data} rows={rows} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('bil.none'), icon: 'log' }}
                    columns={[
                        { key: 'n', header: t('bil.col.number'), render: (r) => <button type="button" className="font-medium text-link hover:underline" onClick={() => { setErr(''); setDetail(r.id); }}>{r.number ?? t('bil.st.draft')}</button> },
                        { key: 'c', header: t('bil.col.customer'), render: (r) => <span>{r.party ? nm(r.party, locale) : '—'}<span className="block text-xs text-muted">{nm(r.company, locale)}</span></span> },
                        { key: 'd', header: t('bil.col.date'), render: (r) => r.invoice_date },
                        { key: 'u', header: t('bil.col.dueDate'), render: (r) => r.due_date ?? '—' },
                        { key: 't', header: t('bil.col.total'), className: 'text-right', render: (r) => <Taka v={r.total} /> },
                        { key: 'o', header: t('bil.col.outstanding'), className: 'text-right', render: (r) => (r.status === 'issued' ? <Taka v={r.outstanding} /> : '—') },
                        { key: 's', header: t('bil.col.status'), render: (r) => <PayPill i={r} /> },
                    ]} />
            </Card>
            {list.data && list.data.meta.last_page > 1 && <div className="mt-3 flex items-center justify-end gap-2 text-sm"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span>{page} / {list.data.meta.last_page}</span><Button variant="secondary" disabled={page >= list.data.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></div>}

            <Dialog open={!!draft} title={draft?.id ? t('bil.inv.edit') : t('bil.inv.new')} onClose={() => setDraft(null)}>
                {draft && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void saveDraft(); }} data-testid="invoice-form">
                        <Field label={t('bil.inv.customer')} id="i-party"><SelectInput id="i-party" required disabled={!!draft.id} value={draft.party} onChange={(e) => setDraft({ ...draft, party: e.target.value, category_id: '' })}><option value="">—</option>{usable.map((p) => <option key={p.id} value={p.id}>{p.code} · {nm(p, locale)}</option>)}</SelectInput></Field>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('bil.inv.date')} id="i-date"><TextInput id="i-date" type="date" value={draft.invoice_date} onChange={(e) => setDraft({ ...draft, invoice_date: e.target.value })} /></Field>
                            <Field label={t('bil.inv.due')} id="i-due"><TextInput id="i-due" type="date" value={draft.due_date} onChange={(e) => setDraft({ ...draft, due_date: e.target.value })} /></Field>
                            <Field label={t('bil.inv.reference')} id="i-ref"><TextInput id="i-ref" value={draft.reference} onChange={(e) => setDraft({ ...draft, reference: e.target.value })} /></Field>
                            <Field label={t('bil.inv.category')} id="i-cat"><SelectInput id="i-cat" value={draft.category_id} onChange={(e) => setDraft({ ...draft, category_id: e.target.value })}><option value="">—</option>{cats.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                        </div>
                        <fieldset className="space-y-2 rounded-md border border-border p-2"><legend className="px-1 text-sm font-medium">{t('bil.inv.items')}</legend>
                            {draft.lines.map((l, i) => (
                                <div key={i} className="grid grid-cols-[1fr_4rem_6rem_5rem_auto] items-end gap-2" data-testid="line">
                                    <TextInput aria-label={t('bil.inv.desc')} placeholder={t('bil.inv.desc')} value={l.description} onChange={(e) => setLine(i, { description: e.target.value })} />
                                    <TextInput aria-label={t('bil.inv.qty')} placeholder={t('bil.inv.qty')} inputMode="decimal" value={l.qty} onChange={(e) => setLine(i, { qty: e.target.value })} />
                                    <TextInput aria-label={t('bil.inv.unit')} placeholder={t('bil.inv.unit')} inputMode="decimal" value={l.unit} onChange={(e) => setLine(i, { unit: e.target.value })} />
                                    <TextInput aria-label={t('bil.inv.lineDiscount')} placeholder={t('bil.inv.lineDiscount')} inputMode="decimal" value={l.disc} onChange={(e) => setLine(i, { disc: e.target.value })} />
                                    <Button type="button" variant="secondary" disabled={draft.lines.length === 1} onClick={() => setDraft({ ...draft, lines: draft.lines.filter((_, n) => n !== i) })} aria-label={t('bil.inv.removeLine')}>×</Button>
                                    <span className="col-span-5 text-right text-xs text-muted">{t('bil.inv.lineTotal')}: <Taka v={totals?.per[i]} /></span>
                                </div>))}
                            <Button type="button" variant="secondary" onClick={() => setDraft({ ...draft, lines: [...draft.lines, { ...blankLine }] })} data-testid="add-line">{t('bil.inv.addLine')}</Button>
                        </fieldset>
                        <Field label={t('bil.inv.discount')} id="i-disc"><TextInput id="i-disc" inputMode="decimal" value={draft.discount} onChange={(e) => setDraft({ ...draft, discount: e.target.value })} /></Field>
                        <div className="rounded-md bg-surface-2 p-2 text-sm" data-testid="totals">
                            <p>{t('bil.inv.subtotal')}: <Taka v={totals?.subtotal} /></p><p>{t('bil.inv.tax')}: <Taka v="0.00" /> <span className="text-xs text-muted">{t('bil.inv.taxNote')}</span></p>
                            <p className="font-semibold">{t('bil.inv.total')}: <Taka v={totals?.total} /></p>
                        </div>
                        <Field label={t('bil.inv.terms')} id="i-terms"><TextArea id="i-terms" value={draft.terms} onChange={(e) => setDraft({ ...draft, terms: e.target.value })} /></Field>
                        <Field label={t('bil.f.notes')} id="i-notes"><TextArea id="i-notes" value={draft.notes} onChange={(e) => setDraft({ ...draft, notes: e.target.value })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setDraft(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} disabled={!party || !totals?.ok} data-testid="save-draft">{t('bil.inv.saveDraft')}</Button></div>
                    </form>
                )}
            </Dialog>

            <Dialog open={!!detail} title={d?.number ?? t('bil.inv.title')} onClose={() => setDetail(null)}>
                {det.loading && !d && <p role="status" className="text-sm text-muted">{t('common.loading')}</p>}
                {det.error && <ErrorState onRetry={det.reload} title={t('bil.loadError')} />}
                {d && (
                    <div className="space-y-3 text-sm" data-testid="invoice-detail">
                        <p><PayPill i={d} /> {d.party && nm(d.party, locale)} · {nm(d.company, locale)}</p>
                        {d.status === 'draft' && <p className="text-muted">{t('bil.inv.draftNote')}</p>}
                        {d.status === 'cancelled' && <p className="text-danger-fg">{t('bil.inv.cancelledNote')} {d.cancel_reason}</p>}
                        <table className="w-full"><thead><tr className="text-left text-muted"><th>{t('bil.inv.desc')}</th><th className="text-right">{t('bil.inv.qty')}</th><th className="text-right">{t('bil.inv.unit')}</th><th className="text-right">{t('bil.inv.lineTotal')}</th></tr></thead>
                            <tbody>{(d.items ?? []).map((x, i) => <tr key={i}><td>{x.description}</td><td className="text-right">{x.quantity}</td><td className="text-right"><Taka v={x.unit_price} /></td><td className="text-right"><Taka v={x.line_total} /></td></tr>)}</tbody></table>
                        <div className="text-right"><p>{t('bil.inv.subtotal')}: <Taka v={d.subtotal} /></p>{d.discount !== '0.00' && <p>{t('bil.inv.discount')}: <Taka v={d.discount} /></p>}<p className="font-semibold">{t('bil.inv.total')}: <Taka v={d.total} /></p>
                            {d.status === 'issued' && <><p>{t('bil.inv.paid')}: <Taka v={d.paid} /></p><p className="font-semibold" data-testid="detail-outstanding">{t('bil.inv.outstanding')}: <Taka v={d.outstanding} /></p></>}</div>
                        {d.status === 'issued' && (<div><p className="font-medium">{t('bil.inv.payments')}</p>{(d.payments ?? []).length === 0 ? <p className="text-muted">{t('bil.inv.noPayments')}</p> : <ul>{(d.payments ?? []).map((p, i) => <li key={i} className="flex justify-between"><span>{p.receipt_id ? <Link className="text-link hover:underline" to={`/finance/payments/${p.receipt_id}/receipt`}>{p.receipt}</Link> : p.receipt} · {p.date}{p.kind === 'advance' ? ` · ${t('bil.pay.advanceKind')}` : ''}</span><Taka v={p.amount} /></li>)}</ul>}</div>)}
                        {err && <p role="alert" className="text-danger-fg">{err}</p>}
                        <div className="flex flex-wrap justify-end gap-2">
                            {d.status === 'draft' && <><Button variant="secondary" onClick={() => { setDetail(null); editDraft(d); }}>{t('bil.inv.edit')}</Button><Button variant="secondary" onClick={() => setCancel({ inv: d, reason: '' })}>{t('bil.inv.cancel')}</Button><Button onClick={() => setIssueFor(d)} data-testid="issue-invoice">{t('bil.inv.issue')}</Button></>}
                            {d.status === 'issued' && d.outstanding !== '0.00' && (bopt.data?.data.companies ?? []).some((c) => c.id === d.company.id && c.can_receive) && <Button onClick={() => setRecv(d)} data-testid="receive-for-invoice">{t('bil.inv.receive')}</Button>}
                            <LinkButton variant="secondary" to={`/finance/invoices/${d.id}/print`}>{t('bil.inv.print')}</LinkButton>
                        </div>
                    </div>
                )}
            </Dialog>

            <Dialog open={!!issueFor} title={t('bil.inv.issue')} onClose={() => setIssueFor(null)}>
                <p className="mb-3 text-sm">{t('bil.inv.issueConfirm')}</p>
                <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setIssueFor(null)}>{t('common.cancel')}</Button>
                    <Button loading={busy} data-testid="confirm-issue" onClick={() => issueFor && run(() => api('POST', `/finance/invoices/${issueFor.id}/issue`, {}), () => setIssueFor(null))}>{t('bil.inv.issue')}</Button></div>
            </Dialog>
            <Dialog open={!!cancel} title={t('bil.inv.cancel')} onClose={() => setCancel(null)}>
                {cancel && <div className="space-y-3"><Field label={t('bil.inv.cancelReason')} id="c-reason"><TextInput id="c-reason" value={cancel.reason} onChange={(e) => setCancel({ ...cancel, reason: e.target.value })} /></Field>
                    <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setCancel(null)}>{t('common.cancel')}</Button><Button disabled={cancel.reason.trim().length < 5} loading={busy} onClick={() => run(() => api('POST', `/finance/invoices/${cancel.inv.id}/cancel`, { reason: cancel.reason }), () => setCancel(null))}>{t('bil.inv.cancel')}</Button></div></div>}
            </Dialog>
            {recv && <ReceiveDialog open partyId={recv.party?.id} invoiceId={recv.id} onClose={() => setRecv(null)} onDone={reload} />}
        </>
    );
}
