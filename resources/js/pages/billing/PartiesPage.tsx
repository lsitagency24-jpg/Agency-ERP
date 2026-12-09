import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog, Taka } from '../accounts/shared';
import type { FOptions } from '../finance/kit';
import { apiFail, nm, type BillOpts, type Page, type Party } from './kit';

type Stmt = { data: { party: Party; rows: { date: string; type: string; ref: string; debit: string; credit: string; balance: string }[]; closing_balance: string; note: string } };
const blank = { company: '', branch: '', type: 'customer', name: '', name_bn: '', phone: '', email: '', address: '', organization: '', notes: '' };

export default function PartiesPage() {
    const { t, locale, toast } = useApp();
    const [q, setQ] = useState(''); const [archived, setArchived] = useState(false); const [page, setPage] = useState(1);
    const qs = new URLSearchParams({ page: String(page), ...(q ? { q } : {}), ...(archived ? { status: 'archived' } : {}) }).toString();
    const list = useFetch<Page<Party>>(`/finance/parties?${qs}`, []);
    const opt = useFetch<BillOpts>('/finance/billing/options', []);
    const fopt = useFetch<{ data: FOptions }>('/finance/options', []);
    const [form, setForm] = useState<{ id: string | null; v: typeof blank } | null>(null);
    const [dup, setDup] = useState(false); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const [stmt, setStmt] = useState<string | null>(null);
    const st = useFetch<Stmt>(stmt ? `/finance/parties/${stmt}/statement` : null, [stmt]);
    const manage = (opt.data?.data.companies ?? []).filter((c) => c.can_manage_parties);
    const companies = (fopt.data?.data.companies ?? []).filter((c) => manage.some((m) => m.id === c.id));
    const branches = (fopt.data?.data.branches ?? []).filter((b) => form && b.company === form.v.company);

    const save = async (force = false) => {
        if (!form) return;
        setBusy(true); setErr('');
        try {
            const v = Object.fromEntries(Object.entries(form.v).map(([k, x]) => [k, x === '' ? null : x]));
            if (form.id) await api('PUT', `/finance/parties/${form.id}`, { ...v, force }); else await api('POST', '/finance/parties', { ...v, force });
            toast('success', t('bil.saved')); setForm(null); setDup(false); list.reload();
        } catch (e) {
            if (e instanceof ApiError && e.code === 'duplicate_party') setDup(true); else setErr(apiFail(e, t('bil.failed')));
        } finally { setBusy(false); }
    };
    const toggle = async (p: Party) => {
        try { await api('POST', `/finance/parties/${p.id}/${p.status === 'active' ? 'archive' : 'restore'}`, {}); toast('success', t('bil.saved')); list.reload(); } catch (e) { toast('error', apiFail(e, t('bil.failed'))); }
    };
    const set = (k: keyof typeof blank, v: string) => setForm((f) => (f ? { ...f, v: { ...f.v, [k]: v } } : f));
    const rows = list.data?.data ?? [];

    return (
        <>
            <PageHeader title={t('bil.parties.title')} description={t('bil.parties.sub')} actions={manage.length > 0 ? <Button onClick={() => { setErr(''); setDup(false); setForm({ id: null, v: { ...blank, company: manage[0].id } }); }} data-testid="add-party">{t('bil.addParty')}</Button> : undefined} />
            <div className="ov-bar mb-4" role="search"><div className="ov-bar-row">
                <label className="ov-field ov-inline flex-1">{t('bil.f.search')}<TextInput value={q} onChange={(e) => { setPage(1); setQ(e.target.value); }} /></label>
                <label className="ov-field ov-inline"><input type="checkbox" checked={archived} onChange={(e) => { setPage(1); setArchived(e.target.checked); }} /> {t('bil.f.showArchived')}</label>
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('bil.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('bil.parties.title')} loading={list.loading && !list.data} rows={rows} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('bil.none'), icon: 'users' }}
                    columns={[
                        { key: 'c', header: t('bil.col.code'), render: (r) => r.code },
                        { key: 'n', header: t('bil.col.name'), render: (r) => <button type="button" className="font-medium text-link hover:underline" onClick={() => setStmt(r.id)}>{nm(r, locale)}<span className="block text-xs text-muted">{nm(r.company, locale)}</span></button> },
                        { key: 'p', header: t('bil.col.phone'), render: (r) => r.phone ?? '—' },
                        { key: 'i', header: t('bil.col.invoiced'), className: 'text-right', render: (r) => <Taka v={r.balances?.invoiced} /> },
                        { key: 'pd', header: t('bil.col.paid'), className: 'text-right', render: (r) => <Taka v={r.balances?.paid} /> },
                        { key: 'o', header: t('bil.col.outstanding'), className: 'text-right', render: (r) => <Taka v={r.balances?.outstanding} /> },
                        { key: 'a', header: t('bil.col.advance'), className: 'text-right', render: (r) => <Taka v={r.balances?.advance} /> },
                        { key: 'x', header: '', render: (r) => manage.some((m) => m.id === r.company.id) ? (
                            <span className="flex gap-2 text-sm">
                                <button type="button" className="text-link hover:underline" onClick={() => { setErr(''); setDup(false); setForm({ id: r.id, v: { company: r.company.id, branch: r.branch?.id ?? '', type: r.type, name: r.name, name_bn: r.name_bn ?? '', phone: r.phone ?? '', email: r.email ?? '', address: r.address ?? '', organization: r.organization ?? '', notes: r.notes ?? '' } }); }}>{t('bil.editParty')}</button>
                                <button type="button" className="text-link hover:underline" onClick={() => toggle(r)}>{r.status === 'active' ? t('bil.archive') : t('bil.restore')}</button>
                            </span>) : null },
                    ]} />
            </Card>
            {list.data && list.data.meta.last_page > 1 && <div className="mt-3 flex items-center justify-end gap-2 text-sm"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span>{page} / {list.data.meta.last_page}</span><Button variant="secondary" disabled={page >= list.data.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></div>}

            <Dialog open={!!form} title={form?.id ? t('bil.editParty') : t('bil.addParty')} onClose={() => setForm(null)}>
                {form && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(false); }}>
                        {!form.id && <Field label={t('bil.f.company')} id="p-co"><SelectInput id="p-co" value={form.v.company} onChange={(e) => { set('company', e.target.value); set('branch', ''); }}>{companies.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>}
                        {!form.id && branches.length > 0 && <Field label={t('bil.f.branch')} id="p-br"><SelectInput id="p-br" value={form.v.branch} onChange={(e) => set('branch', e.target.value)}><option value="">—</option>{branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></Field>}
                        <Field label={t('bil.f.name')} id="p-name"><TextInput id="p-name" required value={form.v.name} onChange={(e) => set('name', e.target.value)} /></Field>
                        <Field label={t('bil.f.nameBn')} id="p-nbn"><TextInput id="p-nbn" value={form.v.name_bn} onChange={(e) => set('name_bn', e.target.value)} /></Field>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('bil.f.phone')} id="p-ph"><TextInput id="p-ph" value={form.v.phone} onChange={(e) => set('phone', e.target.value)} /></Field>
                            <Field label={t('bil.f.email')} id="p-em"><TextInput id="p-em" type="email" value={form.v.email} onChange={(e) => set('email', e.target.value)} /></Field>
                        </div>
                        <Field label={t('bil.f.org')} id="p-org"><TextInput id="p-org" value={form.v.organization} onChange={(e) => set('organization', e.target.value)} /></Field>
                        <Field label={t('bil.f.address')} id="p-ad"><TextInput id="p-ad" value={form.v.address} onChange={(e) => set('address', e.target.value)} /></Field>
                        <Field label={t('bil.f.notes')} id="p-no"><TextArea id="p-no" value={form.v.notes} onChange={(e) => set('notes', e.target.value)} /></Field>
                        {dup && <p role="alert" className="rounded-md border border-warning-fg p-2 text-sm" data-testid="dup-warning"><strong>{t('bil.dupTitle')}</strong> {t('bil.dupBody')} <Button type="button" variant="secondary" onClick={() => void save(true)}>{t('bil.saveAnyway')}</Button></p>}
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setForm(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="save-party">{t('common.save')}</Button></div>
                    </form>
                )}
            </Dialog>

            <Dialog open={!!stmt} title={t('bil.statement')} onClose={() => setStmt(null)}>
                {st.loading && <p role="status" className="text-sm text-muted">{t('common.loading')}</p>}
                {st.error && <ErrorState onRetry={st.reload} title={t('bil.loadError')} />}
                {st.data && (
                    <div className="space-y-3" data-testid="statement">
                        <p className="font-medium">{nm(st.data.data.party, locale)} · {st.data.data.party.code}</p>
                        {st.data.data.rows.length === 0 ? <p className="text-sm text-muted">{t('bil.none')}</p> : (
                            <table className="w-full text-sm"><thead><tr className="text-left text-muted"><th>{t('bil.col.date')}</th><th>#</th><th className="text-right">{t('bil.debit')}</th><th className="text-right">{t('bil.credit')}</th><th className="text-right">{t('bil.balance')}</th></tr></thead>
                                <tbody>{st.data.data.rows.map((r, i) => <tr key={i}><td>{r.date}</td><td>{r.ref}</td><td className="text-right"><Taka v={r.debit} /></td><td className="text-right"><Taka v={r.credit} /></td><td className="text-right"><Taka v={r.balance} /></td></tr>)}</tbody></table>
                        )}
                        <p className="text-sm">{t('bil.balance')}: <strong><Taka v={st.data.data.closing_balance} /></strong></p>
                        <p className="text-xs text-muted">{t('bil.statementNote')}</p>
                        <div className="flex justify-end"><Button variant="secondary" onClick={() => setStmt(null)}>{t('bil.close')}</Button></div>
                    </div>
                )}
            </Dialog>
        </>
    );
}
