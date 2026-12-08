import { DeleteDialog, type DeleteTarget } from '@/components/DeleteDialog';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { DataTable } from '@/components/DataTable';
import { FormDialog, RowActions } from '@/components/org';
import { EmptyState, ErrorState, TableSkeleton } from '@/components/States';
import { Icon } from '@/components/Icons';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';

type Row = { id: string; name: string; name_bn: string | null; status: 'active' | 'archived'; employees: number; company: { id: string; name: string; code: string } | null };

/** Departments and designations are the same shape: company-scoped, archive keeps history. */
export default function LookupPage({ kind }: { kind: 'departments' | 'designations' }) {
    const { t, locale, me, can, toast } = useApp();
    const [company, setCompany] = useState('');
    const [archived, setArchived] = useState(false);
    const qs = new URLSearchParams();
    if (company) qs.set('company', company);
    if (archived) qs.set('include_archived', '1');
    const list = useFetch<{ data: Row[] }>(`/${kind}?${qs}`);
    const manage = can(kind === 'departments' ? 'workforce.department.manage' : 'workforce.designation.manage');
    const [form, setForm] = useState<{ open: boolean; row: Row | null }>({ open: false, row: null });
    const [f, setF] = useState({ company_id: '', name: '', name_bn: '' });
    const [err, setErr] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [pending, setPending] = useState<{ row: Row; action: 'archive' | 'restore' } | null>(null);
    const [del, setDel] = useState<DeleteTarget | null>(null);
    const k = kind === 'departments' ? 'dept' : 'desig';

    const open = (row: Row | null) => { setErr({}); setF(row ? { company_id: row.company?.id ?? '', name: row.name, name_bn: row.name_bn ?? '' } : { company_id: company, name: '', name_bn: '' }); setForm({ open: true, row }); };
    const save = async () => {
        const next: Record<string, string> = {};
        if (!form.row && !f.company_id) next.company_id = t('err.fieldRequired');
        if (!f.name.trim()) next.name = t('err.fieldRequired');
        setErr(next);
        if (Object.keys(next).length) return;
        setBusy(true);
        try {
            const body = { name: f.name.trim(), name_bn: f.name_bn.trim() || null };
            if (form.row) await api('PATCH', `/${kind}/${form.row.id}`, body); else await api('POST', `/${kind}`, { ...body, company_id: f.company_id });
            toast('success', t(`${k}.saved` as never));
            setForm({ open: false, row: null });
            list.reload();
        } catch (e) { if (e instanceof ApiError && e.code === 'duplicate') setErr({ name: e.message }); else toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };
    const run = async () => {
        if (!pending) return;
        setBusy(true);
        try { await api('POST', `/${kind}/${pending.row.id}/${pending.action}`); toast('success', t(pending.action === 'archive' ? 'bt.archived' : 'bt.restored')); setPending(null); list.reload(); }
        catch (e) { toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };

    return (
        <>
            <PageHeader title={t(`${k}.title` as never)} description={t(`${k}.desc` as never)} actions={manage && <Button onClick={() => open(null)}><Icon name="plus" size={16} />{t(`${k}.add` as never)}</Button>} />
            <Card>
                <div className="mb-3 flex flex-wrap items-center gap-3">
                    <div className="w-64"><SelectInput aria-label={t('user.company')} value={company} onChange={(e) => setCompany(e.target.value)}><option value="">{t('user.filter.anyCompany')}</option>{(me?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}</SelectInput></div>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={archived} onChange={(e) => setArchived(e.target.checked)} />{t('lookup.showArchived')}</label>
                </div>
                {list.loading && !list.data ? <TableSkeleton cols={4} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? <EmptyState title={t('org.empty')} icon="layers" /> : (
                    <DataTable caption={t(`${k}.title` as never)} rows={list.data.data} rowKey={(r) => r.id} pageSize={Number.MAX_SAFE_INTEGER} columns={[
                        { key: 'n', header: t('org.col.name'), render: (r) => <span className="font-medium">{localName(r, locale)}</span> },
                        { key: 'c', header: t('user.company'), render: (r) => (r.company ? r.company.name : '—') },
                        { key: 'e', header: t('lookup.employees'), className: 'tnum', render: (r) => formatNumber(r.employees, locale) },
                        { key: 's', header: t('org.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{r.status === 'active' ? t('common.active') : t('common.archived')}</StatusBadge> },
                        { key: 'a', header: t('org.col.actions'), className: 'w-16', render: (r) => manage ? (
                            <RowActions label={t('org.rowActions', { name: r.name })} items={[
                                { key: 'edit', label: t('org.edit'), icon: 'edit', onClick: () => open(r) },
                                r.status === 'active' ? { key: 'a', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => setPending({ row: r, action: 'archive' }) } : { key: 'r', label: t('org.restore'), icon: 'restore', onClick: () => setPending({ row: r, action: 'restore' }) },
                                ...(can('workforce.lookup.delete') ? [{ key: 'd', label: t('del.delete'), icon: 'trash', danger: true, onClick: () => setDel({ name: r.name, path: `/${kind}/${r.id}` }) }] : []),
                            ]} />) : null },
                    ]} />
                )}
            </Card>
            <FormDialog open={form.open} title={t(form.row ? 'org.edit' : (`${k}.add` as never))} onClose={() => setForm({ open: false, row: null })} footer={<><Button variant="secondary" onClick={() => setForm({ open: false, row: null })}>{t('common.cancel')}</Button><Button loading={busy} onClick={() => void save()}>{t('common.save')}</Button></>}>
                {!form.row && <Field label={`${t('user.company')} *`} id="l-co" error={err.company_id}><SelectInput id="l-co" value={f.company_id} onChange={(e) => setF({ ...f, company_id: e.target.value })} invalid={!!err.company_id}><option value="">{t('user.chooseCompany')}</option>{(me?.companies ?? []).filter((c) => c.status !== 'archived').map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}</SelectInput></Field>}
                <Field label={`${t('org.form.name')} *`} id="l-name" error={err.name}><TextInput id="l-name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} invalid={!!err.name} maxLength={100} /></Field>
                <Field label={t('org.form.nameBn')} id="l-bn" hint={t('org.form.optional')}><TextInput id="l-bn" lang="bn" value={f.name_bn} onChange={(e) => setF({ ...f, name_bn: e.target.value })} maxLength={100} /></Field>
            </FormDialog>
            <DeleteDialog target={del} onClose={() => setDel(null)} onDeleted={() => list.reload()} />
            <ConfirmDialog open={!!pending} busy={busy} danger={pending?.action === 'archive'} title={pending ? t(pending.action === 'archive' ? 'bt.confirm.archive.title' : 'bt.confirm.restore.title', { name: pending.row.name }) : ''}
                body={t('lookup.archiveBody')} confirmLabel={pending ? t(pending.action === 'archive' ? 'org.archive' : 'org.restore') : ''} onConfirm={() => void run()} onCancel={() => setPending(null)} />
        </>
    );
}
