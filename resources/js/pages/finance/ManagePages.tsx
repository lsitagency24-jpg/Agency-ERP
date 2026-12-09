import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, DateInput, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog, Taka, today } from '../accounts/shared';
import { apiFail, nm, type FAccount, type FCategory, type FOptions } from './kit';

const useOptions = () => {
    const r = useFetch<{ data: FOptions }>('/finance/options', []);
    return { ...r, o: r.data?.data };
};

/** Income / expense categories: add, rename, nest one level, archive. History is never rewritten. */
export function CategoriesPage({ kind }: { kind: 'income' | 'expense' }) {
    const { t, locale, toast } = useApp();
    const { o, error, loading, reload } = useOptions();
    const [company, setCompany] = useState('');
    const managed = (o?.companies ?? []).filter((c) => c.can_manage_categories);
    const cid = company || (managed.length === 1 ? managed[0].id : '');
    const rows = (o?.categories ?? []).filter((c) => c.kind === kind && (!cid || c.company === cid)).sort((a, b) => a.sort_order - b.sort_order);
    const [edit, setEdit] = useState<{ id?: string; v: { company: string; name: string; name_bn: string; parent: string; description: string; reporting_group: string; sort_order: string } } | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const canManage = (c: FCategory) => !!managed.find((m) => m.id === c.company);
    const open = (c?: FCategory) => { setErr(''); setEdit({ id: c?.id, v: { company: c?.company ?? cid, name: c?.name ?? '', name_bn: c?.name_bn ?? '', parent: c?.parent ?? '', description: c?.description ?? '', reporting_group: c?.reporting_group ?? '', sort_order: String(c?.sort_order ?? 0) } }); };
    const save = async () => {
        if (!edit) return;
        setBusy(true); setErr('');
        try {
            const v = edit.v; const body = { name: v.name, name_bn: v.name_bn || null, parent: v.parent || null, description: v.description || null, reporting_group: v.reporting_group || null, sort_order: Number(v.sort_order) || 0 };
            if (edit.id) await api('PUT', `/finance/categories/${edit.id}`, body); else await api('POST', '/finance/categories', { ...body, company: v.company, kind });
            toast('success', t('fin.done')); setEdit(null); reload();
        } catch (e) { setErr(apiFail(e, t('fin.f.fail'))); } finally { setBusy(false); }
    };
    const toggle = async (c: FCategory) => { try { await api('PUT', `/finance/categories/${c.id}`, { status: c.status === 'active' ? 'archived' : 'active' }); reload(); } catch (e) { toast('error', apiFail(e, t('fin.f.fail'))); } };
    const parents = (o?.categories ?? []).filter((c) => c.kind === kind && c.company === edit?.v.company && !c.parent && c.id !== edit?.id);

    return (
        <>
            <PageHeader title={t(`fin.cat.${kind}.title` as MessageKey)} description={t('fin.cat.sub')} actions={managed.length > 0 ? <Button onClick={() => open()} data-testid="add-category">{t('fin.cat.add')}</Button> : undefined} />
            <div className="ov-bar mb-4"><div className="ov-bar-row"><label className="ov-field ov-inline">{t('fin.f.sector')}
                <SelectInput value={cid} onChange={(e) => setCompany(e.target.value)}><option value="">{t('sa.allSectors')}</option>{(o?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label></div></div>
            {error && !o && <Card><ErrorState onRetry={reload} title={t('fin.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t(`fin.cat.${kind}.title` as MessageKey)} loading={loading && !o} rows={rows} rowKey={(r) => r.id} pageSize={50} empty={{ title: t('fin.cat.none'), icon: 'log' }}
                    columns={[
                        { key: 'n', header: t('fin.cat.name'), render: (r) => <span className={r.parent ? 'pl-5' : 'font-medium'}>{nm(r, locale)}</span> },
                        { key: 's', header: t('fin.f.sector'), render: (r) => { const c = o?.companies.find((x) => x.id === r.company); return c ? nm(c, locale) : '—'; } },
                        { key: 'g', header: t('fin.cat.group'), render: (r) => r.reporting_group ?? '—' },
                        { key: 't', header: t('fin.col.post'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{t(r.status === 'active' ? 'fin.cat.active' : 'fin.cat.archived')}</StatusBadge> },
                        { key: 'x', header: '', render: (r) => canManage(r) ? <span className="flex justify-end gap-1.5"><Button variant="secondary" onClick={() => open(r)}>{t('fin.cat.edit')}</Button><Button variant="secondary" onClick={() => void toggle(r)}>{t(r.status === 'active' ? 'fin.cat.archive' : 'fin.cat.restore')}</Button></span> : null },
                    ]} />
            </Card>
            <Dialog open={!!edit} title={t(edit?.id ? 'fin.cat.edit' : 'fin.cat.add')} onClose={() => setEdit(null)}>
                {edit && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        {!edit.id && <Field label={t('fin.f.sector')} id="c-co"><SelectInput id="c-co" value={edit.v.company} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, company: e.target.value, parent: '' } })}><option value="">—</option>{managed.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>}
                        <Field label={t('fin.cat.name')} id="c-name"><TextInput id="c-name" maxLength={80} value={edit.v.name} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, name: e.target.value } })} /></Field>
                        <Field label={t('fin.cat.nameBn')} id="c-bn"><TextInput id="c-bn" maxLength={120} value={edit.v.name_bn} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, name_bn: e.target.value } })} /></Field>
                        <Field label={t('fin.cat.parent')} id="c-par"><SelectInput id="c-par" value={edit.v.parent} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, parent: e.target.value } })}><option value="">{t('fin.cat.topLevel')}</option>{parents.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label={t('fin.cat.group')} id="c-grp"><TextInput id="c-grp" maxLength={60} value={edit.v.reporting_group} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, reporting_group: e.target.value } })} /></Field>
                            <Field label={t('fin.cat.order')} id="c-ord"><TextInput id="c-ord" inputMode="numeric" value={edit.v.sort_order} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, sort_order: e.target.value } })} /></Field>
                        </div>
                        <Field label={t('fin.cat.desc')} id="c-desc"><TextInput id="c-desc" maxLength={255} value={edit.v.description} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, description: e.target.value } })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setEdit(null)}>{t('fin.cancel')}</Button><Button type="submit" loading={busy}>{t('fin.confirm')}</Button></div>
                    </form>
                )}
            </Dialog>
        </>
    );
}

/** Cash, bank and mobile-banking accounts with derived balances. */
export function AccountsPage() {
    const { t, locale, toast } = useApp();
    const { o, error, loading, reload } = useOptions();
    const managed = (o?.companies ?? []).filter((c) => c.can_manage_accounts);
    const [edit, setEdit] = useState<{ id?: string; v: { company: string; branch: string; name: string; type: string; opening: string } } | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const open = (a?: FAccount) => { setErr(''); setEdit({ id: a?.id, v: { company: a?.company.id ?? (managed.length === 1 ? managed[0].id : ''), branch: a?.branch?.id ?? '', name: a?.name ?? '', type: a?.type ?? 'cash', opening: a?.opening ?? '' } }); };
    const save = async () => {
        if (!edit) return;
        setBusy(true); setErr('');
        try {
            const v = edit.v; const body = { name: v.name, type: v.type, branch: v.branch || null, opening: v.opening.trim() || null };
            if (edit.id) await api('PUT', `/finance/accounts/${edit.id}`, body); else await api('POST', '/finance/accounts', { ...body, company: v.company });
            toast('success', t('fin.done')); setEdit(null); reload();
        } catch (e) { setErr(apiFail(e, t('fin.f.fail'))); } finally { setBusy(false); }
    };
    const archive = async (a: FAccount) => { try { await api('PUT', `/finance/accounts/${a.id}`, { status: a.status === 'active' ? 'archived' : 'active' }); reload(); } catch (e) { toast('error', apiFail(e, t('fin.f.fail'))); } };
    const rows = o?.accounts ?? [];
    const branches = (o?.branches ?? []).filter((b) => b.company === edit?.v.company);
    return (
        <>
            <PageHeader title={t('fin.acc.title')} description={t('fin.acc.sub')} actions={managed.length > 0 ? <Button onClick={() => open()} data-testid="add-account">{t('fin.acc.add')}</Button> : undefined} />
            <p className="mb-3 text-xs text-muted">{t('fin.acc.note')}</p>
            {error && !o && <Card><ErrorState onRetry={reload} title={t('fin.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('fin.acc.title')} loading={loading && !o} rows={rows} rowKey={(r) => r.id} pageSize={50} empty={{ title: t('fin.acc.none'), icon: 'log' }}
                    columns={[
                        { key: 'n', header: t('fin.acc.name'), render: (r) => <span className="font-medium">{nm(r, locale)}</span> },
                        { key: 's', header: t('fin.f.sector'), render: (r) => <span>{nm(r.company, locale)}{r.branch && <span className="block text-xs text-muted">{nm(r.branch, locale)}</span>}</span> },
                        { key: 't', header: t('fin.acc.type'), render: (r) => t(`fin.acc.type.${r.type}` as MessageKey) },
                        { key: 'b', header: t('fin.acc.balance'), className: 'text-right', render: (r) => <Taka v={r.balance} /> },
                        { key: 'st', header: t('fin.col.post'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{t(r.status === 'active' ? 'fin.cat.active' : 'fin.cat.archived')}</StatusBadge> },
                        { key: 'x', header: '', render: (r) => managed.find((m) => m.id === r.company.id) ? <span className="flex justify-end gap-1.5"><Button variant="secondary" onClick={() => open(r)}>{t('fin.cat.edit')}</Button><Button variant="secondary" onClick={() => void archive(r)}>{t(r.status === 'active' ? 'fin.cat.archive' : 'fin.cat.restore')}</Button></span> : null },
                    ]} />
            </Card>
            <Dialog open={!!edit} title={t(edit?.id ? 'fin.cat.edit' : 'fin.acc.add')} onClose={() => setEdit(null)}>
                {edit && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        {!edit.id && <Field label={t('fin.f.sector')} id="a-co"><SelectInput id="a-co" value={edit.v.company} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, company: e.target.value, branch: '' } })}><option value="">—</option>{managed.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>}
                        {branches.length > 0 && <Field label={t('fin.f.branch')} id="a-br"><SelectInput id="a-br" value={edit.v.branch} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, branch: e.target.value } })}><option value="">{t('fin.f.noBranch')}</option>{branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></Field>}
                        <Field label={t('fin.acc.name')} id="a-name"><TextInput id="a-name" maxLength={80} value={edit.v.name} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, name: e.target.value } })} /></Field>
                        <Field label={t('fin.acc.type')} id="a-type"><SelectInput id="a-type" value={edit.v.type} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, type: e.target.value } })}>{(o?.account_types ?? []).map((x) => <option key={x} value={x}>{t(`fin.acc.type.${x}` as MessageKey)}</option>)}</SelectInput></Field>
                        <Field label={t('fin.acc.opening')} id="a-open" hint={edit.id ? t('fin.acc.openingLocked') : undefined}><TextInput id="a-open" inputMode="decimal" value={edit.v.opening} onChange={(e) => setEdit({ ...edit, v: { ...edit.v, opening: e.target.value } })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setEdit(null)}>{t('fin.cancel')}</Button><Button type="submit" loading={busy}>{t('fin.confirm')}</Button></div>
                    </form>
                )}
            </Dialog>
        </>
    );
}

type Rec = { id: string; title: string; payee: string | null; amount: string; frequency: string; next_due: string; status: string; company: string; branch: string | null; category: { uuid: string; name: string; name_bn: string | null } | null; account: { uuid: string; name: string } | null };

/** Recurring expense templates: reminders that create drafts only. */
export function RecurringPage() {
    const { t, locale, toast } = useApp();
    const { o, reload: reloadO } = useOptions();
    const list = useFetch<{ data: Rec[] }>('/finance/recurring-expenses', []);
    const managed = (o?.companies ?? []).filter((c) => c.can_manage_recurring);
    const [edit, setEdit] = useState<{ company: string; branch: string; title: string; payee: string; amount: string; frequency: string; next_due: string; category_id: string; account_id: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const open = () => { setErr(''); setEdit({ company: managed.length === 1 ? managed[0].id : '', branch: '', title: '', payee: '', amount: '', frequency: 'monthly', next_due: today(), category_id: '', account_id: '' }); };
    const save = async () => {
        if (!edit) return;
        setBusy(true); setErr('');
        try { await api('POST', '/finance/recurring-expenses', { ...edit, branch: edit.branch || null, payee: edit.payee || null, account_id: edit.account_id || null }); toast('success', t('fin.done')); setEdit(null); list.reload(); reloadO(); } catch (e) { setErr(apiFail(e, t('fin.f.fail'))); } finally { setBusy(false); }
    };
    const generate = async () => { try { const r = await api<{ data: { drafts_created: number } }>('POST', '/finance/recurring-expenses/generate'); toast('success', t('fin.rec.generated', { n: r.data.drafts_created })); list.reload(); } catch (e) { toast('error', apiFail(e, t('fin.f.fail'))); } };
    const toggle = async (r: Rec) => { try { await api('PUT', `/finance/recurring-expenses/${r.id}`, { status: r.status === 'active' ? 'paused' : 'active' }); list.reload(); } catch (e) { toast('error', apiFail(e, t('fin.f.fail'))); } };
    const cats = (o?.categories ?? []).filter((c) => c.kind === 'expense' && c.company === edit?.company && c.status === 'active' && !c.parent);
    const accs = (o?.accounts ?? []).filter((a) => a.company.id === edit?.company && a.status === 'active');
    const branches = (o?.branches ?? []).filter((b) => b.company === edit?.company);
    const rows = list.data?.data ?? [];
    return (
        <>
            <PageHeader title={t('fin.rec.title')} description={t('fin.rec.sub')} actions={managed.length > 0 ? (<><Button variant="secondary" onClick={() => void generate()} data-testid="rec-generate">{t('fin.rec.generate')}</Button><Button onClick={open} data-testid="add-recurring">{t('fin.rec.add')}</Button></>) : undefined} />
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('fin.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('fin.rec.title')} loading={list.loading && !list.data} rows={rows} rowKey={(r) => r.id} pageSize={50} empty={{ title: t('fin.rec.none'), icon: 'log' }}
                    columns={[
                        { key: 't', header: t('fin.rec.titleF'), render: (r) => <span className="font-medium">{r.title}{r.payee && <span className="block text-xs text-muted">{r.payee}</span>}</span> },
                        { key: 'c', header: t('fin.col.category'), render: (r) => (r.category ? nm({ name: r.category.name, name_bn: r.category.name_bn }, locale) : '—') },
                        { key: 'a', header: t('fin.col.amount'), className: 'text-right', render: (r) => <Taka v={r.amount} /> },
                        { key: 'f', header: t('fin.rec.freq'), render: (r) => t(`fin.freq.${r.frequency}` as MessageKey) },
                        { key: 'd', header: t('fin.rec.next'), render: (r) => r.next_due },
                        { key: 's', header: t('fin.col.post'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{r.status === 'active' ? t('fin.cat.active') : t('fin.rec.pause')}</StatusBadge> },
                        { key: 'x', header: '', render: (r) => managed.find((m) => m.id === r.company) ? <Button variant="secondary" onClick={() => void toggle(r)}>{t(r.status === 'active' ? 'fin.rec.pause' : 'fin.rec.resume')}</Button> : null },
                    ]} />
            </Card>
            <Dialog open={!!edit} title={t('fin.rec.add')} onClose={() => setEdit(null)}>
                {edit && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        <Field label={t('fin.f.sector')} id="r-co"><SelectInput id="r-co" value={edit.company} onChange={(e) => setEdit({ ...edit, company: e.target.value, branch: '', category_id: '', account_id: '' })}><option value="">—</option>{managed.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                        {branches.length > 0 && <Field label={t('fin.f.branch')} id="r-br"><SelectInput id="r-br" value={edit.branch} onChange={(e) => setEdit({ ...edit, branch: e.target.value })}><option value="">{t('fin.f.noBranch')}</option>{branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></Field>}
                        <Field label={t('fin.rec.titleF')} id="r-title"><TextInput id="r-title" maxLength={120} value={edit.title} onChange={(e) => setEdit({ ...edit, title: e.target.value })} /></Field>
                        <Field label={t('fin.f.category')} id="r-cat"><SelectInput id="r-cat" value={edit.category_id} onChange={(e) => setEdit({ ...edit, category_id: e.target.value })}><option value="">—</option>{cats.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                        <Field label={t('fin.f.account')} id="r-acc"><SelectInput id="r-acc" value={edit.account_id} onChange={(e) => setEdit({ ...edit, account_id: e.target.value })}><option value="">—</option>{accs.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)}</option>)}</SelectInput></Field>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label={t('fin.f.amount')} id="r-amt"><TextInput id="r-amt" inputMode="decimal" value={edit.amount} onChange={(e) => setEdit({ ...edit, amount: e.target.value })} /></Field>
                            <Field label={t('fin.rec.freq')} id="r-freq"><SelectInput id="r-freq" value={edit.frequency} onChange={(e) => setEdit({ ...edit, frequency: e.target.value })}>{(o?.frequencies ?? []).map((x) => <option key={x} value={x}>{t(`fin.freq.${x}` as MessageKey)}</option>)}</SelectInput></Field>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <Field label={t('fin.rec.next')} id="r-next"><DateInput id="r-next" value={edit.next_due} onChange={(e) => setEdit({ ...edit, next_due: e.target.value })} /></Field>
                            <Field label={t('fin.f.payee')} id="r-payee"><TextInput id="r-payee" maxLength={120} value={edit.payee} onChange={(e) => setEdit({ ...edit, payee: e.target.value })} /></Field>
                        </div>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setEdit(null)}>{t('fin.cancel')}</Button><Button type="submit" loading={busy}>{t('fin.confirm')}</Button></div>
                    </form>
                )}
            </Dialog>
        </>
    );
}
