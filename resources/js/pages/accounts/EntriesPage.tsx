import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, DateInput, Field, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { ApiError, api } from '@/lib/api';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Dialog, RANGES, Taka, today, type Entry, type Options } from './shared';

type List = { data: Entry[]; meta: { page: number; pages: number; total: number } };
const blank = { company: '', branch: '', entry_date: '', category: '', party: '', description: '', amount: '', received: '' };

export default function EntriesPage() {
    const { t, locale, toast, can } = useApp();
    const [params, setParams] = useSearchParams();
    const [filters, setFilters] = useState({ range: 'all_time', company: '', kind: '', q: '', status: 'active', due_only: false });
    const [page, setPage] = useState(1);
    const qs = new URLSearchParams({ range: filters.range, status: filters.status, page: String(page), ...(filters.company ? { company: filters.company } : {}), ...(filters.kind ? { kind: filters.kind } : {}), ...(filters.q ? { q: filters.q } : {}), ...(filters.due_only ? { due_only: '1' } : {}) }).toString();
    const list = useFetch<List>(`/simple-accounts/entries?${qs}`, []);
    const opts = useFetch<{ data: Options }>('/simple-accounts/options', []);
    const options = opts.data?.data;
    const nm = (x: { name: string; name_bn: string | null }) => localName(x, locale);
    const writable = (options?.companies ?? []).filter((c) => c.can_record);
    const canRecord = can('simple.entry.record') && writable.length > 0;

    const [form, setForm] = useState<{ kind: 'income' | 'expense'; v: typeof blank } | null>(null);
    const [pay, setPay] = useState<{ e: Entry; amount: string; paid_on: string; note: string } | null>(null);
    const [voidFor, setVoidFor] = useState<{ e: Entry; reason: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');

    const openForm = (kind: 'income' | 'expense') => {
        setErr('');
        setForm({ kind, v: { ...blank, entry_date: today(), company: writable.length === 1 ? writable[0].id : '' } });
    };
    useEffect(() => {
        const k = params.get('new');
        if ((k === 'income' || k === 'expense') && options) {
            openForm(k);
            setParams({}, { replace: true });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [params, options]);

    const fail = (e: unknown) => setErr(e instanceof ApiError ? e.message : t('sa.e.fail'));

    const save = async () => {
        if (!form) return;
        if (!form.v.company) return setErr(t('sa.e.needSector'));
        const co = writable.find((c) => c.id === form.v.company);
        if (co?.branch_required && !form.v.branch) return setErr(t('sa.e.branchRequired'));
        setBusy(true);
        setErr('');
        try {
            await api('POST', '/simple-accounts/entries', { kind: form.kind, ...form.v, branch: form.v.branch || null, received: form.kind === 'income' && form.v.received.trim() !== '' ? form.v.received.trim() : null, amount: form.v.amount.trim() });
            toast('success', t('sa.e.saved'));
            setForm(null);
            list.reload();
            opts.reload();
        } catch (e) { fail(e); } finally { setBusy(false); }
    };
    const receive = async () => {
        if (!pay) return;
        setBusy(true);
        setErr('');
        try {
            await api('POST', `/simple-accounts/entries/${pay.e.id}/payments`, { amount: pay.amount.trim(), paid_on: pay.paid_on, note: pay.note || null });
            toast('success', t('sa.e.payDone'));
            setPay(null);
            list.reload();
        } catch (e) { fail(e); } finally { setBusy(false); }
    };
    const doVoid = async () => {
        if (!voidFor) return;
        setBusy(true);
        setErr('');
        try {
            await api('POST', `/simple-accounts/entries/${voidFor.e.id}/void`, { reason: voidFor.reason });
            toast('success', t('sa.e.voidDone'));
            setVoidFor(null);
            list.reload();
        } catch (e) { fail(e); } finally { setBusy(false); }
    };
    const set = (patch: Partial<typeof filters>) => { setPage(1); setFilters((f) => ({ ...f, ...patch })); };
    const fbranches = (options?.branches ?? []).filter((b) => b.company === form?.v.company);
    const v = form?.v ?? blank;
    const upd = (p: Partial<typeof blank>) => form && setForm({ ...form, v: { ...form.v, ...p } });
    const rows = list.data?.data ?? [];

    return (
        <>
            <PageHeader
                title={t('sa.e.title')}
                description={t('sa.e.sub')}
                actions={canRecord ? (<><Button variant="secondary" onClick={() => openForm('expense')}>{t('sa.addExpense')}</Button><Button onClick={() => openForm('income')} data-testid="add-income">{t('sa.addIncome')}</Button></>) : undefined}
            />
            {!canRecord && options && <p className="mb-3 text-sm text-muted">{t('sa.e.cantRecord')}</p>}
            <div className="ov-bar mb-4" role="search">
                <div className="ov-bar-row">
                    <label className="ov-field ov-inline">{t('sa.e.sector')}
                        <SelectInput value={filters.company} onChange={(e) => set({ company: e.target.value })}>
                            <option value="">{t('sa.allSectors')}</option>
                            {(options?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline">{t('sa.e.kind')}
                        <SelectInput value={filters.kind} onChange={(e) => set({ kind: e.target.value })}>
                            <option value="">{t('sa.e.kind.all')}</option><option value="income">{t('sa.e.kind.income')}</option><option value="expense">{t('sa.e.kind.expense')}</option>
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline">{t('sa.period')}
                        <SelectInput value={filters.range} onChange={(e) => set({ range: e.target.value })}>
                            {RANGES.map((r) => <option key={r} value={r}>{t(`ov.range.${r}` as MessageKey)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline">{t('sa.e.status.active')}
                        <SelectInput value={filters.status} onChange={(e) => set({ status: e.target.value })}>
                            <option value="active">{t('sa.e.status.active')}</option><option value="void">{t('sa.e.status.void')}</option>
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline flex-1">{t('sa.e.search')}<TextInput value={filters.q} onChange={(e) => set({ q: e.target.value })} /></label>
                    <label className="flex items-center gap-2 pb-2 text-xs"><input type="checkbox" checked={filters.due_only} onChange={(e) => set({ due_only: e.target.checked })} />{t('sa.e.dueOnly')}</label>
                </div>
            </div>

            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} /></Card>}
            <Card flush>
                <DataTable
                    caption={t('sa.e.title')} loading={list.loading && !list.data} rows={rows} rowKey={(r) => r.id} pageSize={1000}
                    empty={{ title: t('sa.e.none'), icon: 'log' }}
                    columns={[
                        { key: 'd', header: t('sa.e.date'), render: (r) => r.entry_date },
                        { key: 's', header: t('sa.e.sector'), render: (r) => <span>{r.company ? nm(r.company) : '—'}{r.branch && <span className="block text-xs text-muted">{nm(r.branch)}</span>}</span> },
                        { key: 'k', header: t('sa.e.kind'), render: (r) => <span className={r.kind === 'income' ? 'text-success-fg' : 'text-danger-fg'}>{t(`sa.e.kind.${r.kind}` as MessageKey)}</span> },
                        { key: 'w', header: t('sa.e.work'), render: (r) => <span>{r.category ?? '—'}{(r.party || r.description) && <span className="block text-xs text-muted">{[r.party, r.description].filter(Boolean).join(' · ')}</span>}</span> },
                        { key: 'a', header: t('sa.e.amount'), className: 'text-right', render: (r) => <Taka v={r.amount} /> },
                        { key: 'p', header: t('sa.e.paid'), className: 'text-right', render: (r) => <Taka v={r.paid} /> },
                        { key: 'u', header: t('sa.e.due'), className: 'text-right', render: (r) => <Taka v={r.due} className={r.due !== '0.00' ? 'font-semibold text-danger-fg' : ''} /> },
                        { key: 'x', header: '', render: (r) => r.status === 'void' ? <span className="text-xs text-muted">{r.void_reason}</span> : (
                            <span className="flex flex-wrap justify-end gap-1.5">
                                {can('simple.entry.record') && r.kind === 'income' && r.due !== '0.00' && <Button variant="secondary" onClick={() => { setErr(''); setPay({ e: r, amount: r.due, paid_on: today(), note: '' }); }}>{t('sa.e.receive')}</Button>}
                                {can('simple.entry.void') && <Button variant="secondary" onClick={() => { setErr(''); setVoidFor({ e: r, reason: '' }); }}>{t('sa.e.void')}</Button>}
                            </span>) },
                    ]}
                />
                {list.data && list.data.meta.pages > 1 && (
                    <div className="flex items-center justify-between border-t border-border px-5 py-3 text-sm">
                        <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button>
                        <span className="text-muted">{page} / {list.data.meta.pages}</span>
                        <Button variant="secondary" disabled={page >= list.data.meta.pages} onClick={() => setPage(page + 1)}>›</Button>
                    </div>
                )}
            </Card>

            <Dialog open={!!form} title={form ? t(`sa.e.new.${form.kind}` as MessageKey) : ''} onClose={() => setForm(null)}>
                <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                    <Field label={t('sa.e.sector')} id="f-company">
                        <SelectInput id="f-company" value={v.company} onChange={(e) => upd({ company: e.target.value, branch: '' })}>
                            <option value="">—</option>
                            {writable.map((c) => <option key={c.id} value={c.id}>{nm(c)}</option>)}
                        </SelectInput>
                    </Field>
                    {fbranches.length > 0 && (
                        <Field label={t('sa.e.branch')} id="f-branch">
                            <SelectInput id="f-branch" value={v.branch} onChange={(e) => upd({ branch: e.target.value })}>
                                <option value="">{t('sa.e.noBranch')}</option>
                                {fbranches.map((b) => <option key={b.id} value={b.id}>{nm(b)}</option>)}
                            </SelectInput>
                        </Field>
                    )}
                    <div className="grid grid-cols-2 gap-3">
                        <Field label={t('sa.e.date')} id="f-date"><DateInput id="f-date" max={today()} value={v.entry_date} onChange={(e) => upd({ entry_date: e.target.value })} /></Field>
                        <Field label={t('sa.e.amountLabel')} id="f-amount"><TextInput id="f-amount" inputMode="decimal" value={v.amount} onChange={(e) => upd({ amount: e.target.value })} data-testid="f-amount" /></Field>
                    </div>
                    <Field label={t('sa.e.work')} id="f-cat">
                        <TextInput id="f-cat" list="sa-cats" maxLength={80} value={v.category} onChange={(e) => upd({ category: e.target.value })} />
                        <datalist id="sa-cats">{(options?.categories ?? []).map((c) => <option key={c} value={c} />)}</datalist>
                    </Field>
                    <Field label={t('sa.e.party')} id="f-party"><TextInput id="f-party" maxLength={120} value={v.party} onChange={(e) => upd({ party: e.target.value })} /></Field>
                    <Field label={t('sa.e.note')} id="f-desc"><TextInput id="f-desc" maxLength={255} value={v.description} onChange={(e) => upd({ description: e.target.value })} /></Field>
                    {form?.kind === 'income' && (
                        <Field label={t('sa.e.received')} id="f-recv" hint={t('sa.e.receivedHint')}><TextInput id="f-recv" inputMode="decimal" value={v.received} onChange={(e) => upd({ received: e.target.value })} data-testid="f-received" /></Field>
                    )}
                    {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                    <div className="flex justify-end gap-2 pt-1"><Button type="button" variant="secondary" onClick={() => setForm(null)}>{t('sa.e.cancel')}</Button><Button type="submit" loading={busy} data-testid="f-save">{t('sa.e.save')}</Button></div>
                </form>
            </Dialog>

            <Dialog open={!!pay} title={t('sa.e.receive')} onClose={() => setPay(null)}>
                {pay && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void receive(); }}>
                        <p className="text-sm text-muted">{pay.e.company ? nm(pay.e.company) : ''} · {pay.e.category ?? ''} · {t('sa.e.due')}: <Taka v={pay.e.due} /></p>
                        <Field label={t('sa.e.payAmount')} id="p-amount"><TextInput id="p-amount" inputMode="decimal" value={pay.amount} onChange={(e) => setPay({ ...pay, amount: e.target.value })} /></Field>
                        <Field label={t('sa.e.payDate')} id="p-date"><DateInput id="p-date" max={today()} min={pay.e.entry_date} value={pay.paid_on} onChange={(e) => setPay({ ...pay, paid_on: e.target.value })} /></Field>
                        <Field label={t('sa.e.note')} id="p-note"><TextInput id="p-note" maxLength={255} value={pay.note} onChange={(e) => setPay({ ...pay, note: e.target.value })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setPay(null)}>{t('sa.e.cancel')}</Button><Button type="submit" loading={busy}>{t('sa.e.paySave')}</Button></div>
                    </form>
                )}
            </Dialog>

            <Dialog open={!!voidFor} title={t('sa.e.void')} onClose={() => setVoidFor(null)}>
                {voidFor && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void doVoid(); }}>
                        <p className="text-sm text-muted">{t('sa.e.voidBody')}</p>
                        <Field label={t('sa.e.voidReason')} id="v-reason"><TextInput id="v-reason" maxLength={255} value={voidFor.reason} onChange={(e) => setVoidFor({ ...voidFor, reason: e.target.value })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setVoidFor(null)}>{t('sa.e.cancel')}</Button><Button type="submit" loading={busy}>{t('sa.e.voidConfirm')}</Button></div>
                    </form>
                )}
            </Dialog>
        </>
    );
}
