import { ErrorState } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useMemo, useState, type ReactNode } from 'react';
import { useNavigate } from 'react-router-dom';
import { today } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, CompanyPicker, nm, useEduScope, type Ref } from './kit';
import { PhotoPicker } from './studentKit';

type Opts = { data: { crm: boolean; sources: Ref[]; leads: { id: string; lead_no: string; name: string; phone: string; source_id: string | null; address: string | null }[];
    accounts: { id: string; name: string; name_bn: string | null; type: string; branch_id: string | null }[]; batches: (Ref & { course_id: string; branch_id: string; branch_name?: string; start_date: string | null; class_days: string[] | null; time_start: string | null; time_end: string | null })[]; courses_fee: Record<string, string> } };
const METHODS = ['cash', 'bank', 'bkash', 'nagad', 'rocket', 'other'];
const money = (s: string) => Math.round(parseFloat(s || '0') * 100) || 0;
const fmt = (m: number) => (m / 100).toFixed(2);

const TONES: Record<string, string> = {
    sky: 'border-sky-500/40 bg-sky-500/5 [&>h2]:text-sky-700 dark:[&>h2]:text-sky-300',
    violet: 'border-violet-500/40 bg-violet-500/5 [&>h2]:text-violet-700 dark:[&>h2]:text-violet-300',
    emerald: 'border-emerald-500/40 bg-emerald-500/5 [&>h2]:text-emerald-700 dark:[&>h2]:text-emerald-300',
    amber: 'border-amber-500/40 bg-amber-500/5 [&>h2]:text-amber-700 dark:[&>h2]:text-amber-300',
    rose: 'border-rose-500/40 bg-rose-500/5 [&>h2]:text-rose-700 dark:[&>h2]:text-rose-300',
    slate: 'border-slate-500/40 bg-slate-500/5 [&>h2]:text-slate-700 dark:[&>h2]:text-slate-300',
};
/** One form section: a single soft colour per section (left bar, light tint, coloured title). */
function Section({ tone, title, children }: { tone: string; title: string; children: ReactNode }) {
    return <section className={`space-y-3 rounded-lg border border-l-4 p-3 ${TONES[tone]}`} data-testid={`adm-sec-${tone}`}><h2 className="text-sm font-semibold">{title}</h2>{children}</section>;
}

export default function EduAdmissionPage() {
    const { t, locale, toast } = useApp();
    const sc = useEduScope();
    const nav = useNavigate();
    const co = sc.company;
    const o = useFetch<Opts>(co ? `/education/students/options?company=${co.id}` : null, [co?.id]);
    const blank = { student_code: '', st_batch: '', admission_date: today(), name: '', father_name: '', mother_name: '', address: '', date_of_birth: '', mobile: '', guardian_mobile: '', education: '', religion: 'Islam', gender: '',
        course: '', batch: '', fee: '', paid: '0', next_payment_date: '', account_id: '', payment_method: 'cash', source: '', lead: '', branch: '' };
    const [v, setV] = useState(blank);
    const [photo, setPhoto] = useState<File | null>(null);
    const [err, setErr] = useState(''); const [dup, setDup] = useState(false); const [busy, setBusy] = useState(false);
    const set = (k: keyof typeof blank, x: string) => setV((s) => ({ ...s, [k]: x }));

    const d = o.data?.data;
    const branch = v.branch || co?.branches[0]?.id || '';
    const courses = co?.courses ?? [];
    const batches = useMemo(() => (d?.batches ?? []).filter((b) => b.course_id === v.course && b.branch_id === branch), [d, v.course, branch]);
    const otherBatches = useMemo(() => (d?.batches ?? []).filter((b) => b.course_id === v.course && b.branch_id !== branch), [d, v.course, branch]);
    const picked = batches.find((b) => b.id === v.batch);
    const accounts = useMemo(() => (d?.accounts ?? []).filter((a) => !a.branch_id || a.branch_id === branch), [d, branch]);
    const fee = v.fee !== '' ? v.fee : (v.course && d?.courses_fee[v.course]) || '0';
    const due = Math.max(0, money(fee) - money(v.paid));

    const pickCourse = (id: string) => setV((s) => ({ ...s, course: id, batch: '', fee: '' }));
    const pickLead = (id: string) => {
        const l = d?.leads.find((x) => x.id === id);
        setV((s) => (l ? { ...s, lead: id, name: s.name || l.name, mobile: s.mobile || l.phone, address: s.address || (l.address ?? ''), source: l.source_id ?? s.source } : { ...s, lead: '' }));
    };

    const submit = async (confirm = false) => {
        if (!co) return;
        setBusy(true); setErr(''); setDup(false);
        try {
            const f = new FormData();
            const body: Record<string, string> = { ...v, company: co.id, branch, fee };
            Object.entries(body).forEach(([k, x]) => { if (x !== '') f.append(k, x); });
            if (confirm) f.append('confirm_duplicate', '1');
            if (photo) f.append('photo', photo);
            const r = await api<{ data: { id: string } }>('POST', '/education/students', f);
            toast('success', t('adm.done'));
            nav(`/education/students/${r.data.id}`);
        } catch (e) {
            const m = apiFail(e, t('edu.failed')); setErr(m);
            if ((e as { code?: string }).code === 'duplicate_student') setDup(true);
        } finally { setBusy(false); }
    };

    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !co) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    const L = (k: string) => t(k as MessageKey);
    return (
        <div className="adm-compact mx-auto max-w-3xl">
            <PageHeader title={t('adm.title')} description={t('adm.sub')} />
            <div className="ov-bar mb-4"><div className="ov-bar-row"><CompanyPicker companies={sc.companies} value={co?.id ?? ''} onChange={sc.setCompany} />
                <label className="ov-field ov-inline">{t('adm.branch')}<SelectInput value={branch} onChange={(e) => set('branch', e.target.value)} data-testid="adm-branch">{(co?.branches ?? []).map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label></div></div>
            <Card>
                <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void submit(false); }} data-testid="adm-form">
                    <Section tone="sky" title={t('adm.sectionAdmission')}>
                    <div className="grid grid-cols-2 gap-x-3 gap-y-2.5 md:grid-cols-3">
                        <Field label={t('adm.date')} id="a-d"><TextInput id="a-d" type="date" required value={v.admission_date} max={today()} onChange={(e) => set('admission_date', e.target.value)} /></Field>
                        <Field label={t('adm.studentId')} id="a-id" hint={t('adm.idHint')}><TextInput id="a-id" placeholder="Auto" value={v.student_code} onChange={(e) => set('student_code', e.target.value)} data-testid="adm-code" /></Field>
                        <div />
                        <Field label={t('adm.course')} id="a-c"><SelectInput id="a-c" required value={v.course} onChange={(e) => pickCourse(e.target.value)} data-testid="adm-course"><option value="">{t('adm.pickCourse')}</option>{courses.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                        <Field label={t('adm.batch')} id="a-cb" hint={!v.course ? t('adm.pickCourseFirst') : batches.length === 0 ? t('adm.noBatchForCourse') : t('adm.batchLaterHint')}><SelectInput id="a-cb" disabled={!v.course} value={v.batch} onChange={(e) => set('batch', e.target.value)} data-testid="adm-batch"><option value="">{t('adm.noBatch')}</option>{batches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}{otherBatches.length > 0 && <optgroup label={t('adm.otherBranchBatches')}>{otherBatches.map((b) => <option key={b.id} value={b.id} disabled>{nm(b, locale)} — {b.branch_name}</option>)}</optgroup>}</SelectInput></Field>
                        <Field label={t('adm.classStart')} id="a-cs" hint={t('adm.classStartHint')}><TextInput id="a-cs" type="date" readOnly value={picked?.start_date ?? ''} data-testid="adm-class-start" /></Field>
                        {picked && (picked.class_days?.length || picked.time_start) ? <p className="col-span-full text-xs text-muted" data-testid="adm-class-info">{t('adm.classDays')}: {(picked.class_days ?? []).map((x) => L(`edu.day.${x}`)).join(', ')}{picked.time_start ? ` · ${picked.time_start}–${picked.time_end ?? ''}` : ''}</p> : null}
                    </div>
                    </Section>

                    <Section tone="violet" title={t('adm.sectionPerson')}>
                    <div className="grid grid-cols-2 gap-x-3 gap-y-2.5 md:grid-cols-3">
                        <Field label={t('adm.name')} id="a-n"><TextInput id="a-n" required value={v.name} onChange={(e) => set('name', e.target.value)} data-testid="adm-name" /></Field>
                        <Field label={t('adm.father')} id="a-f"><TextInput id="a-f" value={v.father_name} onChange={(e) => set('father_name', e.target.value)} /></Field>
                        <Field label={t('adm.mother')} id="a-m"><TextInput id="a-m" value={v.mother_name} onChange={(e) => set('mother_name', e.target.value)} /></Field>
                        <Field label={t('adm.dob')} id="a-b"><TextInput id="a-b" type="date" max={today()} value={v.date_of_birth} onChange={(e) => set('date_of_birth', e.target.value)} /></Field>
                        <Field label={t('adm.gender')} id="a-ge"><SelectInput id="a-ge" value={v.gender} onChange={(e) => set('gender', e.target.value)}><option value="" />{[['male', 'adm.male'], ['female', 'adm.female'], ['other', 'adm.otherG']].map(([x, k]) => <option key={x} value={x}>{L(k)}</option>)}</SelectInput></Field>
                        <Field label={t('adm.religion')} id="a-r"><SelectInput id="a-r" value={v.religion} onChange={(e) => set('religion', e.target.value)}>{[['Islam', 'adm.islam'], ['Hinduism', 'adm.hindu'], ['Buddhism', 'adm.buddhist'], ['Christianity', 'adm.christian'], ['Other', 'adm.otherR']].map(([x, k]) => <option key={x} value={x}>{L(k)}</option>)}</SelectInput></Field>
                        <Field label={t('adm.education')} id="a-e"><TextInput id="a-e" value={v.education} onChange={(e) => set('education', e.target.value)} /></Field>
                        <Field label={t('adm.photo')} id="a-p"><PhotoPicker file={photo} onChange={setPhoto} /></Field>
                    </div>
                    </Section>

                    <Section tone="emerald" title={t('adm.sectionContact')}>
                    <div className="grid grid-cols-2 gap-x-3 gap-y-2.5 md:grid-cols-3">
                        <Field label={t('adm.mobile')} id="a-mo"><TextInput id="a-mo" required inputMode="tel" value={v.mobile} onChange={(e) => set('mobile', e.target.value)} data-testid="adm-mobile" /></Field>
                        <Field label={t('adm.guardian')} id="a-g"><TextInput id="a-g" inputMode="tel" value={v.guardian_mobile} onChange={(e) => set('guardian_mobile', e.target.value)} /></Field>
                    </div>
                    <Field label={t('adm.address')} id="a-a"><TextArea id="a-a" rows={2} value={v.address} onChange={(e) => set('address', e.target.value)} /></Field>
                    </Section>

                    <Section tone="amber" title={t('adm.sectionFee')}>
                    <div className="grid grid-cols-2 gap-x-3 gap-y-2.5 md:grid-cols-3">
                        <Field label={t('adm.fee')} id="a-fe"><TextInput id="a-fe" inputMode="decimal" value={fee} onChange={(e) => set('fee', e.target.value.replace(/[^\d.]/g, ''))} data-testid="adm-fee" /></Field>
                        <Field label={t('adm.paid')} id="a-pa"><TextInput id="a-pa" inputMode="decimal" value={v.paid} onChange={(e) => set('paid', e.target.value.replace(/[^\d.]/g, ''))} data-testid="adm-paid" /></Field>
                        <Field label={t('adm.due')} id="a-du"><TextInput id="a-du" readOnly value={fmt(due)} data-testid="adm-due" /></Field>
                        <Field label={t('adm.next')} id="a-nx"><TextInput id="a-nx" type="date" min={v.admission_date} value={v.next_payment_date} onChange={(e) => set('next_payment_date', e.target.value)} /></Field>
                        {money(v.paid) > 0 && (<>
                            <Field label={t('adm.account')} id="a-ac"><SelectInput id="a-ac" required value={v.account_id} onChange={(e) => set('account_id', e.target.value)} data-testid="adm-account"><option value="">{t('adm.pickAccount')}</option>{accounts.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)}</option>)}</SelectInput></Field>
                            <Field label={t('adm.method')} id="a-me"><SelectInput id="a-me" value={v.payment_method} onChange={(e) => set('payment_method', e.target.value)}>{METHODS.map((m) => <option key={m} value={m}>{L(`fin.method.${m}`)}</option>)}</SelectInput></Field>
                        </>)}
                    </div>

                    </Section>

                    {d?.crm && <Section tone="rose" title={t('adm.sectionSource')}>
                        <div className="grid grid-cols-2 gap-x-3 gap-y-2.5 md:grid-cols-3">
                            <Field label={t('adm.fromLead')} id="a-l"><SelectInput id="a-l" value={v.lead} onChange={(e) => pickLead(e.target.value)} data-testid="adm-lead"><option value="">{t('adm.noLead')}</option>{d.leads.map((l) => <option key={l.id} value={l.id}>{l.lead_no} · {l.name} · {l.phone}</option>)}</SelectInput></Field>
                            <Field label={t('adm.source')} id="a-s"><SelectInput id="a-s" value={v.source} onChange={(e) => set('source', e.target.value)} data-testid="adm-source" title={t('adm.sourceHint')}><option value="">{t('adm.pickSource')}</option>{d.sources.map((s) => <option key={s.id} value={s.id}>{nm(s, locale)}</option>)}</SelectInput></Field>
                        </div>
                    </Section>}

                    <Section tone="slate" title={t('adm.sectionExtra')}>
                    <div className="grid grid-cols-2 gap-x-3 gap-y-2.5 md:grid-cols-3">
                        <Field label={t('adm.stBatch')} id="a-sb" hint={t('adm.stBatchHint')}><TextInput id="a-sb" value={v.st_batch} onChange={(e) => set('st_batch', e.target.value)} data-testid="adm-stbatch" /></Field>
                    </div>
                    </Section>

                    {err && <p role="alert" className="text-sm text-danger-fg" data-testid="adm-error">{err}</p>}
                    <div className="flex justify-end gap-2">
                        {dup && <Button type="button" variant="secondary" onClick={() => void submit(true)}>{t('adm.admitAnyway')}</Button>}
                        <Button type="submit" loading={busy} data-testid="adm-save">{t('adm.save')}</Button>
                    </div>
                </form>
            </Card>
        </div>
    );
}
