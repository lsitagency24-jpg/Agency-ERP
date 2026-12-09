import { Button, Field, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { minorToString, toMinor, todayDhaka } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useMemo, useState } from 'react';
import { Dialog, Taka } from '../accounts/shared';
import type { FOptions } from '../finance/kit';
import { apiFail, nm, type BillOpts, type Page, type Party } from './kit';

type Open = { data: { invoices: { id: string; number: string; due_date: string | null; outstanding: string }[] } };

/** Receive money from a customer and share it across their open invoices; any left-over needs an explicit "keep as advance". */
export function ReceiveDialog({ open, onClose, onDone, partyId, invoiceId }: { open: boolean; onClose: () => void; onDone: () => void; partyId?: string; invoiceId?: string }) {
    const { t, locale, toast } = useApp();
    const parties = useFetch<Page<Party>>(open ? '/finance/parties?per_page=100' : null, [open]);
    const fopt = useFetch<{ data: FOptions }>(open ? '/finance/options' : null, [open]);
    const bopt = useFetch<BillOpts>(open ? '/finance/billing/options' : null, [open]);
    const [party, setParty] = useState(partyId ?? '');
    const [f, setF] = useState({ received_on: todayDhaka(), amount: '', account_id: '', payment_method: 'cash', reference: '', note: '', keep: false });
    const [alloc, setAlloc] = useState<Record<string, string>>({});
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const [key] = useState(() => `rcpt-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`);
    const pid = partyId ?? party;
    const p = (parties.data?.data ?? []).find((x) => x.id === pid);
    const openInv = useFetch<Open>(open && pid ? `/finance/receivables?party=${pid}` : null, [pid, open]);
    const invs = openInv.data?.data.invoices ?? [];
    const accounts = (fopt.data?.data.accounts ?? []).filter((a) => p && a.company.id === p.company.id && a.status === 'active');
    const receivable = (bopt.data?.data.companies ?? []).filter((c) => c.can_receive).map((c) => c.id);
    const usable = (parties.data?.data ?? []).filter((x) => receivable.includes(x.company.id));

    const amountMinor = toMinor(f.amount || '0');
    const allocMinor = useMemo(() => Object.values(alloc).reduce<bigint | null>((s, v) => { if (s === null) return null; const m = toMinor(v || '0'); return m === null ? null : s + m; }, 0n), [alloc]);
    const left = amountMinor !== null && allocMinor !== null ? amountMinor - allocMinor : null;
    const ready = amountMinor !== null && amountMinor > 0n && allocMinor !== null && left !== null && left >= 0n && (left === 0n || f.keep) && !!f.account_id && !!pid;
    const preselect = invoiceId && invs.find((i) => i.id === invoiceId) && alloc[invoiceId] === undefined;
    if (preselect) setAlloc({ [invoiceId as string]: invs.find((i) => i.id === invoiceId)!.outstanding });

    const fill = (id: string, out: string) => {
        const m = toMinor(out) ?? 0n; const used = Object.entries(alloc).filter(([k]) => k !== id).reduce((s, [, v]) => s + (toMinor(v || '0') ?? 0n), 0n);
        const room = (amountMinor ?? 0n) - used;
        const put = room <= 0n ? 0n : room < m ? room : m;
        setAlloc({ ...alloc, [id]: put > 0n ? minorToString(put) : '' });
    };
    const submit = async () => {
        if (!p) return;
        setBusy(true); setErr('');
        try {
            await api('POST', '/finance/payments', {
                company: p.company.id, branch: p.branch?.id ?? null, party: p.id, received_on: f.received_on, amount: f.amount.trim(), account_id: f.account_id, payment_method: f.payment_method, reference: f.reference || null, note: f.note || null,
                keep_advance: f.keep, idempotency_key: key, allocations: Object.entries(alloc).filter(([, v]) => v.trim() !== '' && v.trim() !== '0').map(([invoice, amount]) => ({ invoice, amount: amount.trim() })),
            });
            toast('success', t('bil.saved')); onDone(); onClose();
        } catch (e) { setErr(apiFail(e, t('bil.failed'))); } finally { setBusy(false); }
    };
    return (
        <Dialog open={open} title={t('bil.pay.new')} onClose={onClose}>
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void submit(); }} data-testid="receive-form">
                {!partyId && <Field label={t('bil.inv.customer')} id="r-party"><SelectInput id="r-party" value={party} onChange={(e) => { setParty(e.target.value); setAlloc({}); setF((x) => ({ ...x, account_id: '' })); }}><option value="">—</option>{usable.map((x) => <option key={x.id} value={x.id}>{x.code} · {nm(x, locale)}</option>)}</SelectInput></Field>}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('bil.pay.receivedOn')} id="r-date"><TextInput id="r-date" type="date" value={f.received_on} onChange={(e) => setF({ ...f, received_on: e.target.value })} /></Field>
                    <Field label={t('bil.pay.amount')} id="r-amt"><TextInput id="r-amt" inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></Field>
                    <Field label={t('bil.pay.account')} id="r-acc"><SelectInput id="r-acc" value={f.account_id} onChange={(e) => setF({ ...f, account_id: e.target.value })}><option value="">—</option>{accounts.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)}</option>)}</SelectInput></Field>
                    <Field label={t('bil.pay.method')} id="r-m"><SelectInput id="r-m" value={f.payment_method} onChange={(e) => setF({ ...f, payment_method: e.target.value })}>{(bopt.data?.data.methods ?? ['cash']).map((m) => <option key={m} value={m}>{t(`fin.method.${m}` as MessageKey)}</option>)}</SelectInput></Field>
                </div>
                <Field label={t('bil.pay.reference')} id="r-ref"><TextInput id="r-ref" value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} /></Field>
                {pid && (
                    <fieldset className="rounded-md border border-border p-2">
                        <legend className="px-1 text-sm font-medium">{t('bil.pay.openInvoices')}</legend>
                        {invs.length === 0 ? <p className="text-sm text-muted">{t('bil.pay.noOpen')}</p> : invs.map((i) => (
                            <div key={i.id} className="flex items-center gap-2 py-1 text-sm">
                                <span className="flex-1">{i.number} · <Taka v={i.outstanding} /></span>
                                <TextInput aria-label={`${t('bil.pay.allocate')} ${i.number}`} className="w-28" inputMode="decimal" value={alloc[i.id] ?? ''} onChange={(e) => setAlloc({ ...alloc, [i.id]: e.target.value })} />
                                <Button type="button" variant="secondary" onClick={() => fill(i.id, i.outstanding)}>{t('bil.pay.auto')}</Button>
                            </div>))}
                        <p className="mt-1 text-sm" data-testid="alloc-summary">{t('bil.pay.allocated')}: <Taka v={allocMinor === null ? null : minorToString(allocMinor)} /> · {t('bil.pay.remainder')}: <Taka v={left === null ? null : minorToString(left)} /></p>
                        {left !== null && left > 0n && <label className="mt-1 flex items-center gap-2 text-sm"><input type="checkbox" checked={f.keep} onChange={(e) => setF({ ...f, keep: e.target.checked })} data-testid="keep-advance" /> {t('bil.pay.keepAdvance')}</label>}
                        {left !== null && left < 0n && <p role="alert" className="text-sm text-danger-fg">{t('bil.pay.remainder')}: <Taka v={minorToString(left)} /></p>}
                    </fieldset>
                )}
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} disabled={!ready} data-testid="save-payment">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}
