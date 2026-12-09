import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, CompanyPicker, nm, useEduScope, type Page } from './kit';

type Cat = { id: string; code: string; name: string; name_bn: string | null; sort_order: number; status: string; courses: number };
const blank = { name: '', name_bn: '', code: '', sort_order: '0', status: 'active' };

export default function EduCategoriesPage() {
    const { t, locale, toast } = useApp();
    const sc = useEduScope();
    const [q, setQ] = useState(''); const [archived, setArchived] = useState(false);
    const qs = new URLSearchParams({ company: sc.company?.id ?? '', per_page: '100', ...(q ? { q } : {}), ...(archived ? { status: 'archived' } : {}) }).toString();
    const list = useFetch<Page<Cat>>(sc.company ? `/education/categories?${qs}` : null, [qs]);
    const [form, setForm] = useState<{ id: string | null; v: typeof blank } | null>(null);
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const manage = !!sc.company?.can_manage_categories;
    const set = (k: keyof typeof blank, v: string) => setForm((f) => (f ? { ...f, v: { ...f.v, [k]: v } } : f));

    const save = async () => {
        if (!form || !sc.company) return;
        setBusy(true); setErr('');
        try {
            const body = { ...form.v, sort_order: Number(form.v.sort_order || 0), code: form.v.code || undefined, name_bn: form.v.name_bn || null };
            if (form.id) await api('PUT', `/education/categories/${form.id}`, body); else await api('POST', '/education/categories', { ...body, company: sc.company.id });
            toast('success', t('edu.saved')); setForm(null); list.reload(); sc.reload();
        } catch (e) { setErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); }
    };
    const toggle = async (c: Cat) => {
        try { await api('POST', `/education/categories/${c.id}/${c.status === 'archived' ? 'restore' : 'archive'}`, {}); toast('success', t('edu.saved')); list.reload(); sc.reload(); } catch (e) { toast('error', apiFail(e, t('edu.failed'))); }
    };

    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    return (
        <>
            <PageHeader title={t('edu.cat.title')} description={t('edu.cat.sub')} actions={manage ? <Button onClick={() => { setErr(''); setForm({ id: null, v: { ...blank } }); }} data-testid="add-category">{t('edu.cat.add')}</Button> : undefined} />
            <div className="ov-bar mb-4" role="search"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={sc.company?.id ?? ''} onChange={sc.setCompany} />
                <label className="ov-field ov-inline flex-1">{t('edu.f.search')}<TextInput value={q} onChange={(e) => setQ(e.target.value)} /></label>
                <label className="ov-field ov-inline"><input type="checkbox" checked={archived} onChange={(e) => setArchived(e.target.checked)} /> {t('edu.showArchived')}</label>
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('edu.cat.title')} loading={(list.loading && !list.data) || sc.loading} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('edu.none'), icon: 'layers' }}
                    columns={[
                        { key: 'c', header: t('edu.col.code'), render: (r) => r.code },
                        { key: 'n', header: t('edu.col.name'), render: (r) => <span className="font-medium">{nm(r, locale)}</span> },
                        { key: 'k', header: t('edu.col.courses'), className: 'text-right', render: (r) => r.courses },
                        { key: 's', header: t('edu.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : r.status === 'archived' ? 'neutral' : 'warning'}>{t(`edu.status.${r.status}` as MessageKey)}</StatusBadge> },
                        { key: 'x', header: '', render: (r) => manage ? (
                            <span className="flex gap-3 text-sm">
                                {r.status !== 'archived' && <button type="button" className="text-link hover:underline" onClick={() => { setErr(''); setForm({ id: r.id, v: { name: r.name, name_bn: r.name_bn ?? '', code: r.code, sort_order: String(r.sort_order), status: r.status } }); }}>{t('edu.edit')}</button>}
                                <button type="button" className="text-link hover:underline" onClick={() => void toggle(r)}>{r.status === 'archived' ? t('edu.restore') : t('edu.archive')}</button>
                            </span>) : null },
                    ]} />
            </Card>
            <Dialog open={!!form} title={form?.id ? t('edu.cat.edit') : t('edu.cat.add')} onClose={() => setForm(null)}>
                {form && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        <Field label={t('edu.f.name')} id="c-n"><TextInput id="c-n" required value={form.v.name} onChange={(e) => set('name', e.target.value)} /></Field>
                        <Field label={t('edu.f.nameBn')} id="c-nb"><TextInput id="c-nb" value={form.v.name_bn} onChange={(e) => set('name_bn', e.target.value)} /></Field>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('edu.f.code')} id="c-c" hint={t('edu.f.codeHint')}><TextInput id="c-c" value={form.v.code} onChange={(e) => set('code', e.target.value)} /></Field>
                            <Field label={t('edu.f.order')} id="c-o"><TextInput id="c-o" inputMode="numeric" value={form.v.sort_order} onChange={(e) => set('sort_order', e.target.value.replace(/\D/g, ''))} /></Field>
                        </div>
                        <Field label={t('edu.f.status')} id="c-s"><SelectInput id="c-s" value={form.v.status} onChange={(e) => set('status', e.target.value)}><option value="active">{t('edu.status.active')}</option><option value="inactive">{t('edu.status.inactive')}</option></SelectInput></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setForm(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="save-category">{t('common.save')}</Button></div>
                    </form>
                )}
            </Dialog>
        </>
    );
}
