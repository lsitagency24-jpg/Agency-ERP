import { Button, DateInput, Field, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog, today } from '../accounts/shared';
import { apiFail, nm, type FOptions, type Tx } from './kit';

type V = { company: string; branch: string; entry_date: string; category_id: string; subcategory_id: string; nature: string; amount: string; received: string; account_id: string; payment_method: string; party: string; reference: string; description: string };

/** One form for income and expense. Server validation is the authority; this only guides the user. */
export function EntryForm({ kind, options, open, onClose, onSaved, correcting }: { kind: 'income' | 'expense'; options: FOptions; open: boolean; onClose: () => void; onSaved: () => void; correcting?: { tx: Tx; reason: string } }) {
    const { t, locale, toast } = useApp();
    const writable = options.companies.filter((c) => c.can_record);
    const makeBlank = (): V => correcting
        ? { company: correcting.tx.company?.id ?? '', branch: correcting.tx.branch?.id ?? '', entry_date: correcting.tx.entry_date, category_id: correcting.tx.category_ref?.id ?? '', subcategory_id: correcting.tx.subcategory_ref?.id ?? '', nature: correcting.tx.nature, amount: correcting.tx.amount, received: '', account_id: correcting.tx.account?.id ?? '', payment_method: correcting.tx.payment_method ?? 'cash', party: correcting.tx.party ?? '', reference: correcting.tx.reference ?? '', description: correcting.tx.description ?? '' }
        : { company: writable.length === 1 ? writable[0].id : '', branch: '', entry_date: today(), category_id: '', subcategory_id: '', nature: kind === 'income' ? 'earned' : 'expense', amount: '', received: '', account_id: '', payment_method: 'cash', party: '', reference: '', description: '' };
    const [v, setV] = useState<V>(makeBlank);
    const [files, setFiles] = useState<File[]>([]);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const [key, setKey] = useState(() => crypto.randomUUID());
    const [seen, setSeen] = useState(false);
    if (open && !seen) { setSeen(true); setV(makeBlank()); setFiles([]); setErr(''); setKey(crypto.randomUUID()); }
    if (!open && seen) setSeen(false);

    const company = options.companies.find((c) => c.id === v.company);
    const branches = options.branches.filter((b) => b.company === v.company);
    const cats = options.categories.filter((c) => c.company === v.company && c.kind === kind && c.status === 'active' && (!c.branch || c.branch === v.branch));
    const tops = cats.filter((c) => !c.parent);
    const subs = cats.filter((c) => c.parent === v.category_id);
    const accounts = options.accounts.filter((a) => a.company.id === v.company && a.status === 'active' && (!a.branch || a.branch.id === v.branch));
    const upd = (p: Partial<V>) => setV((x) => ({ ...x, ...p }));
    const earned = kind === 'income' && v.nature === 'earned';

    const send = async (action: 'draft' | 'submit') => {
        if (!v.company) return setErr(t('fin.f.needSector'));
        if (company?.branch_required && !v.branch) return setErr(t('fin.f.branchRequired'));
        if (!v.category_id) return setErr(t('fin.f.needCategory'));
        if (!v.account_id) return setErr(t('fin.f.needAccount'));
        setBusy(true);
        setErr('');
        try {
            const body = { ...v, branch: v.branch || null, subcategory_id: v.subcategory_id || null, amount: v.amount.trim(), received: earned && v.received.trim() ? v.received.trim() : null, payment_method: v.payment_method || null, nature: v.nature, action, idempotency_key: key, party: v.party || null, reference: v.reference || null, description: v.description || null };
            let id: string;
            if (correcting) {
                const r = await api<{ data: Tx }>('POST', `/finance/transactions/${correcting.tx.id}/correct`, { ...body, reason: correcting.reason });
                id = r.data.id;
            } else {
                const r = await api<{ data: Tx }>('POST', `/finance/${kind === 'income' ? 'income' : 'expenses'}`, body);
                id = r.data.id;
                toast('success', t(r.data.status === 'pending_approval' ? 'fin.savedPending' : r.data.status === 'draft' ? 'fin.savedDraft' : 'fin.saved'));
            }
            for (const f of files) {
                const fd = new FormData();
                fd.append('file', f);
                await api('POST', `/finance/transactions/${id}/attachments`, fd);
            }
            if (correcting) toast('success', t('fin.saved'));
            onSaved();
            onClose();
        } catch (e) {
            setErr(apiFail(e, t('fin.f.fail')));
            setKey(crypto.randomUUID());
        } finally { setBusy(false); }
    };

    return (
        <Dialog open={open} title={correcting ? t('fin.correct') : t(kind === 'income' ? 'fin.addIncome' : 'fin.addExpense')} onClose={onClose}>
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void send('submit'); }}>
                <Field label={t('fin.f.sector')} id="f-company">
                    <SelectInput id="f-company" value={v.company} disabled={!!correcting} onChange={(e) => upd({ company: e.target.value, branch: '', category_id: '', subcategory_id: '', account_id: '' })}>
                        <option value="">—</option>
                        {writable.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}
                    </SelectInput>
                </Field>
                {branches.length > 0 && (
                    <Field label={t('fin.f.branch')} id="f-branch">
                        <SelectInput id="f-branch" value={v.branch} disabled={!!correcting} onChange={(e) => upd({ branch: e.target.value, category_id: '', subcategory_id: '', account_id: '' })}>
                            <option value="">{t('fin.f.noBranch')}</option>
                            {branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}
                        </SelectInput>
                    </Field>
                )}
                <div className="grid grid-cols-2 gap-3">
                    <Field label={t('fin.f.date')} id="f-date"><DateInput id="f-date" max={today()} value={v.entry_date} onChange={(e) => upd({ entry_date: e.target.value })} /></Field>
                    <Field label={t('fin.f.amount')} id="f-amount"><TextInput id="f-amount" inputMode="decimal" value={v.amount} onChange={(e) => upd({ amount: e.target.value })} data-testid="f-amount" /></Field>
                </div>
                <div className="grid grid-cols-2 gap-3">
                    <Field label={t('fin.f.category')} id="f-cat">
                        <SelectInput id="f-cat" value={v.category_id} onChange={(e) => upd({ category_id: e.target.value, subcategory_id: '' })}>
                            <option value="">—</option>
                            {tops.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}
                        </SelectInput>
                    </Field>
                    {subs.length > 0 && (
                        <Field label={t('fin.f.subcategory')} id="f-sub">
                            <SelectInput id="f-sub" value={v.subcategory_id} onChange={(e) => upd({ subcategory_id: e.target.value })}>
                                <option value="">{t('fin.f.none')}</option>
                                {subs.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}
                            </SelectInput>
                        </Field>
                    )}
                </div>
                {kind === 'income' && !correcting && (
                    <Field label={t('fin.f.nature')} id="f-nature">
                        <SelectInput id="f-nature" value={v.nature} onChange={(e) => upd({ nature: e.target.value })}>
                            {options.income_natures.map((n) => <option key={n} value={n}>{t(`fin.nature.${n}` as MessageKey)}</option>)}
                        </SelectInput>
                    </Field>
                )}
                <div className="grid grid-cols-2 gap-3">
                    <Field label={t('fin.f.account')} id="f-account">
                        <SelectInput id="f-account" value={v.account_id} onChange={(e) => upd({ account_id: e.target.value })}>
                            <option value="">—</option>
                            {accounts.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)} (৳{a.balance})</option>)}
                        </SelectInput>
                    </Field>
                    <Field label={t('fin.f.method')} id="f-method">
                        <SelectInput id="f-method" value={v.payment_method} onChange={(e) => upd({ payment_method: e.target.value })}>
                            {options.methods.map((m) => <option key={m} value={m}>{t(`fin.method.${m}` as MessageKey)}</option>)}
                        </SelectInput>
                    </Field>
                </div>
                {earned && <Field label={t('fin.f.received')} id="f-recv" hint={t('fin.f.receivedHint')}><TextInput id="f-recv" inputMode="decimal" value={v.received} onChange={(e) => upd({ received: e.target.value })} data-testid="f-received" /></Field>}
                <div className="grid grid-cols-2 gap-3">
                    <Field label={t(kind === 'income' ? 'fin.f.payer' : 'fin.f.payee')} id="f-party"><TextInput id="f-party" maxLength={120} value={v.party} onChange={(e) => upd({ party: e.target.value })} /></Field>
                    <Field label={t('fin.f.reference')} id="f-ref"><TextInput id="f-ref" maxLength={80} value={v.reference} onChange={(e) => upd({ reference: e.target.value })} /></Field>
                </div>
                <Field label={t('fin.f.description')} id="f-desc"><TextInput id="f-desc" maxLength={255} value={v.description} onChange={(e) => upd({ description: e.target.value })} /></Field>
                <Field label={t('fin.f.files')} id="f-files"><input id="f-files" type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" onChange={(e) => setFiles(Array.from(e.target.files ?? []).slice(0, 5))} className="block w-full text-sm" /></Field>
                {kind === 'expense' && company && <p className="text-xs text-muted">{t('fin.f.limit', { limit: company.expense_limit })}</p>}
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex flex-wrap justify-end gap-2 pt-1">
                    <Button type="button" variant="secondary" onClick={onClose}>{t('fin.cancel')}</Button>
                    {!correcting && <Button type="button" variant="secondary" loading={busy} onClick={() => void send('draft')} data-testid="f-draft">{t('fin.f.saveDraft')}</Button>}
                    <Button type="submit" loading={busy} data-testid="f-save">{t(kind === 'expense' ? 'fin.f.submitExpense' : 'fin.f.submit')}</Button>
                </div>
            </form>
        </Dialog>
    );
}
