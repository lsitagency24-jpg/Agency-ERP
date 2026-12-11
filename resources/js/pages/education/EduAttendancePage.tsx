import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Dialog, today } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, CompanyPicker, nm, useEduScope } from './kit';

type St = 'present' | 'absent' | 'late' | 'leave';
const STATUSES: St[] = ['present', 'absent', 'late', 'leave'];
type Counts = { present: number; absent: number; late: number; leave: number; total: number; rate: number | null };
type Opts = { data: { can: { manage: boolean; take: boolean }; branches: { id: string; name: string; name_bn: string | null }[]; courses: { id: string; name: string; name_bn: string | null }[];
    batches: { id: string; name: string; code: string; status: string; mine: boolean; branch_id: string | null; course_id: string | null; time_start: string | null; time_end: string | null; instructor: { name: string } | null }[]; slots: string[] } };
type Routine = { batch: { id: string; name: string; code: string }; time_start: string | null; time_end: string | null; students: number; branch_id: string | null; mine: boolean; state: string; session: string | null };
type Dash = { data: { date: string; classes_today: number; pending: number; records: Counts; students: Omit<Counts, 'total' | 'rate'>; rate: number | null; routine: Routine[];
    batch_wise: (Counts & { id: string; name: string; students: number })[]; branch_wise: (Counts & { id: string | null; name: string; name_bn: string | null })[]; pending_corrections: number; awaiting_review: number } };
type Roster = { data: { batch: { id: string; name: string }; date: string; slot: string; scheduled: boolean; can_take: boolean; can_manage: boolean; session: { id: string; status: string; review_note: string | null } | null;
    students: { id: string; student_code: string; name: string; name_bn: string | null; status: St | null; note: string | null }[] } };
type Sess = { id: string; date: string; slot: string; status: string; batch: { id: string; name: string; code: string }; branch: string | null; instructor: string | null; counts: Counts };
type Corr = { id: string; session: string; batch: { name: string } | null; date: string; reason: string; status: string; requested_by: string | null; changes: { name: string; student_code: string; from: St; to: St }[]; can_decide: boolean };
type Detail = { data: { id: string; status: string; can_manage: boolean; can_correct: boolean; batch: { name: string }; date: string; counts: Counts; records: { student: string; student_code: string; name: string; status: St }[] } };

const tone = (s: string) => (s === 'submitted' || s === 'reviewed' || s === 'present' ? 'success' : s === 'draft' || s === 'late' ? 'warning' : s === 'returned' || s === 'absent' ? 'danger' : 'neutral') as 'success' | 'warning' | 'danger' | 'neutral';
const pct = (r: number | null | undefined) => (r == null ? '—' : `${r}%`);

function Tile({ label, v, id }: { label: string; v: string | number; id: string }) {
    return <Card className="min-h-[76px]"><p className="text-xs text-muted">{label}</p><p className="mt-1 text-xl font-semibold" data-testid={id}>{v}</p></Card>;
}

function CountRow({ c }: { c: Counts }) {
    return <><td className="text-right">{c.present}</td><td className="text-right">{c.absent}</td><td className="text-right">{c.late}</td><td className="text-right">{c.leave}</td><td className="text-right font-semibold">{pct(c.rate)}</td></>;
}

function CountHead({ first }: { first: string[] }) {
    const { t } = useApp();
    return <tr className="text-left text-muted">{first.map((f) => <th key={f}>{f}</th>)}{STATUSES.map((s) => <th key={s} className="text-right">{t(`att.s.${s}` as MessageKey)}</th>)}<th className="text-right">{t('att.rate')}</th></tr>;
}

export default function EduAttendancePage() {
    const { t, locale } = useApp();
    const sc = useEduScope();
    const [sp, setSp] = useSearchParams();
    const tab = sp.get('tab') ?? 'dashboard';
    const co = sc.company?.id ?? '';
    const opts = useFetch<Opts>(co ? `/education/attendance/options?company=${co}` : null, [co]);
    const go = (k: string, extra: Record<string, string> = {}) => setSp({ tab: k, ...extra });
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    const can = opts.data?.data.can;
    const tabs = [['dashboard', 'att.tab.dashboard'], ...(can?.take ? [['take', 'att.tab.take']] : []), ['history', 'att.tab.history'], ['reports', 'att.tab.reports'], ['corrections', 'att.tab.corrections']] as [string, MessageKey][];
    return (
        <div className="ceo-glass space-y-4" data-testid="att-page">
            <PageHeader title={t('att.title')} description={t('att.sub')} />
            <div className="ov-bar"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={co} onChange={sc.setCompany} />
                <div className="flex flex-wrap gap-2" role="tablist">{tabs.map(([k, l]) => <Button key={k} variant={tab === k ? 'primary' : 'secondary'} role="tab" aria-selected={tab === k} onClick={() => go(k)} data-testid={`att-tab-${k}`}>{t(l)}</Button>)}</div>
            </div></div>
            {opts.error && !opts.data && <Card><ErrorState onRetry={opts.reload} title={t('edu.loadError')} /></Card>}
            {!opts.data && !opts.error && <Skeleton className="h-40" />}
            {opts.data && tab === 'dashboard' && <DashboardTab co={co} opts={opts.data} go={go} />}
            {opts.data && tab === 'take' && <TakeTab opts={opts.data} initialBatch={sp.get('batch') ?? ''} />}
            {opts.data && tab === 'history' && <HistoryTab co={co} opts={opts.data} />}
            {opts.data && tab === 'reports' && <ReportsTab co={co} opts={opts.data} />}
            {opts.data && tab === 'corrections' && <CorrectionsTab co={co} />}
            <span hidden>{locale}</span>
        </div>
    );
}

function DashboardTab({ co, opts, go }: { co: string; opts: Opts; go: (k: string, e?: Record<string, string>) => void }) {
    const { t, locale } = useApp();
    const [date, setDate] = useState(today()); const [branch, setBranch] = useState('');
    const d = useFetch<Dash>(`/education/attendance/dashboard?company=${co}&date=${date}${branch ? `&branch=${branch}` : ''}`, [co, date, branch]);
    const x = d.data?.data;
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('att.date')}<TextInput type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} data-testid="att-dash-date" /></label>
                <label className="ov-field ov-inline">{t('edu.branch')}<SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('edu.allBranches')}</option>{opts.data.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
            </div></div>
            {d.error && !x && <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>}
            {!x && !d.error && <Skeleton className="h-32" />}
            {x && (
                <>
                    <div className="grid gap-3 sm:grid-cols-4 lg:grid-cols-8" data-testid="att-tiles">
                        <Tile label={t('att.todayClasses')} v={x.classes_today} id="att-classes" />
                        <Tile label={t('att.s.present')} v={x.records.present} id="att-present" />
                        <Tile label={t('att.s.absent')} v={x.records.absent} id="att-absent" />
                        <Tile label={t('att.s.late')} v={x.records.late} id="att-late" />
                        <Tile label={t('att.s.leave')} v={x.records.leave} id="att-leave" />
                        <Tile label={t('att.rate')} v={pct(x.rate)} id="att-rate" />
                        <Tile label={t('att.pending')} v={x.pending} id="att-pending" />
                        <Tile label={t('att.uniqueStudents')} v={x.students.present + x.students.late} id="att-unique" />
                    </div>
                    <p className="text-xs text-muted">{t('att.unitNote')}</p>
                    {opts.data.can.manage && (x.awaiting_review > 0 || x.pending_corrections > 0) && <Card><p className="text-sm">{x.awaiting_review > 0 && <>{t('att.awaitingReview')}: <b>{x.awaiting_review}</b> </>}{x.pending_corrections > 0 && <button className="text-link underline" onClick={() => go('corrections')}>{t('att.pendingCorr')}: {x.pending_corrections}</button>}</p></Card>}
                    <Card title={t('att.routine')}>
                        {x.routine.length === 0 ? <p className="text-sm text-muted">{t('att.noRoutine')}</p> : (
                            <ul className="divide-y divide-border text-sm" data-testid="att-routine">{x.routine.map((r) => (
                                <li key={r.batch.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <span><b>{r.batch.name}</b> <span className="text-muted">{r.batch.code} · {r.time_start ? `${r.time_start}–${r.time_end}` : ''} · {r.students} {t('att.students')}</span></span>
                                    <span className="flex items-center gap-2"><StatusBadge tone={r.state === 'not_taken' ? 'neutral' : tone(r.state)}>{t(`att.state.${r.state}` as MessageKey)}</StatusBadge>
                                        {opts.data.can.take && (r.state === 'not_taken' || r.state === 'draft' || r.state === 'returned') && <Button variant="secondary" onClick={() => go('take', { batch: r.batch.id })} data-testid={`att-take-${r.batch.code}`}>{t('att.take')}</Button>}</span>
                                </li>))}</ul>)}
                    </Card>
                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card title={t('att.batchWise')}><div className="overflow-x-auto"><table className="w-full text-sm" data-testid="att-batchwise"><thead><CountHead first={[t('att.batch')]} /></thead><tbody>
                            {x.batch_wise.length === 0 && <tr><td colSpan={6} className="py-2 text-muted">{t('att.none')}</td></tr>}
                            {x.batch_wise.map((b) => <tr key={b.id}><td>{b.name}</td><CountRow c={b} /></tr>)}</tbody></table></div></Card>
                        <Card title={t('att.branchWise')}><div className="overflow-x-auto"><table className="w-full text-sm" data-testid="att-branchwise"><thead><CountHead first={[t('edu.col.branch')]} /></thead><tbody>
                            {x.branch_wise.length === 0 && <tr><td colSpan={6} className="py-2 text-muted">{t('att.none')}</td></tr>}
                            {x.branch_wise.map((b) => <tr key={b.id ?? b.name}><td>{nm(b, locale)}</td><CountRow c={b} /></tr>)}</tbody></table></div></Card>
                    </div>
                    <p className="text-xs text-muted">{t('att.monthNote')}</p>
                </>
            )}
        </>
    );
}

function TakeTab({ opts, initialBatch }: { opts: Opts; initialBatch: string }) {
    const { t, locale, toast } = useApp();
    const [branch, setBranch] = useState(''); const [course, setCourse] = useState(''); const [batch, setBatch] = useState(initialBatch);
    const [date, setDate] = useState(today()); const [slot, setSlot] = useState('main');
    const [marks, setMarks] = useState<Record<string, St | ''>>({}); const [notes, setNotes] = useState<Record<string, string>>({}); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const batches = opts.data.batches.filter((b) => b.status === 'running' && b.mine !== undefined && (opts.data.can.manage || b.mine) && (!branch || b.branch_id === branch) && (!course || b.course_id === course));
    const r = useFetch<Roster>(batch ? `/education/attendance/roster?batch=${batch}&date=${date}&slot=${slot}` : null, [batch, date, slot]);
    const x = r.data?.data;
    useEffect(() => { if (x) { setMarks(Object.fromEntries(x.students.map((s) => [s.id, s.status ?? '']))); setNotes(Object.fromEntries(x.students.map((s) => [s.id, s.note ?? '']))); setErr(''); } }, [x?.batch.id, x?.date, x?.slot, x?.session?.status, r.data]);
    const left = useMemo(() => Object.values(marks).filter((v) => !v).length, [marks]);
    const body = (submit: boolean) => ({ batch, date, slot, submit, records: Object.entries(marks).filter(([, v]) => v).map(([student, status]) => ({ student, status, note: notes[student] || null })) });
    const run = async (submit: boolean) => {
        setBusy(true); setErr('');
        try { await api('POST', '/education/attendance/sessions', body(submit)); toast('success', t(submit ? 'att.submitted' : 'att.draftSaved')); r.reload(); } catch (e) { setErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); }
    };
    const readOnly = !!x && !x.can_take;
    return (
        <>
            <Card title={t('att.pick')}>
                <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <label className="ov-field">{t('edu.branch')}<SelectInput value={branch} onChange={(e) => { setBranch(e.target.value); setBatch(''); }} data-testid="att-branch"><option value="">{t('edu.f.all')}</option>{opts.data.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                    <label className="ov-field">{t('att.course')}<SelectInput value={course} onChange={(e) => { setCourse(e.target.value); setBatch(''); }} data-testid="att-course"><option value="">{t('edu.f.all')}</option>{opts.data.courses.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                    <label className="ov-field sm:col-span-2">{t('att.batch')}<SelectInput value={batch} onChange={(e) => setBatch(e.target.value)} data-testid="att-batch"><option value="">{t('att.chooseBatch')}</option>{batches.map((b) => <option key={b.id} value={b.id}>{b.name} · {b.code}{b.time_start ? ` · ${b.time_start}` : ''}</option>)}</SelectInput></label>
                    <label className="ov-field">{t('att.date')}<TextInput type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} data-testid="att-date" /></label>
                    <label className="ov-field">{t('att.session')}<SelectInput value={slot} onChange={(e) => setSlot(e.target.value)} data-testid="att-slot">{opts.data.slots.map((s) => <option key={s} value={s}>{t(`att.slot.${s}` as MessageKey)}</option>)}</SelectInput></label>
                </div>
            </Card>
            {!batch && <Card><p className="text-sm text-muted">{t('att.pickHint')}</p></Card>}
            {batch && r.error && !x && <Card><ErrorState onRetry={r.reload} title={t('edu.loadError')} /></Card>}
            {batch && !x && !r.error && <Skeleton className="h-40" />}
            {x && (
                <Card title={`${x.batch.name} · ${x.date}`} actions={x.session ? <StatusBadge tone={tone(x.session.status)}>{t(`att.state.${x.session.status}` as MessageKey)}</StatusBadge> : undefined}>
                    {!x.scheduled && <p className="mb-2 rounded border border-border bg-surface-2 p-2 text-xs text-muted">{t('att.notScheduled')}</p>}
                    {x.session?.status === 'returned' && x.session.review_note && <p className="mb-2 text-sm text-danger-fg">{t('att.returnedNote')}: {x.session.review_note}</p>}
                    {readOnly && x.session && <p className="mb-2 text-sm text-muted" data-testid="att-locked">{t('att.locked')}</p>}
                    {x.students.length === 0 ? <p className="text-sm text-muted">{t('att.noStudents')}</p> : (
                        <>
                            {!readOnly && <div className="mb-3 flex flex-wrap items-center gap-2"><Button variant="secondary" onClick={() => { setErr(''); setMarks(Object.fromEntries(x.students.map((s) => [s.id, 'present']))); }} data-testid="att-all-present">{t('att.markAll')}</Button><span className="text-sm text-muted" data-testid="att-left">{t('att.unmarked')}: {left}</span></div>}
                            <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="att-roster"><thead><tr className="text-left text-muted"><th>{t('stu.col.id')}</th><th>{t('stu.col.name')}</th><th>{t('att.mark')}</th></tr></thead><tbody>
                                {x.students.map((s) => (
                                    <tr key={s.id} className="border-t border-border"><td className="py-1 pr-2">{s.student_code}</td><td className="pr-2">{nm(s, locale)}</td>
                                        <td><div className="flex flex-wrap gap-1">{STATUSES.map((k) => <button type="button" key={k} disabled={readOnly} onClick={() => { setErr(''); setMarks((m) => ({ ...m, [s.id]: k })); }} aria-pressed={marks[s.id] === k} data-testid={`att-${s.student_code}-${k}`}
                                            className={`rounded border px-2 py-1 text-xs ${marks[s.id] === k ? (k === 'present' ? 'border-success-fg bg-success-bg text-success-fg' : k === 'absent' ? 'border-danger-fg bg-danger-bg text-danger-fg' : k === 'late' ? 'border-warning-fg bg-warning-bg text-warning-fg' : 'border-primary bg-surface-2 text-primary') : 'border-border text-muted'}`}>{t(`att.s.${k}` as MessageKey)}</button>)}</div></td></tr>))}
                            </tbody></table></div>
                            {err && <p className="mt-3 text-sm text-danger-fg" role="alert" data-testid="att-error">{err}</p>}
                            {!readOnly && <div className="mt-4 flex flex-wrap gap-2"><Button variant="secondary" loading={busy} onClick={() => run(false)} data-testid="att-draft">{t('att.saveDraft')}</Button><Button loading={busy} onClick={() => run(true)} data-testid="att-submit">{t('att.submit')}</Button></div>}
                        </>
                    )}
                </Card>
            )}
        </>
    );
}

function HistoryTab({ co, opts }: { co: string; opts: Opts }) {
    const { t, locale, toast } = useApp();
    const [batch, setBatch] = useState(''); const [status, setStatus] = useState(''); const [from, setFrom] = useState(''); const [to, setTo] = useState(''); const [open, setOpen] = useState('');
    const qs = new URLSearchParams({ company: co, ...(batch ? { batch } : {}), ...(status ? { status } : {}), ...(from ? { from } : {}), ...(to ? { to } : {}) }).toString();
    const h = useFetch<{ data: Sess[] }>(`/education/attendance/sessions?${qs}`, [qs]);
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('att.batch')}<SelectInput value={batch} onChange={(e) => setBatch(e.target.value)}><option value="">{t('edu.f.all')}</option>{opts.data.batches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('stu.col.status')}<SelectInput value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('edu.f.all')}</option>{['draft', 'submitted', 'reviewed', 'returned'].map((s) => <option key={s} value={s}>{t(`att.state.${s}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('att.from')}<TextInput type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
                <label className="ov-field ov-inline">{t('att.to')}<TextInput type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label>
            </div></div>
            {h.error && !h.data && <Card><ErrorState onRetry={h.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>
                {!h.data ? <Skeleton className="h-24" /> : h.data.data.length === 0 ? <p className="p-4 text-sm text-muted">{t('att.none')}</p> : (
                    <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="att-history"><thead><CountHead first={[t('att.date'), t('att.batch'), t('edu.col.branch'), t('att.instructor'), t('stu.col.status')]} /></thead><tbody>
                        {h.data.data.map((s) => <tr key={s.id} className="cursor-pointer border-t border-border hover:bg-surface-2" onClick={() => setOpen(s.id)}><td className="py-1">{s.date}</td><td>{s.batch.name}</td><td>{s.branch}</td><td>{s.instructor ?? '—'}</td><td><StatusBadge tone={tone(s.status)}>{t(`att.state.${s.status}` as MessageKey)}</StatusBadge></td><CountRow c={s.counts} /></tr>)}</tbody></table></div>)}
            </Card>
            {open && <SessionDialog id={open} onClose={() => { setOpen(''); h.reload(); }} toast={toast} locale={locale} />}
        </>
    );
}

function SessionDialog({ id, onClose, toast }: { id: string; onClose: () => void; toast: (k: 'success' | 'error', m: string) => void; locale: string }) {
    const { t } = useApp();
    const d = useFetch<Detail>(`/education/attendance/sessions/${id}`, [id]);
    const x = d.data?.data;
    const [edit, setEdit] = useState<Record<string, St>>({}); const [reason, setReason] = useState(''); const [note, setNote] = useState(''); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const act = async (fn: () => Promise<unknown>, msg: MessageKey) => { setBusy(true); setErr(''); try { await fn(); toast('success', t(msg)); d.reload(); setEdit({}); setReason(''); } catch (e) { setErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); } };
    const changes = Object.entries(edit).filter(([sid, to]) => x?.records.find((r) => r.student === sid)?.status !== to).map(([student, status]) => ({ student, status }));
    return (
        <Dialog open title={x ? `${x.batch.name} · ${x.date}` : t('att.title')} onClose={onClose}>
            {!x ? <Skeleton className="h-24" /> : (
                <div className="space-y-3 text-sm" data-testid="att-detail">
                    <p><StatusBadge tone={tone(x.status)}>{t(`att.state.${x.status}` as MessageKey)}</StatusBadge> · {t('att.rate')}: <b>{pct(x.counts.rate)}</b> · P {x.counts.present} · A {x.counts.absent} · L {x.counts.late} · V {x.counts.leave}</p>
                    <ul className="max-h-72 divide-y divide-border overflow-y-auto">{x.records.map((r) => (
                        <li key={r.student} className="flex items-center justify-between gap-2 py-1"><span>{r.student_code} · {r.name}</span>
                            {x.can_correct ? <SelectInput value={edit[r.student] ?? r.status} onChange={(e) => setEdit((m) => ({ ...m, [r.student]: e.target.value as St }))}>{STATUSES.map((k) => <option key={k} value={k}>{t(`att.s.${k}` as MessageKey)}</option>)}</SelectInput> : <StatusBadge tone={tone(r.status)}>{t(`att.s.${r.status}` as MessageKey)}</StatusBadge>}</li>))}</ul>
                    {x.can_correct && changes.length > 0 && <Field label={t('att.reason')} id="att-reason"><TextInput id="att-reason" value={reason} onChange={(e) => setReason(e.target.value)} data-testid="att-reason" /></Field>}
                    {x.status === 'submitted' && x.can_manage && <Field label={t('att.reviewNote')} id="att-rnote"><TextInput id="att-rnote" value={note} onChange={(e) => setNote(e.target.value)} /></Field>}
                    {err && <p className="text-danger-fg" role="alert">{err}</p>}
                    <div className="flex flex-wrap gap-2">
                        {x.can_correct && changes.length > 0 && <Button loading={busy} onClick={() => act(() => api('POST', `/education/attendance/sessions/${id}/corrections`, { reason, changes }), 'att.corrSent')} data-testid="att-corr-send">{t('att.requestCorr')}</Button>}
                        {x.status === 'submitted' && x.can_manage && <><Button loading={busy} onClick={() => act(() => api('POST', `/education/attendance/sessions/${id}/review`, { decision: 'approve', note }), 'att.reviewed')} data-testid="att-approve">{t('att.approve')}</Button>
                            <Button variant="secondary" loading={busy} onClick={() => act(() => api('POST', `/education/attendance/sessions/${id}/review`, { decision: 'return', note }), 'att.returned')}>{t('att.return')}</Button></>}
                    </div>
                </div>)}
        </Dialog>
    );
}

function ReportsTab({ co, opts }: { co: string; opts: Opts }) {
    const { t, locale } = useApp();
    const [type, setType] = useState('daily'); const [batch, setBatch] = useState(''); const [branch, setBranch] = useState(''); const [course, setCourse] = useState('');
    const [date, setDate] = useState(today()); const [month, setMonth] = useState(today().slice(0, 7)); const [from, setFrom] = useState(today().slice(0, 8) + '01'); const [to, setTo] = useState(today());
    const needsBatch = type === 'monthly';
    const qs = new URLSearchParams({ company: co, ...(batch ? { batch } : {}), ...(branch ? { branch } : {}), ...(course ? { course } : {}), ...(type === 'daily' ? { date } : type === 'monthly' ? { month } : { from, to }) }).toString();
    const r = useFetch<{ data: any }>(needsBatch && !batch ? null : `/education/attendance/report/${type}?${qs}`, [type, qs]);
    const raw = r.data?.data;
    // the previous report may still be on screen while the next one loads: only draw data that matches the chosen report
    const fits = raw && (type === 'daily' ? !Array.isArray(raw) && !!raw.totals : type === 'monthly' ? !Array.isArray(raw) && !!raw.columns : Array.isArray(raw));
    const rows = fits ? raw : undefined;
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('att.report')}<SelectInput value={type} onChange={(e) => setType(e.target.value)} data-testid="att-report-type">{['daily', 'monthly', 'students', 'batches', 'courses', 'instructors'].map((k) => <option key={k} value={k}>{t(`att.r.${k}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('edu.branch')}<SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('edu.f.all')}</option>{opts.data.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('att.course')}<SelectInput value={course} onChange={(e) => setCourse(e.target.value)}><option value="">{t('edu.f.all')}</option>{opts.data.courses.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('att.batch')}<SelectInput value={batch} onChange={(e) => setBatch(e.target.value)}><option value="">{needsBatch ? t('att.chooseBatch') : t('edu.f.all')}</option>{opts.data.batches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput></label>
                {type === 'daily' && <label className="ov-field ov-inline">{t('att.date')}<TextInput type="date" value={date} onChange={(e) => setDate(e.target.value)} /></label>}
                {type === 'monthly' && <label className="ov-field ov-inline">{t('att.month')}<TextInput type="month" value={month} onChange={(e) => setMonth(e.target.value)} /></label>}
                {type !== 'daily' && type !== 'monthly' && <><label className="ov-field ov-inline">{t('att.from')}<TextInput type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label><label className="ov-field ov-inline">{t('att.to')}<TextInput type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label></>}
            </div></div>
            {needsBatch && !batch && <Card><p className="text-sm text-muted">{t('att.monthlyHint')}</p></Card>}
            {r.error && !rows && <Card><ErrorState onRetry={r.reload} title={t('edu.loadError')} /></Card>}
            {!rows && !r.error && !(needsBatch && !batch) && <Skeleton className="h-24" />}
            {rows && (
                <Card flush><div className="overflow-x-auto p-2" data-testid="att-report">
                    {type === 'daily' && <><p className="p-2 text-sm">{t('att.rate')}: <b>{pct(rows.totals.rate)}</b> · P {rows.totals.present} · A {rows.totals.absent} · L {rows.totals.late} · V {rows.totals.leave}</p>
                        <table className="w-full text-sm"><thead><CountHead first={[t('att.batch'), t('edu.col.branch'), t('stu.col.status')]} /></thead><tbody>{rows.sessions.length === 0 && <tr><td colSpan={8} className="py-2 text-muted">{t('att.none')}</td></tr>}
                            {rows.sessions.map((s: Sess) => <tr key={s.id}><td>{s.batch.name}</td><td>{s.branch}</td><td>{t(`att.state.${s.status}` as MessageKey)}</td><CountRow c={s.counts} /></tr>)}</tbody></table></>}
                    {type === 'monthly' && (rows.rows.length === 0 ? <p className="p-2 text-sm text-muted">{t('att.none')}</p> : <table className="w-full text-xs"><thead><tr className="text-left text-muted"><th>{t('stu.col.id')}</th><th>{t('stu.col.name')}</th>{rows.columns.map((c: any) => <th key={c.key} className="text-center">{c.date.slice(8)}</th>)}<th className="text-right">{t('att.rate')}</th></tr></thead>
                        <tbody>{rows.rows.map((s: any) => <tr key={s.student} className="border-t border-border"><td>{s.student_code}</td><td>{s.name}</td>{rows.columns.map((c: any) => <td key={c.key} className={`text-center ${s.cells[c.key] === 'A' ? 'text-danger-fg' : s.cells[c.key] === 'L' ? 'text-warning-fg' : ''}`}>{s.cells[c.key]}</td>)}<td className="text-right font-semibold">{pct(s.rate)}</td></tr>)}</tbody></table>)}
                    {(type === 'students' || type === 'batches' || type === 'courses') && <table className="w-full text-sm"><thead><CountHead first={type === 'students' ? [t('stu.col.id'), t('stu.col.name'), t('att.batch')] : [t(type === 'batches' ? 'att.batch' : 'att.course'), t('att.students')]} /></thead><tbody>
                        {rows.length === 0 && <tr><td colSpan={9} className="py-2 text-muted">{t('att.none')}</td></tr>}
                        {rows.map((s: any) => type === 'students' ? <tr key={s.student}><td>{s.student_code}</td><td>{s.name}</td><td>{s.batch}</td><CountRow c={s} /></tr> : <tr key={s.id}><td>{s.name}</td><td>{s.students}</td><CountRow c={s} /></tr>)}</tbody></table>}
                    {type === 'instructors' && <table className="w-full text-sm"><thead><tr className="text-left text-muted"><th>{t('att.instructor')}</th><th className="text-right">{t('att.scheduled')}</th><th className="text-right">{t('att.state.submitted')}</th><th className="text-right">{t('att.state.draft')}</th><th className="text-right">{t('att.missing')}</th></tr></thead><tbody>
                        {rows.length === 0 && <tr><td colSpan={5} className="py-2 text-muted">{t('att.none')}</td></tr>}
                        {rows.map((s: any, i: number) => <tr key={i}><td>{s.instructor ?? t('att.noInstructor')}</td><td className="text-right">{s.scheduled}</td><td className="text-right">{s.submitted}</td><td className="text-right">{s.draft}</td><td className="text-right font-semibold">{s.missing}</td></tr>)}</tbody></table>}
                </div></Card>
            )}
        </>
    );
}

function CorrectionsTab({ co }: { co: string }) {
    const { t, toast } = useApp();
    const [status, setStatus] = useState('pending'); const [note, setNote] = useState('');
    const c = useFetch<{ data: Corr[] }>(`/education/attendance/corrections?company=${co}&status=${status}`, [co, status]);
    const decide = async (id: string, decision: 'approve' | 'reject') => { try { await api('POST', `/education/attendance/corrections/${id}/decide`, { decision, note }); toast('success', t('edu.saved')); c.reload(); } catch (e) { toast('error', apiFail(e, t('edu.failed'))); } };
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row"><label className="ov-field ov-inline">{t('stu.col.status')}<SelectInput value={status} onChange={(e) => setStatus(e.target.value)} data-testid="att-corr-status">{['pending', 'approved', 'rejected'].map((s) => <option key={s} value={s}>{t(`att.c.${s}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline flex-1">{t('att.reviewNote')}<TextInput value={note} onChange={(e) => setNote(e.target.value)} /></label></div></div>
            {c.error && !c.data && <Card><ErrorState onRetry={c.reload} title={t('edu.loadError')} /></Card>}
            {!c.data ? <Skeleton className="h-24" /> : c.data.data.length === 0 ? <Card><p className="text-sm text-muted">{t('att.noCorr')}</p></Card> : (
                <div className="space-y-3" data-testid="att-corrections">{c.data.data.map((x) => (
                    <Card key={x.id} title={`${x.batch?.name ?? ''} · ${x.date}`} actions={<StatusBadge tone={x.status === 'approved' ? 'success' : x.status === 'rejected' ? 'danger' : 'warning'}>{t(`att.c.${x.status}` as MessageKey)}</StatusBadge>}>
                        <p className="text-sm text-muted">{x.requested_by} — {x.reason}</p>
                        <ul className="mt-2 text-sm">{x.changes.map((ch) => <li key={ch.student_code}>{ch.student_code} · {ch.name}: {t(`att.s.${ch.from}` as MessageKey)} → <b>{t(`att.s.${ch.to}` as MessageKey)}</b></li>)}</ul>
                        {x.can_decide && <div className="mt-3 flex gap-2"><Button onClick={() => decide(x.id, 'approve')} data-testid="att-corr-approve">{t('att.approve')}</Button><Button variant="secondary" onClick={() => decide(x.id, 'reject')}>{t('att.reject')}</Button></div>}
                    </Card>))}</div>)}
        </>
    );
}
