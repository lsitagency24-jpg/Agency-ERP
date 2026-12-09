import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog, Taka } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, CompanyPicker, nm, useEduScope, type Page, type Ref } from './kit';

type Course = { id: string; code: string; name: string; name_bn: string | null; fee: string; duration_value: number | null; duration_unit: string | null; total_classes: number | null; status: string;
    all_branches: boolean; branches: Ref[]; category: Ref | null; batches: number; description?: string | null };
const blank = { name: '', name_bn: '', code: '', category_id: '', description: '', duration_value: '', duration_unit: 'months', total_classes: '', fee: '', all_branches: true, branches: [] as string[], status: 'active' };

export default function EduCoursesPage() {
    const { t, locale, toast } = useApp();
    const sc = useEduScope();
    const [q, setQ] = useState(''); const [cat, setCat] = useState(''); const [archived, setArchived] = useState(false);
    const qs = new URLSearchParams({ company: sc.company?.id ?? '', per_page: '100', ...(q ? { q } : {}), ...(cat ? { category: cat } : {}), ...(archived ? { status: 'archived' } : {}) }).toString();
    const list = useFetch<Page<Course>>(sc.company ? `/education/courses?${qs}` : null, [qs]);
    const [form, setForm] = useState<{ id: string | null; v: typeof blank } | null>(null);
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const manage = !!sc.company?.can_manage_courses;
    const [nc, setNc] = useState<string | null>(null); const [ncErr, setNcErr] = useState('');
    const addCategory = async () => {
        if (!sc.company || !nc?.trim()) { setNcErr(t('edu.cat.nameNeeded')); return; }
        setBusy(true); setNcErr('');
        try {
            const r = await api<{ data: { id: string } }>('POST', '/education/categories', { company: sc.company.id, name: nc.trim() });
            await sc.reload(); set('category_id', r.data.id); setNc(null); toast('success', t('edu.saved'));
        } catch (e) { setNcErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); }
    };
    const set = <K extends keyof typeof blank>(k: K, v: (typeof blank)[K]) => setForm((f) => (f ? { ...f, v: { ...f.v, [k]: v } } : f));

    const open = async (id: string | null) => {
        setErr('');
        if (!id) { setForm({ id: null, v: { ...blank, category_id: sc.company?.categories[0]?.id ?? '' } }); return; }
        try {
            const c = (await api<{ data: Course }>('GET', `/education/courses/${id}`)).data;
            setForm({ id, v: { name: c.name, name_bn: c.name_bn ?? '', code: c.code, category_id: c.category?.id ?? '', description: c.description ?? '', duration_value: c.duration_value ? String(c.duration_value) : '', duration_unit: c.duration_unit ?? 'months',
                total_classes: c.total_classes ? String(c.total_classes) : '', fee: c.fee, all_branches: c.all_branches, branches: c.branches.map((b) => b.id), status: c.status } });
        } catch (e) { toast('error', apiFail(e, t('edu.loadError'))); }
    };
    const save = async () => {
        if (!form || !sc.company) return;
        setBusy(true); setErr('');
        try {
            const v = form.v;
            const body = { ...v, name_bn: v.name_bn || null, description: v.description || null, duration_value: v.duration_value || null, duration_unit: v.duration_value ? v.duration_unit : null, total_classes: v.total_classes || null, branches: v.all_branches ? [] : v.branches };
            if (form.id) await api('PUT', `/education/courses/${form.id}`, body); else await api('POST', '/education/courses', { ...body, company: sc.company.id });
            toast('success', t('edu.saved')); setForm(null); list.reload(); sc.reload();
        } catch (e) { setErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); }
    };
    const toggle = async (c: Course) => {
        try { await api('POST', `/education/courses/${c.id}/${c.status === 'archived' ? 'restore' : 'archive'}`, {}); toast('success', t('edu.saved')); list.reload(); sc.reload(); } catch (e) { toast('error', apiFail(e, t('edu.failed'))); }
    };

    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    return (
        <>
            <PageHeader title={t('edu.course.title')} description={t('edu.course.sub')} actions={manage ? <Button onClick={() => void open(null)} data-testid="add-course">{t('edu.course.add')}</Button> : undefined} />
            <div className="ov-bar mb-4" role="search"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={sc.company?.id ?? ''} onChange={sc.setCompany} />
                <label className="ov-field ov-inline flex-1">{t('edu.f.search')}<TextInput value={q} onChange={(e) => setQ(e.target.value)} /></label>
                <label className="ov-field ov-inline">{t('edu.f.category')}<SelectInput value={cat} onChange={(e) => setCat(e.target.value)}><option value="">{t('edu.f.all')}</option>{(sc.company?.categories ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline"><input type="checkbox" checked={archived} onChange={(e) => setArchived(e.target.checked)} /> {t('edu.showArchived')}</label>
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('edu.course.title')} loading={(list.loading && !list.data) || sc.loading} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('edu.none'), icon: 'layers' }}
                    columns={[
                        { key: 'c', header: t('edu.col.code'), render: (r) => r.code },
                        { key: 'n', header: t('edu.col.name'), render: (r) => <span className="font-medium">{nm(r, locale)}</span> },
                        { key: 'k', header: t('edu.col.category'), render: (r) => (r.category ? nm(r.category, locale) : '—') },
                        { key: 'd', header: t('edu.col.duration'), render: (r) => (r.duration_value ? `${r.duration_value} ${t(`edu.unit.${r.duration_unit}` as MessageKey)}` : '—') },
                        { key: 'f', header: t('edu.col.fee'), className: 'text-right', render: (r) => <Taka v={r.fee} /> },
                        { key: 'b', header: t('edu.col.batches'), className: 'text-right', render: (r) => r.batches },
                        { key: 's', header: t('edu.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : r.status === 'archived' ? 'neutral' : 'warning'}>{t(`edu.status.${r.status}` as MessageKey)}</StatusBadge> },
                        { key: 'x', header: '', render: (r) => manage ? (
                            <span className="flex gap-3 text-sm">
                                {r.status !== 'archived' && <button type="button" className="text-link hover:underline" onClick={() => void open(r.id)}>{t('edu.edit')}</button>}
                                <button type="button" className="text-link hover:underline" onClick={() => void toggle(r)}>{r.status === 'archived' ? t('edu.restore') : t('edu.archive')}</button>
                            </span>) : null },
                    ]} />
            </Card>
            <Dialog open={!!form} title={form?.id ? t('edu.course.edit') : t('edu.course.add')} onClose={() => setForm(null)}>
                {form && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        <Field label={t('edu.f.name')} id="k-n"><TextInput id="k-n" required value={form.v.name} onChange={(e) => set('name', e.target.value)} /></Field>
                        <Field label={t('edu.f.nameBn')} id="k-nb"><TextInput id="k-nb" value={form.v.name_bn} onChange={(e) => set('name_bn', e.target.value)} /></Field>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {form.id ? <Field label={t('edu.f.code')} id="k-c"><TextInput id="k-c" required value={form.v.code} onChange={(e) => set('code', e.target.value)} /></Field> : <p className="self-end text-xs text-muted" data-testid="auto-code">{t('edu.f.codeAuto')}</p>}
                            <div>
                                <Field label={t('edu.f.category')} id="k-k"><SelectInput id="k-k" value={form.v.category_id} onChange={(e) => set('category_id', e.target.value)}>{(sc.company?.categories ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                                {sc.company?.can_manage_categories && (nc === null
                                    ? <button type="button" className="mt-1 text-xs text-link hover:underline" onClick={() => { setNc(''); setNcErr(''); }} data-testid="add-category">{t('edu.cat.addInline')}</button>
                                    : <div className="mt-1 flex gap-2"><TextInput aria-label={t('edu.f.name')} value={nc} onChange={(e) => setNc(e.target.value)} data-testid="new-category-name" /><Button type="button" variant="secondary" loading={busy} onClick={() => void addCategory()} data-testid="save-category">{t('common.save')}</Button></div>)}
                                {ncErr && <p role="alert" className="mt-1 text-xs text-danger-fg">{ncErr}</p>}
                            </div>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Field label={t('edu.f.duration')} id="k-d"><TextInput id="k-d" inputMode="numeric" value={form.v.duration_value} onChange={(e) => set('duration_value', e.target.value.replace(/\D/g, ''))} /></Field>
                            <Field label={t('edu.f.unit')} id="k-u"><SelectInput id="k-u" value={form.v.duration_unit} onChange={(e) => set('duration_unit', e.target.value)}>{['days', 'weeks', 'months', 'hours'].map((u) => <option key={u} value={u}>{t(`edu.unit.${u}` as MessageKey)}</option>)}</SelectInput></Field>
                            <Field label={t('edu.f.classes')} id="k-t"><TextInput id="k-t" inputMode="numeric" value={form.v.total_classes} onChange={(e) => set('total_classes', e.target.value.replace(/\D/g, ''))} /></Field>
                        </div>
                        <Field label={t('edu.f.fee')} id="k-f"><TextInput id="k-f" inputMode="decimal" value={form.v.fee} onChange={(e) => set('fee', e.target.value.replace(/[^\d.]/g, ''))} /></Field>
                        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.v.all_branches} onChange={(e) => set('all_branches', e.target.checked)} /> {t('edu.f.allBranches')}</label>
                        {!form.v.all_branches && (
                            <fieldset className="space-y-1 text-sm"><legend className="mb-1 font-medium">{t('edu.f.branches')}</legend>
                                {(sc.company?.branches ?? []).map((b) => <label key={b.id} className="flex items-center gap-2"><input type="checkbox" checked={form.v.branches.includes(b.id)} onChange={(e) => set('branches', e.target.checked ? [...form.v.branches, b.id] : form.v.branches.filter((x) => x !== b.id))} /> {nm(b, locale)}</label>)}
                            </fieldset>
                        )}
                        <Field label={t('edu.f.description')} id="k-ds"><TextArea id="k-ds" value={form.v.description} onChange={(e) => set('description', e.target.value)} /></Field>
                        <Field label={t('edu.f.status')} id="k-s"><SelectInput id="k-s" value={form.v.status} onChange={(e) => set('status', e.target.value)}><option value="active">{t('edu.status.active')}</option><option value="inactive">{t('edu.status.inactive')}</option></SelectInput></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setForm(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="save-course">{t('common.save')}</Button></div>
                    </form>
                )}
            </Dialog>
        </>
    );
}
