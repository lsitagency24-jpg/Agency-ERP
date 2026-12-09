import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, LinkButton, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api, basePath } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog, RANGES, Taka, today } from '../accounts/shared';
import { EntryForm } from './EntryForm';
import { apiFail, nm, StatusPill, type Detail, type FOptions, type Tx } from './kit';

type List = { data: Tx[]; meta: { page: number; pages: number; total: number } };
type Act = { kind: 'approve' | 'reject' | 'cancel' | 'reverse' | 'correct'; tx: Tx } | null;

/** Income page, expense page and the all-transactions history share this view. */
export default function TransactionsPage({ mode }: { mode: 'income' | 'expense' | 'all' }) {
    const { t, locale, toast, can } = useApp();
    const [f, setF] = useState({ range: 'all_time', company: '', kind: mode === 'all' ? '' : mode, status: '', category: '', account: '', q: '' });
    const [page, setPage] = useState(1);
    const qs = new URLSearchParams({ range: f.range, page: String(page), ...Object.fromEntries(Object.entries(f).filter(([k, v]) => v && k !== 'range')) }).toString();
    const list = useFetch<List>(`/finance/transactions?${qs}`, []);
    const opt = useFetch<{ data: FOptions }>('/finance/options', []);
    const o = opt.data?.data;
    const [form, setForm] = useState<'income' | 'expense' | null>(null);
    const [detail, setDetail] = useState<string | null>(null);
    const det = useFetch<Detail>(detail ? `/finance/transactions/${detail}` : null, [detail]);
    const [act, setAct] = useState<Act>(null);
    const [reason, setReason] = useState('');
    const [pay, setPay] = useState<{ tx: Tx; amount: string; paid_on: string } | null>(null);
    const [correct, setCorrect] = useState<{ tx: Tx; reason: string; go: boolean } | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const canRecord = can('simple.entry.record') && !!o?.companies.some((c) => c.can_record);
    const set = (p: Partial<typeof f>) => { setPage(1); setF((x) => ({ ...x, ...p })); };
    const reload = () => { list.reload(); opt.reload(); det.reload(); };
    const catsFor = (o?.categories ?? []).filter((c) => (!f.company || c.company === f.company) && (!f.kind || c.kind === f.kind) && !c.parent);
    const accsFor = (o?.accounts ?? []).filter((a) => !f.company || a.company.id === f.company);

    const post = async (path: string, body: object, ok: MessageKey = 'fin.done') => {
        setBusy(true); setErr('');
        try { await api('POST', path, body); toast('success', t(ok)); return true; } catch (e) { setErr(apiFail(e, t('fin.f.fail'))); return false; } finally { setBusy(false); }
    };
    const runAct = async () => {
        if (!act) return;
        const body = act.kind === 'approve' ? { note: reason || null } : { reason };
        if (await post(`/finance/transactions/${act.tx.id}/${act.kind}`, body)) { setAct(null); setReason(''); reload(); }
    };
    const submitDraft = async (tx: Tx) => { if (await post(`/finance/transactions/${tx.id}/submit`, {}, 'fin.saved')) reload(); };
    const receive = async () => {
        if (pay && await post(`/finance/transactions/${pay.tx.id}/payments`, { amount: pay.amount.trim(), paid_on: pay.paid_on })) { setPay(null); reload(); }
    };
    const upload = async (file: File | undefined) => {
        if (!file || !detail) return;
        setBusy(true); setErr('');
        try { const fd = new FormData(); fd.append('file', file); await api('POST', `/finance/transactions/${detail}/attachments`, fd); det.reload(); } catch (e) { setErr(apiFail(e, t('fin.f.fail'))); } finally { setBusy(false); }
    };
    const rows = list.data?.data ?? [];
    const title = mode === 'income' ? t('fin.income.title') : mode === 'expense' ? t('fin.expenses.title') : t('fin.tx.title');
    const sub = mode === 'income' ? t('fin.income.sub') : mode === 'expense' ? t('fin.expenses.sub') : t('fin.tx.sub');
    const approver = (tx: Tx) => !!o?.companies.find((c) => c.id === tx.company?.id)?.can_approve;

    return (
        <>
            <PageHeader title={title} description={sub} actions={canRecord ? (<>
                {mode !== 'income' && <Button variant={mode === 'expense' ? 'primary' : 'secondary'} onClick={() => setForm('expense')} data-testid="add-expense">{t('fin.addExpense')}</Button>}
                {mode !== 'expense' && <Button onClick={() => setForm('income')} data-testid="add-income">{t('fin.addIncome')}</Button>}
            </>) : undefined} />
            {o && !canRecord && <p className="mb-3 text-sm text-muted">{t('fin.cantRecord')}</p>}
            <div className="ov-bar mb-4" role="search">
                <div className="ov-bar-row">
                    <label className="ov-field ov-inline">{t('fin.f.sector')}
                        <SelectInput value={f.company} onChange={(e) => set({ company: e.target.value, category: '', account: '' })}>
                            <option value="">{t('sa.allSectors')}</option>
                            {(o?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}
                        </SelectInput>
                    </label>
                    {mode === 'all' && (
                        <label className="ov-field ov-inline">{t('fin.col.type')}
                            <SelectInput value={f.kind} onChange={(e) => set({ kind: e.target.value })}>
                                <option value="">{t('fin.kind.all')}</option><option value="income">{t('fin.kind.income')}</option><option value="expense">{t('fin.kind.expense')}</option>
                            </SelectInput>
                        </label>
                    )}
                    <label className="ov-field ov-inline">{t('sa.period')}
                        <SelectInput value={f.range} onChange={(e) => set({ range: e.target.value })}>{RANGES.map((r) => <option key={r} value={r}>{t(`ov.range.${r}` as MessageKey)}</option>)}</SelectInput>
                    </label>
                    <label className="ov-field ov-inline">{t('fin.col.post')}
                        <SelectInput value={f.status} onChange={(e) => set({ status: e.target.value })}>
                            <option value="">{t('fin.st.all')}</option>
                            {['active', 'draft', 'pending_approval', 'rejected', 'cancelled', 'void'].map((s) => <option key={s} value={s}>{t(`fin.st.${s}` as MessageKey)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline">{t('fin.col.category')}
                        <SelectInput value={f.category} onChange={(e) => set({ category: e.target.value })}>
                            <option value="">—</option>{catsFor.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline">{t('fin.col.account')}
                        <SelectInput value={f.account} onChange={(e) => set({ account: e.target.value })}>
                            <option value="">—</option>{accsFor.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline flex-1">{t('fin.search')}<TextInput value={f.q} onChange={(e) => set({ q: e.target.value })} /></label>
                </div>
            </div>

            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('fin.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={title} loading={list.loading && !list.data} rows={rows} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('fin.none'), icon: 'log' }}
                    columns={[
                        { key: 'n', header: t('fin.col.no'), render: (r) => <button type="button" className="font-medium text-link hover:underline" onClick={() => { setErr(''); setDetail(r.id); }}>{r.txn_no ?? '—'}</button> },
                        { key: 'd', header: t('fin.col.date'), render: (r) => r.entry_date },
                        { key: 's', header: t('fin.col.sector'), render: (r) => <span>{r.company ? nm(r.company, locale) : '—'}{r.branch && <span className="block text-xs text-muted">{nm(r.branch, locale)}</span>}</span> },
                        { key: 'k', header: t('fin.col.type'), render: (r) => <span className={r.kind === 'income' ? 'text-success-fg' : 'text-danger-fg'}>{t(`fin.kind.${r.kind}` as MessageKey)}{r.nature !== 'earned' && r.nature !== 'expense' && <span className="block text-xs text-muted">{t(`fin.nature.${r.nature}` as MessageKey)}</span>}</span> },
                        { key: 'c', header: t('fin.col.category'), render: (r) => <span>{r.category ?? '—'}{(r.party || r.description) && <span className="block text-xs text-muted">{[r.party, r.description].filter(Boolean).join(' · ')}</span>}</span> },
                        { key: 'a', header: t('fin.col.account'), render: (r) => (r.account ? nm(r.account, locale) : '—') },
                        { key: 'm', header: t('fin.col.amount'), className: 'text-right', render: (r) => <Taka v={r.amount} /> },
                        { key: 'p', header: t('fin.col.pay'), render: (r) => <span className="text-xs">{t(`fin.pay.${r.payment_status}` as MessageKey)}{r.due !== '0.00' && <span className="block text-danger-fg"><Taka v={r.due} /></span>}</span> },
                        { key: 'st', header: t('fin.col.post'), render: (r) => <span><StatusPill s={r.status} />{r.split_flag && <span className="block text-xs text-warning-fg">{t('fin.split')}</span>}</span> },
                        { key: 'b', header: t('fin.col.by'), render: (r) => r.created_by?.name ?? '—' },
                        { key: 'x', header: '', render: (r) => (
                            <span className="flex flex-wrap justify-end gap-1.5">
                                {r.status === 'draft' && can('simple.entry.record') && <Button variant="secondary" onClick={() => void submitDraft(r)}>{t('fin.submit')}</Button>}
                                {r.status === 'pending_approval' && approver(r) && <Button onClick={() => { setErr(''); setReason(''); setAct({ kind: 'approve', tx: r }); }}>{t('fin.approve')}</Button>}
                                {r.status === 'pending_approval' && approver(r) && <Button variant="secondary" onClick={() => { setErr(''); setReason(''); setAct({ kind: 'reject', tx: r }); }}>{t('fin.reject')}</Button>}
                                {['draft', 'pending_approval', 'rejected'].includes(r.status) && can('simple.entry.record') && <Button variant="secondary" onClick={() => { setErr(''); setReason(''); setAct({ kind: 'cancel', tx: r }); }}>{t('fin.cancelEntry')}</Button>}
                                {r.status === 'active' && r.kind === 'income' && r.nature === 'earned' && r.due !== '0.00' && can('simple.entry.record') && <Button variant="secondary" onClick={() => { setErr(''); setPay({ tx: r, amount: r.due, paid_on: today() }); }}>{t('fin.receive')}</Button>}
                                {r.status === 'active' && can('simple.entry.void') && <Button variant="secondary" onClick={() => { setErr(''); setReason(''); setCorrect({ tx: r, reason: '', go: false }); }}>{t('fin.correct')}</Button>}
                                {r.status === 'active' && can('simple.entry.void') && <Button variant="secondary" onClick={() => { setErr(''); setReason(''); setAct({ kind: 'reverse', tx: r }); }}>{t('fin.reverse')}</Button>}
                            </span>) },
                    ]} />
                {list.data && list.data.meta.pages > 1 && (
                    <div className="flex items-center justify-between border-t border-border px-5 py-3 text-sm">
                        <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button>
                        <span className="text-muted">{page} / {list.data.meta.pages} · {list.data.meta.total}</span>
                        <Button variant="secondary" disabled={page >= list.data.meta.pages} onClick={() => setPage(page + 1)}>›</Button>
                    </div>
                )}
            </Card>

            {o && <EntryForm kind={form ?? 'income'} options={o} open={!!form} onClose={() => setForm(null)} onSaved={reload} />}
            {o && correct?.go && <EntryForm kind={correct.tx.kind} options={o} open onClose={() => setCorrect(null)} onSaved={reload} correcting={{ tx: correct.tx, reason: correct.reason }} />}

            <Dialog open={!!act} title={act ? t(`fin.${act.kind === 'cancel' ? 'cancelEntry' : act.kind}` as MessageKey) : ''} onClose={() => setAct(null)}>
                {act && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void runAct(); }}>
                        <p className="text-sm text-muted">{t(`fin.${act.kind === 'cancel' ? 'cancel' : act.kind}Body` as MessageKey)}</p>
                        <p className="text-sm font-medium">{act.tx.txn_no} · <Taka v={act.tx.amount} /></p>
                        {act.kind !== 'approve' && <Field label={t('fin.reason')} id="a-reason"><TextInput id="a-reason" maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>}
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setAct(null)}>{t('fin.cancel')}</Button><Button type="submit" loading={busy}>{t('fin.confirm')}</Button></div>
                    </form>
                )}
            </Dialog>

            <Dialog open={!!correct && !correct.go} title={t('fin.correct')} onClose={() => setCorrect(null)}>
                {correct && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); if (correct.reason.trim().length < 5) return setErr(t('fin.reason')); setErr(''); setCorrect({ ...correct, go: true }); }}>
                        <p className="text-sm text-muted">{t('fin.correctBody')}</p>
                        <Field label={t('fin.reason')} id="c-reason"><TextInput id="c-reason" maxLength={255} value={correct.reason} onChange={(e) => setCorrect({ ...correct, reason: e.target.value })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setCorrect(null)}>{t('fin.cancel')}</Button><Button type="submit">{t('fin.confirm')}</Button></div>
                    </form>
                )}
            </Dialog>

            <Dialog open={!!pay} title={t('fin.receive')} onClose={() => setPay(null)}>
                {pay && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void receive(); }}>
                        <Field label={t('fin.payAmount')} id="p-amount"><TextInput id="p-amount" inputMode="decimal" value={pay.amount} onChange={(e) => setPay({ ...pay, amount: e.target.value })} /></Field>
                        <Field label={t('fin.payDate')} id="p-date"><TextInput id="p-date" type="date" max={today()} min={pay.tx.entry_date} value={pay.paid_on} onChange={(e) => setPay({ ...pay, paid_on: e.target.value })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setPay(null)}>{t('fin.cancel')}</Button><Button type="submit" loading={busy}>{t('fin.confirm')}</Button></div>
                    </form>
                )}
            </Dialog>

            <Dialog open={!!detail} title={det.data?.data.txn_no ?? t('fin.view')} onClose={() => setDetail(null)}>
                {det.loading && !det.data && <p role="status" className="text-sm text-muted">{t('common.loading')}</p>}
                {det.data && (() => {
                    const d = det.data; const x = d.data;
                    return (
                        <div className="space-y-3 text-sm" data-testid="tx-detail">
                            <div className="flex items-center justify-between"><StatusPill s={x.status} /><Taka v={x.amount} className="text-base font-semibold" /></div>
                            {x.status === 'pending_approval' && <p className="rounded-md bg-warning-soft p-2 text-warning-fg">{t('fin.pendingNote')}</p>}
                            {x.approval_note && <p className="text-muted">{x.approval_note}</p>}
                            {x.void_reason && <p className="text-muted">{x.void_reason}</p>}
                            <p>{x.company ? nm(x.company, locale) : ''}{x.branch ? ` · ${nm(x.branch, locale)}` : ''} · {x.entry_date}</p>
                            <p>{x.category}{x.party ? ` · ${x.party}` : ''}{x.reference ? ` · ${x.reference}` : ''}</p>
                            {x.corrects && <p className="text-muted">{t('fin.d.corrects')}: {x.corrects}</p>}
                            {d.policy?.limit && <p className="text-muted">{t('fin.d.limit')}: <Taka v={d.policy.limit} /></p>}
                            {d.payments.length > 0 && <div><h3 className="font-semibold">{t('fin.d.payments')}</h3><ul>{d.payments.map((p, i) => <li key={i}>{p.paid_on} · <Taka v={p.amount} /></li>)}</ul></div>}
                            <div>
                                <h3 className="font-semibold">{t('fin.d.files')}</h3>
                                {d.attachments.length === 0 && <p className="text-muted">{t('fin.d.noFiles')}</p>}
                                <ul>{d.attachments.map((a) => (
                                    <li key={a.id} className="flex items-center justify-between gap-2"><span className="truncate">{a.name}</span>
                                        <span className="flex gap-2"><a className="text-link hover:underline" href={`${basePath()}/api/v1/finance/transactions/${x.id}/attachments/${a.id}`} target="_blank" rel="noreferrer">{t('fin.d.download')}</a>
                                            {x.status !== 'active' && can('simple.entry.record') && <button type="button" className="text-danger-fg hover:underline" onClick={() => { void api('DELETE', `/finance/transactions/${x.id}/attachments/${a.id}`).then(() => det.reload()).catch((e) => setErr(apiFail(e, t('fin.f.fail')))); }}>{t('fin.d.remove')}</button>}</span></li>))}</ul>
                                {!['void', 'cancelled'].includes(x.status) && can('simple.entry.record') && <label className="mt-1 block text-xs text-muted">{t('fin.d.upload')}<input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" onChange={(e) => void upload(e.target.files?.[0])} className="mt-1 block w-full text-sm" /></label>}
                            </div>
                            <div><h3 className="font-semibold">{t('fin.d.history')}</h3><ul className="text-muted">{d.history.map((h, i) => <li key={i}>{String(h.at).slice(0, 16)} · {t(`fin.st.${h.to}` as MessageKey)}{h.by ? ` · ${h.by}` : ''}{h.note ? ` · ${h.note}` : ''}</li>)}</ul></div>
                            <p className="text-xs text-muted">{t('fin.d.journal')}</p>
                            {err && <p role="alert" className="text-danger-fg">{err}</p>}
                            <div className="flex justify-end gap-2"><LinkButton variant="secondary" to={`/finance/document/${x.id}`}>{t('fin.print')}</LinkButton><Button variant="secondary" onClick={() => setDetail(null)}>{t('fin.close')}</Button></div>
                        </div>
                    );
                })()}
            </Dialog>
        </>
    );
}
