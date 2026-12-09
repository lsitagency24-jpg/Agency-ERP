import { Button, Field, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { Dialog } from '../accounts/shared';
import { apiFail } from '../finance/kit';
import type { MessageKey } from '@/i18n';

export { apiFail };
export type Ref = { id: string; name: string; name_bn: string | null };
export type Src = Ref & { color: string | null; canonical: string };
export type Course = Ref & { code: string; category_id: string | null; all_branches: boolean; branches: string[] };
export type Staff = { id: string; name: string; branches: string[] };
export type Can = { create: boolean; edit: boolean; assign: boolean; followup: boolean; archive: boolean; sources: boolean; campaigns: boolean; reports: boolean; export: boolean; review: boolean; course: boolean };
export type CrmCompany = Ref & { can: Can; branches: Ref[]; sources: Src[]; categories: Ref[]; courses: Course[]; batches: { id: string; name: string; branch_id: string; course_id: string }[]; staff: Staff[]; campaigns: { id: string; campaign_no: string; name: string }[] };
export type Opts = { data: CrmCompany[]; meta: { methods: string[]; priorities: string[]; statuses: string[]; manual_statuses: string[]; tabs: string[] } };
export type Page<T> = { data: T[]; meta: { total: number; page: number; last_page: number } };
export type Lead = {
    id: string; company_id: string; lead_no: string; name: string; name_bn: string | null; phone: string; phone_tel: string; whatsapp_url: string; alt_phone: string | null; email: string | null; area: string | null; notes?: string | null;
    branch: { id: string; name: string; name_bn: string | null }; source: Src & { id: string }; campaign: { id: string; campaign_no: string; name: string } | null; channel: string | null; priority: string; status: string; review_status: string;
    category: Ref | null; course: (Ref & { code: string }) | null; courses?: { id: string; name: string }[]; assigned_to: { id: string; name: string } | null; created_by: { id: string; name: string } | null;
    next_followup_at: string | null; overdue: boolean; last_activity_at: string | null; created_at: string; lost_reason: string | null; ready_for_admission: boolean; conversion_ref: string | null;
};
export type Followup = {
    id: string; lead: { id: string; lead_no: string; name: string; phone: string; status: string } | null; branch: string | null; due_at: string; method: string; purpose: string | null; priority: string; notes: string | null;
    expected_next_action: string | null; status: string; overdue: boolean; assigned_to: { id: string; name: string } | null; completed_at: string | null; outcome: string | null; cancel_reason: string | null;
};

export const nm = (x: { name: string; name_bn: string | null }, locale: string) => (locale === 'bn' && x.name_bn ? x.name_bn : x.name);
const KEY = 'lsit.crm.company';

export function useCrmScope() {
    const opts = useFetch<Opts>('/crm/options', []);
    const companies = opts.data?.data ?? [];
    const [id, setId] = useState<string>(() => { try { return new URLSearchParams(window.location.search).get('company') ?? sessionStorage.getItem(KEY) ?? localStorage.getItem(KEY) ?? ''; } catch { return ''; } });
    const company = companies.find((c) => c.id === id) ?? companies[0] ?? null;
    useEffect(() => { if (company) { try { sessionStorage.setItem(KEY, company.id); localStorage.setItem(KEY, company.id); } catch { /* not remembered */ } } }, [company]);
    return { opts, meta: opts.data?.meta, companies, company, setCompany: setId, loading: opts.loading && !opts.data, error: opts.error && !opts.data, reload: opts.reload };
}

/** Date and time in Bangladesh time, whatever the browser's own zone is. */
export function useFmt() {
    const { locale } = useApp();
    const tag = locale === 'bn' ? 'bn-BD' : 'en-GB';
    return {
        dt: (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleString(tag, { timeZone: 'Asia/Dhaka', dateStyle: 'medium', timeStyle: 'short' }) : '—'),
        d: (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleDateString(tag, { timeZone: 'Asia/Dhaka', dateStyle: 'medium' }) : '—'),
    };
}

export function PriorityBadge({ p }: { p: string }) {
    const { t } = useApp();
    return <StatusBadge tone={p === 'hot' ? 'danger' : p === 'warm' ? 'warning' : 'info'}>{t(`crm.pr.${p}` as MessageKey)}</StatusBadge>;
}
export function LeadStatusBadge({ s }: { s: string }) {
    const { t } = useApp();
    return <StatusBadge tone={s === 'enrolled' ? 'success' : s === 'lost' || s === 'archived' ? 'neutral' : s === 'admission_pending' ? 'primary' : 'info'}>{t(`crm.s.${s}` as MessageKey)}</StatusBadge>;
}

export const dhakaNow = (addHours = 0) => {
    const d = new Date(Date.now() + addHours * 3600_000);
    const p = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Dhaka', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(d);
    return p.replace(' ', 'T');
};

/** Add a lead or record a visitor. A phone number already in the CRM stops the save and offers: use the existing lead, or confirm a different person. */
/** A short code for a course added on the spot (editable later on the Courses page). */
const courseCode = (name: string) => `${(name.toUpperCase().replace(/[^A-Z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 24) || 'CRS')}-${Math.floor(100 + Math.random() * 900)}`;

export function LeadFormDialog({ mode, company, onClose, onDone, defaultBranch }: { mode: 'lead' | 'visitor'; company: CrmCompany; onClose: () => void; onDone: (leadId: string) => void; defaultBranch?: string }) {
    const { t, locale, toast } = useApp();
    const [v, setV] = useState({ name: '', name_bn: '', phone: '', alt_phone: '', email: '', area: '', notes: '', channel: '', branch: defaultBranch ?? company.branches[0]?.id ?? '', source: '', course: '', category: '', preferred_batch: '', assigned_to: '', campaign: '',
        purpose: '', contact_person: '', visited_at: dhakaNow(), next: '', priority: 'warm' });
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const [added, setAdded] = useState<Course[]>([]); const [nc, setNc] = useState<{ name: string; category: string; fee: string } | null>(null); const [ncErr, setNcErr] = useState('');
    const [dup, setDup] = useState<{ matches: { id: string; lead_no: string; name: string; branch: string | null; status: string; source: string | null }[]; hidden: number } | null>(null);
    const set = (k: keyof typeof v, x: string) => setV((s) => ({ ...s, [k]: x }));
    const courses = [...company.courses, ...added].filter((c) => c.all_branches || c.branches.includes(v.branch));
    const batches = company.batches.filter((b) => b.branch_id === v.branch && (!v.course || b.course_id === v.course));
    const staff = company.staff.filter((s) => s.branches.includes(v.branch));
    const visitor = mode === 'visitor';

    /** Add a course on the spot (needs the course permission); it is saved for the whole institute and selected here. */
    const addCourse = async () => {
        if (!nc) return;
        setBusy(true); setNcErr('');
        try {
            const r = await api<{ data: { id: string; name: string; name_bn: string | null; code: string } }>('POST', '/education/courses', { company: company.id, name: nc.name, code: courseCode(nc.name), category_id: nc.category, fee: nc.fee || '0', all_branches: true });
            const c: Course = { id: r.data.id, name: r.data.name, name_bn: r.data.name_bn, code: r.data.code, category_id: nc.category, all_branches: true, branches: [] };
            setAdded((a) => [...a, c]); set('course', c.id); setNc(null); toast('success', t('crm.course.added'));
        } catch (e) { setNcErr(apiFail(e, t('crm.failed'))); } finally { setBusy(false); }
    };

    const submit = async (extra: Record<string, unknown> = {}) => {
        setBusy(true); setErr('');
        try {
            const body: Record<string, unknown> = { company: company.id, branch: v.branch, name: v.name, name_bn: v.name_bn || null, phone: v.phone, alt_phone: v.alt_phone || null, email: v.email || null, area: v.area || null, notes: v.notes || null,
                channel: v.channel || null, source: v.source || undefined, course: v.course || null, category: v.category || null, preferred_batch: v.preferred_batch || null, assigned_to: v.assigned_to || null, campaign: v.campaign || null, priority: v.priority, ...extra };
            if (visitor) Object.assign(body, { purpose: v.purpose || null, contact_person: v.contact_person || null, visited_at: v.visited_at.replace('T', ' ') });
            if (v.next) body.next_followup = { due: v.next.replace('T', ' ') };
            const r = await api<{ data: Lead; created?: boolean; lead_created?: boolean }>('POST', visitor ? '/crm/visitors' : '/crm/leads', body);
            toast('success', visitor ? t(r.lead_created ? 'crm.visitorNew' : 'crm.visitorLinked') : t('crm.saved')); onDone(r.data.id);
        } catch (e) {
            if (e instanceof ApiError && e.code === 'possible_duplicate') setDup({ matches: (e.data.matches as never) ?? [], hidden: Number(e.data.hidden_matches ?? 0) });
            else if (e instanceof ApiError && e.code === 'choose_lead') setDup({ matches: (e.data.matches as never) ?? [], hidden: 0 });
            else setErr(apiFail(e, t('crm.failed')));
        } finally { setBusy(false); }
    };

    return (
        <Dialog open title={visitor ? t('crm.add.visitor') : t('crm.add.lead')} onClose={onClose}>
            {dup ? (
                <div className="space-y-3" data-testid="crm-dup">
                    <p className="text-sm font-medium">{t('crm.dup.title')}</p>
                    <p className="text-sm text-muted">{t('crm.dup.body')}</p>
                    <ul className="space-y-2">{dup.matches.map((m) => (
                        <li key={m.id} className="flex items-center justify-between gap-2 rounded-lg border border-border p-2 text-sm">
                            <span><b>{m.lead_no}</b> · {m.name} <span className="text-muted">({m.branch ?? '—'}, {m.source ?? '—'})</span></span>
                            <Button variant="secondary" loading={busy} onClick={() => void submit({ link_to: m.id, lead: m.id })} data-testid="crm-dup-link">{t('crm.dup.link')}</Button>
                        </li>))}
                    </ul>
                    {dup.hidden > 0 && <p className="text-xs text-muted">{t('crm.dup.hidden')}</p>}
                    <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setDup(null)}>{t('common.cancel')}</Button>
                        <Button loading={busy} onClick={() => void submit({ confirm_duplicate: true, new_lead: true })} data-testid="crm-dup-confirm">{t('crm.dup.confirm')}</Button></div>
                </div>
            ) : (
                <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void submit(); }}>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label={t('crm.form.name')} id="l-n"><TextInput id="l-n" required value={v.name} onChange={(e) => set('name', e.target.value)} /></Field>
                        <Field label={t('crm.form.phone')} id="l-p"><TextInput id="l-p" required inputMode="tel" value={v.phone} onChange={(e) => set('phone', e.target.value)} /></Field>
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label={t('crm.form.branch')} id="l-b"><SelectInput id="l-b" value={v.branch} onChange={(e) => set('branch', e.target.value)}>{company.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></Field>
                        <Field label={t('crm.form.source')} id="l-s"><SelectInput id="l-s" value={v.source} onChange={(e) => set('source', e.target.value)}><option value="">{visitor ? t('crm.meth.office_visit') : t('crm.pick')}</option>{company.sources.map((s) => <option key={s.id} value={s.id}>{nm(s, locale)}</option>)}</SelectInput></Field>
                    </div>
                    {company.campaigns.length > 0 && <Field label={t('crm.form.campaign')} id="l-cp"><SelectInput id="l-cp" value={v.campaign} onChange={(e) => set('campaign', e.target.value)}><option value="">—</option>{company.campaigns.map((c) => <option key={c.id} value={c.id}>{c.campaign_no} · {c.name}</option>)}</SelectInput></Field>}
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label={t('crm.form.course')} id="l-c"><SelectInput id="l-c" value={v.course} onChange={(e) => set('course', e.target.value)}><option value="">—</option>{courses.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput>
                            {company.can.course && company.categories.length > 0 && !nc && <button type="button" className="mt-1 text-xs font-medium text-primary hover:underline" onClick={() => { setNcErr(''); setNc({ name: '', category: company.categories[0]?.id ?? '', fee: '' }); }} data-testid="crm-new-course">{t('crm.course.add')}</button>}
                        </Field>
                        <Field label={t('crm.form.priority')} id="l-pr"><SelectInput id="l-pr" value={v.priority} onChange={(e) => set('priority', e.target.value)}>{['hot', 'warm', 'cool'].map((p) => <option key={p} value={p}>{t(`crm.pr.${p}` as MessageKey)}</option>)}</SelectInput></Field>
                    </div>
                    {nc && (
                        <div className="space-y-2 rounded-lg border border-border bg-surface-2 p-3" data-testid="crm-new-course-box">
                            <p className="text-sm font-medium">{t('crm.course.addTitle')}</p>
                            <div className="grid gap-2 sm:grid-cols-3">
                                <Field label={t('crm.course.name')} id="nc-n"><TextInput id="nc-n" value={nc.name} onChange={(e) => setNc({ ...nc, name: e.target.value })} /></Field>
                                <Field label={t('crm.form.category')} id="nc-c"><SelectInput id="nc-c" value={nc.category} onChange={(e) => setNc({ ...nc, category: e.target.value })}>{company.categories.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                                <Field label={t('crm.course.fee')} id="nc-f"><TextInput id="nc-f" inputMode="decimal" value={nc.fee} onChange={(e) => setNc({ ...nc, fee: e.target.value })} /></Field>
                            </div>
                            {ncErr && <p className="text-sm text-danger-fg" role="alert">{ncErr}</p>}
                            <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setNc(null)}>{t('common.cancel')}</Button><Button type="button" loading={busy} disabled={!nc.name.trim()} onClick={() => void addCourse()} data-testid="crm-new-course-save">{t('crm.course.save')}</Button></div>
                        </div>)}
                    {!v.course && company.categories.length > 0 && <Field label={t('crm.form.category')} id="l-cat"><SelectInput id="l-cat" value={v.category} onChange={(e) => set('category', e.target.value)}><option value="">—</option>{company.categories.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>}
                    {batches.length > 0 && <Field label={t('crm.form.batch')} id="l-bt"><SelectInput id="l-bt" value={v.preferred_batch} onChange={(e) => set('preferred_batch', e.target.value)}><option value="">—</option>{batches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput></Field>}
                    {visitor && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('crm.form.visitedAt')} id="l-v"><TextInput id="l-v" type="datetime-local" value={v.visited_at} onChange={(e) => set('visited_at', e.target.value)} /></Field>
                            <Field label={t('crm.form.purpose')} id="l-pu"><TextInput id="l-pu" value={v.purpose} onChange={(e) => set('purpose', e.target.value)} /></Field>
                        </div>)}
                    {visitor && <Field label={t('crm.form.contactPerson')} id="l-cp"><TextInput id="l-cp" value={v.contact_person} onChange={(e) => set('contact_person', e.target.value)} /></Field>}
                    <Field label={t('crm.form.area')} id="l-ad"><TextInput id="l-ad" value={v.area} onChange={(e) => set('area', e.target.value)} data-testid="crm-address" /></Field>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label={t('crm.form.alt')} id="l-a"><TextInput id="l-a" inputMode="tel" value={v.alt_phone} onChange={(e) => set('alt_phone', e.target.value)} /></Field>
                        <Field label={t('crm.form.email')} id="l-e"><TextInput id="l-e" type="email" value={v.email} onChange={(e) => set('email', e.target.value)} /></Field>
                    </div>
                    {company.can.assign && staff.length > 0 && <Field label={t('crm.form.assign')} id="l-as"><SelectInput id="l-as" value={v.assigned_to} onChange={(e) => set('assigned_to', e.target.value)}><option value="">—</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</SelectInput></Field>}
                    {company.can.followup && <Field label={t('crm.form.next')} id="l-nx"><TextInput id="l-nx" type="datetime-local" value={v.next} min={dhakaNow()} onChange={(e) => set('next', e.target.value)} /></Field>}
                    <Field label={t('crm.form.notes')} id="l-no"><TextArea id="l-no" rows={2} value={v.notes} onChange={(e) => set('notes', e.target.value)} /></Field>
                    {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                    <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="crm-save-lead">{t('common.save')}</Button></div>
                </form>
            )}
        </Dialog>
    );
}

/** Schedule a follow-up for a lead, or move an existing one (history is kept by the server). */
export function FollowupDialog({ leadId, followupId, methods, onClose, onDone }: { leadId?: string; followupId?: string; methods: string[]; onClose: () => void; onDone: () => void }) {
    const { t, toast } = useApp();
    const [v, setV] = useState({ due: dhakaNow(24), method: 'phone', purpose: '', notes: '', reason: '' });
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const go = async () => {
        setBusy(true); setErr('');
        try {
            const due = v.due.replace('T', ' ');
            if (followupId) await api('POST', `/crm/followups/${followupId}/reschedule`, { due, reason: v.reason || null });
            else await api('POST', '/crm/followups', { lead: leadId, due, method: v.method, purpose: v.purpose || null, notes: v.notes || null });
            toast('success', t('crm.saved')); onDone();
        } catch (e) { setErr(apiFail(e, t('crm.failed'))); } finally { setBusy(false); }
    };
    return (
        <Dialog open title={followupId ? t('crm.act.reschedule') : t('crm.add.followup')} onClose={onClose}>
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void go(); }}>
                <Field label={t('crm.form.due')} id="f-d"><TextInput id="f-d" type="datetime-local" required min={dhakaNow()} value={v.due} onChange={(e) => setV({ ...v, due: e.target.value })} /></Field>
                {!followupId && <Field label={t('crm.col.method')} id="f-m"><SelectInput id="f-m" value={v.method} onChange={(e) => setV({ ...v, method: e.target.value })}>{methods.map((m) => <option key={m} value={m}>{t(`crm.meth.${m}` as MessageKey)}</option>)}</SelectInput></Field>}
                {!followupId && <Field label={t('crm.form.purpose')} id="f-p"><TextInput id="f-p" value={v.purpose} onChange={(e) => setV({ ...v, purpose: e.target.value })} /></Field>}
                {followupId ? <Field label={t('crm.form.reason')} id="f-r"><TextInput id="f-r" value={v.reason} onChange={(e) => setV({ ...v, reason: e.target.value })} /></Field> : <Field label={t('crm.form.notes')} id="f-n"><TextArea id="f-n" rows={2} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} /></Field>}
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="crm-save-followup">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}

/** One-line text dialog (notes, reasons, outcomes) used by many small actions. */
export function TextDialog({ title, label, required = true, onClose, onSubmit }: { title: string; label: string; required?: boolean; onClose: () => void; onSubmit: (text: string) => Promise<void> }) {
    const { t } = useApp();
    const [text, setText] = useState(''); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    return (
        <Dialog open title={title} onClose={onClose}>
            <form className="space-y-3" onSubmit={async (e) => { e.preventDefault(); setBusy(true); setErr(''); try { await onSubmit(text); } catch (x) { setErr(apiFail(x, t('crm.failed'))); } finally { setBusy(false); } }}>
                <Field label={label} id="td"><TextArea id="td" rows={3} required={required} value={text} onChange={(e) => setText(e.target.value)} /></Field>
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="crm-text-save">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}
