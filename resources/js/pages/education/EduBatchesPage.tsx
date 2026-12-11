import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Dialog } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, CompanyPicker, nm, useEduScope, type Page, type Ref } from './kit';

type Batch = { id: string; code: string; name: string; status: string; start_date: string; expected_end_date: string | null; class_days: string[]; class_time_start: string | null; class_time_end: string | null; capacity: number | null;
    course: Ref | null; branch: Ref | null; instructor: Ref | null };
const blank = { name: '', code: '', branch: '', course: '', instructor_id: '', start_date: '', expected_end_date: '', class_days: [] as string[], class_time_start: '', class_time_end: '', capacity: '', status: 'planned' };

export default function EduBatchesPage() {
    const { t, locale, toast } = useApp();
    const sc = useEduScope();
    const [q, setQ] = useState(''); const [course, setCourse] = useState(''); const [branch, setBranch] = useState(''); const [archived, setArchived] = useState(false);
    const qs = new URLSearchParams({ company: sc.company?.id ?? '', per_page: '100', ...(q ? { q } : {}), ...(course ? { course } : {}), ...(branch ? { branch } : {}), ...(archived ? { status: 'archived' } : {}) }).toString();
    const list = useFetch<Page<Batch>>(sc.company ? `/education/batches?${qs}` : null, [qs]);
    const [form, setForm] = useState<{ id: string | null; v: typeof blank } | null>(null);
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const manage = !!sc.company?.can_manage_batches;
    const set = <K extends keyof typeof blank>(k: K, v: (typeof blank)[K]) => setForm((f) => (f ? { ...f, v: { ...f.v, [k]: v } } : f));
    const days = sc.opts.data?.data.days ?? ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'];

    const save = async () => {
        if (!form || !sc.company) return;
        setBusy(true); setErr('');
        try {
            const v = form.v;
            const body = { name: v.name, code: v.code, course: v.course, instructor_id: v.instructor_id || null, start_date: v.start_date, expected_end_date: v.expected_end_date || null, class_days: v.class_days,
                class_time_start: v.class_time_start || null, class_time_end: v.class_time_end || null, capacity: v.capacity || null, status: v.status };
            if (form.id) await api('PUT', `/education/batches/${form.id}`, body); else await api('POST', '/education/batches', { ...body, company: sc.company.id, branch: v.branch });
            toast('success', t('edu.saved')); setForm(null); list.reload(); sc.reload();
        } catch (e) { setErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); }
    };
    const toggle = async (b: Batch) => {
        try { await api('POST', `/education/batches/${b.id}/${b.status === 'archived' ? 'restore' : 'archive'}`, {}); toast('success', t('edu.saved')); list.reload(); } catch (e) { toast('error', apiFail(e, t('edu.failed'))); }
    };

    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    return (
        <>
            <PageHeader title={t('edu.batch.title')} description={t('edu.batch.sub')} actions={manage ? <Button onClick={() => { setErr(''); setForm({ id: null, v: { ...blank, branch: sc.company?.branches[0]?.id ?? '', course: sc.company?.courses[0]?.id ?? '' } }); }} data-testid="add-batch">{t('edu.batch.add')}</Button> : undefined} />
            <div className="ov-bar mb-4" role="search"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={sc.company?.id ?? ''} onChange={sc.setCompany} />
                <label className="ov-field ov-inline flex-1">{t('edu.f.search')}<TextInput value={q} onChange={(e) => setQ(e.target.value)} /></label>
                <label className="ov-field ov-inline">{t('edu.f.course')}<SelectInput value={course} onChange={(e) => setCourse(e.target.value)}><option value="">{t('edu.f.all')}</option>{(sc.company?.courses ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('edu.branch')}<SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('edu.f.all')}</option>{(sc.company?.branches ?? []).map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline"><input type="checkbox" checked={archived} onChange={(e) => setArchived(e.target.checked)} /> {t('edu.showArchived')}</label>
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('edu.batch.title')} loading={(list.loading && !list.data) || sc.loading} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('edu.none'), icon: 'users' }}
                    columns={[
                        { key: 'c', header: t('edu.col.code'), render: (r) => r.code },
                        { key: 'n', header: t('edu.col.batch'), render: (r) => <span className="font-medium">{r.name}</span> },
                        { key: 'k', header: t('edu.col.course'), render: (r) => (r.course ? nm(r.course, locale) : '—') },
                        { key: 'b', header: t('edu.col.branch'), render: (r) => (r.branch ? nm(r.branch, locale) : '—') },
                        { key: 'i', header: t('edu.col.instructor'), render: (r) => (r.instructor ? nm(r.instructor, locale) : '—') },
                        { key: 'd', header: t('edu.col.start'), render: (r) => r.start_date },
                        { key: 't', header: t('edu.col.time'), render: (r) => (r.class_time_start ? `${r.class_time_start}–${r.class_time_end}` : '—') },
                        { key: 'p', header: t('edu.col.capacity'), className: 'text-right', render: (r) => r.capacity ?? '—' },
                        { key: 's', header: t('edu.col.status'), render: (r) => <StatusBadge tone={r.status === 'running' ? 'success' : r.status === 'archived' || r.status === 'completed' ? 'neutral' : 'info'}>{t(`edu.status.${r.status}` as MessageKey)}</StatusBadge> },
                        { key: 'x', header: '', render: (r) => manage ? (
                            <span className="flex gap-3 text-sm">
                                {r.status !== 'archived' && <button type="button" className="text-link hover:underline" onClick={() => { setErr(''); setForm({ id: r.id, v: { name: r.name, code: r.code, branch: r.branch?.id ?? '', course: r.course?.id ?? '', instructor_id: r.instructor?.id ?? '', start_date: r.start_date, expected_end_date: r.expected_end_date ?? '',
                                    class_days: r.class_days, class_time_start: r.class_time_start ?? '', class_time_end: r.class_time_end ?? '', capacity: r.capacity ? String(r.capacity) : '', status: r.status } }); }}>{t('edu.edit')}</button>}
                                <button type="button" className="text-link hover:underline" onClick={() => void toggle(r)}>{r.status === 'archived' ? t('edu.restore') : t('edu.archive')}</button>
                            </span>) : null },
                    ]} />
            </Card>
            <Dialog open={!!form} title={form?.id ? t('edu.batch.edit') : t('edu.batch.add')} onClose={() => setForm(null)}>
                {form && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('edu.col.batch')} id="b-n"><TextInput id="b-n" required value={form.v.name} onChange={(e) => set('name', e.target.value)} /></Field>
                            <Field label={t('edu.f.code')} id="b-c"><TextInput id="b-c" required value={form.v.code} onChange={(e) => set('code', e.target.value)} /></Field>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('edu.branch')} id="b-b"><SelectInput id="b-b" disabled={!!form.id} value={form.v.branch} onChange={(e) => set('branch', e.target.value)}>{(sc.company?.branches ?? []).map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></Field>
                            <Field label={t('edu.f.course')} id="b-k"><SelectInput id="b-k" value={form.v.course} onChange={(e) => set('course', e.target.value)}>{(sc.company?.courses ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                        </div>
                        {(sc.company?.instructors.length ?? 0) > 0 && <Field label={t('edu.f.instructor')} id="b-i"><SelectInput id="b-i" value={form.v.instructor_id} onChange={(e) => set('instructor_id', e.target.value)}><option value="">—</option>{(sc.company?.instructors ?? []).map((i) => <option key={i.id} value={i.id}>{nm(i, locale)}</option>)}</SelectInput></Field>}
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('edu.f.start')} id="b-s"><TextInput id="b-s" type="date" min="2000-01-01" max="2100-12-31" required value={form.v.start_date} onChange={(e) => set('start_date', e.target.value)} /></Field>
                            <Field label={t('edu.f.end')} id="b-e"><TextInput id="b-e" type="date" min="2000-01-01" max="2100-12-31" value={form.v.expected_end_date} onChange={(e) => set('expected_end_date', e.target.value)} /></Field>
                        </div>
                        <fieldset className="flex flex-wrap gap-3 text-sm"><legend className="mb-1 font-medium">{t('edu.f.days')}</legend>
                            {days.map((d) => <label key={d} className="flex items-center gap-1"><input type="checkbox" checked={form.v.class_days.includes(d)} onChange={(e) => set('class_days', e.target.checked ? [...form.v.class_days, d] : form.v.class_days.filter((x) => x !== d))} /> {t(`edu.day.${d}` as MessageKey)}</label>)}
                        </fieldset>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Field label={t('edu.f.timeStart')} id="b-ts"><TextInput id="b-ts" type="time" value={form.v.class_time_start} onChange={(e) => set('class_time_start', e.target.value)} /></Field>
                            <Field label={t('edu.f.timeEnd')} id="b-te"><TextInput id="b-te" type="time" value={form.v.class_time_end} onChange={(e) => set('class_time_end', e.target.value)} /></Field>
                            <Field label={t('edu.f.capacity')} id="b-p"><TextInput id="b-p" inputMode="numeric" value={form.v.capacity} onChange={(e) => set('capacity', e.target.value.replace(/\D/g, ''))} /></Field>
                        </div>
                        <Field label={t('edu.f.status')} id="b-st"><SelectInput id="b-st" value={form.v.status} onChange={(e) => set('status', e.target.value)}>{['planned', 'running', 'completed'].map((s) => <option key={s} value={s}>{t(`edu.status.${s}` as MessageKey)}</option>)}</SelectInput></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setForm(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="save-batch">{t('common.save')}</Button></div>
                    </form>
                )}
            </Dialog>
        </>
    );
}
